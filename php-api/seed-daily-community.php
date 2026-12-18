<?php
/**
 * Guarded entry point for the daily community seeder.
 *
 * PHASE0-GUARD (2026-12-17, critic report Findings 1–2): the seeder
 * body used to live in this file and executed on load with no auth —
 * anyone who guessed the URL could insert community posts. The body
 * now lives in lib/seed-daily-community.php (lib/ is 403-blocked by
 * .htaccess), and this wrapper fails closed: PHP CLI or the
 * SEEDER_CRON_KEY header — nothing else runs the seeder.
 *
 * NOTE: the community seeder is STOPPED as of 2026-12-17 (Syed's
 * order, fix-plan Phase 0.2). seed-daily-community-cron.php refuses to
 * run it and the daily workflow's schedule is disabled. This wrapper
 * exists only so the guarded path survives for a possible future
 * honest restart (team-authored, marked seeded) — a restart is a
 * deliberate code change, not a URL anyone can hit.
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
    require __DIR__ . '/lib/seed-daily-community.php';
} catch (Throwable $e) {
    $seederExitCode = 1;
    echo "ERROR: " . $e->getMessage() . "\n";
}
if ($isCli) {
    exit($seederExitCode);
}
echo json_encode(['ok' => $seederExitCode === 0]);
