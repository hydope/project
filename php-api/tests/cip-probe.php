<?php
/**
 * Offline probe for the Phase 3.6 header-trust logic in lib/bootstrap.php
 * (peerMayAssertClientIp / ipInCidr / cip).
 *
 * The invariant: CF-Connecting-IP is believed ONLY when the direct peer
 * is a Cloudflare edge or an internal hop (loopback/private). A public
 * non-Cloudflare peer's header is spoofable and must be ignored — cip()
 * falls back to the real peer address, so a spoofed request is
 * rate-limited under its real IP.
 *
 * No database, no server: $_SERVER is staged per case.
 * Run: php php-api/tests/cip-probe.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../lib/bootstrap.php';

$fail = 0;
function check(string $label, bool $ok): void
{
    global $fail;
    echo ($ok ? 'PASS' : 'FAIL') . "  $label\n";
    if (!$ok) $fail++;
}

function cipWith(?string $peer, ?string $cfHeader): string
{
    $_SERVER['REMOTE_ADDR'] = $peer ?? '';
    if ($cfHeader === null) unset($_SERVER['HTTP_CF_CONNECTING_IP']);
    else $_SERVER['HTTP_CF_CONNECTING_IP'] = $cfHeader;
    return cip();
}

// CIDR math.
check('v4 inside /13', ipInCidr('104.20.1.2', '104.16.0.0/13') === true);
check('v4 outside /13', ipInCidr('104.32.1.2', '104.16.0.0/13') === false);
check('v4 /22 edge address', ipInCidr('103.21.247.255', '103.21.244.0/22') === true);
check('v4 /22 just outside', ipInCidr('103.21.248.1', '103.21.244.0/22') === false);
check('v6 inside /32', ipInCidr('2606:4700:4700::1111', '2606:4700::/32') === true);
check('v6 outside /32', ipInCidr('2606:4701::1', '2606:4700::/32') === false);
check('v6 /29 boundary', ipInCidr('2a06:98c7::1', '2a06:98c0::/29') === true && ipInCidr('2a06:98c8::1', '2a06:98c0::/29') === false);
check('family mismatch never matches', ipInCidr('104.20.1.2', '2606:4700::/32') === false);
check('garbage never matches', ipInCidr('not-an-ip', '104.16.0.0/13') === false && ipInCidr('104.20.1.2', 'garbage') === false);

// Peer trust.
check('CF edge peer trusted', peerMayAssertClientIp('104.20.1.2') === true);
check('CF edge v6 peer trusted', peerMayAssertClientIp('2606:4700:4700::1') === true);
check('public non-CF peer NOT trusted', peerMayAssertClientIp('203.0.113.9') === false);
check('loopback peer trusted (internal hop)', peerMayAssertClientIp('127.0.0.1') === true);
check('private peer trusted (internal hop)', peerMayAssertClientIp('10.0.0.5') === true);
check('empty/garbage peer NOT trusted', peerMayAssertClientIp('') === false && peerMayAssertClientIp('banana') === false);

// cip() end to end.
check('normal CF traffic: real visitor IP wins', cipWith('104.20.1.2', '198.51.100.7') === '198.51.100.7');
check('spoofed header from direct peer: real peer used', cipWith('203.0.113.9', '127.0.0.1') === '203.0.113.9');
check('spoofed header cannot fake another visitor', cipWith('203.0.113.9', '198.51.100.7') === '203.0.113.9');
check('no header: peer used', cipWith('104.20.1.2', null) === '104.20.1.2');
check('invalid header value ignored', cipWith('104.20.1.2', 'not-an-ip') === '104.20.1.2');
check('local dev peer may assert (E2E harness)', cipWith('127.0.0.1', '198.51.100.7') === '198.51.100.7');

echo $fail === 0 ? "\nALL PASS\n" : "\n{$fail} FAILURE(S)\n";
exit($fail === 0 ? 0 : 1);
