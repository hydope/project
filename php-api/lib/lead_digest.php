<?php
// Guest-lead new-profile alerts — ONE implementation, two callers
// (Phase 6.3, 2026-12-17).
//
// The weekly digest cron has emailed guest leads since 2026-11-15, but
// the Admin → Guest Leads page could only watch: its "Last emailed"
// column filled in only if the Sunday cron happened to run and match.
// This lib is the single send path both callers use — the cron on its
// Sunday schedule, and the admin "Send digest now" button on demand —
// so the behaviour (honesty gate, city matching, last_sent_at stamp)
// can never drift between them.
//
// Honesty gate (unchanged from the cron's original rule): an alert goes
// out only when new REAL profiles joined in the last 7 days, and a lead
// with a city hears only about matches in that city. No new profiles →
// no email, ever. last_sent_at is stamped (UTC) only on a send the mail
// transport actually accepted.
declare(strict_types=1);

if (!function_exists('leadsEnsureTable')) {
    require_once __DIR__ . '/../routes/leads.php';
}

/**
 * Send the guest-lead alerts once. Returns counts plus a machine reason
 * when nothing was sent: 'no_new_profiles' | 'no_matching_leads'.
 */
function sendGuestLeadAlerts(): array
{
    $stats = ['sent' => 0, 'skipped' => 0, 'failed' => 0, 'reason' => null];
    leadsEnsureTable();

    $newProfiles = db()->query(
        "SELECT p.display_name, p.city, p.country
           FROM profiles p
           JOIN users u ON u.id = p.user_id
          WHERE u.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)
            AND u.email_verified = 1
            AND u.is_admin = 0 AND u.is_test = 0
            AND p.is_seeded = 0
            AND p.visibility <> 'private'
            AND p.display_name <> ''
          ORDER BY u.created_at DESC
          LIMIT 25"
    )->fetchAll();

    if (!$newProfiles) {
        $stats['reason'] = 'no_new_profiles';
        return $stats;
    }

    $leads = db()->query(
        'SELECT email, city, unsub_token FROM guest_leads WHERE unsubscribed = 0'
    )->fetchAll();
    if (!$leads) {
        $stats['reason'] = 'no_matching_leads';
        return $stats;
    }

    foreach ($leads as $lead) {
        $leadEmail = (string)($lead['email'] ?? '');
        if (!filter_var($leadEmail, FILTER_VALIDATE_EMAIL)) { $stats['skipped']++; continue; }
        $leadCity = trim((string)($lead['city'] ?? ''));
        $matches = $newProfiles;
        if ($leadCity !== '') {
            $matches = array_values(array_filter($newProfiles, static function ($p) use ($leadCity) {
                return strcasecmp(trim((string)($p['city'] ?? '')), $leadCity) === 0;
            }));
        }
        if (!$matches) { $stats['skipped']++; continue; }
        $lines = [];
        foreach (array_slice($matches, 0, 6) as $p) {
            $place = trim((string)($p['city'] ?? '') . ', ' . (string)($p['country'] ?? ''), ', ');
            $lines[] = '- ' . (string)$p['display_name'] . ($place !== '' ? " ({$place})" : '');
        }
        $n = count($matches);
        $subject = $n === 1 ? 'A new member joined Shia Rishta this week' : "{$n} new members joined Shia Rishta this week";
        $unsub = 'https://shiarishta.com/api/leads/unsubscribe?e=' . urlencode($leadEmail) . '&t=' . urlencode((string)$lead['unsub_token']);
        $body = "Assalamu alaikum,\n\n"
            . "New Shia Rishta members joined this week:\n\n"
            . implode("\n", $lines)
            . "\n\nBrowse all profiles: https://shiarishta.com/profiles/?utm_source=email&utm_medium=digest\n"
            . "Create your free profile: https://shiarishta.com/auth/register?utm_source=email&utm_medium=digest\n\n"
            . "You asked for new-profile alerts on shiarishta.com. Unsubscribe any time: {$unsub}\n\n"
            . "— Shia Rishta";
        try {
            $result = mailSend(['to' => $leadEmail, 'subject' => $subject, 'text' => $body]);
            if (!empty($result['sent'])) {
                db()->prepare('UPDATE guest_leads SET last_sent_at = UTC_TIMESTAMP() WHERE email = ?')->execute([$leadEmail]);
                $stats['sent']++;
            } else {
                $stats['failed']++;
                error_log('[lead-digest] send failed: ' . (string)($result['error'] ?? 'unknown'));
            }
        } catch (Throwable) {
            $stats['failed']++;
        }
    }
    return $stats;
}
