<?php
/**
 * Offline probe for lib/member_gates.php (Phase 2.2, D3).
 *
 * Asserts the gate truth table and that the GENERATED copy always
 * matches the gates it describes — the drift this file exists to kill.
 * No database: memberGates() is a pure function of
 * (emailVerified, interestRequireVerified).
 *
 * Run: php php-api/tests/member-gates-probe.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/member_gates.php';

$fail = 0;
function check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . "  $label\n";
    if (!$ok) $fail++;
}

// D3 default: interests open unverified; messaging + publish verified-only.
$g = memberGates(false, false);
check('unverified + panel gate off: canSendInterest', $g['canSendInterest'] === true);
check('unverified + panel gate off: cannot message', $g['canMessage'] === false);
check('unverified + panel gate off: cannot publish', $g['canPublish'] === false);
check('unverified: publish button carries its reason', $g['publishBlockReason'] === 'Verify your email to publish');
check('unverified: banner does not claim interests are locked', strpos($g['copy']['banner'], 'sending interests') === false);
check('unverified: canNow mentions sending interests', strpos($g['copy']['canNow'], 'send interests') !== false);

// Panel gate on: interests lock too, and the copy must say so.
$g = memberGates(false, true);
check('unverified + panel gate on: cannot send interest', $g['canSendInterest'] === false);
check('unverified + panel gate on: interest reason present', $g['interestBlockReason'] !== '');
check('unverified + panel gate on: banner names interests', strpos($g['copy']['banner'], 'sending interests') !== false);
check('unverified + panel gate on: canNow omits interests', strpos($g['copy']['canNow'], 'send interests') === false);

// Verified: everything open, no block reasons, no banner.
foreach ([false, true] as $panel) {
    $g = memberGates(true, $panel);
    check("verified (panel=" . ($panel ? 'on' : 'off') . '): all gates open',
        $g['canSendInterest'] && $g['canMessage'] && $g['canPublish']);
    check("verified (panel=" . ($panel ? 'on' : 'off') . '): no block reasons, no banner',
        $g['publishBlockReason'] === '' && $g['interestBlockReason'] === '' && $g['copy']['banner'] === '');
}

echo $fail === 0 ? "ALL PASS\n" : "{$fail} FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);
