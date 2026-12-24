<?php
// Social Scheduler routes (Phase 1, 2026-11-21).
//
// Admin API (all under /api/admin/social/*, dispatched from routeAdmin —
// admin auth already enforced there):
//   GET    /accounts                 connected accounts + config status
//   DELETE /accounts/:id             disconnect (tokens wiped)
//   POST   /accounts/:id/reactivate  clear needs_attention after a check
//   GET    /connect/meta             -> {url} Meta OAuth start
//   GET    /connect/facebook         -> alias of /connect/meta
//   GET    /connect/youtube          -> {url} Google OAuth start
//   POST   /media                    multipart upload -> {mediaPath,...}
//   GET    /posts                    queue list with per-target status,
//                                    plus `publisher` (heartbeat of the
//                                    publish cron — last run/processed/
//                                    stale flag) and `deadTargets`
//                                    (watchdog dead-letter list for the
//                                    Needs Attention banner)
//   POST   /posts                    create (draft | scheduled | now)
//   GET    /posts/:id
//   PUT    /posts/:id                edit an unsent post
//   DELETE /posts/:id                cancel/delete an unsent post
//   POST   /posts/:id/publish-now
//   POST   /posts/:id/retry          retry failed targets only
//   POST   /posts/:id/targets/:platform/retry
//                                    retry ONE platform target only
//                                    (published targets are refused)
//   GET    /autopilot                autopilot settings
//   PUT    /autopilot                save autopilot settings
//
// Public (no admin session possible mid-redirect / for platform fetches):
//   GET  /api/social-oauth/:provider/callback   OAuth redirect target
//   GET  /api/social-media/:file                serve an uploaded media
//                                               file (platforms fetch
//                                               these URLs, e.g. IG)
//   POST /api/social-ingest                     REEL INGEST — protected
//                                               by X-Ingest-Key against
//                                               SOCIAL_INGEST_KEY env.
//                                               This is the seam where
//                                               the Muse-side ShortSmash
//                                               generator feeds finished
//                                               1080x1920 reels in.
declare(strict_types=1);

// ── Shared helpers ──────────────────────────────────────────────────────

function socialStateSign(array $payload): string
{
    $payload['exp'] = time() + 900;
    $b64 = rtrim(strtr(base64_encode((string)json_encode($payload)), '+/', '-_'), '=');
    return $b64 . '.' . hash_hmac('sha256', $b64, jwtSecret());
}

function socialStateVerify(string $state): ?array
{
    $parts = explode('.', $state);
    if (count($parts) !== 2) return null;
    [$b64, $sig] = $parts;
    if (!hash_equals(hash_hmac('sha256', $b64, jwtSecret()), $sig)) return null;
    $payload = json_decode((string)base64_decode(strtr($b64, '-_', '+/')), true);
    if (!is_array($payload) || (int)($payload['exp'] ?? 0) < time()) return null;
    return $payload;
}

function socialAccountPayload(array $row): array
{
    return [
        'id' => (string)$row['id'],
        'platform' => (string)$row['platform'],
        'platformAccountId' => (string)$row['platform_account_id'],
        'accountName' => $row['account_name'],
        'status' => (string)$row['status'],
        'consecutiveFailures' => (int)($row['consecutive_failures'] ?? 0),
        'tokenExpiresAt' => $row['token_expires_at'],
        'scopes' => $row['scopes'],
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
    ];
}

function socialPostPayload(array $row, array $targets): array
{
    return [
        'id' => (string)$row['id'],
        'caption' => (string)$row['caption'],
        'captionOverrides' => json_decode((string)($row['caption_overrides'] ?? ''), true) ?: null,
        'firstComment' => $row['first_comment'] ?? null,
        'mediaPath' => $row['media_path'],
        'mediaType' => $row['media_type'],
        'mediaUrl' => $row['media_url'],
        'thumbnailPath' => $row['thumbnail_path'] ?? null,
        'scheduledAt' => $row['scheduled_at'],
        'status' => (string)$row['status'],
        'source' => (string)($row['source'] ?? 'manual'),
        'createdAt' => $row['created_at'],
        'updatedAt' => $row['updated_at'],
        'targets' => array_map(static fn(array $t) => [
            'id' => (string)$t['id'],
            'platform' => (string)$t['platform'],
            'socialAccountId' => (string)$t['social_account_id'],
            'status' => (string)$t['status'],
            'platformPostId' => $t['platform_post_id'],
            'platformUrl' => $t['platform_url'],
            'error' => $t['error'],
            'attempts' => (int)$t['attempts'],
            'retryAttempts' => (int)($t['retry_attempts'] ?? 0),
            'nextRetryAt' => $t['next_retry_at'] ?? null,
            'publishedAt' => $t['published_at'],
        ], $targets),
    ];
}

function socialLoadPost(string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM social_posts WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $stmt = db()->prepare('SELECT * FROM social_post_targets WHERE post_id = ? ORDER BY platform ASC');
    $stmt->execute([$id]);
    return socialPostPayload($row, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Store an uploaded media file under the social media dir. Returns
 * [mediaPath, mediaType]. With $temp=true the file lands under a
 * '.tmp' name (social/<uuid>.tmp.<ext>) and the CALLER promotes it
 * once its post row exists — the transactional-ingest pattern
 * (Phase 4); temp files are invisible to the orphan sweep and are
 * deleted by the ingest shutdown guard on any failure.
 */
function socialStoreUpload(array $file, string $kind, bool $temp = false): array
{
    // Map PHP's upload error codes to specific messages. The generic
    // "did not arrive" hid the real 2026-11-21 failure: the host's 2M
    // upload_max_filesize rejected a 5.5 MB Reel with UPLOAD_ERR_INI_SIZE
    // before the app saw a single byte (limits since raised — see
    // php-api/.user.ini). INI_SIZE also leaves tmp_name empty, so this
    // check must run before the is_uploaded_file() check below.
    $uploadErr = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadErr !== UPLOAD_ERR_OK) {
        if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
            je('That file is larger than the server upload limit (' . ini_get('upload_max_filesize') . ').', 400);
        }
        if ($uploadErr === UPLOAD_ERR_PARTIAL) {
            je('The upload was interrupted — try again.', 400);
        }
        je('The upload did not arrive. Check the file and try again.', 400);
    }
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        je('The upload did not arrive. Check the file and try again.', 400);
    }
    $max = $kind === 'video' ? 200 * 1024 * 1024 : 15 * 1024 * 1024;
    if ((int)$file['size'] > $max) {
        je($kind === 'video' ? 'Video must be under 200 MB.' : 'Image must be under 15 MB.', 400);
    }
    // Directory budget (Social-Storage plan §3.4): the social media dir
    // has a hard cap (default 2 GB, env SOCIAL_MEDIA_BUDGET_BYTES). New
    // video is refused at/over the cap — this one check covers BOTH the
    // admin upload and the reel ingest, which share this store path.
    if ($kind === 'video' && function_exists('socialMediaBudgetExceeded') && socialMediaBudgetExceeded((int)$file['size'])) {
        je(socialMediaBudgetError(), 507);
    }
    $bytes = (string)file_get_contents($file['tmp_name']);
    $mime = class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : null;
    $allowed = $kind === 'video'
        ? ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm']
        : ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!is_string($mime) || !isset($allowed[$mime])) {
        // finfo can call an MP4 'video/mp4' or 'application/octet-stream'
        // depending on build; accept by extension only for mp4 video.
        if ($kind === 'video' && strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) === 'mp4') {
            $mime = 'video/mp4';
        } else {
            je('Unsupported file type: ' . (string)$mime, 400);
        }
    }
    $dir = photoBaseDir() . '/social';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        je('Could not save the file — server storage is not writable.', 500);
    }
    $rel = 'social/' . uuid() . ($temp ? '.tmp' : '') . '.' . $allowed[$mime];
    if (@file_put_contents(photoBaseDir() . '/' . $rel, $bytes) === false) {
        je('Could not save the file.', 500);
    }
    return [$rel, $kind];
}

/**
 * Store an uploaded custom-thumbnail image (ingest field 'thumbnail').
 * JPEG/PNG only, hard cap 2 MB (YouTube's own custom-thumbnail limit),
 * stored beside the video in the social media dir as
 * social/<uuid>-thumb.<ext>. Counts against the same directory budget
 * as video (Social-Storage plan §3.4) so thumbnails can never grow the
 * dir past its cap unnoticed. Returns the relative media path.
 */
function socialStoreThumbnail(array $file): string
{
    $uploadErr = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadErr !== UPLOAD_ERR_OK) {
        if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
            je('The thumbnail is larger than the server upload limit (' . ini_get('upload_max_filesize') . ').', 400);
        }
        if ($uploadErr === UPLOAD_ERR_PARTIAL) {
            je('The thumbnail upload was interrupted — try again.', 400);
        }
        je('The thumbnail did not arrive. Check the file and try again.', 400);
    }
    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        je('The thumbnail did not arrive. Check the file and try again.', 400);
    }
    if ((int)$file['size'] > 2 * 1024 * 1024) {
        je('Thumbnail must be under 2 MB.', 400);
    }
    if (function_exists('socialMediaBudgetExceeded') && socialMediaBudgetExceeded((int)$file['size'])) {
        je(socialMediaBudgetError(), 507);
    }
    $bytes = (string)file_get_contents($file['tmp_name']);
    // Format from the magic bytes first: deterministic on every host.
    // (Live probe 2026-11-21: production's finfo rejected a standard
    // ffmpeg PNG that local finfo accepts — the web SAPI's fileinfo
    // cannot be trusted as the only gate.) finfo stays as a second
    // opinion for files whose signatures were mangled in transit.
    $ext = null;
    if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
        $ext = 'jpg';
    } elseif (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
        $ext = 'png';
    } else {
        $mime = class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : null;
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png'][$mime ?? ''] ?? null;
    }
    if ($ext === null) {
        je('Thumbnail must be a JPEG or PNG image.', 400);
    }
    $dir = photoBaseDir() . '/social';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        je('Could not save the thumbnail — server storage is not writable.', 500);
    }
    $rel = 'social/' . uuid() . '-thumb.' . $ext;
    if (@file_put_contents(photoBaseDir() . '/' . $rel, $bytes) === false) {
        je('Could not save the thumbnail.', 500);
    }
    return $rel;
}

/**
 * Next free hourly slot (UTC) for autopilot-fed content, honouring caps.
 *
 * Platform ladders: when $platforms is given, a slot only counts as
 * taken when a post already sitting there targets one of the SAME
 * platforms. YouTube-only posts (the daily top-6 reposts) therefore
 * run on their own ladder and never consume Facebook/Instagram hours,
 * and FB/IG posts never wait behind them — each family gets its full
 * set of hourly slots per day. With no $platforms, the legacy shared
 * ladder applies (any autopilot post takes the slot).
 */
function socialNextAutopilotSlot(array $platforms = []): string
{
    $takenSql = "SELECT 1 FROM social_posts WHERE source IN ('autopilot','autopilot_reel') AND scheduled_at = ? AND status IN ('scheduled','publishing') LIMIT 1";
    $takenParams = [];
    if ($platforms !== []) {
        $in = implode(',', array_fill(0, count($platforms), '?'));
        $takenSql = "SELECT 1 FROM social_posts p WHERE p.source IN ('autopilot','autopilot_reel') AND p.scheduled_at = ? AND p.status IN ('scheduled','publishing')
                     AND EXISTS (SELECT 1 FROM social_post_targets t WHERE t.post_id = p.id AND t.platform IN ($in)) LIMIT 1";
        $takenParams = array_values($platforms);
    }
    $slotTaken = static function (string $slot) use ($takenSql, $takenParams): bool {
        $stmt = db()->prepare($takenSql);
        $stmt->execute(array_merge([$slot], $takenParams));
        return (bool)$stmt->fetch();
    };
    // Settings slot times (UTC 'HH:MM') when the panel defines them:
    // the next free configured slot wins over the hourly ladder.
    if (function_exists('socialSchedulerSettings') && function_exists('socialNextSlotTs')) {
        $times = socialSchedulerSettings()['slots'] ?? [];
        if ($times !== []) {
            $ts = socialNextSlotTs(time(), $times);
            for ($i = 0; $i < 16 && $ts !== null; $i++) {
                $slot = gmdate('Y-m-d H:i:s', $ts);
                if (!$slotTaken($slot)) return $slot;
                $ts = socialNextSlotTs($ts, $times);
            }
        }
    }
    $ts = (int)(floor(time() / 3600) * 3600) + 3600;
    for ($i = 0; $i < 48; $i++) {
        $slot = gmdate('Y-m-d H:i:s', $ts + $i * 3600);
        if (!$slotTaken($slot)) return $slot;
    }
    return gmdate('Y-m-d H:i:s', $ts + 48 * 3600);
}

// ── Admin dispatch ──────────────────────────────────────────────────────

function routeAdminSocial(string $method, array $segments): void
{
    $sub = $segments[0] ?? null;

    if ($sub === 'accounts') {
        if ($method === 'GET' && ($segments[1] ?? null) === null) { socialAccountsList(); return; }
        if ($method === 'DELETE' && ($segments[1] ?? null) !== null) { socialAccountDisconnect((string)$segments[1]); return; }
        if ($method === 'POST' && ($segments[1] ?? null) !== null && ($segments[2] ?? null) === 'reactivate') { socialAccountReactivate((string)$segments[1]); return; }
    }
    if ($sub === 'connect' && $method === 'GET') {
        // 'facebook' accepted as an alias for 'meta' — the admin UI's
        // Facebook card originally sent 'facebook' verbatim and 404'd,
        // because only 'meta'/'youtube' were registered here.
        if (in_array($segments[1] ?? null, ['meta', 'facebook'], true)) { socialConnectMeta(); return; }
        if (($segments[1] ?? null) === 'youtube') { socialConnectYouTube(); return; }
    }
    if ($sub === 'media' && $method === 'POST') { socialMediaUpload(); return; }
    if ($sub === 'autopilot') {
        if ($method === 'GET') { socialAutopilotGet(); return; }
        if ($method === 'PUT' || $method === 'POST') { socialAutopilotUpdate(); return; }
    }
    if ($sub === 'settings') {
        if ($method === 'GET') { socialSettingsGet(); return; }
        if ($method === 'PUT' || $method === 'POST') { socialSettingsUpdate(); return; }
    }
    if ($sub === 'activity' && $method === 'GET') { socialActivityList(); return; }
    if ($sub === 'run-publisher' && $method === 'POST') { socialRunPublisherNow(); return; }
    // Orphan media TOOL (Phase 4): list files no post row references;
    // deletion is a separate explicit action, never a list side effect.
    if ($sub === 'orphans') {
        if ($method === 'GET') { socialOrphansList(); return; }
        if ($method === 'POST' && ($segments[1] ?? null) === 'delete') { socialOrphansDelete(); return; }
    }
    // Chunked retry-all-failed (2026-12-14): must precede posts/:id.
    if ($sub === 'posts' && $method === 'POST' && ($segments[1] ?? null) === 'retry-failed') {
        socialRetryAllFailed();
        return;
    }
    if ($sub === 'posts') {
        $id = $segments[1] ?? null;
        if ($method === 'GET' && $id === null) { socialPostsList(); return; }
        if ($method === 'POST' && $id === null) { socialPostCreate(); return; }
        if ($id !== null) {
            if ($method === 'GET' && ($segments[2] ?? null) === null) {
                $post = socialLoadPost((string)$id);
                if (!$post) je('Post not found.', 404);
                json(['ok' => true, 'post' => $post]);
            }
            if ($method === 'PUT' && ($segments[2] ?? null) === null) { socialPostUpdate((string)$id); return; }
            if ($method === 'DELETE' && ($segments[2] ?? null) === null) { socialPostDelete((string)$id); return; }
            if ($method === 'POST' && ($segments[2] ?? null) === 'publish-now') { socialPostPublishNow((string)$id); return; }
            if ($method === 'POST' && ($segments[2] ?? null) === 'retry') { socialPostRetry((string)$id); return; }
            if ($method === 'POST' && ($segments[2] ?? null) === 'targets' && ($segments[4] ?? null) === 'retry') { socialPostTargetRetry((string)$id, (string)($segments[3] ?? '')); return; }
        }
    }
    json(['error' => 'Not found'], 404);
}

// ── Accounts ────────────────────────────────────────────────────────────

function socialAccountsList(): void
{
    $rows = db()->query('SELECT * FROM social_accounts ORDER BY platform ASC, created_at ASC')->fetchAll(PDO::FETCH_ASSOC);
    json([
        'ok' => true,
        'config' => [
            'metaConfigured' => socialMetaConfigured(),
            'googleConfigured' => socialGoogleConfigured(),
            'ingestConfigured' => socialConfig()['ingestKey'] !== '',
        ],
        // Storage lifecycle status (Social-Storage plan §3.4): media dir
        // vs its 2 GB budget + the hourly watchdog's account tier, so the
        // admin panel can show "storage watch/block" before it's a fire.
        'storage' => function_exists('socialStorageStatus') ? socialStorageStatus() : null,
        'accounts' => array_map('socialAccountPayload', $rows),
    ]);
}

function socialAccountDisconnect(string $id): void
{
    $stmt = db()->prepare("UPDATE social_accounts SET status = 'disconnected', access_token_enc = NULL, refresh_token_enc = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) je('Account not found.', 404);
    auditLog('social.account.disconnected', 'social_account', $id);
    json(['ok' => true]);
}

function socialAccountReactivate(string $id): void
{
    $stmt = db()->prepare("UPDATE social_accounts SET status = 'connected', consecutive_failures = 0, updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'needs_attention'");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) je('Account not found or not flagged.', 404);
    auditLog('social.account.reactivated', 'social_account', $id);
    json(['ok' => true]);
}

// ── OAuth start ─────────────────────────────────────────────────────────

function socialConnectMeta(): void
{
    if (!socialMetaConfigured()) {
        je('Meta is not configured on the server yet. The Meta app does not exist yet — once it is created, set META_APP_ID and META_APP_SECRET in php-api/.env and this button will work.', 503);
    }
    $cfg = socialConfig();
    $admin = requireAdminUser();
    $state = socialStateSign(['provider' => 'meta', 'uid' => (string)$admin['uid']]);
    $redirect = $cfg['apiPublicUrl'] . '/social-oauth/meta/callback';
    $url = 'https://www.facebook.com/' . $cfg['metaGraphVersion'] . '/dialog/oauth?' . http_build_query([
        'client_id' => $cfg['metaAppId'],
        'redirect_uri' => $redirect,
        'state' => $state,
        // business_management is REQUIRED for the callback's business
        // discovery route (/me/businesses -> owned_pages/client_pages).
        // Round 1 shipped without it in this list, so that route could
        // never return the portfolio-owned Shia Rishta Page.
        'scope' => 'pages_show_list,pages_read_engagement,pages_manage_posts,business_management,instagram_basic,instagram_content_publish,pages_manage_engagement,instagram_manage_comments',
        'response_type' => 'code',
    ]);
    json(['ok' => true, 'url' => $url]);
}

function socialConnectYouTube(): void
{
    if (!socialGoogleConfigured()) {
        je('Google is not configured on the server yet. Create the Google Cloud project, enable YouTube Data API v3, and set GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET in php-api/.env.', 503);
    }
    $cfg = socialConfig();
    $admin = requireAdminUser();
    $state = socialStateSign(['provider' => 'google', 'uid' => (string)$admin['uid']]);
    $redirect = $cfg['apiPublicUrl'] . '/social-oauth/google/callback';
    $url = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
        'client_id' => $cfg['googleClientId'],
        'redirect_uri' => $redirect,
        'response_type' => 'code',
        'scope' => 'https://www.googleapis.com/auth/youtube.upload https://www.googleapis.com/auth/youtube.readonly',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'state' => $state,
    ]);
    json(['ok' => true, 'url' => $url]);
}

// ── Meta page discovery ─────────────────────────────────────────────────

/**
 * Format a Graph error from a socialHttp() response for diagnostics:
 * "error <code>/<subcode>: <message>" (message clipped). Returns null
 * when the response carries no error. Never includes the access token
 * or the request URL — only Meta's own error fields.
 */
function socialGraphErrorDiag(array $res): ?string
{
    $err = $res['json']['error'] ?? null;
    if (is_array($err)) {
        $code = (string)($err['code'] ?? '?');
        $sub = isset($err['error_subcode']) ? '/' . (string)$err['error_subcode'] : '';
        $msg = trim((string)($err['message'] ?? 'unknown Graph error'));
        return 'error ' . $code . $sub . ': ' . substr($msg, 0, 140);
    }
    if (!empty($res['error'])) return 'transport: ' . substr((string)$res['error'], 0, 140);
    if (($res['json'] ?? null) === null && (int)($res['status'] ?? 0) >= 400) {
        return 'HTTP ' . (int)$res['status'] . ' with no Graph error body';
    }
    return null;
}

/**
 * GET a Graph list endpoint and follow paging.next (bounded to 5 pages).
 * Returns the merged `data` rows; a failed/permission-denied call yields
 * [] so callers can fall back to another route instead of dying — but
 * the first failure's Graph error is written to $firstError (when the
 * caller passes it) so an empty result is never again indistinguishable
 * from a permission error (the round-1/round-2 connect bug: every route
 * silently "empty", zero signal about why).
 */
function socialGraphListAll(string $url, string $accessToken, ?string &$firstError = null): array
{
    $rows = [];
    $next = $url;
    for ($i = 0; $i < 5 && $next !== ''; $i++) {
        $sep = str_contains($next, '?') ? '&' : '?';
        $full = str_contains($next, 'access_token=') ? $next : $next . $sep . 'access_token=' . urlencode($accessToken);
        $res = socialHttp('GET', $full);
        $data = $res['json']['data'] ?? null;
        if (!is_array($data)) {
            if ($firstError === null) $firstError = socialGraphErrorDiag($res) ?? 'no data in response';
            break;
        }
        foreach ($data as $row) {
            if (is_array($row)) $rows[] = $row;
        }
        $next = (string)($res['json']['paging']['next'] ?? '');
    }
    return $rows;
}

/**
 * Build the admin-facing error for a zero-page discovery: one entry per
 * route with its outcome (row count, "empty", or the Graph error), plus
 * any key permissions that were declined / not granted. One failed
 * connect attempt must be enough to diagnose the cause. Contains no
 * tokens — only Meta's own error text and route tallies.
 *
 * @param array<string,string> $diag        route => outcome
 * @param array<int,string>    $missingPerms permission names
 */
function socialMetaNoPagesMessage(array $diag, array $missingPerms): string
{
    $parts = [];
    foreach ($diag as $route => $outcome) $parts[] = $route . ': ' . $outcome;
    $msg = 'No Facebook Page was found on that Meta account. Discovery — '
        . ($parts ? implode('; ', $parts) : 'no routes ran') . '.';
    if ($missingPerms !== []) {
        $msg .= ' Permissions declined or not granted: ' . implode(', ', $missingPerms) . '.';
    }
    return substr($msg, 0, 600);
}

/**
 * Discover every Facebook Page the connecting user can act on.
 *
 * Routes, in order (results merged):
 *   1. /me/accounts?limit=100 — the classic edge; the raised limit
 *      matters for users who manage many Pages.
 *   2. /me?fields=accounts{...} — the same connection nested under /me;
 *      under Facebook Login for Business this can return the granted
 *      assets even when the top-level edge comes back empty.
 *   3. Business route (only when routes 1–2 found nothing, or found
 *      pages but none carries a linked Instagram account): enumerate
 *      the user's businesses and merge their owned_pages + client_pages.
 *      Requires business_management — requested at connect since round
 *      2; round 1 never asked for it, so this route silently errored.
 *      The Shia Rishta Page is owned by business portfolio
 *      2222291815376368, so it only shows up reliably through here.
 *
 * Every route's outcome (row count / "empty" / first Graph error) is
 * recorded into $diag when the caller passes it, so a zero-page result
 * carries its own diagnosis instead of a bare "no Page found".
 *
 * Pages are deduped by id (fields merged so a later route can fill a
 * missing access_token / IG link) and sorted with IG-linked pages first,
 * so the earliest-stored facebook account — the one autopilot/ingest
 * pick by default — is a page that has an Instagram account.
 *
 * @param array<string,string>|null $diag route => outcome, filled when passed
 * @return array<int,array<string,mixed>>
 */
function socialDiscoverMetaPages(string $userToken, string $version, ?array &$diag = null): array
{
    $fields = 'id,name,access_token,instagram_business_account{id,username}';
    $base = 'https://graph.facebook.com/' . $version;
    $diag = [];
    $byId = [];
    $add = static function (array $rows) use (&$byId): void {
        foreach ($rows as $row) {
            $id = (string)($row['id'] ?? '');
            if ($id === '') continue;
            if (!isset($byId[$id])) { $byId[$id] = $row; continue; }
            foreach (['name', 'access_token', 'instagram_business_account'] as $k) {
                if (empty($byId[$id][$k]) && !empty($row[$k])) $byId[$id][$k] = $row[$k];
            }
        }
    };
    $hasIg = static function (array $pages): bool {
        foreach ($pages as $p) {
            if (!empty($p['instagram_business_account']['id'])) return true;
        }
        return false;
    };
    $tally = static fn(array $rows, ?string $err): string => $err ?? ($rows === [] ? 'empty' : count($rows) . ' row(s)');

    // Route 1: /me/accounts.
    $err = null;
    $rows = socialGraphListAll($base . '/me/accounts?fields=' . $fields . '&limit=100', $userToken, $err);
    $diag['accounts'] = $tally($rows, $err);
    $add($rows);

    // Route 2: accounts connection nested under /me.
    $res = socialHttp('GET', $base . '/me?fields=accounts{' . $fields . '}&access_token=' . urlencode($userToken));
    $nested = $res['json']['accounts']['data'] ?? null;
    if (is_array($nested)) {
        $diag['me.accounts-field'] = $nested === [] ? 'empty' : count($nested) . ' row(s)';
        $add($nested);
        $next = (string)($res['json']['accounts']['paging']['next'] ?? '');
        if ($next !== '') $add(socialGraphListAll($next, $userToken));
    } else {
        $diag['me.accounts-field'] = socialGraphErrorDiag($res) ?? 'empty';
    }

    // Route 3: businesses -> owned/client pages.
    if ($byId === [] || !$hasIg($byId)) {
        $errB = null;
        $businesses = socialGraphListAll($base . '/me/businesses?fields=id,name', $userToken, $errB);
        $diag['businesses'] = $tally($businesses, $errB);
        if ($businesses !== []) {
            $pageRows = 0;
            $errP = null;
            foreach ($businesses as $biz) {
                $bid = (string)($biz['id'] ?? '');
                if ($bid === '') continue;
                $e1 = null;
                $e2 = null;
                $owned = socialGraphListAll($base . '/' . $bid . '/owned_pages?fields=' . $fields, $userToken, $e1);
                $client = socialGraphListAll($base . '/' . $bid . '/client_pages?fields=' . $fields, $userToken, $e2);
                $pageRows += count($owned) + count($client);
                if ($errP === null) $errP = $e1 ?? $e2;
                $add($owned);
                $add($client);
            }
            $diag['business-pages'] = $errP ?? ($pageRows === 0 ? 'empty' : $pageRows . ' row(s)');
        }
    }

    $pages = array_values($byId);
    usort($pages, static function (array $a, array $b): int {
        $ai = !empty($a['instagram_business_account']['id']) ? 0 : 1;
        $bi = !empty($b['instagram_business_account']['id']) ? 0 : 1;
        return $ai <=> $bi;
    });
    return $pages;
}

// ── OAuth callbacks (public — state is HMAC-signed) ─────────────────────

function routeSocialOAuth(string $provider, string $action): void
{
    if ($action !== 'callback') { json(['error' => 'Not found'], 404); }
    $cfg = socialConfig();
    $back = $cfg['adminUrl'];
    $fail = static function (string $msg) use ($back): never {
        header('Location: ' . $back . '?social_error=' . urlencode($msg));
        exit;
    };
    $state = socialStateVerify((string)($_GET['state'] ?? ''));
    if (!$state || ($state['provider'] ?? '') !== $provider) $fail('Sign-in link expired or invalid. Please try connecting again from the admin.');
    $code = (string)($_GET['code'] ?? '');
    if ($code === '') $fail('The provider did not return an authorization code.');

    if ($provider === 'meta') {
        if (!socialMetaConfigured()) $fail('Meta is not configured on the server.');
        $redirect = $cfg['apiPublicUrl'] . '/social-oauth/meta/callback';
        $tok = socialHttp('GET', 'https://graph.facebook.com/' . $cfg['metaGraphVersion'] . '/oauth/access_token?' . http_build_query([
            'client_id' => $cfg['metaAppId'], 'client_secret' => $cfg['metaAppSecret'],
            'redirect_uri' => $redirect, 'code' => $code,
        ]));
        $short = (string)($tok['json']['access_token'] ?? '');
        if ($short === '') $fail('Meta did not return an access token.');
        // Exchange for a long-lived user token; Page tokens derived from
        // it do not expire on the normal 60-day cycle.
        $long = socialHttp('GET', 'https://graph.facebook.com/' . $cfg['metaGraphVersion'] . '/oauth/access_token?' . http_build_query([
            'grant_type' => 'fb_exchange_token', 'client_id' => $cfg['metaAppId'],
            'client_secret' => $cfg['metaAppSecret'], 'fb_exchange_token' => $short,
        ]));
        $userToken = (string)($long['json']['access_token'] ?? $short);
        // Page discovery must survive Facebook Login for Business
        // asset-scoped grants: /me/accounts can come back EMPTY when the
        // user granted specific assets instead of "all Pages", and its
        // nested instagram_business_account expansion can be missing even
        // when pages are returned. socialDiscoverMetaPages() tries the
        // /me/accounts edge, the accounts connection nested under /me,
        // and the business route (owned + client pages), and reports
        // each route's outcome in $diag.
        $base = 'https://graph.facebook.com/' . $cfg['metaGraphVersion'];
        $diag = [];
        $list = socialDiscoverMetaPages($userToken, $cfg['metaGraphVersion'], $diag);
        if ($list === []) {
            // Distinguish "permission declined / never granted" (fix:
            // re-grant in the OAuth dialog) from "granted but empty"
            // (fix: asset assignment). /me/permissions is only read on
            // this failure path, so a successful connect pays nothing.
            $permStatus = [];
            foreach (socialGraphListAll($base . '/me/permissions', $userToken) as $pr) {
                if (!empty($pr['permission'])) $permStatus[(string)$pr['permission']] = (string)($pr['status'] ?? '');
            }
            $missing = [];
            foreach (['pages_show_list', 'pages_manage_posts', 'business_management', 'instagram_basic'] as $key) {
                if (($permStatus[$key] ?? '') !== 'granted') $missing[] = $key;
            }
            $fail(socialMetaNoPagesMessage($diag, $missing));
        }
        $scopes = 'pages_show_list,pages_read_engagement,pages_manage_posts,business_management,instagram_basic,instagram_content_publish,pages_manage_engagement,instagram_manage_comments';
        $stored = 0;
        foreach ($list as $page) {
            $pageToken = (string)($page['access_token'] ?? '');
            if ($pageToken === '' || empty($page['id'])) continue;
            $pageId = (string)$page['id'];
            // Phase 4: FB/IG token expiry is TRACKED (it was stored
            // NULL = 'unknown' forever). Page tokens derived from a
            // long-lived user token do not expire on the normal
            // 60-day cycle, but the long-lived USER token does — so
            // the row carries now+60d as the tracked estimate and the
            // admin warning at ≤2 days prompts a reconnect in time.
            $metaExpires = gmdate('Y-m-d H:i:s', time() + 60 * 86400);
            socialUpsertAccount('facebook', $pageId, (string)($page['name'] ?? 'Facebook Page'), $pageToken, null, $metaExpires, $scopes);
            $stored++;
            // Instagram discovery: use the list payload when present,
            // otherwise ask the Page directly — the nested field is not
            // reliably expanded on list responses for business logins.
            $ig = $page['instagram_business_account'] ?? null;
            if (!is_array($ig) || empty($ig['id'])) {
                $one = socialHttp('GET', $base . '/' . $pageId . '?fields=instagram_business_account{id,username}&access_token=' . urlencode($pageToken));
                $ig = $one['json']['instagram_business_account'] ?? null;
            }
            if (is_array($ig) && !empty($ig['id'])) {
                $igName = (string)($ig['username'] ?? '');
                if ($igName === '') {
                    $igRes = socialHttp('GET', $base . '/' . (string)$ig['id'] . '?fields=username&access_token=' . urlencode($pageToken));
                    $igName = (string)($igRes['json']['username'] ?? '');
                }
                socialUpsertAccount('instagram', (string)$ig['id'], $igName !== '' ? $igName : 'Instagram', $pageToken, null, $metaExpires, $scopes);
            }
        }
        if ($stored === 0) $fail('Facebook Pages were visible but none returned a Page access token. Please grant Page access for the app and try again.');
        header('Location: ' . $back . '?social_connected=meta');
        exit;
    }

    if ($provider === 'google') {
        if (!socialGoogleConfigured()) $fail('Google is not configured on the server.');
        $redirect = $cfg['apiPublicUrl'] . '/social-oauth/google/callback';
        $tok = socialHttp('POST', 'https://oauth2.googleapis.com/token', [
            'body' => http_build_query([
                'code' => $code, 'client_id' => $cfg['googleClientId'],
                'client_secret' => $cfg['googleClientSecret'],
                'redirect_uri' => $redirect, 'grant_type' => 'authorization_code',
            ]),
            'headers' => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $access = (string)($tok['json']['access_token'] ?? '');
        if ($access === '') $fail('Google did not return an access token.');
        $refresh = (string)($tok['json']['refresh_token'] ?? '');
        $expires = gmdate('Y-m-d H:i:s', time() + (int)($tok['json']['expires_in'] ?? 3600));
        $ch = socialHttp('GET', 'https://www.googleapis.com/youtube/v3/channels?part=snippet&mine=true', [
            'headers' => ['Authorization: Bearer ' . $access],
        ]);
        $channel = $ch['json']['items'][0] ?? null;
        if (!is_array($channel) || empty($channel['id'])) $fail('No YouTube channel was found on that Google account.');
        socialUpsertAccount('youtube', (string)$channel['id'], (string)($channel['snippet']['title'] ?? 'YouTube channel'), $access, $refresh !== '' ? $refresh : null, $expires, 'youtube.upload,youtube.readonly');
        header('Location: ' . $back . '?social_connected=youtube');
        exit;
    }

    $fail('Unknown provider.');
}

function socialUpsertAccount(string $platform, string $platformId, string $name, string $accessToken, ?string $refreshToken, ?string $expiresAt, string $scopes): void
{
    $existing = db()->prepare('SELECT id, refresh_token_enc FROM social_accounts WHERE platform = ? AND platform_account_id = ? LIMIT 1');
    $existing->execute([$platform, $platformId]);
    $row = $existing->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        // Keep an existing refresh token when the provider did not send
        // a new one (Google only sends it on first consent).
        $refreshEnc = $refreshToken !== null ? encAtRest($refreshToken) : $row['refresh_token_enc'];
        db()->prepare("UPDATE social_accounts SET account_name = ?, access_token_enc = ?, refresh_token_enc = ?, token_expires_at = ?, scopes = ?, status = 'connected', consecutive_failures = 0, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([$name, encAtRest($accessToken), $refreshEnc, $expiresAt, $scopes, $row['id']]);
        return;
    }
    db()->prepare('INSERT INTO social_accounts (id, platform, platform_account_id, account_name, access_token_enc, refresh_token_enc, token_expires_at, scopes, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'connected\')')
        ->execute([uuid(), $platform, $platformId, $name, encAtRest($accessToken), $refreshToken !== null ? encAtRest($refreshToken) : null, $expiresAt, $scopes]);
}

// ── Media ───────────────────────────────────────────────────────────────

function socialMediaUpload(): void
{
    requireAdminUser();
    // VIDEOS ONLY (2026-12-15): image uploads to the scheduler refused.
    if (($_POST['kind'] ?? 'video') !== 'video') je('Scheduler is videos only — images are not posted through the social media scheduler.', 400);
    $kind = 'video';
    $file = $_FILES['media'] ?? null;
    if (!is_array($file)) je('Attach a media file.', 400);
    [$rel, $mediaType] = socialStoreUpload($file, $kind);
    json(['ok' => true, 'mediaPath' => $rel, 'mediaType' => $mediaType,
          'mediaUrl' => socialConfig()['apiPublicUrl'] . '/social-media/' . rawurlencode(basename($rel))], 201);
}

/** Public serve for platform fetches (IG containers pull from this URL). */
function routeSocialMediaServe(string $file): void
{
    $base = basename($file);
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $base)) { json(['error' => 'Not found'], 404); }
    $path = photoBaseDir() . '/social/' . $base;
    if (!is_file($path)) { json(['error' => 'Not found'], 404); }
    header('Content-Type: ' . socialMimeFor($path));
    header('Content-Length: ' . (string)filesize($path));
    header('Cache-Control: public, max-age=3600');
    readfile($path);
    exit;
}

// ── Posts CRUD ──────────────────────────────────────────────────────────

function socialVideoFeedPayload(): array
{
    $q = static fn(string $sql) => db()->query($sql)->fetchColumn();
    $queued = (int)($q("SELECT COUNT(*) FROM social_posts WHERE media_type='video' AND status IN ('scheduled','publishing')") ?: 0);
    $lastVideo = $q("SELECT MAX(COALESCE(scheduled_at, created_at)) FROM social_posts WHERE media_type='video' AND status IN ('published','partial')");
    $nextVideo = $q("SELECT MIN(scheduled_at) FROM social_posts WHERE media_type='video' AND status IN ('scheduled','publishing')");
    $lastIngest = function_exists('socialStateGet') ? socialStateGet('ingest_last_attempt_at') : null;
    $lastResult = function_exists('socialStateGet') ? socialStateGet('ingest_last_result') : null;
    return ['queuedVideos' => $queued, 'lastVideoAt' => $lastVideo ?: null,
        'nextVideoAt' => $nextVideo ?: null, 'lastIngestAttemptAt' => $lastIngest,
        'lastIngestResult' => $lastResult, 'starved' => $queued === 0];
}

function socialPostsList(): void
{
    $rows = db()->query('SELECT * FROM social_posts ORDER BY COALESCE(scheduled_at, created_at) DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $stmt = db()->prepare('SELECT * FROM social_post_targets WHERE post_id = ? ORDER BY platform ASC');
        $stmt->execute([$row['id']]);
        $out[] = socialPostPayload($row, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
    // Reliability layer (2026-11-22): the publisher heartbeat (so a
    // silent publisher is VISIBLE, not discovered hours later by a
    // human counting posts) and the watchdog dead-letter list.
    $dead = [];
    try {
        $drows = db()->query(
            "SELECT t.post_id, t.platform, t.error, t.retry_attempts, p.caption, p.scheduled_at
               FROM social_post_targets t JOIN social_posts p ON p.id = t.post_id
              WHERE t.status = 'dead' ORDER BY p.scheduled_at ASC LIMIT 50"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($drows as $d) {
            $dead[] = [
                'postId' => (string)$d['post_id'],
                'platform' => (string)$d['platform'],
                'error' => $d['error'],
                'retryAttempts' => (int)$d['retry_attempts'],
                'caption' => mb_substr((string)$d['caption'], 0, 140),
                'scheduledAt' => $d['scheduled_at'],
            ];
        }
    } catch (Throwable $e) {
        error_log('[social] dead-target list failed: ' . substr($e->getMessage(), 0, 120));
    }
    json([
        'ok' => true,
        'posts' => $out,
        'publisher' => socialHeartbeatPayload(socialPublisherHeartbeat(), time()),
        // Last-24h per-platform truth (Phase 0.4, 2026-12-17): read
        // from the same target rows the heartbeat tally uses.
        'publisherLastDay' => function_exists('socialLastDayByPlatform') ? socialLastDayByPlatform() : [],
        'deadTargets' => $dead,
        'deadTotal' => (int)(db()->query("SELECT COUNT(*) FROM social_post_targets WHERE status = 'dead'")->fetchColumn() ?: 0),
        // Phase 4 triage + dedupe + purge honesty (see helpers below).
        'deadTriage' => socialDeadTriage(),
        'duplicateQueue' => socialQueueDuplicates(),
        'purgePreview' => function_exists('socialPurgePreview') ? socialPurgePreview(50) : [],
        'heldTotal' => (int)(db()->query("SELECT COUNT(*) FROM social_post_targets WHERE status = 'held'")->fetchColumn() ?: 0),
        'failureSummary' => socialFailureSummary(),
        // Video-feed health (2026-12-15): reels arrive ONLY via the
        // external ingest; when that feed stops, image fallbacks keep
        // publishing and the outage is invisible. Surface it.
        'videoFeed' => socialVideoFeedPayload(),
    ]);
}

/** Validate + resolve the target accounts for a create/update payload. */
function socialResolveAccounts(array $accountIds): array
{
    if ($accountIds === []) je('Pick at least one connected account to post to.', 400);
    $accounts = [];
    foreach ($accountIds as $aid) {
        $stmt = db()->prepare('SELECT * FROM social_accounts WHERE id = ? LIMIT 1');
        $stmt->execute([(string)$aid]);
        $acc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$acc) je('One of the selected accounts no longer exists.', 400);
        if ((string)$acc['status'] === 'disconnected') je('Account "' . ($acc['account_name'] ?? $acc['platform']) . '" is disconnected.', 400);
        $accounts[] = $acc;
    }
    return $accounts;
}

function socialPostCreate(): void
{
    $admin = requireAdminUser();
    $body = requestJson();
    $caption = trim((string)($body['caption'] ?? ''));
    if ($caption === '') je('Write a caption first.', 400);
    // VIDEOS ONLY (2026-12-15): manual compose must attach a video.
    if (($body['mediaType'] ?? '') !== 'video' || empty($body['mediaPath'])) {
        je('Scheduler is videos only — attach a video. Image/text posts are disabled.', 400);
    }
    $accounts = socialResolveAccounts(is_array($body['accountIds'] ?? null) ? $body['accountIds'] : []);
    $publishNow = !empty($body['publishNow']);
    $scheduledAt = trim((string)($body['scheduledAt'] ?? ''));
    $status = $publishNow ? 'scheduled' : ($scheduledAt !== '' ? 'scheduled' : 'draft');
    $scheduledDb = null;
    if ($scheduledAt !== '') {
        $ts = strtotime($scheduledAt);
        if ($ts === false) je('Scheduled time is not a valid date/time.', 400);
        $scheduledDb = gmdate('Y-m-d H:i:s', $ts);
    }
    $overrides = null;
    if (isset($body['captionOverrides']) && is_array($body['captionOverrides']) && $body['captionOverrides'] !== []) {
        $clean = [];
        foreach (['facebook', 'instagram', 'youtube'] as $p) {
            if (!empty($body['captionOverrides'][$p])) $clean[$p] = (string)$body['captionOverrides'][$p];
        }
        $overrides = $clean ? (string)json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
    }
    $postId = uuid();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "INSERT INTO social_posts (id, caption, caption_overrides, media_path, media_type, media_url, scheduled_at, status, source, caption_hash, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'manual', ?, ?)"
        )->execute([
            $postId, $caption, $overrides,
            !empty($body['mediaPath']) ? (string)$body['mediaPath'] : null,
            !empty($body['mediaType']) ? (string)$body['mediaType'] : null,
            !empty($body['mediaUrl']) ? (string)$body['mediaUrl'] : null,
            $scheduledDb, $status, socialCaptionHash($caption), (string)$admin['uid'],
        ]);
        $ins = $pdo->prepare("INSERT INTO social_post_targets (id, post_id, social_account_id, platform, status) VALUES (?, ?, ?, ?, 'pending')");
        foreach ($accounts as $acc) $ins->execute([uuid(), $postId, $acc['id'], $acc['platform']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    auditLog('social.post.created', 'social_post', $postId, ['publishNow' => $publishNow]);
    if ($publishNow) {
        $result = socialPublishPost($postId);
        json(['ok' => true, 'post' => socialLoadPost($postId), 'publish' => $result], 201);
    }
    json(['ok' => true, 'post' => socialLoadPost($postId)], 201);
}

function socialPostUpdate(string $id): void
{
    requireAdminUser();
    $stmt = db()->prepare('SELECT * FROM social_posts WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) je('Post not found.', 404);
    if (in_array((string)$row['status'], ['published', 'publishing'], true)) {
        je('This post has already been published and cannot be edited.', 409);
    }
    $body = requestJson();
    $caption = array_key_exists('caption', $body) ? trim((string)$body['caption']) : (string)$row['caption'];
    if ($caption === '') je('Caption cannot be empty.', 400);
    $scheduledDb = $row['scheduled_at'];
    if (array_key_exists('scheduledAt', $body)) {
        $scheduledAt = trim((string)$body['scheduledAt']);
        if ($scheduledAt === '') { $scheduledDb = null; }
        else {
            $ts = strtotime($scheduledAt);
            if ($ts === false) je('Scheduled time is not a valid date/time.', 400);
            $scheduledDb = gmdate('Y-m-d H:i:s', $ts);
        }
    }
    db()->prepare('UPDATE social_posts SET caption = ?, caption_hash = ?, scheduled_at = ?, status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute([$caption, socialCaptionHash($caption), $scheduledDb, $scheduledDb ? 'scheduled' : 'draft', $id]);
    if (isset($body['accountIds']) && is_array($body['accountIds'])) {
        $accounts = socialResolveAccounts($body['accountIds']);
        db()->prepare("DELETE FROM social_post_targets WHERE post_id = ? AND status IN ('pending','failed')")->execute([$id]);
        $ins = db()->prepare("INSERT IGNORE INTO social_post_targets (id, post_id, social_account_id, platform, status) VALUES (?, ?, ?, ?, 'pending')");
        foreach ($accounts as $acc) $ins->execute([uuid(), $id, $acc['id'], $acc['platform']]);
    }
    json(['ok' => true, 'post' => socialLoadPost($id)]);
}

function socialPostDelete(string $id): void
{
    requireAdminUser();
    $stmt = db()->prepare('SELECT status FROM social_posts WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) je('Post not found.', 404);
    if ((string)$row['status'] === 'publishing') je('This post is publishing right now and cannot be deleted.', 409);
    db()->prepare('DELETE FROM social_post_targets WHERE post_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM social_posts WHERE id = ?')->execute([$id]);
    auditLog('social.post.deleted', 'social_post', $id);
    json(['ok' => true]);
}

function socialPostPublishNow(string $id): void
{
    requireAdminUser();
    $post = socialLoadPost($id);
    if (!$post) je('Post not found.', 404);
    if ($post['status'] === 'published') je('This post is already published.', 409);
    db()->prepare("UPDATE social_posts SET status = 'scheduled', scheduled_at = COALESCE(scheduled_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$id]);
    $result = socialPublishPost($id, false, null, true);
    auditLog('social.post.publish_now', 'social_post', $id, ['result' => $result['status']]);
    json(['ok' => true, 'post' => socialLoadPost($id), 'publish' => $result]);
}

function socialPostRetry(string $id): void
{
    requireAdminUser();
    $post = socialLoadPost($id);
    if (!$post) je('Post not found.', 404);
    $result = socialPublishPost($id, true, null, true);
    auditLog('social.post.retry', 'social_post', $id, ['result' => $result['status']]);
    json(['ok' => true, 'post' => socialLoadPost($id), 'publish' => $result]);
}

/**
 * Per-platform retry: POST /posts/:id/targets/:platform/retry.
 * Resets just that one target (error cleared, stuck 'publishing' claims
 * force-cleared, Instagram's resumable container id preserved) and
 * attempts its publish immediately. A published target is refused with
 * 409 so a retry click can never double-post. The response carries the
 * refreshed post plus the target's resulting status + error so the UI
 * can show the outcome in place.
 */
function socialPostTargetRetry(string $id, string $platform): void
{
    requireAdminUser();
    if (!in_array($platform, ['facebook', 'instagram', 'youtube'], true)) je('Unknown platform.', 400);
    $post = socialLoadPost($id);
    if (!$post) je('Post not found.', 404);
    $out = socialRetryPostTarget($id, $platform);
    if (!empty($out['refused'])) je((string)$out['error'], (int)($out['code'] ?? 409));
    auditLog('social.post.target_retry', 'social_post', $id, [
        'platform' => $platform,
        'targetStatus' => $out['target']['status'] ?? null,
    ]);
    json(['ok' => true, 'post' => socialLoadPost($id), 'target' => $out['target'],
          'publish' => ['status' => $out['status'], 'result' => $out['result']]]);
}

// ── Autopilot settings ──────────────────────────────────────────────────

function socialAutopilotGet(): void
{
    json(['ok' => true, 'autopilot' => socialAutopilotSettings()]);
}

function socialAutopilotUpdate(): void
{
    $admin = requireAdminUser();
    $body = requestJson();
    $settings = socialAutopilotSettings();
    if (array_key_exists('enabled', $body)) $settings['enabled'] = !empty($body['enabled']);
    if (isset($body['platforms']) && is_array($body['platforms'])) {
        foreach (['facebook', 'instagram', 'youtube'] as $p) {
            if (!isset($body['platforms'][$p]) || !is_array($body['platforms'][$p])) continue;
            if (array_key_exists('enabled', $body['platforms'][$p])) {
                $settings['platforms'][$p]['enabled'] = !empty($body['platforms'][$p]['enabled']);
            }
            if (array_key_exists('dailyCap', $body['platforms'][$p])) {
                $settings['platforms'][$p]['dailyCap'] = max(0, min(100, (int)$body['platforms'][$p]['dailyCap']));
            }
        }
    }
    socialAutopilotSaveSettings($settings, (string)$admin['uid']);
    auditLog('social.autopilot.updated', 'social_autopilot', 'settings', ['enabled' => $settings['enabled']]);
    json(['ok' => true, 'autopilot' => $settings]);
}

// ── Scheduler settings (admin Settings panel, 2026-11-23) ──────────────
// GET/PUT /api/admin/social/settings — every value lives in
// social_state (the social_scheduler_settings JSON — Phase 4 folded
// the old fb_daily_cap_test row into it) and is read at runtime
// by the publisher, the watchdog, the autopilot and the storage
// lifecycle: changing a value here never needs a code edit or deploy.

/** The full Settings-panel payload: values + live counters + token health. */
function socialSettingsPayload(): array
{
    $settings = socialSchedulerSettings();
    $pdo = db();

    // Token health for ALL platforms (Phase 4): days remaining from
    // the stored expiry; the warning state is ≤2 days for tokens that
    // cannot auto-refresh (YouTube's refresh token renews its access
    // token, so it reports 'refreshable' instead of a false alarm).
    $accounts = [];
    $rows = $pdo->query("SELECT id, platform, account_name, status, token_expires_at, (refresh_token_enc IS NOT NULL AND refresh_token_enc <> '') AS has_refresh FROM social_accounts WHERE status <> 'disconnected' ORDER BY platform ASC, created_at ASC")
        ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $exp = !empty($r['token_expires_at']) ? strtotime((string)$r['token_expires_at'] . ' UTC') : false;
        $health = 'unknown';
        $days = null;
        $warning = false;
        if ($exp !== false) {
            $days = (int)floor(($exp - time()) / 86400);
            $warning = $days <= 2 && empty($r['has_refresh']);
            $health = $exp <= time() ? (!empty($r['has_refresh']) ? 'refreshable' : 'expired') : ($warning ? 'expiring' : 'ok');
        }
        $accounts[] = [
            'id' => (string)$r['id'],
            'platform' => (string)$r['platform'],
            'accountName' => $r['account_name'],
            'status' => (string)$r['status'],
            'tokenExpiresAt' => $r['token_expires_at'],
            'tokenHealth' => $health,
            'tokenDaysLeft' => $days,
            'tokenWarning' => $warning,
        ];
    }

    $storage = function_exists('socialStorageStatus') ? socialStorageStatus() : null;
    return [
        // Phase 4: ONE cap system — facebook lives in dailyCaps like
        // the others (the fb_daily_cap_test row is deleted).
        'dailyCaps' => [
            'facebook' => [
                'cap' => $settings['dailyCaps']['facebook'],
                'usedToday' => socialPublishedTodayCount($pdo, 'facebook', time()),
            ],
            'instagram' => [
                'cap' => $settings['dailyCaps']['instagram'],
                'usedToday' => socialPublishedTodayCount($pdo, 'instagram', time()),
            ],
            'youtube' => [
                'cap' => $settings['dailyCaps']['youtube'],
                'usedToday' => socialPublishedTodayCount($pdo, 'youtube', time()),
                'quotaNote' => 'The YouTube Data API quota currently allows about 6 uploads/day — this cap cannot exceed what the quota grants until the pending quota extension is approved.',
            ],
        ],
        'paused' => $settings['paused'],
        'slots' => $settings['slots'],
        'firstCommentMode' => $settings['firstCommentMode'],
        'aiLabel' => $settings['aiLabel'],
        'retry' => $settings['retry'],
        'storage' => [
            'budgetGiB' => $settings['storage']['budgetGiB'],
            'purgeHours' => $settings['storage']['purgeHours'],
            'usedBytes' => $storage['mediaDirBytes'] ?? null,
            'budgetBytes' => $storage['mediaBudgetBytes'] ?? null,
            'usedPct' => $storage['mediaBudgetUsedPct'] ?? null,
            // Phase 4: watchdog state is panel-visible with its
            // evaluation timestamp, so staleness is itself visible.
            'watchdogTier' => $storage['storageTier'] ?? 'unknown',
            'watchdogEvaluatedAt' => $storage['watchdogEvaluatedAt'] ?? null,
            'watchdogWarning' => $storage['storageWarning'] ?? null,
            'purgeDryRun' => $storage['purgeDryRun'] ?? null,
            'purgeDryRunWarning' => $storage['purgeDryRunWarning'] ?? null,
        ],
        'tokenExpiry' => $storage['tokenExpiry'] ?? [],
        'accounts' => $accounts,
    ];
}

function socialSettingsGet(): void
{
    json(['ok' => true, 'settings' => socialSettingsPayload()]);
}

function socialSettingsUpdate(): void
{
    $admin = requireAdminUser();
    $body = requestJson();
    $settings = socialSchedulerSettings();
    $released = [];

    // Phase 4: ONE cap system — all three platforms are edited
    // through dailyCaps (facebook included; the fb_daily_cap_test row
    // and its test window are gone). A legacy fbCap patch is accepted
    // and folded into dailyCaps.facebook so an old panel build cannot
    // resurrect the deleted test cap.
    if (isset($body['fbCap']) && is_array($body['fbCap']) && array_key_exists('cap', $body['fbCap'])) {
        $body['dailyCaps']['facebook'] = $body['fbCap']['cap'];
    }
    if (isset($body['dailyCaps']) && is_array($body['dailyCaps'])) {
        foreach (['facebook', 'instagram', 'youtube'] as $p) {
            if (array_key_exists($p, $body['dailyCaps'])) {
                $v = $body['dailyCaps'][$p];
                $settings['dailyCaps'][$p] = ($v === null || $v === '') ? null : max(0, min(100, (int)$v));
            }
        }
    }
    if (isset($body['paused']) && is_array($body['paused'])) {
        foreach (['facebook', 'instagram', 'youtube'] as $p) {
            if (array_key_exists($p, $body['paused'])) $settings['paused'][$p] = !empty($body['paused'][$p]);
        }
    }
    if (isset($body['slots']) && is_array($body['slots'])) {
        $settings['slots'] = $body['slots']; // validated/sorted by the save merge
    }
    if (isset($body['firstCommentMode']) && in_array($body['firstCommentMode'], ['stored', 'hook', 'off'], true)) {
        $settings['firstCommentMode'] = (string)$body['firstCommentMode'];
    }
    if (isset($body['aiLabel']) && is_array($body['aiLabel'])) {
        foreach (['facebook', 'instagram', 'youtube'] as $p) {
            if (array_key_exists($p, $body['aiLabel'])) $settings['aiLabel'][$p] = !empty($body['aiLabel'][$p]);
        }
    }
    if (isset($body['retry']) && is_array($body['retry'])) {
        if (isset($body['retry']['maxAttempts'])) $settings['retry']['maxAttempts'] = (int)$body['retry']['maxAttempts'];
        if (isset($body['retry']['backoffMinutes'])) $settings['retry']['backoffMinutes'] = (int)$body['retry']['backoffMinutes'];
    }
    if (isset($body['storage']) && is_array($body['storage'])) {
        if (array_key_exists('budgetGiB', $body['storage'])) {
            $settings['storage']['budgetGiB'] = $body['storage']['budgetGiB'] === null ? null : (float)$body['storage']['budgetGiB'];
        }
        if (isset($body['storage']['purgeHours'])) $settings['storage']['purgeHours'] = (float)$body['storage']['purgeHours'];
    }
    socialSchedulerSettingsSave($settings);
    foreach (['facebook', 'instagram', 'youtube'] as $p) {
        if (isset($body['dailyCaps']) && is_array($body['dailyCaps']) && array_key_exists($p, $body['dailyCaps'])) {
            $released[$p] = socialReleaseCapDeferredTargets($p);
        }
    }
    // A raised cap also frees targets HELD at ingest (Phase 4).
    if (isset($body['dailyCaps']) && is_array($body['dailyCaps'])) {
        try {
            foreach (socialReleaseHeldTargets() as $p => $n) {
                if ($n > 0) $released['held_' . $p] = $n;
            }
        } catch (Throwable $e) {
            error_log('[social] held release on settings save failed: ' . substr($e->getMessage(), 0, 120));
        }
    }
    auditLog('social.settings.updated', 'social_state', SOCIAL_SETTINGS_KEY, ['by' => (string)($admin['uid'] ?? ''), 'released' => $released]);
    json(['ok' => true, 'settings' => socialSettingsPayload(), 'released' => $released]);
}

/**
 * Recent scheduler activity for the Settings panel: the last 30
 * target events (publishes, cap defers, pauses, failures, retries)
 * with plain-language reasons, newest first.
 */
function socialActivityList(): void
{
    $rows = db()->query(
        "SELECT t.platform, t.status, t.error, t.published_at, t.updated_at, t.retry_attempts, t.platform_url, p.caption
           FROM social_post_targets t
           JOIN social_posts p ON p.id = t.post_id
          WHERE t.published_at IS NOT NULL OR t.error IS NOT NULL OR t.status IN ('failed','dead')
          ORDER BY COALESCE(t.published_at, t.updated_at) DESC
          LIMIT 30"
    )->fetchAll(PDO::FETCH_ASSOC);
    $events = [];
    foreach ($rows as $r) {
        $error = trim((string)($r['error'] ?? ''));
        if ((string)$r['status'] === 'published') {
            $type = 'published';
            $reason = $error !== '' ? 'Published. Note: ' . $error : 'Published.';
        } elseif (str_contains($error, 'daily cap reached') || str_contains($error, 'paused')) {
            $type = 'deferred';
            $reason = $error;
        } elseif ((string)$r['status'] === 'dead') {
            $type = 'dead';
            $reason = $error !== '' ? $error : 'Failed permanently after all retries.';
        } elseif ((string)$r['status'] === 'failed') {
            $type = 'failed';
            $reason = $error !== '' ? $error : 'Publish failed.';
        } elseif ((int)($r['retry_attempts'] ?? 0) > 0) {
            $type = 'retry';
            $reason = $error !== '' ? $error : 'Waiting to retry.';
        } else {
            $type = 'note';
            $reason = $error;
        }
        $events[] = [
            'platform' => (string)$r['platform'],
            'type' => $type,
            'reason' => $reason,
            'at' => $r['published_at'] ?? $r['updated_at'],
            'url' => $r['platform_url'],
            'caption' => mb_substr((string)($r['caption'] ?? ''), 0, 90),
        ];
    }
    json(['ok' => true, 'events' => $events]);
}

// ── Reel ingest (Muse-side generator -> queue) ──────────────────────────
// POST /api/social-ingest with header X-Ingest-Key: <SOCIAL_INGEST_KEY>.
// Body: multipart with 'video' file OR mediaRef=<basename of a file
// already in the social media dir>, plus caption, optional
// captionOverrides (JSON string), optional scheduledAt (ISO; default =
// next free autopilot slot), optional 'thumbnail' image file (JPEG/PNG,
// ≤2 MB) stored as the post's custom YouTube thumbnail, optional
// 'firstComment' text stored on the post and posted verbatim by the
// publisher as the automatic first comment on Facebook/Instagram
// (falls back to the caption's hook question when absent). Creates
// source='autopilot_reel' post with
// targets for every connected, healthy account on FB/IG/YouTube subject
// to the autopilot platform enables + daily caps. The kill switch applies:
// when autopilot is OFF the ingest refuses, so stopping autopilot stops
// the reel feed too.

function routeSocialIngest(): void
{
    $expected = socialConfig()['ingestKey'];
    $provided = (string)($_SERVER['HTTP_X_INGEST_KEY'] ?? '');
    if ($expected === '' || !hash_equals($expected, $provided)) {
        json(['error' => 'Forbidden'], 403);
    }
    if (function_exists('socialStateSet')) socialStateSet('ingest_last_attempt_at', gmdate('Y-m-d H:i:s'));
    $settings = socialAutopilotSettings();
    if (empty($settings['enabled'])) {
        if (function_exists('socialStateSet')) socialStateSet('ingest_last_result', 'rejected: autopilot OFF');
        json(['error' => 'Autopilot is OFF — ingest is paused by the kill switch.'], 409);
    }
    // Storage watchdog (≥85% of account quota): new renders/ingest pause
    // until space frees up; publishing of queued posts continues.
    if (function_exists('socialStorageIngestBlocked') && socialStorageIngestBlocked()) {
        if (function_exists('socialStateSet')) socialStateSet('ingest_last_result', 'rejected: storage watchdog >=85%');
        json(['error' => 'Storage watchdog: account disk usage is at or over 85% of quota — new reel ingest is paused until space frees up. Publishing continues.'], 503);
    }

    $caption = trim((string)($_POST['caption'] ?? ''));
    if ($caption === '') json(['error' => 'caption is required'], 400);
    // Platform-restricted ingest (e.g. platforms=youtube for the daily
    // top-6 YouTube repost): targets are created ONLY for the listed
    // platforms. allowDuplicate=1 is honoured only together with a
    // platform restriction — a repost to a platform the video has never
    // been on is not a duplicate on THAT platform, even though the same
    // caption already ran on Facebook/Instagram.
    $onlyPlatforms = null;
    if (!empty($_POST['platforms'])) {
        $onlyPlatforms = array_values(array_intersect(
            ['facebook', 'instagram', 'youtube'],
            array_map('trim', explode(',', strtolower((string)$_POST['platforms'])))
        ));
        if ($onlyPlatforms === []) json(['error' => 'platforms lists no known platform'], 400);
    }
    $allowDuplicate = $onlyPlatforms !== null && !empty($_POST['allowDuplicate']);
    if (!$allowDuplicate && socialCaptionExists($caption)) { if (function_exists('socialStateSet')) socialStateSet('ingest_last_result', 'rejected: duplicate caption'); json(['error' => 'duplicate caption — this exact caption was already queued or posted'], 409); }

    // Validate scheduledAt BEFORE any file is stored (Phase 4:
    // ingest is transactional in effect — see below).
    $scheduledAt = trim((string)($_POST['scheduledAt'] ?? ''));
    $explicitSlot = null;
    if ($scheduledAt !== '') {
        $ts = strtotime($scheduledAt);
        if ($ts === false) json(['error' => 'scheduledAt is not a valid date/time'], 400);
        $explicitSlot = gmdate('Y-m-d H:i:s', $ts);
    }

    // ── Transactional ingest (Phase 4, 2026-12-17) ──────────────────
    // The file is written to a TEMP name first and only promoted to
    // its final name when the post row exists. Every failure path
    // after the store (no eligible platform, thumbnail rejected, DB
    // insert failed) deletes the temp file — the old flow stored the
    // file first and returned 422/500 with the file left behind,
    // orphaned forever and invisible to purge (critic §4.3). A
    // shutdown guard covers the je()/json() exits, which are `never`
    // returns that no try/catch can intercept.
    $freshFiles = [];
    $ingestCommitted = false;
    register_shutdown_function(static function () use (&$freshFiles, &$ingestCommitted): void {
        if ($ingestCommitted) return;
        foreach ($freshFiles as $rel) {
            $abs = photoBaseDir() . '/' . $rel;
            if (is_file($abs)) @unlink($abs);
        }
    });
    $promote = static function (string $tmpRel) use (&$freshFiles): ?string {
        // 'social/<uuid>.tmp.<ext>' -> 'social/<uuid>.<ext>'
        $final = (string)preg_replace('/\.tmp(\.[^.]+)$/', '$1', $tmpRel);
        if (!@rename(photoBaseDir() . '/' . $tmpRel, photoBaseDir() . '/' . $final)) return null;
        $freshFiles = array_values(array_diff($freshFiles, [$tmpRel]));
        $freshFiles[] = $final;
        return $final;
    };

    // Video: fresh multipart upload, or a reference to an uploaded file.
    $mediaPath = null;
    $mediaIsTemp = false;
    if (!empty($_FILES['video']) && is_array($_FILES['video'])) {
        [$mediaPath] = socialStoreUpload($_FILES['video'], 'video', true);
        $mediaIsTemp = true;
        $freshFiles[] = $mediaPath;
    } elseif (!empty($_POST['mediaRef'])) {
        $base = basename((string)$_POST['mediaRef']);
        $refAbs = photoBaseDir() . '/social/' . $base;
        if (!is_file($refAbs)) json(['error' => 'mediaRef file not found in the social media dir'], 400);
        // Phase 4: the mediaRef path gets the SAME budget check as
        // the main upload path (it had none): 507 before anything is
        // queued, and no new reference is created against the cap.
        if (function_exists('socialMediaBudgetExceeded') && socialMediaBudgetExceeded((int)@filesize($refAbs))) {
            json(['error' => socialMediaBudgetError()], 507);
        }
        $mediaPath = 'social/' . $base;
    } else {
        json(['error' => 'a video file (multipart field "video") or mediaRef is required'], 400);
    }

    // Optional custom thumbnail (JPEG/PNG ≤2 MB). An absent field — or a
    // form that sent the field with no file chosen — simply means the
    // platforms auto-generate the thumbnail, as before. A thumbnail
    // failure exits via je() and the shutdown guard removes the video.
    $thumbnailPath = null;
    if (!empty($_FILES['thumbnail']) && is_array($_FILES['thumbnail'])
        && (int)($_FILES['thumbnail']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $thumbnailPath = socialStoreThumbnail($_FILES['thumbnail']);
        $freshFiles[] = $thumbnailPath;
    }

    if ($explicitSlot !== null) {
        $slot = $explicitSlot;
    } else {
        // Slot ladder follows the platforms this post will target: a
        // platform-restricted ingest uses its own list; a fresh ingest
        // targets Facebook/Instagram only (YouTube is reserved for the
        // top-6 rule below), so YouTube-only posts never eat its hours.
        $slot = socialNextAutopilotSlot($onlyPlatforms ?? ['facebook', 'instagram']);
    }

    // Optional per-post first comment (the story loop's contrarian
    // comment). Stored verbatim (trimmed, capped) and posted by the
    // publisher as the automatic first comment on FB/IG.
    $firstComment = trim((string)($_POST['firstComment'] ?? ''));
    if (mb_strlen($firstComment) > 500) $firstComment = mb_substr($firstComment, 0, 500);
    if ($firstComment === '') $firstComment = null;

    $overrides = null;
    if (!empty($_POST['captionOverrides'])) {
        $decoded = json_decode((string)$_POST['captionOverrides'], true);
        if (is_array($decoded) && $decoded !== []) {
            $overrides = (string)json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    $targets = [];
    $held = [];
    $skipped = [];
    foreach (['facebook', 'instagram', 'youtube'] as $platform) {
        if ($onlyPlatforms !== null && !in_array($platform, $onlyPlatforms, true)) {
            $skipped[$platform] = 'not requested for this ingest';
            continue;
        }
        $cfg = $settings['platforms'][$platform];
        if (empty($cfg['enabled'])) { $skipped[$platform] = 'platform disabled in autopilot settings'; continue; }
        if ($platform === 'youtube' && $onlyPlatforms === null) {
            // YOUTUBE TOP-6 RULE (Syed's order, 2026-11-27): YouTube's ~6
            // uploads/day (Google API quota: 10,000 units/day ÷ 1,600 per
            // upload) are reserved for PROVEN videos — the top 6 most
            // viewed Instagram videos of the previous day, uploaded by
            // the daily top-6 job at spread hours (00/04/08/12/16/20 ET)
            // through platform-restricted repost ingests. Fresh story
            // ingests therefore never create a YouTube target; they skip
            // cleanly here instead of burning quota on unproven videos.
            $skipped[$platform] = 'youtube reserved for the daily top-6 instagram repost';
            continue;
        }
        $stmt = db()->prepare("SELECT * FROM social_accounts WHERE platform = ? AND status = 'connected' ORDER BY created_at ASC LIMIT 1");
        $stmt->execute([$platform]);
        $acc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$acc) { $skipped[$platform] = 'no connected healthy account'; continue; }
        // Phase 4 — the ONE cap system at ingest: the Settings-panel
        // daily cap for this platform (NY day, published count). At
        // cap the platform gets a target row in the 'held' state —
        // queued for the next window, visible in the response and
        // the admin queue — instead of silently getting NO row.
        $cap = function_exists('socialPlatformDailyCap') ? socialPlatformDailyCap($platform) : null;
        if ($cap !== null && socialPublishedTodayCount(db(), $platform, time()) >= $cap) {
            $held[$platform] = $acc;
            continue;
        }
        $targets[$platform] = $acc;
    }
    if (!$targets && !$held) { if (function_exists('socialStateSet')) socialStateSet('ingest_last_result', 'rejected: no eligible platforms ' . json_encode($skipped)); json(['error' => 'no eligible target platforms', 'skipped' => $skipped], 422); }

    $postId = uuid();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare(
            "INSERT INTO social_posts (id, caption, caption_overrides, first_comment, media_path, media_type, media_url, thumbnail_path, scheduled_at, status, source, caption_hash, created_by)
             VALUES (?, ?, ?, ?, ?, 'video', NULL, ?, ?, 'scheduled', 'autopilot_reel', ?, NULL)"
        // caption_hash carries a UNIQUE key: a platform-restricted repost
        // (allowDuplicate) stores NULL so the same caption can exist once
        // per platform family without tripping the key.
        )->execute([$postId, $caption, $overrides, $firstComment, $mediaPath, $thumbnailPath, $slot, $allowDuplicate ? null : socialCaptionHash($caption)]);
        $ins = $pdo->prepare("INSERT INTO social_post_targets (id, post_id, social_account_id, platform, status) VALUES (?, ?, ?, ?, 'pending')");
        foreach ($targets as $platform => $acc) $ins->execute([uuid(), $postId, $acc['id'], $platform]);
        $insHeld = $pdo->prepare("INSERT INTO social_post_targets (id, post_id, social_account_id, platform, status, error) VALUES (?, ?, ?, ?, 'held', ?)");
        foreach ($held as $platform => $acc) {
            $insHeld->execute([uuid(), $postId, $acc['id'], $platform, 'Held at ingest: ' . $platform . ' daily cap reached — queued for the next window.']);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // Generic message + request context only (critic §1.10): the
        // exception text goes to the log, never to the caller. The
        // shutdown guard deletes the stored file(s).
        error_log('[social-ingest] insert failed req=' . requestId() . ': ' . substr($e->getMessage(), 0, 200));
        json(['error' => 'ingest insert failed — nothing was saved', 'requestId' => requestId()], 500);
    }
    // The post row exists: promote the temp file to its final name
    // and repoint the row. A failed promotion deletes the row again
    // rather than leaving a post pointing at a temp/missing file.
    if ($mediaIsTemp) {
        $final = $promote($mediaPath);
        if ($final === null) {
            $pdo->prepare('DELETE FROM social_post_targets WHERE post_id = ?')->execute([$postId]);
            $pdo->prepare('DELETE FROM social_posts WHERE id = ?')->execute([$postId]);
            json(['error' => 'ingest could not finalise the media file — nothing was saved'], 500);
        }
        if ($final !== $mediaPath) {
            $pdo->prepare('UPDATE social_posts SET media_path = ? WHERE id = ?')->execute([$final, $postId]);
            $mediaPath = $final;
        }
    }
    $ingestCommitted = true;
    if (function_exists('socialStateSet')) socialStateSet('ingest_last_result', 'accepted: slot ' . $slot . ($held ? ' held: ' . implode(',', array_keys($held)) : ''));
    json(['ok' => true, 'post' => socialLoadPost($postId), 'skipped' => $skipped, 'held' => array_keys($held)], 201);
}

// ── Failure aggregation + chunked retry-all (2026-12-14) ────────────────
// The dead-target list above is LIMIT-capped, so "42 dead" could really
// be 400 and nobody could tell whether it was one root cause or forty.
// This summary aggregates EVERY failed/dead target by
// platform × status × normalised error with a real COUNT(*), so the
// operator sees the true size and shape of the failure pile.

/** Normalise an error string for grouping: ids/numbers/URLs stripped. */
function socialNormaliseError(?string $error): string
{
    $e = strtolower(trim((string)$error));
    if ($e === '') return '(no error recorded)';
    $e = (string)preg_replace('#https?://\S+#', '<url>', $e);
    $e = (string)preg_replace('/\b[0-9a-f]{16,}\b/', '<id>', $e);
    $e = (string)preg_replace('/\b\d{6,}\b/', '<id>', $e);
    $e = (string)preg_replace('/\d+/', '#', $e);
    $e = trim((string)preg_replace('/\s+/', ' ', $e));
    return mb_substr($e, 0, 160);
}

function socialFailureSummary(): array
{
    $groups = [];
    $total = 0;
    try {
        $rows = db()->query(
            "SELECT platform, status, error, COUNT(*) AS n
               FROM social_post_targets
              WHERE status IN ('failed', 'dead')
              GROUP BY platform, status, error"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $key = (string)$r['platform'] . '|' . (string)$r['status'] . '|' . socialNormaliseError($r['error'] ?? null);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'platform' => (string)$r['platform'],
                    'status' => (string)$r['status'],
                    'error' => socialNormaliseError($r['error'] ?? null),
                    'count' => 0,
                ];
            }
            $groups[$key]['count'] += (int)$r['n'];
            $total += (int)$r['n'];
        }
    } catch (Throwable $e) {
        error_log('[social] failure summary failed: ' . substr($e->getMessage(), 0, 120));
    }
    $groups = array_values($groups);
    usort($groups, static fn($a, $b) => $b['count'] <=> $a['count']);
    return ['total' => $total, 'groups' => array_slice($groups, 0, 30)];
}

/**
 * Classify a target error into a triage class (Phase 4). Pure.
 * The 'media-url' class is the old "publicly reachable url" pile:
 * its root cause was socialMediaPublicUrl() building a URL for a
 * file that was not on disk (see SocialPublisher.php) — fixed there;
 * items in this class whose file is STILL missing need re-ingest,
 * not a blind requeue, which is why the triage payload carries
 * fileOnDisk per item.
 */
function socialClassifyTargetError(?string $error): string
{
    $e = strtolower((string)$error);
    if ($e === '') return 'unknown';
    if (str_contains($e, 'publicly reachable') || str_contains($e, 'media file is missing') || str_contains($e, 'could not be downloaded') || str_contains($e, 'media could not be fetched')) return 'media-url';
    if (str_contains($e, 'token') || str_contains($e, 'oauth') || str_contains($e, '190') || str_contains($e, 'session has expired')) return 'token';
    if (str_contains($e, 'permission') || str_contains($e, 'not authorized')) return 'permission';
    if (str_contains($e, 'quota') || str_contains($e, 'rate') || str_contains($e, 'too many')) return 'quota-rate';
    if (str_contains($e, 'processing') || str_contains($e, 'still processing')) return 'processing';
    if (str_contains($e, 'network') || str_contains($e, 'timed out') || str_contains($e, 'timeout')) return 'network';
    return 'other';
}

/**
 * Dead-queue triage (Phase 4): EVERY dead target grouped by platform
 * × error class, with the items in each group and — for the
 * media-url class — whether the post's file is still on disk, so the
 * admin can tell "fix the file, then retry" from "safe to retry".
 * No requeue happens here; this is a reading surface.
 */
function socialDeadTriage(): array
{
    $groups = [];
    try {
        $rows = db()->query(
            "SELECT t.id, t.post_id, t.platform, t.error, t.retry_attempts, p.caption, p.media_path, p.scheduled_at
               FROM social_post_targets t JOIN social_posts p ON p.id = t.post_id
              WHERE t.status = 'dead' ORDER BY p.scheduled_at ASC LIMIT 500"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $class = socialClassifyTargetError($r['error'] ?? null);
            $key = (string)$r['platform'] . '|' . $class;
            $groups[$key] ??= ['platform' => (string)$r['platform'], 'errorClass' => $class, 'count' => 0, 'items' => []];
            $groups[$key]['count']++;
            if (count($groups[$key]['items']) < 50) {
                $groups[$key]['items'][] = [
                    'targetId' => (string)$r['id'],
                    'postId' => (string)$r['post_id'],
                    'caption' => mb_substr((string)$r['caption'], 0, 140),
                    'error' => $r['error'],
                    'retryAttempts' => (int)$r['retry_attempts'],
                    'scheduledAt' => $r['scheduled_at'],
                    'fileOnDisk' => !empty($r['media_path']) ? (function_exists('socialMediaFile') && socialMediaFile((string)$r['media_path']) !== null) : null,
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('[social] dead triage failed: ' . substr($e->getMessage(), 0, 120));
    }
    $groups = array_values($groups);
    usort($groups, static fn($a, $b) => $b['count'] <=> $a['count']);
    return $groups;
}

/**
 * Queue dedupe TOOLING (Phase 4): surface live queued posts whose
 * title (caption first line) or media file duplicates another live
 * queued post — the same video queued twice. Detection only: the
 * actual dedupe (cancelling the later copy) runs post-deploy as an
 * explicit admin action, never automatically.
 */
function socialQueueDuplicates(): array
{
    $dups = [];
    try {
        $rows = db()->query(
            "SELECT id, caption, media_path, scheduled_at, status FROM social_posts
              WHERE status IN ('scheduled', 'publishing', 'partial') AND media_type = 'video'
              ORDER BY COALESCE(scheduled_at, created_at) ASC LIMIT 300"
        )->fetchAll(PDO::FETCH_ASSOC);
        $byTitle = [];
        $byMedia = [];
        foreach ($rows as $r) {
            $title = socialNormaliseError(mb_strtolower(trim(explode("\n", (string)$r['caption'])[0] ?? '')));
            if ($title !== '' && $title !== '(no error recorded)') $byTitle[$title][] = $r;
            if (!empty($r['media_path'])) $byMedia[basename((string)$r['media_path'])][] = $r;
        }
        $seen = [];
        foreach (['title' => $byTitle, 'media' => $byMedia] as $kind => $map) {
            foreach ($map as $key => $items) {
                if (count($items) < 2) continue;
                $ids = array_map(static fn($r) => (string)$r['id'], $items);
                $sig = $kind . ':' . implode(',', $ids);
                if (isset($seen[$sig])) continue;
                $seen[$sig] = true;
                $dups[] = [
                    'matchBy' => $kind,
                    'key' => mb_substr((string)$key, 0, 140),
                    'posts' => array_map(static fn($r) => [
                        'postId' => (string)$r['id'],
                        'caption' => mb_substr((string)$r['caption'], 0, 140),
                        'scheduledAt' => $r['scheduled_at'],
                        'status' => (string)$r['status'],
                    ], $items),
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('[social] queue dedupe scan failed: ' . substr($e->getMessage(), 0, 120));
    }
    return $dups;
}

// ── Orphan media endpoints (Phase 4) ────────────────────────────────────

function socialOrphansList(): void
{
    requireAdminUser();
    json(['ok' => true] + (function_exists('socialOrphanMediaList') ? socialOrphanMediaList() : ['orphans' => [], 'count' => 0, 'totalBytes' => 0]));
}

function socialOrphansDelete(): void
{
    $admin = requireAdminUser();
    $body = requestJson();
    $files = is_array($body['files'] ?? null) ? array_values(array_map('strval', $body['files'])) : [];
    if ($files === []) je('No files selected.', 400);
    if (count($files) > 500) je('Too many files in one delete — run it in chunks.', 400);
    $out = socialOrphanMediaDelete($files);
    auditLog('social.orphans.deleted', 'social_media', '', ['by' => (string)($admin['uid'] ?? ''), 'deleted' => $out['deleted'], 'bytesFreed' => $out['bytesFreed']]);
    json(['ok' => true] + $out);
}

/**
 * POST /api/admin/social/posts/retry-failed { platform?, chunk? }
 * Resets failed/dead targets to pending in one bounded chunk (default
 * 50, max 200) for the publish cron/watchdog to pick up — it does NOT
 * publish inline, so a huge backlog cannot blow the request wall.
 * platform_post_id is preserved (Instagram resumable container), the
 * same invariant as the per-target retry. Returns how many were reset
 * and how many remain, so the UI can offer "retry next chunk".
 */
function socialRetryAllFailed(): void
{
    requireAdminUser();
    $body = requestJson();
    $platform = trim((string)($body['platform'] ?? ''));
    if ($platform !== '' && !in_array($platform, ['facebook', 'instagram', 'youtube'], true)) {
        je('Unknown platform.', 400);
    }
    $chunk = max(1, min(200, (int)($body['chunk'] ?? 50)));
    $where = "status IN ('failed', 'dead')" . ($platform !== '' ? ' AND platform = ?' : '');
    $whereT = "t.status IN ('failed', 'dead')" . ($platform !== '' ? ' AND t.platform = ?' : '');
    $params = $platform !== '' ? [$platform] : [];

    // VIDEOS ONLY (2026-12-15): never revive image/text targets.
    $stmt = db()->prepare("SELECT t.id, t.post_id FROM social_post_targets t JOIN social_accounts a ON a.id = t.social_account_id JOIN social_posts p ON p.id = t.post_id WHERE {$whereT} AND a.status <> 'disconnected' AND p.media_type = 'video' ORDER BY t.updated_at ASC LIMIT {$chunk}");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $reset = 0;
    $postIds = [];
    if ($rows) {
        $ids = array_map(static fn($r) => (string)$r['id'], $rows);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        // Guarded by status again: a target that published between the
        // SELECT and here is never reset (no double-post).
        $upd = db()->prepare(
            "UPDATE social_post_targets
                SET status = 'pending', error = NULL, retry_attempts = 0,
                    next_retry_at = NULL, updated_at = UTC_TIMESTAMP()
              WHERE id IN ({$ph}) AND status IN ('failed', 'dead')"
        );
        $upd->execute($ids);
        $reset = $upd->rowCount();
        foreach ($rows as $r) $postIds[(string)$r['post_id']] = true;
        foreach (array_keys($postIds) as $postId) {
            // Pull the post due NOW and into a selectable aggregate, or
            // reset targets sit invisible to the main publisher flow.
            db()->prepare("UPDATE social_posts SET scheduled_at = LEAST(COALESCE(scheduled_at, UTC_TIMESTAMP()), UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = ?")->execute([$postId]);
            if (function_exists('socialRecalcPostStatus')) {
                socialRecalcPostStatus($postId);
            }
        }
    }
    $remaining = 0;
    try {
        $stmt = db()->prepare("SELECT COUNT(*) AS n FROM social_post_targets WHERE {$where}");
        $stmt->execute($params);
        $remaining = (int)($stmt->fetch()['n'] ?? 0);
    } catch (Throwable) { /* advisory */ }
    auditLog('social.retry_all_failed', 'social_post', '', [
        'platform' => $platform === '' ? null : $platform,
        'reset' => $reset,
        'remaining' => $remaining,
    ]);
    json(['ok' => true, 'reset' => $reset, 'remaining' => $remaining]);
}

/**
 * POST /api/admin/social/run-publisher — drain due posts + watchdog
 * inline, budgeted to ~55s. The GitHub schedule that normally triggers
 * the publish cron fires sporadically (observed 5+ hour gaps), so the
 * panel needs its own recovery button instead of a stale heartbeat
 * with no remedy. Atomic target claims make overlap with the cron safe.
 */
function socialRunPublisherNow(): void
{
    requireAdminUser();
    $runStartedAt = gmdate('Y-m-d H:i:s');
    // Phase 4: a manual run also releases held targets and refreshes
    // the storage watchdog if its evaluation is stale — the same work
    // the publish cron now does, so the panel button is a full
    // recovery path, not just a publish drain.
    try { if (function_exists('socialReleaseHeldTargets')) socialReleaseHeldTargets(); } catch (Throwable $e) {
        error_log('[social] run-publisher held release failed: ' . substr($e->getMessage(), 0, 120));
    }
    try {
        if (function_exists('socialStorageWatchdogRead') && function_exists('socialStorageWatchdogEvaluate')) {
            $wdState = socialStorageWatchdogRead();
            $wdTs = !empty($wdState['evaluatedAt']) ? strtotime((string)$wdState['evaluatedAt']) : false;
            if ($wdTs === false || time() - $wdTs >= 3300) socialStorageWatchdogEvaluate();
        }
    } catch (Throwable $e) {
        error_log('[social] run-publisher storage watchdog failed: ' . substr($e->getMessage(), 0, 120));
    }
    $deadline = time() + 55;
    $due = db()->query(
        "SELECT id FROM social_posts
          WHERE scheduled_at IS NOT NULL AND scheduled_at <= UTC_TIMESTAMP()
            AND (status IN ('scheduled', 'partial')
                 OR (status = 'publishing' AND updated_at <= UTC_TIMESTAMP() - INTERVAL 20 MINUTE))
            AND EXISTS (SELECT 1 FROM social_post_targets t
                         WHERE t.post_id = social_posts.id
                           AND (t.status IN ('pending', 'failed')
                                OR (t.status = 'publishing' AND t.updated_at <= UTC_TIMESTAMP() - INTERVAL 20 MINUTE))
                           AND (t.next_retry_at IS NULL OR t.next_retry_at <= UTC_TIMESTAMP()))
          ORDER BY scheduled_at ASC LIMIT 5"
    )->fetchAll(PDO::FETCH_ASSOC);
    $processed = 0;
    foreach ($due as $row) {
        if ($processed > 0 && time() >= $deadline) break;
        socialPublishPost((string)$row['id'], false, $deadline);
        $processed++;
    }
    $watchdog = ['retried' => 0];
    try { $watchdog = socialWatchdogSweep($deadline); } catch (Throwable $e) {
        error_log('[social] run-publisher watchdog failed: ' . substr($e->getMessage(), 0, 120));
    }
    $processed += (int)($watchdog['retried'] ?? 0);
    // Phase 0.4 (2026-12-17): same heartbeat truth as the cron — ok
    // only when this run attempted targets and none failed; a run
    // that attempted nothing records reason=queue_empty.
    $tally = function_exists('socialRunTally')
        ? socialRunTally($runStartedAt)
        : ['attempted' => $processed, 'succeeded' => $processed, 'failed' => 0];
    $hbOk = $tally['attempted'] > 0 && $tally['failed'] === 0;
    $hbReason = $tally['attempted'] === 0 ? 'queue_empty' : ($tally['failed'] > 0 ? 'target_failures' : null);
    if (function_exists('socialRecordHeartbeat')) {
        socialRecordHeartbeat($processed, $hbOk, 'admin', [
            'attempted' => $tally['attempted'],
            'succeeded' => $tally['succeeded'],
            'failed' => $tally['failed'],
            'reason' => $hbReason,
        ]);
    }
    auditLog('social.run_publisher', 'social_post', '', ['processed' => $processed, 'attempted' => $tally['attempted'], 'succeeded' => $tally['succeeded'], 'failed' => $tally['failed']]);
    json(['ok' => true, 'processed' => $processed, 'attempted' => $tally['attempted'], 'succeeded' => $tally['succeeded'], 'failed' => $tally['failed'], 'watchdog' => $watchdog]);
}
