<?php
// ─── Encryption at rest ──────────────────────────────────────────────────────
// AES-256-GCM via core OpenSSL. Applied to the two categories the Privacy
// Policy promises to protect: message bodies and uploaded verification files.
//
// Format (versioned, so keys can be rotated later without ambiguity):
//     v1:<base64 iv>:<base64 gcm tag>:<base64 ciphertext>
// GCM is authenticated, so a tampered row fails loudly instead of decrypting to
// garbage — we never surface that to a member as a message body.
//
// LEGACY ROWS: anything without the `v1:` prefix is passed through unchanged.
// That keeps an existing database readable across this upgrade; it also means a
// row written before the deploy is still served (in plaintext) until it is
// rewritten, so drain those with the re-encryption script when convenient.
declare(strict_types=1);

const AT_REST_PREFIX = 'v1:';
const AT_REST_CIPHER = 'aes-256-gcm';

// The data key is separate from JWT_SECRET on purpose: rotating either must not
// silently orphan the other. Falls back to a JWT_SECRET-derived key so a dev
// checkout works with no extra config, but production should set it explicitly.
function dataKey(): string
{
    static $key = null;
    if ($key !== null) return $key;

    $raw = trim((string)(getenv('DATA_ENCRYPTION_KEY') ?: ''));
    if ($raw === '') {
        $secret = (string)(getenv('JWT_SECRET') ?: '');
        if ($secret === '') {
            throw new RuntimeException('DATA_ENCRYPTION_KEY or JWT_SECRET must be set to encrypt at rest.');
        }
        // Development fallback only — deterministic derivation from the JWT key.
        $raw = hash('sha256', 'at-rest:' . $secret, true);
    } else {
        // Accept hex or base64 keys; otherwise use the raw bytes.
        $decoded = base64_decode($raw, true);
        $hex = @hex2bin($raw);
        $raw = ($decoded !== false && strlen($decoded) === 32) ? $decoded
             : (($hex !== false && strlen($hex) === 32) ? $hex
             : hash('sha256', $raw, true));
    }

    $key = $raw;
    return $key;
}

function encAtRest(string $plaintext): string
{
    if ($plaintext === '') return $plaintext;
    $iv = random_bytes(12);
    $tag = '';
    $ct = openssl_encrypt($plaintext, AT_REST_CIPHER, dataKey(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) {
        throw new RuntimeException('Failed to encrypt payload at rest.');
    }
    return AT_REST_PREFIX
        . base64_encode($iv) . ':'
        . base64_encode($tag) . ':'
        . base64_encode($ct);
}

function decAtRest(?string $stored): string
{
    $stored = (string)$stored;
    if ($stored === '' || !str_starts_with($stored, AT_REST_PREFIX)) {
        return $stored; // legacy plaintext row
    }

    $parts = explode(':', $stored, 4);
    if (count($parts) !== 4) {
        error_log('[crypto] malformed ciphertext, refusing to decode');
        return '';
    }
    [, $ivB64, $tagB64, $ctB64] = $parts;
    $iv  = base64_decode($ivB64, true);
    $tag = base64_decode($tagB64, true);
    $ct  = base64_decode($ctB64, true);
    if ($iv === false || $tag === false || $ct === false || strlen($iv) !== 12) {
        error_log('[crypto] corrupt ciphertext envelope, refusing to decode');
        return '';
    }

    $plain = openssl_decrypt($ct, AT_REST_CIPHER, dataKey(), OPENSSL_RAW_DATA, $iv, $tag);
    if ($plain === false) {
        // Either the key changed or someone edited the row. Never guess.
        error_log('[crypto] GCM auth failed — wrong DATA_ENCRYPTION_KEY or tampered row');
        return '';
    }
    return $plain;
}

function isEncryptedAtRest(?string $stored): bool
{
    return str_starts_with((string)$stored, AT_REST_PREFIX);
}

// Bytes for files (verification uploads). Same envelope as encAtRest but kept
// as a helper so the intent is explicit at the call site.
function encBytesAtRest(string $bytes): string
{
    return encAtRest($bytes);
}

function decBytesAtRest(string $stored): string
{
    return decAtRest($stored);
}
// Contact-stripping regex — mirrors server/routes/messages.js CONTACT_RE.
const CONTACT_RE = '/(\b[\w.+-]+@[\w-]+\.[\w.]+\b)|(\+?\d[\d\s\-().]{7,}\d)|(whatsapp|telegram|signal|instagram|snapchat|facebook)\s*[:@]?\s*[\w.]+/i';

function cleanMessage(?string $body, bool $allowContact = false): string {
    $body = trim((string)($body ?? ''));
    if ($body === '') return '';
    if (mb_strlen($body) > 5000) $body = mb_substr($body, 0, 5000);
    // $allowContact (2026-12-18): a mutual pair in chat may share contact
    // details — the removal notice always promised sharing opens after
    // mutual consent, but the strip used to run unconditionally. Callers
    // on non-consent surfaces (the polite-unmatch note) keep the default.
    if (!$allowContact && preg_match(CONTACT_RE, $body)) {
        return '[Removed: sharing contact details is not allowed before mutual consent. Keep the conversation here.]';
    }
    return $body;
}

function validEmail(?string $e): bool {
    if ($e === null) return false;
    return (bool)filter_var(trim($e), FILTER_VALIDATE_EMAIL);
}

function uuid(): string {
    $data = random_bytes(16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    $hex = bin2hex($data);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
}

function sha256Hex(string $s): string { return hash('sha256', (string)$s); }

// Record why a member is deleting their account — called FIRST inside the
// delete transaction, before any row is removed. Snapshots identity
// (name/email/city/country/join date) from the live rows, because after the
// deletes there is nothing left to join against. The feedback table has no
// foreign key to users by design: the row must survive the deletion.
// Never throws: if the table is not migrated yet, log and let the deletion
// proceed — losing a reason is bad, blocking a deletion is worse.
// Syed's rule (2026-11-17): a deletion by the test bot must always be
// marked as a test deletion, so the admin Deleted Profiles list shows real
// member churn, not QA debris. The feedback table predates the rule, so
// the is_test column is ensured lazily here (the migrate.php marker trap
// means a migrate-only change would never run on production). The first
// call after the column appears also backfills history: rows whose email
// is one of the operator's own test addresses, or whose exit note starts
// with TEST, were test deletions by construction — no genuine member
// registers with the operator's personal inboxes.
function deletionFeedbackEnsureTest(PDO $pdo): void
{
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM account_deletion_feedback LIKE 'is_test'")->fetchAll();
        if ($cols) {
            return;
        }
        $pdo->exec("ALTER TABLE account_deletion_feedback ADD COLUMN is_test TINYINT(1) NOT NULL DEFAULT 0 AFTER detail");
        $pdo->exec("UPDATE account_deletion_feedback SET is_test = 1
            WHERE email LIKE 'syedmohammedali1512+%@gmail.com'
               OR email = 'alisyedmohd51@gmail.com'
               OR email LIKE '%@example.com'
               OR detail LIKE 'TEST%'");
    } catch (Throwable $e) {
        error_log('[api] deletion-feedback is_test ensure: ' . substr($e->getMessage(), 0, 120));
    }
}

// Was this account one of the operator's test accounts? The users.is_test
// flag is the primary signal; the operator's own email addresses and a
// TEST-prefixed exit note are the fallbacks, because several historical
// test accounts were created before the flag's patterns covered them.
function deletionLooksTest(array $user, string $detail): bool
{
    if (!empty($user['is_test'])) {
        return true;
    }
    $email = strtolower((string)($user['email'] ?? ''));
    if (str_starts_with($email, 'syedmohammedali1512+') || $email === 'alisyedmohd51@gmail.com' || str_ends_with($email, '@example.com')) {
        return true;
    }
    return stripos($detail, 'TEST') === 0;
}

function recordDeletionFeedback(PDO $pdo, string $uid, array $body): void
{
    // found_match_here is split from found_match_elsewhere (2026-12-14):
    // a match made ON the platform is a success outcome, not churn, and
    // lumping the two hid the only number that proves the product works.
    $validReasons = ['found_match_here', 'found_match_elsewhere', 'no_suitable_matches', 'too_few_members', 'nobody_replies', 'privacy', 'too_complicated', 'other', 'prefer_not_to_say'];
    $reason = isset($body['reason']) ? trim((string)$body['reason']) : '';
    if ($reason !== '' && !in_array($reason, $validReasons, true)) {
        $reason = 'other';
    }
    $detail = isset($body['detail']) ? trim((string)$body['detail']) : '';
    if (mb_strlen($detail) > 1000) {
        $detail = mb_substr($detail, 0, 1000);
    }
    try {
        deletionFeedbackEnsureTest($pdo);
        $u = $pdo->prepare('SELECT display_name, email, created_at, is_test FROM users WHERE id = ? LIMIT 1');
        $u->execute([$uid]);
        $user = $u->fetch() ?: [];
        $p = $pdo->prepare('SELECT city, country FROM profiles WHERE user_id = ? LIMIT 1');
        $p->execute([$uid]);
        $prof = $p->fetch() ?: [];
        $kind = (($body['kind'] ?? '') === 'pause') ? 'pause' : 'deletion';
        $values = [
            uuid(),
            $uid,
            (string)($user['display_name'] ?? ''),
            (string)($user['email'] ?? ''),
            ($prof['city'] ?? null) !== '' ? ($prof['city'] ?? null) : null,
            ($prof['country'] ?? null) !== '' ? ($prof['country'] ?? null) : null,
            $user['created_at'] ?? null,
            $reason === '' ? null : $reason,
            $detail === '' ? null : $detail,
            deletionLooksTest($user, $detail) ? 1 : 0,
        ];
        try {
            $pdo->prepare('INSERT INTO account_deletion_feedback (id, user_id, display_name, email, city, country, joined_at, reason, detail, is_test, kind) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([...$values, $kind]);
        } catch (Throwable) {
            // Pre-migration fallback: no kind column yet. A pause row
            // recorded without kind would read as a deletion, so only
            // deletions fall back; a pause reason is dropped rather
            // than miscounted until the column lands.
            if ($kind === 'deletion') {
                $pdo->prepare('INSERT INTO account_deletion_feedback (id, user_id, display_name, email, city, country, joined_at, reason, detail, is_test) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                    ->execute($values);
            }
        }
    } catch (Throwable $e) {
        error_log('[api] deletion feedback not recorded: ' . substr($e->getMessage(), 0, 120));
    }
}

// Issues a hashed email-verification token (72h expiry). Used by the auth
// routes and the recovery-email cron. Tokens are stored hashed — a DB leak
// must not yield usable verify links.
//
// Prior tokens stay valid until their own expiry (2026-12-14): this used
// to upsert one row per user, so every recovery-reminder stage silently
// killed the verify link in the previous email — a member tapping the
// older message got "expired or already used". The raw token cannot be
// re-sent (only its hash is stored), so keeping prior rows is the only
// way earlier links keep working. Pass $invalidatePrior only when the
// address itself changed: links mailed to the old address must die.
function issueVerificationToken(string $userId, bool $invalidatePrior = false): string
{
    $token = bin2hex(random_bytes(32));
    // Prune long-expired rows so kept (idempotent re-tap) tokens don't linger.
    db()->prepare('DELETE FROM email_verifications WHERE expires_at < UTC_TIMESTAMP()')->execute();
    if ($invalidatePrior) {
        db()->prepare('DELETE FROM email_verifications WHERE user_id = ?')->execute([$userId]);
    }
    try {
        db()->prepare(
            'INSERT INTO email_verifications (user_id, token_hash, expires_at)
             VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 72 HOUR))'
        )->execute([$userId, sha256Hex($token)]);
    } catch (PDOException $e) {
        // Pre-migration schema (user_id still the PRIMARY KEY, e.g. the
        // recovery cron running before any API request applied the
        // multi-token migration): fall back to the old replace-in-place
        // upsert so issuing never hard-fails. Once migrated, the plain
        // INSERT above always succeeds and this branch is dead.
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        db()->prepare(
            'INSERT INTO email_verifications (user_id, token_hash, expires_at)
             VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 72 HOUR))
             ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash),
                                     expires_at = VALUES(expires_at),
                                     created_at = UTC_TIMESTAMP()'
        )->execute([$userId, sha256Hex($token)]);
    }
    return $token;
}

function randomBase64Url(int $bytes): string {
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function nowIso(): string { return gmdate('Y-m-d H:i:s'); }

function nowPlus(string $interval): string {
    return date('Y-m-d H:i:s', strtotime($interval));
}

function publicBase(): string {
    $u = getenv('CLIENT_URL') ?: 'http://localhost:5173';
    return trim(explode(',', $u)[0]);
}

// MAIL_ENABLED='true' means a real mail transport is configured. Until SMTP is
// set up the API runs in devMode and hands the verification URL straight back
// so the stopgap is explicit, never silent. Moved here from routes/auth.php
// (2026-10-24) so standalone scripts like recovery-cron.php can use it too —
// auth.php's copy was the only definition, which is why the recovery cron
// 500'd with "Call to undefined function mailEnabled()".
function mailEnabled(): bool
{
    return strtolower(trim((string)(getenv('MAIL_ENABLED') ?: ''))) === 'true';
}

/**
 * Signup attribution (2026-12-14): sanitise first-touch UTM + referrer host
 * from a register/social payload. Returns [source, medium, campaign,
 * referrerHost, landingPath], each ?string. Values are length-capped and
 * stripped of control characters; referrer is reduced to host only, never
 * full URL.
 *
 * Durable first touch (2026-12-16): the client also sends
 * signup_referrer_host_first (the first EXTERNAL referrer host of the
 * visitor's 30-day first touch) and signup_landing_path (the path that
 * touch landed on). When the registration-time referrer is empty or our
 * own host — the visitor merely navigated internally before signing up —
 * the first-touch host is what gets stored in signup_referrer_host, so
 * the account names the source that actually brought the visitor.
 */
function signupAttribution(array $payload): array
{
    $clean = static function (string $key, int $max) use ($payload): ?string {
        $v = trim((string)($payload[$key] ?? ''));
        $v = preg_replace('/[\x00-\x1F\x7F]/', '', $v) ?? '';
        if ($v === '') return null;
        return mb_substr($v, 0, $max);
    };
    $ref = $clean('signup_referrer', 500);
    $refHost = null;
    if ($ref !== null) {
        $host = parse_url($ref, PHP_URL_HOST);
        if (is_string($host) && $host !== '') $refHost = mb_substr(strtolower($host), 0, 255);
    }
    // First-touch host: the client sends a bare host, but never trust the
    // shape — if a full URL sneaks in, reduce it to its host.
    $firstHost = $clean('signup_referrer_host_first', 255);
    if ($firstHost !== null) {
        if (str_contains($firstHost, '://')) {
            $h = parse_url($firstHost, PHP_URL_HOST);
            $firstHost = is_string($h) && $h !== '' ? mb_substr(strtolower($h), 0, 255) : null;
        } else {
            $firstHost = mb_substr(strtolower($firstHost), 0, 255);
        }
    }
    $isInternal = static fn(?string $h): bool => $h === null || $h === ''
        || $h === 'shiarishta.com' || str_ends_with($h, '.shiarishta.com');
    if ($isInternal($refHost) && !$isInternal($firstHost)) {
        $refHost = $firstHost;
    }
    // Landing path: path only — a query string can carry tokens, so it is
    // cut at ? or #, and anything that is not an absolute path is dropped.
    $landing = $clean('signup_landing_path', 255);
    if ($landing !== null) {
        $landing = preg_split('/[?#]/', $landing, 2)[0];
        if ($landing === '' || $landing[0] !== '/') $landing = null;
    }
    return [$clean('utm_source', 120), $clean('utm_medium', 120), $clean('utm_campaign', 160), $refHost, $landing];
}

/**
 * Whether a users-table column exists yet (2026-12-16). A migration can
 * lag the code that uses its column — the migration marker can be sealed
 * mid-upload (see migrate.php) — so writers of a brand-new column check
 * first and fall back to the pre-column shape instead of 500ing a
 * registration. Cached per request; a failed probe reads as "absent",
 * which is the safe direction for every caller.
 *
 * The probe is a literal query, NOT a prepared statement: this MariaDB
 * does not support placeholders in SHOW COLUMNS (every other probe in
 * the codebase queries the literal for the same reason). The first cut
 * used prepare()+LIKE ? — it threw on every call, the catch read it as
 * "absent", and signup_landing_path was silently never written even
 * after the column existed. The name is therefore restricted to a
 * plain identifier before interpolation; callers pass literals only.
 */
function usersColumnExists(string $col): bool
{
    static $cache = [];
    if (isset($cache[$col])) return $cache[$col];
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $col)) return $cache[$col] = false;
    try {
        return $cache[$col] = (bool)db()->query("SHOW COLUMNS FROM users LIKE '{$col}'")->fetch();
    } catch (Throwable) {
        return $cache[$col] = false;
    }
}

// ── Member email unsubscribe (2026-12-14) ────────────────────────────────
// Recovery and admin-nudge mail previously had NO way out: the drip ran
// weekly forever with no unsubscribe link, which is both a spam-complaint
// risk and (for bulk-ish mail) a compliance gap. The token is an HMAC of
// the user id under the at-rest data key — deterministic, so every email
// carries the same working link and no token column has to be stored or
// rotated. Honoured state lives on users.email_unsubscribed_at; senders
// check memberEmailUnsubscribed() (pre-migration column absence reads as
// subscribed, matching today's behaviour, never a 500).
function memberUnsubscribeToken(string $userId): string
{
    try {
        return hash_hmac('sha256', 'member-unsub:' . $userId, dataKey());
    } catch (Throwable) {
        return '';
    }
}

function memberUnsubscribeUrl(string $userId): string
{
    $token = memberUnsubscribeToken($userId);
    if ($token === '') return '';
    return 'https://shiarishta.com/api/users/unsubscribe?u=' . rawurlencode($userId) . '&t=' . $token;
}

/** Footer line appended to recovery/nudge mail; '' when no key is set. */
function memberUnsubscribeFooter(string $userId): string
{
    $url = memberUnsubscribeUrl($userId);
    return $url === '' ? '' : "\n\nDon't want these reminder emails? Unsubscribe: {$url}";
}

function memberEmailUnsubscribed(string $userId): bool
{
    try {
        $stmt = db()->prepare('SELECT email_unsubscribed_at FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        return is_array($row) && !empty($row['email_unsubscribed_at']);
    } catch (Throwable) {
        return false; // column not migrated yet — subscribed, as before
    }
}

// Stored datetimes are UTC (the DB session runs at +00:00) but are stored
// as naive 'Y-m-d H:i:s' strings. Emitted bare, JS `new Date()` parses
// them as the viewer's LOCAL time — a message sent at 01:21 UTC rendered
// as "Just now" for five hours for a UTC-5 member, and instantly hours
// old for a UTC+5 member. Emit ISO 8601 with the Z designator instead so
// every client parses the true instant. Idempotent: values already
// carrying a designator pass through untouched.
function isoUtcTs($s) {
    if (!is_string($s) || trim($s) === '') return $s;
    $s = trim($s);
    if (str_ends_with($s, 'Z') || str_contains($s, 'T')) return $s;
    return str_replace(' ', 'T', $s) . 'Z';
}
