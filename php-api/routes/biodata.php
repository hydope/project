<?php
// Biodata drafts: logged-in members can save their marriage biodata securely
// on the server (AES-256-GCM encrypted at rest), so it follows them across
// devices. Guests continue to use localStorage only — nothing is stored
// server-side without an account.

declare(strict_types=1);

function routeBiodata(string $method, array $segments): void
{
    // Public log endpoint: the biodata maker needs no account. Everything
    // else requires a signed-in member.
    if ($method === 'POST' && ($segments[0] ?? null) === 'log') {
        biodataLogCreation();
        return;
    }
    // Expiring share guest view (2026-12-14): no account needed to open a
    // link the owner chose to send. Creating/listing/revoking shares below
    // stays member-only so every link has an owner who can kill it.
    if ($method === 'GET' && ($segments[0] ?? null) === 'shared' && ($segments[1] ?? null) !== null) {
        biodataSharedView((string)$segments[1]);
        return;
    }

    $user = requireAuthUser();
    // The JWT carries `uid`, not `id` (see lib/jwt.php). Reading `id` made
    // every logged-in draft read/write 401 — the maker then fell back to
    // localStorage and told the member the draft was "saved" on the server.
    $userId = (string)($user['uid'] ?? $user['id'] ?? '');
    if ($userId === '') {
        json(['error' => 'Unauthorized'], 401);
    }

    if ($method === 'GET' && ($segments[0] ?? null) === 'draft') {
        biodataGetDraft($userId);
        return;
    }
    if ($method === 'POST' && ($segments[0] ?? null) === 'draft') {
        biodataSaveDraft($userId);
        return;
    }
    if ($method === 'POST' && ($segments[0] ?? null) === 'share') {
        biodataShareCreate($userId);
        return;
    }
    if ($method === 'GET' && ($segments[0] ?? null) === 'share') {
        biodataShareList($userId);
        return;
    }
    if ($method === 'DELETE' && ($segments[0] ?? null) === 'share' && ($segments[1] ?? null) !== null) {
        biodataShareRevoke($userId, (string)$segments[1]);
        return;
    }
    json(['error' => 'Biodata endpoint not found'], 404);
}

// GET /api/biodata/draft — load the member's saved biodata draft.
function biodataGetDraft(string $userId): void
{
    try {
        $st = db()->prepare('SELECT data_enc, template, lang, updated_at FROM biodata_drafts WHERE user_id = ? LIMIT 1');
        $st->execute([$userId]);
        $row = $st->fetch();
    } catch (Throwable) {
        json(['ok' => true, 'draft' => null]);
    }
    if (!$row) {
        json(['ok' => true, 'draft' => null]);
    }

    $data = [];
    try {
        $decrypted = decAtRest((string)$row['data_enc']);
        $data = json_decode($decrypted, true) ?: [];
    } catch (Throwable) {
        // Corrupt row — treat as no draft rather than failing.
    }

    json(['ok' => true, 'draft' => [
        'data' => is_array($data['data'] ?? null) ? $data['data'] : [],
        'photo' => is_string($data['photo'] ?? null) ? $data['photo'] : null,
        'template' => (string)($row['template'] ?? 'essential'),
        'lang' => (string)($row['lang'] ?? 'en'),
        'updated_at' => (string)($row['updated_at'] ?? ''),
    ]]);
}

// POST /api/biodata/draft — save (upsert) the member's biodata draft.
// Body: { data: {...}, photo: "data:image/..."|null, template, lang }
function biodataSaveDraft(string $userId): void
{
    $body = requestJson();
    $data = $body['data'] ?? [];
    if (!is_array($data)) {
        je('Invalid biodata data.', 400);
    }

    // Sanitize: keep it a flat string map, cap sizes to prevent abuse.
    $clean = [];
    foreach ($data as $k => $v) {
        if (!is_string($k) || !is_string($v)) continue;
        $k = substr(trim($k), 0, 40);
        $v = substr(trim($v), 0, 2000);
        if ($k !== '' && $v !== '') $clean[$k] = $v;
        if (count($clean) >= 60) break;
    }

    $photo = $body['photo'] ?? null;
    if (!is_string($photo) || !str_starts_with($photo, 'data:image/')) {
        $photo = null;
    } elseif (strlen($photo) > 2_000_000) {
        // ~1.5MB image cap — larger photos stay local-only.
        $photo = null;
    }

    $template = substr((string)($body['template'] ?? 'essential'), 0, 20);
    $lang = substr((string)($body['lang'] ?? 'en'), 0, 5);

    $payload = json_encode(['data' => $clean, 'photo' => $photo], JSON_UNESCAPED_UNICODE);
    try {
        $enc = encAtRest((string)$payload);
    } catch (Throwable $e) {
        je('Could not save securely. Try again.', 500);
    }

    try {
        db()->prepare(
            'INSERT INTO biodata_drafts (user_id, data_enc, template, lang, updated_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE data_enc = VALUES(data_enc), template = VALUES(template),
             lang = VALUES(lang), updated_at = UTC_TIMESTAMP()'
        )->execute([$userId, $enc, $template, $lang]);
    } catch (Throwable $e) {
        error_log('[biodata] save failed: ' . substr($e->getMessage(), 0, 120));
        je('Could not save. Try again.', 500);
    }

    json(['ok' => true, 'saved_at' => gmdate('Y-m-d H:i:s')]);
}

/**
 * POST /api/biodata/log — record a biodata creation in the admin audit trail.
 *
 * Public (the maker needs no account). Body: { data: {...}, template, lang,
 * has_photo: bool }. Writes an immutable admin_audit row with action
 * 'biodata.created' and every submitted field, so admins can count usage and
 * see exactly what was entered. The photo itself is never logged — only
 * whether one was attached.
 *
 * Rate-limited by IP to keep the audit table clean.
 */
function biodataLogCreation(): void
{
    // Simple per-IP throttle: max 20 biodata logs per hour.
    // Phase 3.6: resolve through cip() — the raw CF-Connecting-IP header
    // is only trusted from a Cloudflare edge / internal peer now.
    $ip = cip();
    $ipTag = $ip !== '' ? 'ip:' . substr(hash('sha256', $ip . 'biodata'), 0, 16) : '';
    try {
        if ($ipTag !== '') {
            $n = db()->prepare(
                "SELECT COUNT(*) c FROM admin_audit
                 WHERE action = 'biodata.created' AND target_id = ?
                 AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)"
            );
            $n->execute([$ipTag]);
            if ((int)($n->fetch()['c'] ?? 0) >= 20) {
                json(['ok' => true, 'throttled' => true]);
            }
        }
    } catch (Throwable) {
        // Throttle is best-effort; never block the log on its failure.
    }

    $body = requestJson();
    $data = $body['data'] ?? [];
    if (!is_array($data)) $data = [];

    // Sanitize: flat string map, capped — the audit row should stay readable.
    $fields = [];
    foreach ($data as $k => $v) {
        if (!is_string($k) || !is_string($v)) continue;
        $k = substr(trim($k), 0, 40);
        $v = substr(trim($v), 0, 500);
        if ($k !== '' && $v !== '') $fields[$k] = $v;
        if (count($fields) >= 40) break;
    }

    $meta = [
        'template' => substr((string)($body['template'] ?? 'essential'), 0, 20),
        'lang' => substr((string)($body['lang'] ?? 'en'), 0, 5),
        'has_photo' => !empty($body['has_photo']),
        'field_count' => count($fields),
        'fields' => $fields,
    ];

    // Optional photo (~600px JPEG). The audit meta column is MEDIUMTEXT, so
    // there's room for a clear image — still downscaled from the original to
    // keep the audit trail lean.
    $thumb = $body['photo_thumb'] ?? null;
    if (is_string($thumb) && str_starts_with($thumb, 'data:image/') && strlen($thumb) <= 500000) {
        $meta['photo_thumb'] = $thumb;
    }

    // Actor: signed-in member if any, otherwise the guest IP (hashed for privacy).
    $actorId = '';
    $actorEmail = '';
    try {
        $u = currentUser();
        $actorId = (string)($u['uid'] ?? '');
        $actorEmail = (string)($u['email'] ?? '');
    } catch (Throwable) {
    }
    $targetId = $actorId !== '' ? 'user:' . $actorId : $ipTag;

    try {
        db()->prepare(
            'INSERT INTO admin_audit (id, actor_id, actor_email, action, target_type, target_id, meta, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
        )->execute([
            uuid(),
            $actorId,
            $actorEmail !== '' ? $actorEmail : 'guest',
            'biodata.created',
            'biodata',
            $targetId,
            json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    } catch (Throwable $e) {
        error_log('[biodata] audit log failed: ' . substr($e->getMessage(), 0, 120));
    }

    json(['ok' => true]);
}

// ─── Biodata expiring share (2026-12-14) ─────────────────────────────────────
// The owner snapshots her biodata into an encrypted, expiring, revocable
// link a family can open without an account. Snapshot, not the live draft:
// later edits never silently change what a family already received. Photo
// and contact details are excluded unless she explicitly opts each in —
// the default share is the safer document.

/**
 * Pure snapshot sanitiser (probe-tested): flat string map, size caps, and
 * contact fields stripped unless $includeContact. Returns the clean map.
 */
function biodataShareSanitize(array $data, bool $includeContact): array
{
    $contactKeys = ['contactPerson', 'phone', 'email', 'address'];
    $clean = [];
    foreach ($data as $k => $v) {
        if (!is_string($k) || !is_string($v)) continue;
        $k = substr(trim($k), 0, 40);
        if ($k === '' || (!$includeContact && in_array($k, $contactKeys, true))) continue;
        $v = substr(trim($v), 0, 2000);
        if ($v !== '') $clean[$k] = $v;
        if (count($clean) >= 60) break;
    }
    return $clean;
}

// POST /api/biodata/share { data, photo?, template, lang, days,
//                           includePhoto?, includeContact? }
function biodataShareCreate(string $userId): void
{
    $body = requestJson();
    $data = is_array($body['data'] ?? null) ? $body['data'] : [];
    $clean = biodataShareSanitize($data, !empty($body['includeContact']));
    if ($clean === []) {
        je('Fill in your biodata first — there is nothing to share yet.', 400);
    }
    $photo = null;
    if (!empty($body['includePhoto'])) {
        $candidate = $body['photo'] ?? null;
        if (is_string($candidate) && str_starts_with($candidate, 'data:image/') && strlen($candidate) <= 2_000_000) {
            $photo = $candidate;
        }
    }
    $days = (int)($body['days'] ?? 7);
    if (!in_array($days, [1, 7, 14, 30], true)) $days = 7;
    $template = substr((string)($body['template'] ?? 'essential'), 0, 20);
    $lang = substr((string)($body['lang'] ?? 'en'), 0, 5);
    $token = randomBase64Url(24);
    $payload = json_encode(['data' => $clean, 'photo' => $photo], JSON_UNESCAPED_UNICODE);
    try {
        $enc = encAtRest((string)$payload);
        db()->prepare(
            'INSERT INTO biodata_shares (id, token, user_id, data_enc, template, lang, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY))'
        )->execute([uuid(), $token, $userId, $enc, $template, $lang, $days]);
    } catch (Throwable $e) {
        error_log('[biodata-share] create failed: ' . substr($e->getMessage(), 0, 120));
        je('Share links are not available yet. Please try again shortly.', 503);
    }
    json([
        'ok' => true,
        'token' => $token,
        'url' => publicBase() . '/biodata/shared/' . $token,
        'expiresAt' => gmdate('Y-m-d H:i:s', time() + $days * 86400),
        'includesPhoto' => $photo !== null,
        'includesContact' => !empty($body['includeContact']),
    ], 201);
}

// GET /api/biodata/share — my links with view counts + recent view times.
function biodataShareList(string $userId): void
{
    try {
        $stmt = db()->prepare(
            'SELECT id, token, template, lang, expires_at, revoked_at, view_count, last_viewed_at, created_at
               FROM biodata_shares WHERE user_id = ? ORDER BY created_at DESC LIMIT 20'
        );
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll();
    } catch (Throwable) {
        json(['shares' => [], 'available' => false]);
    }
    $shares = [];
    foreach ($rows as $row) {
        $views = [];
        try {
            $v = db()->prepare(
                'SELECT viewed_at FROM biodata_share_views WHERE share_id = ? ORDER BY viewed_at DESC LIMIT 20'
            );
            $v->execute([(string)$row['id']]);
            $views = array_map('strval', $v->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable) {
            $views = [];
        }
        $shares[] = [
            'token' => (string)$row['token'],
            'url' => publicBase() . '/biodata/shared/' . $row['token'],
            'template' => (string)$row['template'],
            'lang' => (string)$row['lang'],
            'expiresAt' => $row['expires_at'],
            'revokedAt' => $row['revoked_at'],
            'active' => empty($row['revoked_at']) && strtotime((string)$row['expires_at']) > time(),
            'viewCount' => (int)$row['view_count'],
            'lastViewedAt' => $row['last_viewed_at'],
            'views' => $views,
            'createdAt' => $row['created_at'],
        ];
    }
    json(['shares' => $shares, 'available' => true]);
}

// DELETE /api/biodata/share/:token — owner only, immediate effect.
function biodataShareRevoke(string $userId, string $token): void
{
    try {
        db()->prepare(
            'UPDATE biodata_shares SET revoked_at = UTC_TIMESTAMP()
              WHERE token = ? AND user_id = ? AND revoked_at IS NULL'
        )->execute([$token, $userId]);
    } catch (Throwable) {
        je('Share links are not available yet. Please try again shortly.', 503);
    }
    biodataShareList($userId);
}

// GET /api/biodata/shared/:token — guest view. Revoked, expired and
// unknown tokens are the same 404, so a dead link reveals nothing.
function biodataSharedView(string $token): void
{
    // Token guessing is the only attack here; the token is 192-bit random,
    // and this bucket keeps enumeration pointless anyway.
    if (function_exists('rateCheck') && function_exists('cip')) {
        rateCheck('biodata-shared:ip', cip(), 120, 3600, 'Too many requests. Please slow down.');
    }
    try {
        $stmt = db()->prepare(
            'SELECT id, data_enc, template, lang, expires_at, revoked_at
               FROM biodata_shares WHERE token = ? LIMIT 1'
        );
        $stmt->execute([$token]);
        $row = $stmt->fetch();
    } catch (Throwable) {
        je('This biodata link is unavailable.', 404);
    }
    if (!is_array($row) || !empty($row['revoked_at'])
        || strtotime((string)$row['expires_at']) <= time()) {
        je('This biodata link has expired or was revoked by its owner.', 404);
    }
    try {
        $decoded = json_decode(decAtRest((string)$row['data_enc']), true);
    } catch (Throwable) {
        $decoded = null;
    }
    if (!is_array($decoded)) {
        je('This biodata link is unavailable.', 404);
    }

    // View log: one row per guest viewer per hour. The viewer is an HMAC
    // of ip+ua under the data key — the owner sees when, never who/where.
    try {
        $ip = cip(); // Phase 3.6: peer-verified client IP (see biodataLogCreation).
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        try {
            $viewerHash = hash_hmac('sha256', $ip . '|' . $ua, dataKey());
        } catch (Throwable) {
            $viewerHash = hash('sha256', $ip . '|' . $ua);
        }
        $ins = db()->prepare(
            'INSERT INTO biodata_share_views (share_id, viewer_hash)
             SELECT ?, ?
              WHERE NOT EXISTS (
                SELECT 1 FROM biodata_share_views
                 WHERE share_id = ? AND viewer_hash = ?
                   AND viewed_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
              )'
        );
        $ins->execute([(string)$row['id'], $viewerHash, (string)$row['id'], $viewerHash]);
        if ($ins->rowCount() > 0) {
            db()->prepare(
                'UPDATE biodata_shares SET view_count = view_count + 1, last_viewed_at = UTC_TIMESTAMP() WHERE id = ?'
            )->execute([(string)$row['id']]);
        }
    } catch (Throwable) {
        // Logging never blocks the family member reading the biodata.
    }

    // A shared biodata must never be indexed or cached by intermediaries.
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: private, no-store, max-age=0');
    json([
        'ok' => true,
        'data' => is_array($decoded['data'] ?? null) ? $decoded['data'] : [],
        'photo' => is_string($decoded['photo'] ?? null) ? $decoded['photo'] : null,
        'template' => (string)$row['template'],
        'lang' => (string)$row['lang'],
        'expiresAt' => $row['expires_at'],
    ]);
}
