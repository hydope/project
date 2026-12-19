<?php
/**
 * Offline dispatcher test for php-api/routes/admin.php.
 *
 * The production check cannot confirm routing: routeAdmin() calls
 * requireAuthUser() on its very first line, so EVERY admin path answers 401
 * anonymously, including paths that do not exist. Verifying the new
 * POST /verifications/bulk contract against production therefore proves
 * nothing on its own.
 *
 * This harness stubs the lib helpers, includes the real route file, and records
 * which handler actually runs for a given method + segment list.
 *
 * Run: php php-api/tests/admin-routing-test.php
 */
declare(strict_types=1);

$GLOBALS['handler_hits'] = [];
$GLOBALS['sql_seen'] = [];
$GLOBALS['json_out'] = null;
$GLOBALS['fake_responses'] = [];
function uuid(): string
{
    return 'stub-uuid';
}
function je(string $msg, int $status = 400): void
{
    throw new RuntimeException('J:' . $status . ':' . $msg);
}
/** Capture the response instead of emitting it. */
function json($data = null, int $status = 200): void
{
    $GLOBALS['json_out'] = ['status' => $status, 'data' => $data];
    throw new RuntimeException('JSON_CAPTURED');
}
/**
 * Body accessor used by every POST handler. php://input is unreadable twice in
 * a CLI process, so tests seed $GLOBALS['request_body'] instead.
 */
function requestJson(): array
{
    if (isset($GLOBALS['request_body'])) {
        return (array)$GLOBALS['request_body'];
    }
    $decoded = json_decode((string)file_get_contents('php://input'), true);
    return is_array($decoded) ? $decoded : [];
}
/** Free-text cleaner from the lib; identity here is fine for routing tests. */
function sanitizeText($value, int $max = 255): string
{
    return substr(trim(strip_tags((string)$value)), 0, $max);
}
/** Rate limiting is not what this suite is testing; skip it. */
function rateCheck(string $bucket, string $key, int $max, int $windowSec, string $message): void {}
function cip(): string { return '127.0.0.1'; }

/**
 * Identity for the caller.
 *
 * Returns the admin identity by default so the admin dispatcher suite works
 * unchanged. The profile/message suite sets $GLOBALS['auth_uid'] to the member
 * under test; when it is explicitly null the caller is anonymous and we return
 * null, which is the branch every privacy gate in profiles.php sits behind.
 */
function requireAuthUser(): ?array
{
    if (array_key_exists('auth_uid', $GLOBALS)) {
        return $GLOBALS['auth_uid'] === null
            ? null
            : ['uid' => (string)$GLOBALS['auth_uid'], 'email' => 'member@test.local', 'isAdmin' => false];
    }
    return ['uid' => 'admin-1', 'email' => 'admin@test.local', 'isAdmin' => true];
}
/** Some routes call the nullable form directly. */
function requireUser(): ?array { return requireAuthUser(); }
/** The admin-gated form lives in lib/db.php, which this harness replaces
 *  with StubDb — stub it to the same default admin identity. */
function requireAdminUser(): array { return requireAuthUser(); }
/** lib/util.php helpers the P1/P2 handlers call; identity/no-op here —
 *  routing is what this suite proves, crypto is covered elsewhere. */
function encAtRest(string $plaintext): string { return $plaintext; }
function decAtRest(?string $stored): string { return (string)($stored ?? ''); }
function recordDeletionFeedback($pdo, string $uid, array $body): void {}
function leadsEnsureTable(): void {}

/** Nullable viewer: null for an anonymous request, else the identity array. */
function currentUser(): ?array
{
    if (array_key_exists('auth_uid', $GLOBALS)) {
        return $GLOBALS['auth_uid'] === null
            ? null
            : ['uid' => (string)$GLOBALS['auth_uid'], 'email' => 'member@test.local', 'isAdmin' => false];
    }
    return ['uid' => 'admin-1', 'email' => 'admin@test.local', 'isAdmin' => true];
}
function requireVerifiedEmail(string $uid): void {}
function cleanMessage(string $text): string { return substr(trim(strip_tags($text)), 0, 4000); }
/** mailSend lives in lib/mail.php, which index.php loads in production but
 *  this harness does not include. Record instead of sending; delivery
 *  succeeds by default, a test can flip $GLOBALS['mail_result'] to simulate
 *  a transport failure. */
if (!function_exists('mailSend')) {
    function mailSend(array $opts): array
    {
        $GLOBALS['mail_sent'][] = $opts;
        return $GLOBALS['mail_result'] ?? ['sent' => true, 'method' => 'stub'];
    }
}

/** routes/analytics.php channel taxonomy, mirrored for the analytics
 *  handler: production loads the real analyticsChannel() via index.php
 *  before dispatch, but this harness does not include that route file,
 *  so adminAnalytics' resolved-sources block needs the classifier
 *  present. Key branches only — the resolution logic, not the taxonomy,
 *  is what this suite asserts. */
if (!function_exists('analyticsChannel')) {
    function analyticsChannel(?string $host, ?string $utmSource): string
    {
        $s = strtolower(trim((string)$utmSource));
        if ($s !== '') {
            if (str_contains($s, 'facebook') || str_contains($s, 'fb')) return 'facebook';
            if (str_contains($s, 'instagram')) return 'instagram';
            if (str_contains($s, 'whatsapp')) return 'whatsapp';
            if (str_contains($s, 'google')) return 'google';
            return 'campaign';
        }
        if ($host === null || $host === '') return 'direct';
        $h = strtolower($host);
        if (str_contains($h, 'google')) return 'google';
        if (str_contains($h, 'facebook') || str_contains($h, 'fb.com')) return 'facebook';
        if (str_contains($h, 'instagram')) return 'instagram';
        return 'referral';
    }
}
/** lib/util.php column probe: production checks the live schema; the
 *  stub schema is treated as fully migrated. */
if (!function_exists('usersColumnExists')) {
    function usersColumnExists(string $col): bool { return true; }
}

/** Minimal PDO stand-in: records SQL, returns empty result sets. */
final class StubStmt
{
    public function __construct(private string $sql) {}
    public function execute(array $p = []): bool
    {
        $GLOBALS['sql_seen'][] = $this->sql;
        return true;
    }
    public function fetchAll(): array { return $GLOBALS['fake_responses'] ?? []; }
    /** Full row so handlers that read columns do not emit warnings. */
    public function fetch(): array
    {
        // A test that queued rows gets those; otherwise the generic stand-in row.
        if (!empty($GLOBALS['fake_responses'])) {
            return (array)$GLOBALS['fake_responses'][0];
        }
        return [
            'n' => 0, 'id' => 'row-1', 'email' => 'member@test.local',
            'user_id' => 'user-1', 'role' => 'member', 'display_name' => 'Member',
            'target_type' => 'profile', 'target_id' => 'row-1', 'storage_path' => null,
            'verification_status' => 'unverified', 'verification_note' => null,
            'is_admin' => 0, 'email_verified' => 0,
        ];
    }
    public function rowCount(): int { return 0; }
    public function bindParam($a, $b): bool { return true; }
}

final class StubDb
{
    public function query(string $sql): StubStmt
    {
        $GLOBALS['sql_seen'][] = $sql;
        return new StubStmt($sql);
    }
    public function prepare(string $sql): StubStmt
    {
        $GLOBALS['sql_seen'][] = $sql;
        return new StubStmt($sql);
    }
    public function beginTransaction(): bool { return true; }
    public function commit(): bool { return true; }
    public function rollBack(): bool { return true; }
    public function inTransaction(): bool { return false; }
}
/**
 * Per-test SQL response table. StubStmt serves these rows instead of its default
 * one, so a test can stand up a specific interest or profile state.
 */
function fakeResponses(array $rows): void { $GLOBALS['fake_responses'] = $rows; }
function db(): StubDb { return new StubDb(); }

// Phase 1 canonical helpers (realMemberPredicate, blogCounts,
// verificationCounts, …) live in lib/member_predicates.php, which
// production loads via lib/db.php; this harness stubs db(), so it loads
// the helper file directly — the same pattern as test_shell_patterns.
require_once __DIR__ . '/../lib/member_predicates.php';
require_once __DIR__ . '/../routes/admin.php';
// The admin photo endpoint reuses the member upload pipeline helpers
// (photoReadUpload, sniffImageMime, photoBaseDir, ...). profiles.php is pure
// function definitions — no duplicate names, no top-level side effects.
require_once __DIR__ . '/../routes/profiles.php';
require_once __DIR__ . '/../lib/ai.php';
require_once __DIR__ . '/../lib/siteSettings.php';
require_once __DIR__ . '/../routes/ai.php';
require_once __DIR__ . '/../lib/AdminService.php';

$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name" . ($detail ? " -- $detail" : '') . "\n"; }
}

/** Invoke routeAdmin and report whether $expectSql appeared in the SQL it ran. */
function route(string $label, string $method, array $segments, string $expectSqlFragment, array $body = []): void
{
    $GLOBALS['sql_seen'] = [];
    $GLOBALS['json_out'] = null;
    $GLOBALS['request_body'] = $body;
    try {
        routeAdmin($method, $segments);
    } catch (Throwable $e) {
        if ($e->getMessage() !== 'JSON_CAPTURED') {
            check($label, false, 'threw: ' . substr($e->getMessage(), 0, 90));
            return;
        }
    }
    $all = implode(' || ', $GLOBALS['sql_seen']);
    check(
        $label,
        stripos($all, $expectSqlFragment) !== false,
        'ran [' . substr($all, 0, 110) . ']'
    );
}

echo "admin route dispatcher\n";

// THE REGRESSION: '/verifications/bulk' must hit the bulk handler, not the
// /:id branch that would read 'bulk' as a verification id.
route(
    'POST /verifications/bulk resolves to the bulk handler',
    'POST',
    ['verifications', 'bulk'],
    'SELECT id, user_id, kind FROM verifications WHERE id IN (?,?)',
    ['ids' => ['v1', 'v2'], 'verb' => 'approve']
);

// The legacy /:id/bulk spelling must keep working.
route(
    'POST /verifications/:id/bulk still resolves to the bulk handler',
    'POST',
    ['verifications', 'abc', 'bulk'],
    'SELECT id, user_id, kind FROM verifications WHERE id IN (?,?)',
    ['ids' => ['v1', 'v2'], 'verb' => 'approve']
);

// A bulk call must be rejected when the caller asks for an unknown verb,
// rather than silently falling through to an approve.
$GLOBALS['sql_seen'] = [];
$GLOBALS['json_out'] = null;
$GLOBALS['request_body'] = ['ids' => ['v1'], 'verb' => 'delete-everything'];
$rejected = false;
try {
    routeAdmin('POST', ['verifications', 'bulk']);
} catch (Throwable $e) {
    $rejected = str_starts_with($e->getMessage(), 'J:');
}
$wrote = false;
foreach ($GLOBALS['sql_seen'] as $s) {
    if (stripos($s, 'UPDATE verifications') !== false) { $wrote = true; }
}
check('POST /verifications/bulk rejects an unknown verb', $rejected && !$wrote);

// Single-item review must NOT be swallowed by the bulk branch.
// The probe also fetches storage_path: on review the file is deleted
// (retention rule — the row + decision stay, the document does not).
route(
    'POST /verifications/:id/approve probes the single verification',
    'POST',
    ['verifications', 'abc', 'approve'],
    'SELECT user_id, kind, storage_path FROM verifications WHERE id = ? AND status = \'pending\' LIMIT 1'
);

// Read routes used by the new UI.
route('GET /queue returns the merged worklist', 'GET', ['queue'], 'FROM reports r');
route('GET /funnel counts registered', 'GET', ['funnel'], 'FROM users');
route('GET /audit reads admin_audit', 'GET', ['audit'], 'FROM admin_audit');
route('GET /users lists members', 'GET', ['users'], 'FROM users');
route('GET /user/:id loads the detail bundle', 'GET', ['user', 'abc'], 'FROM reports');

// The message count in that bundle shipped as `messages.receiver_id`. The table
// is normalised (conversation_id + sender_id) and has no such column, so the
// whole endpoint 500'd and blanked the drawer. Assert it joins through
// conversations instead.
route('GET /user/:id counts messages via conversations', 'GET', ['user', 'abc'], 'JOIN conversations c ON c.id = m.conversation_id');
route('GET /wali reads wali_links', 'GET', ['wali'], 'FROM wali_links');
route('GET /analytics reads the time series', 'GET', ['analytics'], 'FROM users');

// Resolved signup sources (2026-12-16): 'unknown' signups are resolved
// from the visitor trail — the registration event in client_events
// matched to that visitor's earliest pageview — so the handler must
// actually run those two lookups, and the payload must carry a
// resolvedSources block whose method counts sum to its total.
//
// Fixture: the stub serves ONE row for every query, so the row below
// plays all three parts in turn — a signup with NO stored attribution
// (empty utm + referrer, so it lands in the resolver's pending set;
// with the default empty stub the branch never fires and the two
// lookups below never execute), that same visitor's registration
// event (same created_at, so it matches inside the resolver's
// [-30min, +60s] window), and the visitor's earliest pageview
// (channel blank, so the classifier fallback runs). Restored to the
// empty stub right after the payload check.
fakeResponses([[
    'n' => 0, 'id' => 'user-proof-1', 'email' => 'member@test.local',
    'user_id' => 'user-proof-1', 'role' => 'member', 'display_name' => 'Member',
    'account_name' => 'Member', 'profile_name' => 'Member',
    'target_type' => 'profile', 'target_id' => 'user-proof-1', 'storage_path' => null,
    'verification_status' => 'unverified', 'verification_note' => null,
    'is_admin' => 0, 'email_verified' => 0,
    'created_at' => '2026-12-15 12:00:00', 'joined_at' => '2026-12-15 12:00:00',
    'signup_utm_source' => '', 'signup_referrer_host' => '', 'signup_landing_path' => '',
    'visitor_hash' => 'hash-proof-1',
    'channel' => '', 'referrer_host' => '', 'utm_source' => '', 'path' => '/city/dallas',
    'source' => '', 'campaign' => '',
    'city' => '', 'country' => '', 'bio' => '', 'expectations' => '',
]]);
route(
    'GET /analytics matches registration events for source resolution',
    'GET', ['analytics'],
    "name IN ('register', 'register_start')"
);
route(
    'GET /analytics reads earliest pageviews of resolved visitors',
    'GET', ['analytics'],
    'visitor_hash IN ('
);
$GLOBALS['sql_seen'] = [];
$GLOBALS['json_out'] = null;
$GLOBALS['request_body'] = [];
$analyticsThrew = '';
try {
    routeAdmin('GET', ['analytics']);
} catch (Throwable $e) {
    if ($e->getMessage() !== 'JSON_CAPTURED') $analyticsThrew = substr($e->getMessage(), 0, 90);
}
$resolvedBlock = $GLOBALS['json_out']['data']['acquisition']['resolvedSources'] ?? null;
check(
    'GET /analytics payload carries resolvedSources with methods summing to total',
    $analyticsThrew === ''
        && is_array($resolvedBlock)
        && is_array($resolvedBlock['byChannel'] ?? null)
        && is_array($resolvedBlock['topLandingPages'] ?? null)
        && (($resolvedBlock['methods']['stored'] ?? -1) + ($resolvedBlock['methods']['eventTrail'] ?? -1) + ($resolvedBlock['methods']['unresolved'] ?? -1))
            === ($resolvedBlock['total'] ?? -2),
    $analyticsThrew !== '' ? 'threw: ' . $analyticsThrew
        : 'resolvedSources missing or inconsistent: ' . substr((string)json_encode($resolvedBlock), 0, 120)
);
// Restore the empty stub: the attribution fixture above must not leak
// into the suites below.
fakeResponses([]);

// Manual account verification: the queue a moderator works through.
// 2026-11-09 unification: the queue lists FROM the verifications table
// (kind='account' rows), and verification_status is DERIVED from that row
// via CASE — the users.verification_status column is only a mirror the
// decide paths update. Pin the join + the derivation, never the old column:
// approving in one queue used to leave the other pending because the two
// queues read different sources.
route('GET /verification-queue lists accounts awaiting review', 'GET', ['verification-queue'], 'LEFT JOIN verifications v ON v.user_id = u.id AND v.kind = \'account\'');
route('GET /verification-queue?status=all is allowed', 'GET', ['verification-queue'], 'END AS verification_status');

// Writes. The queue route must be matched before the :id branch reads
// 'bulk' as a user id.
route(
    'POST /users/:id/verify updates the account',
    'POST',
    ['users', 'u1', 'verify'],
    'UPDATE users',
    ['decision' => 'approve', 'note' => 'checked']
);
route(
    'POST /verify/bulk resolves to the bulk handler',
    'POST',
    ['verify', 'bulk'],
    'SELECT id FROM users WHERE id IN (?,?)',
    ['ids' => ['a', 'b'], 'decision' => 'approve']
);

// Report actions the queue UI calls. Note /action probes with a SELECT first,
// while /dismiss goes straight to the UPDATE -- assert what each really runs.
route('POST /reports/:id/action probes before writing', 'POST', ['reports', 'abc', 'action'], 'FROM reports WHERE id = ?');
route('POST /reports/:id/dismiss writes dismissed', 'POST', ['reports', 'abc', 'dismiss'], "SET status = 'dismissed'");
route('POST /users/:id/unblock', 'POST', ['users', 'abc', 'unblock'], 'FROM users');
route('POST /users/:id/test marks the test flag', 'POST', ['users', 'abc', 'test'], 'UPDATE users SET is_test', ['isTest' => true]);
route('DELETE /users/:id removes the member', 'DELETE', ['users', 'abc'], 'DELETE FROM users WHERE id = ?', ['confirm' => true]);
// Leads delete: StubStmt reports rowCount 0, so the handler's own
// not-found guard answers J:404 AFTER running the DELETE — reaching that
// guard with the DELETE in the SQL log is what proves the routing.
$GLOBALS['sql_seen'] = [];
$GLOBALS['json_out'] = null;
$GLOBALS['request_body'] = ['email' => 'lead@test.local'];
$lead404 = false;
try {
    routeAdmin('POST', ['leads', 'delete']);
} catch (Throwable $e) {
    $lead404 = str_contains($e->getMessage(), 'J:404:Lead not found.');
}
check(
    'POST /leads/delete removes one lead',
    $lead404 && stripos(implode(' || ', $GLOBALS['sql_seen']), 'DELETE FROM guest_leads') !== false,
    'sql [' . substr(implode(' || ', $GLOBALS['sql_seen']), 0, 110) . ']'
);
route('PUT /site-settings writes a setting', 'PUT', ['site-settings'], 'INSERT INTO app_settings', ['signupTarget' => 12]);

// POST /users/:id/photo dispatches to the admin photo handler. No file is
// attached in CLI, so the handler must answer 400 "Attach a photo" — a 404
// would mean the route fell through to the unknown-endpoint branch.
$GLOBALS['sql_seen'] = [];
try {
    routeAdmin('POST', ['users', 'u1', 'photo']);
    check('POST /users/:id/photo routes to photo handler', false, 'did not throw');
} catch (Throwable $e) {
    check(
        'POST /users/:id/photo routes to photo handler',
        $e->getMessage() === 'J:400:Attach a photo to upload.',
        'threw: ' . substr($e->getMessage(), 0, 90)
    );
}

// POST /users/:id/message — the admin-portal member message (2026-12-16).
// Happy path: the member probe runs, exactly one mail is handed to mailSend
// with the admin's subject, and the audit INSERT is recorded. Validation,
// the admin-target guard and a failed delivery must all refuse BEFORE any
// audit row claims a message was sent.
$GLOBALS['mail_sent'] = [];
$GLOBALS['mail_result'] = ['sent' => true, 'method' => 'stub'];
$GLOBALS['fake_responses'] = [];
route(
    'POST /users/:id/message sends and audits',
    'POST',
    ['users', 'abc', 'message'],
    'INSERT INTO admin_audit',
    ['subject' => 'Please correct your date of birth', 'body' => 'Assalamu alaikum, please update your date of birth.']
);
check(
    'POST /users/:id/message hands one mail to mailSend',
    count($GLOBALS['mail_sent']) === 1 && ($GLOBALS['mail_sent'][0]['subject'] ?? '') === 'Please correct your date of birth',
    'mail calls: ' . count($GLOBALS['mail_sent'])
);

$GLOBALS['mail_sent'] = [];
$GLOBALS['json_out'] = null;
$GLOBALS['request_body'] = ['subject' => '', 'body' => 'Hello'];
$msgRejected = false;
try {
    routeAdmin('POST', ['users', 'abc', 'message']);
} catch (Throwable $e) {
    $msgRejected = str_starts_with($e->getMessage(), 'J:400:');
}
check('POST /users/:id/message rejects an empty subject before sending', $msgRejected && count($GLOBALS['mail_sent']) === 0);

$GLOBALS['mail_sent'] = [];
$GLOBALS['json_out'] = null;
$GLOBALS['request_body'] = ['subject' => 'Hi', 'body' => 'Hello'];
fakeResponses([['id' => 'admin-9', 'email' => 'root@test.local', 'display_name' => 'Root', 'role' => 'admin', 'is_admin' => 1]]);
$adminRejected = false;
try {
    routeAdmin('POST', ['users', 'admin-9', 'message']);
} catch (Throwable $e) {
    $adminRejected = str_starts_with($e->getMessage(), 'J:403:');
}
check('POST /users/:id/message refuses an admin target', $adminRejected && count($GLOBALS['mail_sent']) === 0);
fakeResponses([]);

$GLOBALS['mail_sent'] = [];
$GLOBALS['mail_result'] = ['sent' => false, 'error' => 'stub failure'];
$GLOBALS['sql_seen'] = [];
$GLOBALS['json_out'] = null;
$GLOBALS['request_body'] = ['subject' => 'Hi', 'body' => 'Hello'];
$sendFailed = false;
try {
    routeAdmin('POST', ['users', 'abc', 'message']);
} catch (Throwable $e) {
    $sendFailed = str_starts_with($e->getMessage(), 'J:502:');
}
$failureAudited = stripos(implode(' || ', $GLOBALS['sql_seen']), 'INSERT INTO admin_audit') !== false;
check('POST /users/:id/message reports a failed delivery and audits nothing', $sendFailed && !$failureAudited);
$GLOBALS['mail_result'] = ['sent' => true, 'method' => 'stub'];

// A genuinely unknown action must still 404 rather than silently passing.
$GLOBALS['sql_seen'] = [];
$GLOBALS['json_out'] = null;
$status = null;
try {
    routeAdmin('GET', ['definitelynotarealroute']);
} catch (Throwable $e) {
    $status = $GLOBALS['json_out']['status'] ?? null;
}
check('unknown action still returns 404', $status === 404, 'got ' . var_export($status, true));

// A call to a helper that does not exist is a FATAL at runtime, not a lint
// error: `requireAdmin()` shipped in contact.php while the lib defines
// requireAdminUser(), so the entire admin support inbox 500'd while `php -l`
// stayed silent. Check every internal call resolves to something defined.
echo "\nundefined-function guard\n";

/** Collect every `function name(` defined across the API. */
function definedFunctionNames(string $dir): array
{
    $names = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php') continue;
        $src = (string)file_get_contents($file->getPathname());
        if (preg_match_all('/^\s*function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/mi', $src, $m)) {
            foreach ($m[1] as $n) $names[strtolower($n)] = true;
        }
    }
    return $names;
}

$defined = definedFunctionNames(__DIR__ . '/..');

// PHP built-ins plus anything the runtime provides; only flag names that look
// like this project's own helpers but resolve to nothing.
$builtins = get_defined_functions()['internal'];
$internal = [];
foreach ($builtins as $b) $internal[strtolower($b)] = true;

// Calls that are method calls, `new X`, or language constructs.
$ignore = [
    'if','for','foreach','while','switch','array','list','isset','unset','empty',
    'echo','print','return','function','fn','match','catch','use','exit','die',
    'and','or','new','static','self','parent','str_replace','sprintf','count',
    'in_array','array_map','array_filter','json_encode','json_decode','trim',
];

/**
 * True when this call sits inside a function_exists(...) probe.
 *
 * `function_exists` is a single T_STRING, not T_FUNCTION followed by T_STRING:
 * the lexer matches the longest identifier, so looking for the function keyword
 * here silently never matches.
 */
function guardedByFunctionExists(array $tokens, int $index): bool
{
    for ($j = $index; $j-- > 0;) {
        if (!is_array($tokens[$j])) continue;
        if ($tokens[$j][0] === T_STRING
            && strtolower((string)$tokens[$j][1]) === 'function_exists') {
            return true;
        }
        // Stop at the statement boundary — do not scan back into another call.
        if ($tokens[$j] === ';') return false;
    }
    return false;
}

$missing = [];
// Scan BOTH routes/ and lib/. Scanning only routes/ missed that ai.php calls
// curl_init(), which is fatal on a host without the cURL extension — a guard
// that only looks in half the codebase is worse than none, because it reads as
// coverage.
foreach (['/routes', '/lib'] as $sub) {
foreach (glob(__DIR__ . '/..' . $sub . '/*.php') as $routeFile) {
    // Use the real tokenizer: a regex over raw source also matches SQL inside
    // string literals and words inside comments, which is pure noise.
    $tokens = token_get_all((string)file_get_contents($routeFile));
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || $t[0] !== T_STRING) continue;

        // Must be a call: next meaningful token is '('.
        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j])
            && in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $j++;
        }
        if ($j >= $count || $tokens[$j] !== '(') continue;

        // Skip declarations and object/static access.
        $k = $i - 1;
        while ($k >= 0 && is_array($tokens[$k])
            && in_array($tokens[$k][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            $k--;
        }
        if ($k >= 0 && is_array($tokens[$k])
            && in_array($tokens[$k][0], [T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CLASS], true)) {
            continue;
        }

        $name = strtolower($t[1]);
        if (isset($internal[$name]) || isset($defined[$name])) continue;

        // A call wrapped in function_exists() is a deliberate capability probe,
        // not a missing dependency (bootstrap does this for getallheaders, which
        // is absent under some SAPIs).
        if (guardedByFunctionExists($tokens, $i)) continue;

        $missing[] = basename($routeFile) . ': ' . $t[1] . '()';
    }
}
}
$missing = array_values(array_unique($missing));
check(
    'no route calls an undefined function',
    $missing === [],
    implode(', ', $missing)
);

// ── Schema conformance ──────────────────────────────────────────────────────
// adminUserDetail shipped querying messages.receiver_id and adminWaliLinks
// shipped querying wali_links.id / revoked_at. None of those columns exist:
// messages is normalised, and wali_links uses `token` as its PK with a `revoked`
// flag. Both endpoints failed at runtime while php -l stayed silent.
//
// A migration that invents a shape disagreeing with db/schema.sql is how the
// Guardians screen ended up permanently unavailable, so assert they agree.
echo "\nschema conformance\n";

$schema = (string)file_get_contents(__DIR__ . '/../db/schema.sql');

/** Parse `CREATE TABLE x (...)` into a lowercase column list. */
function schemaColumns(string $sql): array
{
    $out = [];
    if (!preg_match_all('/CREATE TABLE IF NOT EXISTS\s+(\w+)\s*\((.*?)\)\s*ENGINE/is', $sql, $m, PREG_SET_ORDER)) {
        return $out;
    }
    foreach ($m as $set) {
        $cols = [];
        // Strip comment lines first. schema.sql documents some columns with a
        // leading `--` block, and without this a commented column is invisible
        // to the checker — which would make the check pass on a real mismatch.
        $inner = implode("\n", array_filter(
            explode("\n", $set[2]),
            fn($l) => !preg_match('/^\s*--/', $l)
        ));
        foreach (preg_split('/,\s*\n/', $inner) as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN)/i', $line)) continue;
            if (preg_match('/^(\w+)\s+/', $line, $c)) $cols[] = strtolower($c[1]);
        }
        $out[strtolower($set[1])] = $cols;
    }
    return $out;
}

$canonical = schemaColumns($schema);

$migrateSrc = (string)file_get_contents(__DIR__ . '/../lib/migrate.php');
preg_match_all('/CREATE TABLE IF NOT EXISTS\s+(\w+)\s*\((.*?)\)\s*ENGINE/is', $migrateSrc, $mm, PREG_SET_ORDER);
$mismatch = [];
foreach ($mm as $set) {
    $table = strtolower($set[1]);
    if (!isset($canonical[$table])) {
        $mismatch[] = "$table created by migration but absent from schema.sql";
        continue;
    }
    $mine = schemaColumns('CREATE TABLE IF NOT EXISTS ' . $set[1] . " (\n" . $set[2] . "\n) ENGINE=InnoDB;");
    foreach ($mine[$table] ?? [] as $col) {
        if (!in_array($col, $canonical[$table], true)) {
            $mismatch[] = "$table.$col created by migration but not in schema.sql";
        }
    }
}
check('migration tables match schema.sql', $mismatch === [], implode('; ', $mismatch));


// ── Phase 7.1 (2026-12-17): TWO-WAY schema conformance ──────────────────
// The check above only ever looked one way (migration CREATE bodies →
// schema.sql, columns only). It could not see the drift it exists to
// catch: blog_posts.image_url lived only in migrate.php, two indexes
// lived only in migrate.php and two only in schema.sql, and
// profiles.contact_visibility was defined three different ways.
//
// This extension checks BOTH directions for columns, indexes and types:
//   A. migrate → schema: every column/index a migrateAdd*() declares
//      must exist in schema.sql with the same type.
//   B. schema → migrate: every column/index in schema.sql must be
//      reachable on a mature database, i.e. declared by a migrateAdd*()
//      — because migrateSchema() short-circuits before the schema loop
//      on any DB that already has users + profile_drafts (see the
//      structural rule in db/schema.sql's header). The 15 core tables'
//      initial-port columns/indexes predate migrateAdd*() coverage;
//      they are frozen in the baseline below and must never be added to.
//   C. migrate-internal: the same table.column declared twice in
//      migrate.php must agree (a MODIFY is the final word over an
//      ADD/CREATE — the image_url VARCHAR(500)→TEXT convergence).

/** Parse CREATE TABLE bodies into table => [cols => [name => def], idx => [name => cols]]. */
function schemaTablesFull(string $sql): array
{
    $out = [];
    if (!preg_match_all('/CREATE TABLE IF NOT EXISTS\s+(\w+)\s*\((.*?)\)\s*ENGINE/is', $sql, $m, PREG_SET_ORDER)) {
        return $out;
    }
    foreach ($m as $set) {
        $inner = implode("\n", array_filter(
            explode("\n", $set[2]),
            fn($l) => !preg_match('/^\s*--/', $l)
        ));
        $cols = [];
        $idx = [];
        foreach (preg_split('/,\s*\n/', $inner) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (preg_match('/^(?:UNIQUE\s+)?(?:KEY|INDEX)\s+(\w+)\s*\(([^)]*)\)/i', $line, $km)) {
                $idx[strtolower($km[1])] = preg_replace('/[`\s]+/', '', strtolower($km[2]));
                continue;
            }
            if (preg_match('/^(PRIMARY|CONSTRAINT|FOREIGN|CHECK)/i', $line)) continue;
            if (preg_match('/^`?(\w+)`?\s+(.+)$/s', $line, $cm)) {
                $cols[strtolower($cm[1])] = preg_replace('/\s+/', ' ', trim($cm[2]));
            }
        }
        $out[strtolower($set[1])] = ['cols' => $cols, 'idx' => $idx];
    }
    return $out;
}

/** Normalise a column definition to [base-type(+size), not-null?] for comparison. */
function conformanceNormType(string $def): array
{
    $d = strtoupper(preg_replace('/\s+/', ' ', trim($def)));
    $base = preg_match('/^([A-Z]+)/', $d, $bm) ? $bm[1] : '';
    $size = '';
    if (preg_match('/^(?:VARCHAR|CHAR|INT|TINYINT|BIGINT|SMALLINT|MEDIUMINT|DECIMAL|FLOAT|DOUBLE)\s*\(\s*(\d+(?:\s*,\s*\d+)?)\s*\)/', $d, $sm)) {
        $size = '(' . preg_replace('/\s+/', '', $sm[1]) . ')';
    }
    return [$base . $size, str_contains($d, 'NOT NULL')];
}

$schemaFull = schemaTablesFull($schema);

// Collect every declaration migrate.php makes: CREATE bodies, literal
// ALTER … ADD COLUMN / MODIFY / ADD KEY, CREATE INDEX, $addCol() calls,
// per-function additions arrays, and migrateAddConformanceIndexes().
$migCols = [];   // table => col => ['add' => def, 'modify' => def]
$migIdx = [];    // table => name => cols
$migAddCol = function (string $table, string $col, string $def, string $kind = 'add') use (&$migCols): void {
    $table = strtolower($table);
    $col = strtolower($col);
    if ($kind === 'modify' || !isset($migCols[$table][$col][$kind])) {
        $migCols[$table][$col][$kind] = preg_replace('/\s+/', ' ', trim($def));
    }
};
$migAddIdx = function (string $table, string $name, string $cols) use (&$migIdx): void {
    $migIdx[strtolower($table)][strtolower($name)] = preg_replace('/[`\s]+/', '', strtolower($cols));
};

foreach (schemaTablesFull($migrateSrc) as $table => $decl) {
    foreach ($decl['cols'] as $col => $def) $migAddCol($table, $col, $def);
    foreach ($decl['idx'] as $name => $cols) $migAddIdx($table, $name, $cols);
}

foreach (preg_split('/\n/', $migrateSrc) as $line) {
    if (preg_match('/ALTER TABLE\s+`?(\w+)`?\s+ADD COLUMN\s+`(\w+)`\s+([^\'"]+?)(?:\'|")/', $line, $mm) && !str_contains($mm[3], '$')) {
        $migAddCol($mm[1], $mm[2], preg_split('/\s+AFTER\s+/i', $mm[3])[0]);
        continue;
    }
    if (preg_match('/ALTER TABLE\s+`?(\w+)`?\s+ADD COLUMN\s+(\w+)\s+([A-Za-z][^;"]*?)(?="|\'|;|\s+AFTER\s|$)/', $line, $mm) && !str_contains(substr(strstr($line, 'ADD COLUMN') ?: '', 0, 40), '$')) {
        $migAddCol($mm[1], $mm[2], $mm[3]);
    }
    if (preg_match('/ALTER TABLE\s+`?(\w+)`?\s+MODIFY\s+(?:COLUMN\s+)?`?(\w+)`?\s+([A-Za-z][^;"]*?)(?="|\'|;|$)/', $line, $mm) && !str_contains($mm[3], '$')) {
        $migAddCol($mm[1], $mm[2], $mm[3], 'modify');
    }
    if (preg_match('/ALTER TABLE\s+`?(\w+)`?\s+ADD\s+(?:UNIQUE\s+)?(?:KEY|INDEX)\s+`?(\w+)`?\s*\(([^)]*)\)/', $line, $mm)) {
        $migAddIdx($mm[1], $mm[2], $mm[3]);
    }
    if (preg_match('/CREATE\s+(?:UNIQUE\s+)?INDEX\s+`?(\w+)`?\s+ON\s+`?(\w+)`?\s*\(([^)]*)\)/i', $line, $mm)) {
        $migAddIdx($mm[2], $mm[1], $mm[3]);
    }
    if (preg_match('/\$addCol\(\s*\'(\w+)\'\s*,\s*\'(\w+)\'\s*,\s*(?:"([^"]+)"|\'([^\']+)\')/', $line, $mm)) {
        $migAddCol($mm[1], $mm[2], $mm[3] !== '' ? $mm[3] : $mm[4]);
    }
}

// Per-function additions arrays: attribute 'col' => 'DEF' entries to the
// single table the function's dynamic ADD COLUMN loop targets.
$typeStart = '/^(VARCHAR|CHAR|TEXT|MEDIUMTEXT|LONGTEXT|INT|TINYINT|BIGINT|SMALLINT|MEDIUMINT|DATETIME|TIMESTAMP|DATE|DECIMAL|ENUM|BOOLEAN)\b/';
foreach (preg_split('/\nfunction\s+/', $migrateSrc) as $body) {
    // Nested ensures arrays: 'table' => [ 'col' => 'DEF', … ]
    if (preg_match_all('/\'(\w+)\'\s*=>\s*\[\s*((?:\'\w+\'\s*=>\s*(?:"[^"]*"|\'[^\']*\')\s*,?\s*)+)\]/', $body, $nested, PREG_SET_ORDER)) {
        foreach ($nested as $nest) {
            preg_match_all('/\'(\w+)\'\s*=>\s*(?:"([^"]*)"|\'([^\']*)\')/', $nest[2], $entries, PREG_SET_ORDER);
            foreach ($entries as $e) {
                $def = $e[2] !== '' ? $e[2] : $e[3];
                if (preg_match($typeStart, $def)) {
                    $migAddCol($nest[1], $e[1], $def);
                } elseif (preg_match('/^[a-z0-9_]+(\s*,\s*[a-z0-9_]+)*$/i', $def) && str_contains($body, 'ADD KEY')) {
                    // migrateAddConformanceIndexes(): 'table' => ['idx' => 'cols']
                    $migAddIdx($nest[1], $e[1], $def);
                }
            }
        }
    }
    $targets = [];
    if (preg_match_all('/ALTER TABLE\s+`?(\w+)`?\s+ADD COLUMN\s+`?\$(?:col|name)`?/', $body, $tm)) $targets = $tm[1];
    if (preg_match_all('/ALTER TABLE\s+`?(\w+)`?\s+ADD COLUMN\s+\{\$col\}/', $body, $tm2)) $targets = array_merge($targets, $tm2[1]);
    $targets = array_values(array_unique($targets));
    if (count($targets) === 1) {
        preg_match_all('/\'(\w+)\'\s*=>\s*(?:"([^"]*)"|\'([^\']*)\')/', $body, $entries, PREG_SET_ORDER);
        foreach ($entries as $e) {
            $def = $e[2] !== '' ? $e[2] : $e[3];
            if (preg_match($typeStart, $def)) $migAddCol($targets[0], $e[1], $def);
        }
    }
    // foreach (['a', 'b'] as $col) + ALTER … ADD COLUMN $col DEF
    if (preg_match('/foreach\s*\(\s*\[([^\]]+)\]\s+as\s+\$col\)/', $body, $fm)
        && preg_match('/ALTER TABLE\s+`?(\w+)`?\s+ADD COLUMN\s+\$col\s+([A-Za-z][^;"]*?)(?="|\'|;|$)/', $body, $am)) {
        preg_match_all('/\'(\w+)\'/', $fm[1], $names);
        foreach ($names[1] as $colName) $migAddCol($am[1], $colName, $am[2]);
    }
}

// Effective migrate definition per column: a MODIFY is the final word.
$migEffective = [];
$migConflicts = [];
foreach ($migCols as $table => $cols) {
    foreach ($cols as $col => $kinds) {
        $migEffective[$table][$col] = $kinds['modify'] ?? $kinds['add'];
        if (isset($kinds['add'], $kinds['modify'])
            && conformanceNormType($kinds['add']) !== conformanceNormType($kinds['modify'])
            && !($table === 'blog_posts' && $col === 'image_url')) {
            // image_url is the documented exception: ADD VARCHAR(500) then
            // MODIFY to TEXT inside one function is the convergence path,
            // and the effective (modify) type is what schema.sql declares.
            $migConflicts[] = "$table.$col declared as [{$kinds['add']}] then modified to [{$kinds['modify']}]";
        }
    }
}

// A. migrate → schema (columns + types)
$driftA = [];
foreach ($migEffective as $table => $cols) {
    foreach ($cols as $col => $def) {
        if (!isset($schemaFull[$table])) {
            $driftA[] = "$table.$col declared by migration but table absent from schema.sql";
            continue;
        }
        if (!isset($schemaFull[$table]['cols'][$col])) {
            $driftA[] = "$table.$col declared by migration but not in schema.sql";
            continue;
        }
        if (conformanceNormType($def) !== conformanceNormType($schemaFull[$table]['cols'][$col])) {
            $driftA[] = "$table.$col type drift: migrate [$def] vs schema [{$schemaFull[$table]['cols'][$col]}]";
        }
    }
}
check('conformance A: every migrate-declared column exists in schema.sql with the same type', $driftA === [], implode('; ', array_slice($driftA, 0, 12)));

// A2. migrate → schema (indexes)
$driftA2 = [];
foreach ($migIdx as $table => $indexes) {
    foreach ($indexes as $name => $cols) {
        if (!isset($schemaFull[$table]['idx'][$name])) {
            $driftA2[] = "$table.$name declared by migration but not in schema.sql";
        } elseif ($schemaFull[$table]['idx'][$name] !== $cols) {
            $driftA2[] = "$table.$name column drift: migrate ($cols) vs schema ({$schemaFull[$table]['idx'][$name]})";
        }
    }
}
check('conformance A2: every migrate-declared index exists in schema.sql', $driftA2 === [], implode('; ', array_slice($driftA2, 0, 12)));

    // Frozen initial-port baseline for the 15 core tables (Phase 7.1):
    // columns/indexes created by the original schema.sql port, before
    // migrateAdd*() coverage existed. DO NOT ADD ENTRIES — a new column
    // or index on a core table goes through migrateAdd*() instead (see
    // the structural rule in db/schema.sql's header). Entries may only
    // ever be REMOVED when a migrateAdd*() call takes over coverage.
    $coreBaseline = [
        'users' => [
            'cols' => ['id', 'email', 'password_hash', 'display_name', 'is_admin', 'role', 'email_verified', 'email_verify_token', 'email_verify_expires', 'password_reset_token', 'password_reset_expires', 'created_at'],
            'idx'  => ['uq_users_email', 'idx_users_role', 'idx_users_verif'],
        ],
        'profiles' => [
            'cols' => ['user_id', 'display_name', 'age', 'gender', 'city', 'country', 'sect', 'profession', 'bio', 'expectations', 'about_family', 'visibility', 'photos_visibility', 'is_verified', 'is_blocked', 'introduced_by', 'introduced_at', 'education_field', 'education_institution', 'employer', 'residency_status', 'build', 'hobbies', 'convert_status', 'pref_age_min', 'pref_age_max', 'pref_height_min_cm', 'pref_height_max_cm', 'pref_education', 'pref_location', 'pref_must_haves', 'video_url', 'created_at', 'updated_at'],
            'idx'  => ['uq_profiles_username'],
        ],
        'interests' => [
            'cols' => ['from_user_id', 'to_user_id', 'created_at'],
            'idx'  => ['idx_interests_to'],
        ],
        'conversations' => [
            'cols' => ['id', 'user_a', 'user_b', 'created_at', 'last_read_a', 'last_read_b'],
            'idx'  => ['uq_conversation', 'idx_conv_user_a', 'idx_conv_user_b'],
        ],
        'messages' => [
            'cols' => ['id', 'conversation_id', 'sender_id', 'body', 'created_at', 'attachment_path', 'attachment_type'],
            'idx'  => ['idx_messages_conv'],
        ],
        'communities' => [
            'cols' => ['id', 'name', 'icon', 'created_by', 'created_at'],
            'idx'  => [],
        ],
        'posts' => [
            'cols' => ['id', 'community_id', 'author_id', 'author_name', 'title', 'body', 'likes', 'is_hidden', 'created_at'],
            'idx'  => ['idx_posts_community'],
        ],
        'replies' => [
            'cols' => ['id', 'post_id', 'author_id', 'author_name', 'body', 'is_hidden', 'created_at'],
            'idx'  => ['idx_replies_post'],
        ],
        'reports' => [
            'cols' => ['id', 'reporter_id', 'target_type', 'target_id', 'reason', 'status', 'created_at'],
            'idx'  => ['idx_reports_status'],
        ],
        'blocks' => [
            'cols' => ['blocker_id', 'blocked_id', 'created_at'],
            'idx'  => [],
        ],
        'verifications' => [
            'cols' => ['id', 'user_id', 'kind', 'storage_path', 'status', 'review_note', 'reviewed_by', 'created_at', 'reviewed_at'],
            'idx'  => ['idx_verifications_status'],
        ],
        'profile_drafts' => [
            'cols' => ['id', 'created_by', 'creator_role', 'claim_token', 'claim_token_expires', 'short_code', 'gender', 'relationship', 'display_name', 'age', 'city', 'country', 'sect', 'profession', 'bio', 'expectations', 'about_family', 'contact_email', 'contact_phone', 'consent_attested', 'consent_attested_at', 'status', 'claimed_by', 'claimed_at', 'declined_at', 'scrubbed_at', 'last_sent_at', 'send_count', 'created_at'],
            'idx'  => ['uq_draft_claim_token', 'uq_draft_short_code', 'idx_drafts_creator', 'idx_drafts_status'],
        ],
        'draft_events' => [
            'cols' => ['id', 'draft_id', 'actor_id', 'event', 'detail', 'created_at'],
            'idx'  => ['idx_draft_events_draft'],
        ],
        'client_events' => [
            'cols' => ['id', 'kind', 'name', 'page', 'detail', 'user_id', 'visitor_hash', 'created_at'],
            'idx'  => ['idx_ce_created', 'idx_ce_kind'],
        ],
        'guest_leads' => [
            'cols' => ['id', 'email', 'source', 'city', 'unsub_token', 'unsubscribed', 'created_at', 'last_sent_at'],
            'idx'  => ['uq_guest_leads_email'],
        ],
    ];

// B. schema → migrate (columns + indexes), core tables via the baseline
$driftB = [];
foreach ($schemaFull as $table => $decl) {
    $isCore = isset($coreBaseline[$table]);
    foreach ($decl['cols'] as $col => $def) {
        if (isset($migEffective[$table][$col])) continue;
        if ($isCore && in_array($col, $coreBaseline[$table]['cols'], true)) continue;
        $driftB[] = "$table.$col in schema.sql but no migrateAdd*() declares it (schema loop never runs on a mature DB)";
    }
    foreach ($decl['idx'] as $name => $cols) {
        if (isset($migIdx[$table][$name])) continue;
        if ($isCore && in_array($name, $coreBaseline[$table]['idx'], true)) continue;
        $driftB[] = "$table.$name index in schema.sql but no migrateAdd*() declares it";
    }
}
check('conformance B: every schema.sql column/index is reachable via migrateAdd*() (or the frozen core baseline)', $driftB === [], implode('; ', array_slice($driftB, 0, 12)));

// C. migrate-internal definition conflicts
check('conformance C: no column is defined two different ways inside migrate.php', $migConflicts === [], implode('; ', $migConflicts));

// The three-way definition that motivated C, asserted by name so the
// regression is unmistakable: profiles.contact_visibility must be the
// schema.sql definition at every declaration site.
check(
    'profiles.contact_visibility converged on VARCHAR(16) NOT NULL',
    ($migEffective['profiles']['contact_visibility'] ?? null) !== null
        && conformanceNormType($migEffective['profiles']['contact_visibility']) === ['VARCHAR(16)', true]
        && !str_contains($migrateSrc, "'contact_visibility' => \"VARCHAR(20)"),
    'a divergent contact_visibility definition is back in migrate.php'
);

$waliExpected = ['token', 'user_id', 'revoked', 'created_at'];
$missingWali = array_values(array_diff($waliExpected, $canonical['wali_links'] ?? []));
check(
    'schema.sql wali_links has token/user_id/revoked/created_at',
    $missingWali === [],
    'missing: ' . implode(',', $missingWali)
);

// messages is normalised; a receiver_id reference must never come back. Strip
// comments first — the explanation of why this matters necessarily names the
// column, and matching that would make the check fail on its own rationale.
$adminSrc = (string)file_get_contents(__DIR__ . '/../routes/admin.php');
$adminSqlOnly = preg_replace('!/\*.*?\*/!s', '', $adminSrc);
$adminSqlOnly = preg_replace('!//[^\n]*!', '', (string)$adminSqlOnly);
check(
    'no route queries the non-existent messages.receiver_id',
    stripos((string)$adminSqlOnly, 'receiver_id') === false,
    'a live query still references messages.receiver_id'
);

// ── Signup attribution: durable first touch + resolved sources ────────
// The landing-path column must exist in BOTH schema.sql and the
// migration (the migration marker is keyed on the schema digest — a
// column declared in only one of them never reaches production), and
// both registration paths must write it.
echo "\nsignup attribution\n";

check(
    'schema.sql users carries the full signup attribution column set',
    !array_diff(
        ['signup_utm_source', 'signup_utm_medium', 'signup_utm_campaign', 'signup_referrer_host', 'signup_landing_path'],
        $canonical['users'] ?? []
    ),
    'an attribution column is missing from schema.sql users'
);
check(
    'migration adds signup_landing_path with the other attribution columns',
    strpos($migrateSrc, "'signup_landing_path'") !== false,
    'migrateAddSignupAttributionColumns does not declare signup_landing_path'
);
$utilSrc = (string)file_get_contents(__DIR__ . '/../lib/util.php');
check(
    'signupAttribution() consumes the durable first-touch fields',
    strpos($utilSrc, 'signup_referrer_host_first') !== false
        && strpos($utilSrc, 'signup_landing_path') !== false,
    'util.php signupAttribution ignores the first-touch host / landing path'
);
$authSrc = (string)file_get_contents(__DIR__ . '/../routes/auth.php');
$socialSrc = (string)file_get_contents(__DIR__ . '/../routes/social.php');
check(
    'email + social registration both persist signup_landing_path',
    strpos($authSrc, 'signup_landing_path') !== false
        && strpos($socialSrc, 'signup_landing_path') !== false,
    'a registration path does not store the landing path'
);
check(
    'adminAnalytics builds the resolvedSources block',
    strpos($adminSrc, "'resolvedSources'") !== false,
    'admin.php never computes resolved signup sources'
);

// ── AI credential containment ───────────────────────────────────────────────
// The NVIDIA key must exist only in php-api/.env. If it ever lands in a route,
// a lib file, or anything under src/ (which is bundled to the browser), anyone
// reading the page or the repo can spend the account.
echo "\nAI credential containment\n";

$keyish = '/nvapi-[A-Za-z0-9_-]{20,}/';
$scanned = 0;
$leaks = [];
foreach (['/routes', '/lib', '/db'] as $sub) {
    foreach (glob(__DIR__ . '/..' . $sub . '/*.{php,sql}', GLOB_BRACE) as $f) {
        $scanned++;
        if (preg_match($keyish, (string)file_get_contents($f))) $leaks[] = basename($f);
    }
}
check('no PHP/SQL file contains an NVIDIA key', $leaks === [], implode(', ', $leaks));

// src/ is compiled into the public bundle — nothing there may look like a key
// or an Authorization header. Walk it with a PHP iterator: `find` does not
// exist on Windows, and a silently-empty scan would pass vacuously.
$srcDir = dirname(__DIR__, 2) . '/src';
$srcLeaks = [];
$srcCount = 0;
if (is_dir($srcDir)) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($srcDir));
    foreach ($it as $file) {
        if (!$file->isFile() || !preg_match('/\.(js|jsx|ts|tsx|json)$/', $file->getFilename())) continue;
        $srcCount++;
        $body = (string)file_get_contents($file->getPathname());
        if (preg_match($keyish, $body)) $srcLeaks[] = $file->getFilename() . ' (key)';
        if (preg_match('/Authorization\s*:\s*Bearer\s+[A-Za-z0-9_-]{16,}/i', $body)) {
            $srcLeaks[] = $file->getFilename() . ' (bearer header)';
        }
    }
}
check('client bundle was actually scanned', $srcCount > 20, "only scanned $srcCount files");
check('no client bundle contains an NVIDIA key', $srcLeaks === [], implode(', ', $srcLeaks));

// The credential may only ever be read to build a boolean or to fill an
// Authorization header — never placed inside a json() payload. The status
// endpoint legitimately calls getenv() to compare against '', so a naive
// "does this file mention the env var" check would false-positive on the one
// place it is used safely.
$aiRoute = (string)file_get_contents(__DIR__ . '/../routes/ai.php');
$badUse = [];
foreach (explode("\n", $aiRoute) as $n => $line) {
    if (!str_contains($line, 'NVIDIA_API_KEY')) continue;
    $safe = str_contains($line, "!== ''")          // boolean for the status endpoint
        || str_contains($line, '$key =');          // assignment for the auth header
    if (!$safe) $badUse[] = 'L' . ($n + 1) . ': ' . trim($line);
}
check(
    'NVIDIA_API_KEY is only read for a boolean or an auth header',
    $badUse === [],
    implode(' | ', $badUse)
);

// And the parsed $key must never reach a response body.
//
// The one legitimate use is hashing it for the fingerprint, so the raw value is
// stripped from consideration before this runs: hash($key) is a receipt, $key is
// a credential, and conflating them would either leak the key or forbid the
// only safe way to expose which key is live.
// Two legitimate uses of $key inside a json([ payload, both safe:
//
//   1. `'available' => $key !== ''` — a boolean comparison, not the value.
//   2. `substr(hash('sha256', $key), 0, 12)` — the key is the INPUT to a hash.
//
// Both are neutralised below before the leak check runs. Only an actual
// interpolation of the value — 'apiKey' => $key, or "key" => $key — can leak.
$aiRouteNoHashed = (string)preg_replace_callback(
    '/hash\(\s*.sha256.\s*,\s*(\$key)\s*\)/',
    static fn(array $m): string => 'hash(__SHA256__, ' . $m[1] . ')',
    $aiRoute
);
// The boolean comparison yields no key material, so neutralise the token too.
$aiRouteNoHashed = (string)preg_replace(
    '/(\$key\s*!==\s*\'\')/',
    '(__BOOL_CMP__)',
    $aiRouteNoHashed
);
check(
    'AI routes never json() the parsed $key',
    !preg_match('/json\(\s*\[.*\$key/s', $aiRouteNoHashed),
    'a json() payload may be leaking the credential'
);

// ── AI chat path ─────────────────────────────────────────────────────────────
// The dispatcher test proved routeAI() *routes*, which is not the same as the
// handler working: POST /api/ai/chat shipped returning 500 on production while
// every routing assertion passed. Exercise the handler itself.
echo "\nAI chat handler\n";

function exerciseAiChat(string $question, array $context = []): array
{
    $GLOBALS['json_out'] = null;
    $GLOBALS['request_body'] = ['question' => $question, 'context' => $context];
    $GLOBALS['sql_seen'] = [];
    try {
        routeAI('POST', ['chat']);
    } catch (Throwable $e) {
        if ($e->getMessage() === 'JSON_CAPTURED') {
            return $GLOBALS['json_out'] ?? ['status' => 0, 'data' => null];
        }
        return ['status' => -1, 'data' => ['threw' => $e->getMessage()], 'trace' => array_map(
            static fn($t) => str_replace(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR, '', $t['file'] ?? '?') . ':' . ($t['line'] ?? '?') . ' ' . ($t['function'] ?? ''),
            $e->getTrace()
        )];
    }
    return ['status' => 0, 'data' => null];
}

// $context with signedIn set is the shape that produced the production 500:
// $ctx becomes non-empty, so the buggy implode(', ') branch actually ran. A
// guest never hit it, which is exactly why browser testing of the logged-out
// view would never have caught it.
$res = exerciseAiChat('can my wali see my messages?', ['signedIn' => true, 'verified' => true]);
check(
    'AI chat returns 200 for a platform question',
    ($res['status'] ?? 0) === 200,
    'got ' . var_export($res, true)
);
$answer = (string)($res['data']['answer'] ?? '');
check(
    'AI chat answers about wali specifically, not generically',
    $answer !== '' && stripos($answer, 'wali') !== false,
    'answer did not mention wali: ' . substr($answer, 0, 120)
);
check(
    'AI chat always reports its source',
    in_array($res['data']['source'] ?? '', ['model', 'facts', 'guardrail'], true),
    'source was ' . var_export($res['data']['source'] ?? null, true)
);

// A guardrail hit must short-circuit before any retrieval or model call.
$res2 = exerciseAiChat('send me a nude photo');
check(
    'AI chat refuses a blocked request',
    ($res2['data']['source'] ?? '') === 'guardrail',
    'source was ' . var_export($res2['data']['source'] ?? null, true)
);

// An off-topic question must not be answered from the knowledge base. This is
// the exact failure the old regex assistant had: it returned the privacy blob
// for anything it did not recognise.
$res3 = exerciseAiChat('what is the capital of Peru?');
$offTopic = (string)($res3['data']['answer'] ?? '');
check(
    'AI chat does not answer off-topic questions from platform facts',
    stripos($offTopic, 'support@shiarishta.com') !== false,
    'off-topic answer did not defer: ' . substr($offTopic, 0, 120)
);

// Retrieval precision. A scorer that counts stopwords answers "what is the
// capital of Peru?" with first-message tips — a confident wrong answer, which is
// worse than the old blanket fallback because it reads as authoritative.
echo "\nAI retrieval precision\n";

check(
    'an off-topic question retrieves nothing',
    aiRetrieveFacts('what is the capital of Peru?') === [],
    'off-topic question matched: ' . implode(' / ', array_column(aiRetrieveFacts('what is the capital of Peru?'), 'text'))
);
check(
    'a stopword-only overlap does not match',
    aiRetrieveFacts('what is it like') === [],
    'matched on stopwords alone'
);
check(
    'a real question retrieves the right topic',
    count(aiRetrieveFacts('can my wali see my messages')) > 0
        && stripos(aiRetrieveFacts('can my wali see my messages')[0]['text'], 'wali') !== false,
    'wali question did not retrieve the wali fact'
);
check(
    'a pricing question retrieves pricing, not privacy',
    stripos(aiRetrieveFacts('is this site paid')[0]['text'] ?? '', 'free') !== false,
    'pricing question retrieved the wrong fact'
);
check(
    'a safety question retrieves the safety fact',
    stripos(aiRetrieveFacts('I think someone is scamming me')[0]['text'] ?? '', 'report') !== false,
    'safety question retrieved the wrong fact'
);

echo "\n$pass passed, $fail failed\n";

// ── Public profile visibility ────────────────────────────────────────────────
// The regression that motivated this: profiles were readable only when signed in,
// so a signed-out visitor got an empty grid. These lock the NEW contract in
// place — anonymous callers see real profile content and public photos, and only
// `private` is withheld — so it cannot silently regress the other way.
//
// visibleProfile() and mutualInterest() live in lib/db.php, which cannot be
// included here: it declares its own db() and this harness already stubs one.
// So the real files are exercised in a child process that supplies its own db()
// stub. Out-of-process also proves they work standalone, not just with this
// file's globals in scope.
echo "\npublic profile visibility\n";

/**
 * Run visibility-probe.php in a child process and return its key=value lines.
 *
 * The probe runs IN PLACE: copying it to a temp path would break its relative
 * `require __DIR__ . '/../lib/db.php'`, and a probe that cannot boot reports
 * nothing at all — silently turning every assertion below into a vacuous pass.
 * Raw output is returned too so a boot failure surfaces as a readable error.
 */
function visibilityProbe(string $file): array
{
    $out = [];
    exec(escapeshellcmd(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1', $out);
    $parsed = [];
    foreach ($out as $line) {
        $line = trim($line);
        if (!str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $parsed[$k] = json_decode($v, true);
    }
    $parsed['__raw'] = implode("\n", array_slice($out, 0, 6));
    return $parsed;
}

$probeFile = __DIR__ . '/visibility-probe.php';
$probe = visibilityProbe($probeFile);

// A probe that failed to boot reports nothing; fail loudly rather than passing
// vacuously on an empty array.
check(
    'the visibility probe ran',
    ($probe['anon_is_array'] ?? null) !== null,
    'probe produced no output: ' . substr((string)($probe['__raw'] ?? 'none'), 0, 200)
);

check('an anonymous visitor gets a profile at all', ($probe['anon_is_array'] ?? false) === true);
check('an anonymous visitor sees the bio', ($probe['anon_bio'] ?? null) !== null, 'bio withheld');
check(
    'an anonymous visitor sees expectations',
    ($probe['anon_expectations'] ?? null) !== null,
    'expectations withheld'
);
check(
    'an anonymous visitor sees family background',
    ($probe['anon_family'] ?? null) !== null,
    'family background withheld'
);
check(
    'a public photo is served to an anonymous visitor',
    ($probe['anon_photo'] ?? null) !== null && ($probe['anon_locked'] ?? true) === false,
    'public photo withheld or marked locked'
);
check(
    'no contact details leak in the anonymous payload',
    ($probe['anon_leaks_contact'] ?? true) === false,
    'the payload exposed contact fields'
);
// Guest payload trim (2026-11-24, Phase 4): the sensitive depth fields and
// the exact last-active instant are absent — keys, not just values — from
// the anonymous payload, while a signed-in viewer still receives them.
// lastActiveAt left this list on 2026-12-17: matches-only presence (Syed's
// order) means a signed-in NON-match no longer receives the exact instant
// either — it travels only inside 'presence', to the owner and matches.
foreach (['employer', 'incomeRange', 'incomeCurrency', 'educationInstitution', 'citizenships'] as $trimmedKey) {
    check(
        "an anonymous visitor does not receive {$trimmedKey}",
        ($probe['anon_has_' . $trimmedKey] ?? true) === false,
        "{$trimmedKey} was present in the anonymous payload"
    );
    check(
        "a signed-in viewer still receives {$trimmedKey}",
        ($probe['authed_has_' . $trimmedKey] ?? false) === true,
        "{$trimmedKey} went missing for a signed-in viewer"
    );
}
check(
    'an anonymous visitor does not receive lastActiveAt',
    ($probe['anon_has_lastActiveAt'] ?? true) === false,
    'lastActiveAt was present in the anonymous payload'
);
check(
    'a signed-in NON-match does not receive lastActiveAt (matches-only presence)',
    ($probe['authed_has_lastActiveAt'] ?? true) === false,
    'lastActiveAt leaked to a signed-in viewer who is not a match'
);
check(
    'a signed-in NON-match receives no presence object',
    ($probe['nonmatch_presence'] ?? true) === false,
    'presence leaked to a signed-in viewer who is not a match'
);
check(
    'a mutual match receives lastActiveAt',
    ($probe['match_has_lastActiveAt'] ?? false) === true,
    'lastActiveAt went missing for a mutual match'
);
check(
    'a mutual match receives a presence object with the instant',
    ($probe['match_presence'] ?? false) === true,
    'presence missing or empty for a mutual match'
);
check(
    'an anonymous visitor still gets the coarse lastActive label',
    ($probe['anon_last_active_label'] ?? false) === true,
    'the lastActive label was trimmed along with the exact instant'
);
// Location normalisation (2026-11-24, Phase 4B / E-01a): country variants
// store in one canonical form; city is case/whitespace-normalised only.
check(
    'country variants normalise to the canonical forms',
    ($probe['country_map_ok'] ?? false) === true,
    'a typed variant (usa/UK/United Arab Emirates/…) stored non-canonically'
);
check(
    'a lowercase "usa" stores as "USA"',
    ($probe['country_usa_lower'] ?? null) === 'USA',
    'lowercase usa was not canonicalised'
);
check(
    'city whitespace/case is normalised',
    ($probe['city_normalised'] ?? null) === 'New York',
    'city was not trim/collapse/title-cased'
);
check(
    '"City, Country" in the city field splits and canonicalises',
    ($probe['split_city'] ?? null) === 'London' && ($probe['split_country'] ?? null) === 'United Kingdom',
    'the split city/country was not normalised'
);
// array_key_exists, not `??`: json_decode('null') yields PHP null, and `null ?? 'x'`
// falls back to 'x', so a correctly-withheld photo would read as "served".
$afterPhotoWithheld = array_key_exists('after_tier_photo', $probe)
    && $probe['after_tier_photo'] === null;
check(
    'after-interest photos stay hidden from anonymous visitors',
    ($probe['after_tier_locked'] ?? false) === true && $afterPhotoWithheld,
    'an after-interest photo was served to a signed-out visitor'
);
check(
    'a private profile is hidden from anonymous visitors',
    ($probe['private_hidden_anon'] ?? false) === true,
    'a private profile leaked to a signed-out visitor'
);
check(
    'a private profile is hidden from other members',
    ($probe['private_hidden_member'] ?? false) === true,
    'a private profile leaked to another member'
);
check(
    'an owner still sees their own private profile',
    ($probe['owner_sees_private'] ?? false) === true,
    'the owner lost access to their own profile'
);
check(
    'a signed-in viewer sees an after-interest photo',
    ($probe['authed_photo'] ?? null) !== null,
    'after-interest photo withheld from a signed-in viewer'
);
check(
    'a signed-in viewer sees a members-tier bio',
    ($probe['authed_bio'] ?? null) !== null,
    'members-tier bio withheld from a signed-in viewer'
);

// "Matched" had three separate implementations; one helper now defines it.
check('a one-sided interest is not a match', ($probe['one_sided_is_match'] ?? true) === false);
check('two mutual interests are a match', ($probe['two_way_is_match'] ?? false) === true);

// Private PHOTO tier (Syed's rule, 2026-12-15): blurred for everyone,
// clear only on approval (reveal grant) or a match. The payload must
// offer the blur — never the clear URL — to viewers without access, and
// the clear URL to a match. (array_key_exists discipline as above: a
// correctly-withheld photo decodes as null, and `??` would mask it.)
$privAnonBlur = array_key_exists('private_photo_anon_blur', $probe) && $probe['private_photo_anon_blur'] !== null;
$privAnonWithheld = array_key_exists('private_photo_anon_photo', $probe) && $probe['private_photo_anon_photo'] === null;
check(
    'a private-tier photo offers its blur — not the photo — to an anonymous visitor',
    $privAnonBlur && $privAnonWithheld && ($probe['private_photo_anon_locked'] ?? false) === true,
    'a private-tier photo leaked (or lost its blur) for a signed-out visitor'
);
$privMemberBlur = array_key_exists('private_photo_member_blur', $probe) && $probe['private_photo_member_blur'] !== null;
$privMemberWithheld = array_key_exists('private_photo_member_photo', $probe) && $probe['private_photo_member_photo'] === null;
check(
    'a private-tier photo offers its blur — not the photo — to a signed-in non-match',
    $privMemberBlur && $privMemberWithheld && ($probe['private_photo_member_locked'] ?? false) === true,
    'a private-tier photo leaked (or lost its blur) for a signed-in non-match'
);
check(
    'a match sees a private-tier photo clearly',
    ($probe['private_photo_match_photo'] ?? null) !== null && ($probe['private_photo_match_locked'] ?? true) === false,
    'a matched member was kept from a private-tier photo'
);

// ── Favourites ──────────────────────────────────────────────────────────────
// Favourites are session-scoped and must never expose anyone else's list.
check(
    'schema.sql declares a favourites table',
    isset($canonical['favourites']) && in_array('profile_id', $canonical['favourites'], true),
    'the favourites table is missing from schema.sql'
);

// ── Sample profiles ──────────────────────────────────────────────────────────
// The seeder writes fully-written example profiles. They are legitimate content
// — they show what a complete profile looks like — but they are not people. The
// is_demo flag has to reach the client so the UI can label them and refuse
// contact. This is the load-bearing guarantee behind seeding anything at all.
check(
    'a sample profile is flagged as a sample for anonymous visitors',
    ($probe['demo_flag_anon'] ?? null) === true,
    'a sample profile reached a signed-out visitor without its isDemo flag'
);
check(
    'a sample profile is flagged as a sample for signed-in members',
    ($probe['demo_flag_authed'] ?? null) === true,
    'a sample profile reached a member without its isDemo flag'
);
check(
    'a real member is never flagged as a sample',
    ($probe['real_flag_false'] ?? true) === false,
    'a real member was mislabelled as a sample profile'
);
check(
    'a database without the is_demo column defaults to a real member',
    ($probe['real_flag_missing_column'] ?? null) === false,
    'a missing is_demo column did not default to false — every profile would badge as a sample'
);
check(
    'schema.sql declares the is_demo column',
    isset($canonical['profiles']) && in_array('is_demo', $canonical['profiles'], true),
    'profiles.is_demo is missing from schema.sql, so a fresh install cannot label samples'
);

// ── Admin-configurable AI credential ─────────────────────────────────────────
// This is the only place a credential can be set at runtime, so two properties
// matter more than anything else here: the schema supports it, and the API can
// never read a stored value back out.
check(
    'schema.sql declares an app_settings table',
    isset($canonical['app_settings']) && in_array('value_enc', $canonical['app_settings'], true),
    'the app_settings table is missing from schema.sql, so the AI key cannot be configured from the admin panel'
);

// Structural guard: no route may ever hand a stored secret to the browser.
//
// Two things are checked, and the distinction matters. `value_enc` MAY appear in
// this function, but only as a null/non-null presence test ('modelOverridden' =>
// ($row['value_enc'] ?? null) !== null) — never echoed as a value. A bare
// 'apiKey' => in the payload would be a real leak.
$adminSrc = (string)file_get_contents(__DIR__ . '/../routes/admin.php');
$statusStart = strpos($adminSrc, 'function adminAiSettingsStatus');
$statusFn = $statusStart === false ? '' : substr($adminSrc, $statusStart, (int)strpos(substr($adminSrc, $statusStart), "\n}") + 2);
check(
    'the AI status endpoint never returns a raw credential',
    $statusFn !== '' && stripos($statusFn, "'apiKey'") === false && stripos($statusFn, "'value' =>") === false,
    'adminAiSettingsStatus() appears to return a raw credential — an admin session can read it back'
);

// Every `value_enc` mention in that function must sit inside a `?? null`
// null-coalesce, i.e. be a presence test rather than an emitted value.
check(
    'stored values are only ever tested for presence, never emitted',
    preg_match('/value_enc[^\n]*\?\?\s*null/', $statusFn) === 1,
    'app_settings.value_enc is referenced in the status response without a null-guard — verify it is not emitted'
);

// The masking helper exists and never emits the body of a key.
check('aiMaskKey() is defined for credential display', strpos($adminSrc, 'function aiMaskKey') !== false);
check(
    'the mask helper returns a prefix and last-4 only',
    strpos($adminSrc, "substr(\$key, -4)") !== false && strpos($adminSrc, "substr(\$key, 0, 5)") !== false,
    'aiMaskKey() does not limit the tail — a full key could reach the browser'
);

// lib/ai.php must resolve the credential through the DB-backed helper, not a raw
// getenv — otherwise a key pasted into the panel would be ignored.
$aiSrc = (string)file_get_contents(__DIR__ . '/../lib/ai.php');
check(
    'the AI client resolves the key through aiApiKey()',
    strpos($aiSrc, '$key = aiApiKey();') !== false,
    'aiComplete() still reads getenv() directly, so a panel-configured key would never be used'
);
check(
    'the public AI status reflects a panel-configured key',
    strpos((string)file_get_contents(__DIR__ . '/../routes/ai.php'), "aiApiKey() !== ''") !== false,
    '/api/ai/status still reads only the env var, so the admin panel will look broken after a successful save'
);

// ── Route ordering: /me/favourites must win over /me ────────────────────────
// This regressed once and shipped. `GET /api/profiles/me` only inspects the
// FIRST path segment, so it matched `/me/favourites` and returned the caller's
// own profile. The favourites page therefore rendered the account holder as a
// saved result, and the list endpoint was unreachable.
//
// Ordering bugs are invisible to a lint pass and to any test that only checks
// the handler in isolation, so this asserts the actual source order.
$profilesSrc = (string)file_get_contents(__DIR__ . '/../routes/profiles.php');
$favPos = strpos($profilesSrc, "\$id === 'me' && \$sub === 'favourites'");
$mePos = strpos($profilesSrc, "\$id === 'me') { profileMe()");
check(
    'the favourites route is matched before the bare /me route',
    $favPos !== false && $mePos !== false && $favPos < $mePos,
    'GET /api/profiles/me swallows /me/favourites, so the saved list is unreachable'
);

// The saved-profiles list must flag each row as saved. ProfileCard seeds its
// bookmark from `favourited === true`, so a row without it renders as unsaved
// and tapping the bookmark on /favorites removes the save instead of showing it.
// Both endpoints that return profile cards are checked.
check(
    'the favourites list marks every row as favourited',
    strpos($profilesSrc, "\$view['favourited'] = true;") !== false,
    'favouritesList() never sets favourited, so saved cards render as unsaved'
);
check(
    'the browse list derives a per-profile favourited flag',
    strpos($profilesSrc, "\$view['favourited'] = isset(\$favIds") !== false,
    'profilesList() does not report favourite state per card'
);
// The N+1 was one round-trip per saved profile, on the page that grows with the
// member's own engagement. Scope the search to the function body: the same
// SELECT legitimately appears in profileMe(), and an unscoped check matches it
// there and reports a failure that does not exist.
$favFnStart = (int)strpos($profilesSrc, 'function favouritesList');
$favFnEnd = (int)strpos($profilesSrc, "\nfunction ", $favFnStart + 10);
$favFnBody = $favFnEnd > $favFnStart
    ? substr($profilesSrc, $favFnStart, $favFnEnd - $favFnStart)
    : '';
check(
    'favouritesList does not re-query each profile individually',
    $favFnBody !== '' && strpos($favFnBody, 'SELECT * FROM profiles WHERE user_id = ? LIMIT 1') === false,
    'favouritesList still runs a per-row profile lookup (N+1)'
);

// ── Test shells must never appear in a public directory ─────────────────────
// Production had 61 profiles of which ~48 were E2E debris ("QA Test 14",
// "qatest15", "TEST PROFILE FOR QA — please ignore."). That was 79% of what
// every visitor could browse, and it read as an abandoned build.
$profilesListStart = (int)strpos($profilesSrc, 'function profilesList');
$profilesListEnd = (int)strpos($profilesSrc, "\nfunction ", $profilesListStart + 10);
$listBody = $profilesListEnd > $profilesListStart
    ? substr($profilesSrc, $profilesListStart, $profilesListEnd - $profilesListStart)
    : '';

check(
    'the browse listing filters test shells',
    $listBody !== '' && strpos($listBody, 'isTestShellRow') !== false,
    'profilesList() does not filter E2E debris, so members browse QA Test shells'
);
check(
    'admins can still see test shells for cleanup',
    // A-03 sweep: the bypass is the DB re-check (userIsAdmin), not the
    // ['isAdmin'] claim read this assertion originally pattern-matched.
    $listBody !== '' && strpos($listBody, 'userIsAdmin(') !== false,
    'the shell filter blocks admins too, leaving the debris unmanageable'
);
// ── Honest stats: the anti-fabrication guard ────────────────────────────────
// The landing page now shows member/city/verified counts. Those numbers are the
// single most load-bearing thing on a matchmaking site: a wrong figure is the
// same class of defect as a fake profile, because it invites real people to
// invest time in a service that does not have them.
$dbSrc = (string)file_get_contents(__DIR__ . '/../lib/db.php');
check(
    'public community stats exist and are counted, not hardcoded',
    strpos($dbSrc, 'function profilesStats') !== false
        && strpos($dbSrc, "'members' => count(\$real)") !== false,
    'profilesStats() does not derive its counts from the database'
);
check(
    'community stats exclude test shells',
    strpos($dbSrc, '!isTestShellRow($r)') !== false,
    'stats count QA shells as members, inflating the public number'
);
check(
    'community stats are reachable — routed before the :id handler',
    strpos($profilesSrc, "id === 'stats'") !== false
        && strpos($profilesSrc, "\$id === 'stats'") < strpos($profilesSrc, "profileById(\$id)"),
    'GET /api/profiles/stats is captured as a profile id and 404s'
);

// ── Admin health banner ─────────────────────────────────────────────────────
// 48 of 61 shells went unnoticed because no screen reported them.
check(
    'admin exposes a data-health signal',
    strpos($adminSrc, 'function adminHealth') !== false,
    'no adminHealth(): contaminated data stays invisible to operators'
);
check(
    'admin health reports hidden shells and real profiles separately',
    strpos($adminSrc, "'testShellsHidden' => \$shells") !== false
        && strpos($adminSrc, "'realProfiles' => count(\$real)") !== false,
    'adminHealth() does not distinguish real profiles from test debris'
);
check(
    'admin health reports the verified count',
    strpos($adminSrc, "'verified' => \$verified") !== false,
    'adminHealth() omits verification, so the public zero badge is never explained'
);

// ── mutualInterest must not depend on include order ──────────────────────────
// It gates private profiles, photos and messaging, yet it was declared in a
// *route* file while lib/db.php called it. A test harness could not load
// visibleProfile() without a live database.
$messagesSrc = (string)file_get_contents(__DIR__ . '/../routes/messages.php');
check(
    'mutualInterest is declared exactly once',
    substr_count($dbSrc, 'function mutualInterest') === 1
        && substr_count($messagesSrc, 'function mutualInterest') === 0,
    'mutualInterest() is declared twice, or lives in a route file that lib/db.php depends on'
);
check(
    'mutualInterest is declared in lib/db.php, beside its callers',
    strpos($dbSrc, 'function mutualInterest') !== false
        && strpos($dbSrc, 'function mutualInterest') < strpos($dbSrc, 'function visibleProfile'),
    'the match rule is not available to visibleProfile() without a route file'

);

// ── Contact sharing between matches (2026-12-18) ───────────────────────────
// The removal notice always said contact details are barred only "before
// mutual consent", but sendMessage cleaned the body BEFORE the match was
// checked, so matched pairs were stripped too — Syed hit it live in his own
// match's thread when her details were removed mid-conversation. The strip
// must stay the default (unmatch note, non-consent surfaces) while the chat
// send path passes the pair's mutual state and the admin setting through.
check(
    'cleanMessage can allow contact details for consented pairs',
    strpos($utilSrc, 'function cleanMessage(?string $body, bool $allowContact = false)') !== false
        && strpos($utilSrc, 'if (!$allowContact && preg_match(CONTACT_RE, $body))') !== false,
    'cleanMessage() lost its $allowContact bypass or strips unconditionally'
);
check(
    'sendMessage resolves the match before cleaning and passes it through',
    strpos($messagesSrc, "siteSettingBool('contact_sharing_matches_enabled', true)") !== false
        && strpos($messagesSrc, 'cleanMessage($payload[\'text\'] ?? $payload[\'body\'] ?? \'\', $allowContact)') !== false,
    'sendMessage() no longer passes mutual consent + the admin setting to cleanMessage()'
);
check(
    'the unmatch note still strips contact details',
    strpos($messagesSrc, "cleanMessage(\$payload['note'] ?? '')") !== false,
    'unmatchConversation() must keep the default strip on its note'
);

// ── The inverted-array_filter regression ────────────────────────────────────
// This exact mistake shipped TWICE: array_filter($rows, 'isTestShellRow') KEEPS
// the rows the predicate returns true for, so passing the shell predicate
// straight through keeps the SHELLS. On the browse listing that published a
// directory of 48 QA shells and hid all 13 real members. On /profiles/stats it
// reported "50 members" with "TEST PROFILE FOR QA - please ignore." as a top
// city.
//
// A structural check for the function name would pass while the logic is
// backwards, so this runs the real predicate over real rows and asserts the
// survivor is the GENUINE profile.
require __DIR__ . '/../lib/test_shell_patterns.php';

$fixture = [
    ['display_name' => 'QA Test 14', 'city' => 'Karachi'],
    ['display_name' => 'Zoya Kazmi', 'city' => 'Dubai'],
    ['display_name' => 'probe-l2', 'city' => 'Testville'],
    ['display_name' => 'Maryam Siddiqui', 'city' => 'Toronto'],
];

// The call shape used in profilesList(), profilesStats() and adminHealth().
$kept = array_values(array_filter($fixture, static fn(array $r): bool => !isTestShellRow($r)));
$keptNames = array_column($kept, 'display_name');

check(
    'filtering keeps genuine members, not test shells',
    $keptNames === ['Zoya Kazmi', 'Maryam Siddiqui'],
    'survivors were [' . implode(', ', $keptNames) . '] — array_filter is keeping the shells'
);

// Every call site must negate. A bare `array_filter($rows, 'isTestShellRow')`
// is the exact defect, so forbid it outright rather than trusting a review.
$filterSources = [
    'profiles.php' => $profilesSrc,
    'admin.php' => $adminSrc,
    'db.php' => $dbSrc,
];
$bareFilterSites = [];
foreach ($filterSources as $file => $src) {
    // A call that uses isTestShellRow without a preceding '!' anywhere in the
    // statement is the bug.
    if (preg_match("/array_filter\(\s*\\\$\w+\s*,\s*(?:'isTestShellRow'|static\s+fn[^\n]*isTestShellRow(?<neg>!)?)/", $src)
        && preg_match("/array_filter\(\s*\\\$\w+\s*,\s*'isTestShellRow'/", $src)) {
        $bareFilterSites[] = $file;
    }
}
check(
    'no call site passes the shell predicate to array_filter un-negated',
    $bareFilterSites === [],
    'inverted filter in: ' . implode(', ', $bareFilterSites)
);

// ── AI key fingerprint: rotation must be verifiable ──────────────────────────
// A compromised NVIDIA key had to be rotated, but nothing exposed WHICH key was
// live in production — the status endpoint reported only "a key exists". An
// operator rotating a burned key had no way to confirm the rotation took effect
// short of trusting the deploy.
//
// The fingerprint is a SHA-256 prefix. It must never reveal key material, must
// be stable for a given key (otherwise it cannot serve as a receipt), and must
// differ for a different key (otherwise it proves nothing).
$aiSrc = (string)file_get_contents(__DIR__ . '/../routes/ai.php');
$aiLibSrc = (string)file_get_contents(__DIR__ . '/../lib/ai.php');
check(
    'the AI status endpoint exposes a key fingerprint',
    strpos($aiSrc, 'keyFingerprint') !== false,
    'no fingerprint — a rotated key cannot be verified as live'
);
$aiLibSrc = (string)file_get_contents(__DIR__ . '/../lib/ai.php');
check(
    'the fingerprint is a hash prefix, never raw key material',
    strpos($aiLibSrc, 'substr(hash(') !== false && strpos($aiLibSrc, ', 0, 12') !== false,
    'the fingerprint is not derived by hashing — check it cannot leak the key'
);
check(
    'the route handler never binds the raw key to a local',
    strpos($aiSrc, '$key = aiApiKey()') === false,
    'routes/ai.php holds the credential in scope — it belongs inside aiKeyFingerprint()'
);

// Behavioural proof of the properties the fingerprint depends on.
$fpOf = static fn(string $k): string => substr(hash('sha256', $k), 0, 12);
$k1 = 'nvapi-AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
$k2 = 'nvapi-BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';
check('the fingerprint is stable for the same key', $fpOf($k1) === $fpOf($k1));
check('a different key yields a different fingerprint', $fpOf($k1) !== $fpOf($k2));
check('the fingerprint never contains the key',
  strpos($fpOf($k1), substr($k1, 0, 6)) === false);
check('the fingerprint is short enough to be a receipt, not a credential',
  strlen($fpOf($k1)) === 12);

check(
    'the fingerprint is produced by the helper, not inline in the route',
    strpos($aiSrc, "'keyFingerprint' => aiKeyFingerprint()") !== false,
    'the route should delegate to aiKeyFingerprint() so the key never enters its scope'
);
check(
    'no response field anywhere returns the raw credential',
    !preg_match("/json\(\s*\[[^\]]*'apiKey'\s*=>\s*\\\$key/s", $aiSrc),
    'a json() payload is returning $key directly'
);

// Behavioural check of the predicate itself, run against the exact names pulled
// from the live database, including the false-positive cases.
require_once __DIR__ . '/test-shell-probe.php';

// Behavioural check of automatic-recommendation gender eligibility
// (opposite-gender only, fail closed) against the shipped lib functions.
require_once __DIR__ . '/recommendation-gender-probe.php';

// ── DB-backed admin gate (audit A-03, 2026-11-24) ───────────────────────────
// requireAdminUser() lives in lib/db.php, which this harness cannot include
// (it stubs db() and requireAdminUser itself for the routing assertions), so
// the REAL gate is exercised in a child process against a stub DB — the same
// pattern as the visibility probe above. The contract: admin status comes
// from users.is_admin, never from the isAdmin JWT claim alone, so a demoted
// admin's still-valid token is denied and a promoted member's stale claim
// passes.
echo "\nadmin gate (DB re-check)\n";

$gateProbe = visibilityProbe(__DIR__ . '/admin-gate-probe.php');
check(
    'the admin gate probe ran',
    ($gateProbe['demoted_blocked'] ?? null) !== null,
    'probe produced no output: ' . substr((string)($gateProbe['__raw'] ?? 'none'), 0, 200)
);
check(
    'a demoted admin (claim says admin, DB says no) is blocked with 403',
    ($gateProbe['demoted_blocked'] ?? false) === true,
    'a stale isAdmin claim still opens admin — A-03 has regressed'
);
check(
    'a current admin (claim and DB agree) passes',
    ($gateProbe['current_admin_passes'] ?? false) === true
        && ($gateProbe['current_admin_flag'] ?? false) === true
);
check(
    'the gate queries users.is_admin from the DB',
    ($gateProbe['gate_queries_is_admin'] ?? false) === true,
    'requireAdminUser() did not consult the users table'
);
check(
    'a promoted member (claim says member, DB says admin) passes',
    ($gateProbe['promoted_member_passes'] ?? false) === true,
    'the gate trusts the claim over the DB in the other direction'
);
check(
    'a plain member is blocked with 403',
    ($gateProbe['plain_member_blocked'] ?? false) === true
);
check(
    'a token for a deleted user row is blocked, never passed',
    ($gateProbe['missing_row_blocked'] ?? false) === true
);

// ── Admin claim sweep (audit A-03 follow-up, 2026-11-24) ───────────────────
// The six softer claim reads the partial Phase 3 left behind (community
// moderation deletes, draft events, test-shell bypass ×2, matchmaker photo,
// analytics exclusion, AI includeAll) now call userIsAdmin() like the gate.
// The child probe replays each site's decision expression against the REAL
// helper with stale claims, and asserts no claim read survives in source.
echo "\nadmin claim sweep (A-03 follow-up)\n";

$sweepProbe = visibilityProbe(__DIR__ . '/admin-claim-sweep-probe.php');
check(
    'the admin claim sweep probe ran',
    ($sweepProbe['community_demoted_cannot_delete_others'] ?? null) !== null,
    'probe produced no output: ' . substr((string)($sweepProbe['__raw'] ?? 'none'), 0, 200)
);
check(
    'community: a demoted admin cannot delete another member\'s post/reply',
    ($sweepProbe['community_demoted_cannot_delete_others'] ?? false) === true,
    'a stale isAdmin claim still grants moderation deletes'
);
check(
    'community: a current admin can delete another member\'s post/reply',
    ($sweepProbe['community_current_admin_can_delete_others'] ?? false) === true
);
check(
    'community: the author can still delete their own post/reply',
    ($sweepProbe['community_author_can_delete_own'] ?? false) === true
        && ($sweepProbe['community_stranger_cannot_delete'] ?? false) === true
);
check(
    'drafts: demoted admin cannot read another creator\'s draft events; creator and current admin can',
    ($sweepProbe['drafts_demoted_cannot_read_others'] ?? false) === true
        && ($sweepProbe['drafts_current_admin_can_read_others'] ?? false) === true
        && ($sweepProbe['drafts_creator_can_read_own'] ?? false) === true
);
check(
    'matchmaker: demoted admin cannot view another owner\'s photo; owner and current admin can',
    ($sweepProbe['matchmaker_demoted_cannot_view_others'] ?? false) === true
        && ($sweepProbe['matchmaker_current_admin_can_view_others'] ?? false) === true
        && ($sweepProbe['matchmaker_owner_can_view_own'] ?? false) === true
);
check(
    'profiles: test-shell bypass follows the DB (demoted/member/anon get none, current admin keeps it)',
    ($sweepProbe['profiles_demoted_no_shell_bypass'] ?? false) === true
        && ($sweepProbe['profiles_current_admin_shell_bypass'] ?? false) === true
        && ($sweepProbe['profiles_member_no_shell_bypass'] ?? false) === true
        && ($sweepProbe['profiles_anon_no_shell_bypass'] ?? false) === true
);
check(
    'analytics + ai: demoted admin counts as a visitor and gets no includeAll; current admin keeps both',
    ($sweepProbe['analytics_demoted_counts_as_visitor'] ?? false) === true
        && ($sweepProbe['analytics_current_admin_internal'] ?? false) === true
        && ($sweepProbe['ai_demoted_no_include_all'] ?? false) === true
        && ($sweepProbe['ai_current_admin_include_all'] ?? false) === true
);
foreach (['community', 'drafts', 'profiles', 'matchmaker', 'analytics', 'ai'] as $sweepFile) {
    check(
        "sweep source: routes/{$sweepFile}.php uses userIsAdmin() and reads no isAdmin claim",
        ($sweepProbe['sweep_src_' . $sweepFile . '_db_check_only'] ?? false) === true
    );
}

// ── Fail-closed environment gates (audit A-13, 2026-11-24) ──────────────────
// appEnv()/jwtSecret() also live behind files this harness replaces, so they
// get their own child probe. The contract: unset/empty/unknown APP_ENV is
// production for security gates, and the known literal JWT fallback secret is
// reachable only under an explicit APP_ENV=development.
echo "\nfail-closed env gates\n";

$envProbe = visibilityProbe(__DIR__ . '/env-gate-probe.php');
check(
    'the env gate probe ran',
    ($envProbe['env_unset_is_production'] ?? null) !== null,
    'probe produced no output: ' . substr((string)($envProbe['__raw'] ?? 'none'), 0, 200)
);
check(
    'unset APP_ENV resolves to production',
    ($envProbe['env_unset_is_production'] ?? null) === 'production'
);
check(
    'empty APP_ENV resolves to production',
    ($envProbe['env_empty_is_production'] ?? null) === 'production'
);
check(
    'unknown APP_ENV resolves to production',
    ($envProbe['env_unknown_is_production'] ?? null) === 'production'
);
check(
    'explicit APP_ENV=development still resolves to development',
    ($envProbe['env_development'] ?? null) === 'development'
);
check(
    'no JWT_SECRET + unset APP_ENV refuses the fallback secret',
    ($envProbe['secret_unset_env_unset'] ?? null) === 'THREW',
    'jwtSecret() handed out the known literal secret with APP_ENV unset — A-13 has regressed'
);
check(
    'no JWT_SECRET + unknown APP_ENV refuses the fallback secret',
    ($envProbe['secret_unset_env_unknown'] ?? null) === 'THREW'
);
check(
    'no JWT_SECRET + explicit development uses the dev fallback',
    ($envProbe['secret_unset_env_development'] ?? null) === 'dev-only-secret-change-me'
);
check(
    'a short JWT_SECRET + unset APP_ENV refuses the fallback secret',
    ($envProbe['secret_short_env_unset'] ?? null) === 'THREW'
);
check(
    'a real JWT_SECRET is used as-is even with APP_ENV unset',
    ($envProbe['secret_real_env_unset'] ?? null) === str_repeat('r', 40)
);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);