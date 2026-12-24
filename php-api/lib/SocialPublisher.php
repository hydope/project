<?php
// Social Publisher (Phase 1, 2026-11-21) — publishes NATIVELY to the
// platforms via their official APIs. The admin portal is only the control
// panel; nothing here posts anything on shiarishta.com itself.
//
//   Facebook Page : Graph API feed / photos / videos / video_reels
//   Instagram     : Graph API media containers (image + REELS) + publish
//   YouTube       : Data API v3 resumable videos.insert, with
//                   status.publishAt for native scheduling when the
//                   post's scheduled time is still in the future
//
// Tokens come from social_accounts (encAtRest ciphertext). YouTube access
// tokens are refreshed from the stored refresh_token when expired.
// Every call goes through socialHttp() (curl, timeouts) and every failure
// is returned as a structured ['ok'=>false,'error'=>...] — never thrown
// into the caller, so one bad target cannot strand the others.
declare(strict_types=1);

// ── HTTP ────────────────────────────────────────────────────────────────

/** @return array{status:int,json:?array,raw:string,error:?string} */
function socialHttp(string $method, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    $headers = $opts['headers'] ?? [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => !empty($opts['wantHeaders']),
        CURLOPT_TIMEOUT => (int)($opts['timeout'] ?? 60),
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    if (array_key_exists('body', $opts)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['body']);
    }
    if ($headers) curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $respHeaders = [];
    if (!empty($opts['wantHeaders']) && is_string($raw)) {
        $hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        foreach (explode("\r\n", substr($raw, 0, $hsize)) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
            }
        }
        $raw = substr($raw, $hsize);
    }
    curl_close($ch);
    if ($raw === false || $err !== '') {
        return ['status' => $status, 'json' => null, 'raw' => '', 'error' => 'Network error: ' . $err, 'headers' => $respHeaders];
    }
    $json = json_decode((string)$raw, true);
    return ['status' => $status, 'json' => is_array($json) ? $json : null, 'raw' => (string)$raw, 'error' => null, 'headers' => $respHeaders];
}

function socialGraphError(array $res, string $what): string
{
    $msg = $res['json']['error']['message'] ?? null;
    if (is_string($msg) && $msg !== '') return $what . ': ' . substr($msg, 0, 300);
    if ($res['error']) return $what . ': ' . $res['error'];
    return $what . ': HTTP ' . $res['status'];
}

// ── Media resolution ────────────────────────────────────────────────────

/** Absolute filesystem path for a stored media_path (relative to the photo root), or null. */
function socialMediaFile(?string $mediaPath): ?string
{
    if (!$mediaPath) return null;
    $rel = ltrim(str_replace('\\', '/', $mediaPath), '/');
    if (str_contains($rel, '..')) return null;
    $abs = photoBaseDir() . '/' . $rel;
    return is_file($abs) ? $abs : null;
}

/**
 * Publicly reachable URL for a post's media (Instagram requires one).
 *
 * Phase 4 root-cause fix for the dead-Instagram "publicly reachable
 * url" error class: this used to build the URL BLINDLY from the
 * stored filename (and a stored media_url won verbatim), so a post
 * whose server file was missing — purged, orphaned by a failed
 * ingest, or never promoted — handed Meta a URL that 404s, and Meta's
 * "media is not publicly reachable" error blamed the URL instead of
 * the missing file. Now the URL is only produced when the file it
 * points at actually exists on disk; otherwise null, and the
 * publisher fails the target with the honest "media file is missing"
 * class, which the admin triage can act on. A stored media_url is
 * honoured only when it is NOT one of our own /social-media/ URLs
 * (externally hosted media), or when the local file behind it exists.
 */
function socialMediaPublicUrl(array $post): ?string
{
    $stored = trim((string)($post['media_url'] ?? ''));
    if ($stored !== '' && !str_contains($stored, '/social-media/')) {
        return $stored; // genuinely external media URL
    }
    if (!empty($post['media_path'])) {
        if (socialMediaFile((string)$post['media_path']) === null) return null;
        $base = socialConfig()['apiPublicUrl'];
        return $base . '/social-media/' . rawurlencode(basename((string)$post['media_path']));
    }
    return null;
}

function socialMimeFor(string $file): string
{
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
            'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'webm' => 'video/webm'][$ext] ?? 'application/octet-stream';
}

// ── Account token handling ──────────────────────────────────────────────

function socialAccountToken(array $account): string
{
    return decAtRest($account['access_token_enc'] ?? null);
}

/** Refresh a YouTube access token if expired (or forced); persists the new token. */
function socialYouTubeAccessToken(array $account, bool $force = false): ?string
{
    $expires = !empty($account['token_expires_at']) ? strtotime((string)$account['token_expires_at'] . ' UTC') : 0;
    if (!$force && $expires && $expires > time() + 120) {
        $t = socialAccountToken($account);
        return $t !== '' ? $t : null;
    }
    $refresh = decAtRest($account['refresh_token_enc'] ?? null);
    $cfg = socialConfig();
    if ($refresh === '' || $cfg['googleClientId'] === '' || $cfg['googleClientSecret'] === '') {
        $t = socialAccountToken($account);
        return $t !== '' ? $t : null;
    }
    $res = socialHttp('POST', 'https://oauth2.googleapis.com/token', [
        'body' => http_build_query([
            'client_id' => $cfg['googleClientId'],
            'client_secret' => $cfg['googleClientSecret'],
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]),
        'headers' => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $tok = (string)($res['json']['access_token'] ?? '');
    if ($tok === '') {
        error_log('[social] youtube token refresh failed: ' . substr((string)($res['json']['error_description'] ?? $res['raw']), 0, 160));
        return null;
    }
    $exp = gmdate('Y-m-d H:i:s', time() + (int)($res['json']['expires_in'] ?? 3600));
    try {
        db()->prepare('UPDATE social_accounts SET access_token_enc = ?, token_expires_at = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([encAtRest($tok), $exp, $account['id']]);
    } catch (Throwable $e) {
        error_log('[social] youtube token persist failed: ' . substr($e->getMessage(), 0, 120));
    }
    return $tok;
}

// ── Meta: Facebook Page ─────────────────────────────────────────────────

function socialPublishFacebook(array $account, array $post, string $caption): array
{
    $pageId = (string)$account['platform_account_id'];
    $token = socialAccountToken($account);
    if ($token === '') return ['ok' => false, 'error' => 'Facebook Page token is missing — reconnect the account.'];
    $v = socialConfig()['metaGraphVersion'];
    $file = socialMediaFile($post['media_path'] ?? null);

    if (($post['media_type'] ?? '') === 'video' && $file) {
        // Reel first (vertical short-form reach); fall back to a plain
        // video post if the Reel flow is rejected.
        $reel = socialFacebookReel($pageId, $token, $post, $caption, $v);
        if ($reel['ok']) return $reel;
        $res = socialHttp('POST', "https://graph-video.facebook.com/{$v}/{$pageId}/videos", [
            'timeout' => 300,
            'body' => ['access_token' => $token, 'description' => $caption, 'source' => new CURLFile($file, socialMimeFor($file), basename($file))],
        ]);
        $id = (string)($res['json']['id'] ?? '');
        if ($id !== '') {
            // Best-effort AI label on the fallback path (Syed's order,
            // 2026-11-28; panel-gated since 2026-12-24): the /videos
            // endpoint has no disclosure flag, so set it via a post
            // edit (Graph v27+). Failure is silent by design — the
            // publish already succeeded.
            if (socialAiLabelEnabled('facebook')) {
                socialHttp('POST', "https://graph.facebook.com/{$v}/{$id}", [
                    'body' => ['access_token' => $token, 'is_ai_generated' => 'true'],
                ]);
            }
            return ['ok' => true, 'platform_post_id' => $id, 'platform_url' => 'https://www.facebook.com/watch/?v=' . $id];
        }
        return ['ok' => false, 'error' => socialGraphError($res, 'Facebook video post') . ' (Reel attempt: ' . ($reel['error'] ?? 'n/a') . ')'];
    }
    if (($post['media_type'] ?? '') === 'image' && $file) {
        $res = socialHttp('POST', "https://graph.facebook.com/{$v}/{$pageId}/photos", [
            'timeout' => 120,
            'body' => ['access_token' => $token, 'caption' => $caption, 'source' => new CURLFile($file, socialMimeFor($file), basename($file))],
        ]);
        $id = (string)($res['json']['post_id'] ?? $res['json']['id'] ?? '');
        if ($id !== '') return ['ok' => true, 'platform_post_id' => $id, 'platform_url' => 'https://www.facebook.com/' . $id];
        return ['ok' => false, 'error' => socialGraphError($res, 'Facebook photo post')];
    }
    if (in_array(($post['media_type'] ?? ''), ['video', 'image'], true)) {
        return ['ok' => false, 'error' => 'Facebook media file is missing on the server — not publishing a text-only post instead. Re-upload the media, then retry.'];
    }
    // Text / link post.
    $body = ['access_token' => $token, 'message' => $caption];
    $res = socialHttp('POST', "https://graph.facebook.com/{$v}/{$pageId}/feed", ['body' => $body]);
    $id = (string)($res['json']['id'] ?? '');
    if ($id !== '') return ['ok' => true, 'platform_post_id' => $id, 'platform_url' => 'https://www.facebook.com/' . $id];
    return ['ok' => false, 'error' => socialGraphError($res, 'Facebook feed post')];
}

/**
 * Is a failed Reel step worth a FRESH upload session? Transient means:
 * a network error, any HTTP 5xx (Meta's 503s are routine), a known
 * transient Graph error code, or a phase/session complaint — the
 * 2026-11-22 failure was "(#100) Param upload_phase must be one of
 * {START, FINISH…}", i.e. the session/phase state went bad mid-flow;
 * a brand-new session is exactly the cure. Deterministic errors (bad
 * token 190, permission 200/10, invalid file) are NOT retried — a new
 * session would fail identically and only burn time.
 */
function socialReelFailureRetryable(array $res): bool
{
    if (!empty($res['error'])) return true;               // network layer
    if ((int)($res['status'] ?? 0) >= 500) return true;    // Meta 5xx
    $code = (int)($res['json']['error']['code'] ?? 0);
    if (in_array($code, [1, 2, 4, 17, 32, 341, 613], true)) return true;
    $msg = (string)($res['json']['error']['message'] ?? '');
    foreach (['upload_phase', 'upload session', 'session', 'temporar'] as $needle) {
        if (stripos($msg, $needle) !== false) return true;
    }
    return false;
}

/**
 * ONE Facebook Reel upload session, phases done the way the Graph API
 * actually defines them:
 *   START    POST /{page}/video_reels upload_phase=start
 *            → {video_id, upload_url}
 *   TRANSFER POST the hosted file to the session's own upload_url
 *            (rupload host) with the file_url header — there is NO
 *            'transfer' upload_phase on the video_reels endpoint; the
 *            old code sent one and Meta answered "(#100) Param
 *            upload_phase must be one of {START, FINISH…}".
 *   FINISH   POST /{page}/video_reels upload_phase=finish,
 *            video_state=PUBLISHED, description=caption.
 * A session is single-use: any failure poisons it, and the caller
 * restarts with a FRESH session rather than resuming a dead one.
 */
function socialFacebookReelSession(string $pageId, string $token, string $url, string $caption, string $v): array
{
    $start = socialHttp('POST', "https://graph.facebook.com/{$v}/{$pageId}/video_reels", [
        'body' => ['access_token' => $token, 'upload_phase' => 'start'],
    ]);
    $videoId = (string)($start['json']['video_id'] ?? '');
    $uploadUrl = (string)($start['json']['upload_url'] ?? '');
    if ($videoId === '' || $uploadUrl === '') {
        return ['ok' => false, 'retryable' => socialReelFailureRetryable($start),
            'error' => socialGraphError($start, 'Facebook Reel start')];
    }
    $transfer = socialHttp('POST', $uploadUrl, [
        'headers' => ['Authorization: OAuth ' . $token, 'file_url: ' . $url],
        'timeout' => 300,
    ]);
    $transferOk = $transfer['error'] === null
        && $transfer['status'] >= 200 && $transfer['status'] < 300
        && empty($transfer['json']['error'])
        && ($transfer['json'] === null || !empty($transfer['json']['success']));
    if (!$transferOk) {
        return ['ok' => false, 'retryable' => socialReelFailureRetryable($transfer),
            'error' => socialGraphError($transfer, 'Facebook Reel transfer')];
    }
    // AI self-disclosure (Syed's order, 2026-11-28; panel-gated since
    // 2026-12-24): every scheduler video is AI-generated, so when the
    // panel's AI-label setting is on, the Reel carries Meta's "AI
    // info" label via the video_reels is_ai_generated flag.
    // Defensive: if the configured Graph version rejects the flag by
    // name, retry the SAME session's finish without it — publishing
    // must never break over a disclosure flag.
    $finishBody = ['access_token' => $token, 'upload_phase' => 'finish', 'video_id' => $videoId, 'video_state' => 'PUBLISHED', 'description' => $caption];
    if (socialAiLabelEnabled('facebook')) $finishBody['is_ai_generated'] = 'true';
    $finish = socialHttp('POST', "https://graph.facebook.com/{$v}/{$pageId}/video_reels", [
        'body' => $finishBody,
    ]);
    if (empty($finish['json']['success']) && stripos((string)($finish['json']['error']['message'] ?? ''), 'is_ai_generated') !== false) {
        unset($finishBody['is_ai_generated']);
        $finish = socialHttp('POST', "https://graph.facebook.com/{$v}/{$pageId}/video_reels", [
            'body' => $finishBody,
        ]);
        if (!empty($finish['json']['success'])) {
            error_log('[social] facebook reel published WITHOUT the AI label — Graph rejected is_ai_generated on version ' . $v);
        }
    }
    if (empty($finish['json']['success'])) {
        return ['ok' => false, 'retryable' => socialReelFailureRetryable($finish),
            'error' => socialGraphError($finish, 'Facebook Reel finish')];
    }
    return ['ok' => true, 'platform_post_id' => $videoId, 'platform_url' => 'https://www.facebook.com/reel/' . $videoId];
}

function socialFacebookReel(string $pageId, string $token, array $post, string $caption, string $v): array
{
    $url = socialMediaPublicUrl($post);
    if (!$url) return ['ok' => false, 'error' => 'Reels need a publicly reachable video URL.'];
    // Up to 2 restarts with a FRESH session inside this one publish
    // attempt (3 sessions total) — a transient Meta 5xx or a poisoned
    // session must not fail the target when a clean session seconds
    // later succeeds. If every session fails, the caller falls back
    // to a plain video post (see socialPublishFacebook).
    $attempts = 0;
    $lastError = 'Facebook Reel failed.';
    while ($attempts < 3) {
        $attempts++;
        $r = socialFacebookReelSession($pageId, $token, $url, $caption, $v);
        if (!empty($r['ok'])) return $r;
        $lastError = (string)($r['error'] ?? $lastError);
        if (empty($r['retryable']) || $attempts >= 3) break;
        sleep(2);
    }
    return ['ok' => false, 'error' => $lastError . ($attempts > 1 ? " (failed after {$attempts} fresh upload sessions)" : '')];
}

// ── Meta: Instagram ─────────────────────────────────────────────────────

function socialPublishInstagram(array $account, array $post, string $caption, ?string $resumeCreationId = null): array
{
    $igId = (string)$account['platform_account_id'];
    $token = socialAccountToken($account);
    if ($token === '') return ['ok' => false, 'error' => 'Instagram token is missing — reconnect the account.'];
    if (!empty($post['media_path']) && socialMediaFile((string)$post['media_path']) === null) {
        // Phase 4: name the real cause — Meta's "not publicly
        // reachable" class was this, wearing a disguise.
        return ['ok' => false, 'error' => 'Instagram media file is missing on the server — the public URL would 404. Re-ingest the video, then retry.'];
    }
    $url = socialMediaPublicUrl($post);
    if (!$url) return ['ok' => false, 'error' => 'Instagram requires media with a publicly reachable URL — attach an image or video first.'];
    $v = socialConfig()['metaGraphVersion'];
    $isVideo = ($post['media_type'] ?? '') === 'video';

    // Resume a container a previous run created (its id is stashed on
    // the target row): Meta keeps processing it server-side between
    // runs, so by retry time it is usually FINISHED — restarting with
    // a fresh container every retry was resetting that clock and is
    // why Instagram lagged hours behind Facebook. A dead container
    // (ERROR/EXPIRED) falls through to a fresh create.
    $creationId = '';
    if ($isVideo && $resumeCreationId !== null && $resumeCreationId !== '') {
        $st = socialHttp('GET', "https://graph.facebook.com/{$v}/{$resumeCreationId}?fields=status_code&access_token=" . urlencode($token));
        $code = (string)($st['json']['status_code'] ?? '');
        if ($code === 'FINISHED' || $code === 'IN_PROGRESS') {
            $creationId = $resumeCreationId;
        }
    }

    if ($creationId === '') {
        $params = ['access_token' => $token, 'caption' => $caption];
        if ($isVideo) {
            $params['media_type'] = 'REELS';
            $params['video_url'] = $url;
            $params['share_to_feed'] = 'true';
        } else {
            $params['image_url'] = $url;
        }
        // AI self-disclosure (Syed's order, 2026-11-28; panel-gated
        // since 2026-12-24): every scheduler video is AI-generated,
        // so when the panel's AI-label setting is on, the container
        // carries Meta's "AI info" label via is_ai_generated.
        // Defensive: if the configured Graph version rejects the
        // flag by name, retry the create once without it — publishing
        // must never break over a disclosure flag.
        if (socialAiLabelEnabled('instagram')) $params['is_ai_generated'] = 'true';
        $create = socialHttp('POST', "https://graph.facebook.com/{$v}/{$igId}/media", ['body' => $params, 'timeout' => 120]);
        if ((string)($create['json']['id'] ?? '') === '' && stripos((string)($create['json']['error']['message'] ?? ''), 'is_ai_generated') !== false) {
            unset($params['is_ai_generated']);
            $create = socialHttp('POST', "https://graph.facebook.com/{$v}/{$igId}/media", ['body' => $params, 'timeout' => 120]);
            if ((string)($create['json']['id'] ?? '') !== '') {
                error_log('[social] instagram container created WITHOUT the AI label — Graph rejected is_ai_generated on version ' . $v);
            }
        }
        $creationId = (string)($create['json']['id'] ?? '');
        if ($creationId === '') return ['ok' => false, 'error' => socialGraphError($create, 'Instagram media container')];
    }

    // Video containers process asynchronously — poll briefly, then
    // publish. The poll budget is deliberately short (~30s): the whole
    // publish request must finish inside the web server's ~120s
    // connection timeout, so a slow container is handed back as a
    // retryable 'pending' (see socialPublishTarget) and the next cron
    // call re-creates the container and tries again.
    if ($isVideo) {
        $ready = false;
        for ($i = 0; $i < 8; $i++) {
            sleep(4);
            $st = socialHttp('GET', "https://graph.facebook.com/{$v}/{$creationId}?fields=status_code&access_token=" . urlencode($token));
            $code = (string)($st['json']['status_code'] ?? '');
            if ($code === 'FINISHED') { $ready = true; break; }
            if ($code === 'ERROR' || $code === 'EXPIRED') {
                return ['ok' => false, 'error' => 'Instagram video processing ' . strtolower($code) . '.'];
            }
        }
        if (!$ready) return ['ok' => false, 'retry' => true, 'resume_id' => $creationId, 'error' => 'Instagram video still processing after ~30s — returned to pending for the next publish run.'];
    }

    $pub = socialHttp('POST', "https://graph.facebook.com/{$v}/{$igId}/media_publish", [
        'body' => ['access_token' => $token, 'creation_id' => $creationId], 'timeout' => 120,
    ]);
    $mediaId = (string)($pub['json']['id'] ?? '');
    if ($mediaId === '') return ['ok' => false, 'error' => socialGraphError($pub, 'Instagram publish')];
    $link = socialHttp('GET', "https://graph.facebook.com/{$v}/{$mediaId}?fields=permalink&access_token=" . urlencode($token));
    $permalink = (string)($link['json']['permalink'] ?? '');
    return ['ok' => true, 'platform_post_id' => $mediaId, 'platform_url' => $permalink !== '' ? $permalink : 'https://www.instagram.com/'];
}

// ── YouTube ─────────────────────────────────────────────────────────────

function socialPublishYouTube(array $account, array $post, string $caption): array
{
    $file = socialMediaFile($post['media_path'] ?? null);
    if (($post['media_type'] ?? '') !== 'video' || !$file) {
        return ['ok' => false, 'error' => 'YouTube requires a video file — attach one to this post.'];
    }
    $token = socialYouTubeAccessToken($account);
    if (!$token) return ['ok' => false, 'error' => 'YouTube token is missing/expired — reconnect the account.'];

    $lines = preg_split('/\r?\n/', trim($caption)) ?: [];
    $title = mb_substr(trim((string)($lines[0] ?? 'Shia Rishta')), 0, 100);
    if ($title === '') $title = 'Shia Rishta';
    $snippet = ['title' => $title, 'description' => mb_substr($caption, 0, 5000), 'categoryId' => '22'];
    // #Shorts marker when the caller flagged a short via caption override key.
    // AI self-disclosure (Syed's order, 2026-11-28; panel-gated since
    // 2026-12-24): every scheduler video is AI-generated, so when the
    // panel's AI-label setting is on, the upload declares YouTube's
    // synthetic-media flag (status.containsSyntheticMedia, in the
    // Data API since 2024-10-30) and YouTube shows its AI label.
    $status = ['privacyStatus' => 'public', 'selfDeclaredMadeForKids' => false, 'containsSyntheticMedia' => socialAiLabelEnabled('youtube')];
    $scheduledAt = !empty($post['scheduled_at']) ? strtotime((string)$post['scheduled_at']) : 0;
    if ($scheduledAt && $scheduledAt > time() + 60) {
        // Native YouTube scheduling: upload as private with publishAt.
        $status['privacyStatus'] = 'private';
        $status['publishAt'] = gmdate('Y-m-d\TH:i:s\Z', $scheduledAt);
    }
    $meta = json_encode(['snippet' => $snippet, 'status' => $status], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $thumbPath = trim((string)($post['thumbnail_path'] ?? ''));
    $thumbFile = socialMediaFile($post['thumbnail_path'] ?? null);
    // A thumbnail recorded on the post but missing on disk used to be
    // skipped in silence — indistinguishable from a post that never had
    // one. Make it loud instead: log it here and note it on the publish
    // result at the return points below. An empty thumbnail_path stays
    // a legitimate no-thumbnail post and keeps the old silent path.
    $thumbMissing = $thumbPath !== '' && $thumbFile === null;
    if ($thumbMissing) {
        error_log('[social] youtube thumbnail: ' . $thumbPath . ' is recorded on the post but missing on disk');
    }
    $mime = socialMimeFor($file);
    $size = (int)filesize($file);
    $init = socialHttp('POST', 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', [
        'headers' => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=UTF-8',
            'X-Upload-Content-Length: ' . $size,
            'X-Upload-Content-Type: ' . $mime,
        ],
        'body' => $meta,
        'wantHeaders' => true,
        'timeout' => 60,
    ]);
    $location = $init['headers']['location'] ?? '';
    if ($location === '') {
        if ($init['status'] === 401) {
            // One forced refresh + retry of the initiate step.
            $token = socialYouTubeAccessToken($account, true);
            if ($token) {
                $retry = socialPublishYouTubeWithToken($token, $file, $meta, $thumbFile);
                if ($thumbMissing && !empty($retry['ok'])) $retry['thumbnail_error'] = 'thumbnail file missing on the server';
                return $retry;
            }
        }
        return ['ok' => false, 'error' => socialGraphError($init, 'YouTube upload init')];
    }
    $out = socialYouTubePut($location, $token, $file, $thumbFile);
    if ($thumbMissing && !empty($out['ok'])) $out['thumbnail_error'] = 'thumbnail file missing on the server';
    return $out;
}

function socialPublishYouTubeWithToken(string $token, string $file, string $meta, ?string $thumbFile = null): array
{
    $mime = socialMimeFor($file);
    $init = socialHttp('POST', 'https://www.googleapis.com/upload/youtube/v3/videos?uploadType=resumable&part=snippet,status', [
        'headers' => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json; charset=UTF-8',
            'X-Upload-Content-Length: ' . (int)filesize($file),
            'X-Upload-Content-Type: ' . $mime,
        ],
        'body' => $meta, 'wantHeaders' => true, 'timeout' => 60,
    ]);
    $location = $init['headers']['location'] ?? '';
    if ($location === '') return ['ok' => false, 'error' => socialGraphError($init, 'YouTube upload init')];
    return socialYouTubePut($location, $token, $file, $thumbFile);
}

function socialYouTubePut(string $location, string $token, string $file, ?string $thumbFile = null): array
{
    $fh = fopen($file, 'rb');
    if ($fh === false) return ['ok' => false, 'error' => 'Could not read the video file on the server.'];
    $ch = curl_init($location);
    curl_setopt_array($ch, [
        CURLOPT_PUT => true,
        CURLOPT_INFILE => $fh,
        CURLOPT_INFILESIZE => (int)filesize($file),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 900,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: ' . socialMimeFor($file)],
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    fclose($fh);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    $id = (string)($json['id'] ?? '');
    if ($id !== '') {
        $out = ['ok' => true, 'platform_post_id' => $id, 'platform_url' => 'https://www.youtube.com/watch?v=' . $id];
        // Custom thumbnail (best-effort): the video is already committed
        // on YouTube at this point, so a thumbnail failure is reported
        // on the result — never turned into a publish failure.
        if ($thumbFile !== null) {
            $thumb = socialYouTubeSetThumbnail($token, $id, $thumbFile);
            if (!empty($thumb['ok'])) {
                $out['thumbnail_ok'] = true;
            } else {
                $out['thumbnail_error'] = (string)($thumb['error'] ?? 'unknown error');
            }
        }
        return $out;
    }
    $msg = (string)($json['error']['message'] ?? $err);
    return ['ok' => false, 'error' => 'YouTube upload: ' . substr($msg !== '' ? $msg : ('HTTP ' . $status), 0, 300)];
}

/**
 * Apply a custom thumbnail to an uploaded YouTube video
 * (thumbnails.set). Best-effort by contract: returns a structured
 * result and never throws; the caller records the outcome without
 * failing the publish. Note the channel must be eligible for custom
 * thumbnails (verified channel) or YouTube answers 403 — that failure
 * is recorded the same way.
 */
function socialYouTubeSetThumbnail(string $token, string $videoId, string $thumbFile): array
{
    $bytes = @file_get_contents($thumbFile);
    if ($bytes === false || $bytes === '') {
        error_log('[social] youtube thumbnail: could not read ' . basename($thumbFile));
        return ['ok' => false, 'error' => 'thumbnail file unreadable on the server'];
    }
    $res = socialHttp('POST', 'https://www.googleapis.com/upload/youtube/v3/thumbnails/set?videoId=' . urlencode($videoId), [
        'headers' => [
            'Authorization: Bearer ' . $token,
            'Content-Type: ' . socialMimeFor($thumbFile),
        ],
        'body' => $bytes,
        'timeout' => 120,
    ]);
    if ($res['status'] >= 200 && $res['status'] < 300 && !empty($res['json']['items'])) {
        error_log('[social] youtube thumbnail set for video ' . $videoId);
        return ['ok' => true];
    }
    $err = socialGraphError($res, 'YouTube thumbnail');
    error_log('[social] youtube thumbnail failed for video ' . $videoId . ': ' . substr($err, 0, 200));
    return ['ok' => false, 'error' => $err];
}

// ── Orchestration (shared by publish-now, retry and the cron worker) ────

/**
 * Tag the site links ALREADY in outgoing copy with the platform as
 * utm_source (2026-12-16): our own posts were a top 'unknown' in signup
 * attribution because the links carried no campaign params and the
 * platforms strip referrers. Only links already present are tagged —
 * none are added, profile URLs are never touched (captions carry no
 * profile links by rule), a link already carrying utm_* is left alone,
 * and trailing sentence punctuation stays outside the URL. Pure:
 * unit-tested.
 */
function socialTagSiteLinks(string $text, string $platform): string
{
    $platform = preg_replace('/[^a-z]/', '', strtolower($platform)) ?: 'social';
    $out = preg_replace_callback(
        '#https://shiarishta\.com[^\s)\]"\']*#',
        static function (array $m) use ($platform): string {
            $url = $m[0];
            $trail = '';
            while ($url !== '' && str_contains('.,!', substr($url, -1))) {
                $trail = substr($url, -1) . $trail;
                $url = substr($url, 0, -1);
            }
            if (str_contains($url, '/profiles/') || stripos($url, 'utm_') !== false) {
                return $url . $trail;
            }
            $sep = str_contains($url, '?') ? '&' : '?';
            return $url . $sep . 'utm_source=' . $platform . $trail;
        },
        $text
    );
    return $out ?? $text;
}

function socialCaptionFor(array $post, string $platform): string
{
    $overrides = json_decode((string)($post['caption_overrides'] ?? ''), true);
    if (is_array($overrides) && isset($overrides[$platform]) && trim((string)$overrides[$platform]) !== '') {
        return socialTagSiteLinks((string)$overrides[$platform], $platform);
    }
    return socialTagSiteLinks((string)$post['caption'], $platform);
}

/**
 * Atomically claim one target for publishing: a SINGLE conditional
 * UPDATE that flips the row to 'publishing' only while it is
 * claimable — 'pending'/'failed', or a 'publishing' claim gone stale
 * (>20 min: every platform call is time-bounded well under that, so a
 * fresher claim belongs to a live run). The caller proceeds ONLY when
 * the claim actually changed the row (rowCount === 1). Two concurrent
 * invocations — on 2026-11-22 the server cron and the GitHub workflow
 * overlapped and posted the same Facebook Reel twice — can never both
 * win this UPDATE, so they can never both publish. attempts is bumped
 * inside the same UPDATE, so a lost race costs the loser nothing.
 */
function socialClaimTarget(PDO $pdo, string $targetId): bool
{
    $stmt = $pdo->prepare(
        "UPDATE social_post_targets
            SET status = 'publishing', attempts = attempts + 1, updated_at = UTC_TIMESTAMP()
          WHERE id = ?
            AND (status IN ('pending', 'failed')
                 OR (status = 'publishing' AND updated_at <= UTC_TIMESTAMP() - INTERVAL 20 MINUTE))"
    );
    $stmt->execute([$targetId]);
    return $stmt->rowCount() === 1;
}

/**
 * Pure mirror of socialClaimTarget()'s WHERE clause, so the claim
 * decision is unit-testable without a database: a target is claimable
 * when it is pending/failed, or when its 'publishing' claim is stale
 * (>20 min old). A second claim on an already-claimed (fresh) target
 * is NOT claimable — it changes nothing.
 */
function socialTargetClaimable(array $target, int $now): bool
{
    $status = (string)($target['status'] ?? '');
    if (in_array($status, ['pending', 'failed'], true)) return true;
    if ($status === 'publishing') {
        $upd = !empty($target['updated_at']) ? strtotime((string)$target['updated_at'] . ' UTC') : false;
        return $upd !== false && $upd <= $now - 1200;
    }
    return false;
}

/**
 * The note recorded on a target row after a SUCCESSFUL publish whose
 * best-effort extras failed (YouTube custom thumbnail, the FB/IG first
 * comment). The publish itself stays 'published' — the post is the
 * committed effect; a note is not a failure. Pure: unit-tested.
 */
function socialPublishedNote(array $result): ?string
{
    $parts = [];
    if (!empty($result['thumbnail_error'])) $parts[] = 'custom thumbnail not set: ' . (string)$result['thumbnail_error'];
    if (!empty($result['comment_error'])) $parts[] = 'first comment not posted: ' . (string)$result['comment_error'];
    if ($parts === []) return null;
    return substr('Published OK; ' . implode('; ', $parts), 0, 1000);
}

/**
 * The hook question for the automatic first comment: post captions
 * lead with the story's hook as a one-line question or shock
 * statement, followed on the SAME line by the call-to-action and the
 * hashtags — so the hook is the caption's first line, cut at its
 * first sentence end. Pure: unit-tested.
 */
function socialHookQuestion(string $caption): string
{
    $lines = preg_split('/\r?\n/', trim($caption)) ?: [];
    $first = trim((string)($lines[0] ?? ''));
    if ($first === '') return '';
    if (preg_match('/^.*?[.!?]+(?=\s|$)/us', $first, $m) === 1) {
        $first = trim($m[0]);
    }
    return mb_substr($first, 0, 280);
}

/**
 * The text of the automatic first comment. A per-post comment stored
 * at ingest (social_posts.first_comment — the story loop's contrarian
 * comment, written as the Page taking the UNPOPULAR side of the story's
 * argument so viewers argue back) wins verbatim when present; otherwise
 * fall back to the hook question derived from the caption. Pure:
 * unit-tested.
 */
function socialFirstCommentText(string $caption, string $storedComment = ''): string
{
    $stored = trim($storedComment);
    if ($stored !== '') return mb_substr($stored, 0, 500);
    return socialHookQuestion($caption);
}

/**
 * Post the automatic FIRST COMMENT on a freshly published Facebook /
 * Instagram post: the post's stored first comment when one was supplied
 * at ingest, else the story's hook question (see socialHookQuestion).
 * Comments are the strongest early engagement signal the platforms
 * rank on. STRICTLY best-effort by contract: never throws, and the caller
 * records a failure as a note on the target row — it never fails,
 * retries or unpublishes the post itself. YouTube is skipped (its
 * publish flow has no comment step).
 */
function socialPostFirstComment(array $account, string $platform, string $platformPostId, string $caption, string $storedComment = ''): array
{
    if (!in_array($platform, ['facebook', 'instagram'], true)) {
        return ['ok' => false, 'skipped' => true, 'error' => 'First comment applies to Facebook and Instagram only.'];
    }
    $question = socialTagSiteLinks(socialFirstCommentText($caption, $storedComment), $platform);
    if ($question === '' || $platformPostId === '') {
        return ['ok' => false, 'skipped' => true, 'error' => 'No first comment text available — nothing to comment.'];
    }
    $token = socialAccountToken($account);
    if ($token === '') {
        error_log('[social] first comment failed for ' . $platformPostId . ': platform token is missing');
        return ['ok' => false, 'error' => 'Platform token is missing — first comment not posted.'];
    }
    $v = socialConfig()['metaGraphVersion'];
    try {
        $res = socialHttp('POST', "https://graph.facebook.com/{$v}/" . urlencode($platformPostId) . '/comments', [
            'body' => ['access_token' => $token, 'message' => $question],
            'timeout' => 30,
        ]);
    } catch (Throwable $e) {
        $err = 'First comment: ' . substr($e->getMessage(), 0, 200);
        error_log('[social] first comment failed for ' . $platformPostId . ': ' . $err);
        return ['ok' => false, 'error' => $err];
    }
    if (!empty($res['json']['id'])) return ['ok' => true, 'comment_id' => (string)$res['json']['id']];
    $err = socialGraphError($res, 'First comment');
    error_log('[social] first comment failed for ' . $platformPostId . ': ' . substr($err, 0, 200));
    return ['ok' => false, 'error' => $err];
}

// ── One daily-cap system (Phase 4, 2026-12-17) ────────────────────────
//
// The expired Facebook test cap (fb_daily_cap_test: 8/day through
// 2026-11-25) is DELETED. There is now exactly ONE cap system: the
// per-platform daily publish caps in the scheduler Settings panel
// (social_scheduler_settings.dailyCaps — facebook / instagram /
// youtube), counted on the America/New_York day and applied at BOTH
// ingest and publish. Code defaults = panel defaults: FB 24 / IG 24 /
// YT 6 (YouTube's real Data API quota). A cap of 0 or null in the
// panel switches that platform's cap off.
//
// At publish, a target at cap is DEFERRED — back to 'pending' with
// next_retry_at at the next New York midnight — never failed, and the
// watchdog never burns a retry attempt on it. At ingest, a platform
// at cap gets a target row in the 'held' state (see
// socialReleaseHeldTargets) instead of silently getting no row.

/**
 * [nyDate, startUtc, endUtc] for the America/New_York calendar day
 * containing $now (unix ts) — start/end are UTC 'Y-m-d H:i:s' strings
 * bounding that NY day, for comparison against stored UTC timestamps.
 * Pure: unit-tested.
 */
function socialNyDayBoundsUtc(int $now): array
{
    $tz = new DateTimeZone('America/New_York');
    $start = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime(0, 0, 0);
    $end = $start->modify('+1 day');
    $utc = new DateTimeZone('UTC');
    return [
        $start->format('Y-m-d'),
        $start->setTimezone($utc)->format('Y-m-d H:i:s'),
        $end->setTimezone($utc)->format('Y-m-d H:i:s'),
    ];
}

/** The daily publish cap in force for a platform (null = no cap). */
function socialPlatformDailyCap(string $platform): ?int
{
    $raw = socialSchedulerSettings()['dailyCaps'][$platform] ?? null;
    if ($raw === null || (int)$raw <= 0) return null;
    return (int)$raw;
}

/** May one more publish go out today under this cap? Pure: unit-tested. */
function socialCapAllows(int $publishedToday, ?int $cap): bool
{
    return $cap === null || $publishedToday < $cap;
}

/**
 * How many 'held' targets may be released to 'pending' right now:
 * the cap's remaining room after today's publishes and the targets
 * already active (pending/publishing) for the platform. No cap =
 * release everything held. Pure: unit-tested.
 */
function socialHeldReleaseCount(?int $cap, int $publishedToday, int $activeToday): int
{
    if ($cap === null) return PHP_INT_MAX;
    return max(0, $cap - $publishedToday - $activeToday);
}

/**
 * Release 'held' targets (created at ingest when their platform was
 * at its daily cap) back to 'pending' when the cap has room again —
 * a new New York day, or the cap raised in Settings. Oldest first,
 * bounded by socialHeldReleaseCount() so a release can never push a
 * platform past its cap in one day. Called by the publish cron and
 * after a Settings save. Returns per-platform released counts.
 */
function socialReleaseHeldTargets(): array
{
    $pdo = db();
    $now = time();
    [, $startUtc, $endUtc] = socialNyDayBoundsUtc($now);
    $released = [];
    foreach (['facebook', 'instagram', 'youtube'] as $platform) {
        $cap = socialPlatformDailyCap($platform);
        if (socialPlatformPaused($platform)) { $released[$platform] = 0; continue; }
        $published = socialPublishedTodayCount($pdo, $platform, $now);
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM social_post_targets
              WHERE platform = ? AND status IN ('pending', 'publishing')
                AND created_at >= ? AND created_at < ?"
        );
        $stmt->execute([$platform, $startUtc, $endUtc]);
        $room = socialHeldReleaseCount($cap, $published, (int)$stmt->fetchColumn());
        if ($room === 0) { $released[$platform] = 0; continue; }
        $sel = $pdo->prepare(
            "SELECT id, post_id FROM social_post_targets
              WHERE platform = ? AND status = 'held' ORDER BY created_at ASC LIMIT 200"
        );
        $sel->execute([$platform]);
        $count = 0;
        $postIds = [];
        foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($count >= $room) break;
            $upd = $pdo->prepare(
                "UPDATE social_post_targets
                    SET status = 'pending', error = NULL, next_retry_at = NULL, updated_at = UTC_TIMESTAMP()
                  WHERE id = ? AND status = 'held'"
            );
            $upd->execute([(string)$row['id']]);
            if ($upd->rowCount() === 1) { $count++; $postIds[(string)$row['post_id']] = true; }
        }
        foreach (array_keys($postIds) as $postId) socialRecalcPostStatus($postId);
        $released[$platform] = $count;
    }
    return $released;
}

/**
 * Token-expiry summary for every connected social account (Phase 4):
 * days remaining on the stored token expiry, with a warning flag at
 * ≤2 days for accounts whose token cannot auto-refresh. YouTube
 * access tokens refresh from the stored refresh token, so their
 * row's expiry is the ACCESS token's — reported, but not a warning
 * while a refresh token exists. Facebook/Instagram rows written
 * before expiry tracking existed have token_expires_at NULL and
 * report daysLeft=null ('unknown') — the OAuth callback now stamps
 * an estimated expiry for Meta accounts (see social_scheduler.php).
 */
function socialTokenExpirySummary(): array
{
    $out = [];
    try {
        $rows = db()->query(
            "SELECT platform, account_name, token_expires_at,
                    (refresh_token_enc IS NOT NULL AND refresh_token_enc <> '') AS has_refresh
               FROM social_accounts WHERE status <> 'disconnected'
              ORDER BY platform ASC, created_at ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $exp = !empty($r['token_expires_at']) ? strtotime((string)$r['token_expires_at'] . ' UTC') : false;
            $days = $exp === false ? null : (int)floor(($exp - time()) / 86400);
            $refreshable = !empty($r['has_refresh']);
            $out[] = [
                'platform' => (string)$r['platform'],
                'accountName' => $r['account_name'],
                'tokenExpiresAt' => $r['token_expires_at'],
                'tokenDaysLeft' => $days,
                'refreshable' => $refreshable,
                // Warning state: ≤2 days left and nothing can renew it.
                'warning' => $days !== null && $days <= 2 && !$refreshable,
                'expired' => $days !== null && $days < 0 && !$refreshable,
            ];
        }
    } catch (Throwable $e) {
        error_log('[social] token expiry summary failed: ' . substr($e->getMessage(), 0, 120));
    }
    return $out;
}

// ── Scheduler settings (admin Settings panel, 2026-11-23) ───────────
//
// Syed's rule: every operational knob of the scheduler lives in
// social_state and is read AT RUNTIME — changing a value in the admin
// Settings panel must never need a code edit or a deploy. Everything
// lives here as one JSON row (Phase 4 deleted the separate Facebook
// test-cap row). Every reader merges the stored row
// over defaults that reproduce the pre-panel behaviour exactly, and a
// missing/broken store falls back to those defaults — settings must
// never take publishing down.

const SOCIAL_SETTINGS_KEY = 'social_scheduler_settings';

function socialSettingsDefaults(): array
{
    return [
        // The ONE daily-cap system (Phase 4, 2026-12-17): per-platform
        // publish caps for all three platforms, counted on the
        // America/New_York day at ingest AND publish. Code defaults =
        // panel defaults: FB 24 / IG 24 / YT 6. A stored 0/null in the
        // panel switches a platform's cap off.
        'dailyCaps' => ['facebook' => 24, 'instagram' => 24, 'youtube' => 6],
        // Per-platform publishing pause: a paused platform's targets
        // are parked (pending, short retry), never failed.
        'paused' => ['facebook' => false, 'instagram' => false, 'youtube' => false],
        // Posting slot times (UTC 'HH:MM') the autopilot/ingest assign.
        // Empty = the legacy behaviour: the next free hourly slot.
        'slots' => [],
        // stored = the post's stored comment with the hook question as
        // fallback (the behaviour the first-comment feature shipped
        // with); hook = always the hook question; off = no comment.
        'firstCommentMode' => 'stored',
        // AI-content disclosure label, per platform (Syed's panel
        // setting, 2026-12-24): when ON for a platform (the default,
        // and the behaviour since 2026-11-28), publishes to it declare
        // the content AI-generated — Meta's is_ai_generated on
        // Facebook/Instagram, YouTube's containsSyntheticMedia on
        // YouTube. When OFF for a platform, its flag is not sent.
        'aiLabel' => ['facebook' => true, 'instagram' => true, 'youtube' => true],
        'retry' => ['maxAttempts' => SOCIAL_WATCHDOG_MAX_ATTEMPTS, 'backoffMinutes' => 5],
        // budgetGiB null = legacy resolution (env
        // SOCIAL_MEDIA_BUDGET_BYTES, else the 3 GiB operating cap —
        // Phase 4 / decision D5); purgeHours is the published-media
        // purge grace (panel value; the operating regime purges 4h
        // after publish, which is the code default since Phase 4).
        'storage' => ['budgetGiB' => null, 'purgeHours' => 4],
    ];
}

/** Merge a stored settings row over the defaults, validating per field. Pure. */
function socialSettingsMerge(?array $stored): array
{
    $s = socialSettingsDefaults();
    if (!is_array($stored)) return $s;
    foreach (['facebook', 'instagram', 'youtube'] as $p) {
        if (array_key_exists($p, $stored['dailyCaps'] ?? []) && $stored['dailyCaps'][$p] === null) {
            $s['dailyCaps'][$p] = null; // panel explicitly set "no cap"
        } elseif (isset($stored['dailyCaps'][$p]) && is_numeric($stored['dailyCaps'][$p])) {
            $s['dailyCaps'][$p] = max(0, min(100, (int)$stored['dailyCaps'][$p]));
        }
    }
    foreach (['facebook', 'instagram', 'youtube'] as $p) {
        if (isset($stored['paused'][$p])) $s['paused'][$p] = !empty($stored['paused'][$p]);
    }
    if (isset($stored['slots']) && is_array($stored['slots'])) {
        $times = [];
        foreach ($stored['slots'] as $t) {
            $t = trim((string)$t);
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t)) $times[] = $t;
        }
        $times = array_values(array_unique($times));
        sort($times);
        $s['slots'] = $times;
    }
    if (isset($stored['firstCommentMode']) && in_array($stored['firstCommentMode'], ['stored', 'hook', 'off'], true)) {
        $s['firstCommentMode'] = (string)$stored['firstCommentMode'];
    }
    foreach (['facebook', 'instagram', 'youtube'] as $p) {
        if (isset($stored['aiLabel'][$p])) $s['aiLabel'][$p] = !empty($stored['aiLabel'][$p]);
    }
    if (isset($stored['retry']) && is_array($stored['retry'])) {
        if (isset($stored['retry']['maxAttempts']) && is_numeric($stored['retry']['maxAttempts'])) {
            $s['retry']['maxAttempts'] = max(1, min(20, (int)$stored['retry']['maxAttempts']));
        }
        if (isset($stored['retry']['backoffMinutes']) && is_numeric($stored['retry']['backoffMinutes'])) {
            $s['retry']['backoffMinutes'] = max(1, min(120, (int)$stored['retry']['backoffMinutes']));
        }
    }
    if (isset($stored['storage']) && is_array($stored['storage'])) {
        if (isset($stored['storage']['budgetGiB']) && is_numeric($stored['storage']['budgetGiB'])) {
            $s['storage']['budgetGiB'] = max(0.1, min(100, (float)$stored['storage']['budgetGiB']));
        }
        if (isset($stored['storage']['purgeHours']) && is_numeric($stored['storage']['purgeHours'])) {
            $s['storage']['purgeHours'] = max(0.5, min(720.0, (float)$stored['storage']['purgeHours']));
        }
    }
    return $s;
}

/** The scheduler settings in force: stored row merged over defaults. */
function socialSchedulerSettings(): array
{
    try {
        $raw = socialStateGet(SOCIAL_SETTINGS_KEY);
        $stored = ($raw !== null && trim($raw) !== '') ? json_decode($raw, true) : null;
        return socialSettingsMerge(is_array($stored) ? $stored : null);
    } catch (Throwable $e) {
        error_log('[social] settings read failed: ' . substr($e->getMessage(), 0, 120));
        return socialSettingsDefaults();
    }
}

/** Persist scheduler settings (normalized through the same merge). */
function socialSchedulerSettingsSave(array $settings): void
{
    socialStateSet(SOCIAL_SETTINGS_KEY, (string)json_encode(socialSettingsMerge($settings)));
}

/** True when the admin Settings panel has paused a platform. */
function socialPlatformPaused(string $platform): bool
{
    $settings = socialSchedulerSettings();
    return !empty($settings['paused'][$platform]);
}

/** True when publishes to a platform should carry its AI-content label (panel setting, default ON). */
function socialAiLabelEnabled(string $platform): bool
{
    $settings = socialSchedulerSettings();
    return !empty($settings['aiLabel'][$platform]);
}

/** Published-target count for a platform in the current New York day. */
function socialPublishedTodayCount(PDO $pdo, string $platform, int $now): int
{
    [, $startUtc, $endUtc] = socialNyDayBoundsUtc($now);
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM social_post_targets
          WHERE platform = ? AND status = 'published'
            AND published_at >= ? AND published_at < ?"
    );
    $stmt->execute([$platform, $startUtc, $endUtc]);
    return (int)$stmt->fetchColumn();
}

/**
 * Settings daily-cap deferral — the ONE cap check at publish time,
 * for every platform (Phase 4). Park to the next New York midnight,
 * never a failure. Returns null when the publish may proceed.
 */
function socialSettingsCapDeferral(PDO $pdo, string $platform, int $now): ?array
{
    $cap = socialPlatformDailyCap($platform);
    if ($cap === null) return null;
    if (socialPublishedTodayCount($pdo, $platform, $now) < $cap) return null;
    [, , $endUtc] = socialNyDayBoundsUtc($now);
    return ['cap' => $cap, 'defer_until' => $endUtc];
}

/**
 * Release targets parked by a daily-cap deferral when the cap no
 * longer holds them (raised in Settings, switched off, or its window
 * expired): clears next_retry_at so the next publisher run picks them
 * up. Returns how many targets were released.
 */
function socialReleaseCapDeferredTargets(string $platform): int
{
    $pdo = db();
    $now = time();
    $cap = socialPlatformDailyCap($platform);
    if ($cap !== null && socialPublishedTodayCount($pdo, $platform, $now) >= $cap) return 0;
    $stmt = $pdo->prepare(
        "UPDATE social_post_targets
            SET next_retry_at = NULL, error = ?, updated_at = UTC_TIMESTAMP()
          WHERE platform = ? AND status = 'pending'
            AND next_retry_at IS NOT NULL AND error LIKE '%daily cap reached%'"
    );
    $stmt->execute(['Released — the daily cap was changed in Settings and no longer holds this post.', $platform]);
    return $stmt->rowCount();
}

/**
 * The next posting slot (unix ts, UTC) strictly after $now for a list
 * of 'HH:MM' UTC times, scanning 8 days ahead. Pure.
 */
function socialNextSlotTs(int $now, array $times): ?int
{
    if ($times === []) return null;
    $day = (new DateTimeImmutable('@' . $now))->setTime(0, 0, 0);
    for ($d = 0; $d < 8; $d++) {
        foreach ($times as $t) {
            [$h, $m] = array_map('intval', explode(':', (string)$t));
            $cand = $day->modify('+' . $d . ' days')->setTime($h, $m, 0)->getTimestamp();
            if ($cand > $now) return $cand;
        }
    }
    return null;
}

/**
 * Publish one target row. Returns the publisher result and persists it.
 * Also maintains the account failure rail: 3 consecutive failures mark
 * the account 'needs_attention' (autopilot + admin surface read this).
 */
/** VIDEOS ONLY (2026-12-15): cancel queued non-video posts/targets. Published rows untouched. */
function socialCancelNonVideoQueued(): array
{
    $pdo = db();
    $t = $pdo->prepare(
        "UPDATE social_post_targets t JOIN social_posts p ON p.id = t.post_id
            SET t.status = 'skipped', t.error = 'Cancelled: scheduler is videos only — image/text posts are disabled.', t.next_retry_at = NULL, t.updated_at = UTC_TIMESTAMP()
          WHERE (p.media_type IS NULL OR p.media_type <> 'video')
            AND p.status IN ('scheduled', 'publishing', 'partial', 'failed')
            AND t.status IN ('pending', 'failed')"
    );
    $t->execute();
    $targets = $t->rowCount();
    $p = $pdo->prepare(
        "UPDATE social_posts SET status = 'cancelled', updated_at = UTC_TIMESTAMP()
          WHERE (media_type IS NULL OR media_type <> 'video')
            AND status IN ('scheduled', 'failed')
            AND NOT EXISTS (SELECT 1 FROM social_post_targets t WHERE t.post_id = social_posts.id AND t.status = 'published')"
    );
    $p->execute();
    return ['posts' => $p->rowCount(), 'targets' => $targets];
}

function socialPublishTarget(array $target): array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM social_accounts WHERE id = ? LIMIT 1');
    $stmt->execute([$target['social_account_id']]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$account) {
        $result = ['ok' => false, 'error' => 'Connected account no longer exists.'];
    } elseif ((string)$account['status'] === 'disconnected') {
        $result = ['ok' => false, 'error' => 'Account is disconnected — reconnect it in the admin.'];
    } else {
        $stmt = $pdo->prepare('SELECT * FROM social_posts WHERE id = ? LIMIT 1');
        $stmt->execute([$target['post_id']]);
        $post = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        // VIDEOS ONLY (2026-12-15): hard guard — no image/text target
        // ever reaches a platform call, whatever queued it.
        if (($post['media_type'] ?? '') !== 'video') {
            db()->prepare("UPDATE social_post_targets SET status = 'skipped', error = 'Cancelled: scheduler is videos only — image/text posts are disabled.', next_retry_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ? AND status IN ('pending', 'failed')")
                ->execute([$target['id']]);
            return ['ok' => false, 'skipped' => true, 'error' => 'Videos only — image/text post cancelled, not published.'];
        }
        $caption = socialCaptionFor($post, (string)$target['platform']);
        // ATOMIC CLAIM: exactly one concurrent worker wins the target;
        // a loser returns 'skipped' BEFORE any platform call and
        // persists nothing, so the winner's row is never disturbed.
        if (!socialClaimTarget($pdo, (string)$target['id'])) {
            return ['ok' => false, 'skipped' => true,
                'error' => 'Target already claimed by another publish run — skipped so it can never be posted twice.'];
        }
        // Settings gates, checked before any platform call: a paused
        // platform parks the target briefly; a reached daily cap
        // parks it to the next New York day. Both are deferrals —
        // pending, not published, not failed (persisted below).
        $platform = (string)$target['platform'];
        $deferral = null;
        if (socialPlatformPaused($platform)) {
            $deferral = ['error' => 'Publishing is paused for ' . $platform . ' in Settings — deferred.',
                'defer_until' => gmdate('Y-m-d H:i:s', time() + 900)];
        } else {
            // The ONE cap system (Phase 4): the Settings-panel daily
            // cap for this platform, NY day — at cap, deferred to the
            // next day, never failed.
            $capDeferral = socialSettingsCapDeferral($pdo, $platform, time());
            if ($capDeferral !== null) {
                $deferral = ['error' => ucfirst($platform) . ' daily cap reached (' . $capDeferral['cap'] . '/day) — deferred to the next day.',
                    'defer_until' => $capDeferral['defer_until']];
            }
        }
        if ($deferral !== null) {
            $result = ['ok' => false, 'deferred' => true,
                'error' => $deferral['error'],
                'defer_until' => $deferral['defer_until']];
        } else {
            try {
                $result = match ((string)$target['platform']) {
                    'facebook' => socialPublishFacebook($account, $post, $caption),
                    'instagram' => socialPublishInstagram($account, $post, $caption, trim((string)($target['platform_post_id'] ?? '')) !== '' ? (string)$target['platform_post_id'] : null),
                    'youtube' => socialPublishYouTube($account, $post, $caption),
                    default => ['ok' => false, 'error' => 'Unknown platform: ' . $target['platform']],
                };
            } catch (Throwable $e) {
                $result = ['ok' => false, 'error' => substr($e->getMessage(), 0, 300)];
            }
            // FIRST COMMENT (engagement): on a successful Facebook /
            // Instagram publish, comment the post's stored first comment
            // (the contrarian comment supplied at ingest) on the new
            // post, or the story's hook question when none was stored.
            // Best-effort by contract — a failure is
            // carried on the result and noted on the target row by the
            // success persistence below; it never fails the publish.
            if (!empty($result['ok']) && in_array((string)$target['platform'], ['facebook', 'instagram'], true)) {
                // Settings first-comment mode: 'stored' posts the
                // stored comment with the hook question as fallback
                // (the shipped behaviour), 'hook' always asks the
                // hook question, 'off' posts no automatic comment.
                $fcMode = (string)(socialSchedulerSettings()['firstCommentMode'] ?? 'stored');
                if ($fcMode !== 'off') {
                    $comment = socialPostFirstComment($account, (string)$target['platform'], (string)($result['platform_post_id'] ?? ''), $caption, $fcMode === 'hook' ? '' : (string)($post['first_comment'] ?? ''));
                    if (empty($comment['ok']) && empty($comment['skipped'])) {
                        $result['comment_error'] = (string)($comment['error'] ?? 'unknown error');
                    }
                }
            }
        }
    }

    if (empty($result['ok']) && !empty($result['deferred'])) {
        // Settings deferral (daily cap or platform pause): NOT a
        // failure and NOT a soft platform outcome — the target simply
        // waits. Back to 'pending' with next_retry_at at defer_until
        // (the next New York midnight for caps, ~15 min for a pause):
        // the watchdog honours next_retry_at and never burns a retry
        // attempt on a deferred target, and the account failure rail
        // below is never reached.
        $pdo->prepare("UPDATE social_post_targets SET status = 'pending', error = ?, next_retry_at = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([substr((string)($result['error'] ?? 'Deferred.'), 0, 1000), (string)($result['defer_until'] ?? gmdate('Y-m-d H:i:s', time() + 3600)), $target['id']]);
        return $result;
    }

    if (empty($result['ok']) && !empty($result['retry'])) {
        // Not a failure — the platform is just slow (e.g. Instagram is
        // still processing the video). Put the target back to 'pending'
        // so the next publish run retries it, and do NOT touch the
        // account failure rail. When the publisher hands back a
        // resume_id (the Instagram container it created), stash it in
        // platform_post_id so the retry resumes THAT container instead
        // of restarting Meta's processing from zero; a successful
        // publish overwrites the field with the real media id.
        if (!empty($result['resume_id'])) {
            $pdo->prepare("UPDATE social_post_targets SET status = 'pending', platform_post_id = ?, error = ?, next_retry_at = UTC_TIMESTAMP() + INTERVAL 5 MINUTE, updated_at = UTC_TIMESTAMP() WHERE id = ?")
                ->execute([(string)$result['resume_id'], substr((string)($result['error'] ?? 'Will retry.'), 0, 1000), $target['id']]);
        } else {
            $pdo->prepare("UPDATE social_post_targets SET status = 'pending', error = ?, next_retry_at = UTC_TIMESTAMP() + INTERVAL 5 MINUTE, updated_at = UTC_TIMESTAMP() WHERE id = ?")
                ->execute([substr((string)($result['error'] ?? 'Will retry.'), 0, 1000), $target['id']]);
        }
        return $result;
    }

    if (!empty($result['ok'])) {
        // Best-effort extras that failed (a YouTube custom thumbnail,
        // the FB/IG first comment) are noted on the target's error
        // field while the publish itself stays 'published' — the post
        // is the committed effect; a note is not a failure.
        $note = socialPublishedNote($result);
        $pdo->prepare("UPDATE social_post_targets SET status = 'published', platform_post_id = ?, platform_url = ?, error = ?, published_at = UTC_TIMESTAMP(), retry_attempts = 0, next_retry_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([$result['platform_post_id'] ?? null, $result['platform_url'] ?? null, $note, $target['id']]);
        $pdo->prepare("UPDATE social_accounts SET consecutive_failures = 0, status = CASE WHEN status = 'needs_attention' THEN 'connected' ELSE status END, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([$target['social_account_id']]);
    } else {
        $pdo->prepare("UPDATE social_post_targets SET status = 'failed', error = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([substr((string)($result['error'] ?? 'Publish failed.'), 0, 1000), $target['id']]);
        // Failure rail: bump the account counter; at 3 in a row the
        // account is flagged needs_attention and autopilot skips it.
        try {
            $pdo->prepare('UPDATE social_accounts SET consecutive_failures = consecutive_failures + 1, updated_at = UTC_TIMESTAMP() WHERE id = ?')
                ->execute([$target['social_account_id']]);
            $pdo->prepare("UPDATE social_accounts SET status = 'needs_attention' WHERE id = ? AND consecutive_failures >= 3 AND status = 'connected'")
                ->execute([$target['social_account_id']]);
        } catch (Throwable $e) {
            error_log('[social] failure-rail update failed: ' . substr($e->getMessage(), 0, 120));
        }
    }
    return $result;
}

/** Recompute a post's aggregate status from its targets. */
function socialRecalcPostStatus(string $postId): string
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT status FROM social_post_targets WHERE post_id = ?');
    $stmt->execute([$postId]);
    $statuses = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    if ($statuses === []) return 'draft';
    $published = count(array_filter($statuses, fn($s) => $s === 'published'));
    // 'dead' (watchdog gave up after 6 retries) aggregates like 'failed':
    // the post is finished-with-errors, never silently 'scheduled'.
    $failed = count(array_filter($statuses, fn($s) => $s === 'failed' || $s === 'dead'));
    // 'held' (Phase 4: created at ingest while the platform was at
    // its daily cap) aggregates like 'pending' — the post is queued,
    // waiting for the next cap window.
    $pending = count(array_filter($statuses, fn($s) => in_array($s, ['pending', 'publishing', 'held'], true)));
    $status = match (true) {
        $published === count($statuses) => 'published',
        $published > 0 && $pending === 0 => 'partial',
        $pending > 0 && $published === 0 && $failed === 0 => 'scheduled',
        $failed === count($statuses) => 'failed',
        $published > 0 => 'partial',
        $pending > 0 => 'scheduled',
        default => 'failed',
    };
    // Never downgrade a draft with no due intent: pending targets on a
    // draft post keep it a draft.
    $row = $pdo->prepare('SELECT status FROM social_posts WHERE id = ?');
    $row->execute([$postId]);
    $current = (string)($row->fetch(PDO::FETCH_ASSOC)['status'] ?? '');
    if ($current === 'draft' && $published === 0 && $failed === 0) $status = 'draft';
    $pdo->prepare('UPDATE social_posts SET status = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$status, $postId]);
    return $status;
}

/**
 * Publish every due/pending target of a post (or only failed ones when
 * $onlyFailed). Used by publish-now, retry, and social-publish-cron.
 */
function socialPublishPost(string $postId, bool $onlyFailed = false, ?int $deadline = null, bool $force = false): array
{
    $pdo = db();
    $pdo->prepare("UPDATE social_posts SET status = 'publishing', updated_at = UTC_TIMESTAMP() WHERE id = ? AND status <> 'draft'")
        ->execute([$postId]);
    // Both publish-now and the cron (re)try pending AND failed targets;
    // a plain first run has only pending rows anyway. $onlyFailed is kept
    // for call-site clarity (retry endpoint) — behaviour is identical.
    // A target stranded in 'publishing' by a run that died mid-publish
    // (client timeout, worker kill) is retried once its claim is stale
    // (>20 min): every platform call is time-bounded well under that,
    // so a fresher 'publishing' row belongs to a live run and is left
    // alone — this is what keeps a dead run from wedging a target
    // forever without ever double-posting an active one.
    $park = $force ? '' : ' AND (next_retry_at IS NULL OR next_retry_at <= UTC_TIMESTAMP())';
    $stmt = $pdo->prepare("SELECT * FROM social_post_targets WHERE post_id = ? AND (status IN ('pending', 'failed') OR (status = 'publishing' AND updated_at <= UTC_TIMESTAMP() - INTERVAL 20 MINUTE)){$park}");
    $stmt->execute([$postId]);
    $results = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $target) {
        // Deadline (set by the cron): once it passes, stop starting new
        // targets — they stay 'pending' and the next trigger resumes
        // them. This keeps every HTTP invocation comfortably inside
        // the web server's ~120s connection timeout. A target already
        // started always runs to completion.
        if ($deadline !== null && $results !== [] && time() >= $deadline) break;
        $results[(string)$target['platform']] = socialPublishTarget($target);
    }
    $status = socialRecalcPostStatus($postId);
    return ['status' => $status, 'results' => $results];
}

// ── Per-platform manual retry (admin "Retry" button, 2026-11-22) ────────
//
// Syed's ask: retry ONE platform of ONE post (Facebook Page / Instagram /
// YouTube separately) without touching the others. The whole-post retry
// above re-runs every unfinished target; this is the scoped version.

/**
 * Guard for a single-target retry: a published target is NEVER retried
 * (that would double-post). Returns the refusal message, or null when
 * the target may be retried (pending / failed / stuck publishing).
 */
function socialTargetRetryRefusal(array $target): ?string
{
    $st = (string)($target['status'] ?? '');
    if ($st === 'publishing') {
        $upd = !empty($target['updated_at']) ? strtotime((string)$target['updated_at'] . ' UTC') : false;
        if ($upd !== false && $upd > time() - 1200) {
            return 'This target is publishing right now — retrying it could double-post. Wait a few minutes; a stuck claim can be retried after 20 minutes.';
        }
    }
    if ($st === 'pending') {
        return 'This target is already queued to publish — no retry needed. Use Publish now on the post to send it immediately.';
    }
    if ($st === 'published') {
        return 'Already published on ' . (string)($target['platform'] ?? 'that platform')
            . ' — a published target is never retried, so it can never be posted twice.';
    }
    return null;
}

/**
 * The column values a retry reset writes. platform_post_id is carried
 * through UNCHANGED: for Instagram it holds the resumable Meta container
 * id a previous run stashed (commit cd1cd2b) — clearing it would restart
 * Meta's video processing from zero, which is exactly the IG lag that
 * fix cured. Writing the same value back makes the preservation
 * structural instead of incidental.
 */
function socialTargetRetryResetValues(array $target): array
{
    return [
        'status' => 'pending',
        'error' => null,
        'platform_post_id' => $target['platform_post_id'] ?? null,
        // A manual retry REVIVES a watchdog-'dead' target: its backoff
        // counters reset, so a human saying "try again" always gets a
        // genuinely fresh attempt cycle.
        'retry_attempts' => 0,
        'next_retry_at' => null,
    ];
}

/**
 * Reset one target to a retryable state: status back to 'pending' (this
 * also force-clears a stuck 'publishing' claim — the manual escape hatch
 * for a wedged target) and the error cleared. The IG container id is
 * preserved via socialTargetRetryResetValues().
 */
function socialResetTargetForRetry(PDO $pdo, array $target): void
{
    $v = socialTargetRetryResetValues($target);
    $pdo->prepare('UPDATE social_post_targets SET status = ?, error = ?, platform_post_id = ?, retry_attempts = ?, next_retry_at = ?, updated_at = ? WHERE id = ?')
        ->execute([$v['status'], $v['error'], $v['platform_post_id'], $v['retry_attempts'], $v['next_retry_at'], gmdate('Y-m-d H:i:s'), $target['id']]);
}

/**
 * Retry ONE target of ONE post and attempt the publish immediately (one
 * target's platform calls are time-bounded well inside the web server's
 * ~120s request wall — the same budget the cron relies on per target).
 * Returns ['refused' => true, 'code' => …, 'error' => …] for guard
 * refusals (unknown target / already published), otherwise
 * ['refused' => false, 'status' => <post aggregate>, 'target' => […],
 * 'result' => <publisher result>].
 */
function socialRetryPostTarget(string $postId, string $platform): array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM social_post_targets WHERE post_id = ? AND platform = ? LIMIT 1');
    $stmt->execute([$postId, $platform]);
    $target = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$target) {
        return ['refused' => true, 'code' => 404, 'error' => 'This post has no ' . $platform . ' target.'];
    }
    $refusal = socialTargetRetryRefusal($target);
    if ($refusal !== null) {
        return ['refused' => true, 'code' => 409, 'error' => $refusal];
    }
    socialResetTargetForRetry($pdo, $target);
    // Bring the post into a publishable aggregate state without touching
    // the other targets (mirrors socialPostPublishNow for drafts).
    $pdo->prepare("UPDATE social_posts SET status = 'publishing', updated_at = UTC_TIMESTAMP() WHERE id = ? AND status <> 'published'")
        ->execute([$postId]);
    $target['status'] = 'pending';
    $target['error'] = null;
    $result = socialPublishTarget($target);
    $status = socialRecalcPostStatus($postId);
    $stmt = $pdo->prepare('SELECT status, error FROM social_post_targets WHERE id = ?');
    $stmt->execute([$target['id']]);
    $after = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    return [
        'refused' => false,
        'status' => $status,
        'target' => [
            'platform' => $platform,
            'status' => (string)($after['status'] ?? ''),
            'error' => $after['error'] ?? null,
        ],
        'result' => $result,
    ];
}

// ── Reliability layer (2026-11-22) ──────────────────────────────────────
//
// Built after the 2026-11-22 outage, whose real damage was SILENCE: a
// Facebook target failed at 07:00 and sat unretried for ~7 hours while
// every dashboard claimed health. Four mechanisms, all driven from
// social-publish-cron.php:
//   · state store      — tiny key/value table (social_state) for the
//                        heartbeat + the reconciliation gate.
//   · heartbeat        — every publish run records itself; the admin
//                        shows "last ran X min ago" and goes red when
//                        the publisher has been quiet > 15 minutes.
//   · watchdog         — targets past due > 15 min that fell OUT of
//                        the main due-post flow (e.g. their post's
//                        aggregate flipped to 'failed', which the main
//                        selection never picks up again) are retried
//                        with exponential backoff; after 6 failed
//                        watchdog attempts the target is marked 'dead'
//                        and surfaced in the admin as Needs Attention
//                        instead of retrying — or rotting — forever.
//   · reconciliation   — hourly, targets marked published in the last
//                        48h are checked against the platform; a post
//                        Meta/YouTube says no longer exists is requeued
//                        instead of being reported as live forever.

// ── State store ─────────────────────────────────────────────────────────

function socialStateGet(string $key): ?string
{
    $stmt = db()->prepare('SELECT state_value FROM social_state WHERE state_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false ? null : (string)$v;
}

function socialStateSet(string $key, string $value): void
{
    db()->prepare(
        'INSERT INTO social_state (state_key, state_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE state_value = VALUES(state_value), updated_at = UTC_TIMESTAMP()'
    )->execute([$key, $value]);
}

// ── Publisher heartbeat ─────────────────────────────────────────────────

function socialRecordHeartbeat(int $processed, bool $ok, string $source, ?array $counts = null): void
{
    try {
        $row = [
            'last_run_at' => gmdate('Y-m-d H:i:s'),
            'processed' => $processed,
            'ok' => $ok,
            'source' => $source,
        ];
        // Phase 0.4 (2026-12-17): per-run outcome counts, so "ok" is a
        // claim about what the run actually did — attempted /
        // succeeded / failed target tallies plus a machine-readable
        // reason when ok is false (queue_empty, target_failures,
        // run_failed). Callers that pass no counts keep the old shape.
        if ($counts !== null) {
            $row['attempted'] = (int)($counts['attempted'] ?? 0);
            $row['succeeded'] = (int)($counts['succeeded'] ?? 0);
            $row['failed'] = (int)($counts['failed'] ?? 0);
            $row['reason'] = isset($counts['reason']) ? (string)$counts['reason'] : null;
        }
        socialStateSet('publisher_heartbeat', (string)json_encode($row));
    } catch (Throwable $e) {
        // The heartbeat must never fail the run it describes.
        error_log('[social] heartbeat write failed: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Tally a publish run's real target outcomes (Phase 0.4, 2026-12-17).
 *
 * Counts social_post_targets rows touched at or after $sinceUtc (a
 * UTC 'Y-m-d H:i:s' string) by their resulting status: published =
 * succeeded; failed/dead = failed; skipped = legitimately skipped
 * (not an attempt at a platform). attempted = succeeded + failed.
 * This is the single source the heartbeat's ok flag is derived from,
 * replacing the old "attempts counted as successes, ok hardcoded".
 */
function socialRunTally(string $sinceUtc): array
{
    $tally = ['attempted' => 0, 'succeeded' => 0, 'failed' => 0, 'skipped' => 0];
    try {
        $stmt = db()->prepare(
            "SELECT status, COUNT(*) AS n FROM social_post_targets
              WHERE updated_at >= ? GROUP BY status"
        );
        $stmt->execute([$sinceUtc]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $n = (int)$r['n'];
            switch ((string)$r['status']) {
                case 'published':
                    $tally['succeeded'] += $n;
                    break;
                case 'failed':
                case 'dead':
                    $tally['failed'] += $n;
                    break;
                case 'skipped':
                    $tally['skipped'] += $n;
                    break;
            }
        }
    } catch (Throwable $e) {
        error_log('[social] run tally failed: ' . substr($e->getMessage(), 0, 120));
    }
    $tally['attempted'] = $tally['succeeded'] + $tally['failed'];
    return $tally;
}

/**
 * Last-24h per-platform truth for the admin panel (Phase 0.4):
 * published / failed / skipped target counts straight from
 * social_post_targets — the same rows the heartbeat tally reads, so
 * the panel line and the heartbeat can never tell different stories.
 */
function socialLastDayByPlatform(): array
{
    $out = [];
    try {
        $rows = db()->query(
            "SELECT platform, status, COUNT(*) AS n FROM social_post_targets
              WHERE updated_at >= UTC_TIMESTAMP() - INTERVAL 24 HOUR
              GROUP BY platform, status"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $p = (string)$r['platform'];
            $out[$p] ??= ['platform' => $p, 'attempted' => 0, 'published' => 0, 'failed' => 0, 'skipped' => 0];
            $n = (int)$r['n'];
            switch ((string)$r['status']) {
                case 'published':
                    $out[$p]['published'] += $n;
                    $out[$p]['attempted'] += $n;
                    break;
                case 'failed':
                case 'dead':
                    $out[$p]['failed'] += $n;
                    $out[$p]['attempted'] += $n;
                    break;
                case 'skipped':
                    $out[$p]['skipped'] += $n;
                    break;
            }
        }
    } catch (Throwable $e) {
        error_log('[social] last-day tally failed: ' . substr($e->getMessage(), 0, 120));
    }
    return array_values($out);
}

function socialPublisherHeartbeat(): ?array
{
    try {
        $raw = socialStateGet('publisher_heartbeat');
        if ($raw === null || $raw === '') return null;
        $hb = json_decode($raw, true);
        return is_array($hb) && !empty($hb['last_run_at']) ? $hb : null;
    } catch (Throwable $e) {
        error_log('[social] heartbeat read failed: ' . substr($e->getMessage(), 0, 120));
        return null;
    }
}

/** Shape the heartbeat for the admin API. Stale = no run in 15 min. */
function socialHeartbeatPayload(?array $hb, int $now): array
{
    if ($hb === null || empty($hb['last_run_at'])) {
        return ['lastRunAt' => null, 'processed' => 0, 'ok' => false, 'ageSeconds' => null, 'stale' => true];
    }
    $ts = strtotime((string)$hb['last_run_at'] . ' UTC');
    $age = $ts === false ? null : max(0, $now - $ts);
    return [
        'lastRunAt' => (string)$hb['last_run_at'],
        'processed' => (int)($hb['processed'] ?? 0),
        'ok' => !empty($hb['ok']),
        'attempted' => isset($hb['attempted']) ? (int)$hb['attempted'] : null,
        'succeeded' => isset($hb['succeeded']) ? (int)$hb['succeeded'] : null,
        'failed' => isset($hb['failed']) ? (int)$hb['failed'] : null,
        'reason' => isset($hb['reason']) ? (string)$hb['reason'] : null,
        'ageSeconds' => $age,
        'stale' => $age === null || $age > 900,
    ];
}

// ── Watchdog: self-healing retries with backoff, then dead-letter ───────

const SOCIAL_WATCHDOG_MAX_ATTEMPTS = 6;

/** The watchdog attempt cap in force: Settings value, else the constant. */
function socialWatchdogMaxAttempts(): int
{
    try {
        $v = (int)(socialSchedulerSettings()['retry']['maxAttempts'] ?? 0);
        return $v > 0 ? $v : SOCIAL_WATCHDOG_MAX_ATTEMPTS;
    } catch (Throwable) {
        return SOCIAL_WATCHDOG_MAX_ATTEMPTS;
    }
}

/** Delay before watchdog attempt N+1, after N failed attempts (1-based). */
function socialWatchdogBackoffSeconds(int $failedAttempts): int
{
    $table = [1 => 300, 2 => 900, 3 => 1800, 4 => 3600, 5 => 7200];
    return $table[max(1, min(5, $failedAttempts))] ?? 300;
}

/**
 * Bookkeeping after one watchdog publish attempt FAILED: bump the
 * counter, and either schedule the next attempt (exponential backoff)
 * or — at the cap — declare the target dead. Pure: unit-tested.
 */
function socialWatchdogAfterFailure(int $retryAttempts, ?int $maxAttempts = null, ?int $backoffBaseMinutes = null): array
{
    $next = $retryAttempts + 1;
    if ($next >= ($maxAttempts ?? socialWatchdogMaxAttempts())) {
        return ['retry_attempts' => $next, 'dead' => true, 'delay_seconds' => 0];
    }
    $delay = socialWatchdogBackoffSeconds($next);
    // Settings backoff: the panel's base minutes scale the shipped
    // table (base 5 = the table as-is: 5/15/30/60/120 minutes).
    if ($backoffBaseMinutes !== null && $backoffBaseMinutes > 0 && $backoffBaseMinutes !== 5) {
        $delay = (int)round($delay * $backoffBaseMinutes / 5);
    }
    return ['retry_attempts' => $next, 'dead' => false, 'delay_seconds' => $delay];
}

/**
 * May the watchdog touch this target right now? Pure: unit-tested.
 * $target needs status/retry_attempts/next_retry_at/updated_at;
 * $post needs scheduled_at/status. All times are unix timestamps
 * pre-converted by the caller (DB rows arrive as UTC strings).
 */
function socialWatchdogTargetEligible(array $target, array $post, int $now, ?int $maxAttempts = null): bool
{
    if (($post['status'] ?? '') === 'draft') return false;
    $dueRaw = $post['scheduled_at'] ?? $post['created_at'] ?? null;
    $due = !empty($dueRaw) ? strtotime((string)$dueRaw . ' UTC') : false;
    if ($due === false || $due > $now - 900) return false;   // past due > 15 min
    $status = (string)($target['status'] ?? '');
    if ($status === 'publishing') {
        // Only a STALE claim (>20 min — every platform call is bounded
        // well under that) is a stranded run, never a live one.
        $upd = !empty($target['updated_at']) ? strtotime((string)$target['updated_at'] . ' UTC') : false;
        if ($upd === false || $upd > $now - 1200) return false;
    } elseif (!in_array($status, ['pending', 'failed'], true)) {
        return false;   // published / dead / skipped are not watchdog work
    }
    if ((int)($target['retry_attempts'] ?? 0) >= ($maxAttempts ?? socialWatchdogMaxAttempts())) return false;
    $next = !empty($target['next_retry_at']) ? strtotime((string)$target['next_retry_at'] . ' UTC') : false;
    if ($next !== false && $next > $now) return false;       // backoff not yet elapsed
    return true;
}

/**
 * One watchdog pass: find targets that are past due and NOT published
 * but no longer reached by the main due-post selection, and retry
 * them under the backoff/dead-letter bookkeeping. Selection is by
 * TARGET (joined to the post's scheduled time), deliberately NOT by
 * the post's aggregate status — a post whose targets all failed has
 * aggregate 'failed' and the main flow never selects it again; that
 * blind spot is what stranded the 2026-11-22 07:00 Facebook target.
 */
function socialWatchdogSweep(?int $deadline = null): array
{
    $pdo = db();
    // Retry policy from the Settings panel (defaults = shipped values).
    $maxAttempts = socialWatchdogMaxAttempts();
    $backoffBase = (int)(socialSchedulerSettings()['retry']['backoffMinutes'] ?? 5);
    $stmt = $pdo->query(
        "SELECT t.*, COALESCE(p.scheduled_at, p.created_at) AS post_scheduled_at, p.status AS post_status
           FROM social_post_targets t
           JOIN social_posts p ON p.id = t.post_id
          WHERE COALESCE(p.scheduled_at, p.created_at) <= UTC_TIMESTAMP() - INTERVAL 15 MINUTE
            AND p.status NOT IN ('draft', 'cancelled')
            AND p.media_type = 'video'
            AND (t.status IN ('pending', 'failed')
                 OR (t.status = 'publishing' AND t.updated_at <= UTC_TIMESTAMP() - INTERVAL 20 MINUTE))
            AND (t.next_retry_at IS NULL OR t.next_retry_at <= UTC_TIMESTAMP())
            AND t.retry_attempts < " . $maxAttempts . "
          ORDER BY p.scheduled_at ASC LIMIT 10"
    );
    $out = ['scanned' => 0, 'retried' => 0, 'published' => 0, 'dead' => 0];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out['scanned']++;
        if ($deadline !== null && $out['retried'] > 0 && time() >= $deadline) break;
        $post = ['scheduled_at' => $row['post_scheduled_at'], 'status' => $row['post_status']];
        if (!socialWatchdogTargetEligible($row, $post, time(), $maxAttempts)) continue;
        $out['retried']++;
        $result = socialPublishTarget($row);
        if (!empty($result['skipped']) || !empty($result['deferred'])) {
            // Not the watchdog's to book-keep: 'skipped' means another
            // worker won the atomic claim first (this sweep did no
            // work — uncount it); 'deferred' means a Settings gate (a
            // daily cap or a platform pause) parked the target with
            // its next_retry_at already set. Neither may burn a
            // watchdog retry attempt.
            if (!empty($result['skipped'])) $out['retried']--;
            continue;
        }
        if (!empty($result['ok'])) {
            $out['published']++;
            $pdo->prepare('UPDATE social_post_targets SET retry_attempts = 0, next_retry_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?')
                ->execute([$row['id']]);
        } elseif (!empty($result['retry'])) {
            // Soft outcome (platform still processing, e.g. Instagram):
            // not a failure — don't burn a watchdog attempt, just rest
            // the target briefly so the next runs don't hammer it.
            $pdo->prepare('UPDATE social_post_targets SET next_retry_at = UTC_TIMESTAMP() + INTERVAL 5 MINUTE, updated_at = UTC_TIMESTAMP() WHERE id = ?')
                ->execute([$row['id']]);
        } else {
            $d = socialWatchdogAfterFailure((int)$row['retry_attempts'], $maxAttempts, $backoffBase);
            if ($d['dead']) {
                $out['dead']++;
                $pdo->prepare("UPDATE social_post_targets SET status = 'dead', retry_attempts = ?, next_retry_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = ?")
                    ->execute([$d['retry_attempts'], $row['id']]);
            } else {
                $pdo->prepare('UPDATE social_post_targets SET retry_attempts = ?, next_retry_at = UTC_TIMESTAMP() + INTERVAL ? SECOND, updated_at = UTC_TIMESTAMP() WHERE id = ?')
                    ->execute([$d['retry_attempts'], (int)$d['delay_seconds'], $row['id']]);
            }
        }
        socialRecalcPostStatus((string)$row['post_id']);
    }
    return $out;
}

// ── Reconciliation: published on our books = present on the platform ────

/**
 * Definitive "this object does not exist" from the Graph API: error
 * 100/33 ("object with ID … does not exist") or 803 (alias missing).
 * Anything else — token, permission, rate limit — proves nothing and
 * must never flip a target. Pure: unit-tested.
 */
function socialGraphObjectMissing(array $res): bool
{
    $code = (int)($res['json']['error']['code'] ?? 0);
    $sub = (int)($res['json']['error']['error_subcode'] ?? 0);
    if ($code === 100 && $sub === 33) return true;
    if ($code === 803) return true;
    return false;
}

/**
 * YouTube videos.list: a 404, or a 200 whose items list is empty,
 * means the video is gone. Errors (quota/auth) prove nothing.
 */
function socialYouTubeObjectMissing(array $res): bool
{
    if ((int)($res['status'] ?? 0) === 404) return true;
    if ((int)($res['status'] ?? 0) === 200 && isset($res['json']['items']) && is_array($res['json']['items']) && $res['json']['items'] === []) return true;
    return false;
}

/** Reconciliation runs at most once an hour. Pure: unit-tested. */
function socialReconcileDue(?string $lastRunAt, int $now): bool
{
    if ($lastRunAt === null || $lastRunAt === '') return true;
    $ts = strtotime($lastRunAt . ' UTC');
    return $ts === false || ($now - $ts) >= 3300;
}

/**
 * Hourly pass over targets marked published in the last 48h: ask the
 * platform whether the object still exists. If it is definitively
 * gone (deleted on-platform, removed by a moderator), flip the target
 * back to pending with a loud error — the watchdog/main flow then
 * republishes it, and until it does, the admin no longer claims a
 * dead link is live. Facebook + Instagram share the Graph read;
 * YouTube uses videos.list (1 quota unit per call).
 */
function socialReconcileSweep(): array
{
    $out = ['ran' => false, 'checked' => 0, 'missing' => 0];
    if (!socialReconcileDue(socialStateGet('reconcile_last_run_at'), time())) return $out;
    socialStateSet('reconcile_last_run_at', gmdate('Y-m-d H:i:s'));
    $out['ran'] = true;
    $pdo = db();
    $rows = $pdo->query(
        "SELECT * FROM social_post_targets
          WHERE status = 'published' AND platform_post_id IS NOT NULL AND platform_post_id <> ''
            AND published_at >= UTC_TIMESTAMP() - INTERVAL 48 HOUR
          ORDER BY published_at DESC LIMIT 50"
    )->fetchAll(PDO::FETCH_ASSOC);
    $accounts = [];
    $v = socialConfig()['metaGraphVersion'];
    foreach ($rows as $t) {
        $aid = (string)$t['social_account_id'];
        if (!array_key_exists($aid, $accounts)) {
            $stmt = $pdo->prepare('SELECT * FROM social_accounts WHERE id = ? LIMIT 1');
            $stmt->execute([$aid]);
            $accounts[$aid] = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        $account = $accounts[$aid];
        if (!$account) continue;
        $out['checked']++;
        $pid = (string)$t['platform_post_id'];
        $missing = false;
        if ($t['platform'] === 'youtube') {
            $token = socialYouTubeAccessToken($account);
            if (!$token) continue;
            $res = socialHttp('GET', 'https://www.googleapis.com/youtube/v3/videos?part=id&id=' . urlencode($pid), [
                'headers' => ['Authorization: Bearer ' . $token], 'timeout' => 30,
            ]);
            $missing = socialYouTubeObjectMissing($res);
        } else {
            $token = socialAccountToken($account);
            if ($token === '') continue;
            $res = socialHttp('GET', "https://graph.facebook.com/{$v}/" . urlencode($pid) . '?fields=id&access_token=' . urlencode($token), ['timeout' => 30]);
            $missing = socialGraphObjectMissing($res);
        }
        if ($missing) {
            $out['missing']++;
            error_log('[social] reconcile: ' . $t['platform'] . ' object ' . $pid . ' missing on platform — requeued (target ' . $t['id'] . ')');
            // platform_post_id is deliberately NOT cleared: the file-wide
            // invariant is that a stored id is only ever overwritten by a
            // successful publish (the IG resume path status-checks any
            // stashed id and falls through to a fresh container when it
            // is not a live container, so a stale media id is harmless).
            $pdo->prepare(
                "UPDATE social_post_targets
                    SET status = 'pending', platform_url = NULL, published_at = NULL,
                        retry_attempts = 0, next_retry_at = NULL,
                        error = 'Published object missing on platform — requeued for republication.',
                        updated_at = UTC_TIMESTAMP()
                  WHERE id = ?"
            )->execute([$t['id']]);
            socialRecalcPostStatus((string)$t['post_id']);
        }
    }
    return $out;
}
