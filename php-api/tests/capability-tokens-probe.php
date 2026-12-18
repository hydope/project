<?php
/**
 * Offline probe for the Phase 3.2 / 3.3 token helpers
 * (routes/drafts.php, routes/wali.php).
 *
 * Asserts: the new short-code format (10 chars, Crockford base32,
 * ~1.1e15 space), practical uniqueness over a sample, and that the
 * hashed-format sniffers can never confuse a legacy raw token
 * (43-char / 32-char base64url) or a tombstone marker with a SHA-256
 * hash — the property the in-place migration's idempotency rests on.
 *
 * No database: only the pure helpers are exercised.
 * Run: php php-api/tests/capability-tokens-probe.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../routes/drafts.php';
require_once __DIR__ . '/../routes/wali.php';

$fail = 0;
function check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . "  $label\n";
    if (!$ok) $fail++;
}

// ── Short codes (3.2) ────────────────────────────────────────────────────
$seen = [];
$allWellFormed = true;
for ($i = 0; $i < 2000; $i++) {
    $c = draftShortCodeGenerate();
    if (!preg_match('/^[0-9A-HJKMNP-TV-Z]{10}$/', $c)) $allWellFormed = false;
    $seen[$c] = true;
}
check('2000 generated codes all match the 10-char Crockford format', $allWellFormed);
check('2000 generated codes are all unique', count($seen) === 2000);
check('alphabet has exactly 32 symbols', strlen(SHORT_CODE_ALPHABET) === 32);
check('alphabet excludes I, L, O, U', !preg_match('/[ILOU]/', SHORT_CODE_ALPHABET));
check('code space is ~1e15 (32^10)', 32 ** 10 > 1_000_000_000_000_000 - 1 && 32 ** 10 === 1125899906842624);

// ── Hash-format sniffing (3.3 migration idempotency) ─────────────────────
$hash = hash('sha256', 'some-token');
check('a real SHA-256 hex reads as hashed (drafts)', claimTokenIsHashed($hash) === true);
check('a real SHA-256 hex reads as hashed (wali)', waliTokenIsHashed($hash) === true);

// Legacy raw tokens: base64url of 32 / 24 random bytes (43 / 32 chars).
$rawDraft = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$rawWali = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
check('legacy draft token (43-char base64url) does NOT read as hashed', claimTokenIsHashed($rawDraft) === false);
check('legacy wali token (32-char base64url) does NOT read as hashed', waliTokenIsHashed($rawWali) === false);
check('matchmaker raw token shape is 64-hex (why it needs the flag column)',
    (bool)preg_match('/^[0-9a-f]{64}$/', bin2hex(random_bytes(32))));
check('tombstone markers do NOT read as hashed',
    claimTokenIsHashed('claimed-123e4567-e89b-12d3-a456-426614174000') === false
    && claimTokenIsHashed('dead-123e4567-e89b-12d3-a456-426614174000') === false);
check('null/empty do NOT read as hashed', claimTokenIsHashed(null) === false && claimTokenIsHashed('') === false);

echo $fail === 0 ? "\nALL PASS\n" : "\n{$fail} FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);
