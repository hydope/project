<?php
/**
 * Pending identity-upload purge (2026-12-14).
 *
 * Called by GitHub Actions cron via:
 *   curl -H "X-Blog-Cron-Key: <BLOG_CRON_KEY>" https://shiarishta.com/api/id-purge-cron.php
 *
 * Unreviewed ID/selfie uploads expire after 30 days: the encrypted file
 * is deleted, the row is marked expired (member can resubmit), and
 * purged_at is stamped. Approved/rejected rows are never touched —
 * their files already died at review time and the rows are the audit
 * record. The same sweep is available manually from Admin →
 * Verifications (POST /api/admin/verifications/purge-expired); both call
 * purgeExpiredVerificationUploads() in routes/admin.php.
 */

header('Content-Type: application/json');

set_exception_handler(function (Throwable $e): void {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => get_class($e) . ': ' . $e->getMessage()]);
    exit;
});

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

$provided = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
$expected = getenv('BLOG_CRON_KEY') ?: '';
if ($expected === '' || !hash_equals($expected, $provided)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/util.php';
// routes/admin.php is function definitions only; auditLog() records the
// sweep with an empty actor (cron), which is the honest attribution.
require __DIR__ . '/routes/admin.php';

$result = purgeExpiredVerificationUploads();
auditLog('verification.pending_purged', 'verification', '', $result + ['via' => 'cron']);
echo json_encode(['ok' => true] + $result);
