<?php
// Account management routes.
// DELETE /users/me — full data wipe (transactional, irreversible).
// PUT    /users/me — change display name and/or email.

declare(strict_types=1);

function routeUsers(string $method, array $segments): void
{
    $id = $segments[0] ?? null;
    // Public one-click unsubscribe from recovery/nudge mail (2026-12-14).
    // The HMAC token in the link is the credential; no session needed —
    // a member who cannot log in must still be able to stop the mail.
    if ($method === 'GET' && $id === 'unsubscribe') { userUnsubscribe(); return; }
    if ($id !== 'me') {
        json(['error' => 'Users endpoint not found'], 404);
    }
    if ($method === 'POST' && ($segments[1] ?? '') === 'pause') { userPauseMe(); return; }
    // Draft clear must match BEFORE the bare DELETE below — that one is
    // account deletion and would otherwise swallow /me/draft.
    if ($method === 'DELETE' && ($segments[1] ?? '') === 'draft') { userDeleteDraft(); return; }
    if ($method === 'DELETE') { userDeleteMe(); return; }
    // Draft save must match BEFORE the bare PUT below — with the bare PUT
    // first, /me/draft was swallowed by userUpdateMe (which returns a user
    // object, so the client believed the save worked) and the server draft
    // was never stored at all: GET draft always read null (2026-12-16).
    if ($method === 'PUT' && ($segments[1] ?? '') === 'draft') { userPutDraft(); return; }
    if ($method === 'PUT')     { userUpdateMe(); return; }
    if ($method === 'POST' && ($segments[1] ?? '') === 'role') { userSetRole(); return; }
    if ($method === 'GET' && ($segments[1] ?? '') === 'completeness') { userCompleteness(); return; }
    if ($method === 'GET' && ($segments[1] ?? '') === 'draft') { userGetDraft(); return; }

    json(['error' => 'Users endpoint not found'], 404);
}

// POST /api/users/me/role — set the account type chosen after signup.
// Only member/guardian/matchmaker are allowed; admins are unaffected.
function userSetRole(): void
{
    $user = requireAuthUser();
    $body = requestJson();
    $role = trim((string)($body['role'] ?? ''));
    if (!in_array($role, ['member', 'guardian', 'matchmaker'], true)) {
        je('Invalid role.', 400);
    }
    // Never allow self-promotion to admin through this endpoint.
    db()->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, (string)$user['uid']]);
    json(['ok' => true, 'role' => $role]);
}

function userDeleteMe(): void
{
    $user = requireAuthUser();
    $uid = (string)$user['uid'];
    $body = requestJson();
    $pdo = db();

    try {
        $pdo->beginTransaction();
        // Feedback FIRST, inside the same transaction: the identity snapshot
        // reads the rows this transaction is about to delete.
        recordDeletionFeedback($pdo, $uid, $body);
        // Delete in dependency order. Explicit deletes stay correct even
        // where foreign keys are not declared with cascades.
        $pdo->prepare('DELETE FROM messages WHERE sender_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM conversations WHERE user_a = ? OR user_b = ?')->execute([$uid, $uid]);
        $pdo->prepare('DELETE FROM interests WHERE from_user_id = ? OR to_user_id = ?')->execute([$uid, $uid]);
        $pdo->prepare('DELETE FROM blocks WHERE blocker_id = ? OR blocked_id = ?')->execute([$uid, $uid]);
        $pdo->prepare('DELETE FROM reports WHERE reporter_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM wali_links WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM verifications WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM profiles WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    json(['ok' => true]);
}

function userMeShape(array $row): array
{
    return [
        'uid' => (string)$row['id'],
        'email' => (string)$row['email'],
        'displayName' => (string)$row['display_name'],
        'emailVerified' => (bool)$row['email_verified'],
        'needsDob' => array_key_exists('date_of_birth', $row) ? empty($row['date_of_birth']) : false,
    ];
}

function userUpdateMe(): void
{
    $user = requireAuthUser();
    $uid = (string)$user['uid'];
    $b = requestJson();
    $pdo = db();

    $stmt = $pdo->prepare('SELECT id, email, display_name, email_verified, date_of_birth FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$uid]);
    $row = $stmt->fetch();
    if (!$row) {
        je('Account not found.', 404);
    }

    $updates = [];
    $params = [];
    $displayName = array_key_exists('displayName', $b) ? trim((string)$b['displayName']) : null;
    $email = array_key_exists('email', $b) ? strtolower(trim((string)$b['email'])) : null;

    if ($displayName !== null) {
        $len = mb_strlen($displayName);
        if ($len < 2 || $len > 60) {
            je('Display name must be 2–60 characters.', 400);
        }
        // Duplicate display name guard (2026-11-15, Batch A): renaming
        // onto another member's exact name is impersonation — reject it.
        // Keeping your own name (any case) is never a conflict.
        if (strtolower($displayName) !== strtolower((string)$row['display_name']) && displayNameTaken($displayName, $uid)) {
            je('That display name is already in use. Please choose a slightly different name so members are not confused with someone else.', 409);
        }
        $updates[] = 'display_name = ?';
        $params[] = $displayName;
    }

    if ($email !== null) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            je('Enter a valid email address.', 400);
        }
        // Constant-shape check: the query only asks "is this taken by someone
        // else", never whether any account exists for it.
        $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1');
        $dup->execute([$email, $uid]);
        if ($dup->fetch()) {
            je('An account with this email already exists.', 409);
        }
        if ($email !== strtolower((string)$row['email'])) {
            $updates[] = 'email = ?';
            $params[] = $email;
            // A new email must be re-verified before messaging unlocks again.
            $updates[] = 'email_verified = 0';
        }
    }

    // Matched status (2026-12-14): member-declared outcome. Setting it
    // back to 'looking' clears the stamp; matched/paused stamp matched_at.
    if (array_key_exists('matchedStatus', $b)) {
        $ms = trim((string)$b['matchedStatus']);
        if (!in_array($ms, ['looking', 'matched_here', 'matched_elsewhere', 'paused'], true)) {
            je('Invalid matchedStatus.', 400);
        }
        try {
            $pdo->prepare('UPDATE users SET matched_status = ?, matched_at = ' . ($ms === 'looking' ? 'NULL' : 'UTC_TIMESTAMP()') . ' WHERE id = ?')
                ->execute([$ms, $uid]);
        } catch (Throwable $e) {
            error_log('[api] matched-status not recorded: ' . substr($e->getMessage(), 0, 120));
            je('Matched status is not available yet.', 503);
        }
        if ($displayName === null && $email === null) {
            json(['ok' => true, 'matchedStatus' => $ms]);
        }
    }

    $emailChanged = $email !== null && $email !== strtolower((string)$row['email']);

    if (empty($updates)) {
        json(userMeShape($row));
    }

    $params[] = $uid;
    $pdo->prepare('UPDATE users SET ' . implode(', ', $updates) . ' WHERE id = ?')
        ->execute($params);

    // Keep the public profile name in sync — the profile row is what other
    // members see, and the two must never disagree.
    if ($displayName !== null) {
        $pdo->prepare('UPDATE profiles SET display_name = ? WHERE user_id = ?')
            ->execute([$displayName, $uid]);
    }

    $verifyUrl = null;
    if ($emailChanged) {
        // Address changed: links mailed to the old address must die.
        $verifyToken = issueVerificationToken($uid, true);
        $verifyUrl = 'https://shiarishta.com/verify/' . $verifyToken;
        if (mailEnabled()) {
            mailSend([
                'to' => $email,
                'subject' => 'Verify your new Shia Rishta email',
                'text' => "Assalamu Alaikum {$displayName},\n\nYou changed your account email. Confirm it to keep your account fully active:\n{$verifyUrl}\n\nThis link expires in 72 hours.",
            ]);
        }
    }

    $stmt->execute([$uid]);
    $out = userMeShape($stmt->fetch());

    // Explicit devMode stopgap: SMTP comes later; until then the UI can surface
    // the verification link directly.
    if ($verifyUrl !== null && !mailEnabled()) {
        $out['devMode'] = true;
        $out['verifyUrl'] = $verifyUrl;
    }

    json($out);
}

// GET /api/users/me/completeness — profile completion % + what's missing.
// Used by the dashboard recovery banner and the "finish in 2 minutes" flow.
// Never blocks: an incomplete profile is a normal state, not an error.
function userCompleteness(): void
{
    $user = requireAuthUser();
    $uid = $user['uid'];

    $uRow = db()->prepare('SELECT email_verified FROM users WHERE id = ? LIMIT 1');
    $uRow->execute([$uid]);
    $u = $uRow->fetch();
    if (!$u) { json(['error' => 'User not found'], 404); }

    $pRow = db()->prepare('SELECT visibility, is_verified, verified_kind, city, country, bio, about_family, photo_url, education_field, education_institution, employer, residency_status, build, hobbies, convert_status, pref_age_min, pref_age_max, pref_height_min_cm, pref_height_max_cm, pref_education, pref_location, pref_must_haves, onboarding_draft FROM profiles WHERE user_id = ? LIMIT 1');
    $pRow->execute([$uid]);
    $p = $pRow->fetch() ?: [];

    // Round-2 fix (item 3): snapshot the RAW profile row before the
    // draft merge below. Browse reads the profile row ONLY — a value
    // that exists solely in the wizard draft is not in browse — so the
    // `visible` verdict further down is computed from this snapshot,
    // never from the merged row. (Percent and checklist keep using the
    // merged row: they measure the member's progress, draft included;
    // `visible` states a fact about the live site, where only the
    // saved row exists.)
    $rawProfile = $p;

    // Effective state = profile + wizard draft merged (Dec 18 fix batch,
    // item 2). The dashboard checklist read ONLY the profile row while
    // the wizard held the member's answers in the draft, so it showed
    // "Write a short bio ○" and "Add education, work and interests ○"
    // for work the member had already done — while the % (same endpoint)
    // happened to agree with the wizard, making the screen contradict
    // itself. The wizard's own state IS profile+draft merged (its
    // prefill does exactly this), so completeness now merges the same
    // way: a draft value fills a field only when the profile field is
    // empty. (The wizard also writes through to the profile
    // continuously since this batch — the merge is the guarantee that
    // the two can never disagree again, whichever store is ahead.)
    if (!empty($p['onboarding_draft'])) {
        $draft = json_decode((string)$p['onboarding_draft'], true);
        $d = is_array($draft) && is_array($draft['data'] ?? null) ? $draft['data'] : [];
        if ($d) {
            $fillText = static function (string $profileKey, string $draftKey) use (&$p, $d): void {
                if (trim((string)($p[$profileKey] ?? '')) === '' && trim((string)($d[$draftKey] ?? '')) !== '') {
                    $p[$profileKey] = (string)$d[$draftKey];
                }
            };
            $fillText('city', 'city');
            $fillText('country', 'country');
            $fillText('bio', 'bio');
            $fillText('education_field', 'educationField');
            $fillText('education_institution', 'educationInstitution');
            $fillText('employer', 'employer');
            $fillText('residency_status', 'residencyStatus');
            $fillText('build', 'build');
            $fillText('convert_status', 'convertStatus');
            $fillText('pref_education', 'prefEducation');
            $fillText('pref_location', 'prefLocation');
            $fillText('pref_must_haves', 'prefMustHaves');
            if (trim((string)($p['hobbies'] ?? '')) === '') {
                $hobbies = is_array($d['hobbies'] ?? null) ? array_filter(array_map('strval', $d['hobbies'])) : [];
                if (trim((string)($d['hobbiesOther'] ?? '')) !== '') $hobbies[] = (string)$d['hobbiesOther'];
                if ($hobbies) $p['hobbies'] = implode(', ', $hobbies);
            }
            foreach (['pref_age_min' => 'prefAgeMin', 'pref_age_max' => 'prefAgeMax'] as $profileKey => $draftKey) {
                if (($p[$profileKey] ?? null) === null && trim((string)($d[$draftKey] ?? '')) !== '' && is_numeric($d[$draftKey])) {
                    $p[$profileKey] = (int)$d[$draftKey];
                }
            }
        }
    }
    unset($p['onboarding_draft']);

    $missing = [];
    if (!(int)$u['email_verified']) $missing[] = 'email';
    if (empty($p['city']) || empty($p['country'])) $missing[] = 'location';
    if (empty($p['bio']) && empty($p['about_family'])) $missing[] = 'bio';
    if (empty($p['photo_url'])) $missing[] = 'photo';
    // Depth (2026-11-10): at least 3 of the 7 new detail fields filled.
    $depthFilled = count(array_filter([
        trim((string)($p['education_field'] ?? '')),
        trim((string)($p['education_institution'] ?? '')),
        trim((string)($p['employer'] ?? '')),
        trim((string)($p['residency_status'] ?? '')),
        trim((string)($p['build'] ?? '')),
        trim((string)($p['hobbies'] ?? '')),
        trim((string)($p['convert_status'] ?? '')),
    ]));
    if ($depthFilled < 3) $missing[] = 'depth';
    // Preferences: any of the 7 partner-preference fields set.
    $prefsSet = ($p['pref_age_min'] ?? null) !== null
        || ($p['pref_age_max'] ?? null) !== null
        || ($p['pref_height_min_cm'] ?? null) !== null
        || ($p['pref_height_max_cm'] ?? null) !== null
        || trim((string)($p['pref_education'] ?? '')) !== ''
        || trim((string)($p['pref_location'] ?? '')) !== ''
        || trim((string)($p['pref_must_haves'] ?? '')) !== '';
    if (!$prefsSet) $missing[] = 'preferences';

    // Weights (2026-11-10): email 20, location 20, bio 20, photo 10, depth
    // 15, preferences 15 = 100. The old weights were email 25 / location
    // 30 / bio 30 / photo 15 — the Dashboard banner comment still said so.
    $weights = ['email' => 20, 'location' => 20, 'bio' => 20, 'photo' => 10, 'depth' => 15, 'preferences' => 15];
    $pct = 100;
    foreach ($missing as $m) $pct -= $weights[$m];

    $next = null;
    if (in_array('email', $missing, true)) $next = 'email';
    elseif (in_array('location', $missing, true)) $next = 'location';
    elseif (in_array('bio', $missing, true)) $next = 'bio';
    elseif (in_array('photo', $missing, true)) $next = 'photo';
    elseif (in_array('depth', $missing, true)) $next = 'depth';
    elseif (in_array('preferences', $missing, true)) $next = 'preferences';

    $labels = [
        'email' => 'Verify your email',
        'location' => 'Add city and country',
        'bio' => 'Write a short bio',
        'photo' => 'Add a photo (you control who sees it)',
        'depth' => 'Add education, work and interests',
        'preferences' => 'Say what you are looking for',
    ];
    $checklist = [];
    foreach ($labels as $key => $label) {
        $checklist[] = ['key' => $key, 'label' => $label, 'done' => !in_array($key, $missing, true)];
    }
    // Visible status: ONE rule, the same predicate browse uses (Phase
    // 1.4). Browse hides a profile only when it is private OR when city
    // AND country AND bio AND about_family are ALL empty
    // (profileIsUnfinished, lib/db.php — the exact rule in
    // routes/profiles.php). The old completeness rule additionally
    // required location AND bio separately, so a member with a city but
    // no bio was told "not visible" while browse was showing them.
    $visibility = (string)($rawProfile['visibility'] ?? 'members');
    $visible = $visibility !== 'private' && !profileIsUnfinished($rawProfile);
    // The hint is generated from the ACTUAL missing fields under that
    // rule — never a canned guess. Round-2 fix (item 3): read from the
    // RAW row ($rawProfile), not the draft-merged $p — the merged row
    // claimed "visible in browse" for a profile whose saved row was
    // still empty (everything sat in the wizard draft), while browse
    // itself showed nothing.
    $missingForVisibility = [];
    foreach (['city' => 'a city', 'country' => 'a country', 'bio' => 'a short bio', 'about_family' => 'a line about your family'] as $f => $label) {
        if (trim((string)($rawProfile[$f] ?? '')) === '') $missingForVisibility[] = $label;
    }
    $visibleReason = $visible
        ? 'Your profile is visible in browse.'
        : ($visibility === 'private'
            ? 'Your profile is private — only you can see it. Change it in Settings → Privacy.'
            : 'Your profile is not in browse yet — add any one of ' . implode(', ', $missingForVisibility) . ' to be seen.');
    json([
        'ok' => true,
        'percent' => $pct,
        'complete' => empty($missing),
        'emailVerified' => (bool)(int)$u['email_verified'],
        'missing' => $missing,
        'nextStep' => $next,
        'checklist' => $checklist,
        'visible' => $visible,
        'visibleReason' => $visibleReason,
        // Phase 2.2 (D3): capability gates + copy generated from the
        // same function the API enforces (lib/member_gates.php). The
        // wizard banner, dashboard banner, verify-pending page and the
        // Publish button all render THESE strings — no per-page copy.
        'gates' => memberGates((bool)(int)$u['email_verified'], siteSettingBool('interest_require_verified', false)),
        'trust' => [
            'email' => (bool)(int)$u['email_verified'],
            'photo' => !empty($p['photo_url']),
            'verifiedKind' => (string)($p['verified_kind'] ?? 'none'),
            'isVerified' => !empty($p['is_verified']),
        ],
    ]);
}

// GET /api/users/me/draft — server-side onboarding draft (2026-10-24).
// Replaces localStorage-only drafts so a member can resume from any device.
function userGetDraft(): void
{
    $user = requireAuthUser();
    $row = db()->prepare('SELECT onboarding_draft FROM profiles WHERE user_id = ? LIMIT 1');
    $row->execute([$user['uid']]);
    $p = $row->fetch();
    $draft = null;
    if ($p && !empty($p['onboarding_draft'])) {
        $draft = json_decode($p['onboarding_draft'], true);
    }
    json(['ok' => true, 'draft' => $draft]);
}

// PUT /api/users/me/draft — save onboarding draft to the server.
function userPutDraft(): void
{
    $user = requireAuthUser();
    $body = requestJson();
    $draft = $body['draft'] ?? null;
    if (!is_array($draft)) { je('Draft must be an object.', 400); }
    // Cap size: drafts are form answers, never large blobs.
    $encoded = json_encode($draft);
    if (strlen($encoded) > 20000) { je('Draft too large.', 400); }
    db()->prepare('UPDATE profiles SET onboarding_draft = ? WHERE user_id = ?')
        ->execute([$encoded, $user['uid']]);
    json(['ok' => true]);
}

// DELETE /api/users/me/draft — clear the server-side onboarding draft.
// Called when a member's profile is published (wizard publish, and the
// /profile entry gate when it finds a live profile): a stale draft must
// never resurrect over a live profile (2026-12-16).
function userDeleteDraft(): void
{
    $user = requireAuthUser();
    db()->prepare('UPDATE profiles SET onboarding_draft = NULL WHERE user_id = ?')
        ->execute([$user['uid']]);
    json(['ok' => true]);
}

// GET /api/users/unsubscribe?u=<id>&t=<hmac> — stop recovery/nudge mail.
// Plain-text HTML answer (the click comes from an inbox, not the SPA).
// Idempotent: re-clicking an old link keeps the member unsubscribed.
function userUnsubscribe(): void
{
    $uid = trim((string)($_GET['u'] ?? ''));
    $token = trim((string)($_GET['t'] ?? ''));
    $expected = $uid !== '' ? memberUnsubscribeToken($uid) : '';
    $ok = $expected !== '' && $token !== '' && hash_equals($expected, $token);
    if ($ok) {
        try {
            db()->prepare('UPDATE users SET email_unsubscribed_at = COALESCE(email_unsubscribed_at, UTC_TIMESTAMP()) WHERE id = ?')
                ->execute([$uid]);
        } catch (Throwable $e) {
            // Column not migrated yet: say so honestly instead of
            // claiming a state we did not record.
            error_log('[api] unsubscribe not recorded: ' . substr($e->getMessage(), 0, 120));
            $ok = false;
        }
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $msg = $ok
        ? 'You are unsubscribed. You will not receive reminder emails from Shia Rishta any more. Account and match emails you asked for are unaffected.'
        : 'That unsubscribe link is not valid. If you keep receiving reminders, contact support@shiarishta.com.';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Shia Rishta</title></head>'
        . '<body style="font-family:system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem">'
        . '<h1 style="font-size:1.25rem">Shia Rishta</h1><p>' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p><a href="https://shiarishta.com">Back to shiarishta.com</a></p></body></html>';
    exit;
}

// POST /api/users/me/pause { reason, detail } — pause instead of delete
// (2026-12-14). Hides the profile (visibility=private), stamps the
// matched status the reason implies, and records the reason as a PAUSE
// row (kind='pause'), never as a deletion. Fully reversible in Settings.
function userPauseMe(): void
{
    $user = requireAuthUser();
    $uid = (string)$user['uid'];
    $body = requestJson();
    $reason = trim((string)($body['reason'] ?? ''));
    $matchedByReason = [
        'found_match_here' => 'matched_here',
        'found_match_elsewhere' => 'matched_elsewhere',
    ];
    $matched = $matchedByReason[$reason] ?? 'paused';
    $pdo = db();
    try {
        $pdo->prepare('UPDATE profiles SET visibility = ? WHERE user_id = ?')->execute(['private', $uid]);
    } catch (Throwable) { /* no profile row yet — nothing to hide */ }
    try {
        $pdo->prepare('UPDATE users SET matched_status = ?, matched_at = UTC_TIMESTAMP() WHERE id = ?')
            ->execute([$matched, $uid]);
    } catch (Throwable $e) {
        error_log('[api] pause matched-status not recorded: ' . substr($e->getMessage(), 0, 120));
    }
    recordDeletionFeedback($pdo, $uid, [
        'kind' => 'pause',
        'reason' => $reason,
        'detail' => (string)($body['detail'] ?? ''),
    ]);
    json(['ok' => true, 'paused' => true, 'matchedStatus' => $matched]);
}
