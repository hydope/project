<?php
/**
 * Daily recovery-email drip for incomplete signups (2026-10-24).
 *
 * Called by GitHub Actions cron via:
 *   curl -H "X-Blog-Cron-Key: <BLOG_CRON_KEY>" https://shiarishta.com/api/recovery-cron.php
 *
 * Two drips. Per Syed's order (2026-10-24): reminders KEEP GOING until the
 * member finishes — no hard cap. After the initial sequence, a weekly
 * reminder repeats indefinitely until verified / complete. A member who
 * verifies mid-drip automatically stops receiving verify emails (the query
 * filters email_verified = 0) and starts receiving complete emails if their
 * profile is still incomplete. A member who completes their profile stops
 * receiving complete emails. Sends are recorded in recovery_emails.
 *
 * VERIFY drip (email_verified = 0) — tightened 2026-11-01 (stuck-signup fix):
 *   the old 1/2/4-day gaps left most unverified members with no nudge on most
 *   days (Oct 31: 3 sent, 21 skipped). Now daily for the first week.
 *   verify_1 — sent on first run if never sent ("Welcome back, verify your email")
 *   verify_2 — 1+ day after verify_1 ("Your profile is waiting")
 *   verify_3 — 1+ day after verify_2 ("New members joined this week")
 *   verify_4 — 2+ days after verify_3 ("Last call — your account stays hidden")
 *   verify_weekly — every 7+ days after verify_4, until verified
 *
 * COMPLETE drip (verified but missing bio OR location — widened 2026-11-01:
 *   the old query required BOTH bio and city missing, so partial profiles
 *   got no nudge at all):
 *   complete_1 — sent on first run if never sent ("Finish your profile in 2 minutes")
 *   complete_2 — 1+ day after complete_1 ("You're almost there")
 *   complete_3 — 2+ days after complete_2 ("Last step to be seen")
 *   complete_weekly — every 7+ days after complete_3, until complete
 *
 * INTEREST drip (added 2026-11-30, Syed's order — the zero-mutual fix):
 * members who RECEIVED an interest from a real member and never responded
 * (no reciprocal interest, no conversation). The one-shot notification at
 * interest time clearly wasn't enough — 38 real-to-real interests, zero
 * mutuals, most recipients dormant. This drip names the sender(s):
 *   interest_1 — first run a member has unanswered interest waiting
 *   interest_2 — 3+ days after interest_1, still unanswered
 *   interest_weekly — every 7+ days after interest_2, while any remains
 * Stops on its own: the query only selects members with unanswered
 * interest, so responding, declining or matching ends the drip. Respects
 * the recipient's emailInterests notification preference and the admin
 * panel switch (interest_nudge_enabled, Admin → Settings).
 */

header('Content-Type: application/json');

// Never return a blank 500: convert any fatal error into a JSON error so the
// cron workflow can report what actually went wrong (2026-10-24 diagnosis).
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
require __DIR__ . '/lib/mail.php';
require_once __DIR__ . '/lib/siteSettings.php';

// Self-sufficient: this standalone script does NOT go through index.php, so
// migrateSchema() never runs for it. Ensure our table exists (idempotent).
// If the migration already ran, this is a no-op.
try {
    db()->exec("CREATE TABLE IF NOT EXISTS recovery_emails (
      id            BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
      user_id       CHAR(36)     NOT NULL,
      stage         VARCHAR(32)  NOT NULL,
      sent_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
      UNIQUE KEY idx_re_user_stage (user_id, stage),
      KEY idx_re_sent (sent_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'recovery_emails table setup failed: ' . $e->getMessage()]);
    exit;
}

// Phase 1.1: canonical real-member predicate from lib/db.php — including
// the profiles.is_seeded flag this cron never joined before (it relied on
// the email prefix alone). Queries below alias users `u` / profiles `p`;
// any query that does not join profiles must add realMemberJoin().
$real = realMemberPredicate();

// Member unsubscribe (2026-12-14): every reminder carries a token
// unsubscribe link (appended in sendReminder) and unsubscribed members
// are excluded from all three drips. This cron does not run
// migrateSchema(), so probe for the column and degrade to the old
// behaviour until the API migration has landed it.
$unsubWhere = '';
try {
    if (db()->query("SHOW COLUMNS FROM users LIKE 'email_unsubscribed_at'")->fetchAll()) {
        $unsubWhere = ' AND u.email_unsubscribed_at IS NULL';
    }
} catch (Throwable) { /* pre-migration: no unsubscribe state to honour */ }

// --- Email templates -------------------------------------------------------
function verifyUrl(string $userId): string
{
    $token = issueVerificationToken($userId);
    return 'https://shiarishta.com/verify/' . $token;
}

$verifyTemplates = [
    'verify_1' => [
        'subject' => 'Welcome back — one tap to verify your Shia Rishta account',
        'body' => fn($name, $url) => "Assalamu Alaikum {$name},\n\nYou started creating your Shia Rishta account but haven't verified your email yet. One tap finishes it:\n\n{$url}\n\nThen complete your profile in 2 minutes and start being seen by serious Shia families.\n\nThis link expires in 72 hours.",
    ],
    'verify_2' => [
        'subject' => 'Your Shia Rishta profile is waiting',
        'body' => fn($name, $url) => "Assalamu Alaikum {$name},\n\nYour Shia Rishta account is still unverified, which means your profile is hidden from other members. Verify now and it becomes visible:\n\n{$url}\n\nThis link expires in 72 hours.",
    ],
    'verify_3' => [
        'subject' => 'New members joined Shia Rishta this week — don\'t miss out',
        'body' => fn($name, $url) => "Assalamu Alaikum {$name},\n\nNew Shia members joined this week and are already being seen. Your profile is ready to go — it just needs one verification tap:\n\n{$url}\n\nThis link expires in 72 hours.",
    ],
    'verify_4' => [
        'subject' => 'Your Shia Rishta account is still waiting',
        'body' => fn($name, $url) => "Assalamu Alaikum {$name},\n\nYour Shia Rishta account is still unverified, so your profile stays hidden from other members. One tap fixes it:\n\n{$url}\n\nThis link expires in 72 hours. After that you can request a fresh link from the login page any time.",
    ],
    'verify_weekly' => [
        'subject' => 'Quick reminder — verify your Shia Rishta account',
        'body' => fn($name, $url) => "Assalamu Alaikum {$name},\n\nJust a quick reminder: your Shia Rishta account is waiting for one verification tap. Once verified, your profile becomes visible to Shia families:\n\n{$url}\n\nThis link expires in 72 hours.",
    ],
];

$completeTemplates = [
    'complete_1' => [
        'subject' => 'Finish your Shia Rishta profile in 2 minutes',
        'body' => fn($name) => "Assalamu Alaikum {$name},\n\nYour email is verified — you're almost there. Your profile is still missing a location or a short bio, and without them other members can't find you as easily.\n\nFinish in 2 minutes: https://shiarishta.com/onboard?utm_source=email&utm_medium=recovery\n\nThat's all it takes to start appearing in searches and on the homepage.",
    ],
    'complete_2' => [
        'subject' => 'You\'re almost there — one more step on Shia Rishta',
        'body' => fn($name) => "Assalamu Alaikum {$name},\n\nYour Shia Rishta profile is still missing a location or a bio. Members search by city first — without one, you're invisible in the results that matter most.\n\nAdd them now (2 minutes): https://shiarishta.com/onboard?utm_source=email&utm_medium=recovery",
    ],
    'complete_3' => [
        'subject' => 'Last step to be seen on Shia Rishta',
        'body' => fn($name) => "Assalamu Alaikum {$name},\n\nYour profile has been waiting. Add your city and a line about yourself and you'll start appearing to Shia families looking for someone like you:\n\nhttps://shiarishta.com/onboard?utm_source=email&utm_medium=recovery\n\nIt takes 2 minutes.",
    ],
    'complete_weekly' => [
        'subject' => 'Quick reminder — finish your Shia Rishta profile',
        'body' => fn($name) => "Assalamu Alaikum {$name},\n\nQuick reminder: your Shia Rishta profile is still missing a location and bio, so other members can't find you yet. Two minutes finishes it:\n\nhttps://shiarishta.com/onboard?utm_source=email&utm_medium=recovery",
    ],
];

$interestTemplates = [
    'interest_1' => [
        'subject' => 'Someone expressed interest in your Shia Rishta profile',
        'body' => fn($name, $who, $verified) => "Assalamu Alaikum {$name},\n\n{$who} expressed interest in your profile on Shia Rishta — and is still waiting for your response.\n\nSee their profile and respond here: https://shiarishta.com/messages?utm_source=email&utm_medium=recovery\n\nIf it's a match, one tap sends interest back. If it's not for you, a respectful pass takes one tap too — either way, they won't be left waiting." . ($verified ? '' : "\n\nOne note: you can respond right away, but messaging unlocks once you verify your email — the link is waiting in your account."),
    ],
    'interest_2' => [
        'subject' => 'A reminder — someone is still waiting for your reply',
        'body' => fn($name, $who, $verified) => "Assalamu Alaikum {$name},\n\nJust a reminder: {$who} expressed interest in your Shia Rishta profile and hasn't heard back yet.\n\nTake a look and respond here: https://shiarishta.com/messages?utm_source=email&utm_medium=recovery\n\nSerious members don't wait forever — a yes or a respectful no both take one tap." . ($verified ? '' : "\n\nOne note: you can respond right away, but messaging unlocks once you verify your email — the link is waiting in your account."),
    ],
    'interest_weekly' => [
        'subject' => 'Quick reminder — you have interest waiting on Shia Rishta',
        'body' => fn($name, $who, $verified) => "Assalamu Alaikum {$name},\n\nQuick reminder: {$who} expressed interest in your profile on Shia Rishta and is still waiting.\n\nRespond here: https://shiarishta.com/messages?utm_source=email&utm_medium=recovery" . ($verified ? '' : "\n\nOne note: you can respond right away, but messaging unlocks once you verify your email — the link is waiting in your account."),
    ],
];

// "Fatima" / "Fatima and Ahmed" / "Fatima, Ahmed and 1 more member" /
// "Fatima, Ahmed and 3 more members" — from sender first names.
function whoPhrase(array $firstNames): string
{
    $n = count($firstNames);
    if ($n === 0) return 'A member';
    if ($n === 1) return $firstNames[0];
    if ($n === 2) return $firstNames[0] . ' and ' . $firstNames[1];
    $rest = $n - 2;
    return $firstNames[0] . ', ' . $firstNames[1] . ' and ' . $rest . ' more member' . ($rest > 1 ? 's' : '');
}

// --- Helpers ---------------------------------------------------------------
function sentStages(string $userId): array
{
    $rows = db()->prepare('SELECT stage, sent_at FROM recovery_emails WHERE user_id = ?');
    $rows->execute([$userId]);
    $out = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['stage']] = $r['sent_at'];
    }
    return $out;
}

function recordSent(string $userId, string $stage): void
{
    // Weekly stages repeat: upsert so the row always carries the latest send.
    db()->prepare(
        'INSERT INTO recovery_emails (user_id, stage) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE sent_at = UTC_TIMESTAMP()'
    )->execute([$userId, $stage]);
}

// Send one reminder; true only when the transport actually accepted it.
// Callers record the stage ONLY on true (2026-12-14): this cron used to
// recordSent() unconditionally, so with mail disabled or a send failing,
// stages were marked sent, the drip advanced, and the member never got
// the email — with no delivery log to show it. recovery_emails has no
// status column (a failed row would poison the stage logic), so failures
// are counted in the JSON report and logged here instead of recorded;
// the stage simply retries on the next run.
function sendReminder(string $stage, string $userId, array $mail): bool
{
    if (!mailEnabled()) {
        error_log("[recovery] {$stage} not sent for user {$userId}: mail disabled");
        return false;
    }
    $mail['text'] = (string)($mail['text'] ?? '') . memberUnsubscribeFooter($userId);
    $result = mailSend($mail);
    if (empty($result['sent'])) {
        error_log("[recovery] {$stage} send failed for user {$userId}: " . (string)($result['error'] ?? 'transport reported failure'));
        return false;
    }
    return true;
}

function daysSince(?string $sentAt): float
{
    if (!$sentAt) return 9999;
    return (time() - strtotime($sentAt)) / 86400;
}

// --- VERIFY drip -----------------------------------------------------------
$verifySent = 0;
$verifySkipped = 0;
$verifyFailed = 0;
$unverified = db()->query(
    "SELECT u.id, u.email, u.display_name FROM users u
     LEFT JOIN profiles p ON p.user_id = u.id
     WHERE {$real}{$unsubWhere} AND u.email_verified = 0
     ORDER BY u.created_at ASC"
)->fetchAll(PDO::FETCH_ASSOC);

foreach ($unverified as $u) {
    $sent = sentStages($u['id']);
    $next = null;
    $body = null;
    if (!isset($sent['verify_1'])) {
        $next = 'verify_1';
    } elseif (!isset($sent['verify_2']) && daysSince($sent['verify_1']) >= 1) {
        $next = 'verify_2';
    } elseif (!isset($sent['verify_3']) && daysSince($sent['verify_2']) >= 1) {
        $next = 'verify_3';
    } elseif (!isset($sent['verify_4']) && daysSince($sent['verify_3']) >= 2) {
        $next = 'verify_4';
    } elseif (isset($sent['verify_4']) && daysSince($sent['verify_weekly'] ?? $sent['verify_4']) >= 7) {
        // Persistent weekly reminder until verified (Syed's order 2026-10-24).
        $next = 'verify_weekly';
    }
    if (!$next) {
        $verifySkipped++;
        continue;
    }
    $tpl = $verifyTemplates[$next];
    // No token churn when mail is off: issuing one for an email that
    // will not be sent only adds a dead link row.
    if (!mailEnabled()) {
        error_log("[recovery] {$next} not sent for user {$u['id']}: mail disabled");
        $verifyFailed++;
        continue;
    }
    $url = verifyUrl($u['id']);
    if (!sendReminder($next, $u['id'], [
        'to' => $u['email'],
        'subject' => $tpl['subject'],
        'text' => $tpl['body']($u['display_name'], $url),
    ])) {
        $verifyFailed++;
        continue;
    }
    recordSent($u['id'], $next);
    $verifySent++;
}

// --- COMPLETE drip ---------------------------------------------------------
$completeSent = 0;
$completeSkipped = 0;
$completeFailed = 0;
$incomplete = db()->query(
    "SELECT u.id, u.email, u.display_name FROM users u
     LEFT JOIN profiles p ON p.user_id = u.id
     WHERE {$real}{$unsubWhere} AND u.email_verified = 1
       AND ((p.bio IS NULL OR p.bio = '') OR (p.city IS NULL OR p.city = ''))
     ORDER BY u.created_at ASC"
)->fetchAll(PDO::FETCH_ASSOC);

foreach ($incomplete as $u) {
    $sent = sentStages($u['id']);
    $next = null;
    if (!isset($sent['complete_1'])) {
        $next = 'complete_1';
    } elseif (!isset($sent['complete_2']) && daysSince($sent['complete_1']) >= 1) {
        $next = 'complete_2';
    } elseif (!isset($sent['complete_3']) && daysSince($sent['complete_2']) >= 2) {
        $next = 'complete_3';
    } elseif (isset($sent['complete_3']) && daysSince($sent['complete_weekly'] ?? $sent['complete_3']) >= 7) {
        // Persistent weekly reminder until complete (Syed's order 2026-10-24).
        $next = 'complete_weekly';
    }
    if (!$next) {
        $completeSkipped++;
        continue;
    }
    $tpl = $completeTemplates[$next];
    if (!sendReminder($next, $u['id'], [
        'to' => $u['email'],
        'subject' => $tpl['subject'],
        'text' => $tpl['body']($u['display_name']),
    ])) {
        $completeFailed++;
        continue;
    }
    recordSent($u['id'], $next);
    $completeSent++;
}

// --- INTEREST drip -------------------------------------------------------
$interestSent = 0;
$interestSkipped = 0;
$interestFailed = 0;
$waiting = [];
if (siteSettingBool('interest_nudge_enabled', true)) {
    // Sender-side form of the canonical predicate: users alias s,
    // profiles alias sp (Phase 1.1 — the p. terms must be remapped too).
    $realS = str_replace(['u.', 'p.'], ['s.', 'sp.'], $real);
    $waiting = db()->query(
        "SELECT u.id, u.email, u.display_name, u.email_verified, p.notification_prefs
         FROM users u
         LEFT JOIN profiles p ON p.user_id = u.id
         WHERE {$real}{$unsubWhere}
           AND EXISTS (
             SELECT 1 FROM interests i
             JOIN users s ON s.id = i.from_user_id
             LEFT JOIN profiles sp ON sp.user_id = s.id
             WHERE i.to_user_id = u.id AND {$realS}
               AND NOT EXISTS (SELECT 1 FROM interests m WHERE m.from_user_id = i.to_user_id AND m.to_user_id = i.from_user_id)
               AND NOT EXISTS (SELECT 1 FROM conversations c WHERE (c.user_a = i.from_user_id AND c.user_b = i.to_user_id) OR (c.user_a = i.to_user_id AND c.user_b = i.from_user_id))
               AND NOT EXISTS (SELECT 1 FROM blocks b WHERE (b.blocker_id = i.to_user_id AND b.blocked_id = i.from_user_id) OR (b.blocker_id = i.from_user_id AND b.blocked_id = i.to_user_id))
           )
         ORDER BY u.created_at ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
}

foreach ($waiting as $u) {
    // Respect the member's own email preference for interest mail.
    $prefs = json_decode((string)($u['notification_prefs'] ?? ''), true);
    if (is_array($prefs) && ($prefs['emailInterests'] ?? true) === false) {
        $interestSkipped++;
        continue;
    }
    $sent = sentStages($u['id']);
    $next = null;
    if (!isset($sent['interest_1'])) {
        $next = 'interest_1';
    } elseif (!isset($sent['interest_2']) && daysSince($sent['interest_1']) >= 3) {
        $next = 'interest_2';
    } elseif (isset($sent['interest_2']) && daysSince($sent['interest_weekly'] ?? $sent['interest_2']) >= 7) {
        $next = 'interest_weekly';
    }
    if (!$next) {
        $interestSkipped++;
        continue;
    }
    // Sender first names, oldest first — the people actually waiting.
    $names = db()->prepare(
        "SELECT sp.display_name FROM interests i
         JOIN users s ON s.id = i.from_user_id
         LEFT JOIN profiles sp ON sp.user_id = s.id
         WHERE i.to_user_id = ? AND " . str_replace(['u.', 'p.'], ['s.', 'sp.'], $real) . "
           AND NOT EXISTS (SELECT 1 FROM interests m WHERE m.from_user_id = i.to_user_id AND m.to_user_id = i.from_user_id)
         ORDER BY i.created_at ASC"
    );
    $names->execute([$u['id']]);
    $firstNames = [];
    foreach ($names->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $parts = preg_split('/\s+/', trim((string)($row['display_name'] ?? '')));
        $first = $parts[0] ?? '';
        if ($first !== '') $firstNames[] = $first;
    }
    $tpl = $interestTemplates[$next];
    if (!sendReminder($next, $u['id'], [
        'to' => $u['email'],
        'subject' => $tpl['subject'],
        'text' => $tpl['body']($u['display_name'], whoPhrase($firstNames), (bool)$u['email_verified']),
    ])) {
        $interestFailed++;
        continue;
    }
    recordSent($u['id'], $next);
    $interestSent++;
}

echo json_encode([
    'ok' => true,
    'verify' => ['sent' => $verifySent, 'skipped' => $verifySkipped, 'failed' => $verifyFailed, 'total_unverified' => count($unverified)],
    'complete' => ['sent' => $completeSent, 'skipped' => $completeSkipped, 'failed' => $completeFailed, 'total_incomplete' => count($incomplete)],
    'interest' => ['sent' => $interestSent, 'skipped' => $interestSkipped, 'failed' => $interestFailed, 'total_waiting' => count($waiting)],
]);
