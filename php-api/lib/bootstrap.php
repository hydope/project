<?php
// Core bootstrap: .env loading, JSON/HTTP helpers, client IP.
// DB lives in db.php; JWT in jwt.php; mail in mail.php; rate limit in ratelimit.php.

// Never advertise the PHP version (audit B-03, 2026-11-24). PHP adds
// "X-Powered-By: PHP/x.y.z" itself and expose_php is PHP_INI_SYSTEM, so
// ini_set() cannot turn it off at runtime — header_remove() in the shared
// bootstrap is the mechanism that works on every SAPI this code runs on
// (LiteSpeed/mod_php/FPM/CLI-server). It runs before any output on every
// entry point that loads this file; in CLI it is a harmless no-op.
if (PHP_SAPI !== 'cli') {
    header_remove('X-Powered-By');
}

if (file_exists(__DIR__.'/../.env')) {
    foreach (file(__DIR__.'/../.env', FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) as $l) {
        $l=trim($l);
        if($l===''||$l[0]==='#')continue;
        if(strpos($l,'=')!==false){[$k,$v]=explode('=',$l,2);putenv(trim($k).'='.trim($v));}
    }
}
date_default_timezone_set(getenv('TZ')?: 'UTC');
mb_internal_encoding('UTF-8');

/**
 * Effective application environment — FAIL CLOSED (audit A-13, 2026-11-24).
 *
 * The deploy workflow writes APP_ENV=production into the generated .env, so
 * production is always explicit there. Anything else — APP_ENV unset, empty,
 * or an unrecognised value — is treated as PRODUCTION by every security gate
 * that consults this helper (HSTS, the boot JWT gate, the jwtSecret()
 * fallback). The old convention, `getenv('APP_ENV') ?: 'development'`, meant
 * a deploy that lost its .env silently degraded to development behaviour: no
 * HSTS and a publicly known JWT signing secret. Development behaviour now
 * requires an explicit, exact APP_ENV=development — which is what local dev
 * and the test harnesses set.
 */
function appEnv(): string
{
    $raw = getenv('APP_ENV');
    $env = is_string($raw) ? strtolower(trim($raw)) : '';
    return in_array($env, ['production', 'development'], true) ? $env : 'production';
}

function isProductionEnv(): bool
{
    return appEnv() === 'production';
}

function json(mixed $d,int $s=200):never{
    http_response_code($s);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');
    $e=json_encode($d,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if($e===false){http_response_code(500);echo json_encode(['error'=>'Internal encoding error']);}
    else echo $e;
    exit;
}
function je(string $m,int $s=400):never{json(['error'=>$m],$s);}
function qp(string $k,mixed $d=null):mixed{return $_GET[$k]??$d;}
function hbearer():?string{
    $h=$_SERVER['HTTP_AUTHORIZATION']??'';
    if(str_starts_with($h,'Bearer '))return substr($h,7);
    $h=$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if(str_starts_with($h,'Bearer '))return substr($h,7);
    if(function_exists('getallheaders')){
        $a=getallheaders();
        foreach(['Authorization','authorization'] as $k){
            if(isset($a[$k])&&str_starts_with($a[$k],'Bearer '))return substr($a[$k],7);
        }
    }
    // HttpOnly cookie fallback — the secure path. The cookie is set on
    // login/register via setAuthCookie(). Header takes precedence so
    // native apps and API clients keep working.
    if (!empty($_COOKIE['sr_token'])) {
        return (string)$_COOKIE['sr_token'];
    }
    return null;
}

/**
 * Set the auth JWT as an HttpOnly, Secure, SameSite=Lax cookie.
 * This is the primary token transport for browsers — immune to XSS theft,
 * unlike localStorage. The token is ALSO returned in the JSON body for
 * backward compatibility with existing clients.
 */
function setAuthCookie(string $token): void
{
    $secure = ($_SERVER['HTTPS'] ?? '') === 'on'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    // 30-day expiry matches the JWT lifetime.
    setcookie('sr_token', $token, [
        'expires' => time() + 30 * 86400,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/**
 * Clear the auth cookie (logout).
 */
function clearAuthCookie(): void
{
    setcookie('sr_token', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
/**
 * Best client IP for this request (2026-11-13 fix).
 *
 * Behind Cloudflare, REMOTE_ADDR is the edge address of the connection —
 * one address shared by everyone routed through that edge — so every
 * IP-keyed bucket (rate limits, analytics IP tagging, visitor hashing)
 * was effectively shared across strangers (the 2026-10-07 mechanism,
 * re-proven 2026-11-13: TRUST_PROXY is absent from the production .env,
 * so the forwarded chain below never fired). Cloudflare sends the real
 * visitor address in CF-Connecting-IP, so prefer it when present and a
 * syntactically valid IP (the same header routes/biodata.php already
 * reads directly); fall back to the TRUST_PROXY forwarded chain, then
 * REMOTE_ADDR.
 */
// ── Cloudflare peer allowlist (Phase 3.6, critic §1.7) ─────────────────────
// Cloudflare's published edge ranges (https://www.cloudflare.com/ips/,
// fetched 2026-12-17 — 15 IPv4 + 7 IPv6 CIDRs; Cloudflare changes these
// rarely, a couple of times a year at most). cip() trusts the
// CF-Connecting-IP header ONLY when the direct peer (REMOTE_ADDR) is one
// of these edges — before Phase 3.6 ANY request could set the header and
// become any IP, evaporating every IP-keyed rate limit whenever the
// origin was directly reachable. Extra CIDRs can be ADDED (never removed)
// via the CF_PEER_EXTRA_CIDRS env var (comma-separated) if Cloudflare
// publishes new ranges before this constant is refreshed.
const CLOUDFLARE_PEER_RANGES = [
    // IPv4
    '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '104.16.0.0/13',
    '104.24.0.0/14', '108.162.192.0/18', '131.0.72.0/22', '141.101.64.0/18',
    '162.158.0.0/15', '172.64.0.0/13', '173.245.48.0/20', '188.114.96.0/20',
    '190.93.240.0/20', '197.234.240.0/22', '198.41.128.0/17',
    // IPv6
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
    '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
];

/** CIDR membership for IPv4 and IPv6 (byte-wise via inet_pton). */
function ipInCidr(string $ip, string $cidr): bool
{
    $parts = explode('/', $cidr, 2);
    if (count($parts) !== 2) return false;
    $ipBin = @inet_pton(trim($ip));
    $netBin = @inet_pton(trim($parts[0]));
    if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) return false;
    $prefix = (int)$parts[1];
    $maxBits = strlen($ipBin) * 8;
    if ($prefix < 0 || $prefix > $maxBits) return false;
    $fullBytes = intdiv($prefix, 8);
    $remBits = $prefix % 8;
    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) return false;
    if ($remBits > 0) {
        $mask = (0xFF << (8 - $remBits)) & 0xFF;
        if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($netBin[$fullBytes]) & $mask)) return false;
    }
    return true;
}

/** The effective peer allowlist: the published constant plus any valid
 *  env additions. Invalid entries are dropped, never trusted. */
function cloudflarePeerRanges(): array
{
    $ranges = CLOUDFLARE_PEER_RANGES;
    $extra = trim((string)(getenv('CF_PEER_EXTRA_CIDRS') ?: ''));
    if ($extra !== '') {
        foreach (explode(',', $extra) as $cidr) {
            $cidr = trim($cidr);
            if ($cidr !== '' && str_contains($cidr, '/')
                && filter_var(explode('/', $cidr, 2)[0], FILTER_VALIDATE_IP) !== false) {
                $ranges[] = $cidr;
            }
        }
    }
    return $ranges;
}

/**
 * May this direct peer's CF-Connecting-IP header be believed?
 *
 * Trusted: a Cloudflare edge (the normal production path — every real
 * visitor arrives this way), or an INTERNAL hop (loopback / private /
 * link-local peer: a local reverse proxy or dev server — an external
 * attacker cannot connect with a private REMOTE_ADDR, so a private peer
 * is inside the host's own chain by construction).
 *
 * NOT trusted: a public, non-Cloudflare peer — that is a direct-to-origin
 * request, and its header is attacker-controlled.
 *
 * FAIL-SAFE: if the allowlist ever came back empty/garbage, only the
 * internal-hop rule applies and Cloudflare headers are ignored —
 * cip() degrades to REMOTE_ADDR (shared edge buckets), never to
 * trusting a spoofable header.
 */
function peerMayAssertClientIp(string $peer): bool
{
    if ($peer === '' || filter_var($peer, FILTER_VALIDATE_IP) === false) return false;
    if (filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return true; // loopback / private / reserved = internal hop
    }
    foreach (cloudflarePeerRanges() as $cidr) {
        if (ipInCidr($peer, $cidr)) return true;
    }
    return false;
}

function cip():string{
    $peer = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $cfIp = trim((string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
    // Phase 3.6: the header is trusted ONLY from a peer allowed to assert
    // it (see peerMayAssertClientIp). A spoofed header on a direct
    // request is ignored and the real peer address is used.
    if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false && peerMayAssertClientIp($peer)) {
        return $cfIp;
    }
    if((int)getenv('TRUST_PROXY')===1){
        foreach(['HTTP_X_FORWARDED_FOR','HTTP_X_REAL_IP','REMOTE_ADDR'] as $k){
            $v=$_SERVER[$k]??'';
            if($v!=='')return trim(explode(',',$v)[0]);
        }
    }
    return $_SERVER['REMOTE_ADDR']??'0.0.0.0';
}
function isLocalIp(string $ip):bool{
    return in_array($ip,['127.0.0.1','::1','::ffff:127.0.0.1'],true);
}

// ── Social Scheduler config (Phase 1, 2026-11-21) ───────────────────────────
// OAuth app credentials for publishing NATIVELY to Facebook/Instagram
// (Meta) and YouTube (Google). Read from env with EMPTY defaults: when a
// key is missing the connect endpoints return a clear "not configured"
// error instead of crashing, and no secret is ever hardcoded or returned
// to the browser (only *_Configured booleans leave the server).
function socialConfig(): array
{
    return [
        'metaAppId'       => trim((string)(getenv('META_APP_ID') ?: '')),
        'metaAppSecret'   => trim((string)(getenv('META_APP_SECRET') ?: '')),
        'metaGraphVersion'=> trim((string)(getenv('META_GRAPH_VERSION') ?: '')) ?: 'v21.0',
        'googleClientId'     => trim((string)(getenv('YOUTUBE_GOOGLE_CLIENT_ID') ?: (getenv('GOOGLE_CLIENT_ID') ?: ''))),
        'googleClientSecret' => trim((string)(getenv('YOUTUBE_GOOGLE_CLIENT_SECRET') ?: (getenv('GOOGLE_CLIENT_SECRET') ?: ''))),
        // Public base of THIS API, used to build OAuth redirect URIs and
        // the publicly reachable media URLs Instagram requires.
        'apiPublicUrl'    => rtrim(trim((string)(getenv('API_PUBLIC_URL') ?: '')), '/') ?: 'https://shiarishta.com/api',
        // Where the OAuth callback sends the admin's browser afterwards.
        'adminUrl'        => rtrim(trim((string)(getenv('ADMIN_URL') ?: '')), '/') ?: 'https://shiarishta.com/admin/social-scheduler',
        // Shared secret for the reel INGEST endpoint (X-Ingest-Key header),
        // used by the Muse-side ShortSmash generator job to feed finished
        // 1080x1920 reels into the queue. Empty = ingest disabled.
        'ingestKey'       => trim((string)(getenv('SOCIAL_INGEST_KEY') ?: '')),
    ];
}

function socialMetaConfigured(): bool
{
    $c = socialConfig();
    return $c['metaAppId'] !== '' && $c['metaAppSecret'] !== '';
}

function socialGoogleConfigured(): bool
{
    $c = socialConfig();
    return $c['googleClientId'] !== '' && $c['googleClientSecret'] !== '';
}
