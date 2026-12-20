<?php
// PDO connection (MariaDB/MySQL, utf8mb4, UTC session) + shared route helpers.

// Guarded so an offline test harness can supply its own db() before including
// this file. Without the guard, every test that wanted to exercise visibleProfile()
// or mutualInterest() had to reach into this file — which is why those two
// functions had no coverage at all.
if (!function_exists('db')) {
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = (int)(getenv('DB_PORT') ?: 3306);
    $db   = getenv('DB_NAME') ?: 'shiarishta';
    $user = getenv('DB_USER') ?: 'root';
    $pass = getenv('DB_PASSWORD') ?: '';

    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $db);
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    // Store every timestamp as UTC so NOW() matches gmdate() in PHP.
    $pdo->exec("SET time_zone = '+00:00'");

    return $pdo;
}
}

// Test-shell predicates live in their own file: lib/db.php declares
// requestJson()/sanitizeText(), which every test harness stubs itself, so
// requiring db.php from a probe is a fatal redeclare. The matching rules are
// the part with real bug potential, so they get tested directly.
require_once __DIR__ . '/test_shell_patterns.php';
// Phase 1 canonical member/blog/verification helpers live in their own
// file (pure + db()-only functions) so offline test harnesses that stub
// db() can load them without including this file's request helpers.
require_once __DIR__ . '/member_predicates.php';
// Phase 2.2 (D3): the capability gates + their generated copy. Pure
// function file, same harness-loadable pattern as member_predicates.
require_once __DIR__ . '/member_gates.php';

function requestJson(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    // Node's express.json({limit:'2mb'}) rejects oversized bodies too.
    if (strlen($raw) > 2_000_000) {
        je('Payload too large.', 413);
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        je('Invalid JSON body.', 400);
    }
    return $data;
}

function currentUser(): ?array
{
    $token = hbearer();
    if ($token === null) {
        return null;
    }

    try {
        return jwtVerify($token, jwtSecret());
    } catch (Throwable) {
        return null;
    }
}

function requireAuthUser(): array
{
    $user = currentUser();
    if ($user === null) {
        je('Authentication required', 401);
    }
    // Signed-out tokens stay signed out (2026-11-11): logout denylists the
    // token's hash until its expiry, because the JWT signature alone would
    // otherwise keep it valid for days. Runtime-resolved like touchSession
    // below (lib/sessions.php loads after this file) and failure-tolerant —
    // a denylist error can never lock members out.
    if (function_exists('tokenIsRevoked') && tokenIsRevoked()) {
        je('Authentication required', 401);
    }
    // Refresh last_seen for the Security tab's session list. Runtime-resolved
    // (lib/sessions.php loads after this file) — guarded so a stripped deploy
    // can never brick authentication.
    if (function_exists('touchSession')) {
        touchSession();
    }
    return $user;
}

// Admin status always comes from the DB — the same stale-claim rule roleOf()
// (routes/drafts.php) already applies to role: the isAdmin JWT claim would
// keep granting admin until token expiry (default 7 days) after a demotion,
// and would deny a freshly promoted admin until re-login. One indexed PK
// lookup per admin request; per-request only, never cached across requests.
// Fail closed: a missing row or a DB error denies admin (audit A-03).
function userIsAdmin(string $userId): bool
{
    if ($userId === '') {
        return false;
    }
    $stmt = db()->prepare('SELECT is_admin FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return !empty($row['is_admin']);
}

function requireAdminUser(): array
{
    $user = requireAuthUser();
    if (!userIsAdmin((string)($user['uid'] ?? ''))) {
        je('Admin access required', 403);
    }
    // The gate passed on the DB row, so the returned payload's claim is made
    // truthful even when the token's claim was stale in the other direction.
    $user['isAdmin'] = true;
    return $user;
}

function sanitizeText(?string $value, int $max = 2000): string
{
    $value = trim((string)($value ?? ''));
    if (mb_strlen($value) > $max) {
        $value = mb_substr($value, 0, $max);
    }
    return $value;
}

// Session payload — exact Node sessionOf() shape: {uid,email,displayName,isAdmin,emailVerified}.
function makeMemberSession(array $row): array
{
    return [
        'uid' => (string)($row['id'] ?? ''),
        'email' => (string)($row['email'] ?? ''),
        'displayName' => (string)($row['display_name'] ?? ''),
        'isAdmin' => (bool)($row['is_admin'] ?? false),
        'emailVerified' => (bool)($row['email_verified'] ?? false),
        // Social signups created before their DOB step carry a NULL
        // date_of_birth (2026-11-16: DOB moved to right after sign-in).
        // The client locks such members to /auth/dob until it is set.
        'needsDob' => array_key_exists('date_of_birth', $row) ? empty($row['date_of_birth']) : false,
        'role' => (string)($row['role'] ?? 'member'),
    ];
}

/**
 * True when BOTH members have expressed interest — i.e. they have matched.
 *
 * This is the single definition of "matched", used by private-profile access,
 * photo access, starting a conversation and sending a message. It used to be
 * inlined in one place and absent from another, which is how "matched" quietly
 * came to mean two different things.
 *
 * It used to live in routes/messages.php — a *route* file — while being called
 * from lib/db.php and routes/profiles.php. That worked only because index.php
 * happened to require messages.php last, and it made the function untestable:
 * every probe that exercised visibleProfile() had to fake a database to get
 * past a "call to undefined function". Now it sits beside its callers, so the
 * privacy rules that depend on it are finally reachable in a test.
 */
function mutualInterest(string $a, string $b): bool
{
    $stmt = db()->prepare(
        'SELECT 1 FROM interests
          WHERE (from_user_id = ? AND to_user_id = ?) OR (from_user_id = ? AND to_user_id = ?)
          LIMIT 2'
    );
    $stmt->execute([$a, $b, $b, $a]);
    // Two distinct rows is what makes it mutual; one row is a one-sided interest.
    return count($stmt->fetchAll()) === 2;
}

/**
 * GET /api/profiles/stats — honest community numbers for the landing page.
 *
 * The critique that this product had no social proof was right, and the obvious
 * "fix" — hardcode "12,000 families joined" — is exactly the fabrication this
 * project refuses to ship. So these numbers are counted from the live database,
 * with the same test-shell filter the browse listing uses, and the UI is
 * designed to read well whether the answer is 13 or 13,000.
 *
 * Deliberately absent: any estimate, growth projection or rounded-up figure.
 * Only counts that can be recomputed by hand from the database.
 *
 * Public and unauthenticated, because its entire purpose is to be visible to a
 * first-time visitor. It exposes aggregates only — no names, no ids, no city
 * breakdown beyond a top-N list of city names that members chose to publish.
 */
function profilesStats(): void
{
    // Phase 6.1: the homepage's first paint waits on this endpoint, and it
    // ran the full roster scan on every hit. It joins the guest browse
    // cache (routes/profiles.php, 60s file cache, anonymous only) — the
    // payload is pure aggregates, identical for every guest. Signed-in
    // requests bypass it, as with every other guest-cached endpoint.
    $guestCache = function_exists('guestBrowseCacheFile')
        ? guestBrowseCacheFile('stats', currentUser() === null)
        : null;
    if ($guestCache !== null) guestBrowseCacheServe($guestCache);
    // Same roster as the browse list: test accounts (is_test = 1) never
    // count — the browse SQL excludes them, and browsable must equal the
    // browse total or the homepage and the directory disagree again
    // (2026-11-09 P0 follow-up: stats said 187, browse said 185 — two
    // lingering is_test accounts with real-looking names).
    // Public roster (Syed's order, 2026-12-18 — REVERTS the Phase 1.1
    // real-member predicate on this PUBLIC surface): the homepage count
    // is the full member roster a visitor can browse — every profile
    // except test accounts and QA pattern shells. Seeded and admin
    // profiles count here, exactly as they did before Phase 1; the
    // canonical real-member predicate still governs the ADMIN surfaces,
    // where the panel keeps its own honest real-member numbers.
    $rows = db()->query(
        "SELECT display_name, city, country, bio, about_family, visibility, block_unverified, is_blocked
           FROM profiles
          WHERE (is_blocked = 0 OR (blocked_until IS NOT NULL AND blocked_until <= NOW()))
            AND user_id NOT IN (SELECT id FROM users WHERE is_test = 1)"
    )->fetchAll();
    // Negate. array_filter KEEPS rows whose callback returns TRUE, and
    // isTestShellRow() returns true FOR THE SHELLS — so passing it straight
    // through would count 48 QA shells as "members" and report the top cities as
    // "TEST PROFILE FOR QA — please ignore." and "DATA-09 City". That shipped
    // once before on the browse listing, so it is asserted in the test suite now.
    $real = array_values(array_filter($rows, static fn(array $r): bool => !isTestShellRow($r)));

    // Private members still count as members — they are real people who chose
    // not to be browsable. Hiding them from the count would understate the
    // community, which is the opposite of the honesty this endpoint is for.
    $cities = [];
    foreach ($real as $r) {
        $city = trim((string)($r['city'] ?? ''));
        if ($city !== '') $cities[$city] = ($cities[$city] ?? 0) + 1;
    }
    arsort($cities);

    // Phase 1.2: the one verification-count function (real members only,
    // named sub-counts). `verified` keeps its historic meaning — members
    // with an approved identity document (selfie or ID) — now filtered.
    $vc = verificationCounts();
    $verified = $vc['documentVerified'];

    // Browsable (2026-11-09, P0 batch): the count a signed-out visitor
    // actually sees in /profiles — not private, not unfinished, not
    // restricted to verified members. The homepage, the featured section
    // and the browse page all show THIS number now, so the three can never
    // disagree again (199 vs 100 vs 98 was three different denominators:
    // all members, page length, page length). `members` stays in the
    // response for the admin/analytics view: private and unfinished members
    // are real people and still count as members of the community.
    $browsable = 0;
    foreach ($real as $r) {
        if ((string)($r['visibility'] ?? 'members') === 'private') continue;
        if (!empty($r['block_unverified'])) continue;
        if (profileIsUnfinished($r)) continue;
        $browsable++;
    }

    // Test shells hidden from browse — ONE definition (2026-11-11 sweep
    // fix), shared with adminHealth(): a profile browse hides for test
    // reasons, i.e. its owner account is flagged is_test OR the profile
    // matches the shared shell patterns (isTestShellRow). The two counters
    // previously counted pattern-shells over different universes — this
    // endpoint excluded is_test owners first (7) while admin health did
    // not (50) — so the site quoted two different numbers for one thing.
    $shellRows = db()->query(
        'SELECT p.display_name, p.city, p.profession, u.is_test AS owner_test
           FROM profiles p LEFT JOIN users u ON u.id = p.user_id'
    )->fetchAll();
    $shellsHidden = 0;
    foreach ($shellRows as $r) {
        if (!empty($r['owner_test']) || isTestShellRow($r)) $shellsHidden++;
    }

    $payload = [
        'members' => count($real),
        'browsable' => $browsable,
        'cities' => count($cities),
        'verified' => $verified,
        // Named sub-counts (Phase 1.2) so no surface has to guess what
        // "verified" means: emailVerified / photoVerified / idVerified.
        'verification' => $vc,
        // Names only — a city label a member published themselves.
        'topCities' => array_slice(array_keys($cities), 0, 6),
        'testShellsHidden' => $shellsHidden,
    ];
    if ($guestCache !== null) guestBrowseCacheStore($guestCache, $payload);
    json($payload);
}

// A moderation block is active when is_blocked is set AND (it is permanent —
// blocked_until NULL — or the expiry is still in the future). Temporary
// restrictions lapse automatically; every read path must use this instead of
// checking is_blocked alone.
function blockIsActive(array $row): bool
{
    if (empty($row['is_blocked'])) return false;
    $until = (string)($row['blocked_until'] ?? '');
    if ($until === '') return true; // permanent
    return strtotime($until) > time();
}

// The member's own moderation-block row when a block is ACTIVE, else null.
// Login and /auth/me surface the state (the UI must be able to say WHY
// actions fail), and requireNotBlocked() below enforces it on writes.
function memberBlockState(string $userId): ?array
{
    $stmt = db()->prepare('SELECT is_blocked, blocked_until FROM profiles WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row || !blockIsActive($row)) return null;
    return $row;
}

// Gate for member WRITE actions while moderation-blocked (2026-11-11
// sweep fix): a blocked member used to keep full API access — only their
// profile was hidden. They can still sign in (to appeal a report or
// delete their account — those paths deliberately do NOT call this),
// but interests, messages, profile publishing and community posting
// return 403 with the reason stated.
function requireNotBlocked(array $user): void
{
    if (memberBlockState((string)$user['uid']) !== null) {
        je('Your account is blocked by the moderation team, so this action is not available. You can still sign in, appeal a report, or delete your account.', 403);
    }
}

// User-to-user block (2026-11-09, P0 batch): a row in `blocks` in EITHER
// direction hides both members' profiles from each other and stops interest
// and messaging. The moderation `is_blocked` flag above is a different thing
// (admin action against one account); this is a member action against another.
function isBlockedBetween(string $a, string $b): bool
{
    if ($a === '' || $b === '' || $a === $b) return false;
    $stmt = db()->prepare('SELECT 1 FROM blocks WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?) LIMIT 1');
    $stmt->execute([$a, $b, $b, $a]);
    return (bool)$stmt->fetch();
}

// Which side of a block is the blocker, for an honest 403 message: a member
// who blocked someone hears their own action named; a member who was blocked
// hears only that the profile is unavailable.
function didBlock(string $blocker, string $blocked): bool
{
    if ($blocker === '' || $blocked === '') return false;
    $stmt = db()->prepare('SELECT 1 FROM blocks WHERE blocker_id = ? AND blocked_id = ? LIMIT 1');
    $stmt->execute([$blocker, $blocked]);
    return (bool)$stmt->fetch();
}

// Duplicate display names (2026-11-15, Batch A P1): two members sharing
// one exact display name is an impersonation vector — a member can dress
// up as another member (same name, similar photo) and be
// indistinguishable in browse, interests and messages. Registration,
// account rename and profile save all reject a name another account
// already uses (case-insensitive, trimmed). The member's own current
// name is never a conflict ($excludeUid). Usernames stay the unique
// handle; this guards the human-visible name too.
function displayNameTaken(string $name, ?string $excludeUid = null): bool
{
    $name = trim($name);
    if ($name === '') return false;
    try {
        if ($excludeUid !== null && $excludeUid !== '') {
            $stmt = db()->prepare('SELECT 1 FROM users WHERE LOWER(TRIM(display_name)) = LOWER(?) AND id <> ? LIMIT 1');
            $stmt->execute([$name, $excludeUid]);
        } else {
            $stmt = db()->prepare('SELECT 1 FROM users WHERE LOWER(TRIM(display_name)) = LOWER(?) LIMIT 1');
            $stmt->execute([$name]);
        }
        return (bool)$stmt->fetch();
    } catch (Throwable) {
        return false; // a lookup failure must never block a signup
    }
}

// Mute (2026-11-15, Batch A P1): ONE-WAY and silent, unlike blocks. The
// muter stops seeing the muted member in browse and stops receiving
// notifications from them; the muted member is never told and loses no
// access of their own. Failure-tolerant like the block helpers: a missing
// mutes table (unmigrated DB) reads as "not muted", never a 500.
function isMutedBy(string $muter, string $muted): bool
{
    if ($muter === '' || $muted === '' || $muter === $muted) return false;
    try {
        $stmt = db()->prepare('SELECT 1 FROM mutes WHERE muter_id = ? AND muted_id = ? LIMIT 1');
        $stmt->execute([$muter, $muted]);
        return (bool)$stmt->fetch();
    } catch (Throwable) {
        return false;
    }
}

// The full muted-id set for a viewer (browse filtering runs once per list,
// not once per row). Returns [] on any failure.
function mutedIdsFor(string $muter): array
{
    if ($muter === '') return [];
    try {
        $stmt = db()->prepare('SELECT muted_id FROM mutes WHERE muter_id = ?');
        $stmt->execute([$muter]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Throwable) {
        return [];
    }
}

// Whether a signed-in viewer's email is verified. The JWT carries no
// emailVerified claim, so this reads users once per request (static cache —
// visibleProfile() runs once per row in a list, and must not N+1 the query).
function viewerIsEmailVerified(?array $viewer): bool
{
    static $cache = [];
    $uid = (string)($viewer['uid'] ?? '');
    if ($uid === '') return false;
    if (!array_key_exists($uid, $cache)) {
        try {
            $stmt = db()->prepare('SELECT email_verified FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$uid]);
            $row = $stmt->fetch();
            $cache[$uid] = !empty($row['email_verified']);
        } catch (Throwable) {
            $cache[$uid] = false;
        }
    }
    return $cache[$uid];
}

// ── Photo Control Centre (2026-12-14) ───────────────────────────────────────
// Per-person photo reveals: the owner grants ONE signed-in member temporary
// access to her photo, whatever the general tier says (including 'private').
// The grant is the more specific consent, so it also overrides
// block_unverified for that person — but never a block, never a paused
// (private-visibility) profile, and never a seeded profile. Revoke/expiry
// take effect on the very next serve, like every other tier check.

// Owner ids this viewer currently holds an active reveal for. Loaded once
// per viewer per request (visibleProfile runs per row in lists — no N+1).
// Pre-migration (table absent) reads as no grants, never a 500.
function photoRevealOwnerIds(string $viewerId): array
{
    static $cache = [];
    if ($viewerId === '') return [];
    if (!array_key_exists($viewerId, $cache)) {
        try {
            $stmt = db()->prepare(
                'SELECT owner_id FROM photo_reveals
                  WHERE viewer_id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP()'
            );
            $stmt->execute([$viewerId]);
            $cache[$viewerId] = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable) {
            $cache[$viewerId] = [];
        }
    }
    return $cache[$viewerId];
}

function photoRevealActive(string $ownerId, string $viewerId): bool
{
    if ($ownerId === '' || $viewerId === '' || $ownerId === $viewerId) return false;
    return in_array($ownerId, photoRevealOwnerIds($viewerId), true);
}

/**
 * Pure photo-entitlement decision, shared by photoServe() and the probe.
 * Returns ['allowed' => bool, 'via' => ?string, 'signIn' => bool]:
 * via is owner|public|members|mutual|reveal; signIn marks the 401 case
 * (anonymous viewer, tier needs an account) vs the plain 404.
 */
function photoAccessDecision(
    string $tier,
    bool $isOwner,
    bool $viewerSignedIn,
    bool $isMutual,
    bool $hasReveal,
    bool $profilePrivate,
    bool $pairBlocked,
    bool $blockUnverifiedApplies
): array {
    if ($isOwner) return ['allowed' => true, 'via' => 'owner', 'signIn' => false];
    // A paused/hidden profile serves its photo to nobody — reveals pause
    // with it, so one-tap hide really hides.
    if ($profilePrivate) return ['allowed' => false, 'via' => null, 'signIn' => false];
    if ($pairBlocked) return ['allowed' => false, 'via' => null, 'signIn' => false];
    if ($hasReveal && $viewerSignedIn) return ['allowed' => true, 'via' => 'reveal', 'signIn' => false];
    if ($blockUnverifiedApplies) return ['allowed' => false, 'via' => null, 'signIn' => false];
    // Private tier (Syed's rule, 2026-12-15): the photo is blurred for
    // everyone (photoBlurServe), but the CLEAR photo opens for a match —
    // mutual interest is the owner's standing consent, one rung below an
    // explicit reveal grant (handled above).
    if ($tier === 'private') {
        return ($viewerSignedIn && $isMutual)
            ? ['allowed' => true, 'via' => 'mutual', 'signIn' => false]
            : ['allowed' => false, 'via' => null, 'signIn' => false];
    }
    if ($tier === 'public') return ['allowed' => true, 'via' => 'public', 'signIn' => false];
    if ($tier === 'members') {
        return $viewerSignedIn
            ? ['allowed' => true, 'via' => 'members', 'signIn' => false]
            : ['allowed' => false, 'via' => null, 'signIn' => true];
    }
    // Legacy restricted tiers ('request'/'match'): mutual interest only.
    if (!$viewerSignedIn) return ['allowed' => false, 'via' => null, 'signIn' => true];
    return $isMutual
        ? ['allowed' => true, 'via' => 'mutual', 'signIn' => false]
        : ['allowed' => false, 'via' => null, 'signIn' => false];
}

// Record a signed-in photo view for the owner's audit log, deduped to one
// row per viewer per hour (a browse grid re-serves the same photo many
// times; the owner wants who/when, not a flood). Best-effort: a missing
// table or any failure never blocks the photo itself. Anonymous public
// views carry no identity and are not logged.
function photoAccessLog(string $ownerId, string $viewerId, string $via): void
{
    if ($ownerId === '' || $viewerId === '' || $ownerId === $viewerId) return;
    try {
        db()->prepare(
            'INSERT INTO photo_access_log (owner_id, viewer_id, via)
             SELECT ?, ?, ?
              WHERE NOT EXISTS (
                SELECT 1 FROM photo_access_log
                 WHERE owner_id = ? AND viewer_id = ?
                   AND created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR)
              )'
        )->execute([$ownerId, $viewerId, $via, $ownerId, $viewerId]);
    } catch (Throwable) {
        // Audit is best-effort; pre-migration this is a no-op.
    }
}

// Last-active tracking (2026-11-10): updated on login + profile/chat
// writes only — never a per-request write, or every browse would be a write
// storm on shared hosting. Best-effort: a failure here must never fail the
// request it rides on (the column may not exist on an unmigrated database).
function touchLastActive(string $uid): void
{
    if ($uid === '') return;
    try {
        db()->prepare('UPDATE users SET last_active_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$uid]);
    } catch (Throwable) {
        // Observability only.
    }
}

// Stored datetimes are UTC ('Y-m-d H:i:s', written by UTC_TIMESTAMP()),
// but this host's PHP default timezone is not UTC — a bare strtotime()
// reads them as local wall time and shifts the instant by the offset
// (2026-12-18: presence showed a member "online" ~5h after her real last
// activity, and lastActiveIso re-emitted the shifted instant). Parse
// naive stored strings as UTC, explicitly.
function utcStrtotime($ts)
{
    if ($ts === null || $ts === '') return false;
    $s = trim((string)$ts);
    if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $s)) {
        $s = str_replace('T', ' ', $s) . ' UTC';
    }
    return strtotime($s);
}

// Honest activity bucket — never an exact timestamp, never fake precision.
// NULL (never recorded) returns null so the UI shows nothing rather than
// claiming a member is inactive.
function lastActiveLabel($ts): ?string
{
    if ($ts === null || $ts === '') return null;
    $t = utcStrtotime($ts);
    if ($t === false) return null;
    $age = time() - $t;
    if ($age < 0) $age = 0; // clock skew — never claim the future
    if ($age < 86400) return 'today';
    if ($age < 7 * 86400) return 'this week';
    return 'over a week ago';
}

// Raw last-active instant (2026-11-11): the ISO-8601 UTC form of the SAME
// timestamp lastActiveLabel() buckets, parsed the same way it parses it, so
// clients can render the actual date ("Last seen 8 Nov 2026") in the
// viewer's own timezone. NULL stays null — no recorded activity, no label.
function lastActiveIso($ts): ?string
{
    if ($ts === null || $ts === '') return null;
    $t = utcStrtotime($ts);
    if ($t === false) return null;
    return gmdate('Y-m-d\TH:i:s\Z', $t);
}

// Presence for matches (2026-12-17, Syed's order): online status and last
// seen are visible ONLY to the owner and to mutual matches, and only while
// the admin toggle (presence_matches_enabled, default ON) is on. Never for
// seeded profiles — a synthetic account must not perform activity it never
// had. 'online' = activity inside 5 minutes; the exact instant rides along
// so each client renders it in the viewer's own timezone.
function presenceFor(?array $viewer, string $ownerId, $lastActiveAt, bool $ownerSeeded = false): ?array
{
    if ($ownerSeeded || !$viewer || empty($viewer['uid']) || $ownerId === '') return null;
    // Admin presence is never shown (2026-12-20, Syed's order): an admin
    // account's online state / last seen is hidden from EVERYONE — matches
    // and guests alike, no exceptions. Checked at this single choke point
    // so the inbox list, the thread view and the profile payload all agree.
    static $adminCache = [];
    if (!array_key_exists($ownerId, $adminCache)) {
        try {
            $st = db()->prepare('SELECT is_admin FROM users WHERE id = ? LIMIT 1');
            $st->execute([$ownerId]);
            $row = $st->fetch();
            $adminCache[$ownerId] = !empty($row['is_admin']);
        } catch (Throwable) {
            $adminCache[$ownerId] = false;
        }
    }
    if ($adminCache[$ownerId]) return null;
    if (function_exists('siteSettingBool') && !siteSettingBool('presence_matches_enabled', true)) return null;
    $viewerId = (string)$viewer['uid'];
    if ($viewerId !== $ownerId && !mutualInterest($viewerId, $ownerId)) return null;
    if ($lastActiveAt === null || $lastActiveAt === '') return null;
    $t = utcStrtotime($lastActiveAt);
    if ($t === false) return null;
    $age = max(0, time() - $t);
    $state = $age < 300 ? 'online' : ($age < 86400 ? 'today' : ($age < 7 * 86400 ? 'week' : 'earlier'));
    return ['state' => $state, 'lastActiveAt' => lastActiveIso($lastActiveAt)];
}

// Last-active SQL (2026-11-10, fallback): the recorded login/activity
// timestamp (users.last_active_at) always wins. When it is NULL — every
// member whose activity predates the tracking column — fall back to the
// member's own real signals: the latest message they sent, the latest
// interest they sent, and their profile's updated_at; the newest of the
// three is the honest last-activity moment. REAL members only, mirroring
// the analytics definition of real: seeded profiles never gain a value
// (their updated_at moves when the seeder runs — deriving "active" from
// it would fabricate a person's presence), and neither do test accounts,
// demo/sample profiles, or user-less matchmaker profiles. The expression
// is selected AS last_active_at so visibleProfile() needs no change.
// Aliases: profiles p, users u.
function lastActiveSql(): string
{
    return "COALESCE(u.last_active_at, CASE WHEN u.id IS NOT NULL"
        . " AND COALESCE(u.is_test, 0) = 0"
        . " AND COALESCE(p.is_seeded, 0) = 0"
        . " AND COALESCE(p.is_demo, 0) = 0"
        . " AND u.email NOT LIKE 'seeded-%@shiarishta.com'"
        . " THEN (SELECT MAX(s.ts) FROM ("
        . "SELECT MAX(m.created_at) AS ts FROM messages m WHERE m.sender_id = p.user_id"
        . " UNION ALL SELECT MAX(i.created_at) AS ts FROM interests i WHERE i.from_user_id = p.user_id"
        . " UNION ALL SELECT p.updated_at AS ts"
        . ") s) END)";
}

// Hide-any-field (2026-11-09): profiles.hidden_fields holds a JSON array of
// payload keys the member wants hidden from other viewers. DISPLAY-ONLY —
// the stored values stay in the row, so server-side matching and browse
// filters keep using them. The owner always sees their own full profile (and
// gets the list back as `hiddenFields` so Settings can render the toggles);
// anyone else sees the field omitted entirely, indistinguishable from a
// field the member never filled in. The guardian's name/email are never in
// a payload at all, so there is nothing to hide there.
function applyHiddenFields(array $payload, array $row, bool $isOwner): array
{
    $raw = (string)($row['hidden_fields'] ?? '');
    $hidden = $raw === '' ? [] : json_decode($raw, true);
    if (!is_array($hidden)) $hidden = [];
    $hidden = array_values(array_unique(array_map('strval', $hidden)));
    // Last login is never hideable (Syed's explicit order, 2026-11-10): it
    // is a fact about the account, not a profile detail. 'lastActive' is
    // out of the profileUpdate() allowlist, and a value stored before the
    // rule (or sent by a hand-crafted client) has no effect here either.
    $hidden = array_values(array_diff($hidden, ['lastActive', 'lastActiveAt']));
    if ($isOwner) {
        $payload['hiddenFields'] = $hidden;
        return $payload;
    }
    foreach ($hidden as $key) {
        unset($payload[$key]);
    }
    return $payload;
}

// Notification-preference defaults (2026-11-09) — the Settings toggles as
// the member sees them before ever touching one. Kept here (not in the
// NotificationService class) so any entry point that loads lib/db.php can
// read them; NotificationService::defaultPrefs() returns this same array.
function notificationPrefsDefaults(): array
{
    return [
        'emailMessages' => true,
        'emailMatches' => true,
        'emailInterests' => true,
        'emailWeeklyDigest' => true,
        'pushMessages' => true,
        'pushMatches' => false,
        'pushProfileViews' => false,
    ];
}

// Stored prefs merged over the defaults, for the owner's own payload only.
// Anyone else never sees them — visibleProfile() adds this to the owner
// branch alone.
function notificationPrefsPayload(array $row): array
{
    $prefs = notificationPrefsDefaults();
    $stored = (string)($row['notification_prefs'] ?? '');
    if ($stored !== '') {
        $decoded = json_decode($stored, true);
        if (is_array($decoded)) {
            foreach (array_keys($prefs) as $k) {
                if (array_key_exists($k, $decoded)) {
                    $prefs[$k] = !empty($decoded[$k]);
                }
            }
        }
    }
    return $prefs;
}

// Node's visibleProfile(): privacy tiers + blocks enforced here, not in the UI.
// $viewer is the decoded JWT (or null). Returns null when the row must be hidden.
function visibleProfile(array $row, ?array $viewer): ?array
{
    if (blockIsActive($row)) {
        return null;
    }
    $ownerId = (string)($row['user_id'] ?? $row['id'] ?? '');
    $isOwner = $viewer !== null && (string)$viewer['uid'] === $ownerId;
    // Mutual interest unlocks private profiles — matches can see each other.
    $isMutual = $viewer !== null && !$isOwner
        && mutualInterest((string)$viewer['uid'], $ownerId);
    // Matches-only presence (2026-12-17): computed once, used by the detail
    // payload below; the card payload deliberately never carries it.
    $presence = presenceFor($viewer, $ownerId, $row['last_active_at'] ?? null, !empty($row['is_seeded']));
    // Photo reveal grant (2026-12-14): the owner's explicit per-person
    // consent. It unlocks the photo (below) and overrides block_unverified
    // for that person, but never a private/paused profile or a block.
    $hasReveal = $viewer !== null && !$isOwner
        && photoRevealActive($ownerId, (string)$viewer['uid']);
    if (($row['visibility'] ?? 'members') === 'private' && !$isOwner && !$isMutual) {
        return null;
    }
    // User block (2026-11-09, P0 batch): a block in either direction hides
    // both profiles from each other. The owner always sees their own profile.
    // Anonymous visitors have no identity to block against, so this only
    // applies to signed-in viewers.
    if (!$isOwner && $viewer !== null && isBlockedBetween((string)$viewer['uid'], $ownerId)) {
        return null;
    }
    // "Block unverified members" (2026-11-09, P0 batch): an owner who turned
    // it on is invisible to anyone whose email is not verified — including
    // signed-out visitors, who are unverified by definition.
    if (!$isOwner && !$hasReveal && !empty($row['block_unverified'])) {
        if ($viewer === null || !viewerIsEmailVerified($viewer)) {
            return null;
        }
    }
    $isAnonymous = $viewer === null;

    // Seeded profiles carry NO photo or video (Syed's rule, 2026-11-23):
    // the seeder's pool images read as AI-generated and repeat across
    // profiles, so a seeded profile presents exactly like a real member who
    // never uploaded one. Every payload built below reads photo_url /
    // video_url, so blanking them here covers both branches and every
    // caller; photoServe() enforces the same rule for direct URLs.
    if (!empty($row['is_seeded'])) {
        $row['photo_url'] = '';
        $row['video_url'] = '';
    }

    // ── Anonymous visitors ────────────────────────────────────────────────────
    // Members here do not need an account to read a profile or see a public
    // photo. The previous behaviour hid everything behind a "sign up to view"
    // wall, which meant the browse pages had nothing to show and search traffic
    // bounced. A member's own settings still decide what is hidden: only
    // `private` hides the profile; photos are tiered, and a locked photo
    // shows its blurred derivative — never the original — to everyone
    // without clear access (2026-12-15: the private tier included).
    // Messaging stays gated — see messages.php, which requires a mutual match.
    if ($isAnonymous) {
        $tier = (string)($row['photos_visibility'] ?? 'members');
        $photosLocked = $tier !== 'public';
        return applyHiddenFields([
            'id' => $ownerId,
            'displayName' => $row['display_name'] ?? null,
            'age' => $row['age'] ?? null,
            'gender' => $row['gender'] ?? null,
            'seekingGender' => $row['seeking_gender'] ?? null,
            'city' => $row['city'] ?? null,
            'country' => $row['country'] ?? null,
            'sect' => $row['sect'] ?? null,
            'profession' => $row['profession'] ?? null,
            'bio' => $row['bio'] ?? null,
            'expectations' => $row['expectations'] ?? null,
            'aboutFamily' => $row['about_family'] ?? null,
            'is_verified' => (bool)($row['is_verified'] ?? false),
            'verified_kind' => (string)($row['verified_kind'] ?? 'none'),
            'isDemo' => (bool)($row['is_demo'] ?? false),
            'visibility' => $row['visibility'] ?? 'members',
            // Guardian management only — the guardian's name/email are NEVER
            // exposed here; only the fact the profile is guardian-managed.
            'managementMode' => !empty($row['management_mode']) ? (string)$row['management_mode'] : null,
            // Matchmaker origin (2026-11-09): an admin-approved matchmaker
            // submission is browsable but has no member behind it. Browsers
            // must be able to tell it apart from a personal profile, so the
            // origin travels in every payload — anonymous included.
            'isMatchmaker' => !empty($row['is_matchmaker']),
            // First Connections (2026-11-11): the member opted in to being
            // suggested to new members as a first connection. A consent
            // flag the member controls — shown as a badge, never inferred
            // from activity.
            'openToIntroductions' => !empty($row['open_to_intros']),
            'username' => $row['username'] ?? null,
            'religiosity' => $row['religiosity'] ?? null,
            'educationLevel' => $row['education_level'] ?? null,
            // Marja' is owner-only (2026-11-09): the value is never sent to
            // another viewer — not even as null — so it cannot be read from
            // the payload. The owner still receives their own (their biodata
            // document and edit form need it); admin reads it directly.
            ...(($isOwner || !empty($row['marja_visible'])) ? ['marja' => $row['marja'] ?? null] : []),
            'marjaVisible' => !empty($row['marja_visible']),
            'syedStatus' => $row['syed_status'] ?? null,
            'prayer' => $row['prayer'] ?? null,
            'modesty' => $row['modesty'] ?? null,
            'diet' => $row['diet'] ?? null,
            'languages' => $row['languages'] ?? null,
            // Guest payload trim (2026-11-24 audit B-04 remainder, Phase 4):
            // citizenships, incomeRange/incomeCurrency, educationInstitution,
            // employer and the exact lastActiveAt instant are NOT sent to
            // anonymous visitors — they were harvestable in bulk from a public
            // endpoint by anyone, signed in or not. Signed-in viewers and the
            // owner still receive them in the branch below; guests keep the
            // coarse lastActive label so cards can still show freshness.
            'ethnicity' => $row['ethnicity'] ?? null,
            'subEthnicity' => $row['sub_ethnicity'] ?? null,
            'maritalStatus' => $row['marital_status'] ?? null,
            'children' => $row['children'] ?? null,
            'childrenPlans' => $row['children_plans'] ?? null,
            'relocation' => $row['relocation'] ?? null,
            'familyInvolvement' => $row['family_involvement'] ?? null,
            'heightCm' => isset($row['height_cm']) && $row['height_cm'] !== null ? (int)$row['height_cm'] : null,
            'timeline' => $row['timeline'] ?? null,
            // Profile depth (2026-11-10): education detail, residency,
            // build, hobbies, convert status, partner preferences.
            // Display-only hiding via hidden_fields applies in
            // applyHiddenFields() below — the stored values stay usable
            // for matching and filters. (educationInstitution and employer
            // moved to signed-in-only in the Phase 4 guest trim above.)
            'hobbies' => $row['hobbies'] ?? null,
            // Last active (2026-11-10): 'today' / 'this week' / 'over a week
            // ago' / null (never recorded — shown as nothing). The raw
            // lastActiveAt instant (2026-11-11) is signed-in-only after the
            // Phase 4 guest trim — guests get the coarse label, not a
            // harvestable activity timestamp.
            'lastActive' => lastActiveLabel($row['last_active_at'] ?? null),
            'photosVisibility' => $tier,
            'photosLocked' => $photosLocked,
            'photo' => ($photosLocked || (string)($row['photo_url'] ?? '') === '')
                ? null
                : '/api/profiles/' . $ownerId . '/photo',
            // Blurred preview (2026-11-29, Syed's order — Shaadi-style):
            // when the photo is locked for this viewer, the card shows a
            // heavily blurred DERIVATIVE of the real photo instead of a
            // monogram — a real person is visibly there, but the detail
            // is destroyed server-side (photoBlurServe), never hidden by
            // CSS over the original. Since 2026-12-15 the 'private' tier
            // gets the blur too (Syed's rule): private now means "blurred
            // for everyone — clear only for people you approve or match
            // with", not "nobody sees anything".
            'photoBlur' => ($photosLocked && (string)($row['photo_url'] ?? '') !== '')
                ? '/api/profiles/' . $ownerId . '/photo-blur'
                : null,
            // Photo focal point (2026-11-29): the member's own
            // drag-to-position choice from the photo editor, as
            // percentages. Renderers use it as the cover-crop anchor;
            // null = automatic (face-biased 50% 30% default).
            'photoFocus' => ((string)($row['photo_url'] ?? '') !== '' && ($row['photo_focus_x'] ?? null) !== null && ($row['photo_focus_y'] ?? null) !== null)
                ? ['x' => (int)$row['photo_focus_x'], 'y' => (int)$row['photo_focus_y']]
                : null,
            // Profile video (2026-11-10): same tier gating as the photo —
            // the same $photosLocked decides it, so a video URL is never
            // handed out to a viewer who would 404 on it.
            'video' => ($photosLocked || (string)($row['video_url'] ?? '') === '')
                ? null
                : '/api/profiles/' . $ownerId . '/video',
        ], $row, $isOwner);
    }

    if (($row['visibility'] ?? 'members') === 'public' || isset($viewer['uid']) || $isOwner) {
        $photosVisibility = (string)($row['photos_visibility'] ?? 'members');
        // Per-tier entitlement (2026-11-09; Syed's decision — option A — and
        // the repo's own visibility test, admin-routing-test.php:768): a
        // non-owner sees the photo for a public tier (anyone), for the
        // 'members' tier when signed in, for a legacy restricted tier
        // ('request'/'match') only with a mutual interest, and for the
        // 'private' tier only with a mutual interest (a match) or a reveal
        // grant (2026-12-15). photoServe() enforces the same rule, so a
        // payload URL never 404s for a viewer the payload says may see it.
        if ($isOwner || $photosVisibility === 'public') {
            $photosLocked = false;
        } elseif ($photosVisibility === 'members') {
            // This branch is reached only by signed-in viewers (anonymous
            // returns above), so a signed-in member sees a members-tier
            // photo; the $viewer check keeps the rule true if the branch
            // is ever reached signed-out.
            $photosLocked = $viewer === null;
        } elseif ($photosVisibility === 'private') {
            // Private tier (2026-12-15): clear only for a match (mutual
            // interest) or a reveal grant (applied just below); everyone
            // else is offered the blurred derivative via photoBlur.
            $photosLocked = !$isMutual;
        } else {
            // Legacy restricted tiers ('request'/'match'): mutual interest only.
            $photosLocked = !$isMutual;
        }
        // Video follows the tier alone — a photo reveal grant is consent
        // for the photo, not silently for the video too. videoServe still
        // treats the 'private' tier as never, so a match unlocking the
        // PHOTO must not advertise a video URL that would 404.
        $videoLocked = $photosLocked || (!$isOwner && $photosVisibility === 'private');
        if ($hasReveal) {
            $photosLocked = false;
        }
        // A private/paused profile serves its photo to nobody (photoServe
        // enforces this even for mutuals and reveal holders), so the
        // payload must not advertise a URL that would 404.
        if (!$isOwner && ($row['visibility'] ?? 'members') === 'private') {
            $photosLocked = true;
            $videoLocked = true;
        }
        return applyHiddenFields([
            'id' => $ownerId,
            'displayName' => $row['display_name'] ?? null,
            'age' => $row['age'] ?? null,
            'gender' => $row['gender'] ?? null,
            'seekingGender' => $row['seeking_gender'] ?? null,
            'city' => $row['city'] ?? null,
            'country' => $row['country'] ?? null,
            'sect' => $row['sect'] ?? null,
            'profession' => $row['profession'] ?? null,
            'bio' => $row['bio'] ?? null,
            'expectations' => $row['expectations'] ?? null,
            'aboutFamily' => $row['about_family'] ?? null,
            'is_verified' => (bool)($row['is_verified'] ?? false),
            'verified_kind' => (string)($row['verified_kind'] ?? 'none'),
            'isDemo' => (bool)($row['is_demo'] ?? false),
            'visibility' => $row['visibility'] ?? 'members',
            // Guardian management only — the guardian's name/email are NEVER
            // exposed here; only the fact the profile is guardian-managed.
            'managementMode' => !empty($row['management_mode']) ? (string)$row['management_mode'] : null,
            // Matchmaker origin (2026-11-09): see the anonymous branch.
            'isMatchmaker' => !empty($row['is_matchmaker']),
            // First Connections (2026-11-11): see the anonymous branch.
            'openToIntroductions' => !empty($row['open_to_intros']),
            // Public handle the member chose for themselves. Null when unset.
            'username' => $row['username'] ?? null,
            // ── Filterable fields ────────────────────────────────────────────
            // The browse filters (sect, religiosity, education, Marja') match on
            // these server-side. They were absent from the response entirely, so
            // selecting any of those filters silently returned zero results.
            // Marja' is owner-only in the payload (2026-11-09): the filter
            // still matches on the stored value, but another viewer never
            // receives it — not even as null.
            'religiosity' => $row['religiosity'] ?? null,
            'educationLevel' => $row['education_level'] ?? null,
            ...(($isOwner || !empty($row['marja_visible'])) ? ['marja' => $row['marja'] ?? null] : []),
            'marjaVisible' => !empty($row['marja_visible']),
            'syedStatus' => $row['syed_status'] ?? null,
            'prayer' => $row['prayer'] ?? null,
            'modesty' => $row['modesty'] ?? null,
            'diet' => $row['diet'] ?? null,
            'languages' => $row['languages'] ?? null,
            'citizenships' => $row['citizenships'] ?? null,
            'ethnicity' => $row['ethnicity'] ?? null,
            'subEthnicity' => $row['sub_ethnicity'] ?? null,
            'incomeRange' => $row['income_range'] ?? null,
            'incomeCurrency' => $row['income_currency'] ?? '',
            'maritalStatus' => $row['marital_status'] ?? null,
            'children' => $row['children'] ?? null,
            'childrenPlans' => $row['children_plans'] ?? null,
            'relocation' => $row['relocation'] ?? null,
            'familyInvolvement' => $row['family_involvement'] ?? null,
            'heightCm' => isset($row['height_cm']) && $row['height_cm'] !== null ? (int)$row['height_cm'] : null,
            'timeline' => $row['timeline'] ?? null,
            // Profile depth (2026-11-10): see the anonymous branch — the
            // same keys, so the two payloads never drift apart.
            'educationField' => $row['education_field'] ?? null,
            'educationInstitution' => $row['education_institution'] ?? null,
            'employer' => $row['employer'] ?? null,
            'residencyStatus' => $row['residency_status'] ?? null,
            'build' => $row['build'] ?? null,
            'hobbies' => $row['hobbies'] ?? null,
            'convertStatus' => $row['convert_status'] ?? null,
            'prefAgeMin' => isset($row['pref_age_min']) && $row['pref_age_min'] !== null ? (int)$row['pref_age_min'] : null,
            'prefAgeMax' => isset($row['pref_age_max']) && $row['pref_age_max'] !== null ? (int)$row['pref_age_max'] : null,
            'prefHeightMinCm' => isset($row['pref_height_min_cm']) && $row['pref_height_min_cm'] !== null ? (int)$row['pref_height_min_cm'] : null,
            'prefHeightMaxCm' => isset($row['pref_height_max_cm']) && $row['pref_height_max_cm'] !== null ? (int)$row['pref_height_max_cm'] : null,
            'prefEducation' => $row['pref_education'] ?? null,
            'prefLocation' => $row['pref_location'] ?? null,
            'prefMustHaves' => $row['pref_must_haves'] ?? null,
            'lastActive' => lastActiveLabel($row['last_active_at'] ?? null),
            // Matches-only since 2026-12-17: the exact instant now travels
            // only inside 'presence' (owner + mutual matches, toggle-gated).
            // Before this, any signed-in viewer received it — the apps even
            // rendered a Last seen row from it for everyone.
            'lastActiveAt' => $presence !== null ? lastActiveIso($row['last_active_at'] ?? null) : null,
            'presence' => $presence,
            // MUST be sent: the client renders its "photos are private" state
            // from this. Omitting it left the lock overlay permanently hidden,
            // so a member who hid their photos still looked fully visible.
            'photosVisibility' => $photosVisibility,
            'photosLocked' => $photosLocked,
            // True when this viewer sees the photo via the owner's private
            // reveal grant — the UI labels it as shared-in-confidence.
            'photoRevealedToYou' => $hasReveal && ($row['visibility'] ?? 'members') !== 'private',
            // A GATED endpoint, not the file path. The privacy tier is re-checked
            // on every request, so switching photos to private instantly breaks
            // any link that was already shared or cached.
            'photo' => ($photosLocked || (string)($row['photo_url'] ?? '') === '')
                ? null
                : '/api/profiles/' . $ownerId . '/photo',
            // Blurred preview (2026-11-29, Syed's order — Shaadi-style):
            // same rule as the anonymous branch — a locked photo offers
            // its server-blurred derivative, the 'private' tier included
            // (2026-12-15). The one exclusion is a private PROFILE:
            // photoBlurServe 404s those for everyone but the owner, so
            // the payload must not advertise a URL that would 404.
            'photoBlur' => ($photosLocked && (string)($row['photo_url'] ?? '') !== '' && ($row['visibility'] ?? 'members') !== 'private')
                ? '/api/profiles/' . $ownerId . '/photo-blur'
                : null,
            // Photo focal point (2026-11-29): same rule as the
            // anonymous branch — the member's drag-to-position choice,
            // null = automatic framing.
            'photoFocus' => ((string)($row['photo_url'] ?? '') !== '' && ($row['photo_focus_x'] ?? null) !== null && ($row['photo_focus_y'] ?? null) !== null)
                ? ['x' => (int)$row['photo_focus_x'], 'y' => (int)$row['photo_focus_y']]
                : null,
            // Profile video (2026-11-10): tier gating only (see $videoLocked).
            'video' => ($videoLocked || (string)($row['video_url'] ?? '') === '')
                ? null
                : '/api/profiles/' . $ownerId . '/video',
            // Owner-only settings (2026-11-09): the member's own privacy
            // toggles and contact phone, so Settings can load and save them.
            // Never sent to another viewer.
            ...($isOwner ? [
                'contactPhone' => $row['contact_phone'] ?? null,
                'contactVisibility' => $row['contact_visibility'] ?? 'members',
                'blockUnverified' => !empty($row['block_unverified']),
                'allowFamilyView' => !empty($row['allow_family_view'] ?? 1),
                'notificationPrefs' => notificationPrefsPayload($row),
            ] : []),
        ], $row, $isOwner);
    }
    return applyHiddenFields([
        'id' => $ownerId,
        'displayName' => $row['display_name'] ?? null,
        'age' => $row['age'] ?? null,
        'profession' => $row['profession'] ?? null,
        'is_verified' => (bool)($row['is_verified'] ?? false),
        'verified_kind' => (string)($row['verified_kind'] ?? 'none'),
        'isDemo' => (bool)($row['is_demo'] ?? false),
        'expectations' => $row['expectations'] ?? null,
        'aboutFamily' => $row['about_family'] ?? null,
        'visibility' => $row['visibility'] ?? 'members',
        'managementMode' => !empty($row['management_mode']) ? (string)$row['management_mode'] : null,
        'isMatchmaker' => !empty($row['is_matchmaker']),
        'photosVisibility' => (string)($row['photos_visibility'] ?? 'members'),
        'photosLocked' => !$isOwner,
        'locked' => true,
        'gallery' => [],
    ], $row, $isOwner);
}

/**
 * Curated city/country SEO page slugs (mirrors src/data/locationSeo.js).
 * Shared by the sitemap (routes/sitemap.php) and the admin thin-SEO
 * report (routes/admin.php) so the two can never disagree about which
 * location pages exist. Keep in sync with CITIES/COUNTRIES there.
 */
function curatedCitySlugs(): array
{
    return [
        'karachi', 'lahore', 'sargodha', 'islamabad', 'rawalpindi', 'dubai', 'london', 'toronto',
        'chicago', 'houston', 'new-york', 'silver-spring', 'detroit', 'tehran', 'qom', 'mashhad',
        'isfahan', 'shiraz', 'tabriz', 'karaj', 'yazd', 'ahvaz', 'kerman', 'najaf',
        'karbala', 'baghdad', 'basra', 'kufa', 'hillah', 'kirkuk', 'multan', 'faisalabad',
        'hyderabad-pakistan', 'quetta', 'peshawar', 'gilgit', 'skardu', 'sialkot', 'gujranwala', 'jhang',
        'parachinar', 'lucknow', 'hyderabad-india', 'mumbai', 'delhi', 'srinagar', 'kargil', 'chennai',
        'bangalore', 'kolkata', 'patna', 'amroha', 'bhopal', 'manama', 'sitra', 'muharraq',
        'beirut', 'baalbek', 'tyre', 'nabatiyeh', 'baku', 'ganja', 'sanaa', 'saada',
        'qatif', 'al-ahsa', 'dammam', 'medina', 'kuwait-city', 'salmiya', 'abu-dhabi', 'sharjah',
        'doha', 'muscat', 'damascus', 'aleppo', 'istanbul', 'ankara', 'izmir', 'kabul',
        'herat', 'mazar-i-sharif', 'washington', 'boston', 'san-francisco', 'miami', 'philadelphia', 'minneapolis',
        'denver', 'phoenix', 'san-diego', 'sacramento', 'portland', 'austin', 'san-antonio', 'baltimore',
        'columbus', 'birmingham', 'manchester', 'bradford', 'leicester', 'glasgow', 'leeds', 'luton',
        'sheffield', 'coventry', 'vancouver', 'montreal', 'ottawa', 'calgary', 'edmonton', 'mississauga',
        'hamilton', 'sydney', 'melbourne', 'perth', 'brisbane', 'adelaide', 'berlin', 'hamburg',
        'munich', 'frankfurt', 'cologne', 'paris', 'lyon', 'marseille', 'stockholm', 'malmo', 'gothenburg',
        'amsterdam', 'the-hague', 'vienna', 'zurich', 'oslo', 'copenhagen', 'madrid', 'rome',
        'dar-es-salaam', 'nairobi', 'johannesburg', 'auckland', 'singapore', 'kuala-lumpur', 'jakarta',
    ];
}

function curatedCountrySlugs(): array
{
    return [
        'pakistan', 'iran', 'uae', 'united-kingdom', 'usa', 'canada', 'iraq', 'india',
        'bahrain', 'lebanon', 'azerbaijan', 'yemen', 'saudi-arabia', 'kuwait', 'qatar', 'oman',
        'syria', 'turkey', 'afghanistan', 'australia', 'germany', 'france', 'sweden', 'netherlands',
        'austria', 'switzerland', 'norway', 'denmark', 'spain', 'italy', 'tanzania', 'kenya',
        'south-africa', 'new-zealand', 'singapore', 'malaysia', 'indonesia',
    ];
}

/**
 * Location slugify — the frontend's slugifyLocation, exactly
 * (src/lib/format.js / scripts/prerender-routes.mjs): lowercase,
 * transliterate Latin diacritics (o-umlaut -> o), every run of
 * non-[a-z0-9] -> '-', trim dashes.
 *
 * mb_strtolower (not strtolower) so Unicode lowercase matches JS
 * toLowerCase: 'İzmir' lowercases to 'i̇zmir' in both, giving slug
 * 'i-zmir', where byte-wise strtolower would give 'zmir'. mbstring is
 * already used across lib/ (ai.php, ProfileService.php) and bootstrap.php
 * sets mb_internal_encoding('UTF-8'), so this is not a new dependency;
 * the function_exists fallback keeps a stripped build from fataling.
 * preg_replace without /u is deliberate: UTF-8 continuation bytes are all
 * outside [a-z0-9], so a multibyte char collapses to one '-' exactly as
 * the single UTF-16 code unit does in JS.
 */
if (!function_exists('slugifyLocation')) {
function slugifyLocation(string $s): string
{
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    // Diacritic transliteration (2026-12-14): the old slugify dropped
    // every non-[a-z0-9] run, so "Malmo" with an o-umlaut became "malm".
    // Hand map (no intl/iconv dependency) mirroring the frontend's NFD
    // strip in src/lib/format.js for the Latin letters place names use.
    $s = strtr($s, [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a', 'æ' => 'ae',
        'ç' => 'c', 'ć' => 'c', 'č' => 'c',
        'ď' => 'd', 'đ' => 'd', 'ð' => 'd',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ĕ' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
        'ğ' => 'g',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ī' => 'i', 'ı' => 'i', "i\u{0307}" => 'i',
        'ł' => 'l', 'ľ' => 'l',
        'ñ' => 'n', 'ń' => 'n', 'ň' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o', 'ō' => 'o', 'ő' => 'o', 'œ' => 'oe',
        'ŕ' => 'r', 'ř' => 'r',
        'ś' => 's', 'ş' => 's', 'š' => 's', 'ș' => 's', 'ß' => 'ss',
        'ť' => 't', 'ț' => 't', 'þ' => 'th',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ū' => 'u', 'ŭ' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
        'ý' => 'y', 'ÿ' => 'y',
        'ź' => 'z', 'ż' => 'z', 'ž' => 'z',
    ]);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim((string)$s, '-');
}
}

/**
 * Resolve a ?city= / ?country= filter value to the exact stored values
 * whose slug matches.
 *
 * A member's stored city is free text ("D.i.khan"), the card links
 * /city/d-i-khan, and CityPage queries ?city=<name derived from the slug>
 * ("D I Khan"). Exact LOWER() equality can never join those three
 * spellings, so the filter is resolved here first: DISTINCT stored values
 * are slugified in PHP (the same function the sitemap and the prerender
 * use) and only the exact values with a matching slug are returned.
 *
 * Deliberately NOT a SQL-side slugify: the production DB version is not
 * pinned anywhere in the repo, and REGEXP_REPLACE does not exist before
 * MySQL 8.0 / MariaDB 10.0.5 — if it were absent, the whole profile list
 * would 500 and the deploy pipeline (php -l only) could not catch it.
 * Deliberately NOT stored slug columns either: a migration plus every
 * write path (profileUpdate, matchmaker approve, drafts) would have to
 * maintain them forever, and any missed path would silently drift. The
 * profiles table is ~200 rows and the list endpoint already loads its
 * rows into PHP for paging, so one tiny DISTINCT lookup per filtered
 * request costs nothing.
 *
 * Returns [] when nothing matches (including an empty slug) — the caller
 * turns that into a match-nothing filter, never a LIKE fallback, which
 * would false-positive ("D I Khan" matching the wrong city).
 */
if (!function_exists('resolveLocationFilterValues')) {
function resolveLocationFilterValues(string $column, string $requested): array
{
    $slug = slugifyLocation($requested);
    if ($slug === '') return [];
    $col = $column === 'country' ? 'country' : 'city';
    // Country spelling groups (2026-11-11 sweep fix): a member who stored
    // "UK" and one who stored "United Kingdom" are in the SAME country, and
    // the /country pages already treat them as one (the uk page 301-merges
    // into united-kingdom; src/data/countryAliases.js lists the same
    // variations). The browse filter resolved only the exact slug, so
    // ?country=uk found 4 people and ?country=united-kingdom found 5 —
    // disjoint sets for one country. For countries, a slug matches every
    // stored value whose slug is in its group. Cities keep exact-slug
    // matching: "York" and "New York" must never merge.
    $slugs = [$slug];
    // Legacy slugs from before transliteration still resolve to the
    // canonical place (old /city/malm links, saved searches).
    $legacySlugs = ['malm' => 'malmo', 'z-rich' => 'zurich', 's-o-paulo' => 'sao-paulo', 'i-zmir' => 'izmir'];
    if (isset($legacySlugs[$slug])) $slugs[] = $legacySlugs[$slug];
    if ($col === 'country') {
        $groups = [
            ['uk', 'united-kingdom', 'great-britain', 'britain', 'england'],
            ['usa', 'united-states', 'united-states-of-america', 'america', 'us'],
            ['uae', 'united-arab-emirates', 'emirates'],
            ['saudi-arabia', 'saudi', 'ksa', 'kingdom-of-saudi-arabia'],
            ['south-korea', 'korea', 'republic-of-korea'],
            ['netherlands', 'holland'],
            ['new-zealand', 'nz'],
            ['ivory-coast', 'cote-d-ivoire'],
        ];
        foreach ($groups as $g) {
            if (in_array($slug, $g, true)) { $slugs = $g; break; }
        }
    }
    $stmt = db()->prepare("SELECT DISTINCT {$col} FROM profiles WHERE {$col} IS NOT NULL AND TRIM({$col}) <> ''");
    $stmt->execute();
    $values = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $stored) {
        $stored = (string)$stored;
        if (in_array(slugifyLocation(trim($stored)), $slugs, true)) $values[] = $stored;
    }
    return $values;
}
}
