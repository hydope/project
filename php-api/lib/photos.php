<?php
// Shared photo storage resolution.
//
// Moved here from routes/profiles.php (2026-11-10, fix-everything leftover
// #16): the daily seeder and the seeded-photo repair migration need the SAME
// directory the API serves from. The seeder used to write to
// php-api/uploads/photos/ (inside the web root, deployed as
// public_html/api/uploads/) while photoServe() only serves files under this
// base — so ~95% of seeded public photos 404d, and the ones that "worked"
// were fetchable over plain HTTP with no tier check at all. One resolver,
// required by the API (index.php), the seeder, and migrate.php, so the three
// can never disagree again.
//
// Requires je() (lib/bootstrap.php) on the failure path — index.php loads
// bootstrap first, and the seeder requires bootstrap before this file.

/**
 * Resolve a WRITABLE photo directory that lives OUTSIDE the web root.
 *
 * WHY THIS IS NOT JUST `getenv('UPLOAD_DIR') ?: __DIR__.'/../uploads'`
 * ------------------------------------------------------------------
 * The old one-liner silently swallowed mkdir failure with `@`, so a bad
 * UPLOAD_DIR surfaced much later as an opaque 500 from photoUpload(). That is
 * exactly what happened in production: deploy.yml hardcoded
 * UPLOAD_DIR=/home/shiarishta/uploads, but the cPanel account is a different
 * username, so /home/shiarishta could not be created and every photo upload
 * died with "Internal server error".
 *
 * Two further traps this guards against:
 *   1. The repo-local fallback (__DIR__.'/../uploads') becomes
 *      public_html/api/uploads once deployed — INSIDE the web root. Member
 *      photos would then be fetchable by direct URL, bypassing every privacy
 *      check in photoServe(). We only accept it when the app is NOT running
 *      from a public_html directory.
 *   2. Result is cached per-request so photoUpload() and photoServe() can never
 *      resolve to two different directories and strand a file.
 */
function photoBaseDir(): string
{
    static $resolved = null;
    if ($resolved !== null) {
        return $resolved;
    }

    $candidates = [];

    $configured = trim((string)(getenv('UPLOAD_DIR') ?: ''));
    if ($configured !== '') {
        $candidates[] = $configured;
    }

    // cPanel/Cpanel sets HOME to the account home (/home/<user>), which is
    // always writable by the PHP process and always above public_html.
    $home = trim((string)(getenv('HOME') ?: ''));
    if ($home !== '') {
        $candidates[] = $home . '/uploads';
    }

    // Dev-only fallback: acceptable solely when we are not under public_html.
    $appRoot = dirname(__DIR__);
    if (strpos(str_replace('\\', '/', $appRoot), 'public_html') === false) {
        $candidates[] = $appRoot . '/uploads';
    }

    $tried = [];
    foreach ($candidates as $base) {
        $dir = rtrim($base, '/') . '/photos';
        $tried[] = $dir;
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            $resolved = $dir;
            return $resolved;
        }
    }

    // Nothing was usable. Log the exact paths so the cause is diagnosable from
    // the PHP error log, and fail loudly instead of returning a broken path.
    error_log('[api] photo storage unavailable; tried: ' . implode(' | ', $tried));
    je('Photo storage is not available on this server. Please contact support.', 500);
}

/**
 * Watermarked derivative for a photo served via a private reveal grant
 * (2026-12-14 Photo Control Centre). Only the reveal path re-encodes —
 * public/members/mutual serves keep streaming the original file untouched,
 * so the normal pipeline cannot break. The band names the viewer and date
 * so a forwarded screenshot carries where it came from. Returns JPEG bytes,
 * or null when GD/the format is unavailable (caller then serves the
 * original: the grant is the owner's consent either way, and a broken
 * image would punish the person she chose to trust).
 */
function watermarkedPhotoBytes(string $src, string $label): ?string
{
    if (!extension_loaded('gd')) {
        return null;
    }
    $info = @getimagesize($src);
    if ($info === false) {
        return null;
    }
    $img = match ($info[2]) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($src),
        IMAGETYPE_PNG => @imagecreatefrompng($src),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false,
        default => false,
    };
    if (!$img) {
        return null;
    }
    $w = imagesx($img);
    $h = imagesy($img);
    if ($w < 1 || $h < 1) {
        imagedestroy($img);
        return null;
    }
    // Cap the long edge: a reveal is for recognition, not a print file.
    $maxEdge = 1200;
    if (max($w, $h) > $maxEdge) {
        $scale = $maxEdge / max($w, $h);
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $resized = imagecreatetruecolor($nw, $nh);
        if ($resized) {
            imagecopyresampled($resized, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            imagedestroy($img);
            $img = $resized;
            $w = $nw;
            $h = $nh;
        }
    }
    // GD's built-in font is Latin-1; strip anything it cannot render.
    $text = trim((string)preg_replace('/[^\x20-\x7E]/', '', $label));
    if ($text === '') {
        $text = 'Private photo shared on ShiaRishta - please do not forward';
    }
    $font = 5; // largest built-in font, 9x15 px per char
    $charW = imagefontwidth($font);
    $charH = imagefontheight($font);
    $maxChars = max(10, (int)(($w - 16) / $charW));
    if (strlen($text) > $maxChars) {
        $text = substr($text, 0, $maxChars - 3) . '...';
    }
    $bandH = $charH + 14;
    $bandY = max(0, $h - $bandH);
    imagealphablending($img, true);
    $band = imagecolorallocatealpha($img, 10, 40, 30, 45);
    imagefilledrectangle($img, 0, $bandY, $w, $h, $band);
    $ink = imagecolorallocate($img, 255, 255, 255);
    imagestring($img, $font, 8, $bandY + 7, $text, $ink);

    ob_start();
    $ok = imagejpeg($img, null, 82);
    $bytes = (string)ob_get_clean();
    imagedestroy($img);
    return ($ok && $bytes !== '') ? $bytes : null;
}
