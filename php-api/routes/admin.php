<?php
// Admin routes — parity with server/routes/admin.js. Everything here requires
// an authenticated admin session (router.use(authRequired, adminRequired)).
// MySQL has no UPDATE...RETURNING: guarded writes probe first, then act.
//
// Every state-changing admin action writes an immutable row to admin_audit via
// auditLog(). On a platform that verifies identity documents and can block a
// member outright, "who did this and when" is a compliance requirement, not a
// nice-to-have.
declare(strict_types=1);

/**
 * Append an immutable audit record. Never throws into the caller: a logging
 * failure must not roll back the action that already succeeded, so errors are
 * swallowed after being written to the error log.
 */
function auditLog(string $action, string $targetType, string $targetId, array $meta = []): void
{
    try {
        db()->prepare(
            'INSERT INTO admin_audit (id, actor_id, actor_email, action, target_type, target_id, meta, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        )->execute([
            uuid(),
            (string)(currentUser()['uid'] ?? ''),
            (string)(currentUser()['email'] ?? ''),
            $action,
            $targetType,
            $targetId,
            json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    } catch (Throwable $e) {
        error_log('[api] audit log failed: ' . substr($e->getMessage(), 0, 140));
    }
}
// ═══════════════════════════════════════════════════════════════════════════
//  AI CREDENTIAL — admin-configurable, encrypted at rest
// ═══════════════════════════════════════════════════════════════════════════
//
// Why this exists: the NVIDIA key came from a GitHub secret, so when it expired
// or was never set, the only remedy was a redeploy or shell access to the host
// to hand-edit .env. /admin/content can now set it directly.
//
// SECURITY MODEL — the important part:
//   · Encrypted at rest (AES-256-GCM via encAtRest()).
//   · NO endpoint returns a stored credential. GET returns presence, a source
//     label and a masked tail — enough to confirm a paste worked, not enough to
//     exfiltrate a live key from a browser.
//   · Every write is audit-logged with actor, timestamp and which fields moved.
//   · An admin can overwrite a credential; they cannot read one back.

/** Mask a credential for display: "nvapi-…4f2a". Never the middle. */
function aiMaskKey(string $key): string
{
    $key = trim($key);
    if ($key === '') return '';
    $tail = substr($key, -4);
    $prefix = str_starts_with($key, 'nvapi-') ? 'nvapi-' : substr($key, 0, 5);
    return $prefix . '…' . $tail;
}

/** Shared loader for the non-secret settings row. */
function aiSettingsRow(string $key): array
{
    $stmt = db()->prepare('SELECT value_enc, updated_at, last_status FROM app_settings WHERE setting_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : [];
}

/** GET /api/admin/ai-settings — status only, never the value. */
function adminAiSettingsStatus(): void
{
    $key = aiApiKey();
    $row = aiSettingsRow('nvidia_api_key');
    $modelRow = aiSettingsRow('nvidia_model');

    json([
        'available' => $key !== '',
        // 'admin-panel' | 'environment' | 'missing' — the single most useful
        // diagnostic: it tells the operator whether the paste took effect or
        // they are still relying on a (possibly empty) env var.
        'source' => aiApiKeySource(),
        'masked' => aiMaskKey($key),
        // Phase 3.10: the rotation receipt the AiSettingsPanel renders.
        // Admin-only surface — the public /api/ai/status no longer
        // carries the fingerprint (critic §1.12).
        'keyFingerprint' => aiKeyFingerprint(),
        'model' => aiModel(),
        'modelOverridden' => ($modelRow['value_enc'] ?? null) !== null,
        'baseUrl' => (string)(getenv('NVIDIA_BASE_URL') ?: 'https://integrate.api.nvidia.com/v1'),
        'updatedAt' => $row['updated_at'] ?? null,
        'lastStatus' => $row['last_status'] ?? null,
    ]);
}

/** PUT /api/admin/ai-settings — set the key and/or the model. */
function adminAiSettingsUpdate(): void
{
    $admin = requireAdminUser();
    $body = requestJson();

    $wrote = [];

    if (array_key_exists('apiKey', $body)) {
        $key = trim((string)($body['apiKey'] ?? ''));
        if ($key === '') {
            // Explicit clear: fall back to the environment variable.
            db()->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute(['nvidia_api_key']);
            $wrote[] = 'apiKey-cleared';
        } else {
            // NVIDIA keys are nvapi-<64 hex>. Validating the shape catches
            // pasting the wrong thing (a GitHub PAT, a URL, a model id) before
            // it becomes a mysterious 401 at request time.
            if (!preg_match('/^nvapi-[A-Za-z0-9_\-]{20,}$/', $key)) {
                je('That does not look like an NVIDIA API key. It should start with "nvapi-".', 400);
            }
            $up = db()->prepare(
                'INSERT INTO app_settings (setting_key, value_enc, updated_by, updated_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE value_enc = VALUES(value_enc), updated_by = VALUES(updated_by),
                                         updated_at = UTC_TIMESTAMP(), last_status = NULL'
            );
            $up->execute(['nvidia_api_key', encAtRest($key), $admin['uid']]);
            $wrote[] = 'apiKey';
        }
    }

    if (array_key_exists('model', $body)) {
        $model = trim((string)($body['model'] ?? ''));
        if ($model === '') {
            db()->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute(['nvidia_model']);
            $wrote[] = 'model-cleared';
        } else {
            if (!preg_match('#^[A-Za-z0-9._\-]+/[A-Za-z0-9._\-]+$#', $model)) {
                je('A model id looks like "vendor/model-name", e.g. moonshotai/kimi-k2-instruct.', 400);
            }
            $up = db()->prepare(
                'INSERT INTO app_settings (setting_key, value_enc, updated_by, updated_at)
                 VALUES (?, ?, ?, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE value_enc = VALUES(value_enc), updated_by = VALUES(updated_by),
                                         updated_at = UTC_TIMESTAMP()'
            );
            $up->execute(['nvidia_model', encAtRest($model), $admin['uid']]);
            $wrote[] = 'model';
        }
    }

    if (!$wrote) {
        je('Nothing to save.', 400);
    }

    // Audit the FACT that a credential was rotated. Never the credential, and
    // not even its length — just which field moved.
    auditLog('ai.settings.updated', 'app_setting', 'nvidia', [
        'fields' => $wrote,
        'source' => aiApiKeySource(),
    ]);

    json(['ok' => true, 'updated' => $wrote, 'source' => aiApiKeySource()]);
}

/** The full site-settings payload (values are not secrets, so unlike
 *  ai-settings they are returned in full). Single source for GET + PUT
 *  responses so the panel and the API can never drift apart. */
function siteSettingsPayload(): array
{
    return [
        'profileListingOrder' => profileListingOrder(),
        'signupTarget' => siteSettingInt('signup_target', 10, 1, 50),
        'seederEnabled' => siteSettingBool('seeder_enabled', true),
        'seederDailyCount' => siteSettingInt('seeder_daily_count', 5, 0, 20),
        'seederFemaleCount' => siteSettingInt('seeder_female_count', 4, 0, 20),
        'blogPostsPerDay' => siteSettingInt('blog_posts_per_day', 3, 1, 3),
        'blogQueueTarget' => siteSettingInt('blog_queue_target', 90, 0, 300),
        // Matchmaker submission retention (Syed's order, 2026-12-09): how
        // long a pending or unconfirmed submission is kept before the
        // lazy purge in matchmaker.php deletes it. Was a hard-coded
        // 7 days; the panel is now the single source.
        'matchmakerRetentionDays' => siteSettingInt('matchmaker_retention_days', 60, 1, 365),
        'weeklyDigestEnabled' => siteSettingBool('weekly_digest_enabled', true),
        'communitySeederEnabled' => siteSettingBool('community_seeder_enabled', true),
        // Code truth, not a stored setting (Dec 18 fix batch, item 14):
        // the community seeder was STOPPED IN CODE on 2026-12-17
        // (Phase 0.2 — seed-daily-community-cron.php hard-refuses before
        // the setting is ever read) because it posted as invented
        // members. The panel used to show its toggle checked and live,
        // claiming a stopped producer was running. This constant tells
        // the panel to render the switch disabled with the stop note;
        // the stored setting is left untouched and controls nothing.
        'communitySeederStopped' => true,
        // Conversion & growth surfaces (Syed's batch, 2026-11-29): every
        // new visitor-facing behaviour ships with its switch HERE, so it
        // can be changed from this panel instead of a code deploy.
        'heroSearchEnabled' => siteSettingBool('hero_search_enabled', true),
        'trustStripEnabled' => siteSettingBool('trust_strip_enabled', true),
        'verifyBannerEnabled' => siteSettingBool('verify_banner_enabled', true),
        // Matches & interests (2026-11-30): the interest gate and the
        // interest-waiting reminder drip are panel-controlled too.
        'interestRequireVerified' => siteSettingBool('interest_require_verified', false),
        // Phase 3.8: per-user cap on PENDING verification submissions
        // (selfie / ID document) — enforced in routes/verifications.php.
        'verificationPendingCap' => siteSettingInt('verification_pending_cap', 3, 1, 20),
        'presenceMatchesEnabled' => siteSettingBool('presence_matches_enabled', true),
        'contactSharingMatchesEnabled' => siteSettingBool('contact_sharing_matches_enabled', true),
        // New-message notification emails master switch (2026-12-20):
        // ON (default) = members get a content-free "you have a new
        // message" email per their own notification prefs; OFF = no
        // new-message emails for anyone. Enforced in
        // NotificationService::maybeEmail.
        'messageEmailNotificationsEnabled' => siteSettingBool('message_email_notifications_enabled', true),
        'interestNudgeEnabled' => siteSettingBool('interest_nudge_enabled', true),
        // Matching batch (2026-12-09): the waiting-interests banner, the
        // active-member suggestions (post-send steering + recommendation
        // rotation) and the pre-send photo nudge — panel-controlled from
        // the day they ship, like every other behaviour surface.
        'waitingInterestsBannerEnabled' => siteSettingBool('waiting_interests_banner_enabled', true),
        'activeSuggestionsEnabled' => siteSettingBool('active_suggestions_enabled', true),
        'photoNudgeEnabled' => siteSettingBool('photo_nudge_enabled', true),
        // Assistant facts-first (2026-12-15): when ON, a question that
        // strongly matches a platform fact is answered with that fact
        // instantly instead of waiting on the model. Panel-controlled
        // like every other behaviour surface.
        'aiFactsFirstEnabled' => siteSettingBool('ai_facts_first_enabled', true),
        // Phase 1.3/1.4 (read-only, computed live): the ONE blogCounts()
        // query feeds the Settings "queued" card — it no longer caches or
        // computes its own number — and the completeness formula is
        // published here (Settings → Matching) so the rule is visible.
        'blogCounts' => blogCounts(),
        'blogDuplicateScheduledTitles' => blogScheduledDuplicateTitles(),
        'completenessFormula' => completenessFormulaText(),
    ];
}

/** GET /api/admin/site-settings — site behaviour settings. */
function adminSiteSettingsStatus(): void
{
    $row = aiSettingsRow('profile_listing_order');
    json(siteSettingsPayload() + ['updatedAt' => $row['updated_at'] ?? null]);
}

/** PUT /api/admin/site-settings — update site behaviour settings.
 *  Takes effect on the next request or cron run (the guest browse cache
 *  adds at most ~60s for the listing order) — no deploy, which is the
 *  entire point (Syed's order, 2026-11-23). */
function adminSiteSettingsUpdate(): void
{
    $admin = requireAdminUser();
    $body = requestJson();

    // The seeder split is validated against the EFFECTIVE pair (posted
    // value wins, else the stored one) BEFORE anything is written.
    if (array_key_exists('seederDailyCount', $body) || array_key_exists('seederFemaleCount', $body)) {
        $daily = array_key_exists('seederDailyCount', $body)
            ? (int)$body['seederDailyCount'] : siteSettingInt('seeder_daily_count', 5, 0, 20);
        $female = array_key_exists('seederFemaleCount', $body)
            ? (int)$body['seederFemaleCount'] : siteSettingInt('seeder_female_count', 4, 0, 20);
        if ($female > $daily) {
            je('Female seed count cannot exceed the daily seed count.', 400);
        }
    }

    $up = db()->prepare(
        'INSERT INTO app_settings (setting_key, value_enc, updated_by, updated_at)
         VALUES (?, ?, ?, UTC_TIMESTAMP())
         ON DUPLICATE KEY UPDATE value_enc = VALUES(value_enc), updated_by = VALUES(updated_by),
                                 updated_at = UTC_TIMESTAMP(), last_status = NULL'
    );
    $write = function (string $key, string $value) use ($up, $admin): void {
        $up->execute([$key, encAtRest($value), $admin['uid']]);
    };

    $wrote = [];
    $intField = function (string $field, string $key, int $min, int $max) use ($body, $write, &$wrote): void {
        if (!array_key_exists($field, $body)) return;
        $v = filter_var($body[$field], FILTER_VALIDATE_INT);
        if ($v === false || $v < $min || $v > $max) {
            je("{$field} must be a whole number between {$min} and {$max}.", 400);
        }
        $write($key, (string)$v);
        $wrote[] = $field;
    };
    $boolField = function (string $field, string $key) use ($body, $write, &$wrote): void {
        if (!array_key_exists($field, $body)) return;
        $write($key, !empty($body[$field]) ? '1' : '0');
        $wrote[] = $field;
    };

    if (array_key_exists('profileListingOrder', $body)) {
        $order = trim((string)($body['profileListingOrder'] ?? ''));
        if (!in_array($order, ['latest', 'real_first'], true)) {
            je('Profile listing order must be "latest" or "real_first".', 400);
        }
        $write('profile_listing_order', $order);
        $wrote[] = 'profileListingOrder';
    }
    $intField('signupTarget', 'signup_target', 1, 50);
    $boolField('seederEnabled', 'seeder_enabled');
    $intField('seederDailyCount', 'seeder_daily_count', 0, 20);
    $intField('seederFemaleCount', 'seeder_female_count', 0, 20);
    $intField('blogPostsPerDay', 'blog_posts_per_day', 1, 3);
    $intField('blogQueueTarget', 'blog_queue_target', 0, 300);
    $intField('matchmakerRetentionDays', 'matchmaker_retention_days', 1, 365);
    $intField('verificationPendingCap', 'verification_pending_cap', 1, 20);
    $boolField('weeklyDigestEnabled', 'weekly_digest_enabled');
    $boolField('communitySeederEnabled', 'community_seeder_enabled');
    $boolField('heroSearchEnabled', 'hero_search_enabled');
    $boolField('trustStripEnabled', 'trust_strip_enabled');
    $boolField('verifyBannerEnabled', 'verify_banner_enabled');
    $boolField('interestRequireVerified', 'interest_require_verified');
    $boolField('presenceMatchesEnabled', 'presence_matches_enabled');
    $boolField('contactSharingMatchesEnabled', 'contact_sharing_matches_enabled');
    $boolField('messageEmailNotificationsEnabled', 'message_email_notifications_enabled');
    $boolField('interestNudgeEnabled', 'interest_nudge_enabled');
    $boolField('waitingInterestsBannerEnabled', 'waiting_interests_banner_enabled');
    $boolField('activeSuggestionsEnabled', 'active_suggestions_enabled');
    $boolField('photoNudgeEnabled', 'photo_nudge_enabled');
    $boolField('aiFactsFirstEnabled', 'ai_facts_first_enabled');

    if (!$wrote) {
        je('Nothing to save.', 400);
    }

    auditLog('site.settings.updated', 'app_setting', 'site', ['fields' => $wrote]);

    json(['ok' => true, 'updated' => $wrote] + siteSettingsPayload());
}

/**
 * POST /api/admin/ai-settings/verify — live end-to-end check.
 *
 * Previously this hit GET /models, which only proves the credential is
 * accepted. That is NOT the same as "the assistant works": it was reporting
 * green while every real completion silently returned empty and the UI quietly
 * fell back to retrieved facts. The only meaningful check is the same request
 * the assistant actually makes.
 *
 * Reports HTTP status, elapsed time and a short error CLASS. The upstream body
 * is never returned: NVIDIA error payloads can echo back the Authorization
 * header, which would put a live credential into a browser-visible response.
 */
function adminAiSettingsVerify(): void
{
    requireAdminUser();

    $key = aiApiKey();
    if ($key === '') {
        json(['ok' => false, 'status' => 0, 'detail' => 'No credential configured. Add an API key first.']);
        return;
    }

    $base = rtrim((string)(getenv('NVIDIA_BASE_URL') ?: 'https://integrate.api.nvidia.com/v1'), '/');
    $model = aiModel();

    $payload = [
        'model' => $model,
        'messages' => [['role' => 'user', 'content' => 'Reply with the single word: OK']],
        // Reasoning models spend part of this budget on internal reasoning, so a
        // small cap can be exhausted before any visible answer is emitted —
        // which is exactly how "the API works but returns nothing" happens.
        // This mirrors aiComplete()'s defaults deliberately.
        'max_tokens' => (int)(getenv('NVIDIA_VERIFY_MAX_TOKENS') ?: 2000),
        'stream' => false,
        'temperature' => 0.0,
    ];

    $ch = curl_init($base . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);

    $started = microtime(true);
    $body = curl_exec($ch);
    $elapsed = (int)round(microtime(true) - $started);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    $text = '';
    $finish = '';
    $reasoning = 0;
    if (is_string($body) && $body !== '') {
        $decoded = json_decode($body, true);
        $text = trim((string)($decoded['choices'][0]['message']['content'] ?? ''));
        $finish = (string)($decoded['choices'][0]['finish_reason'] ?? '');
        $reasoning = (int)($decoded['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0);
    }

    if ($err !== '') {
        $detail = 'Could not reach NVIDIA: ' . substr($err, 0, 80);
    } elseif ($status === 401 || $status === 403) {
        $detail = 'NVIDIA rejected the credential (401/403). Invalid, expired or revoked.';
    } elseif ($status === 429) {
        $detail = 'Rate limited (429). The key is valid but over quota right now.';
    } elseif ($status !== 200) {
        $detail = 'NVIDIA returned HTTP ' . $status . '.';
    } elseif ($text === '') {
        // The specific failure this endpoint exists to catch: HTTP 200, valid
        // key, no answer. Almost always a token budget consumed by reasoning.
        $detail = 'NVIDIA accepted the request but returned no text'
            . ($finish !== '' ? " (finish_reason=$finish" : '')
            . ($reasoning > 0 ? ", {$reasoning} reasoning tokens" : '')
            . ($finish !== '' || $reasoning > 0 ? ')' : '')
            . '. Raise the token budget or use a non-reasoning model.';
    } else {
        $detail = 'Live completion succeeded.';
    }

    $ok = $status === 200 && $text !== '';

    $save = db()->prepare('UPDATE app_settings SET last_status = ? WHERE setting_key = ?');
    $save->execute([substr(($ok ? 'OK ' : 'FAIL ') . $detail, 0, 160), 'nvidia_api_key']);

    json([
        'ok' => $ok,
        'status' => $status,
        'detail' => $detail,
        'model' => $model,
        'elapsedMs' => $elapsed * 1000,
        // The model's own reply, so an operator can see it genuinely answered.
        // Truncated hard: this is a health probe, not a content preview.
        'sample' => $text === '' ? null : substr($text, 0, 120),
        'reasoningTokens' => $reasoning,
    ]);
}



function routeAdmin(string $method, array $segments): void
{
    // Shared admin gate — re-checks users.is_admin in the DB on every request
    // (audit A-03). This dispatcher previously trusted the isAdmin JWT claim
    // directly, which kept a demoted admin in for the token's whole life.
    $user = requireAdminUser();

    $action = $segments[0] ?? null;

    // ── AI credential / runtime settings ────────────────────────────────────
    // Checked before the generic branches below. These are the only endpoints
    // that touch app_settings, and there is deliberately no "read the value"
    // route — status reports presence and provenance only.
    if ($action === 'ai-settings' && ($segments[1] ?? null) === null) {
        if ($method === 'GET') { adminAiSettingsStatus(); return; }
        if ($method === 'PUT' || $method === 'POST') { adminAiSettingsUpdate(); return; }
    }
    if ($method === 'POST' && $action === 'ai-settings' && ($segments[1] ?? null) === 'verify') {
        adminAiSettingsVerify();
        return;
    }

    // ── Site behaviour settings (Admin → Settings) ────────────────────────
    if ($action === 'site-settings' && ($segments[1] ?? null) === null) {
        if ($method === 'GET') { adminSiteSettingsStatus(); return; }
        if ($method === 'PUT' || $method === 'POST') { adminSiteSettingsUpdate(); return; }
    }

    // Audit trail — immutable, read-only.
    if ($method === 'GET' && $action === 'audit') { adminAuditList(); return; }

    // Matchmaker profile submissions queue.
    if ($action === 'matchmaker') {
        array_shift($segments);
        routeAdminMatchmaker($method, $segments);
        return;
    }

    // Admin webmail — read-only mailbox reader (routes/admin_mail.php).
    if ($action === 'mail') {
        array_shift($segments);
        routeAdminMail($method, $segments);
        return;
    }

    // GET /api/admin/users/:id/photo — admin views a member's profile photo
    // (2026-12-16, Syed's order: admin can see every member's photo, admin
    // only and only in the admin panel). Bypasses the member-facing tier
    // gate on purpose; requireAdminUser() at the top of routeAdmin is the
    // protection, and locked-photo views are audit-logged in the handler.
    // This branch MUST precede the plain users-list branch below: that
    // branch matches any GET with action=users and would swallow the
    // photo path (the same trap the verifications file branch documents).
    if ($method === 'GET' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'photo') {
        adminUserPhotoServe((string)$segments[1]);
        return;
    }

    // Member search with pagination. The old adminUsers() returned a flat
    // LIMIT 100 list with no way to find anybody and no way to page.
    if ($method === 'GET' && $action === 'users') { adminUsers(); return; }
    // Deleted profiles — why members left, newest first.
    if ($method === 'GET' && $action === 'deleted-profiles') { adminDeletedProfiles(); return; }
    if ($method === 'GET' && $action === 'user' && ($segments[1] ?? null) !== null) {
        adminUserDetail((string)$segments[1]);
        return;
    }

    // The file branch must come before the plain list branch: /verifications
    // alone and /verifications/:id/file both start with action=verifications.
    if ($method === 'GET' && $action === 'verifications' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'file') {
        adminVerificationFile((string)$segments[1]);
        return;
    }
    if ($method === 'GET' && $action === 'verifications') { adminVerificationsList(); return; }
    // POST /verifications/purge-expired — must precede the /:id branch.
    if ($method === 'POST' && $action === 'verifications' && ($segments[1] ?? null) === 'purge-expired') {
        adminPurgeExpiredVerifications();
        return;
    }
    if ($method === 'POST' && $action === 'verifications' && ($segments[1] ?? null) === 'bulk'
        && ($segments[2] ?? null) === null) {
        // POST /api/admin/verifications/bulk — the collection form. This is the
        // contract the queue UI calls. It must be tested BEFORE the /:id branch
        // below, otherwise "bulk" is read as a verification id.
        adminVerificationBulk();
        return;
    }
    // Accepts both POST /verifications/bulk and the legacy POST /verifications/:id/bulk.
// The id slot was only ever a placeholder, which meant the endpoint could not
// be called without inventing a throwaway id — a trap for anyone wiring a new
// client against it.
    if ($method === 'POST' && $action === 'verifications' && ($segments[1] ?? null) !== null) {
        $verb = strtolower((string)($segments[2] ?? ''));
        if ($segments[1] === 'bulk') { adminVerificationBulk(); return; }
        if ($verb === 'bulk') { adminVerificationBulk(); return; }
        if ($verb === 'approve') { adminApproveVerification((string)$segments[1]); return; }
        if ($verb === 'reject')  { adminRejectVerification((string)$segments[1]); return; }
    }
    if ($method === 'GET' && $action === 'overview') { adminOverview(); return; }
    if ($method === 'GET' && $action === 'recent-signups') { adminRecentSignups(); return; }
    if ($method === 'GET' && $action === 'health') { adminHealth(); return; }
    if ($method === 'GET' && $action === 'analytics') { adminAnalytics(); return; }
    if ($method === 'GET' && $action === 'engagement') { adminEngagement(); return; }
    if ($method === 'GET' && $action === 'photo-lift') { adminPhotoLift(); return; }
    if ($method === 'GET' && $action === 'seo') { adminSeoAnalytics(); return; }
    if ($method === 'GET' && $action === 'events') { adminClientEvents(); return; }
    if ($method === 'GET' && $action === 'leads') { adminLeads(); return; }
    if ($method === 'GET' && $action === 'queue') { adminModerationQueue(); return; }
    if ($method === 'GET' && $action === 'verification-queue') { adminVerificationQueue(); return; }
    // POST /verify/bulk — segments are ['verify', 'bulk'], so the verb is at
// index 1, not 2. Tested against index 2 it silently fell through to the 404.
    if ($method === 'POST' && $action === 'verify' && ($segments[1] ?? null) === 'bulk'
        && ($segments[2] ?? null) === null) {
        adminVerifyBulk();
        return;
    }
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'verify') {
        adminVerifyOne((string)$segments[1]);
        return;
    }
    if ($method === 'GET' && $action === 'funnel') { adminFunnel(); return; }
    // Stuck-user one-click nudges + manual cost ledger (2026-12-14).
    if ($action === 'nudges' && ($segments[1] ?? null) === null) {
        if ($method === 'GET') { adminNudgesSummary(); return; }
        if ($method === 'POST') { adminNudgesSend(); return; }
    }
    if ($action === 'costs') {
        if ($method === 'GET' && ($segments[1] ?? null) === null) { adminCostsList(); return; }
        if ($method === 'POST' && ($segments[1] ?? null) === null) { adminCostsCreate(); return; }
        if ($method === 'DELETE' && ($segments[1] ?? null) !== null) { adminCostsDelete((string)$segments[1]); return; }
    }
    if ($method === 'GET' && $action === 'wali') { adminWaliLinks(); return; }
    if ($method === 'POST' && $action === 'wali' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'revoke') { adminWaliRevoke((string)$segments[1]); return; }
    if ($method === 'GET' && $action === 'reports') { adminReports(); return; }
    if ($method === 'POST' && $action === 'reports' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'action') {
        adminReportAction((string)$segments[1]);
        return;
    }
    if ($method === 'POST' && $action === 'reports' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'dismiss') {
        adminReportDismiss((string)$segments[1]);
        return;
    }
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'role') {
        adminSetRole((string)$segments[1]);
        return;
    }
    // POST /api/admin/users/:id/unblock — reverse a moderation block set by
    // report "action" (profiles.is_blocked = 1). Idempotent.
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'unblock') {
        adminUnblockUser((string)$segments[1]);
        return;
    }
    // POST /api/admin/users/:id/block — ban a member from the platform.
    // Sets profiles.is_blocked = 1, which hides them from browse, search,
    // favourites and messaging everywhere visibleProfile() is used.
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'block') {
        adminBlockUser((string)$segments[1]);
        return;
    }
    // POST /api/admin/users/:id/verify-email — mark a member's email as
    // verified from the admin portal (e.g. they confirmed via another
    // channel, or the verification mail never arrived).
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'verify-email') {
        adminVerifyEmail((string)$segments[1]);
        return;
    }
    // POST /api/admin/users/:id/message { subject, body } — email a member a
    // custom message from the admin portal (e.g. warn about incorrect
    // profile data). Recorded in the audit trail only when delivery succeeds.
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'message') {
        adminMessageUser((string)$segments[1]);
        return;
    }
    // POST /api/admin/users/:id/photo — admin uploads a member's profile photo.
    // Same validation pipeline as the member photoUpload(); the file lands in
    // the member's own photo dir and profiles.photo_url is updated.
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'photo') {
        adminUserPhoto((string)$segments[1]);
        return;
    }

    // PATCH /api/admin/users/:id — edit a member's name, photo and details.
    if ($method === 'PATCH' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === null) {
        adminUpdateUser((string)$segments[1]);
        return;
    }
    // GET /api/admin/junk-profiles — Phase 5.2 junk-data cleanup TOOLING:
    // lists candidate junk profiles for a human admin to review. Marking
    // goes through the audited POST /users/:id/test endpoint below —
    // this tool NEVER deletes and never marks anything itself.
    if ($method === 'GET' && $action === 'junk-profiles') {
        adminJunkProfiles();
        return;
    }
    // POST /api/admin/users/:id/test — mark/unmark an account as test
    // (P2, 2026-11-23: the flag existed but only code migrations could set
    // it, which is why QA accounts polluted counts for weeks).
    if ($method === 'POST' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'test') {
        adminSetTestFlag((string)$segments[1]);
        return;
    }
    // DELETE /api/admin/users/:id — permanently delete a member (P2).
    if ($method === 'DELETE' && $action === 'users' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === null) {
        adminDeleteUser((string)$segments[1]);
        return;
    }
    // POST /api/admin/leads/delete — remove one guest lead.
    if ($method === 'POST' && $action === 'leads' && ($segments[1] ?? null) === 'delete') {
        adminLeadDelete();
        return;
    }
    // POST /api/admin/leads/digest — send the guest-lead digest now (Phase 6.3).
    if ($method === 'POST' && $action === 'leads' && ($segments[1] ?? null) === 'digest') {
        adminLeadsDigest();
        return;
    }

    json(['error' => 'Admin endpoint not found'], 404);
}

function adminVerificationsList(): void
{
    $status = $_GET['status'] ?? 'pending';
    if (!in_array($status, ['pending', 'approved', 'rejected'], true)) {
        $status = 'pending';
    }

    $stmt = db()->prepare(
        'SELECT v.id, v.kind, v.status, v.created_at, v.reviewed_at, v.review_note,
                u.email AS member_email, u.verification_status AS account_status,
                p.display_name AS member_name, p.is_verified AS account_badge
           FROM verifications v
           JOIN users u ON u.id = v.user_id
           LEFT JOIN profiles p ON p.user_id = v.user_id
          WHERE v.status = ? AND v.kind IN (\'selfie\', \'id_document\')
          ORDER BY v.created_at ASC LIMIT 200'
    );
    $stmt->execute([$status]);
    $rows = $stmt->fetchAll();

    // Counts for every tab, not just the active one. An "Approved (14)" tab is
    // how an operator discovers what they did last week.
    $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
    try {
        foreach (db()->query('SELECT status, COUNT(*) AS n FROM verifications WHERE kind IN (\'selfie\', \'id_document\') GROUP BY status')->fetchAll() as $r) {
            if (isset($counts[(string)$r['status']])) {
                $counts[(string)$r['status']] = (int)$r['n'];
            }
        }
    } catch (Throwable) {
        // Counts stay at zero if the query fails; the list still renders.
    }

    // The reviewer has to actually see the submission to judge it, so give the
    // UI the file URL instead of making it construct one from the id.
    foreach ($rows as &$r) {
        $r['file_url'] = '/api/admin/verifications/' . rawurlencode((string)$r['id']) . '/file';
    }
    unset($r);

    // Pending-upload purge visibility (2026-12-14): unreviewed ID/selfie
    // files expire after the TTL below; the queue shows how many are
    // already past it and how old the oldest pending upload is, so the
    // purge is never a surprise. Approved/rejected files already died
    // at review time and are never touched by the sweep.
    $purge = ['ttlDays' => verificationPendingTtlDays(), 'pendingExpired' => 0, 'oldestPendingDays' => null];
    try {
        $stmt = db()->prepare(
            "SELECT COUNT(*) AS expired,
                    DATEDIFF(UTC_TIMESTAMP(), MIN(created_at)) AS oldest_days
               FROM verifications
              WHERE status = 'pending' AND kind IN ('selfie', 'id_document')"
        );
        $stmt->execute();
        $agg = $stmt->fetch() ?: [];
        $purge['oldestPendingDays'] = isset($agg['oldest_days']) && $agg['oldest_days'] !== null ? (int)$agg['oldest_days'] : null;
        $stmt = db()->prepare(
            "SELECT COUNT(*) AS n FROM verifications
              WHERE status = 'pending' AND kind IN ('selfie', 'id_document')
                AND storage_path <> '' AND storage_path <> 'account-review'
                AND created_at < UTC_TIMESTAMP() - INTERVAL ? DAY"
        );
        $stmt->bindValue(1, $purge['ttlDays'], PDO::PARAM_INT);
        $stmt->execute();
        $purge['pendingExpired'] = (int)($stmt->fetch()['n'] ?? 0);
    } catch (Throwable) { /* visibility is advisory */ }

    // Phase 1.2: the named sub-counts from the ONE verification function
    // ride along, so this page's "Approved" numbers and every other
    // surface's verified counts share one source.
    json(['rows' => $rows, 'counts' => $counts, 'purge' => $purge, 'verification' => verificationCounts()]);
}

// Delete a reviewed verification document and clear its path (2026-11-10,
// external-audit fixes). The privacy policy promises ID documents are not
// retained once a review is complete — the row + decision + note stay as
// the audit record, but the file itself is gone. 'account-review' rows
// never had a file; they are a no-op.
function deleteVerificationFile(string $path, string $verificationId): void
{
    if ($path === '' || $path === 'account-review') return;
    try {
        $base = trim((string)(getenv('UPLOAD_DIR') ?: (__DIR__ . '/../uploads')));
        $realBase = realpath($base) ?: $base;
        $realFile = realpath($path) ?: '';
        if ($realFile !== '' && $realBase !== '' && strncmp($realFile, $realBase, strlen($realBase)) === 0) {
            @unlink($realFile);
        }
        db()->prepare("UPDATE verifications SET storage_path = '' WHERE id = ?")->execute([$verificationId]);
    } catch (Throwable $e) {
        error_log('[api] verification file delete failed: ' . substr($e->getMessage(), 0, 120));
    }
}

function adminApproveVerification(string $verificationId): void
{
    $admin = requireAuthUser();
    $payload = requestJson();
    $note = sanitizeText((string)($payload['note'] ?? ''), 500) ?: null;

    // Guard first (only pending rows are reviewable), then update, then flip badge.
    $probe = db()->prepare("SELECT user_id, kind, storage_path FROM verifications WHERE id = ? AND status = 'pending' LIMIT 1");
    $probe->execute([$verificationId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Submission not found or already reviewed.', 404);
    }
    // Two-tier badge: the row's kind (selfie|id_document) decides which badge
    // the member earns. Whitelisted — a stray kind value must never reach the
    // public profile payload.
    $kind = (string)($row['kind'] ?? '');
    if (!in_array($kind, ['selfie', 'id_document'], true)) {
        error_log('[api] verification approved with unexpected kind: ' . substr($kind, 0, 32));
        $kind = 'selfie';
    }

    db()->prepare("UPDATE verifications SET status = 'approved', reviewed_by = ?, reviewed_at = UTC_TIMESTAMP(), review_note = ? WHERE id = ?")
        ->execute([$admin['uid'], $note, $verificationId]);
    // Retention (2026-11-10): the privacy policy promises ID documents are
    // not retained once reviewed. Delete the encrypted file and clear the
    // path — the row + decision + note stay as the audit record.
    deleteVerificationFile((string)($row['storage_path'] ?? ''), $verificationId);
    // Badge follows the table (syncVerificationBadge): the CASE rule that
    // kept an existing ID badge when a later selfie was approved now lives
    // there, so every decide path derives the badge the same way.
    syncVerificationBadge((string)$row['user_id']);

    auditLog('verification.approved', 'verification', $verificationId, [
        'userId' => (string)$row['user_id'],
        'kind' => $kind,
        'note' => $note,
    ]);

    json(['ok' => true, 'verified' => true, 'verifiedKind' => $kind]);
}

function adminRejectVerification(string $verificationId): void
{
    $admin = requireAuthUser();
    $payload = requestJson();
    $note = sanitizeText((string)($payload['note'] ?? ''), 500)
        ?: 'Photo was not clear enough — please resubmit.';

    $probe = db()->prepare("SELECT id, user_id, storage_path FROM verifications WHERE id = ? AND status = 'pending' LIMIT 1");
    $probe->execute([$verificationId]);
    $verif = $probe->fetch();
    if (!$verif) {
        je('Submission not found or already reviewed.', 404);
    }

    db()->prepare("UPDATE verifications SET status = 'rejected', reviewed_by = ?, reviewed_at = UTC_TIMESTAMP(), review_note = ? WHERE id = ?")
        ->execute([$admin['uid'], $note, $verificationId]);

    // Retention (2026-11-10): same as approve — the file is deleted on
    // review and the member resubmits a fresh document if they try again.
    deleteVerificationFile((string)($verif['storage_path'] ?? ''), $verificationId);

    // Revocation: the badge follows whatever approved record remains, or
    // clears when none does. The derivation lives in syncVerificationBadge
    // — previously the badge, once flipped, survived every rejection
    // forever; an approved ID document outranks an approved selfie when
    // both exist, and an account-only approval never earns a document tier.
    syncVerificationBadge((string)$verif['user_id']);

    auditLog('verification.rejected', 'verification', $verificationId, ['note' => $note, 'userId' => (string)$verif['user_id']]);

    json(['ok' => true]);
}

function adminVerificationFile(string $verificationId): void
{
    $stmt = db()->prepare('SELECT storage_path FROM verifications WHERE id = ? LIMIT 1');
    $stmt->execute([$verificationId]);
    $row = $stmt->fetch();
    if (!$row) {
        je('Not found.', 404);
    }

    // Defense in depth: never serve anything outside UPLOAD_DIR even if a path
    // in the DB were tampered with (parity with routes/admin.js).
    $path = (string)$row['storage_path'];
    // Reviewed rows have their file deleted (retention: not retained once
    // reviewed) and storage_path cleared to '' — that is a missing file,
    // not a forbidden one.
    if ($path === '' || $path === 'account-review') {
        je('File missing on disk.', 404);
    }
    $base = trim((string)(getenv('UPLOAD_DIR') ?: (__DIR__ . '/../uploads')));
    $realBase = realpath($base) ?: $base;
    $realFile = realpath($path) ?: $path;

    if ($realBase === '' || $realFile === '' || strncmp($realFile, $realBase, strlen($realBase)) !== 0) {
        je('Forbidden.', 403);
    }
    if (!is_file($realFile)) {
        je('File missing on disk.', 404);
    }

    // Read-view audit (2026-12-14): viewing an identity document is
    // itself a sensitive read, so the audit row is written BEFORE the
    // content is decrypted/returned — a view that happened is always
    // attributable, even if the stream then fails.
    auditLog('verification.file_viewed', 'verification', $verificationId, []);
    // Decrypt in memory, then stream. The plaintext never touches disk and is
    // never cached: no-store on every response, and admins are the only readers.
    $plain = decBytesAtRest((string)@file_get_contents($realFile));
    if ($plain === '') {
        je('Could not decrypt this file.', 500);
    }

    header('Content-Type: image/jpeg');
    header('Content-Length: ' . strlen($plain));
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    echo $plain;
    exit;
}
function adminOverview(): void
{
    // One definition of "real" (2026-11-11 sweep fix) — the adminAnalytics()
    // one: not admin, not test, not a seeder account, profile not seeded.
    // totalMembers used to count every non-test user (206, most of them
    // seeder accounts) and activeProfiles every non-blocked profile, so
    // the dashboard's headline numbers described accounts no real person
    // owns. totalMembers is now the real-member total; activeProfiles is
    // the analytics funnel's "visible" step: real members whose finished
    // profile is actually showing in browse.
    // Phase 1.1: the canonical predicate + join from lib/db.php — this
    // function no longer hand-rolls its own copy.
    $real = realMemberPredicate();
    $joinP = realMemberJoin();
    $finished = "TRIM(COALESCE(p.city, '')) <> '' AND TRIM(COALESCE(p.country, '')) <> '' AND TRIM(COALESCE(p.bio, '')) <> '' AND TRIM(COALESCE(p.expectations, '')) <> ''";
    // Avg completeness + response rate (2026-12-14 P1): computed, with
    // labelled denominators, replacing the hard-coded "Not tracked".
    // Completeness uses the SAME weights as userCompleteness()
    // (email 20, location 20, bio 20, photo 10, depth 15, prefs 15)
    // averaged over real members only. Response rate is returned
    // interests / all interests where BOTH sides are real members —
    // seeded recipients are excluded, so interest sent to a seeded
    // profile (which can never reciprocate) cannot drag it down.
    // Declined/withdrawn interests are deleted rows, so the rate reads
    // high; the dashboard label says so.
    $depth = "(TRIM(COALESCE(p.education_field,''))<>'') + (TRIM(COALESCE(p.education_institution,''))<>'')"
        . " + (TRIM(COALESCE(p.employer,''))<>'') + (TRIM(COALESCE(p.residency_status,''))<>'')"
        . " + (TRIM(COALESCE(p.build,''))<>'') + (TRIM(COALESCE(p.hobbies,''))<>'')"
        . " + (TRIM(COALESCE(p.convert_status,''))<>'')";
    $prefs = "(p.pref_age_min IS NOT NULL OR p.pref_age_max IS NOT NULL"
        . " OR p.pref_height_min_cm IS NOT NULL OR p.pref_height_max_cm IS NOT NULL"
        . " OR TRIM(COALESCE(p.pref_education,''))<>'' OR TRIM(COALESCE(p.pref_location,''))<>''"
        . " OR TRIM(COALESCE(p.pref_must_haves,''))<>'')";
    $score = "(u.email_verified = 1) * 20"
        . " + (TRIM(COALESCE(p.city,''))<>'' AND TRIM(COALESCE(p.country,''))<>'') * 20"
        . " + (TRIM(COALESCE(p.bio,''))<>'' OR TRIM(COALESCE(p.about_family,''))<>'') * 20"
        . " + (TRIM(COALESCE(p.photo_url,''))<>'') * 10"
        . " + (({$depth}) >= 3) * 15"
        . " + ({$prefs}) * 15";
    $compRow = db()->query("SELECT COUNT(*) AS n, AVG({$score}) AS avg_score FROM users u {$joinP} WHERE {$real}")->fetch();
    $compN = (int)($compRow['n'] ?? 0);
    $realSide = static fn(string $col): string => realMemberExistsSql($col);
    $respRow = db()->query(
        'SELECT COUNT(*) AS n, SUM(EXISTS (SELECT 1 FROM interests r WHERE r.from_user_id = i.to_user_id AND r.to_user_id = i.from_user_id)) AS responded'
        . ' FROM interests i WHERE ' . $realSide('i.from_user_id') . ' AND ' . $realSide('i.to_user_id')
    )->fetch();
    $respN = (int)($respRow['n'] ?? 0);
    $responded = (int)($respRow['responded'] ?? 0);
    // Phase 1.1: messagesToday and the community counts get the SAME
    // both-sides real filter their 7d/30d siblings in adminAnalytics()
    // already use — the raw messages/posts/replies tables also hold test,
    // seeded and admin threads. Community rows with author_id NULL are
    // team/system posts (the Phase 0 honesty rule) and still count.
    $messagesToday = (int)db()->query(
        'SELECT COUNT(*) AS n FROM messages m JOIN conversations c ON c.id = m.conversation_id
          WHERE m.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)
            AND ' . $realSide('c.user_a') . ' AND ' . $realSide('c.user_b')
    )->fetch()['n'];
    $communityPosts = (int)db()->query(
        'SELECT COUNT(*) AS n FROM posts po WHERE po.is_hidden = 0
           AND (po.author_id IS NULL OR ' . $realSide('po.author_id') . ')'
    )->fetch()['n'];
    $repliesThisWeek = (int)db()->query(
        'SELECT COUNT(*) AS n FROM replies r WHERE r.is_hidden = 0
           AND r.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)
           AND (r.author_id IS NULL OR ' . $realSide('r.author_id') . ')'
    )->fetch()['n'];
    $blog = blogCounts();
    // Phase 1.1 reconciliation line: real + seeded + test + admin must
    // equal total users, so any future definition drift is visible at a
    // glance on the dashboard instead of being discovered by a member.
    $recon = ['real' => 0, 'seeded' => 0, 'test' => 0, 'admin' => 0, 'total' => 0, 'balanced' => false];
    try {
        $recon['real'] = (int)db()->query("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real}")->fetch()['n'];
        $recon['seeded'] = (int)db()->query(
            "SELECT COUNT(*) AS n FROM users u {$joinP} WHERE u.is_admin = 0 AND u.is_test = 0 AND (u.email LIKE 'seeded-%' OR COALESCE(p.is_seeded, 0) = 1)"
        )->fetch()['n'];
        $recon['test'] = (int)db()->query('SELECT COUNT(*) AS n FROM users WHERE is_test = 1 AND is_admin = 0')->fetch()['n'];
        $recon['admin'] = (int)db()->query('SELECT COUNT(*) AS n FROM users WHERE is_admin = 1')->fetch()['n'];
        $recon['total'] = (int)db()->query('SELECT COUNT(*) AS n FROM users')->fetch()['n'];
        $recon['balanced'] = ($recon['real'] + $recon['seeded'] + $recon['test'] + $recon['admin']) === $recon['total'];
    } catch (Throwable) { /* advisory line only */ }

    // Phase 6.1: the dashboard's 7/30/90-day range buttons must change real
    // numbers, not just redraw the chart. The KPI cards above are
    // fixed-window by their labels (24h / 7d), so the range drives its own
    // honestly-labelled strip: new real members, messages and interests
    // inside the selected window, both-sides-real like every other count.
    $rangeParam = (string)($_GET['range'] ?? '30d');
    $rangeDays = ['7d' => 7, '30d' => 30, '90d' => 90][$rangeParam] ?? 30;
    $rangeStats = null;
    try {
        $rangeStats = [
            'days' => $rangeDays,
            'newMembers' => (int)db()->query(
                "SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND u.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$rangeDays} DAY)"
            )->fetch()['n'],
            'messages' => (int)db()->query(
                "SELECT COUNT(*) AS n FROM messages m JOIN conversations c ON c.id = m.conversation_id
                  WHERE m.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$rangeDays} DAY)
                    AND " . $realSide('c.user_a') . ' AND ' . $realSide('c.user_b')
            )->fetch()['n'],
            'interests' => (int)db()->query(
                "SELECT COUNT(*) AS n FROM interests i
                  WHERE i.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$rangeDays} DAY)
                    AND " . $realSide('i.from_user_id') . ' AND ' . $realSide('i.to_user_id')
            )->fetch()['n'],
        ];
    } catch (Throwable) { /* advisory strip only */ }

    // COUNT(*) comes back as a string from MySQL — cast for numeric parity.
    json([
        'rangeStats' => $rangeStats,
        'avgCompleteness' => $compN > 0 ? ['pct' => (int)round((float)$compRow['avg_score']), 'n' => $compN] : null,
        'responseRate' => $respN > 0 ? ['pct' => (int)round($responded * 100 / $respN), 'responded' => $responded, 'n' => $respN] : null,
        'totalMembers' => $recon['real'],
        'activeProfiles' => (int)db()->query("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND {$finished} AND p.visibility <> 'private'")->fetch()['n'],
        'messagesToday' => $messagesToday,
        // Phase 1.3: dashboard "Live Posts" is the BLOG count from the one
        // blogCounts() query (it previously counted community posts while
        // linking to the blog Content desk). The community count keeps its
        // own honestly-labelled field.
        'livePosts' => $blog['published'],
        'blogCounts' => $blog,
        'communityPosts' => $communityPosts,
        'repliesThisWeek' => $repliesThisWeek,
        'openReports' => (int)db()->query("SELECT COUNT(*) AS n FROM reports WHERE status = 'open'")->fetch()['n'],
        // Phase 1.2: named verification sub-counts from the one function.
        'verification' => verificationCounts(),
        'reconciliation' => $recon,
    ]);
}

/**
 * GET /api/admin/recent-signups — the newest accounts, WITH anomaly flags
 * (Phase 6.3). The dashboard used to have no signup list at all, and the
 * members list shows rows raw: a 99-year-old "member" or the fifth
 * account with the same name looked like every other row. Flags are
 * computed here, once: age outliers (under 18 or over 80, from DOB when
 * present, else the profile's stated age) and duplicate-name clusters
 * (the same normalised display name on 2+ accounts site-wide). Nothing
 * is hidden or removed — the flag is a prompt to look, not a verdict.
 */
function adminRecentSignups(): void
{
    requireAdminUser();
    $limit = max(1, min(50, (int)($_GET['limit'] ?? 15)));
    try {
        $rows = db()->query(
            "SELECT u.id, u.email, u.display_name, u.created_at, u.date_of_birth,
                    u.is_test, u.email_verified, p.age AS profile_age, p.is_seeded AS profile_seeded
               FROM users u
               LEFT JOIN profiles p ON p.user_id = u.id
              WHERE u.is_admin = 0
              ORDER BY u.created_at DESC
              LIMIT {$limit}"
        )->fetchAll();
        // Duplicate-name clusters are site-wide, not just within this page:
        // a name is a cluster when 2+ accounts carry it at all.
        $dupes = [];
        foreach (db()->query(
            "SELECT LOWER(TRIM(display_name)) AS k, COUNT(*) AS n FROM users
              WHERE is_admin = 0 AND TRIM(COALESCE(display_name, '')) <> ''
              GROUP BY k HAVING n >= 2"
        )->fetchAll() as $d) {
            $dupes[(string)$d['k']] = (int)$d['n'];
        }
    } catch (Throwable $e) {
        error_log('[admin] recent signups failed: ' . substr($e->getMessage(), 0, 120));
        json(['rows' => [], 'error' => 'recent signups unavailable']);
    }
    $out = [];
    foreach ($rows as $r) {
        $age = null;
        $dob = (string)($r['date_of_birth'] ?? '');
        if ($dob !== '' && $dob !== '0000-00-00') {
            $ts = strtotime($dob);
            if ($ts !== false) $age = (int)floor((time() - $ts) / 31557600);
        }
        if ($age === null && ($r['profile_age'] ?? null) !== null) {
            $age = (int)$r['profile_age'];
        }
        $flags = [];
        if ($age !== null && $age < 18) $flags[] = ['kind' => 'age_under_18', 'label' => "Age {$age} — under 18"];
        if ($age !== null && $age > 80) $flags[] = ['kind' => 'age_over_80', 'label' => "Age {$age} — over 80"];
        $nameKey = strtolower(trim((string)($r['display_name'] ?? '')));
        if ($nameKey !== '' && isset($dupes[$nameKey])) {
            $flags[] = ['kind' => 'duplicate_name', 'label' => "Name on {$dupes[$nameKey]} accounts"];
        }
        if (!empty($r['is_test'])) $flags[] = ['kind' => 'test', 'label' => 'Test account'];
        if (!empty($r['profile_seeded'])) $flags[] = ['kind' => 'seeded', 'label' => 'Seeded profile'];
        $out[] = [
            'id' => (string)$r['id'],
            'displayName' => (string)($r['display_name'] ?? ''),
            'email' => (string)($r['email'] ?? ''),
            'createdAt' => (string)($r['created_at'] ?? ''),
            'age' => $age,
            'emailVerified' => !empty($r['email_verified']),
            'flags' => $flags,
        ];
    }
    json(['rows' => $out]);
}

/**
 * Data health: the signal that 48 of 61 profiles were test shells went unnoticed
 * for weeks because no admin screen surfaced it.
 *
 * The banner is the early-warning system. It reports what is actually in the
 * database — never a rounded-up or reassuring figure — so an operator sees the
 * same number a visitor would.
 */
function adminHealth(): void
{
    $rows = db()->query(
        'SELECT p.user_id, p.display_name, p.city, p.profession, p.visibility, p.is_seeded,
                u.id AS owner_id, u.is_test AS owner_test, u.is_admin AS owner_admin, u.email AS owner_email
           FROM profiles p
           LEFT JOIN users u ON u.id = p.user_id'
    )->fetchAll();

    // "Real" is the adminAnalytics() definition (2026-11-11 sweep fix):
    // the profile belongs to a real member — owner not an admin, not a
    // test account, not a seeder account, and the profile itself not
    // seeded. This banner used to count every non-shell profile (205,
    // seeded rows included) while analytics counted real members (50) —
    // two admin screens quoting two different "real" numbers. The owner
    // row must also EXIST: orphan profile rows whose account was deleted
    // (3 on first live check) passed the LEFT JOIN with NULL owner fields
    // and inflated this count above the member total.
    $real = array_values(array_filter($rows, static fn(array $r): bool =>
        ($r['owner_id'] ?? null) !== null
        && (int)($r['owner_admin'] ?? 0) === 0
        && (int)($r['owner_test'] ?? 0) === 0
        && !((str_starts_with((string)($r['owner_email'] ?? ''), 'seeded-') && str_ends_with((string)($r['owner_email'] ?? ''), '@shiarishta.com')))
        && (int)($r['is_seeded'] ?? 0) === 0
    ));
    // Test shells hidden from browse — ONE definition (2026-11-11 sweep
    // fix), shared with profilesStats(): owner account flagged is_test OR
    // profile matches the shell patterns. This endpoint used to count
    // pattern-shells over ALL profiles (50) while the public stats counted
    // them only over non-test owners (7); both now count the same set.
    // Dec 18 fix batch (item 13): the count is ALSO split into its two
    // components, because the dashboard reconciliation line counts flagged
    // ACCOUNTS (users.is_test = 1) while this panel counts hidden PROFILES
    // (flagged ∪ pattern-matched) — the two numbers disagreed (52 vs 57)
    // and read as a contradiction. They are different sets by design; the
    // message below now says so in plain words and names the gap, which is
    // exactly the unflagged-QA backlog item 12 closes at the source.
    $shells = 0;
    $shellsFlagged = 0;
    $shellsPatternOnly = 0;
    foreach ($rows as $r) {
        $flagged = !empty($r['owner_test']);
        if ($flagged || isTestShellRow($r)) {
            $shells++;
            if ($flagged) $shellsFlagged++;
            else $shellsPatternOnly++;
        }
    }

    // A profile that is browsable but has nothing in it is the other half of
    // the problem: a wall of blanks reads exactly like a wall of junk.
    $incomplete = 0;
    foreach ($real as $r) {
        if (trim((string)($r['city'] ?? '')) === '' || trim((string)($r['profession'] ?? '')) === '') {
            $incomplete++;
        }
    }
    // Phase 1.2: the dashboard banner reads from the ONE verification
    // count function (real members, named sub-counts) — the same source
    // as Verify Accounts / ID Verifications / Analytics.
    $vc = verificationCounts();
    $verified = $vc['documentVerified'];

    // A visible shell is worth an operator's attention; a hidden one is not.
    // Severity is deliberately driven by what a member would actually see.
    $level = 'ok';
    $messages = [];
    if ($shells > 0) {
        $level = 'warn';
        $messages[] = sprintf(
            '%d test-shell profile%s hidden from the public directory: %d on accounts flagged as test, %d matching QA name patterns whose accounts are not flagged yet. (The reconciliation line counts flagged accounts; this panel counts hidden profiles — the difference is the unflagged-pattern group.)',
            $shells,
            $shells === 1 ? '' : 's',
            $shellsFlagged,
            $shellsPatternOnly
        );
    }
    if ($incomplete > 0) {
        $level = $level === 'ok' ? 'info' : $level;
        $messages[] = sprintf(
            '%d real profile%s missing a city or profession.',
            $incomplete,
            $incomplete === 1 ? '' : 's'
        );
    }
    if ($verified === 0 && count($real) > 0) {
        $level = $level === 'ok' ? 'info' : $level;
        $messages[] = 'No approved identity verifications yet — the public badge count reads zero.';
    }
    if ($messages === []) {
        $messages[] = 'No test shells and no incomplete profiles detected.';
    }

    json([
        'level' => $level,
        'realProfiles' => count($real),
        'testShellsHidden' => $shells,
        // Item 13 breakdown: flagged-owner profiles vs pattern-only
        // profiles, so the panel and the reconciliation line can be
        // compared without guessing (see the counting note above).
        'testShellsFlagged' => $shellsFlagged,
        'testShellsPatternOnly' => $shellsPatternOnly,
        'incompleteProfiles' => $incomplete,
        'verified' => $verified,
        'verification' => $vc,
        'messages' => $messages,
    ]);
}

// GET /api/admin/analytics?range=7d|30d|90d — the admin dashboard dataset.
//
// PLAIN RULE FOR THIS ENDPOINT: real people only. Every count below excludes
// seeded profiles, test accounts and admin accounts (the same definition the
// daily member snapshot uses), and every number is counted from the database
// at request time — nothing is hardcoded.
//
// The old memberGrowth chart counted EVERY users row created that day —
// seeded profiles and leftover test accounts included — so it reported test
// accounts as "growth" (on 2026-11-10 it showed 2, and both were leftover
// test accounts). It now counts real signups only and is titled accordingly.
function adminAnalytics(): void
{
    // Ranges (2026-11-15, Batch B #2): last-24h (hourly buckets), 7d,
    // 30d, 90d, all (365d chart window; headline/funnel stay all-time),
    // and custom (?from=YYYY-MM-DD&to=YYYY-MM-DD, New York days).
    $rangeParam = (string)($_GET['range'] ?? '7d');
    $customFrom = trim((string)($_GET['from'] ?? ''));
    $customTo = trim((string)($_GET['to'] ?? ''));
    $range = in_array($rangeParam, ['24h', '7d', '30d', '90d', 'all', 'custom'], true) ? $rangeParam : '7d';
    $days = ['24h' => 1, '7d' => 7, '30d' => 30, '90d' => 90, 'all' => 365, 'custom' => 30][$range];
    $hourly = ($range === '24h');

    // Scalar count via fetchAll only (the routing-test stub has no
    // fetchColumn); any failure degrades to 0 instead of 500ing the page.
    $count = function (string $sql, array $params = []): int {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            return (int)($rows[0]['n'] ?? 0);
        } catch (Throwable) {
            return 0;
        }
    };
    $queryRows = function (string $sql, array $params = []): array {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll();
        } catch (Throwable) {
            return [];
        }
    };

    // REAL member predicate: the canonical one from lib/db.php (Phase 1.1).
    $real = realMemberPredicate();
    $joinP = realMemberJoin();
    // Real-member check for the OTHER side of a relationship (interest
    // partner, conversation partner), given that side's user-id column.
    $partnerReal = fn(string $col): string => realMemberExistsSql($col);
    // Finished profile = the publish-complete set (same four fields the
    // profile publish gate checks: city, country, bio, expectations).
    $finished = "TRIM(COALESCE(p.city, '')) <> '' AND TRIM(COALESCE(p.country, '')) <> '' AND TRIM(COALESCE(p.bio, '')) <> '' AND TRIM(COALESCE(p.expectations, '')) <> ''";

    // "Today" for the admin is the New York day; the database stores UTC, so
    // the day bounds are computed here and passed as UTC datetimes.
    $ny = new DateTimeZone('America/New_York');
    $utc = new DateTimeZone('UTC');
    $asUtc = fn(DateTimeImmutable $d): string => $d->setTimezone($utc)->format('Y-m-d H:i:s');
    $todayNy = (new DateTimeImmutable('now', $ny))->setTime(0, 0, 0);
    $todayStart = $asUtc($todayNy);
    $tomorrowStart = $asUtc($todayNy->modify('+1 day'));
    $yesterdayStart = $asUtc($todayNy->modify('-1 day'));
    $nowUtc = $asUtc(new DateTimeImmutable('now', $ny));

    // ── Headline strip ────────────────────────────────────────────────────
    $signupsToday = $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND u.created_at >= ? AND u.created_at < ?", [$todayStart, $tomorrowStart]);
    $signupsYesterday = $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND u.created_at >= ? AND u.created_at < ?", [$yesterdayStart, $todayStart]);
    $realMembers = $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real}");
    $visitorsToday = $count('SELECT COUNT(DISTINCT visitor_hash) AS n FROM pageviews WHERE created_at >= ? AND created_at < ?', [$todayStart, $tomorrowStart]);
    $pageviewsToday = $count('SELECT COUNT(*) AS n FROM pageviews WHERE created_at >= ? AND created_at < ?', [$todayStart, $tomorrowStart]);
    $interestsToday = $count(
        "SELECT COUNT(*) AS n FROM interests i JOIN users u ON u.id = i.from_user_id {$joinP}
          WHERE {$real} AND i.created_at >= ? AND i.created_at < ?",
        [$todayStart, $tomorrowStart]
    );
    // Phase 1.1: messagesToday gets the same both-sides real filter as
    // messages7d/30d below — the raw messages table also holds test,
    // seeded and admin threads.
    $messagesToday = $count('SELECT COUNT(*) AS n FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.created_at >= ? AND m.created_at < ? AND ' . $partnerReal('c.user_a') . ' AND ' . $partnerReal('c.user_b'), [$todayStart, $tomorrowStart]);
    // Community counts, same discipline: author must be a real member
    // (author_id NULL = team/system post, which still counts).
    $communityPostsToday = $count('SELECT COUNT(*) AS n FROM posts po WHERE po.is_hidden = 0 AND po.created_at >= ? AND po.created_at < ? AND (po.author_id IS NULL OR ' . $partnerReal('po.author_id') . ')', [$todayStart, $tomorrowStart]);
    $communityRepliesToday = $count('SELECT COUNT(*) AS n FROM replies r WHERE r.is_hidden = 0 AND r.created_at >= ? AND r.created_at < ? AND (r.author_id IS NULL OR ' . $partnerReal('r.author_id') . ')', [$todayStart, $tomorrowStart]);

    // ── Funnel (all time, real members) ───────────────────────────────────
    $stepCount = fn(string $extra): int => $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND {$extra}");
    $funnelN = [
        'signups' => $realMembers,
        'verified' => $stepCount('u.email_verified = 1'),
        'finished' => $stepCount($finished),
        'visible' => $stepCount("{$finished} AND p.visibility <> 'private'"),
        'sentInterest' => $stepCount('EXISTS (SELECT 1 FROM interests i WHERE i.from_user_id = u.id)'),
        'mutual' => $stepCount('EXISTS (SELECT 1 FROM interests i1 JOIN interests i2 ON i2.from_user_id = i1.to_user_id AND i2.to_user_id = i1.from_user_id WHERE i1.from_user_id = u.id AND ' . $partnerReal('i1.to_user_id') . ')'),
        'conversation' => $stepCount('EXISTS (SELECT 1 FROM conversations c WHERE (c.user_a = u.id AND ' . $partnerReal('c.user_b') . ') OR (c.user_b = u.id AND ' . $partnerReal('c.user_a') . '))'),
    ];
    $funnelLabels = [
        'signups' => 'Joined (real people)',
        'verified' => 'Confirmed their email',
        'finished' => 'Finished their profile',
        'visible' => 'Visible in browse',
        'sentInterest' => 'Sent at least one interest',
        'mutual' => 'Have a mutual interest',
        'conversation' => 'Have a conversation',
    ];
    $funnelSteps = [];
    $prevN = null;
    foreach ($funnelLabels as $key => $label) {
        $n = $funnelN[$key];
        $funnelSteps[] = [
            'key' => $key,
            'label' => $label,
            'n' => $n,
            'pctOfSignups' => $funnelN['signups'] > 0 ? round($n * 100 / $funnelN['signups'], 1) : 0.0,
            'pctOfPrev' => $prevN === null ? 100.0 : ($prevN > 0 ? round($n * 100 / $prevN, 1) : 0.0),
            'dropFromPrev' => $prevN === null ? 0 : max(0, $prevN - $n),
        ];
        $prevN = $n;
    }

    // ── Engagement health ─────────────────────────────────────────────────
    $interestsTotal = $count('SELECT COUNT(*) AS n FROM interests i WHERE ' . $partnerReal('i.from_user_id') . ' AND ' . $partnerReal('i.to_user_id'));
    $mutualPairs = $count('SELECT COUNT(*) AS n FROM interests i1 JOIN interests i2 ON i2.from_user_id = i1.to_user_id AND i2.to_user_id = i1.from_user_id WHERE i1.from_user_id < i1.to_user_id AND ' . $partnerReal('i1.from_user_id') . ' AND ' . $partnerReal('i1.to_user_id'));
    $conversationsTotal = $count('SELECT COUNT(*) AS n FROM conversations c WHERE ' . $partnerReal('c.user_a') . ' AND ' . $partnerReal('c.user_b'));
    // Messages count only inside real↔real conversations, like every
    // other counter in this block (2026-12-09): the raw messages table
    // also holds test, seeded and admin threads, which made this card
    // read "1 message (30 days)" next to "0 conversations started".
    $messages7d = $count('SELECT COUNT(*) AS n FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.created_at >= DATE_SUB(?, INTERVAL 7 DAY) AND ' . $partnerReal('c.user_a') . ' AND ' . $partnerReal('c.user_b'), [$nowUtc]);
    $messages30d = $count('SELECT COUNT(*) AS n FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.created_at >= DATE_SUB(?, INTERVAL 30 DAY) AND ' . $partnerReal('c.user_a') . ' AND ' . $partnerReal('c.user_b'), [$nowUtc]);
    $active7d = $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND u.last_active_at >= DATE_SUB(?, INTERVAL 7 DAY)", [$nowUtc]);
    $active30d = $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND u.last_active_at >= DATE_SUB(?, INTERVAL 30 DAY)", [$nowUtc]);
    $dormant = max(0, $realMembers - $active30d);

    // ── Member quality (real members) ─────────────────────────────────────
    $withPhoto = $stepCount("p.photo_url IS NOT NULL AND TRIM(p.photo_url) <> ''");
    $withBio = $stepCount("TRIM(COALESCE(p.bio, '')) <> ''");
    // Phase 1.2: badge counts come from the ONE verificationCounts()
    // function (approved rows in the verifications table over real
    // members) — the same source as Verify Accounts, the dashboard and
    // ID Verifications, so the four surfaces can never disagree again.
    $vc = verificationCounts();
    $idVerified = $vc['idVerified'];
    $photoVerified = $vc['photoVerified'];
    $anyVerified = $vc['documentVerified'];
    $pct = fn(int $n): float => $realMembers > 0 ? round($n * 100 / $realMembers, 1) : 0.0;
    $quality = [
        'finished' => $funnelN['finished'],
        'finishedPct' => $pct($funnelN['finished']),
        'withPhoto' => $withPhoto,
        'withPhotoPct' => $pct($withPhoto),
        'withBio' => $withBio,
        'withBioPct' => $pct($withBio),
        'emailVerified' => $funnelN['verified'],
        'emailVerifiedPct' => $pct($funnelN['verified']),
        'idVerified' => $idVerified,
        'photoVerified' => $photoVerified,
        'anyVerified' => $anyVerified,
    ];

    // ── Plain-English insight (rule-based, no AI) ─────────────────────────
    // Pick the biggest funnel leak; earliest step wins ties.
    $insight = null;
    $leakTemplates = [
        // What an unconfirmed email actually gates (2026-12-09): since
        // the 2026-11-30 fix, interests are open unless the admin setting
        // interest_require_verified is on; messaging is always gated.
        // Profile edits are gated by DOB confirmation, not email — the
        // old copy claimed both wrong things and contradicted the
        // interests counter on the same screen.
        'verified' => fn(int $drop, int $base): string => siteSettingBool('interest_require_verified', false)
            ? "{$drop} of {$base} people who joined never confirmed their email — they cannot send interests or message a match until they do."
            : "{$drop} of {$base} people who joined never confirmed their email — they can send interests and be found, but they cannot message a match until they confirm it.",
        'finished' => fn(int $drop, int $base): string => "Most people who join never finish their profile — {$drop} of {$base} members are missing a city, a bio or what they are looking for, so their profile looks empty and other members pass them by.",
        'visible' => fn(int $drop, int $base): string => "{$drop} members finished their profile but set it to private, so nobody can find them in browse.",
        'sentInterest' => fn(int $drop, int $base): string => "{$drop} members are visible in browse but have never sent a single interest — the profiles are up, but nobody is reaching out.",
        'mutual' => fn(int $drop, int $base): string => "Interest is mostly one-way — {$drop} members sent an interest that was never returned, so almost no conversations can start.",
        'conversation' => fn(int $drop, int $base): string => "{$drop} members have a mutual interest but no conversation has started yet.",
    ];
    $biggestDrop = 0;
    foreach ($funnelSteps as $s) {
        if ($s['dropFromPrev'] > $biggestDrop && isset($leakTemplates[$s['key']])) {
            $biggestDrop = $s['dropFromPrev'];
            $insight = $leakTemplates[$s['key']]($s['dropFromPrev'], $funnelN['signups']);
        }
    }
    if ($insight === null) {
        if ($funnelN['signups'] === 0) {
            $insight = 'No real members have joined yet.';
        } elseif ($signupsToday === 0) {
            $insight = 'No new signups yet today. The funnel has no big leak — the site mainly needs more visitors.';
        } else {
            $insight = "{$signupsToday} people joined today and the funnel has no big leak — most members finish each step.";
        }
    }

    // ── Leak list: real members stuck right now (newest first, max 20) ────
    $stuckWhere = "(u.email_verified = 0 OR NOT ({$finished}))";
    $leaksTotal = $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND {$stuckWhere}");
    $leakRows = [];
    foreach ($queryRows(
        "SELECT u.id, u.display_name AS account_name, u.email, u.email_verified, u.created_at AS joined_at,
                p.display_name AS profile_name, p.city, p.country, p.bio, p.expectations
           FROM users u {$joinP}
          WHERE {$real} AND {$stuckWhere}
          ORDER BY u.created_at DESC LIMIT 20"
    ) as $r) {
        $missing = [];
        if ((int)($r['email_verified'] ?? 0) === 0) $missing[] = 'email not verified';
        if (trim((string)($r['city'] ?? '')) === '') $missing[] = 'no city';
        if (trim((string)($r['country'] ?? '')) === '') $missing[] = 'no country';
        if (trim((string)($r['bio'] ?? '')) === '') $missing[] = 'no bio';
        if (trim((string)($r['expectations'] ?? '')) === '') $missing[] = 'has not said what they are looking for';
        $leakRows[] = [
            'id' => (string)($r['id'] ?? ''),
            'accountName' => (string)($r['account_name'] ?? ''),
            'profileName' => (string)($r['profile_name'] ?? $r['account_name'] ?? ''),
            'email' => (string)($r['email'] ?? ''),
            'city' => (string)($r['city'] ?? ''),
            'country' => (string)($r['country'] ?? ''),
            'joinedAt' => (string)($r['joined_at'] ?? ''),
            'missing' => $missing,
        ];
    }

    // ── Charts: memberGrowth now counts REAL signups only (the old chart
    // counted every profile creation); messageVolume and biodataCreated
    // are the same honest counts of their own tables as before.
    // dailyVisitors and dailyPageviews come from the pageviews log (below).
    // All of them are bucketed into New York days, same as the headline.
    // Day axis is New York days (the response declares America/New_York
    // and the headline uses NY bounds); each point counts events whose UTC
    // timestamp falls inside that NY day.
    // Custom range anchor (2026-11-15, Batch B): charts end at ?to=
    // instead of today, and span ?from=..?to= New York days.
    $anchorNy = $todayNy;
    if ($range === 'custom'
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFrom)
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $customTo)) {
        try {
            $fromD = new DateTimeImmutable($customFrom, $ny);
            $toD = new DateTimeImmutable($customTo, $ny);
            if ($fromD <= $toD) {
                $days = min(365, (int)$fromD->diff($toD)->format('%a'));
                $anchorNy = $toD->setTime(0, 0, 0);
            }
        } catch (Throwable) { /* fall back to the 30d default window */ }
    }
    $bucketFmt = $hourly ? 'Y-m-d H' : 'Y-m-d';
    $labels = [];
    $dayKeys = [];
    if ($hourly) {
        $nowNy = new DateTimeImmutable('now', $ny);
        for ($i = 23; $i >= 0; $i--) {
            $h = $nowNy->modify("-{$i} hours");
            $labels[] = $h->format('ga');
            $dayKeys[] = $h->format('Y-m-d H');
        }
    } else {
        for ($i = $days; $i >= 0; $i--) {
            $d = $anchorNy->modify("-{$i} days");
            $labels[] = $d->format('M d');
            $dayKeys[] = $d->format('Y-m-d');
        }
    }
    // Bucket a list of UTC created_at values into New York days. (Done in
    // PHP to avoid CONVERT_TZ, which needs named-timezone tables the server
    // may not have loaded; the window is a few hundred rows at most.)
    $windowStart = $hourly
        ? $asUtc((new DateTimeImmutable('now', $ny))->modify('-24 hours'))
        : $asUtc($anchorNy->modify("-{$days} days"));
    $windowEnd = $hourly ? $nowUtc : $asUtc($anchorNy->modify('+1 day'));
    $countsByNyDay = function (string $sql, array $params) use ($ny, $utc, $bucketFmt): array {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $map = [];
            foreach ($stmt->fetchAll() as $r) {
                $d = (new DateTimeImmutable((string)($r['created_at'] ?? ''), $utc))->setTimezone($ny)->format($bucketFmt);
                $map[$d] = ($map[$d] ?? 0) + 1;
            }
            return $map;
        } catch (Throwable) {
            return [];
        }
    };
    $realSignupCounts = $countsByNyDay(
        "SELECT u.created_at FROM users u {$joinP} WHERE {$real} AND u.created_at >= ? AND u.created_at < ?",
        [$windowStart, $windowEnd]
    );
    // Same real↔real predicate as the engagement counters below, so the
    // chart series (and the range totals summed from it) can never again
    // disagree with the Messages (7d/30d) numbers on the same page —
    // the last of the mismatches Syed flagged on 2026-12-09.
    $messageCounts = $countsByNyDay(
        'SELECT m.created_at FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE '
            . $partnerReal('c.user_a') . ' AND ' . $partnerReal('c.user_b')
            . ' AND m.created_at >= ? AND m.created_at < ?',
        [$windowStart, $windowEnd]
    );
    // Biodata maker usage — from the audit trail (action = 'biodata.created').
    $biodataCounts = $countsByNyDay(
        "SELECT created_at FROM admin_audit WHERE action = 'biodata.created' AND created_at >= ? AND created_at < ?",
        [$windowStart, $windowEnd]
    );
    // Traffic per day from the first-party pageviews log, bucketed into the
    // same New York days by the same code as the charts above — so the last
    // point of each series IS the headline number for today (pageviewsToday
    // counts the same rows; visitorsToday counts the same distinct hashes).
    $pageviewCounts = $countsByNyDay(
        'SELECT created_at FROM pageviews WHERE created_at >= ? AND created_at < ?',
        [$windowStart, $windowEnd]
    );
    $visitorCounts = [];
    try {
        $stmt = db()->prepare('SELECT visitor_hash, created_at FROM pageviews WHERE created_at >= ? AND created_at < ?');
        $stmt->execute([$windowStart, $windowEnd]);
        $visitorSets = [];
        foreach ($stmt->fetchAll() as $r) {
            if (($r['visitor_hash'] ?? null) === null) {
                continue; // COUNT(DISTINCT …) ignores NULL hashes; match it.
            }
            $d = (new DateTimeImmutable((string)($r['created_at'] ?? ''), $utc))->setTimezone($ny)->format($bucketFmt);
            $visitorSets[$d][(string)$r['visitor_hash']] = true;
        }
        foreach ($visitorSets as $d => $set) {
            $visitorCounts[$d] = count($set);
        }
    } catch (Throwable) {
        $visitorCounts = [];
    }

    // ── Range totals for the headline strip ──────────────────────────
    // The headline cards used to be today-only no matter which range
    // was picked, so the 7/30/90-day views looked like they did nothing
    // (2026-12-09). These totals sum the SAME bucketed series the
    // charts draw, over the same window, so a card always equals the
    // sum of its chart's bars. Visitors are counted distinct across
    // the whole window (not summed per day, which would double-count
    // people who visited on more than one day).
    $interestsWindowCounts = $countsByNyDay(
        "SELECT i.created_at FROM interests i JOIN users u ON u.id = i.from_user_id {$joinP}
          WHERE {$real} AND i.created_at >= ? AND i.created_at < ?",
        [$windowStart, $windowEnd]
    );
    $rangeTotals = [
        'days' => $hourly ? 1 : $days,
        'signups' => array_sum($realSignupCounts),
        'visitors' => $count('SELECT COUNT(DISTINCT visitor_hash) AS n FROM pageviews WHERE created_at >= ? AND created_at < ?', [$windowStart, $windowEnd]),
        'pageviews' => array_sum($pageviewCounts),
        'interests' => array_sum($interestsWindowCounts),
        'messages' => array_sum($messageCounts),
    ];

    // ── Acquisition (trailing 30 days) ────────────────────────────────
    // The pre-signup half of the funnel — visitors → register views →
    // register starts → registrations — so the visitor→signup conversion
    // rate is a measured number in this panel (Syed's conversion batch,
    // 2026-11-29). Views/starts come from the client event log
    // (Register.jsx beacons register_view / register_start, distinct
    // visitor hashes); visitors are distinct pageview hashes;
    // registrations reuse the REAL predicate so the rate is consistent
    // with the activation funnel below. A missing client_events table
    // (no events logged yet) degrades to 0 via $count's catch.
    $acqSince = 'UTC_TIMESTAMP() - INTERVAL 30 DAY';
    $acqVisitors = $count("SELECT COUNT(DISTINCT visitor_hash) AS n FROM pageviews WHERE created_at >= {$acqSince}");
    $acqViews = $count("SELECT COUNT(DISTINCT visitor_hash) AS n FROM client_events WHERE kind = 'onboarding' AND name = 'register_view' AND created_at >= {$acqSince}");
    $acqStarts = $count("SELECT COUNT(DISTINCT visitor_hash) AS n FROM client_events WHERE kind = 'onboarding' AND name = 'register_start' AND created_at >= {$acqSince}");
    $acqSignups = $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND u.created_at >= {$acqSince}");
    $acqRate = static fn(int $num, int $den): float => $den > 0 ? round($num * 100 / $den, 1) : 0.0;
    // Signup sources (2026-12-14): UTM/referrer stored on the account at
    // registration. Pre-attribution accounts group under 'unknown'.
    $signupSources = [];
    try {
        $srcRows = db()->query(
            "SELECT COALESCE(NULLIF(signup_utm_source, ''), NULLIF(signup_referrer_host, ''), 'unknown') AS source,
                    COALESCE(NULLIF(signup_utm_campaign, ''), '') AS campaign,
                    COUNT(*) AS n
               FROM users u {$joinP}
              WHERE {$real} AND u.created_at >= {$acqSince}
              GROUP BY source, campaign ORDER BY n DESC LIMIT 12"
        )->fetchAll();
        $signupSources = array_map(fn($r) => [
            'source' => (string)$r['source'],
            'campaign' => (string)$r['campaign'],
            'signups' => (int)$r['n'],
        ], $srcRows);
    } catch (Throwable) { $signupSources = []; }
    $acquisition = [
        'window' => 'Last 30 days',
        'signupSources' => $signupSources,
        'visitors' => $acqVisitors,
        'registerViews' => $acqViews,
        'registerStarts' => $acqStarts,
        'registrations' => $acqSignups,
        'viewRate' => $acqRate($acqViews, $acqVisitors),
        'startRate' => $acqRate($acqStarts, $acqViews),
        'completionRate' => $acqRate($acqSignups, $acqStarts),
        'visitorToSignup' => $acqRate($acqSignups, $acqVisitors),
    ];

    // ── Resolved signup sources (2026-12-16) ──────────────────────────
    // The stored buckets above leave most signups 'unknown': attribution
    // is only stored since 2026-12-14, the client capture used to be
    // session-scoped, and our own published links carried no UTMs. This
    // resolves every real signup in the same trailing-30-day window
    // three ways, in order:
    //   (a) stored — the UTM/referrer saved on the account at
    //       registration, classified with the same analyticsChannel()
    //       taxonomy as the pageview log;
    //   (b) eventTrail — the registration event in client_events
    //       (submit/register or onboarding/register_start) fired minutes
    //       before the account was created carries the visitor_hash,
    //       and that hash's EARLIEST pageview in the window holds the
    //       channel + landing page that actually brought them;
    //   (c) unresolved — neither trail exists; counted separately from
    //       a proven 'direct' (a trail whose first pageview was direct
    //       IS a resolution, not an unknown).
    $resolvedSources = [
        'window' => 'Last 30 days',
        'total' => 0,
        'byChannel' => [],
        'methods' => ['stored' => 0, 'eventTrail' => 0, 'unresolved' => 0],
        'topLandingPages' => [],
    ];
    try {
        $hasLandingCol = usersColumnExists('signup_landing_path');
        $signupCols = 'u.id, u.created_at, u.signup_utm_source, u.signup_referrer_host'
            . ($hasLandingCol ? ', u.signup_landing_path' : '');
        $signupRows = $queryRows(
            "SELECT {$signupCols} FROM users u {$joinP} WHERE {$real} AND u.created_at >= {$acqSince} ORDER BY u.created_at ASC"
        );
        $byChannel = [];
        $methods = ['stored' => 0, 'eventTrail' => 0, 'unresolved' => 0];
        $landingCounts = [];
        $pending = []; // user id => created_at unix ts, awaiting the trail
        foreach ($signupRows as $s) {
            $utm = trim((string)($s['signup_utm_source'] ?? ''));
            $host = strtolower(trim((string)($s['signup_referrer_host'] ?? '')));
            $channel = null;
            if ($utm !== '') {
                $channel = analyticsChannel(null, $utm);
            } elseif ($host !== '' && $host !== 'shiarishta.com' && !str_ends_with($host, '.shiarishta.com')) {
                $channel = analyticsChannel($host, null);
            }
            if ($channel !== null) {
                $methods['stored']++;
                $byChannel[$channel] = ($byChannel[$channel] ?? 0) + 1;
                $lp = trim((string)($s['signup_landing_path'] ?? ''));
                if ($lp !== '') $landingCounts[$lp] = ($landingCounts[$lp] ?? 0) + 1;
            } else {
                $pending[(string)($s['id'] ?? '')] = strtotime((string)($s['created_at'] ?? '')) ?: 0;
            }
        }
        if ($pending) {
            // Registration events for the whole window, matched in PHP:
            // the LAST matching event no earlier than 30 minutes before
            // the account row and no later than a minute after it (the
            // submit beacon and the INSERT race by seconds).
            $regEvents = $queryRows(
                "SELECT visitor_hash, created_at FROM client_events
                  WHERE kind IN ('submit', 'onboarding') AND name IN ('register', 'register_start')
                    AND created_at >= {$acqSince} ORDER BY created_at ASC"
            );
            $hashFor = [];
            foreach ($pending as $uid => $ts) {
                if ($ts <= 0) continue;
                $best = null;
                $bestTs = null;
                foreach ($regEvents as $e) {
                    $ets = strtotime((string)($e['created_at'] ?? '')) ?: 0;
                    if ($ets >= $ts - 1800 && $ets <= $ts + 60 && ($bestTs === null || $ets >= $bestTs)) {
                        $best = (string)($e['visitor_hash'] ?? '');
                        $bestTs = $ets;
                    }
                }
                if ($best !== null && $best !== '') $hashFor[$uid] = $best;
            }
            $firstPv = [];
            if ($hashFor) {
                $hashes = array_values(array_unique(array_values($hashFor)));
                $in = implode(',', array_fill(0, count($hashes), '?'));
                $pvRows = $queryRows(
                    "SELECT visitor_hash, channel, referrer_host, path, utm_source FROM pageviews
                      WHERE visitor_hash IN ({$in}) AND created_at >= {$acqSince}
                      ORDER BY created_at ASC, id ASC",
                    $hashes
                );
                foreach ($pvRows as $pv) {
                    $h = (string)($pv['visitor_hash'] ?? '');
                    if ($h !== '' && !isset($firstPv[$h])) $firstPv[$h] = $pv;
                }
            }
            foreach ($pending as $uid => $ts) {
                $pv = isset($hashFor[$uid]) ? ($firstPv[$hashFor[$uid]] ?? null) : null;
                if ($pv !== null) {
                    $ch = trim((string)($pv['channel'] ?? ''));
                    if ($ch === '') {
                        $ch = analyticsChannel(
                            isset($pv['referrer_host']) ? (string)$pv['referrer_host'] : null,
                            isset($pv['utm_source']) ? (string)$pv['utm_source'] : null
                        );
                    }
                    $methods['eventTrail']++;
                    $byChannel[$ch] = ($byChannel[$ch] ?? 0) + 1;
                    $lp = trim((string)($pv['path'] ?? ''));
                    if ($lp !== '') $landingCounts[$lp] = ($landingCounts[$lp] ?? 0) + 1;
                } else {
                    $methods['unresolved']++;
                    $byChannel['direct/unresolved'] = ($byChannel['direct/unresolved'] ?? 0) + 1;
                }
            }
        }
        $channelList = [];
        foreach ($byChannel as $ch => $n) $channelList[] = ['channel' => $ch, 'signups' => $n];
        usort($channelList, fn($a, $b) => $b['signups'] <=> $a['signups']);
        $landingList = [];
        foreach ($landingCounts as $p => $n) $landingList[] = ['path' => $p, 'signups' => $n];
        usort($landingList, fn($a, $b) => $b['signups'] <=> $a['signups']);
        $resolvedSources = [
            'window' => 'Last 30 days',
            'total' => count($signupRows),
            'byChannel' => $channelList,
            'methods' => $methods,
            'topLandingPages' => array_slice($landingList, 0, 5),
        ];
    } catch (Throwable) {
        // Keep the zeroed block: a resolution failure must never blank
        // the analytics page.
    }
    $acquisition['resolvedSources'] = $resolvedSources;

    json([
        'range' => $range,
        'granularity' => $hourly ? 'hour' : 'day',
        'timezone' => 'America/New_York',
        'headline' => [
            'signupsToday' => $signupsToday,
            'signupTarget' => siteSettingInt('signup_target', 10, 1, 50), // Admin setting (Settings → Goals); was a hard-coded 10 (5 before 2026-11-15, changed by deploy both times).
            'signupsYesterday' => $signupsYesterday,
            'realMembers' => $realMembers,
            'visitorsToday' => $visitorsToday,
            'pageviewsToday' => $pageviewsToday,
            'interestsToday' => $interestsToday,
            'messagesToday' => $messagesToday,
            'communityPostsToday' => $communityPostsToday,
            'communityRepliesToday' => $communityRepliesToday,
        ],
        'rangeTotals' => $rangeTotals,
        'insight' => $insight,
        'funnel' => [
            'window' => 'All time — everyone who ever joined',
            'steps' => $funnelSteps,
        ],
        'acquisition' => $acquisition,
        'engagement' => [
            'interestsTotal' => $interestsTotal,
            'mutualPairs' => $mutualPairs,
            'conversationsTotal' => $conversationsTotal,
            'messages7d' => $messages7d,
            'messages30d' => $messages30d,
            'active7d' => $active7d,
            'active30d' => $active30d,
            'dormant' => $dormant,
        ],
        'quality' => $quality,
        'leaks' => [
            'total' => $leaksTotal,
            'rows' => $leakRows,
        ],
        'zeroResults' => adminZeroResults(),
        'charts' => [
            [
                'key' => 'memberGrowth',
                'title' => 'Real signups per day',
                'labels' => $labels,
                'values' => array_map(fn($d) => $realSignupCounts[$d] ?? 0, $dayKeys),
                'color' => 'var(--color-primary)',
            ],
            [
                'key' => 'messageVolume',
                'title' => 'Message Volume',
                'labels' => $labels,
                'values' => array_map(fn($d) => $messageCounts[$d] ?? 0, $dayKeys),
                'color' => 'var(--color-accent)',
            ],
            [
                'key' => 'biodataCreated',
                'title' => 'Biodatas Created',
                'labels' => $labels,
                'values' => array_map(fn($d) => $biodataCounts[$d] ?? 0, $dayKeys),
                'color' => 'var(--color-success)',
            ],
            [
                'key' => 'dailyVisitors',
                'title' => 'Visitors per day',
                'labels' => $labels,
                'values' => array_map(fn($d) => $visitorCounts[$d] ?? 0, $dayKeys),
                'color' => 'var(--color-accent)',
            ],
            [
                'key' => 'dailyPageviews',
                'title' => 'Pageviews per day',
                'labels' => $labels,
                'values' => array_map(fn($d) => $pageviewCounts[$d] ?? 0, $dayKeys),
                'color' => 'var(--color-primary)',
            ],
        ],
    ]);
}

// GET /api/admin/engagement?range=7d|30d|all — the detail behind the
// analytics headline numbers (2026-12-15, Syed's order): WHO matches
// whom, who sends how many requests, and conversation-level detail.
//
// REAL members only — the adminAnalytics() definition — on BOTH sides
// of every relationship, so test/seeded/admin threads never appear.
// Request counts are windowed by the range; the match list is
// current-state. Message METADATA only: counts and timestamps — this
// endpoint never selects a message body.
function adminEngagement(): void
{
    requireAdminUser();

    $rangeParam = (string)($_GET['range'] ?? '7d');
    $range = in_array($rangeParam, ['7d', '30d', 'all'], true) ? $rangeParam : '7d';
    $days = ['7d' => 7, '30d' => 30, 'all' => null][$range];

    $queryRows = function (string $sql, array $params = []): array {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll();
        } catch (Throwable) {
            return [];
        }
    };

    // REAL member predicate (users alias u, profiles alias p) — the same
    // definition adminAnalytics() uses, repeated per-function as elsewhere
    // in this file.
    $real = realMemberPredicate(); // Phase 1.1 canonical predicate (lib/db.php)
    $joinP = 'LEFT JOIN profiles p ON p.user_id = u.id';
    $partnerReal = fn(string $col): string => realMemberExistsSql($col);

    // ── Matches: every current mutual pair, real ↔ real ─────────────────
    $matchRows = $queryRows(
        "SELECT i1.from_user_id AS a_id, i1.to_user_id AS b_id,
                COALESCE(pa.display_name, ua.display_name) AS a_name,
                COALESCE(pb.display_name, ub.display_name) AS b_name,
                GREATEST(i1.created_at, i2.created_at) AS matched_at,
                c.id AS conversation_id,
                (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS message_count,
                (SELECT MAX(m2.created_at) FROM messages m2 WHERE m2.conversation_id = c.id) AS last_message_at
           FROM interests i1
           JOIN interests i2 ON i2.from_user_id = i1.to_user_id AND i2.to_user_id = i1.from_user_id
           JOIN users ua ON ua.id = i1.from_user_id
           JOIN users ub ON ub.id = i1.to_user_id
           LEFT JOIN profiles pa ON pa.user_id = i1.from_user_id
           LEFT JOIN profiles pb ON pb.user_id = i1.to_user_id
           LEFT JOIN conversations c ON (c.user_a = i1.from_user_id AND c.user_b = i1.to_user_id)
                                     OR (c.user_a = i1.to_user_id AND c.user_b = i1.from_user_id)
          WHERE i1.from_user_id < i1.to_user_id
            AND " . $partnerReal('i1.from_user_id') . "
            AND " . $partnerReal('i1.to_user_id') . "
          ORDER BY matched_at DESC
          LIMIT 200"
    );
    $matches = array_map(fn(array $r): array => [
        'aId' => (string)$r['a_id'],
        'aName' => (string)($r['a_name'] ?? ''),
        'bId' => (string)$r['b_id'],
        'bName' => (string)($r['b_name'] ?? ''),
        'matchedAt' => $r['matched_at'] ?? null,
        'hasConversation' => ($r['conversation_id'] ?? null) !== null,
        'messageCount' => (int)($r['message_count'] ?? 0),
        'lastMessageAt' => $r['last_message_at'] ?? null,
    ], $matchRows);

    // ── Requests by member: sent / received / received-but-unanswered ──
    // Counts are windowed by the range; "unanswered" means the member
    // never sent an interest back (the reply check itself is not
    // windowed — a reply is a reply whenever it happened).
    $since = $days !== null ? "AND i.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY)" : '';
    $requestRows = $queryRows(
        "SELECT * FROM (
             SELECT u.id AS user_id, COALESCE(p.display_name, u.display_name) AS display_name,
                    (SELECT COUNT(*) FROM interests i WHERE i.from_user_id = u.id {$since}
                       AND " . $partnerReal('i.to_user_id') . ") AS sent,
                    (SELECT COUNT(*) FROM interests i WHERE i.to_user_id = u.id {$since}
                       AND " . $partnerReal('i.from_user_id') . ") AS received,
                    (SELECT COUNT(*) FROM interests i WHERE i.to_user_id = u.id {$since}
                       AND " . $partnerReal('i.from_user_id') . "
                       AND NOT EXISTS (SELECT 1 FROM interests r
                                        WHERE r.from_user_id = u.id AND r.to_user_id = i.from_user_id)) AS unanswered
               FROM users u {$joinP}
              WHERE {$real}
         ) t
          WHERE t.sent > 0 OR t.received > 0
          ORDER BY (t.sent + t.received) DESC, t.display_name ASC
          LIMIT 200"
    );
    $requests = array_map(fn(array $r): array => [
        'userId' => (string)$r['user_id'],
        'displayName' => (string)($r['display_name'] ?? ''),
        'sent' => (int)($r['sent'] ?? 0),
        'received' => (int)($r['received'] ?? 0),
        'unanswered' => (int)($r['unanswered'] ?? 0),
    ], $requestRows);

    // ── Conversations: every real ↔ real thread, metadata only ─────────
    $convRows = $queryRows(
        "SELECT c.id AS conversation_id, c.user_a AS a_id, c.user_b AS b_id,
                COALESCE(pa.display_name, ua.display_name) AS a_name,
                COALESCE(pb.display_name, ub.display_name) AS b_name,
                c.created_at AS started_at,
                (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS message_count,
                (SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id) AS last_message_at,
                COALESCE((SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id), c.created_at) AS last_activity
           FROM conversations c
           JOIN users ua ON ua.id = c.user_a
           JOIN users ub ON ub.id = c.user_b
           LEFT JOIN profiles pa ON pa.user_id = c.user_a
           LEFT JOIN profiles pb ON pb.user_id = c.user_b
          WHERE " . $partnerReal('c.user_a') . "
            AND " . $partnerReal('c.user_b') . "
          " . ($days !== null ? "AND COALESCE((SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id), c.created_at) >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$days} DAY)" : '') . "
          ORDER BY last_activity DESC
          LIMIT 200"
    );
    $conversations = array_map(fn(array $r): array => [
        'id' => (string)$r['conversation_id'],
        'aId' => (string)$r['a_id'],
        'aName' => (string)($r['a_name'] ?? ''),
        'bId' => (string)$r['b_id'],
        'bName' => (string)($r['b_name'] ?? ''),
        'startedAt' => $r['started_at'] ?? null,
        'messageCount' => (int)($r['message_count'] ?? 0),
        'lastMessageAt' => $r['last_message_at'] ?? null,
    ], $convRows);

    json([
        'ok' => true,
        'range' => $range,
        'matches' => $matches,
        'requests' => $requests,
        'conversations' => $conversations,
    ]);
}

// GET /api/admin/events?kind=error&limit=100 — the client event log
// (2026-11-15): newest first. Rows come from POST /api/analytics/event;
// detail is the allowlisted JSON the endpoint stored (form/field/message/
// endpoint/status — never typed values).
function adminClientEvents(): void
{
    requireAdminUser();
    $kind = in_array($_GET['kind'] ?? '', ['error', 'submit', 'validation', 'api', 'search', 'onboarding'], true) ? (string)$_GET['kind'] : '';
    // Search + wider window (2026-11-15, Batch B #5): the log was capped at
    // 200 rows with no search, so finding one member's failure meant
    // scrolling. ?q= matches name/page/detail text; limit now goes to 500.
    $q = substr(trim((string)($_GET['q'] ?? '')), 0, 120);
    $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));
    try {
        clientEventsEnsure();
        // The JOIN carries an explicit COLLATE: client_events was created
        // lazily by the beacon handler (no collation clause), so on
        // production its user_id column can carry the database-default
        // collation while users.id is utf8mb4_unicode_ci — comparing them
        // bare throws "illegal mix of collations" and the first version of
        // this endpoint silently returned zero rows (caught by the live
        // probe, 2026-11-15). The fallback below is the second lesson of
        // that catch: if the email enrichment ever fails, serve the rows
        // without emails rather than an empty log.
        $cols = 'e.id, e.kind, e.name, e.page, e.detail, e.user_id, u.email AS user_email, e.created_at';
        $join = 'FROM client_events e LEFT JOIN users u ON u.id = e.user_id COLLATE utf8mb4_unicode_ci';
        $where = [];
        $params = [];
        if ($kind !== '') { $where[] = 'e.kind = ?'; $params[] = $kind; }
        if ($q !== '') {
            $where[] = '(e.name LIKE ? OR e.page LIKE ? OR e.detail LIKE ?)';
            $like = '%' . $q . '%';
            $params[] = $like; $params[] = $like; $params[] = $like;
        }
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        try {
            $stmt = db()->prepare("SELECT $cols $join $whereSql ORDER BY e.id DESC LIMIT " . $limit);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $joinError) {
            error_log('[api] admin events join failed, serving without emails: ' . substr($joinError->getMessage(), 0, 120));
            $whereSqlPlain = str_replace('e.', '', $whereSql);
            $stmt = db()->prepare('SELECT id, kind, name, page, detail, user_id, created_at FROM client_events ' . $whereSqlPlain . ' ORDER BY id DESC LIMIT ' . $limit);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($rows as &$r) {
            $r['detail'] = $r['detail'] ? json_decode((string)$r['detail'], true) : null;
        }
        unset($r);
        json(['rows' => $rows]);
    } catch (Throwable $e) {
        json(['rows' => [], 'error' => 'events unavailable'], 200);
    }
}

// GET /api/admin/seo?range=7d|30d — the SEO & Growth dashboard dataset.
//
// First-party analytics from the pageviews beacon (POST /api/analytics/collect)
// GET /api/admin/photo-lift — do profiles with photos actually get more
// interest? Aggregate only (no member rows): real, finished members split
// by photo presence, with interests received and member-days so the rate is
// age-adjusted (an older profile has had longer to collect interest).
// The photo nudge may only quote a number this endpoint proves; a ratio
// under 1.5x, or a group too small to trust, means qualitative copy only.
function adminPhotoLift(): void
{
    // Roster is REAL members only: the JOIN to users is load-bearing, not a
    // shortcut. A NOT IN (test/admin) filter is NOT enough — the interests
    // table holds ~36 rows whose to_user_id belongs to no current user
    // (deleted/hidden profiles whose rows predate the account-delete
    // cascade), and a NOT IN roster silently includes those orphaned
    // profiles and counts their phantom interests. Verified 2026-11-10 by a
    // full sweep of all 48 real members: 0 interests sent or received by
    // any of them, while the pre-fix endpoint reported 20 + 16.
    try {
        $rows = db()->query(
            "SELECT p.user_id,
                    (p.photo_url IS NOT NULL AND TRIM(p.photo_url) <> '') AS has_photo,
                    GREATEST(DATEDIFF(NOW(), p.created_at), 1) AS age_days,
                    (SELECT COUNT(*) FROM interests i WHERE i.to_user_id = p.user_id) AS interests
               FROM profiles p
               JOIN users u ON u.id = p.user_id
              WHERE " . realMemberPredicate() . "
                AND NOT (TRIM(COALESCE(p.city, '')) = '' AND TRIM(COALESCE(p.country, '')) = '' AND TRIM(COALESCE(p.bio, '')) = '' AND TRIM(COALESCE(p.about_family, '')) = '')"
        )->fetchAll();
    } catch (Throwable $e) {
        je('Photo-lift unavailable.', 500);
    }
    $agg = [
        'with' => ['members' => 0, 'interests' => 0, 'days' => 0],
        'without' => ['members' => 0, 'interests' => 0, 'days' => 0],
    ];
    foreach ($rows as $r) {
        $g = !empty($r['has_photo']) ? 'with' : 'without';
        $agg[$g]['members']++;
        $agg[$g]['interests'] += (int)$r['interests'];
        $agg[$g]['days'] += max(1, (int)$r['age_days']);
    }
    foreach (['with', 'without'] as $g) {
        $m = $agg[$g]['members'];
        $d = $agg[$g]['days'];
        $agg[$g]['avgInterests'] = $m > 0 ? round($agg[$g]['interests'] / $m, 2) : 0;
        $agg[$g]['perDay'] = $d > 0 ? round($agg[$g]['interests'] / $d, 3) : 0;
    }
    $ratio = $agg['without']['perDay'] > 0
        ? round($agg['with']['perDay'] / $agg['without']['perDay'], 1)
        : null;
    json(['withPhoto' => $agg['with'], 'withoutPhoto' => $agg['without'], 'perDayRatio' => $ratio]);
}

// plus real product aggregates. Everything here is a real COUNT from the
// database — no sample data, no estimates. Google Analytics 4 runs in parallel
// via the gtag snippet (measurement ID G-KNR7541E3G); its own numbers live in
// the GA console, linked from the dashboard.
/**
 * Guest leads (routes/leads.php) — newest first, with the total count.
 * Read-only: leads are managed by the capture form and the unsubscribe
 * link, never edited from the admin portal.
 */
function adminLeads(): void
{
    $limit = max(1, min(1000, (int)($_GET['limit'] ?? 50)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $q = trim((string)($_GET['q'] ?? ''));
    try {
        leadsEnsureTable();
        $total = (int)db()->query('SELECT COUNT(*) FROM guest_leads')->fetchColumn();
        $active = (int)db()->query('SELECT COUNT(*) FROM guest_leads WHERE unsubscribed = 0')->fetchColumn();
        // Counts stay global (they are the page's headline stats); `q`
        // filters the rows only (P2 Leads page: search + paging + export).
        $where = '';
        $params = [];
        if ($q !== '') {
            $where = ' WHERE email LIKE ? OR city LIKE ?';
            $like = '%' . $q . '%';
            $params = [$like, $like];
        }
        $filtered = $total;
        if ($q !== '') {
            $cs = db()->prepare('SELECT COUNT(*) FROM guest_leads' . $where);
            $cs->execute($params);
            $filtered = (int)$cs->fetchColumn();
        }
        $stmt = db()->prepare(
            'SELECT email, source, city, unsubscribed, created_at, last_sent_at
               FROM guest_leads' . $where . ' ORDER BY created_at DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute($params);
        json(['total' => $total, 'active' => $active, 'filtered' => $filtered, 'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    } catch (Throwable $e) {
        error_log('[admin] leads failed: ' . $e->getMessage());
        json(['total' => 0, 'active' => 0, 'filtered' => 0, 'rows' => [], 'error' => 'leads unavailable']);
    }
}

function adminSeoAnalytics(): void
{
    // Ranges (2026-11-15, Batch B): 24h is served by adminAnalytics'
    // hourly view; this endpoint serves 7d/30d/90d/all with ONE day
    // definition — America/New_York — shared with adminAnalytics().
    // It previously bucketed by UTC DATE()/CURDATE(), so the two admin
    // screens disagreed about "today" by up to a day.
    $range = in_array($_GET['range'] ?? '', ['7d', '30d', '90d', 'all'], true) ? (string)$_GET['range'] : '7d';
    $days = ['7d' => 7, '30d' => 30, '90d' => 90, 'all' => 365][$range];

    $ny = new DateTimeZone('America/New_York');
    $utc = new DateTimeZone('UTC');
    $asUtc = fn(DateTimeImmutable $d): string => $d->setTimezone($utc)->format('Y-m-d H:i:s');
    $todayNy = (new DateTimeImmutable('now', $ny))->setTime(0, 0, 0);
    $todayStart = $asUtc($todayNy);
    $tomorrowStart = $asUtc($todayNy->modify('+1 day'));
    $windowStart = $asUtc($todayNy->modify("-{$days} days"));
    $windowEnd = $tomorrowStart;
    $spanDays = $days + 1;
    $prevStart = $asUtc($todayNy->modify('-' . (2 * $days + 1) . ' days'));
    $prevEnd = $windowStart;
    $nowUtc = $asUtc(new DateTimeImmutable('now', $ny));

    $labels = [];
    $dayKeys = [];
    for ($i = $days; $i >= 0; $i--) {
        $d = $todayNy->modify("-{$i} days");
        $labels[] = $d->format('M d');
        $dayKeys[] = $d->format('Y-m-d');
    }
    $since = $todayNy->modify("-{$days} days")->format('Y-m-d');

    $scalar = function (string $sql, array $params = []): int {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            return (int)($stmt->fetchColumn() ?? 0);
        } catch (Throwable) {
            return 0;
        }
    };
    // Bucket UTC created_at rows into New York days in PHP (no CONVERT_TZ —
    // named-timezone tables may not be loaded on shared hosting).
    $countsByNyDay = function (string $sql, array $params) use ($ny, $utc): array {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            $map = [];
            foreach ($stmt->fetchAll() as $r) {
                $d = (new DateTimeImmutable((string)($r['created_at'] ?? ''), $utc))->setTimezone($ny)->format('Y-m-d');
                $map[$d] = ($map[$d] ?? 0) + 1;
            }
            return $map;
        } catch (Throwable) {
            return [];
        }
    };

    // Traffic series — pageviews may not exist yet on old installs:
    // degrade to zeros rather than 500ing the dashboard.
    $pvCounts = $countsByNyDay('SELECT created_at FROM pageviews WHERE created_at >= ? AND created_at < ?', [$windowStart, $windowEnd]);
    $visitorCounts = [];
    try {
        $stmt = db()->prepare('SELECT visitor_hash, created_at FROM pageviews WHERE created_at >= ? AND created_at < ?');
        $stmt->execute([$windowStart, $windowEnd]);
        $sets = [];
        foreach ($stmt->fetchAll() as $r) {
            if (($r['visitor_hash'] ?? null) === null) continue;
            $d = (new DateTimeImmutable((string)$r['created_at'], $utc))->setTimezone($ny)->format('Y-m-d');
            $sets[$d][(string)$r['visitor_hash']] = true;
        }
        foreach ($sets as $d => $set) $visitorCounts[$d] = count($set);
    } catch (Throwable) { $visitorCounts = []; }

    // Per-day real signups for the KPI chart — canonical predicate
    // (Phase 1.1), including the profiles.is_seeded join the old
    // users-only copy missed.
    $signupCounts = $countsByNyDay(
        'SELECT u.created_at FROM users u ' . realMemberJoin() . ' WHERE ' . realMemberPredicate() . ' AND u.created_at >= ? AND u.created_at < ?',
        [$windowStart, $windowEnd]
    );

    // Overview counts: current NY window vs the previous equal window.
    $visitors = $scalar('SELECT COUNT(DISTINCT visitor_hash) FROM pageviews WHERE created_at >= ? AND created_at < ?', [$windowStart, $windowEnd]);
    $prevVisitors = $scalar('SELECT COUNT(DISTINCT visitor_hash) FROM pageviews WHERE created_at >= ? AND created_at < ?', [$prevStart, $prevEnd]);
    $pageviews = $scalar('SELECT COUNT(*) FROM pageviews WHERE created_at >= ? AND created_at < ?', [$windowStart, $windowEnd]);
    $prevPageviews = $scalar('SELECT COUNT(*) FROM pageviews WHERE created_at >= ? AND created_at < ?', [$prevStart, $prevEnd]);
    // Phase 1.1: the "New members" series was RAW (admins, test and
    // seeded accounts included) while sitting directly above the filtered
    // "Real signups" series in the same panel. Both now use the canonical
    // predicate, so the two series agree by construction.
    $realWhere = realMemberPredicate();
    $realJoin = realMemberJoin();
    $members = $scalar("SELECT COUNT(*) FROM users u {$realJoin} WHERE {$realWhere} AND u.created_at >= ? AND u.created_at < ?", [$windowStart, $windowEnd]);
    $prevMembers = $scalar("SELECT COUNT(*) FROM users u {$realJoin} WHERE {$realWhere} AND u.created_at >= ? AND u.created_at < ?", [$prevStart, $prevEnd]);
    $realMembers = $members;
    $prevRealMembers = $prevMembers;
    $realToday = $scalar("SELECT COUNT(*) FROM users u {$realJoin} WHERE {$realWhere} AND u.created_at >= ? AND u.created_at < ?", [$todayStart, $tomorrowStart]);
    $biodatas = $scalar("SELECT COUNT(*) FROM admin_audit WHERE action = 'biodata.created' AND created_at >= ? AND created_at < ?", [$windowStart, $windowEnd]);
    $prevBiodatas = $scalar("SELECT COUNT(*) FROM admin_audit WHERE action = 'biodata.created' AND created_at >= ? AND created_at < ?", [$prevStart, $prevEnd]);
    $messages = $scalar('SELECT COUNT(*) FROM messages WHERE created_at >= ? AND created_at < ?', [$windowStart, $windowEnd]);
    $prevMessages = $scalar('SELECT COUNT(*) FROM messages WHERE created_at >= ? AND created_at < ?', [$prevStart, $prevEnd]);
    $posts = $scalar("SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ?", [$windowStart, $windowEnd]);
    $prevPosts = $scalar("SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ?", [$prevStart, $prevEnd]);

    $delta = fn(int $cur, int $prev): ?float =>
        $prev > 0 ? round((($cur - $prev) / $prev) * 100, 1) : ($cur > 0 ? 100.0 : null);

    // Top pages, top referrers (host + path), channels, device split —
    // current NY window only.
    $topPages = [];
    $referrers = [];
    $channels = [];
    $devices = [];
    try {
        $stmt = db()->prepare(
            'SELECT path, COUNT(*) AS views, COUNT(DISTINCT visitor_hash) AS visitors
             FROM pageviews WHERE created_at >= ? AND created_at < ?
             GROUP BY path ORDER BY views DESC LIMIT 12'
        );
        $stmt->execute([$windowStart, $windowEnd]);
        $topPages = array_map(fn($r) => [
            'path' => (string)$r['path'],
            'views' => (int)$r['views'],
            'visitors' => (int)$r['visitors'],
        ], $stmt->fetchAll());

        try {
            $stmt = db()->prepare(
                'SELECT referrer_host, referrer_path, COUNT(*) AS views
                 FROM pageviews WHERE created_at >= ? AND created_at < ?
                 AND referrer_host IS NOT NULL
                 GROUP BY referrer_host, referrer_path ORDER BY views DESC LIMIT 10'
            );
            $stmt->execute([$windowStart, $windowEnd]);
            $referrers = array_map(fn($r) => [
                'host' => (string)$r['referrer_host'],
                'path' => (string)($r['referrer_path'] ?? ''),
                'views' => (int)$r['views'],
            ], $stmt->fetchAll());
        } catch (Throwable) {
            // Pre-migration DB without referrer_path: host-only fallback.
            $stmt = db()->prepare(
                'SELECT referrer_host, COUNT(*) AS views
                 FROM pageviews WHERE created_at >= ? AND created_at < ?
                 AND referrer_host IS NOT NULL
                 GROUP BY referrer_host ORDER BY views DESC LIMIT 10'
            );
            $stmt->execute([$windowStart, $windowEnd]);
            $referrers = array_map(fn($r) => [
                'host' => (string)$r['referrer_host'],
                'path' => '',
                'views' => (int)$r['views'],
            ], $stmt->fetchAll());
        }

        try {
            $stmt = db()->prepare(
                'SELECT channel, COUNT(*) AS views, COUNT(DISTINCT visitor_hash) AS visitors
                 FROM pageviews WHERE created_at >= ? AND created_at < ?
                 GROUP BY channel ORDER BY views DESC'
            );
            $stmt->execute([$windowStart, $windowEnd]);
            $channels = array_map(fn($r) => [
                'channel' => (string)($r['channel'] ?? 'direct'),
                'views' => (int)$r['views'],
                'visitors' => (int)$r['visitors'],
            ], $stmt->fetchAll());
        } catch (Throwable) { $channels = []; }

        $stmt = db()->prepare(
            'SELECT device, COUNT(*) AS views
             FROM pageviews WHERE created_at >= ? AND created_at < ?
             GROUP BY device ORDER BY views DESC'
        );
        $stmt->execute([$windowStart, $windowEnd]);
        $devices = array_map(fn($r) => [
            'device' => (string)$r['device'],
            'views' => (int)$r['views'],
        ], $stmt->fetchAll());
    } catch (Throwable) { /* table missing — sections render empty */ }

    // Realtime (2026-11-15, Batch B #4): what is happening right now,
    // from the same first-party log. The admin page polls this endpoint;
    // zero pageviews in the last hour raises its alert banner (the
    // 2026-11-14 suspension was found by Syed, not by any system).
    $realtime = [
        'pageviews15m' => $scalar('SELECT COUNT(*) FROM pageviews WHERE created_at >= DATE_SUB(?, INTERVAL 15 MINUTE)', [$nowUtc]),
        'visitors15m' => $scalar('SELECT COUNT(DISTINCT visitor_hash) FROM pageviews WHERE created_at >= DATE_SUB(?, INTERVAL 15 MINUTE)', [$nowUtc]),
        'pageviews60m' => $scalar('SELECT COUNT(*) FROM pageviews WHERE created_at >= DATE_SUB(?, INTERVAL 60 MINUTE)', [$nowUtc]),
        'signups60m' => $scalar("SELECT COUNT(*) FROM users u {$realJoin} WHERE {$realWhere} AND u.created_at >= DATE_SUB(?, INTERVAL 60 MINUTE)", [$nowUtc]),
        'lastPageviewAt' => null,
    ];
    try {
        $stmt = db()->prepare('SELECT MAX(created_at) AS t FROM pageviews');
        $stmt->execute();
        $t = $stmt->fetchColumn();
        $realtime['lastPageviewAt'] = $t ? (string)$t : null;
    } catch (Throwable) { /* stays null */ }

    json([
        'range' => $range,
        'timezone' => 'America/New_York',
        'since' => $since,
        'ga' => [
            'measurementId' => 'G-KNR7541E3G',
            'propertyUrl' => 'https://analytics.google.com/analytics/web/#/a324835995p453783207/',
            // Honest literal: the tag is installed (see index.html), but no
            // GA API call verifies the connection — never 'connected'.
            'status' => 'tag_installed',
        ],
        'overview' => [
            ['key' => 'visitors', 'label' => 'Unique visitors', 'value' => $visitors, 'delta' => $delta($visitors, $prevVisitors)],
            ['key' => 'pageviews', 'label' => 'Pageviews', 'value' => $pageviews, 'delta' => $delta($pageviews, $prevPageviews)],
            ['key' => 'members', 'label' => 'New members', 'value' => $members, 'delta' => $delta($members, $prevMembers)],
            ['key' => 'real_members', 'label' => 'Real signups', 'value' => $realMembers, 'delta' => $delta($realMembers, $prevRealMembers)],
            ['key' => 'biodatas', 'label' => 'Biodatas created', 'value' => $biodatas, 'delta' => $delta($biodatas, $prevBiodatas)],
            ['key' => 'messages', 'label' => 'Messages sent', 'value' => $messages, 'delta' => $delta($messages, $prevMessages)],
            ['key' => 'posts', 'label' => 'Posts published', 'value' => $posts, 'delta' => $delta($posts, $prevPosts)],
        ],
        'traffic' => [
            'labels' => $labels,
            'pageviews' => array_map(fn($d) => $pvCounts[$d] ?? 0, $dayKeys),
            'visitors' => array_map(fn($d) => $visitorCounts[$d] ?? 0, $dayKeys),
        ],
        'signups' => [
            'labels' => $labels,
            'real_today' => $realToday,
            'daily' => array_map(fn($d) => $signupCounts[$d] ?? 0, $dayKeys),
        ],
        'topPages' => $topPages,
        'referrers' => $referrers,
        'channels' => $channels,
        'devices' => $devices,
        'realtime' => $realtime,
        'thinLocations' => adminThinSeoLocations(),
    ]);
}
function adminReports(): void
{
    $status = in_array($_GET['status'] ?? '', ['open', 'actioned', 'dismissed'], true) ? $_GET['status'] : 'open';
    $stmt = db()->prepare('SELECT r.*, u.email AS reporter_email FROM reports r
        JOIN users u ON u.id = r.reporter_id WHERE r.status = ? ORDER BY r.created_at DESC LIMIT 200');
    $stmt->execute([$status]);
    json($stmt->fetchAll());
}

// POST /api/admin/reports/:id/action — apply the admin's CHOSEN action
// (2026-11-11 sweep fix): the body carries the verb — 'hide' hides the
// reported content (the historical behavior, kept as the default so an
// older client sending no verb behaves as before), 'dismiss' closes the
// report without touching any content. Every path records actioned_by/at
// and an audit entry; the reporter's status view and appeal work off the
// resulting status exactly as before.
function adminReportAction(string $reportId): void
{
    $admin = currentUser();
    $body = requestJson();
    $verb = (string)($body['action'] ?? 'hide');
    try {
        if ($verb === 'dismiss') {
            AdminService::dismissReport($reportId, (string)$admin['uid']);
            json(['ok' => true, 'action' => 'dismissed']);
        }
        if ($verb !== 'hide' && $verb !== 'hide_profile') {
            je('Unknown report action.', 400);
        }
        $result = AdminService::actionReport($reportId, (string)$admin['uid']);
        json(['ok' => true, 'action' => $result['action'], 'target_type' => $result['target_type']]);
    } catch (RuntimeException $e) {
        // The test harness signals json() via RuntimeException('JSON_CAPTURED') —
        // that is success, not a report error. Let it bubble.
        if ($e->getMessage() === 'JSON_CAPTURED') throw $e;
        // Only a missing report is a 404. Anything else reaching here is a
        // database/server failure — PDOException is a RuntimeException, so the
        // old code returned its raw message (SQLSTATE text) as a 404. Never
        // leak it: log it server-side and answer a generic 500.
        if ($e->getMessage() === 'Report not found.') je($e->getMessage(), 404);
        logError('admin report action failed', ['report' => $reportId, 'error' => substr($e->getMessage(), 0, 200)]);
        je('Something went wrong. Please try again.', 500);
    }
}

// POST /api/admin/reports/:id/dismiss
function adminReportDismiss(string $reportId): void
{
    // Record who/when like AdminService::dismissReport() does — the inline
    // UPDATE used to leave actioned_by/at NULL, so a dismissed report
    // looked unactioned in the queue and the reporter status view.
    $admin = currentUser();
    db()->prepare("UPDATE reports SET status = 'dismissed', actioned_by = ?, actioned_at = UTC_TIMESTAMP() WHERE id = ?")
        ->execute([(string)($admin['uid'] ?? ''), $reportId]);
    auditLog('report.dismissed', 'report', $reportId);
    json(['ok' => true]);
}

// GET /api/admin/users — searchable, paginated member directory.
//
// The previous version returned a flat LIMIT 100 with no search, so an operator
// could neither find a specific member nor read past the hundredth. Supports
// ?q= (email, display name or id), ?role=, ?verified=, ?blocked= and
// ?limit=/?hasMore.
function adminUsers(): void
{
    $q = trim((string)($_GET['q'] ?? ''));
    $role = $_GET['role'] ?? null;
    $verified = $_GET['verified'] ?? null;
    $blocked = $_GET['blocked'] ?? null;
    $seededOnly = ($_GET['seeded'] ?? null) === '1';
    // QA/test accounts are hidden from the directory by default — they are not
    // members and Syed should never see them next to real people. Opt in with
    // ?include_test=1 for cleanup work.
    $includeTest = ($_GET['include_test'] ?? null) === '1';
    $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));

    $where = [];
    $params = [];

    if (!$includeTest) {
        $where[] = 'u.is_test = 0';
    }

    if ($q !== '') {
        // Escape LIKE metacharacters so a query containing % or _ is literal.
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where[] = '(u.email LIKE ? OR u.display_name LIKE ? OR u.id = ?)';
        $params[] = $like;
        $params[] = $like;
        $params[] = $q;
    }
    if (is_string($role) && in_array($role, ['member', 'matchmaker', 'guardian'], true)) {
        $where[] = 'u.role = ?';
        $params[] = $role;
    }
    if ($verified === '1' || $verified === '0') {
        $where[] = 'u.email_verified = ?';
        $params[] = (int)$verified;
    }
    if ($seededOnly) {
        // Synthetic members created by the daily seeder. The seeded flag
        // is the profiles.is_seeded COLUMN (db/schema.sql — it exists);
        // the seeded-% email pattern is only a fallback signal for rows
        // whose profile is missing. (Phase 1.1: the old comment here
        // claimed "there is no is_seeded column" — false, and it made a
        // seeded profile with a normal-looking email display as genuine.)
        $where[] = "(COALESCE(p.is_seeded, 0) = 1 OR u.email LIKE 'seeded-%')";
    }

    $sql = 'SELECT u.id, u.email, u.display_name, u.role, u.email_verified, u.created_at,
                   u.verification_status, u.is_test,
                   (COALESCE(p.is_seeded, 0) = 1 OR u.email LIKE \'seeded-%\') AS is_seeded,
                   (p.photo_url IS NOT NULL AND p.photo_url <> \'\') AS has_photo,
                   p.is_blocked, p.is_verified AS id_verified, p.city, p.country, p.age
              FROM users u
              LEFT JOIN profiles p ON p.user_id = u.id';
    if ($blocked === '1') $where[] = 'p.is_blocked = 1';
    if ($where) $sql .= ' WHERE ' . implode(' AND ', $where);

    // Real total for the same filters, so the footer can say "25 of 63" instead
    // of the useless "25+". Counting was previously done as count($rows), which
    // is just the page length and told an operator nothing.
    $total = 0;
    try {
        $countSql = 'SELECT COUNT(*) AS n FROM users u LEFT JOIN profiles p ON p.user_id = u.id';
        if ($where) $countSql .= ' WHERE ' . implode(' AND ', $where);
        $cstmt = db()->prepare($countSql);
        $cstmt->execute($params);
        $total = (int)($cstmt->fetch()['n'] ?? 0);
    } catch (Throwable $e) {
        error_log('[api] admin/users count failed: ' . substr($e->getMessage(), 0, 100));
    }

    // Real members first (newest first), seeded profiles after — the daily
    // seeder would otherwise bury real signups under newer fake profiles.
    $sql .= ' ORDER BY is_seeded ASC, u.created_at DESC, u.id DESC LIMIT ' . ($limit + 1);

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // One extra row tells us whether another page exists without a COUNT(*).
    $hasMore = count($rows) > $limit;
    if ($hasMore) array_pop($rows);

    foreach ($rows as &$r) {
        $r['is_blocked'] = (bool)($r['is_blocked'] ?? false);
        $r['has_photo'] = (bool)($r['has_photo'] ?? false);
        $r['id_verified'] = (bool)($r['id_verified'] ?? false);
        $r['email_verified'] = (bool)($r['email_verified'] ?? false);
        $r['is_seeded'] = (bool)($r['is_seeded'] ?? false);
        $r['is_test'] = (bool)($r['is_test'] ?? false);
    }
    unset($r);

    json(['rows' => $rows, 'hasMore' => $hasMore, 'count' => count($rows), 'total' => $total]);
}

// GET /api/admin/deleted-profiles — why members left, newest first.
//
// Reads the account_deletion_feedback rows written at delete time (the user
// row itself is gone, so this table is the only record). Read-only by design:
// the API exposes no mutation route for this table. Tolerates the table not
// existing yet (migration pending) by returning an empty list instead of 500ing.
function adminDeletedProfiles(): void
{
    $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    // Filters (2026-11-09): the exit data's whole point is "why are people
    // leaving", but the page could only eyeball rows. reason = one of the
    // exit-survey keys (or 'none' for no answer); q = free text across
    // name, email and what they said.
    $reason = trim((string)($_GET['reason'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));
    // Test deletions (Syed's rule, 2026-11-17): the bot's QA deletions are
    // marked is_test at delete time. test=exclude hides them (the admin
    // page's default, so the list reads as real member churn), test=only
    // shows just them, anything else includes them.
    $testMode = trim((string)($_GET['test'] ?? ''));
    try {
        deletionFeedbackEnsureTest(db());
    } catch (Throwable) { /* the reads below tolerate a missing table */ }
    // Pause-vs-deletion split (2026-12-14): pause rows share the table
    // (kind='pause') and must never inflate deletion counts. Pre-
    // migration databases have no kind column and no pause rows (the
    // writer drops them rather than miscount), so probe and degrade.
    $hasKind = false;
    try {
        $hasKind = (bool)db()->query("SHOW COLUMNS FROM account_deletion_feedback LIKE 'kind'")->fetchAll();
    } catch (Throwable) { /* table missing — handled below */ }
    $where = $hasKind ? ["kind = 'deletion'"] : [];
    $params = [];
    if ($testMode === 'exclude') {
        $where[] = 'is_test = 0';
    } elseif ($testMode === 'only') {
        $where[] = 'is_test = 1';
    }
    if ($reason !== '') {
        if ($reason === 'none') {
            $where[] = '(reason IS NULL OR reason = \'\')';
        } elseif (preg_match('/^[a-z0-9_]+$/', $reason)) {
            $where[] = 'reason = ?';
            $params[] = $reason;
        }
    }
    if ($q !== '') {
        $where[] = '(display_name LIKE ? OR email LIKE ? OR detail LIKE ?)';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
    }
    $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

    $total = 0;
    try {
        $countStmt = db()->prepare("SELECT COUNT(*) AS n FROM account_deletion_feedback {$whereSql}");
        $countStmt->execute($params);
        $total = (int)($countStmt->fetch()['n'] ?? 0);
    } catch (Throwable) {
        json(['rows' => [], 'total' => 0, 'hasMore' => false, 'byReason' => []]);
    }

    // Reason breakdown across ALL leavers in the current test scope (not
    // the filtered page): the distribution is the answer, and filtering
    // by one reason must not hide the size of the others. The test scope
    // DOES apply — otherwise the chip counts would include hidden test
    // deletions and disagree with the visible rows.
    $byReason = [];
    $pauseByReason = [];
    try {
        $scopeParts = [];
        if ($testMode === 'exclude') $scopeParts[] = 'is_test = 0';
        if ($testMode === 'only') $scopeParts[] = 'is_test = 1';
        if ($hasKind) $scopeParts[] = "kind = 'deletion'";
        $scopeSql = $scopeParts === [] ? '' : ' WHERE ' . implode(' AND ', $scopeParts);
        foreach (db()->query("SELECT reason, COUNT(*) AS n FROM account_deletion_feedback{$scopeSql} GROUP BY reason")->fetchAll() as $r) {
            $byReason[($r['reason'] ?? '') === '' ? 'none' : (string)$r['reason']] = (int)$r['n'];
        }
        if ($hasKind) {
            $pauseParts = array_filter($scopeParts, static fn($p) => $p !== "kind = 'deletion'");
            $pauseParts[] = "kind = 'pause'";
            foreach (db()->query("SELECT reason, COUNT(*) AS n FROM account_deletion_feedback WHERE " . implode(' AND ', $pauseParts) . ' GROUP BY reason')->fetchAll() as $r) {
                $pauseByReason[($r['reason'] ?? '') === '' ? 'none' : (string)$r['reason']] = (int)$r['n'];
            }
        }
    } catch (Throwable) { /* breakdown is advisory; the rows still load */ }

    $stmt = db()->prepare("SELECT id, user_id, display_name, email, city, country, joined_at, reason, detail, is_test, created_at FROM account_deletion_feedback {$whereSql} ORDER BY created_at DESC, id DESC LIMIT ? OFFSET ?");
    foreach ($params as $i => $p) {
        $stmt->bindValue($i + 1, $p);
    }
    $stmt->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
    $stmt->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    // How many test deletions exist in total — the page shows this as
    // "N test deletions hidden" while they are excluded, so the operator
    // knows the filter is doing something.
    $testTotal = 0;
    try {
        $testTotal = (int)(db()->query('SELECT COUNT(*) AS n FROM account_deletion_feedback WHERE is_test = 1')->fetch()['n'] ?? 0);
    } catch (Throwable) { /* advisory only */ }

    json(['rows' => $rows, 'total' => $total, 'hasMore' => ($offset + $limit < $total), 'byReason' => $byReason, 'pauseByReason' => $pauseByReason, 'testTotal' => $testTotal]);
}

// GET /api/admin/queue — one ranked moderation worklist.
//
// Open reports and pending verifications merged, severity-first, with item age
// so an operator can see what is about to breach an SLA. Replaces the separate
// Reports and Verifications tabs that hid the real workload from each other.
function adminModerationQueue(): void
{
    $openReports = db()->query("SELECT r.id, r.reporter_id, r.target_type, r.target_id, r.reason, r.created_at,
                                       u.display_name AS reporter_name
                                  FROM reports r
                                  LEFT JOIN users u ON u.id = r.reporter_id
                                 WHERE r.status = 'open'
                                 ORDER BY r.created_at ASC LIMIT 200")
        ->fetchAll();

    $pending = db()->query("SELECT v.id, v.kind, v.created_at, u.display_name AS member_name, u.email
                              FROM verifications v
                              LEFT JOIN users u ON u.id = v.user_id
                             WHERE v.status = 'pending' AND v.kind IN ('selfie', 'id_document')
                             ORDER BY v.created_at ASC LIMIT 200")
        ->fetchAll();

    $now = time();
    $items = [];

    foreach ($openReports as $r) {
        $ageHours = (int)floor(($now - strtotime((string)$r['created_at'])) / 3600);
        $items[] = [
            'kind' => 'report',
            'id' => $r['id'],
            'title' => (string)$r['reason'],
            'subtitle' => 'Reported ' . $r['target_type'] . ' by ' . ($r['reporter_name'] ?: 'member'),
            'targetId' => $r['target_id'],
            'createdAt' => $r['created_at'],
            'ageHours' => $ageHours,
            // Older and safety-critical work first.
            'severity' => $ageHours >= 24 ? 'urgent' : 'normal',
        ];
    }
    foreach ($pending as $v) {
        $ageHours = (int)floor(($now - strtotime((string)$v['created_at'])) / 3600);
        $items[] = [
            'kind' => 'verification',
            'id' => $v['id'],
            'title' => ucfirst((string)$v['kind']) . ' verification',
            'subtitle' => ($v['member_name'] ?: 'Member') . ' - ' . ($v['email'] ?? ''),
            'targetId' => null,
            'createdAt' => $v['created_at'],
            'ageHours' => $ageHours,
            'severity' => $ageHours >= 48 ? 'urgent' : 'normal',
        ];
    }

    usort($items, static function (array $a, array $b): int {
        if ($a['severity'] !== $b['severity']) return $a['severity'] === 'urgent' ? -1 : 1;
        return $b['ageHours'] <=> $a['ageHours'];
    });

    json([
        'items' => $items,
        'openReports' => count($openReports),
        'pendingVerifications' => count($pending),
        'urgent' => count(array_filter($items, static fn(array $i): bool => $i['severity'] === 'urgent')),
    ]);
}

// POST /api/admin/verifications/bulk { ids:[], verb, note }
// Bulk review. Approving forty identity documents one click at a time is not an
// operable queue; this is the single biggest ergonomic win in the panel.
function adminVerificationBulk(): void
{
    $payload = requestJson();
    $ids = $payload['ids'] ?? [];
    $verb = strtolower((string)($payload['verb'] ?? 'approve'));
    $note = sanitizeText((string)($payload['note'] ?? ''), 500);

    if (!is_array($ids) || !$ids) {
        je('Provide a non-empty ids array.', 400);
    }
    if (!in_array($verb, ['approve', 'reject'], true)) {
        je('Verb must be approve or reject.', 400);
    }
    // Bound the batch so a fat-fingered request cannot lock the table.
    if (count($ids) > 200) {
        je('Bulk actions are limited to 200 items at a time.', 400);
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $probe = db()->prepare("SELECT id, user_id, kind FROM verifications WHERE id IN ({$placeholders}) AND status = 'pending'");
    $probe->execute($ids);
    $rows = $probe->fetchAll();
    if (!$rows) {
        json(['ok' => true, 'affected' => 0, 'message' => 'Nothing pending in that selection.']);
    }

    $actor = requireAuthUser();
    if ($verb === 'approve') {
        $up = db()->prepare("UPDATE verifications SET status='approved', reviewed_by=?, reviewed_at=UTC_TIMESTAMP(), review_note=? WHERE id IN ({$placeholders})");
        $up->execute(array_merge([$actor['uid'], $note ?: null], $ids));
        // Badge follows the table (syncVerificationBadge): a member with at
        // least one approved ID document earns the ID badge, otherwise the
        // photo badge — and a selfie approval never demotes an existing ID
        // badge. One call per affected user keeps the update set tight.
        $affectedUsers = array_unique(array_map(static fn($r) => (string)$r['user_id'], $rows));
        foreach ($affectedUsers as $uid) {
            syncVerificationBadge($uid);
        }
    } else {
        $up = db()->prepare("UPDATE verifications SET status='rejected', reviewed_by=?, reviewed_at=UTC_TIMESTAMP(), review_note=? WHERE id IN ({$placeholders})");
        $up->execute(array_merge([$actor['uid'], $note ?: 'Photo was not clear enough - please resubmit.'], $ids));
        // Same revocation semantics as the single-reject path: a rejection
        // clears the badge only when the member has no other approved
        // verification left; otherwise the badge follows the remaining one.
        $affectedUsers = array_unique(array_map(static fn($r) => (string)$r['user_id'], $rows));
        foreach ($affectedUsers as $uid) {
            syncVerificationBadge($uid);
        }
    }

    $n = count($rows);
    auditLog('verification.bulk_' . $verb, 'verification', implode(',', array_column($rows, 'id')), [
        'count' => $n,
        'note' => $note,
    ]);
    json(['ok' => true, 'affected' => $n]);
}
function adminUserDetail(string $userId): void
{
    $stmt = db()->prepare(
        'SELECT u.id, u.email, u.display_name, u.role, u.email_verified, u.is_admin, u.created_at,
                p.display_name AS profile_name, p.age, p.city, p.country, p.sect, p.profession,
                p.bio, p.username, p.is_blocked, p.is_verified AS id_verified,
                p.education_level, p.marital_status, p.height_cm, p.photo_url,
                p.prayer, p.marja, p.languages,
                (p.photo_url IS NOT NULL AND p.photo_url <> \'\') AS has_photo,
                p.visibility, p.photos_visibility
           FROM users u
           LEFT JOIN profiles p ON p.user_id = u.id
          WHERE u.id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) {
        je('Member not found.', 404);
    }
    $user['has_photo'] = (bool)($user['has_photo'] ?? false);
    // Read-view audit (2026-12-14): opening a member's detail drawer
    // exposes email/bio/reports — log the read before returning it.
    auditLog('user.detail_viewed', 'user', $userId, []);

    // One malformed sub-query here used to 500 the entire endpoint and blank the
    // drawer. Fetch the optional sections independently so a missing table on an
    // older database degrades that one section instead of the whole panel.
    $section = static function (string $sql, array $args = []) {
        try {
            $st = db()->prepare($sql);
            $st->execute($args);
            return $st->fetchAll();
        } catch (Throwable $e) {
            error_log('[api] admin/user detail section failed: ' . substr($e->getMessage(), 0, 140));
            return [];
        }
    };

    // messages is normalised: there is no receiver_id column. The recipient is
    // on conversations, so the count has to join through it.
    $messageCount = static function (string $userId): int {
        try {
            $st = db()->prepare(
                'SELECT COUNT(*) AS n FROM messages m
                   JOIN conversations c ON c.id = m.conversation_id
                  WHERE c.user_a = ? OR c.user_b = ?'
            );
            $st->execute([$userId, $userId]);
            return (int)($st->fetch()['n'] ?? 0);
        } catch (Throwable $e) {
            error_log('[api] admin/user message count failed: ' . substr($e->getMessage(), 0, 140));
            return 0;
        }
    };

    json([
        'user' => $user,
        'reports' => $section('SELECT id, target_type, target_id, reason, status, created_at FROM reports WHERE target_id = ? ORDER BY created_at DESC LIMIT 20', [$userId]),
        'verifications' => $section('SELECT id, kind, status, review_note, created_at, reviewed_at FROM verifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 20', [$userId]),
        // NOTE (2026-11-10): the interests table has NO id column — its PK is
        // (from_user_id, to_user_id). Selecting id here threw on every call
        // and the $section catch silently returned [], so the drawer showed
        // no interests for any member while the table held real rows.
        'interests' => $section('SELECT from_user_id, to_user_id, created_at FROM interests WHERE from_user_id = ? OR to_user_id = ? ORDER BY created_at DESC LIMIT 20', [$userId, $userId]),
        'audit' => $section('SELECT id, actor_email, action, created_at, meta FROM admin_audit WHERE target_id = ? ORDER BY created_at DESC LIMIT 20', [$userId]),
        'messageCount' => $messageCount($userId),
    ]);
}

// GET /api/admin/audit — the immutable trail.
// Supports ?action= to filter (e.g. ?action=biodata.created for the Biodata
// Maker admin page — without it that page received the latest 200 rows of
// every action and showed "0 fields" on all of them).
function adminAuditList(): void
{
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $action = trim((string)($_GET['action'] ?? ''));
    // Filters (2026-11-09): the trail was newest-100-only, so finding "who
    // approved verification X last month" meant scrolling and re-loading.
    // actor = admin email (prefix match), q = free text across action,
    // target and actor. All LIKEs are bound parameters, never interpolated.
    $actor = trim((string)($_GET['actor'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));
    $where = [];
    $params = [];
    if ($action !== '' && preg_match('/^[a-z0-9_.-]+$/i', $action)) {
        $where[] = 'action = ?';
        $params[] = $action;
    }
    if ($actor !== '') {
        $where[] = 'actor_email LIKE ?';
        $params[] = '%' . $actor . '%';
    }
    if ($q !== '') {
        $where[] = '(action LIKE ? OR target_type LIKE ? OR target_id LIKE ? OR actor_email LIKE ?)';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
        $params[] = '%' . $q . '%';
    }
    $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
    $stmt = db()->prepare("SELECT id, actor_id, actor_email, action, target_type, target_id, meta, created_at
                           FROM admin_audit {$whereSql} ORDER BY created_at DESC, id DESC LIMIT {$limit} OFFSET {$offset}");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    foreach ($rows as &$r) {
        $decoded = json_decode((string)($r['meta'] ?? ''), true);
        $r['meta'] = is_array($decoded) ? $decoded : [];
    }
    unset($r);
    json($rows);
}

// POST /api/admin/users/:id/role { role } — approve a matchmaker/guardian (or
// revoke back to member). Revoking never deletes data; it only stops new drafts.
// GET /api/admin/funnel — where members drop out of activation.
//
// registered -> email verified -> profile published -> ID verified -> interest
// exchanged -> mutual match. Each step is a plain COUNT so it stays cheap on
// shared hosting.
// GET /api/admin/wali — every companion link a member has issued.
//
// AdminGuardians previously rendered fixture data. This reads the real
// wali_links table. The share TOKEN is deliberately NOT returned: it is the
// bearer credential that opens a read-only view of that member's profile, so it
// must never be exposed in an admin list.
function adminWaliLinks(): void
{
    try {
        // wali_links has no `id` column (the token is the primary key).
        // Selecting the wrong names here is what kept this endpoint
        // reporting "not available" forever. Both revoke paths (member and
        // admin) stamp revoked_at — the member's restore window keys on it.
        //
        // The token itself is NEVER returned. It is the bearer credential that
        // opens a read-only view of that member's profile, so an admin list must
        // not be a way to harvest one. A truncated SHA-256 of it is enough to
        // key a row without exposing anything reversible.
        $rows = db()->query(
            'SELECT LEFT(SHA2(w.token, 256), 12) AS ref,
                    w.user_id, w.created_at, w.revoked,
                    u.display_name AS member_name, u.email,
                    p.display_name AS profile_name,
                    p.guardian_name, p.guardian_email
               FROM wali_links w
               LEFT JOIN users u ON u.id = w.user_id
               LEFT JOIN profiles p ON p.user_id = w.user_id
              WHERE COALESCE(u.is_test, 1) = 0
              ORDER BY w.created_at DESC
              LIMIT 200'
        )->fetchAll();
    } catch (Throwable $e) {
        // Older databases may not have wali_links yet; report honestly rather
        // than 500-ing the whole panel.
        error_log('[api] admin/wali unavailable: ' . substr($e->getMessage(), 0, 120));
        json(['rows' => [], 'available' => false]);
    }

    foreach ($rows as &$r) {
        $r['active'] = (int)($r['revoked'] ?? 0) === 0;
        unset($r['revoked']);
    }
    unset($r);

    json(['rows' => $rows, 'available' => true]);
}

// POST /api/admin/wali/:ref/revoke — kill a compromised companion link.
//
// The ref is the 12-char SHA-256 prefix adminWaliLinks() returns; the token
// itself is never exposed, so revocation matches on the same prefix. An admin
// asked to kill a link had no UI path at all — the member page could revoke,
// the admin page could only watch.
function adminWaliRevoke(string $ref): void
{
    $admin = requireAdminUser();
    if (!preg_match('/^[0-9a-f]{12}$/', $ref)) {
        je('Unknown companion link.', 404);
    }
    // revoked_at MUST be stamped here, exactly as the member revoke in
    // routes/wali.php stamps it: the member's 24h restore window is keyed
    // on revoked_at, and a NULL there reads as "revoked more than 24 hours
    // ago" forever — an admin-revoked link could never be restored
    // (2026-11-11 sweep fix).
    $stmt = db()->prepare('UPDATE wali_links SET revoked = 1, revoked_at = UTC_TIMESTAMP() WHERE LEFT(SHA2(token, 256), 12) = ? AND revoked = 0');
    $stmt->execute([$ref]);
    if ($stmt->rowCount() === 0) {
        je('Link not found or already revoked.', 404);
    }
    auditLog('wali.revoked', 'wali_link', $ref, ['by' => (string)($admin['uid'] ?? $admin['id'] ?? '')]);
    json(['ok' => true, 'ref' => $ref]);
}

// ── Verification badge: ONE derivation, from ONE table ────────────────────
// The verifications table is the single source of truth for every verification
// decision (2026-11-09 unification). Best approved record wins:
// id_document > selfie > account review. An account-only approval keeps the
// member verified (is_verified=1) with kind 'none' — exactly the badge the
// accounts queue has always granted; a document tier is never overwritten by
// an account decision, and a rejection clears the badge only when no approved
// record remains. Every decide path (account, document, bulk) calls this
// instead of writing the badge inline, so the two queues can never disagree
// about what a member's card shows.
function syncVerificationBadge(string $userId): void
{
    try {
        $best = db()->prepare(
            "SELECT kind FROM verifications WHERE user_id = ? AND status = 'approved'
              ORDER BY (kind = 'id_document') DESC, (kind = 'selfie') DESC, reviewed_at DESC LIMIT 1"
        );
        $best->execute([$userId]);
        $row = $best->fetch();
    } catch (Throwable) {
        return; // table not migrated yet — leave the badge as it is
    }
    if (!$row) {
        try {
            db()->prepare("UPDATE profiles SET is_verified = 0, verified_kind = 'none', updated_at = UTC_TIMESTAMP() WHERE user_id = ?")
                ->execute([$userId]);
        } catch (Throwable) { /* member may have no profile row yet */ }
        return;
    }
    $kind = (string)($row['kind'] ?? '');
    if ($kind === 'account') {
        // Account review alone: verified, no document tier.
        try {
            db()->prepare("UPDATE profiles SET is_verified = 1, verified_kind = CASE WHEN verified_kind IN ('id_document', 'selfie') THEN verified_kind ELSE 'none' END, updated_at = UTC_TIMESTAMP() WHERE user_id = ?")
                ->execute([$userId]);
        } catch (Throwable) { /* member may have no profile row yet */ }
        return;
    }
    $kind = in_array($kind, ['selfie', 'id_document'], true) ? $kind : 'selfie';
    try {
        db()->prepare("UPDATE profiles SET is_verified = 1, verified_kind = CASE WHEN verified_kind = 'id_document' THEN 'id_document' ELSE ? END, updated_at = UTC_TIMESTAMP() WHERE user_id = ?")
            ->execute([$kind, $userId]);
    } catch (Throwable) { /* member may have no profile row yet */ }
}

// GET /api/admin/verification-queue
//
// Accounts waiting for a human to review them. Returning bare user rows would
// force a moderator to open each profile and judge it from scratch, so every
// row carries the evidence the decision needs: profile completeness, photo
// count, whether the email was confirmed, how long the account has waited, and
// whether it looks like a duplicate. Flags are advisory — they never auto-decide.
function adminVerificationQueue(): void
{
    $status = (string)($_GET['status'] ?? 'unverified');
    if (!in_array($status, ['unverified', 'verified', 'rejected', 'all'], true)) {
        $status = 'unverified';
    }
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
    // Declutter segments (2026-12-14, operational only): the unverified
    // queue mixed real email-confirmed members awaiting review with
    // unconfirmed, test/seed and profile-less shells, so the headline
    // count described mostly accounts nobody should review. Segments
    // are mutually exclusive (test/seed first, then shell, then
    // unconfirmed, then ready) and counted with real COUNT(*) queries,
    // never from the LIMITed page. No bulk reject / mark-test action is
    // offered for clearing them, and no public/member count changes.
    $segment = (string)($_GET['segment'] ?? 'ready');
    if (!in_array($segment, ['ready', 'email_unconfirmed', 'test_seed', 'shell', 'all'], true)) {
        $segment = 'ready';
    }
    $testSeed = "(u.is_test = 1 OR u.email LIKE 'seeded-%@shiarishta.com' OR COALESCE(p.is_seeded, 0) = 1 OR COALESCE(p.is_demo, 0) = 1)";
    $shell = "(p.user_id IS NULL OR (TRIM(COALESCE(p.city, '')) = '' AND TRIM(COALESCE(p.country, '')) = '' AND TRIM(COALESCE(p.bio, '')) = '' AND TRIM(COALESCE(p.gender, '')) = ''))";
    $segmentWhere = [
        'test_seed' => $testSeed,
        'shell' => "NOT {$testSeed} AND {$shell}",
        'email_unconfirmed' => "NOT {$testSeed} AND NOT {$shell} AND u.email_verified = 0",
        'ready' => "NOT {$testSeed} AND NOT {$shell} AND u.email_verified = 1",
        'all' => '1 = 1',
    ];

    // The queue lists FROM the verifications table (2026-11-09 unification):
    // each user is joined to their account-review row (kind='account'); a
    // member with no row has never been reviewed. The status shown is
    // derived from that row, not from users.verification_status — the two
    // can no longer disagree, because the table is the only writer.
    $where = 'u.is_admin = 0';
    $params = [];
    // Phase 1.2 queue hygiene: a member whose identity document (selfie or
    // ID) is ALREADY approved is not "awaiting review" — they leave the
    // unverified queue even if no account-review row exists yet.
    $docApproved = "NOT EXISTS (SELECT 1 FROM verifications vd WHERE vd.user_id = u.id AND vd.status = 'approved' AND vd.kind IN ('selfie', 'id_document'))";
    if ($status === 'verified') {
        $where .= " AND v.status = 'approved'";
    } elseif ($status === 'rejected') {
        $where .= " AND v.status = 'rejected'";
    } elseif ($status === 'unverified') {
        $where .= " AND (v.id IS NULL OR v.status = 'pending')";
        $where .= ' AND ' . $docApproved;
        $where .= ' AND (' . $segmentWhere[$segment] . ')';
    }

    try {
        $rows = db()->prepare(
            "SELECT u.id, u.email, u.display_name, u.created_at,
                    CASE WHEN v.status = 'approved' THEN 'verified' WHEN v.status = 'rejected' THEN 'rejected' ELSE 'unverified' END AS verification_status,
                    u.verified_at, u.verification_note, u.email_verified, u.is_test,
                    p.is_seeded, p.is_demo,
                    p.display_name AS profile_name, p.age, p.gender, p.city, p.country,
                    p.sect, p.profession, p.education_level, p.username, p.bio,
                    p.photo_url, p.marital_status, p.religiosity
               FROM users u
               LEFT JOIN verifications v ON v.user_id = u.id AND v.kind = 'account'
               LEFT JOIN profiles p ON p.user_id = u.id
              WHERE {$where}
              ORDER BY u.created_at ASC
              LIMIT {$limit}"
        );
        $rows->execute($params);
        $list = $rows->fetchAll();
    } catch (Throwable $e) {
        error_log('[api] admin/verification-queue unavailable: ' . substr($e->getMessage(), 0, 140));
        json(['rows' => [], 'available' => false, 'counts' => null]);
    }

    $ids = array_column($list, 'id');
    $photoCounts = [];
    $reportsBy = [];
    $waliBy = [];
    $verifBy = [];
    $pendingDocBy = [];
    $dupes = [];

    if ($ids) {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $load = static function (string $sql, array $args) use (&$photoCounts, &$reportsBy, &$waliBy, &$verifBy, &$pendingDocBy) {
            try {
                $st = db()->prepare($sql);
                $st->execute($args);
                return $st->fetchAll();
            } catch (Throwable) {
                return null; // optional evidence on an older database
            }
        };
        foreach ((array)$load("SELECT user_id, COUNT(*) AS n FROM profile_photos WHERE user_id IN ({$ph}) GROUP BY user_id", $ids) as $r) {
            $photoCounts[(string)$r['user_id']] = (int)$r['n'];
        }
        foreach ((array)$load("SELECT target_id, COUNT(*) AS n FROM reports WHERE status = 'open' AND target_id IN ({$ph}) GROUP BY target_id", $ids) as $r) {
            $reportsBy[(string)$r['target_id']] = (int)$r['n'];
        }
        foreach ((array)$load("SELECT user_id, COUNT(*) AS n FROM wali_links WHERE revoked_at IS NULL AND user_id IN ({$ph}) GROUP BY user_id", $ids) as $r) {
            $waliBy[(string)$r['user_id']] = (int)$r['n'];
        }
        foreach ((array)$load("SELECT user_id, COUNT(*) AS n FROM verifications WHERE status = 'approved' AND kind IN ('selfie', 'id_document') AND user_id IN ({$ph}) GROUP BY user_id", $ids) as $r) {
            $verifBy[(string)$r['user_id']] = (int)$r['n'];
        }
        // Pending identity documents (2026-11-09, P0 batch): the cross-state
        // chip in AdminVerifyAccounts — an account whose ID doc is still
        // waiting must not be rejected blindly from the accounts queue.
        // Kind-filtered: an account-review row is not a document.
        foreach ((array)$load("SELECT user_id, COUNT(*) AS n FROM verifications WHERE status = 'pending' AND kind IN ('selfie', 'id_document') AND user_id IN ({$ph}) GROUP BY user_id", $ids) as $r) {
            $pendingDocBy[(string)$r['user_id']] = (int)$r['n'];
        }

        // Same display name AND same city is the shape a re-registration or a
        // sock-puppet takes. Surfacing it lets a human make the call.
        try {
            $st = db()->prepare(
                "SELECT LOWER(p.display_name) AS nm, LOWER(COALESCE(p.city,'')) AS ct, COUNT(*) AS n
                   FROM profiles p JOIN users u2 ON u2.id = p.user_id
                  WHERE p.user_id IN ({$ph}) AND u2.is_admin = 0
                  GROUP BY nm, ct HAVING n > 1"
            );
            $st->execute($ids);
            foreach ($st->fetchAll() as $r) {
                $dupes[strtolower((string)$r['nm'] . '|' . (string)$r['ct'])] = (int)$r['n'];
            }
        } catch (Throwable) { /* optional evidence */ }
    }

    $now = time();
    foreach ($list as &$r) {
        $id = (string)$r['id'];
        $complete = 0;
        foreach (['profile_name', 'age', 'gender', 'city', 'sect', 'profession', 'education_level'] as $f) {
            if (!empty($r[$f])) $complete++;
        }
        $photoN = $photoCounts[$id] ?? (empty($r['photo_url']) ? 0 : 1);

        $flags = [];
        if (empty($r['bio'])) $flags[] = 'no_bio';
        if ($photoN === 0) $flags[] = 'no_photo';
        if ((int)($r['email_verified'] ?? 0) === 0) $flags[] = 'email_unconfirmed';
        if (empty($r['sect'])) $flags[] = 'no_sect';
        if (($reportsBy[$id] ?? 0) > 0) $flags[] = 'open_report';

        $ageDays = (int)floor(($now - strtotime((string)$r['created_at'] . ' UTC')) / 86400);
        if ($ageDays >= 7) $flags[] = 'waiting_7d';
        // Phase 1.2: the one-click Verify button is disabled with a stated
        // reason on rows with nothing to verify against (0 photos AND no
        // bio) — the UI renders this text instead of a live button.
        $r['verifyBlockReason'] = ($photoN === 0 && trim((string)($r['bio'] ?? '')) === '')
            ? 'No photo and no bio yet — there is nothing to verify this account against.'
            : null;

        $dupKey = strtolower((string)($r['profile_name'] ?? $r['display_name']) . '|' . strtolower((string)($r['city'] ?? '')));

        $r['evidence'] = [
            'completeness' => (int)round(($complete / 7) * 100),
            'photos' => (int)$photoN,
            'hasWali' => (int)($waliBy[$id] ?? 0) > 0,
            'documentApproved' => (int)($verifBy[$id] ?? 0) > 0,
            'documentPending' => (int)($pendingDocBy[$id] ?? 0) > 0,
            'openReports' => (int)($reportsBy[$id] ?? 0),
            'accountAgeDays' => max(0, $ageDays),
            'duplicateOf' => $dupes[$dupKey] ?? null,
        ];
        $r['flags'] = $flags;
        // Highest-signal first, then longest-waiting: a moderator should never
        // have to scroll to find the account that most needs judgement.
        $r['priority'] = ($reportsBy[$id] ?? 0) > 0 ? 3 : ($complete >= 6 ? 2 : 1);
    }
    unset($r);

    // Phase 1.2 bulk-review view: ?sort=wait lists oldest first (longest
    // waiting first) so the 72-day-old rows surface instead of sinking.
    $sortWait = (string)($_GET['sort'] ?? '') === 'wait';
    usort($list, static function ($a, $b) use ($sortWait) {
        if ($sortWait) {
            return strcmp((string)($a['created_at'] ?? ''), (string)($b['created_at'] ?? ''));
        }
        if ($a['priority'] !== $b['priority']) return $b['priority'] <=> $a['priority'];
        return $b['evidence']['accountAgeDays'] <=> $a['evidence']['accountAgeDays'];
    });

    // Phase 1.1: headline counts use the canonical real-member predicate
    // (they were is_admin=0 only, while the segments below separated
    // test/seeded — two different totals for one queue). Segment counts
    // remain the triage breakdown of the full queue and are labelled as
    // such in the UI.
    $counts = ['unverified' => 0, 'verified' => 0, 'rejected' => 0];
    try {
        foreach (db()->query(
            "SELECT CASE WHEN v.status = 'approved' THEN 'verified' WHEN v.status = 'rejected' THEN 'rejected' ELSE 'unverified' END AS s, COUNT(*) AS n
               FROM users u LEFT JOIN verifications v ON v.user_id = u.id AND v.kind = 'account'
               " . realMemberJoin() . "
              WHERE " . realMemberPredicate() . " GROUP BY s"
        )->fetchAll() as $r) {
            $counts[(string)$r['s']] = (int)$r['n'];
        }
        // Document-approved members are verified in every sense that
        // matters and are out of the awaiting queue (see $docApproved).
        $counts['documentVerified'] = verificationCounts()['documentVerified'];
    } catch (Throwable) { /* counts are decorative */ }

    // True per-segment counts within the unverified queue (real COUNT,
    // not the page size). They sum to counts.unverified.
    $segmentCounts = ['ready' => 0, 'email_unconfirmed' => 0, 'test_seed' => 0, 'shell' => 0];
    foreach (array_keys($segmentCounts) as $segKey) {
        try {
            $row = db()->query(
                "SELECT COUNT(*) AS n FROM users u
                   LEFT JOIN verifications v ON v.user_id = u.id AND v.kind = 'account'
                   LEFT JOIN profiles p ON p.user_id = u.id
                  WHERE u.is_admin = 0 AND (v.id IS NULL OR v.status = 'pending')
                    AND {$docApproved}
                    AND ({$segmentWhere[$segKey]})"
            )->fetch();
            $segmentCounts[$segKey] = (int)($row['n'] ?? 0);
        } catch (Throwable) { /* advisory */ }
    }

    json(['rows' => $list, 'available' => true, 'counts' => $counts, 'segment' => $segment, 'segmentCounts' => $segmentCounts,
        // Phase 1.2: named sub-counts from the one function, for the
        // labelled verified strip on this page.
        'verification' => verificationCounts()]);
}

// GET /api/admin/funnel — where members drop out of activation.
/**
 * Shared write path for manual verification decisions.
 *
 * Every decision is audited with the actor, the subject, the note and the flags
 * that were visible at decision time. On a platform where an admin can mark a
 * real person's account as reviewed, "who approved this and why" has to be
 * answerable months later.
 */
function applyVerification(string $userId, string $decision, ?string $note, array $flags = []): bool
{
    if (!in_array($decision, ['approve', 'reject'], true)) {
        je('decision must be approve or reject.', 400);
    }

    $probe = db()->prepare("SELECT id, verification_status FROM users WHERE id = ? LIMIT 1");
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) return false;

    $actor = currentUser();
    $next = $decision === 'approve' ? 'verified' : 'rejected';

    db()->prepare(
        'UPDATE users
            SET verification_status = ?, verified_by = ?, verified_at = UTC_TIMESTAMP(), verification_note = ?
          WHERE id = ?'
    )->execute([$next, (string)($actor['uid'] ?? ''), $note, $userId]);

    // The profile badge reads profiles.is_verified, not users.verification_status.
    // Without this sync, an admin approval never showed the verified check on
    // the member's card — verification looked broken. The badge is derived
    // from the verifications table (syncVerificationBadge, above), never
    // written inline, so the two queues cannot disagree about it.
    //
    // The account decision itself is recorded in the verifications table as
    // a kind='account' row — one per member, updated in place — so the
    // accounts queue lists from the table instead of from a second status
    // column that drifted from it. users.verification_status stays as a
    // cached mirror (existing readers + the queue filter), but it is
    // written ONLY here, in the same call as the table row. storage_path
    // is NOT NULL on the table; 'account-review' marks a row with no file.
    try {
        $acc = db()->prepare("SELECT id FROM verifications WHERE user_id = ? AND kind = 'account' LIMIT 1");
        $acc->execute([$userId]);
        $accRow = $acc->fetch();
        $accStatus = $next === 'verified' ? 'approved' : 'rejected';
        if ($accRow) {
            db()->prepare("UPDATE verifications SET status = ?, reviewed_by = ?, reviewed_at = UTC_TIMESTAMP(), review_note = ? WHERE id = ?")
                ->execute([$accStatus, (string)($actor['uid'] ?? ''), $note, $accRow['id']]);
        } else {
            db()->prepare("INSERT INTO verifications (id, user_id, kind, storage_path, status, reviewed_by, reviewed_at, review_note) VALUES (?, ?, 'account', 'account-review', ?, ?, UTC_TIMESTAMP(), ?)")
                ->execute([uuid(), $userId, $accStatus, (string)($actor['uid'] ?? ''), $note]);
        }
    } catch (Throwable $e) {
        error_log('[api] account verification row failed: ' . substr($e->getMessage(), 0, 120));
    }
    syncVerificationBadge($userId);

    auditLog('account.' . $decision . 'd', 'user', $userId, [
        'from' => $row['verification_status'],
        'to' => $next,
        'note' => $note,
        'flags' => array_values(array_slice($flags, 0, 8)),
    ]);
    return true;
}

// POST /api/admin/users/:id/verify { decision, note, flags }
function adminVerifyOne(string $userId): void
{
    $payload = requestJson();
    $decision = strtolower(trim((string)($payload['decision'] ?? '')));
    $note = sanitizeText($payload['note'] ?? '', 500);
    $note = $note === '' ? null : $note;
    $flags = is_array($payload['flags'] ?? null) ? $payload['flags'] : [];

    if (!applyVerification($userId, $decision, $note, $flags)) {
        je('Member not found.', 404);
    }

    $out = db()->prepare('SELECT id, email, display_name, verification_status, verified_at FROM users WHERE id = ? LIMIT 1');
    $out->execute([$userId]);
    $user = $out->fetch() ?: null;

    json(['ok' => true, 'user' => $user]);
}

// POST /api/admin/verify/bulk { ids: [], decision, note }
//
// Reviewing sixty accounts one click at a time is not a workflow. Guarded so a
// typo cannot mass-approve, and every affected id is audited individually so the
// trail stays per-account rather than one opaque "bulk" line.
function adminVerifyBulk(): void
{
    $payload = requestJson();
    $decision = strtolower(trim((string)($payload['decision'] ?? '')));
    if (!in_array($decision, ['approve', 'reject'], true)) {
        je('decision must be approve or reject.', 400);
    }

    $ids = array_values(array_filter(array_map(
        static fn($v) => is_string($v) ? trim($v) : '',
        (array)($payload['ids'] ?? [])
    )));
    if (!$ids) {
        je('Provide a non-empty ids array.', 400);
    }
    if (count($ids) > 200) {
        je('Bulk actions are limited to 200 accounts at a time.', 400);
    }

    $note = sanitizeText($payload['note'] ?? '', 500);
    $note = $note === '' ? null : $note;

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $probe = db()->prepare("SELECT id FROM users WHERE id IN ({$placeholders}) AND is_admin = 0");
    $probe->execute($ids);
    $rows = $probe->fetchAll();

    if (!$rows) {
        json(['ok' => true, 'affected' => 0, 'message' => 'No reviewable accounts in that selection.']);
    }

    $n = 0;
    foreach ($rows as $row) {
        if (applyVerification((string)$row['id'], $decision, $note, (array)($payload['flags'] ?? []))) {
            $n++;
        }
    }

    json(['ok' => true, 'affected' => $n]);
}

function adminFunnel(): void
{
    $count = static function (string $sql): int {
        try {
            $row = db()->query($sql)->fetch();
            return (int)($row['n'] ?? 0);
        } catch (Throwable $e) {
            error_log('[api] funnel step failed: ' . substr($e->getMessage(), 0, 100));
            return 0;
        }
    };

    // Definitions aligned with adminAnalytics() (2026-11-11 sweep fix):
    // every step counts REAL members only (not admin, not test, not a
    // seeder account, profile not seeded), so no step can ever exceed
    // "Registered". The old published step counted profile rows —
    // including orphan rows whose user no longer exists — and reported
    // 208 published out of 206 registered (101%).
    $real = realMemberPredicate(); // Phase 1.1 canonical predicate (lib/db.php)
    $joinP = 'LEFT JOIN profiles p ON p.user_id = u.id';
    $finished = "TRIM(COALESCE(p.city, '')) <> '' AND TRIM(COALESCE(p.country, '')) <> '' AND TRIM(COALESCE(p.bio, '')) <> '' AND TRIM(COALESCE(p.expectations, '')) <> ''";
    $partnerReal = static fn(string $col): string => realMemberExistsSql($col);

    $steps = [
        ['key' => 'registered', 'label' => 'Registered', 'n' => $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real}")],
        ['key' => 'verified', 'label' => 'Email verified', 'n' => $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND u.email_verified = 1")],
        ['key' => 'published', 'label' => 'Profile published', 'n' => $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND {$finished} AND p.visibility <> 'private'")],
        ['key' => 'idVerified', 'label' => 'ID verified', 'n' => $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND p.verified_kind = 'id_document'")],
        ['key' => 'interested', 'label' => 'Interest sent', 'n' => $count("SELECT COUNT(*) AS n FROM users u {$joinP} WHERE {$real} AND EXISTS (SELECT 1 FROM interests i WHERE i.from_user_id = u.id)")],
        ['key' => 'matched', 'label' => 'Mutual match', 'n' => $count(
            'SELECT COUNT(*) AS n FROM interests i1 JOIN interests i2 ON i2.from_user_id = i1.to_user_id AND i2.to_user_id = i1.from_user_id WHERE i1.from_user_id < i1.to_user_id AND '
            . $partnerReal('i1.from_user_id') . ' AND ' . $partnerReal('i1.to_user_id')
        )],
    ];

    // Conversion from the first step, so the UI can show drop-off percentages.
    $base = $steps[0]['n'];
    foreach ($steps as &$s) {
        $s['pctOfRegistered'] = $base > 0 ? (int)round($s['n'] * 100 / $base) : 0;
    }
    unset($s);

    json(['steps' => $steps]);
}

function adminSetRole(string $userId): void
{
    $payload = requestJson();
    $role = trim((string)($payload['role'] ?? ''));
    if (!in_array($role, ['member', 'matchmaker', 'guardian'], true)) {
        je('Role must be member, matchmaker or guardian.', 400);
    }

    // Guard: 404 for unknown members (Node RETURNING yields no row).
    $probe = db()->prepare('SELECT id, email FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }

    db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $userId]);

    auditLog('user.role_changed', 'user', $userId, [
        'email' => (string)$row['email'],
        'newRole' => $role,
    ]);

    json(['ok' => true, 'id' => $row['id'], 'email' => $row['email'], 'role' => $role]);
}

// POST /api/admin/users/:id/block — ban a member from the platform.
// Sets profiles.is_blocked = 1, which hides them from browse, search,
// favourites and messaging everywhere visibleProfile() is used. Audited.
function adminBlockUser(string $userId): void
{
    $probe = db()->prepare('SELECT id, email FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }
    // Never let an admin ban themselves or another admin by accident.
    $role = db()->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
    $role->execute([$userId]);
    if (in_array((string)($role->fetch()['role'] ?? ''), ['admin', 'superadmin'], true)) {
        je('Admin accounts cannot be blocked.', 403);
    }
    $body = requestJson();
    $reason = trim((string)($body['reason'] ?? ''));
    // duration: '24h' | '7d' | '30d' | 'permanent' (default). Temporary blocks
    // lapse automatically via blocked_until; permanent sets it NULL.
    $duration = (string)($body['duration'] ?? 'permanent');
    $seconds = ['24h' => 86400, '7d' => 604800, '30d' => 2592000][$duration] ?? null;
    $blockedUntil = $seconds ? date('Y-m-d H:i:s', time() + $seconds) : null;
    try {
        db()->prepare('UPDATE profiles SET is_blocked = 1, blocked_until = ?, block_reason = ? WHERE user_id = ?')
            ->execute([$blockedUntil, $reason !== '' ? $reason : null, $userId]);
    } catch (Throwable) { /* target may have no profile row */ }

    auditLog('user.blocked', 'user', $userId, [
        'email' => (string)$row['email'],
        'reason' => $reason,
        'duration' => $duration,
        'blocked_until' => $blockedUntil,
    ]);

    json(['ok' => true, 'id' => $row['id'], 'email' => $row['email'], 'duration' => $duration, 'blocked_until' => $blockedUntil]);
}

// POST /api/admin/users/:id/unblock — clear a moderation block so the member's
// profile is visible again. No-op when there is no profile row.
function adminUnblockUser(string $userId): void
{
    $probe = db()->prepare('SELECT id, email FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }
    try {
        db()->prepare('UPDATE profiles SET is_blocked = 0, blocked_until = NULL, block_reason = NULL WHERE user_id = ?')->execute([$userId]);
    } catch (Throwable) { /* target may have no profile row */ }

    auditLog('user.unblocked', 'user', $userId, ['email' => (string)$row['email']]);

    json(['ok' => true, 'id' => $row['id'], 'email' => $row['email']]);
}

// POST /api/admin/users/:id/verify-email — mark a member's email verified.
function adminVerifyEmail(string $userId): void
{
    $probe = db()->prepare('SELECT id, email FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }
    db()->prepare('UPDATE users SET email_verified = 1 WHERE id = ?')->execute([$userId]);
    auditLog('user.email_verified', 'user', $userId, ['email' => (string)$row['email']]);
    json(['ok' => true, 'id' => $row['id'], 'email' => $row['email']]);
}

// POST /api/admin/users/:id/message { subject, body } — send a member a
// custom email from the admin portal (2026-12-16, Syed's order: warn a
// member directly, e.g. about an incorrect date of birth). Uses the standard
// mailSend() transport and From identity; the admin's text is wrapped with a
// short footer identifying the sender as the admin team and pointing at
// Settings. The audit row is written ONLY after mailSend() reports success,
// so the trail never claims a message was sent when delivery failed.
function adminMessageUser(string $userId): void
{
    $probe = db()->prepare('SELECT id, email, role, is_admin FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }
    // Admins are contacted out of band, never through the member-warning tool.
    if (!empty($row['is_admin']) || in_array((string)($row['role'] ?? ''), ['admin', 'superadmin'], true)) {
        je('Admin accounts cannot be messaged from the admin portal.', 403);
    }
    $body = requestJson();
    // The subject lands in a mail header: collapse any line breaks so it can
    // never smuggle extra headers, then enforce the length contract.
    $subject = trim(preg_replace('/\s+/', ' ', (string)($body['subject'] ?? '')) ?? '');
    $text = trim((string)($body['body'] ?? ''));
    if ($subject === '' || mb_strlen($subject) > 120) {
        je('A subject of 1-120 characters is required.', 400);
    }
    if ($text === '' || mb_strlen($text) > 4000) {
        je('A message of 1-4000 characters is required.', 400);
    }
    $email = trim((string)($row['email'] ?? ''));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        je('This member has no valid email address on file.', 400);
    }

    $fullText = $text
        . "\n\n—\nThis is a message from the Shia Rishta admin team."
        . "\nYou can update your profile and preferences any time in Settings: https://shiarishta.com/settings";
    $result = mailSend(['to' => $email, 'subject' => $subject, 'text' => $fullText]);
    if (empty($result['sent'])) {
        error_log('[api] admin member message failed for ' . $userId . ': ' . substr((string)($result['error'] ?? 'delivery failed'), 0, 120));
        je('The message could not be sent. Nothing was delivered — please try again.', 502);
    }

    auditLog('member.messaged', 'user', $userId, ['subject' => $subject, 'body' => $text]);

    json(['ok' => true, 'id' => $row['id'], 'email' => $email, 'subject' => $subject]);
}

/**
 * GET /api/admin/junk-profiles — Phase 5.2 (2026-12-17) junk-data
 * cleanup tooling. Lists profiles that LOOK like junk — placeholder
 * names ("Xyz", "Imran 555"), non-place cities ("Any City") or known
 * misspellings ("Karchi"), age outliers (99) — each with its reasons,
 * so an admin can review and mark them test via the audited
 * POST /api/admin/users/:id/test endpoint (adminSetTestFlag writes the
 * audit-trail entry). This endpoint is READ-ONLY: it marks nothing,
 * hides nothing and deletes nothing. Already-test and admin accounts
 * are excluded (they are not candidates for anything).
 */
function adminJunkProfiles(): void
{
    requireAdminUser();
    $rows = db()->query(
        "SELECT u.id, u.email, u.display_name, u.created_at, p.city, p.country, p.age, p.is_seeded
           FROM users u LEFT JOIN profiles p ON p.user_id = u.id
          WHERE u.is_admin = 0 AND u.is_test = 0
          ORDER BY u.created_at ASC"
    )->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $reasons = [];
        $name = (string)($r['display_name'] ?? '');
        if (class_exists('ProfileService') && ProfileService::displayNameError($name) !== null) {
            $reasons[] = 'placeholder_name';
        }
        $city = trim((string)($r['city'] ?? ''));
        if ($city !== '' && class_exists('ProfileService')) {
            $canon = ProfileService::canonicalCity($city);
            if ($canon === '') $reasons[] = 'city_not_a_place';
            elseif ($canon !== null && $canon !== $city) $reasons[] = 'city_misspelled';
        }
        $age = $r['age'] !== null ? (int)$r['age'] : null;
        if ($age !== null && ($age < ProfileService::AGE_MIN || $age > 90)) {
            $reasons[] = 'age_outlier';
        }
        if ($reasons === []) continue;
        $out[] = [
            'id' => (string)$r['id'],
            'email' => (string)$r['email'],
            'displayName' => $name,
            'city' => $city,
            'country' => (string)($r['country'] ?? ''),
            'age' => $age,
            'isSeeded' => !empty($r['is_seeded']),
            'createdAt' => (string)($r['created_at'] ?? ''),
            'reasons' => $reasons,
        ];
    }
    json(['ok' => true, 'candidates' => $out, 'total' => count($out)]);
}

// POST /api/admin/users/:id/test — mark or unmark an account as a test
// account (P2, 2026-11-23). Test accounts vanish from browse, counts and
// recommendations everywhere the is_test flag is read — which is most of
// the site. Safeguards: never an admin account, never your own.
function adminSetTestFlag(string $userId): void
{
    $admin = requireAdminUser();
    $body = requestJson();
    $isTest = !empty($body['isTest']);

    $probe = db()->prepare('SELECT id, email, is_admin, is_test FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }
    if (!empty($row['is_admin'])) {
        je('Admin accounts cannot be marked as test.', 400);
    }
    if ((string)$row['id'] === (string)($admin['uid'] ?? '')) {
        je('You cannot change your own test flag.', 400);
    }
    db()->prepare('UPDATE users SET is_test = ? WHERE id = ?')->execute([$isTest ? 1 : 0, $userId]);
    auditLog($isTest ? 'user.marked_test' : 'user.unmarked_test', 'user', $userId, ['email' => (string)$row['email']]);
    json(['ok' => true, 'id' => $row['id'], 'email' => $row['email'], 'isTest' => $isTest]);
}

// DELETE /api/admin/users/:id — permanently delete a member (P2,
// 2026-11-23). Mirrors the member self-delete sequence exactly (same
// tables, same order, same deletion-feedback snapshot), so an admin
// removal leaves the same traces a self-removal does. Safeguards: the
// body must carry confirm:true, the target cannot be an admin, and an
// admin cannot delete themselves.
function adminDeleteUser(string $userId): void
{
    $admin = requireAdminUser();
    $body = requestJson();
    if (($body['confirm'] ?? null) !== true) {
        je('Deletion requires { "confirm": true } in the request body.', 400);
    }

    $probe = db()->prepare('SELECT id, email, display_name, is_admin FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }
    if (!empty($row['is_admin'])) {
        je('Admin accounts cannot be deleted from the panel.', 400);
    }
    if ((string)$row['id'] === (string)($admin['uid'] ?? '')) {
        je('You cannot delete your own account from the panel.', 400);
    }

    $pdo = db();
    try {
        $pdo->beginTransaction();
        recordDeletionFeedback($pdo, $userId, [
            'reason' => 'other',
            'detail' => 'Admin removal from the Members panel',
        ]);
        $pdo->prepare('DELETE FROM messages WHERE sender_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM conversations WHERE user_a = ? OR user_b = ?')->execute([$userId, $userId]);
        $pdo->prepare('DELETE FROM interests WHERE from_user_id = ? OR to_user_id = ?')->execute([$userId, $userId]);
        $pdo->prepare('DELETE FROM blocks WHERE blocker_id = ? OR blocked_id = ?')->execute([$userId, $userId]);
        $pdo->prepare('DELETE FROM reports WHERE reporter_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM wali_links WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM verifications WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM profiles WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    auditLog('user.deleted_by_admin', 'user', $userId, [
        'email' => (string)$row['email'],
        'displayName' => (string)$row['display_name'],
    ]);
    json(['ok' => true, 'id' => $row['id'], 'email' => $row['email']]);
}

/**
 * POST /api/admin/leads/digest — run the guest-lead alert send on demand
 * (Phase 6.3). Uses the SAME sendGuestLeadAlerts() the Sunday cron uses
 * (lib/lead_digest.php): same honesty gate (no new real profiles in 7
 * days → nothing sent, and the response says why), same city matching,
 * and last_sent_at is stamped per lead on accepted sends — which is
 * what fills the page's "Last emailed" column truthfully.
 */
function adminLeadsDigest(): void
{
    requireAdminUser();
    require_once __DIR__ . '/../lib/lead_digest.php';
    try {
        $stats = sendGuestLeadAlerts();
    } catch (Throwable $e) {
        error_log('[admin] lead digest failed: ' . substr($e->getMessage(), 0, 140));
        je('The digest run failed — see the server log. No “Last emailed” stamps were written for failed sends.', 500);
    }
    auditLog('lead.digest_sent', 'guest_lead', 'all', $stats);
    json(['ok' => true] + $stats);
}

// POST /api/admin/leads/delete — remove one guest lead by email (P2).
function adminLeadDelete(): void
{
    requireAdminUser();
    $body = requestJson();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    if ($email === '' || !str_contains($email, '@')) {
        je('A valid lead email is required.', 400);
    }
    leadsEnsureTable();
    $stmt = db()->prepare('DELETE FROM guest_leads WHERE email = ?');
    $stmt->execute([$email]);
    if ($stmt->rowCount() === 0) {
        je('Lead not found.', 404);
    }
    auditLog('lead.deleted', 'guest_lead', $email, []);
    json(['ok' => true, 'email' => $email]);
}

// PATCH /api/admin/users/:id — edit a member's name, photo and profile details.
// Only whitelisted fields; every change is audit-logged.
function adminUpdateUser(string $userId): void
{
    $probe = db()->prepare('SELECT id, email FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    $row = $probe->fetch();
    if (!$row) {
        je('Member not found.', 404);
    }
    $body = requestJson();
    // display_name lives on BOTH users and profiles (Phase 1 addendum,
    // 2026-12-17): the public profile, browse search and homepage rails
    // all read profiles.display_name, while the admin list reads
    // users.display_name. The admin edit used to write ONLY users, so a
    // rename "saved" in admin while the public site kept the old name
    // forever (live-found: "QA Critic Test" renamed to "Hassan Raza" in
    // admin, public profile unchanged 10 minutes later). One name, both
    // stores, every write — the same sync userUpdateMe() already does.
    $allowed = [
        'display_name', 'city', 'country', 'age', 'bio', 'profession',
        'education_level', 'marital_status', 'height_cm', 'photo_url',
        'prayer', 'marja', 'languages', 'sect',
    ];
    $uSets = []; $uVals = []; $pSets = []; $pVals = []; $changed = [];
    foreach ($allowed as $field) {
        if (!array_key_exists($field, $body)) continue;
        $val = $body[$field];
        if (is_string($val)) $val = trim($val);
        // Defence in depth (Phase 1 addendum): a blank city/country (or
        // display name) on an admin update means "the form did not carry
        // it" — treat it as no-change, never as a wipe. The edit form
        // once opened with blank City/Country for a Brooklyn member and
        // the first save silently erased the location.
        if (($field === 'city' || $field === 'country' || $field === 'display_name') && ($val === '' || $val === null)) {
            continue;
        }
        if (($field === 'age' || $field === 'height_cm') && ($val === '' || $val === null)) $val = null;
        if ($val !== null && ($field === 'age' || $field === 'height_cm')) $val = (int)$val;
        // Same save-time taxonomy canonicalisation as the member save.
        if (($field === 'city' || $field === 'country') && is_string($val) && $val !== '') {
            $tmp = [$field => $val];
            ProfileService::normalizeLocation($tmp);
            $val = $tmp[$field];
        }
        if ($field === 'display_name') {
            $uSets[] = "$field = ?"; $uVals[] = $val;
            $pSets[] = "$field = ?"; $pVals[] = $val;
        }
        else { $pSets[] = "$field = ?"; $pVals[] = $val; }
        $changed[] = $field;
    }
    if (!$changed) {
        je('Nothing to update.', 400);
    }
    if ($uSets) {
        $uVals[] = $userId;
        db()->prepare('UPDATE users SET ' . implode(', ', $uSets) . ' WHERE id = ?')->execute($uVals);
    }
    if ($pSets) {
        $pVals[] = $userId;
        try {
            db()->prepare('UPDATE profiles SET ' . implode(', ', $pSets) . ' WHERE user_id = ?')->execute($pVals);
        } catch (Throwable) { /* no profile row yet */ }
    }
    auditLog('user.updated', 'user', $userId, ['email' => (string)$row['email'], 'fields' => $changed]);
    json(['ok' => true, 'id' => $row['id'], 'updated' => $changed]);
}

// POST /api/admin/users/:id/photo — admin-only photo upload for any member.
//
// Mirrors the member photoUpload() validation pipeline step for step:
// multipart read, 5 MB cap, byte-sniffed mime, decode check, pixel cap,
// structural completeness, EXIF strip. The file is written into the member's
// own photo directory under a server-generated name (the client filename is
// never used), profiles.photo_url is updated, and the member's previous
// uploaded photo file is removed. A remote (http/https) photo URL is left
// alone — it is not ours to delete.
/**
 * GET /api/admin/users/:id/photo — stream a member's profile photo to an
 * admin (2026-12-16, Syed's order: "admin can see the images of every
 * member — admin only, and only in the admin panel").
 *
 * This deliberately bypasses photoAccessDecision(): that gate decides what
 * MEMBERS may see and has no admin concept, so a private-tier photo — or
 * any photo on a Private profile — could never be served through it, which
 * is exactly what moderation needs to inspect. Member-facing behaviour is
 * untouched. The protections here are the admin gate (requireAdminUser,
 * DB-backed) and the audit trail: serving a LOCKED photo (tier not public,
 * or a Private profile) writes an 'admin.photo_viewed' audit row, deduped
 * to one per admin+member per hour (the photoAccessLog pattern). The bytes
 * are never cached (no-store) and never watermarked — the admin sees the
 * true stored photo, as stored.
 */
function adminUserPhotoServe(string $userId): void
{
    // routeAdmin already enforced admin, but check again so this function
    // is safe no matter how it is reached (same convention as adminUserPhoto).
    $me = requireAdminUser();

    $stmt = db()->prepare('SELECT photo_url, photos_visibility, visibility FROM profiles WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row || (string)($row['photo_url'] ?? '') === '') {
        je('Not found.', 404);
    }

    // Same path re-validation as photoServe: a tampered photo_url must not
    // be able to read arbitrary files.
    $base = realpath(photoBaseDir()) ?: photoBaseDir();
    $real = realpath((string)$row['photo_url']) ?: '';
    if ($real === '' || strncmp($real, $base, strlen($base)) !== 0 || !is_file($real)) {
        je('Photo unavailable.', 404);
    }

    $tier = (string)($row['photos_visibility'] ?? 'members');
    $profileVisibility = (string)($row['visibility'] ?? 'public');
    if ($tier !== 'public' || $profileVisibility === 'private') {
        // Deduped read audit, written before the bytes go out — a view that
        // happened is always attributable. Best-effort: a logging failure
        // never blocks the photo.
        try {
            $dupe = db()->prepare(
                "SELECT 1 FROM admin_audit
                  WHERE actor_id = ? AND action = 'admin.photo_viewed'
                    AND target_type = 'user' AND target_id = ?
                    AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
                  LIMIT 1"
            );
            $dupe->execute([(string)($me['uid'] ?? ''), $userId]);
            if (!$dupe->fetch()) {
                auditLog('admin.photo_viewed', 'user', $userId, [
                    'tier' => $tier,
                    'visibility' => $profileVisibility,
                ]);
            }
        } catch (Throwable) {
            // Audit is best-effort; pre-migration this is a no-op.
        }
    }

    // Same ext-fileinfo dependency as photoServe: never call finfo unguarded.
    $mime = class_exists('finfo')
        ? ((new finfo(FILEINFO_MIME_TYPE))->file($real) ?: 'application/octet-stream')
        : (sniffImageMime((string)@file_get_contents($real)) ?: 'application/octet-stream');
    $size = filesize($real);

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline');
    readfile($real);
    exit;
}

function adminUserPhoto(string $userId): void
{
    // routeAdmin already enforced admin, but check again so this function is
    // safe no matter how it is reached — through the shared gate, so the
    // re-check is the DB-backed one (audit A-03), not the stale claim.
    $me = requireAdminUser();

    $probe = db()->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $probe->execute([$userId]);
    if (!$probe->fetch()) {
        je('Member not found.', 404);
    }

    $bytes = photoReadUpload();
    if ($bytes === '') {
        je('Attach a photo to upload.', 400);
    }
    if (strlen($bytes) > PHOTO_MAX_BYTES) {
        je('Photo must be under 5 MB.', 400);
    }

    // 1. Sniff the ACTUAL bytes.
    $mime = sniffImageMime($bytes);
    if (!isset(PHOTO_ALLOWED[$mime])) {
        je('Photo must be a JPEG, PNG or WebP image.', 400);
    }

    // 2. Confirm it really decodes, and get the real dimensions.
    $info = @getimagesizefromstring($bytes);
    if ($info === false || (int)$info[0] < 1 || (int)$info[1] < 1) {
        je('That file is not a readable image.', 400);
    }
    if ((int)$info[0] * (int)$info[1] > PHOTO_MAX_PIXELS) {
        je('Photo resolution is too large.', 400);
    }

    // 2b. Structural completeness — refuse trailing-byte payloads outright.
    if (!imageIsComplete($bytes, $mime)) {
        je('That file is not a complete image.', 400);
    }

    // 3. Strip EXIF (selfies carry GPS coordinates).
    $bytes = stripJpegExif($bytes);
    $ext = PHOTO_ALLOWED[$mime];

    // 4. Write it into the member's own directory.
    $dir = photoBaseDir() . '/' . $userId;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        error_log(sprintf('[api] admin photo mkdir failed for uid=%s', $userId));
        je('Could not save the photo — server storage is not writable.', 500);
    }
    $path = $dir . '/' . uuid() . '.' . $ext;
    if (@file_put_contents($path, $bytes) === false) {
        error_log(sprintf('[api] admin photo write failed path=%s bytes=%d', $path, strlen($bytes)));
        je('Could not save the photo.', 500);
    }

    $prev = db()->prepare('SELECT photo_url FROM profiles WHERE user_id = ? LIMIT 1');
    $prev->execute([$userId]);
    $old = (string)($prev->fetch()['photo_url'] ?? '');

    // Admin replacement also resets the member's focal point
    // (2026-11-29) — the old anchor was chosen for the old photo.
    $upd = db()->prepare('UPDATE profiles SET photo_url = ?, photo_focus_x = NULL, photo_focus_y = NULL, updated_at = UTC_TIMESTAMP() WHERE user_id = ?');
    $upd->execute([$path, $userId]);
    // No profile row: the file would sit orphaned on disk with nothing ever
    // serving it. Fail loudly instead of reporting a success that is not real.
    if ($upd->rowCount() === 0) {
        @unlink($path);
        je('Could not save the photo — no profile found for this member.', 409);
    }
    if ($old !== '' && $old !== $path
        && !preg_match('#^https?://#i', $old)
        && !str_starts_with($old, 'data:')) {
        @unlink($old);
    }

    auditLog('user.photo_updated', 'user', $userId, ['by' => (string)($me['uid'] ?? 'admin')]);
    json(['ok' => true, 'photo' => '/api/profiles/' . $userId . '/photo'], 201);
}



// ═══════════════════════════════════════════════════════════════════════
//  Admin blind spots (2026-12-14): pending-ID purge, stuck-user nudges,
//  manual cost ledger, zero-result aggregation, thin-SEO report.
// ═══════════════════════════════════════════════════════════════════════

/** Days an unreviewed ID/selfie upload may sit before its file expires. */
function verificationPendingTtlDays(): int
{
    return 30;
}

/**
 * Purge expired PENDING identity uploads: delete the encrypted file,
 * clear the path, expire the row, stamp purged_at. Approved/rejected
 * rows are excluded by the status predicate — their files were already
 * deleted at review time and their rows are the audit record. A member
 * whose upload expires can simply resubmit. Chunked (200/run) so a
 * backlog never turns one request into a filesystem marathon.
 * Returns ['purged' => n, 'remaining' => n].
 */
function purgeExpiredVerificationUploads(): array
{
    $ttl = verificationPendingTtlDays();
    $stmt = db()->prepare(
        "SELECT id, storage_path FROM verifications
          WHERE status = 'pending' AND kind IN ('selfie', 'id_document')
            AND storage_path <> '' AND storage_path <> 'account-review'
            AND created_at < UTC_TIMESTAMP() - INTERVAL ? DAY
          ORDER BY created_at ASC LIMIT 200"
    );
    $stmt->bindValue(1, $ttl, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();
    $purged = 0;
    foreach ($rows as $row) {
        // Guarded per-row update first (still pending?): a review that
        // landed between SELECT and here must win over the purge.
        try {
            $upd = db()->prepare(
                "UPDATE verifications
                    SET status = 'expired', review_note = ?, purged_at = UTC_TIMESTAMP()
                  WHERE id = ? AND status = 'pending'"
            );
            $upd->execute(['Upload expired unreviewed after ' . $ttl . ' days — please resubmit.', (string)$row['id']]);
            if ($upd->rowCount() === 0) continue;
        } catch (Throwable) {
            // Pre-migration fallback: no purged_at column yet. Expire
            // without the stamp rather than keeping the file forever.
            $upd = db()->prepare(
                "UPDATE verifications SET status = 'expired', review_note = ?
                  WHERE id = ? AND status = 'pending'"
            );
            $upd->execute(['Upload expired unreviewed after ' . $ttl . ' days — please resubmit.', (string)$row['id']]);
            if ($upd->rowCount() === 0) continue;
        }
        deleteVerificationFile((string)$row['storage_path'], (string)$row['id']);
        $purged++;
    }
    $remaining = 0;
    try {
        $stmt = db()->prepare(
            "SELECT COUNT(*) AS n FROM verifications
              WHERE status = 'pending' AND kind IN ('selfie', 'id_document')
                AND storage_path <> '' AND storage_path <> 'account-review'
                AND created_at < UTC_TIMESTAMP() - INTERVAL ? DAY"
        );
        $stmt->bindValue(1, $ttl, PDO::PARAM_INT);
        $stmt->execute();
        $remaining = (int)($stmt->fetch()['n'] ?? 0);
    } catch (Throwable) { /* advisory */ }
    return ['purged' => $purged, 'remaining' => $remaining, 'ttlDays' => $ttl];
}

// POST /api/admin/verifications/purge-expired
function adminPurgeExpiredVerifications(): void
{
    $result = purgeExpiredVerificationUploads();
    auditLog('verification.pending_purged', 'verification', '', $result);
    json(['ok' => true] + $result);
}

// ── Stuck-user one-click nudges ─────────────────────────────────────────
// Segments mirror the analytics leak list's stuck definition, split by
// the one next step each member needs. One click emails the whole
// segment (capped, unsubscribed skipped, 7-day per-segment cooldown so
// a double click cannot double-mail), records each send in
// admin_nudges, and conversions are stamped when the member later
// clears the stuck state.

function adminNudgeSegments(): array
{
    $real = realMemberPredicate(); // Phase 1.1 canonical predicate (lib/db.php)
    $finished = "TRIM(COALESCE(p.city, '')) <> '' AND TRIM(COALESCE(p.country, '')) <> '' AND TRIM(COALESCE(p.bio, '')) <> '' AND TRIM(COALESCE(p.expectations, '')) <> ''";
    return [
        'email_unconfirmed' => [
            'label' => 'Email not confirmed',
            'where' => "{$real} AND u.email_verified = 0",
        ],
        'profile_incomplete' => [
            'label' => 'Email confirmed, profile unfinished',
            'where' => "{$real} AND u.email_verified = 1 AND NOT ({$finished})",
        ],
    ];
}

/** Stamp conversions: nudged members who are no longer stuck. */
function adminNudgeStampConversions(): void
{
    $finished = "TRIM(COALESCE(p.city, '')) <> '' AND TRIM(COALESCE(p.country, '')) <> '' AND TRIM(COALESCE(p.bio, '')) <> '' AND TRIM(COALESCE(p.expectations, '')) <> ''";
    try {
        // email_unconfirmed converts on confirmation; profile_incomplete
        // converts on finishing. Both also require the state to have
        // been reached after the nudge was sent (sent_at < now is
        // implied — the member is in the state at stamp time and was
        // stuck at send time by segment construction).
        db()->exec(
            "UPDATE admin_nudges n JOIN users u ON u.id = n.user_id
                SET n.converted_at = UTC_TIMESTAMP()
              WHERE n.converted_at IS NULL AND n.segment = 'email_unconfirmed'
                AND u.email_verified = 1"
        );
        db()->exec(
            "UPDATE admin_nudges n JOIN users u ON u.id = n.user_id
               LEFT JOIN profiles p ON p.user_id = u.id
                SET n.converted_at = UTC_TIMESTAMP()
              WHERE n.converted_at IS NULL AND n.segment = 'profile_incomplete'
                AND {$finished}"
        );
    } catch (Throwable) { /* table not migrated yet — summary degrades */ }
}

// GET /api/admin/nudges — segment sizes + sent/converted history.
function adminNudgesSummary(): void
{
    adminNudgeStampConversions();
    $segments = [];
    foreach (adminNudgeSegments() as $key => $seg) {
        $eligible = 0;
        try {
            $row = db()->query(
                "SELECT COUNT(*) AS n FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE {$seg['where']}"
            )->fetch();
            $eligible = (int)($row['n'] ?? 0);
        } catch (Throwable) { /* advisory */ }
        $sent = 0;
        $converted = 0;
        try {
            $stmt = db()->prepare('SELECT COUNT(*) AS sent, SUM(converted_at IS NOT NULL) AS converted FROM admin_nudges WHERE segment = ?');
            $stmt->execute([$key]);
            $row = $stmt->fetch() ?: [];
            $sent = (int)($row['sent'] ?? 0);
            $converted = (int)($row['converted'] ?? 0);
        } catch (Throwable) { /* table not migrated yet */ }
        $segments[] = [
            'key' => $key,
            'label' => $seg['label'],
            'eligible' => $eligible,
            'sent' => $sent,
            'converted' => $converted,
        ];
    }
    json(['segments' => $segments]);
}

// POST /api/admin/nudges { segment } — email one stuck segment now.
function adminNudgesSend(): void
{
    $body = requestJson();
    $segmentKey = trim((string)($body['segment'] ?? ''));
    $segments = adminNudgeSegments();
    if (!isset($segments[$segmentKey])) {
        je('Unknown segment.', 400);
    }
    if (!mailEnabled()) {
        je('Mail is disabled on this server — nothing was sent.', 503);
    }
    $where = $segments[$segmentKey]['where'];
    // Eligible now, minus unsubscribed (column may not exist yet — the
    // fallback query keeps the pre-migration behaviour), minus anyone
    // nudged in this segment within 7 days.
    $sql = "SELECT u.id, u.email, u.display_name FROM users u
              LEFT JOIN profiles p ON p.user_id = u.id
             WHERE {$where}
               AND NOT EXISTS (SELECT 1 FROM admin_nudges n
                                WHERE n.user_id = u.id AND n.segment = ?
                                  AND n.sent_at >= UTC_TIMESTAMP() - INTERVAL 7 DAY)
             ORDER BY u.created_at ASC LIMIT 100";
    try {
        $stmt = db()->prepare(str_replace('WHERE ' . $where, 'WHERE ' . $where . ' AND u.email_unsubscribed_at IS NULL', $sql));
        $stmt->execute([$segmentKey]);
        $rows = $stmt->fetchAll();
    } catch (Throwable) {
        try {
            $stmt = db()->prepare($sql);
            $stmt->execute([$segmentKey]);
            $rows = $stmt->fetchAll();
        } catch (Throwable $e) {
            error_log('[api] nudge segment query failed: ' . substr($e->getMessage(), 0, 140));
            je('Nudges are not available on this database yet.', 503);
        }
    }

    $sent = 0;
    $failed = 0;
    foreach ($rows as $r) {
      try {
        $uid = (string)$r['id'];
        $name = trim((string)($r['display_name'] ?? '')) ?: 'there';
        if ($segmentKey === 'email_unconfirmed') {
            $url = 'https://shiarishta.com/verify/' . issueVerificationToken($uid);
            $subject = 'One tap to verify your Shia Rishta account';
            $text = "Assalamu Alaikum {$name},\n\nYou started creating your Shia Rishta account but haven't verified your email yet. One tap finishes it:\n\n{$url}\n\nThen complete your profile in 2 minutes and start being seen by serious Shia families.\n\nThis link expires in 72 hours.";
        } else {
            $subject = 'Your Shia Rishta profile is almost there';
            $text = "Assalamu Alaikum {$name},\n\nYour email is confirmed — the last step is finishing your profile so other members can find you. It takes about 2 minutes:\n\nhttps://shiarishta.com/dashboard\n\nAdd your city, a short bio and what you are looking for, and you become visible in browse.";
        }
        $text .= memberUnsubscribeFooter($uid);
        $result = mailSend(['to' => (string)$r['email'], 'subject' => $subject, 'text' => $text]);
        if (empty($result['sent'])) {
            $failed++;
            continue;
        }
        try {
            db()->prepare('INSERT INTO admin_nudges (id, user_id, segment) VALUES (?, ?, ?)')
                ->execute([uuid(), $uid, $segmentKey]);
        } catch (Throwable $e) {
            error_log('[api] nudge record failed: ' . substr($e->getMessage(), 0, 120));
        }
        $sent++;
      } catch (Throwable $e) {
        // One bad row (e.g. token table hiccup) must not strand the rest.
        error_log('[api] nudge send failed for a member: ' . substr($e->getMessage(), 0, 120));
        $failed++;
      }
    }
    auditLog('nudge.sent', 'segment', $segmentKey, ['sent' => $sent, 'failed' => $failed]);
    json(['ok' => true, 'segment' => $segmentKey, 'sent' => $sent, 'failed' => $failed, 'considered' => count($rows)]);
}

// ── Manual cost ledger ──────────────────────────────────────────────────
// Spend is entered by hand (ads, hosting, tools); the panel divides it
// by the two outcomes that matter — verified females and mutual pairs —
// using the same real-member definitions as analytics. No cost entry,
// no invented number: unit costs read null until spend exists.

function adminCostsSummary(): array
{
    $real = realMemberPredicate(); // Phase 1.1 canonical predicate (lib/db.php)
    $partnerReal = static fn(string $col): string => realMemberExistsSql($col);
    $count = static function (string $sql): int {
        try {
            return (int)(db()->query($sql)->fetch()['n'] ?? 0);
        } catch (Throwable) {
            return 0;
        }
    };
    $verifiedFemales = $count(
        "SELECT COUNT(*) AS n FROM users u LEFT JOIN profiles p ON p.user_id = u.id
          WHERE {$real} AND LOWER(COALESCE(p.gender, '')) = 'female'
            AND p.verified_kind IN ('id_document', 'selfie')"
    );
    $mutualPairs = $count(
        'SELECT COUNT(*) AS n FROM interests i1 JOIN interests i2 ON i2.from_user_id = i1.to_user_id AND i2.to_user_id = i1.from_user_id WHERE i1.from_user_id < i1.to_user_id AND '
        . $partnerReal('i1.from_user_id') . ' AND ' . $partnerReal('i1.to_user_id')
    );
    return ['verifiedFemales' => $verifiedFemales, 'mutualPairs' => $mutualPairs];
}

// GET /api/admin/costs
function adminCostsList(): void
{
    $rows = [];
    $available = true;
    try {
        $rows = db()->query(
            'SELECT id, label, category, amount_cents, currency, incurred_on, note, created_by, created_at
               FROM admin_cost_ledger ORDER BY incurred_on DESC, created_at DESC LIMIT 200'
        )->fetchAll();
    } catch (Throwable) {
        $available = false; // table not migrated yet
    }
    $totalCents = 0;
    foreach ($rows as &$r) {
        $r['amount_cents'] = (int)$r['amount_cents'];
        $totalCents += $r['amount_cents'];
    }
    unset($r);
    $summary = adminCostsSummary();
    $unit = static fn(int $den): ?float => ($totalCents > 0 && $den > 0)
        ? round(($totalCents / 100) / $den, 2)
        : null;
    json([
        'available' => $available,
        'rows' => $rows,
        'totalCents' => $totalCents,
        'currency' => (string)($rows[0]['currency'] ?? 'USD'),
        'verifiedFemales' => $summary['verifiedFemales'],
        'mutualPairs' => $summary['mutualPairs'],
        'costPerVerifiedFemale' => $unit($summary['verifiedFemales']),
        'costPerMutual' => $unit($summary['mutualPairs']),
    ]);
}

// POST /api/admin/costs { label, category, amount, currency, incurredOn, note }
function adminCostsCreate(): void
{
    $body = requestJson();
    $label = sanitizeText((string)($body['label'] ?? ''), 160);
    $category = sanitizeText((string)($body['category'] ?? 'other'), 60) ?: 'other';
    $amount = $body['amount'] ?? null;
    if ($label === '' || !is_numeric($amount) || (float)$amount <= 0) {
        je('Give the cost a label and a positive amount.', 400);
    }
    $currency = strtoupper(substr(trim((string)($body['currency'] ?? 'USD')), 0, 3));
    if (!preg_match('/^[A-Z]{3}$/', $currency)) $currency = 'USD';
    $incurredOn = trim((string)($body['incurredOn'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $incurredOn)) {
        $incurredOn = gmdate('Y-m-d');
    }
    $note = sanitizeText((string)($body['note'] ?? ''), 500) ?: null;
    $id = uuid();
    try {
        db()->prepare(
            'INSERT INTO admin_cost_ledger (id, label, category, amount_cents, currency, incurred_on, note, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id, $label, $category, (int)round((float)$amount * 100), $currency,
            $incurredOn, $note, (string)(currentUser()['email'] ?? ''),
        ]);
    } catch (Throwable $e) {
        error_log('[api] cost ledger insert failed: ' . substr($e->getMessage(), 0, 140));
        je('Cost ledger is not available on this database yet.', 503);
    }
    auditLog('cost.created', 'cost', $id, ['label' => $label, 'amountCents' => (int)round((float)$amount * 100), 'currency' => $currency]);
    json(['ok' => true, 'id' => $id], 201);
}

// DELETE /api/admin/costs/:id
function adminCostsDelete(string $id): void
{
    try {
        $stmt = db()->prepare('DELETE FROM admin_cost_ledger WHERE id = ?');
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) je('Cost entry not found.', 404);
    } catch (PDOException $e) {
        error_log('[api] cost ledger delete failed: ' . substr($e->getMessage(), 0, 140));
        je('Cost ledger is not available on this database yet.', 503);
    }
    auditLog('cost.deleted', 'cost', $id, []);
    json(['ok' => true]);
}

// ── Zero-result search aggregation ──────────────────────────────────────
// The browse page beacons kind='search', name='zero_results' with ONLY
// the active filter KEYS in detail.message ("filters: country,gender") —
// never typed values. Aggregate combos + per-key counts for the admin
// so dead-end filter combinations are visible without any member data.

function adminZeroResults(): array
{
    $out = ['windowDays' => 30, 'total' => 0, 'combos' => [], 'keys' => [], 'sampled' => false];
    try {
        $row = db()->query(
            "SELECT COUNT(*) AS n FROM client_events
              WHERE kind = 'search' AND name = 'zero_results'
                AND created_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY"
        )->fetch();
        $out['total'] = (int)($row['n'] ?? 0);
        $stmt = db()->query(
            "SELECT detail FROM client_events
              WHERE kind = 'search' AND name = 'zero_results'
                AND created_at >= UTC_TIMESTAMP() - INTERVAL 30 DAY
              ORDER BY id DESC LIMIT 5000"
        );
        $combos = [];
        $keys = [];
        $seen = 0;
        foreach ($stmt->fetchAll() as $r) {
            $seen++;
            $detail = json_decode((string)($r['detail'] ?? ''), true);
            $message = is_array($detail) ? (string)($detail['message'] ?? '') : '';
            if (!str_starts_with($message, 'filters:')) continue;
            // Keys only, allowlisted shape — anything else in the stored
            // string is dropped, never echoed into the admin payload.
            $parts = array_values(array_filter(
                array_map('trim', explode(',', substr($message, 8))),
                static fn($k) => (bool)preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,40}$/', $k)
            ));
            if ($parts === []) continue;
            sort($parts);
            $combo = implode(', ', $parts);
            $combos[$combo] = ($combos[$combo] ?? 0) + 1;
            foreach ($parts as $k) $keys[$k] = ($keys[$k] ?? 0) + 1;
        }
        $out['sampled'] = $out['total'] > $seen;
        arsort($combos);
        arsort($keys);
        foreach (array_slice($combos, 0, 12, true) as $combo => $n) {
            $out['combos'][] = ['filters' => $combo, 'n' => $n];
        }
        foreach (array_slice($keys, 0, 12, true) as $k => $n) {
            $out['keys'][] = ['key' => $k, 'n' => $n];
        }
    } catch (Throwable) { /* client_events missing — zeros, not a 500 */ }
    return $out;
}

// ── Thin-SEO location report ────────────────────────────────────────────
// Report only: curated city/country pages with 0–2 qualifying profiles
// and their index state under the current rules (0 profiles = noindex
// + excluded from the sitemap; 1–2 = indexable but thin). Displayed
// location counts are NOT refreshed or changed by this report.

function adminThinSeoLocations(): array
{
    $unfinished = "(TRIM(COALESCE(city, '')) = '' AND TRIM(COALESCE(country, '')) = '' AND TRIM(COALESCE(bio, '')) = '' AND TRIM(COALESCE(about_family, '')) = '')";
    $counts = ['city' => [], 'country' => []];
    foreach (['city', 'country'] as $col) {
        try {
            $stmt = db()->query(
                "SELECT {$col} AS place, COUNT(*) AS n FROM profiles
                  WHERE is_blocked = 0 AND visibility <> 'private' AND NOT {$unfinished}
                    AND user_id NOT IN (SELECT id FROM users WHERE is_test = 1)
                    AND TRIM(COALESCE({$col}, '')) <> ''
                  GROUP BY {$col}"
            );
            foreach ($stmt->fetchAll() as $r) {
                $slug = slugifyLocation(trim((string)$r['place']));
                if ($col === 'country' && $slug === 'uk') $slug = 'united-kingdom';
                if ($slug === '') continue;
                $counts[$col][$slug] = ($counts[$col][$slug] ?? 0) + (int)$r['n'];
            }
        } catch (Throwable) { /* advisory */ }
    }
    $rows = [];
    $summary = ['zero' => 0, 'one' => 0, 'two' => 0, 'healthy' => 0];
    foreach (['city' => curatedCitySlugs(), 'country' => curatedCountrySlugs()] as $type => $slugs) {
        foreach ($slugs as $slug) {
            $n = $counts[$type][$slug] ?? 0;
            if ($n === 0) $summary['zero']++;
            elseif ($n === 1) $summary['one']++;
            elseif ($n === 2) $summary['two']++;
            else $summary['healthy']++;
            if ($n <= 2) {
                $rows[] = [
                    'type' => $type,
                    'slug' => $slug,
                    'path' => '/' . $type . '/' . $slug . '/',
                    'profiles' => $n,
                    'indexState' => $n === 0 ? 'noindex' : 'index (thin)',
                ];
            }
        }
    }
    usort($rows, static fn($a, $b) => [$a['profiles'], $a['type'], $a['slug']] <=> [$b['profiles'], $b['type'], $b['slug']]);
    return ['summary' => $summary, 'rows' => array_slice($rows, 0, 200), 'totalThin' => count($rows)];
}
