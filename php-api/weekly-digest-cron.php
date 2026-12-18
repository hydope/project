<?php
// Weekly digest cron — sends the "this week on Shia Rishta" email to members
// who opted in, and only when they actually have new activity.
//
// Route: .github/workflows/weekly-digest.yml curls this file every Sunday
// 08:00 UTC with X-Seeder-Cron-Key (the same key the seeder/blog crons use).
// The digest toggle is honest about this: Settings promises the digest goes
// out on Sundays, only when there is new activity — and that is exactly the
// gate here. No activity in the past 7 days → no email, ever.
//
// Prefs: profiles.notification_prefs JSON; missing/NULL = the defaults
// (all email toggles on). The digest uses emailWeeklyDigest; a member who
// turned it off never receives one. The toggle lives in Settings →
// Notifications and is persisted server-side (see profileUpdate()).

declare(strict_types=1);

require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/NotificationService.php';

// Same shared cron key as the seeder and blog crons.
$expected = getenv('SEEDER_CRON_KEY');
if (!is_string($expected) || $expected === '') {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'cron key not configured']);
    exit;
}
$provided = $_SERVER['HTTP_X_SEEDER_CRON_KEY'] ?? '';
if (!hash_equals($expected, $provided)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden']);
    exit;
}

// Admin settings gate (Admin → Settings → Automations).
require_once __DIR__ . '/lib/util.php';
require_once __DIR__ . '/lib/siteSettings.php';
if (!siteSettingBool('weekly_digest_enabled', true)) {
    echo json_encode(['ok' => true, 'skipped' => 'weekly digest disabled in Admin → Settings']);
    exit;
}

try {
    // Recipients: verified members whose digest pref is on (NULL = default
    // on) and who are not seeded/test/admin.
    $recipients = db()->query(
        "SELECT u.id, u.email, u.display_name
           FROM users u
           JOIN profiles p ON p.user_id = u.id
          WHERE u.email_verified = 1
            AND u.is_admin = 0 AND u.is_test = 0
            AND p.is_seeded = 0
            AND (p.notification_prefs IS NULL
                 OR JSON_EXTRACT(p.notification_prefs, '$.emailWeeklyDigest') IS NULL
                 OR JSON_EXTRACT(p.notification_prefs, '$.emailWeeklyDigest') = true)"
    )->fetchAll();

    $sent = 0;
    $skipped = 0;
    $failed = 0;
    foreach ($recipients as $member) {
        $uid = (string)$member['id'];
        $email = (string)($member['email'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $skipped++;
            continue;
        }
        // Activity in the past 7 days: notifications addressed to the member.
        // No rows → no digest (an empty digest is spam, not a feature).
        $st = db()->prepare(
            "SELECT type, title, body, created_at FROM notifications
              WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
              ORDER BY created_at DESC LIMIT 10"
        );
        $st->execute([$uid]);
        $items = $st->fetchAll();
        if (!$items) {
            $skipped++;
            continue;
        }
        $name = trim((string)($member['display_name'] ?? '')) ?: 'there';
        $lines = [];
        foreach ($items as $it) {
            $title = trim((string)($it['title'] ?? ''));
            $when = date('D M j', strtotime((string)($it['created_at'] ?? 'now')));
            if ($title !== '') $lines[] = "- {$title} ({$when})";
        }
        $subject = 'Your week on Shia Rishta';
        $body = "Assalamu alaikum {$name},\n\n"
            . "Here is what happened on your Shia Rishta profile this week:\n\n"
            . implode("\n", $lines)
            . "\n\nSee your full activity: https://shiarishta.com/dashboard?utm_source=email&utm_medium=digest\n\n"
            . "You receive this weekly summary because you turned on the weekly digest in Settings → Notifications. "
            . "Turn it off there any time.\n\n"
            . "— Shia Rishta";
        try {
            $result = mailSend(['to' => $email, 'subject' => $subject, 'text' => $body]);
            if (!empty($result['sent'])) {
                $sent++;
            } else {
                // False-sent guard (2026-12-14): dev/disabled/failed transport
                // is a failure, never a sent digest.
                $failed++;
                error_log('[weekly-digest] send failed for member ' . $uid . ': ' . (string)($result['error'] ?? 'unknown'));
            }
        } catch (Throwable) {
            $failed++;
        }
    }
    // ── Guest lead alerts (2026-11-15) ──────────────────────────────────
    // Visitors who left an email instead of registering get one Sunday
    // email when new REAL profiles joined that week (city-matched when
    // the lead gave a city). Same honesty gate as the member digest: no
    // new profiles → no email. Failures here never break the digest.
    // Phase 6.3: the loop itself lives in lib/lead_digest.php, shared
    // with the Admin → Guest Leads "Send digest now" action, so the two
    // send paths can never drift.
    $leadStats = ['sent' => 0, 'skipped' => 0, 'failed' => 0];
    try {
        require_once __DIR__ . '/lib/lead_digest.php';
        $leadStats = sendGuestLeadAlerts();
    } catch (Throwable $e) {
        error_log('[weekly-digest] lead alerts failed: ' . $e->getMessage());
    }

    echo json_encode(['ok' => true, 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed, 'leads' => $leadStats]);
} catch (Throwable $e) {
    error_log('[weekly-digest] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'digest failed']);
}
