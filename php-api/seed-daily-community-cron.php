<?php
/**
 * HTTP trigger for the daily community seeder.
 *
 * Called by GitHub Actions cron via:
 *   curl -H "X-Seeder-Cron-Key: <SEEDER_CRON_KEY>" https://shiarishta.com/api/seed-daily-community-cron.php
 *
 * Same SEEDER_CRON_KEY as the profile seeder. Runs on the server so it has
 * direct DB access.
 */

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

// STOPPED (2026-12-17, Syed's order — fix-plan Phase 0.2, critic
// report Finding 2): the community seeder wrote first-person posts
// under invented people's names. It does not run anymore, whatever
// the panel toggle says, and the daily workflow's schedule is
// disabled. The seeder body is preserved (guarded) in
// lib/seed-daily-community.php for a possible future honest restart
// — team-authored and marked seeded only. Restarting means removing
// this block in a deliberate code change; there is no switch.
echo json_encode(['ok' => true, 'skipped' => 'community seeder stopped 2026-12-17 (Phase 0.2) — see fix-plan-2026-12-17.md']);
exit;

// Admin settings gate (Admin → Settings → Automations).
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/siteSettings.php';
if (!siteSettingBool('community_seeder_enabled', true)) {
    echo json_encode(['ok' => true, 'skipped' => 'community seeder disabled in Admin → Settings']);
    exit;
}

define('SEEDER_INCLUDED', true);
ob_start();
$seederExitCode = 0;
try {
    require __DIR__ . '/lib/seed-daily-community.php';
} catch (Throwable $e) {
    $seederExitCode = 1;
    echo "ERROR: " . $e->getMessage() . "\n";
}
$output = ob_get_clean();

echo json_encode([
    'ok' => $seederExitCode === 0,
    'output' => $output,
]);
