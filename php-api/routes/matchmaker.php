<?php
// Matchmaker profiles: members can submit profiles for others (family, clients).
// Submissions stay invisible until an admin approves; pending submissions
// older than the admin-set retention window (Settings → Matchmaker
// submissions, default 60 days) are deleted automatically (lazy purge).

function routeMatchmaker(string $method, array $segments): void
{
    // Photo upload for a pending submission. The upload lives under
    // /matchmaker/photo (not /profiles/me/photo) because a submission is a
    // pending JSON payload, not a profile row — the profile-photo endpoint
    // requires a profile and would 409.
    if ($method === 'POST' && ($segments[0] ?? null) === 'photo') {
        matchmakerPhotoUpload();
        return;
    }
    if ($method === 'DELETE' && ($segments[0] ?? null) === 'photo') {
        matchmakerPhotoDelete();
        return;
    }
    // Serves a pending submission's uploaded photo to its owner or an admin.
    if ($method === 'GET' && ($segments[0] ?? null) === 'photo') {
        matchmakerPhotoServe((string)($segments[1] ?? ''), (string)($segments[2] ?? ''));
        return;
    }
    if ($method === 'POST' && ($segments[0] ?? null) === 'confirm' && ($segments[1] ?? null) !== null) {
        matchmakerConfirm((string)$segments[1]);
        return;
    }
    if ($method === 'POST' && ($segments[0] ?? null) === null) {
        matchmakerSubmit();
        return;
    }
    if ($method === 'GET' && ($segments[0] ?? null) === 'mine') {
        matchmakerMine();
        return;
    }
    json(['error' => 'Matchmaker endpoint not found'], 404);
}

// ── Pending-submission photos ─────────────────────────────────────────────
// Uploaded matchmaker photos live under <photo root>/matchmaker/<uid>/<uuid>.<ext>:
// same storage root as profile photos (outside the web root), segregated so a
// pending photo can never be confused with a live member photo. The upload
// endpoint returns the SERVE URL (/api/matchmaker/photo/<uid>/<file>) — never
// the filesystem path — and the submit/delete/replace endpoints resolve that
// URL back to the local file server-side, so the approval path still copies
// a filesystem path into profiles.photo_url verbatim and the existing
// photoServe() serves it unchanged once the profile exists.

// A matchmaker photo is a server-generated file under
// <photo root>/matchmaker/<uid>/<uuid>.<ext>. Anything else (a pasted http
// link, a data: URI, a profile photo path) is not ours to delete or serve.
function matchmakerLocalPhotoPath(string $p): ?string
{
    if (!preg_match('#^/.+/photos/matchmaker/[0-9a-f-]{36}/[0-9a-f-]{36}\.(?:jpg|png|webp)$#', $p)) {
        return null;
    }
    return is_file($p) ? $p : null;
}

// Resolve EITHER form of a matchmaker photo reference to the local file:
// the serve URL (/api/matchmaker/photo/<uid>/<file>) the upload endpoint
// now returns, or a legacy absolute filesystem path stored before that
// change. $ownerUid, when given, must match the file's owner — a member
// can never resolve (and therefore delete or submit) another member's
// photo. Returns null for anything else (pasted http links included).
function matchmakerResolvePhotoLocal(string $p, ?string $ownerUid = null): ?string
{
    $p = trim($p);
    if ($p === '') return null;
    if (preg_match('#^/api/matchmaker/photo/([0-9a-f-]{36})/([0-9a-f-]{36}\.(?:jpg|png|webp))$#', $p, $m)) {
        if ($ownerUid !== null && $m[1] !== $ownerUid) return null;
        $local = photoBaseDir() . '/matchmaker/' . $m[1] . '/' . $m[2];
        return is_file($local) ? $local : null;
    }
    return matchmakerLocalPhotoPath($p);
}

// URL an <img> (or useAuthedImage) can render for a submission's photo:
// pasted links as-is; uploaded files via the authed serve endpoint.
function matchmakerPhotoPreviewUrl(string $photoUrl, string $submittedBy): ?string
{
    $p = trim($photoUrl);
    if ($p === '') {
        return null;
    }
    if (preg_match('#^https?://#i', $p)) {
        return $p;
    }
    // Already a serve URL (e.g. a submission stored before the resolve step
    // ran, or a form holding the upload response): it is renderable as-is.
    if (preg_match('#^/api/matchmaker/photo/[0-9a-f-]{36}/[0-9a-f-]{36}\.(?:jpg|png|webp)$#', $p)) {
        return $p;
    }
    if (!preg_match('#^/.+/photos/matchmaker/([0-9a-f-]{36})/([0-9a-f-]{36}\.(?:jpg|png|webp))$#', $p, $m)) {
        return null;
    }
    if (!is_file($p)) {
        return null;
    }
    return '/api/matchmaker/photo/' . $m[1] . '/' . $m[2];
}

// POST /api/matchmaker/photo — upload a photo for a pending submission.
//
// Mirrors the member photoUpload() validation pipeline step for step:
// multipart read, 5 MB cap, byte-sniffed mime, decode check, pixel cap,
// structural completeness, EXIF strip. The file is written under the
// submitter's matchmaker directory with a server-generated name (the client
// filename is never used). No profile row is needed. The response returns
// the SERVE URL as photo_url — never the filesystem path (2026-11-09: the
// old response leaked the absolute server path) — and the submit endpoint
// resolves that URL back to the local file before storing it, so the
// approval path still copies a filesystem path into profiles.photo_url.
function matchmakerPhotoUpload(): void
{
    $user = requireAuthUser();
    $uid = (string)$user['uid'];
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

    // 4. Write it under the submitter's matchmaker directory.
    $dir = photoBaseDir() . '/matchmaker/' . $uid;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        error_log(sprintf('[api] matchmaker photo mkdir failed for uid=%s', $uid));
        je('Could not save your photo — server storage is not writable.', 500);
    }
    $path = $dir . '/' . uuid() . '.' . $ext;
    if (@file_put_contents($path, $bytes) === false) {
        error_log(sprintf('[api] matchmaker photo write failed path=%s bytes=%d', $path, strlen($bytes)));
        je('Could not save your photo.', 500);
    }

    // 5. A replaced upload leaves its file behind with nothing referencing
    // it. The client sends the previous photo reference — a serve URL, or a
    // legacy filesystem path from an older form — and it is resolved (own
    // files only) before unlinking.
    $prev = trim((string)($_POST['previous_path'] ?? ''));
    if ($prev !== '') {
        $old = matchmakerResolvePhotoLocal($prev, $uid);
        if ($old !== null && $old !== $path) {
            @unlink($old);
        }
    }

    auditLog('matchmaker.photo_uploaded', 'matchmaker_photo', basename($path), ['by' => $uid]);
    $serveUrl = '/api/matchmaker/photo/' . $uid . '/' . basename($path);
    json(['ok' => true, 'photo_url' => $serveUrl, 'preview_url' => $serveUrl], 201);
}

// DELETE /api/matchmaker/photo — remove an uploaded-but-unsubmitted photo
// (the form's Remove button). Accepts the serve URL the upload endpoint
// returns, or a legacy filesystem path. Only the owner's own files, matched
// by the strict server-generated pattern; anything else is not ours to delete.
function matchmakerPhotoDelete(): void
{
    $user = requireAuthUser();
    $body = requestJson();
    $path = trim((string)($body['path'] ?? ''));
    $uid = (string)$user['uid'];
    $local = null;
    if (preg_match('#^/api/matchmaker/photo/([0-9a-f-]{36})/([0-9a-f-]{36}\.(?:jpg|png|webp))$#', $path, $m)) {
        if ($m[1] !== $uid) {
            je('Not found.', 404);
        }
        $candidate = photoBaseDir() . '/matchmaker/' . $m[1] . '/' . $m[2];
        $local = is_file($candidate) ? $candidate : null;
    } elseif (preg_match('#^/.+/photos/matchmaker/([0-9a-f-]{36})/[0-9a-f-]{36}\.(?:jpg|png|webp)$#', $path, $m)) {
        if ($m[1] !== $uid) {
            je('Not found.', 404);
        }
        $local = matchmakerLocalPhotoPath($path);
    } else {
        je('Nothing to remove.', 400);
    }
    if ($local !== null) {
        @unlink($local);
    }
    json(['ok' => true]);
}

// GET /api/matchmaker/photo/:uid/:file — serve a pending submission's photo.
// Owner or admin only; everyone else (including other signed-in members) gets
// the same 404, so the file's existence cannot be probed.
function matchmakerPhotoServe(string $uid, string $file): void
{
    $viewer = requireAuthUser();
    if (!preg_match('/^[0-9a-f-]{36}$/', $uid)
        || !preg_match('/^[0-9a-f-]{36}\.(jpg|png|webp)$/', $file)) {
        je('Not found.', 404);
    }
    $isOwner = (string)($viewer['uid'] ?? '') === $uid;
    // Admin branch re-checks the DB, not the stale isAdmin claim (A-03 sweep).
    if (!$isOwner && !userIsAdmin((string)($viewer['uid'] ?? ''))) {
        je('Not found.', 404);
    }
    $base = realpath(photoBaseDir() . '/matchmaker/' . $uid) ?: '';
    $real = realpath(photoBaseDir() . '/matchmaker/' . $uid . '/' . $file) ?: '';
    if ($real === '' || $base === '' || strncmp($real, $base, strlen($base)) !== 0 || !is_file($real)) {
        je('Not found.', 404);
    }
    $mime = class_exists('finfo')
        ? ((new finfo(FILEINFO_MIME_TYPE))->file($real) ?: 'application/octet-stream')
        : (sniffImageMime((string)@file_get_contents($real, false, null, 0, 16)) ?: 'application/octet-stream');
    $size = filesize($real);
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline');
    readfile($real);
    exit;
}

// Delete pending submissions older than the retention window (admin
// setting matchmaker_retention_days, default 60 — Syed's order,
// 2026-12-09). Runs lazily on every matchmaker read — there is no cron
// on shared hosting. Covers 'pending' AND 'pending-consent': an
// unconfirmed submission is not a live profile, and a stale one must
// not linger with its photo either.
function matchmakerPurgeExpired(): void
{
    $days = siteSettingInt('matchmaker_retention_days', 60, 1, 365);
    try {
        $rows = db()->query(
            "SELECT payload FROM matchmaker_profiles WHERE status IN ('pending', 'pending-consent') AND created_at < DATE_SUB(NOW(), INTERVAL {$days} DAY)"
        )->fetchAll();
        foreach ($rows as $r) {
            $p = json_decode((string)($r['payload'] ?? ''), true) ?: [];
            $local = matchmakerLocalPhotoPath((string)($p['photo_url'] ?? ''));
            if ($local !== null) {
                @unlink($local);
            }
        }
        db()->prepare("DELETE FROM matchmaker_profiles WHERE status IN ('pending', 'pending-consent') AND created_at < DATE_SUB(NOW(), INTERVAL {$days} DAY)")
            ->execute();
    } catch (Throwable) { /* table may not exist yet */ }
}

// POST /api/matchmaker — submit a profile for someone else.
function matchmakerSubmit(): void
{
    $user = requireAuthUser();
    matchmakerPurgeExpired();
    $body = requestJson();

    $name = trim((string)($body['display_name'] ?? $body['name'] ?? ''));
    if ($name === '') {
        je('A name is required.', 400);
    }
    $gender = in_array($body['gender'] ?? '', ['male', 'female'], true) ? $body['gender'] : null;
    // Matchmaker submissions are for female profiles only, whoever submits
    // them. The gate used to check the submitter's role, so a member-role
    // account could submit a male profile straight past the client-side
    // forcing and get a 200.
    if ($gender !== 'female') {
        je('Matchmaker submissions are for female profiles only.', 403);
    }
    // Subject consent (2026-11-10, external-audit fixes): a profile must
    // NOT go live until the person it describes confirms by email. The
    // submission collects their email, stores a consent token, and sits in
    // 'pending-consent' until they tap the confirm link. Admin approve is
    // blocked until then.
    $subjectEmail = strtolower(trim((string)($body['subject_email'] ?? '')));
    if ($subjectEmail === '' || !filter_var($subjectEmail, FILTER_VALIDATE_EMAIL) || strlen($subjectEmail) > 320) {
        je('Enter the email address of the person this profile is for — they must confirm before it can go live.', 400);
    }
    // The form sends the photo as the serve URL the upload endpoint
    // returned (/api/matchmaker/photo/<uid>/<file>). Resolve it back to the
    // local file before storing, so the approval path still copies a
    // filesystem path into profiles.photo_url verbatim. A pasted http(s)
    // link is stored as-is (it is not our file); anything unresolvable is
    // stored as no photo rather than a dangling reference.
    $photoUrlRaw = trim((string)($body['photo_url'] ?? ''));
    $photoUrl = '';
    if ($photoUrlRaw !== '') {
        $resolved = matchmakerResolvePhotoLocal($photoUrlRaw, (string)$user['uid']);
        if ($resolved !== null) {
            $photoUrl = $resolved;
        } elseif (preg_match('#^https?://#i', $photoUrlRaw)) {
            $photoUrl = $photoUrlRaw;
        }
    }
    $payload = [
        'display_name' => $name,
        'age' => isset($body['age']) ? (int)$body['age'] : null,
        'gender' => $gender,
        'city' => trim((string)($body['city'] ?? '')),
        // Canonical country on save (E-01a): "usa"/"United States" → "USA".
        'country' => ProfileService::canonicalCountry(trim((string)($body['country'] ?? ''))) ?? '',
        'bio' => trim((string)($body['bio'] ?? '')),
        'profession' => trim((string)($body['profession'] ?? '')),
        'education_level' => trim((string)($body['education_level'] ?? '')),
        'marital_status' => trim((string)($body['marital_status'] ?? '')),
        'photo_url' => $photoUrl,
        'contact_note' => trim((string)($body['contact_note'] ?? '')),
    ];

    $id = uuid();
    $consentToken = bin2hex(random_bytes(32));
    // Phase 3.3 (critic §1.5): store only the SHA-256 hash (the auth-token
    // pattern) — a DB leak must not yield usable consent links. The raw
    // token exists solely in the confirmation email below.
    // consent_token_hashed=1 marks the row as hash-format (the raw token
    // is itself 64-hex, so format alone cannot distinguish them).
    // The consent_token_hashed column is added by migrateHashCapabilityTokens(),
    // which migrateSchema() runs before routing on the first request after
    // this deploy (index.php) — and this change ships with a schema.sql
    // digest change, so the migration pass is guaranteed to run first.
    db()->prepare('INSERT INTO matchmaker_profiles (id, submitted_by, payload, status, consent_token, consent_email, consent_token_hashed) VALUES (?, ?, ?, ?, ?, ?, 1)')
        ->execute([$id, (string)$user['uid'], json_encode($payload, JSON_UNESCAPED_UNICODE), 'pending-consent', sha256Hex($consentToken), $subjectEmail]);

    // Email the subject a confirm link. No SMS route exists in the codebase,
    // so email is the only confirmation channel (reported as open).
    $submitterName = 'A matchmaker on Shia Rishta';
    try {
        $sn = db()->prepare('SELECT display_name FROM users WHERE id = ? LIMIT 1');
        $sn->execute([(string)$user['uid']]);
        $snRow = $sn->fetch();
        if (!empty($snRow['display_name'])) $submitterName = (string)$snRow['display_name'];
    } catch (Throwable) { /* name is cosmetic — the link still works */ }
    $retentionDays = siteSettingInt('matchmaker_retention_days', 60, 1, 365);
    mailSend([
        'to' => $subjectEmail,
        'subject' => 'Someone submitted a Shia Rishta profile for you — please confirm',
        'text' => "Assalamu Alaikum {$name},\n\n{$submitterName} submitted a marriage profile for you on Shia Rishta (a nikah-first Shia matrimonial platform).\n\nNothing goes live until you confirm. Confirming means an admin will review the profile, and if approved it will appear as a browsable profile on the site. If you did not ask for this, ignore this email — the submission will be deleted automatically after {$retentionDays} days.\n\nConfirm here:\nhttps://shiarishta.com/matchmaker/confirm/{$consentToken}\n\nYou can ask the admin to remove the profile at any time after it is published.",
    ]);

    auditLog('matchmaker.submitted', 'matchmaker_profile', $id, ['name' => $name]);
    json(['ok' => true, 'id' => $id, 'message' => "Submitted. We emailed {$name} to confirm — the profile goes to admin review once they confirm."]);
}

// POST /api/matchmaker/confirm/:token — public. The subject taps the link
// in the consent email; the submission moves from 'pending-consent' to
// 'pending' (admin review). A token is single-use: confirming twice, or
// confirming after the retention purge deleted the row, is a 404.
function matchmakerConfirm(string $token): void
{
    // Phase 3.3 dual-read: match the hash (post-migration rows) OR the
    // raw token (rows written before the migration hashes them in place),
    // so a consent link already sitting in a subject's inbox keeps
    // working across the deploy.
    $stmt = db()->prepare("SELECT id, payload FROM matchmaker_profiles WHERE (consent_token = ? OR consent_token = ?) AND status = 'pending-consent' LIMIT 1");
    $stmt->execute([sha256Hex($token), $token]);
    $row = $stmt->fetch();
    if (!$row) {
        je('This confirmation link is invalid or already used.', 404);
    }
    db()->prepare("UPDATE matchmaker_profiles SET status = 'pending', consent_confirmed_at = NOW() WHERE id = ?")
        ->execute([(string)$row['id']]);
    $p = json_decode((string)$row['payload'], true) ?: [];
    auditLog('matchmaker.consent_confirmed', 'matchmaker_profile', (string)$row['id'], []);
    json(['ok' => true, 'display_name' => (string)($p['display_name'] ?? 'Member')]);
}

// GET /api/matchmaker/mine — my submissions and their status.
function matchmakerMine(): void
{
    $user = requireAuthUser();
    matchmakerPurgeExpired();
    try {
        $rows = db()->prepare("SELECT id, payload, status, consent_email, consent_confirmed_at, created_at, reviewed_at FROM matchmaker_profiles WHERE submitted_by = ? ORDER BY created_at DESC LIMIT 50");
        $rows->execute([(string)$user['uid']]);
        $out = [];
        foreach ($rows->fetchAll() as $r) {
            $p = json_decode((string)$r['payload'], true) ?: [];
            $out[] = [
                'id' => $r['id'],
                'display_name' => $p['display_name'] ?? '',
                'status' => $r['status'],
                // Consent state (2026-11-10): 'pending-consent' means we are
                // still waiting for the subject to confirm by email.
                'consent_email' => $r['consent_email'] ?? null,
                'consent_confirmed_at' => $r['consent_confirmed_at'] ?? null,
                'created_at' => $r['created_at'],
            ];
        }
        json(['ok' => true, 'submissions' => $out]);
    } catch (Throwable) {
        json(['ok' => true, 'submissions' => []]);
    }
}

// ── Admin ────────────────────────────────────────────────────────────────

function routeAdminMatchmaker(string $method, array $segments): void
{
    if ($method === 'GET' && ($segments[0] ?? null) === null) {
        adminMatchmakerQueue();
        return;
    }
    $id = (string)($segments[0] ?? '');
    if ($method === 'POST' && ($segments[1] ?? null) === 'approve' && $id !== '') {
        adminMatchmakerApprove($id);
        return;
    }
    if ($method === 'POST' && ($segments[1] ?? null) === 'reject' && $id !== '') {
        adminMatchmakerReject($id);
        return;
    }
    json(['error' => 'Matchmaker admin endpoint not found'], 404);
}

// GET /api/admin/matchmaker — pending queue (expired auto-purged first).
// Includes 'pending-consent' rows so the admin can see what is waiting on
// the subject — approve is blocked for those until consent lands.
function adminMatchmakerQueue(): void
{
    matchmakerPurgeExpired();
    try {
        $rows = db()->query(
            "SELECT m.id, m.submitted_by, m.payload, m.status, m.consent_email, m.consent_confirmed_at, m.created_at, u.email AS submitter_email
             FROM matchmaker_profiles m LEFT JOIN users u ON u.id = m.submitted_by
             WHERE m.status IN ('pending', 'pending-consent') ORDER BY m.created_at ASC LIMIT 100"
        )->fetchAll();
    } catch (Throwable) {
        json(['ok' => true, 'queue' => []]);
        return;
    }
    $out = [];
    foreach ($rows as $r) {
        $payload = json_decode((string)$r['payload'], true) ?: [];
        $out[] = [
            'id' => $r['id'],
            'payload' => $payload,
            'submitter_email' => $r['submitter_email'] ?? '',
            'status' => $r['status'],
            'consent_email' => $r['consent_email'] ?? null,
            'consent_confirmed_at' => $r['consent_confirmed_at'] ?? null,
            'created_at' => $r['created_at'],
            // Renderable photo for review: pasted links as-is, uploaded files
            // via the authed serve endpoint (null when there is no photo).
            'photo_preview' => matchmakerPhotoPreviewUrl((string)($payload['photo_url'] ?? ''), (string)$r['submitted_by']),
            // Days left before automatic deletion.
            'expires_in_days' => max(0, siteSettingInt('matchmaker_retention_days', 60, 1, 365) - (int)floor((time() - strtotime((string)$r['created_at'])) / 86400)),
        ];
    }
    json(['ok' => true, 'queue' => $out]);
}

// POST /api/admin/matchmaker/:id/approve — publish as a browsable profile.
function adminMatchmakerApprove(string $id): void
{
    $admin = requireAdminUser();
    $stmt = db()->prepare("SELECT * FROM matchmaker_profiles WHERE id = ? AND status IN ('pending', 'pending-consent') LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        je('Submission not found or already reviewed.', 404);
    }
    // Subject consent gate (2026-11-10): a submission the subject has not
    // confirmed cannot be approved, whatever the admin clicks.
    if ((string)$row['status'] === 'pending-consent') {
        je('This submission is awaiting the subject\'s confirmation — it cannot be approved yet.', 409);
    }
    $p = json_decode((string)$row['payload'], true) ?: [];

    $profileId = uuid();
    try {
        db()->prepare(
            'INSERT INTO profiles (user_id, display_name, age, gender, city, country, bio, profession, education_level, marital_status, photo_url, is_matchmaker, matchmaker_by, seeking_gender) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
        )->execute([
            $profileId,
            (string)($p['display_name'] ?? 'Member'),
            $p['age'] ?? null,
            $p['gender'] ?? null,
            $p['city'] ?? null,
            $p['country'] ?? null,
            $p['bio'] ?? null,
            $p['profession'] ?? null,
            $p['education_level'] ?? null,
            $p['marital_status'] ?? null,
            $p['photo_url'] ?? null,
            (string)$row['submitted_by'],
            // A matchmaker profile seeks the opposite gender of the person listed.
            ($p['gender'] ?? '') === 'male' ? 'female' : (($p['gender'] ?? '') === 'female' ? 'male' : null),
        ]);
    } catch (Throwable $e) {
        je('Could not publish the profile.', 500);
    }

    db()->prepare("UPDATE matchmaker_profiles SET status = 'approved', reviewed_at = NOW(), reviewed_by = ? WHERE id = ?")
        ->execute([(string)($admin['uid'] ?? $admin['id'] ?? ''), $id]);

    auditLog('matchmaker.approved', 'matchmaker_profile', $id, ['profile_id' => $profileId]);
    json(['ok' => true, 'profile_id' => $profileId]);
}

// POST /api/admin/matchmaker/:id/reject — decline (deleted, not kept).
function adminMatchmakerReject(string $id): void
{
    $admin = requireAdminUser();
    $body = requestJson();
    $reason = trim((string)($body['reason'] ?? ''));
    $stmt = db()->prepare("SELECT payload FROM matchmaker_profiles WHERE id = ? AND status IN ('pending', 'pending-consent') LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        je('Submission not found or already reviewed.', 404);
    }
    // A rejected upload leaves its file behind with nothing referencing it.
    $p = json_decode((string)($row['payload'] ?? ''), true) ?: [];
    $local = matchmakerLocalPhotoPath((string)($p['photo_url'] ?? ''));
    if ($local !== null) {
        @unlink($local);
    }
    db()->prepare('DELETE FROM matchmaker_profiles WHERE id = ?')->execute([$id]);
    auditLog('matchmaker.rejected', 'matchmaker_profile', $id, ['reason' => $reason]);
    json(['ok' => true]);
}
