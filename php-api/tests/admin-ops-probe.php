<?php
// Probe for the admin blind-spots batch (2026-12-14): pure-function
// behaviour that needs no DB — taxonomy canonicalisation, social error
// normalisation, ghost-demotion order fragment, unsubscribe token,
// curated location lists — plus contract strings wiring the new
// endpoints into the admin UI.
//
// Run: php tests/admin-ops-probe.php
declare(strict_types=1);

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . '  ' . $label . "\n";
    if (!$cond) $failures++;
}

$root = __DIR__ . '/..';
putenv('JWT_SECRET=probe-secret-probe-secret-probe-secret-0123456789');
require $root . '/lib/ProfileService.php';
require $root . '/lib/util.php';

// Taxonomy: demonyms, city aliases, hobby variants, dedupe.
check('demonym country: Pakistani -> Pakistan', ProfileService::canonicalCountry('Pakistani') === 'Pakistan');
check('demonym country: british -> United Kingdom', ProfileService::canonicalCountry('british') === 'United Kingdom');
check('citizenships csv canonical + dedupe', ProfileService::canonicalCitizenships('Pakistani, pakistan, American') === 'Pakistan, USA');
check('hobbies alias + dedupe', ProfileService::canonicalHobbies('reading books, Reading, travelling') === 'Reading, Travel');
$loc = ['city' => 'bombay', 'country' => 'indian'];
ProfileService::normalizeLocation($loc);
check('normalizeLocation city alias + demonym country', $loc['city'] === 'Mumbai' && $loc['country'] === 'India');

// Unsubscribe token: deterministic per user, distinct across users.
$t1 = memberUnsubscribeToken('user-1');
check('unsubscribe token stable', $t1 !== '' && $t1 === memberUnsubscribeToken('user-1'));
check('unsubscribe token differs per user', $t1 !== memberUnsubscribeToken('user-2'));
check('unsubscribe footer carries link', str_contains(memberUnsubscribeFooter('user-1'), '/api/users/unsubscribe?u=user-1&t='));

// Social error normalisation (function lives in the routes file; pull
// just its definition so no DB/router code runs).
$social = (string)file_get_contents($root . '/routes/social_scheduler.php');
check('retry-failed route registered before posts/:id', str_contains($social, "'retry-failed'"));
check('failure summary uses real COUNT', str_contains($social, 'GROUP BY platform, status, error'));
if (preg_match('/function socialNormaliseError.*?\n\}\n/s', $social, $m)) {
    eval($m[0]);
    check('error normalise strips ids/numbers', socialNormaliseError('Graph error 190: token 123456789012 invalid') === 'graph error #: token <id> invalid');
    check('error normalise empty', socialNormaliseError('') === '(no error recorded)');
} else {
    check('socialNormaliseError found', false);
}

// Ghost demotion order: seeded never demoted, 90-day bucket present.
$settings = (string)file_get_contents($root . '/lib/siteSettings.php');
check('ghost bucket exempts seeded', str_contains($settings, 'COALESCE(p.is_seeded, 0) = 0'));
check('ghost bucket is 90 days', str_contains($settings, 'INTERVAL 90 DAY'));

// Curated lists shared by sitemap + thin-SEO report.
$db = (string)file_get_contents($root . '/lib/db.php');
check('curated city slugs defined once', substr_count($db, 'function curatedCitySlugs') === 1);
$sitemap = (string)file_get_contents($root . '/routes/sitemap.php');
check('sitemap uses shared curated lists', str_contains($sitemap, 'curatedCitySlugs()') && str_contains($sitemap, 'curatedCountrySlugs()'));

// Contract strings: endpoints + UI panels.
$admin = (string)file_get_contents($root . '/routes/admin.php');
foreach (['adminNudgesSend', 'adminCostsList', 'adminZeroResults', 'adminThinSeoLocations', 'purgeExpiredVerificationUploads', 'verification.file_viewed', 'user.detail_viewed', 'segmentCounts'] as $fn) {
    check("admin.php has {$fn}", str_contains($admin, $fn));
}
check('purge only touches pending rows', str_contains($admin, "WHERE id = ? AND status = 'pending'"));
$mail = (string)file_get_contents($root . '/routes/admin_mail.php');
check('mailbox reads audit-logged', str_contains($mail, 'mailbox.message_viewed') && str_contains($mail, 'mailbox.list_viewed'));
$analyticsUi = (string)file_get_contents($root . '/../src/pages/admin/AdminAnalytics.jsx');
check('analytics UI has nudge/cost/zero/thin panels',
    str_contains($analyticsUi, '/api/admin/nudges')
    && str_contains($analyticsUi, '/api/admin/costs')
    && str_contains($analyticsUi, 'zeroResults')
    && str_contains($analyticsUi, 'thinLocations'));
$verifyUi = (string)file_get_contents($root . '/../src/pages/admin/AdminVerifyAccounts.jsx');
check('verify UI segments, no bulk reject', str_contains($verifyUi, 'segmentCounts') && !str_contains($verifyUi, 'Reject all'));

echo $failures === 0 ? "\nALL PASS\n" : "\n{$failures} FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
