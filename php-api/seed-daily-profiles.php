<?php
/**
 * Guarded entry point for the daily profile seeder.
 *
 * PHASE0-GUARD (2026-12-17, critic report Finding 1): the seeder body
 * used to live in this file and executed on load — anyone who guessed
 * the URL could create seeded accounts, because the key check lived
 * only in seed-daily-cron.php. The body now lives in
 * lib/seed-daily-profiles.php (lib/ is 403-blocked by .htaccess), and
 * this wrapper is the only web-reachable path to it. It fails closed:
 * PHP CLI (server-local cron) or the SEEDER_CRON_KEY header — nothing
 * else runs the seeder.
 *
 * Normal trigger remains seed-daily-cron.php (GitHub Actions), which
 * applies the Admin → Settings gate and includes the lib body directly.
 */

$isCli = php_sapi_name() === 'cli';
if (!$isCli) {
    header('Content-Type: application/json');
    $envFile = __DIR__ . '/.env';
    if (file_exists($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
            $l = trim($l);
            if ($l === '' || $l[0] === '#') continue;
            if (strpos($l, '=') !== false) {
                [$k, $v] = explode('=', $l, 2);
                putenv(trim($k) . '=' . trim($v));
            }
        }
    }
    $provided = $_SERVER['HTTP_X_SEEDER_CRON_KEY'] ?? '';
    $expected = getenv('SEEDER_CRON_KEY') ?: '';
    if ($expected === '' || !hash_equals($expected, $provided)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Forbidden']);
        exit;
    }
}

define('SEEDER_INCLUDED', true);
$seederExitCode = 0;
try {
    require __DIR__ . '/lib/seed-daily-profiles.php';
} catch (Throwable $e) {
    $seederExitCode = 1;
    echo "ERROR: " . $e->getMessage() . "\n";
}
if ($isCli) {
    exit($seederExitCode);
}
echo json_encode(['ok' => $seederExitCode === 0]);
