<?php
// Phase 4 (2026-12-17) — Scheduler & storage truth.
//
// Pins, offline (pure functions + contract strings, the pattern of
// the sibling social tests):
//   4.1 the storage watchdog is evaluated by the PUBLISH cron (the
//       trigger that demonstrably runs); social-autopilot-cron.php
//       is DELETED (no third state); watchdog state is panel-visible
//       with its evaluation timestamp.
//   4.2 ingest is transactional (temp name, promote on row, shutdown
//       guard deletes on failure); the mediaRef path has the same
//       budget check as the main path; the orphan sweep tool lists
//       unreferenced files and its delete re-checks references.
//   4.3 ONE cap system (see social-publisher-fixes-test for the cap
//       maths): ingest creates a 'held' target at cap; the autopilot
//       today-count uses the New York day like everything else.
//   4.4 dead-target error classification for the admin triage; the
//       media URL is only built when the file exists (the
//       "publicly reachable url" root cause); token expiry summary
//       is wired into the watchdog state + settings payload.
//
// Run: php tests/social-phase4-test.php
declare(strict_types=1);

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) $failures++;
}

$root = __DIR__ . '/..';
require $root . '/lib/SocialPublisher.php';
require $root . '/lib/SocialStorage.php';
require $root . '/routes/social_scheduler.php';

$publisher = (string)file_get_contents($root . '/lib/SocialPublisher.php');
$storage = (string)file_get_contents($root . '/lib/SocialStorage.php');
$routes = (string)file_get_contents($root . '/routes/social_scheduler.php');
$cron = (string)file_get_contents($root . '/social-publish-cron.php');
$ui = (string)file_get_contents($root . '/../src/pages/admin/AdminSocialScheduler.jsx');
$schema = (string)file_get_contents($root . '/db/schema.sql');

// ── 4.1 watchdog on a real trigger ─────────────────────────────────────
check('4.1 publish cron evaluates the storage watchdog', str_contains($cron, 'socialStorageWatchdogEvaluate()'));
check('4.1 publish cron runs an emergency purge at the emergency tier', str_contains($cron, "socialPurgeSweep(true)"));
check('4.1 publish cron releases held targets', str_contains($cron, 'socialReleaseHeldTargets()'));
check('4.1 social-autopilot-cron.php is deleted (no third state)', !is_file($root . '/social-autopilot-cron.php'));
check('4.1 watchdog state carries tier + evaluatedAt for the panel',
    str_contains($storage, "'evaluatedAt' => gmdate('Y-m-d H:i:s') . ' UTC'") && str_contains($storage, "'tier' => \$tier"));
check('4.1 settings payload exposes watchdog tier + timestamp',
    str_contains($routes, "'watchdogTier'") && str_contains($routes, "'watchdogEvaluatedAt'"));
check('4.1 UI shows the watchdog timestamp', str_contains($ui, 'watchdogEvaluatedAt'));

// ── 4.2 transactional ingest + orphan tool ─────────────────────────────
check('4.2 ingest stores the video under a temp name', str_contains($routes, "socialStoreUpload(\$_FILES['video'], 'video', true)"));
check('4.2 temp names carry the .tmp infix', str_contains($routes, "(\$temp ? '.tmp' : '')"));
check('4.2 ingest registers a shutdown guard that deletes uncommitted files',
    str_contains($routes, 'register_shutdown_function') && str_contains($routes, '$ingestCommitted'));
check('4.2 ingest promotes the temp file only after the row exists', str_contains($routes, '$promote = static function'));
check('4.2 mediaRef path has the budget check (507 before queueing)',
    str_contains($routes, "socialMediaBudgetExceeded((int)@filesize(\$refAbs))") && str_contains($routes, "json(['error' => socialMediaBudgetError()], 507)"));
check('4.2 ingest insert failure returns a generic error (no exception text)',
    str_contains($routes, "'ingest insert failed — nothing was saved'") && !str_contains($routes, "'ingest insert failed: '"));
check('4.2 orphan list function exists', function_exists('socialOrphanMediaList'));
check('4.2 orphan delete re-checks references at delete time',
    str_contains($storage, 'function socialOrphanMediaDelete') && str_contains($storage, 'referenced by a post — kept'));
check('4.2 orphan list skips in-flight temp files', str_contains($storage, "str_contains(\$name, '.tmp.')"));
check('4.2 orphan endpoints are routed', str_contains($routes, "\$sub === 'orphans'") && str_contains($routes, 'socialOrphansDelete'));
check('4.2 purge preview shows per-item target state', str_contains($storage, 'function socialPurgePreview') && str_contains($routes, "'purgePreview'"));

// ── 4.3 one cap system + held ──────────────────────────────────────────
check('4.3 ingest creates a HELD target at cap instead of no row',
    str_contains($routes, "'held'") && str_contains($routes, 'Held at ingest:'));
check('4.3 ingest response reports held platforms', str_contains($routes, "'held' => array_keys(\$held)"));
check('4.3 held is a documented target status in schema.sql', str_contains($schema, "'held' = Phase 4"));
check('4.3 held aggregates like pending in the post status', str_contains($publisher, "in_array(\$s, ['pending', 'publishing', 'held'], true)"));
check('4.3 held targets are NOT claimable by the publisher', socialTargetClaimable(['status' => 'held', 'updated_at' => '2026-11-22 18:00:00'], strtotime('2026-11-22 19:00:00 UTC')) === false);
check('4.3 autopilot today-count uses NY day bounds', str_contains((string)file_get_contents($root . '/lib/SocialAutopilot.php'), 'socialNyDayBoundsUtc'));
check('4.3 UI queue shows held targets + the held explainer', str_contains($ui, 'heldTotal') && str_contains($ui, 'held:'));

// ── 4.4 triage, media URL root cause, token expiry ─────────────────────
check('4.4 classifier: publicly-reachable error is the media-url class',
    socialClassifyTargetError('Instagram requires media with a publicly reachable URL') === 'media-url');
check('4.4 classifier: missing file is the media-url class',
    socialClassifyTargetError('Instagram media file is missing on the server') === 'media-url');
check('4.4 classifier: token errors classified', socialClassifyTargetError('OAuthException: token has expired (190)') === 'token');
check('4.4 classifier: quota errors classified', socialClassifyTargetError('Application request limit reached — rate limited') === 'quota-rate');
check('4.4 classifier: empty error is unknown', socialClassifyTargetError(null) === 'unknown' && socialClassifyTargetError('') === 'unknown');
check('4.4 triage payload is in the posts list', str_contains($routes, "'deadTriage' => socialDeadTriage()"));
check('4.4 queue dedupe tooling is in the posts list', str_contains($routes, "'duplicateQueue' => socialQueueDuplicates()"));
check('4.4 media URL requires the file to exist on disk',
    str_contains($publisher, 'if (socialMediaFile((string)$post[\'media_path\']) === null) return null;'));
check('4.4 instagram names a missing file honestly instead of blaming the URL',
    str_contains($publisher, 'Instagram media file is missing on the server'));
check('4.4 token expiry summary exists and warns at <=2 days',
    function_exists('socialTokenExpirySummary') && str_contains($publisher, "\$days <= 2"));
check('4.4 watchdog state includes token expiry for all platforms',
    str_contains($storage, "\$state['tokenExpiry'] = socialTokenExpirySummary()"));
check('4.4 Meta connect stamps a tracked token expiry (was NULL/unknown)',
    str_contains($routes, '$metaExpires = gmdate(') && str_contains($routes, "socialUpsertAccount('facebook'") && str_contains($routes, '$metaExpires, $scopes'));
check('4.4 UI renders triage, duplicates, purge preview and orphans',
    str_contains($ui, 'Dead-queue triage') && str_contains($ui, 'Possible duplicate queue items')
    && str_contains($ui, 'Purge preview') && str_contains($ui, 'Orphan media'));

echo $failures === 0 ? "\nALL PASS\n" : "\n{$failures} FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
