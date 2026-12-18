<?php
/**
 * Child-process probe for the profile visibility + match helpers.
 *
 * Runs in its own PHP process because lib/db.php declares its own db() and
 * admin-routing-test.php already stubs one. It loads the REAL lib/db.php,
 * routes/messages.php and routes/profiles.php against an in-memory db stub, then
 * prints one key=json line per observation for the parent to assert on.
 *
 * The parent copies this file to a temp path before running it, so __DIR__ must
 * resolve relative to the tests/ directory.
 */
declare(strict_types=1);

/**
 * Minimal statement: hands back whatever rows the test queued.
 *
 * SQL-aware since 2026-12-15: the queued rows belong to the interests
 * table ONLY (they drive mutualInterest()). Every other table reads as
 * empty — no blocks, no reveal grants, no verified-email row — because
 * visibleProfile() also consults blocks/reveals for signed-in viewers,
 * and an interest row handed to the blocks query would read as a block
 * and hide the very profile under test.
 */
final class ProbeStmt
{
    private string $sql = '';
    public function __construct(string $sql = '') { $this->sql = $sql; }
    public function execute(array $p = []): bool { return true; }
    public function fetchAll(): array
    {
        return str_contains($this->sql, 'FROM interests') ? ($GLOBALS['probe_rows'] ?? []) : [];
    }
    public function fetch()
    {
        return false;
    }
    public function rowCount(): int { return count($GLOBALS['probe_rows'] ?? []); }
}

/** db() stand-in. Nothing in this probe should need a real database. */
function db()
{
    return new class {
        public function prepare(string $sql): ProbeStmt { return new ProbeStmt($sql); }
        public function query(string $sql): ProbeStmt { return new ProbeStmt($sql); }
        public function exec(string $sql): bool { return true; }
    };
}

// Stub only what lib/db.php does NOT provide, and only before including it.
// db.php's own db() is function_exists-guarded so we can inject a fake handle;
// its requestJson()/sanitizeText() are real and fine to use as-is. Every other
// helper below lives in a file this probe does NOT load.
function je(string $msg, int $status = 400): void { throw new RuntimeException($msg); }
function json($data = null, int $status = 200): void { throw new RuntimeException('JSON_CAPTURED'); }
function uuid(): string { return 'probe-uuid'; }
function rateCheck(string $a, string $b, int $c, int $d, string $e): void {}
function cip(): string { return '127.0.0.1'; }
function requireVerifiedEmail(string $uid): void {}
function cleanMessage(string $text): string { return $text; }

require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/ProfileService.php';
require __DIR__ . '/../routes/messages.php';
require __DIR__ . '/../routes/profiles.php';

/** A representative public profile row; $over patches individual fields. */
function probeRow(array $over = []): array
{
    return array_merge([
        'user_id' => 'u2', 'display_name' => 'Ayesha', 'age' => 27,
        'gender' => 'female', 'city' => 'London', 'country' => 'UK',
        'bio' => 'Looking for a kind, practising partner.',
        'expectations' => 'A peaceful, deen-centred home.',
        'about_family' => 'Family lives in London.',
        'visibility' => 'public', 'photos_visibility' => 'public',
        'photo_url' => '/photos/u2.jpg', 'is_blocked' => 0, 'is_verified' => 1,
    ], $over);
}

/** Emit one observation for the parent to assert on. */
function emit(string $key, $value): void
{
    echo $key . '=' . json_encode($value, JSON_UNESCAPED_SLASHES) . "\n";
}

// ── Anonymous visitor ────────────────────────────────────────────────────────
$anon = visibleProfile(probeRow(), null);
emit('anon_is_array', is_array($anon));
emit('anon_bio', $anon['bio'] ?? null);
emit('anon_expectations', $anon['expectations'] ?? null);
emit('anon_family', $anon['aboutFamily'] ?? null);
emit('anon_photo', $anon['photo'] ?? null);
emit('anon_locked', (bool)($anon['photosLocked'] ?? true));
emit('anon_leaks_contact',
    array_key_exists('email', (array)$anon) || array_key_exists('contact', (array)$anon));

// "After interest" photos stay gated — that choice belongs to the member.
$after = visibleProfile(probeRow(['photos_visibility' => 'members']), null);
emit('after_tier_locked', (bool)($after['photosLocked'] ?? false));
emit('after_tier_photo', $after['photo'] ?? null);

// `private` is the one setting that hides a profile outright.
emit('private_hidden_anon', visibleProfile(probeRow(['visibility' => 'private']), null) === null);
emit('private_hidden_member', visibleProfile(probeRow(['visibility' => 'private']), ['uid' => 'u1']) === null);
emit('owner_sees_private', is_array(visibleProfile(probeRow(['visibility' => 'private']), ['uid' => 'u2'])));

// A signed-in viewer is not "members only" — they see the after-interest tier.
$authed = visibleProfile(probeRow(['photos_visibility' => 'members']), ['uid' => 'u1']);
emit('authed_photo', $authed['photo'] ?? null);
emit('authed_bio', $authed['bio'] ?? null);

// ── Guest payload trim (2026-11-24 audit B-04 remainder, Phase 4) ───────────
// A fully-populated row: employer, income, institution, citizenships and the
// exact last-active instant must be ABSENT from the anonymous payload (keys
// not present at all — a null would still confirm the field exists), while
// the coarse lastActive label stays. A signed-in viewer keeps all of them.
$fullRow = probeRow([
    'employer' => 'Acme Ltd', 'income_range' => '50-75k', 'income_currency' => 'GBP',
    'education_institution' => 'SOAS', 'citizenships' => 'British',
    'last_active_at' => '2026-11-24 10:00:00',
]);
$anonFull = visibleProfile($fullRow, null);
foreach (['employer', 'incomeRange', 'incomeCurrency', 'educationInstitution', 'citizenships', 'lastActiveAt'] as $k) {
    emit('anon_has_' . $k, is_array($anonFull) && array_key_exists($k, $anonFull));
}
emit('anon_last_active_label', is_array($anonFull) && array_key_exists('lastActive', $anonFull));
$authedFull = visibleProfile($fullRow, ['uid' => 'u1']);
foreach (['employer', 'incomeRange', 'incomeCurrency', 'educationInstitution', 'citizenships', 'lastActiveAt'] as $k) {
    emit('authed_has_' . $k, is_array($authedFull) && array_key_exists($k, $authedFull) && $authedFull[$k] !== null && $authedFull[$k] !== '');
}

// ── Matches-only presence (2026-12-17, Syed's order) ───────────────────────
// Online status / last seen travel only to the owner and mutual matches.
// The signed-in NON-match above (probe_rows empty at that point) must have
// received neither lastActiveAt nor a presence object; a two-way match
// receives both.
emit('nonmatch_presence', is_array($authedFull) && ($authedFull['presence'] ?? null) !== null);
$GLOBALS['probe_rows'] = [
    ['from_user_id' => 'u1', 'to_user_id' => 'u2'],
    ['from_user_id' => 'u2', 'to_user_id' => 'u1'],
];
$matchFull = visibleProfile($fullRow, ['uid' => 'u1']);
emit('match_has_lastActiveAt', is_array($matchFull) && ($matchFull['lastActiveAt'] ?? null) !== null);
emit('match_presence', is_array($matchFull) && is_array($matchFull['presence'] ?? null) && !empty($matchFull['presence']['lastActiveAt']));
$GLOBALS['probe_rows'] = [];

// ── Location normalisation (2026-11-24 audit E-01a, Phase 4B) ───────────────
// Country variants members actually type must store in ONE canonical form
// (the onboarding list's spellings), or exact-match country filters miss
// rows. City gets case/whitespace normalisation only.
$countryCases = [
    'usa' => 'USA', 'Usa' => 'USA', 'United States' => 'USA', 'america' => 'USA',
    'uae' => 'UAE', 'United Arab Emirates' => 'UAE',
    'UK' => 'United Kingdom', 'england' => 'United Kingdom',
    'KSA' => 'Saudi Arabia', 'Pakistan' => 'Pakistan', 'india' => 'India',
];
$countryMapOk = true;
foreach ($countryCases as $typed => $expect) {
    $loc = ['country' => $typed];
    ProfileService::normalizeLocation($loc);
    if (($loc['country'] ?? null) !== $expect) $countryMapOk = false;
}
emit('country_map_ok', $countryMapOk);
$loc = ['country' => 'usa'];
ProfileService::normalizeLocation($loc);
emit('country_usa_lower', $loc['country'] ?? null);
$loc = ['city' => '  new   york ', 'country' => 'usa'];
ProfileService::normalizeLocation($loc);
emit('city_normalised', $loc['city'] ?? null);
emit('city_country_canonical', $loc['country'] ?? null);
// "City, Country" typed into the city field splits, and the split country
// is canonicalised too.
$loc = ['city' => 'London, UK'];
ProfileService::normalizeLocation($loc);
emit('split_city', $loc['city'] ?? null);
emit('split_country', $loc['country'] ?? null);

// ── Match gating ────────────────────────────────────────────────────────────
// "Matched" had three separate implementations; one helper now defines it.
// Two distinct interest rows (in either direction) is what makes it mutual.
$GLOBALS['probe_rows'] = [['from_user_id' => 'u1', 'to_user_id' => 'u2']];
emit('one_sided_is_match', mutualInterest('u1', 'u2'));
$GLOBALS['probe_rows'] = [
    ['from_user_id' => 'u1', 'to_user_id' => 'u2'],
    ['from_user_id' => 'u2', 'to_user_id' => 'u1'],
];
emit('two_way_is_match', mutualInterest('u1', 'u2'));

// ── Private PHOTO tier (Syed's rule, 2026-12-15) ────────────────────────────
// A private-tier photo is no longer invisible: everyone without clear
// access is offered the crushed blur derivative, and the clear photo
// opens for a match (mutual interest). Profile visibility 'private'
// (above) is a different, unchanged switch.
$GLOBALS['probe_rows'] = [];
$privAnon = visibleProfile(probeRow(['photos_visibility' => 'private']), null);
emit('private_photo_anon_blur', $privAnon['photoBlur'] ?? null);
emit('private_photo_anon_photo', $privAnon['photo'] ?? null);
emit('private_photo_anon_locked', (bool)($privAnon['photosLocked'] ?? false));
$privMember = visibleProfile(probeRow(['photos_visibility' => 'private']), ['uid' => 'u1']);
emit('private_photo_member_blur', $privMember['photoBlur'] ?? null);
emit('private_photo_member_photo', $privMember['photo'] ?? null);
emit('private_photo_member_locked', (bool)($privMember['photosLocked'] ?? false));
$GLOBALS['probe_rows'] = [
    ['from_user_id' => 'u1', 'to_user_id' => 'u2'],
    ['from_user_id' => 'u2', 'to_user_id' => 'u1'],
];
$privMatch = visibleProfile(probeRow(['photos_visibility' => 'private']), ['uid' => 'u1']);
emit('private_photo_match_photo', $privMatch['photo'] ?? null);
emit('private_photo_match_blur', $privMatch['photoBlur'] ?? null);
emit('private_photo_match_locked', (bool)($privMatch['photosLocked'] ?? true));
$GLOBALS['probe_rows'] = [];

// ── Sample profiles ───────────────────────────────────────────────────────────
// A seeded example profile must be labelled as one in every payload, so the UI
// can badge it and block contact. Missing this is how polished sample content
// ends up reading as a real person.
//
// visibleProfile() now consults the blocks table for signed-in viewers
// (isBlockedBetween, P0 batch 2026-11-09). The stub's fetch() hands back
// whatever rows the match-gating section queued above, so clear them first —
// in this probe's world there are no blocks, and a stale match row must not
// read as one.
$GLOBALS['probe_rows'] = [];
$demoAnon = visibleProfile(probeRow(['is_demo' => 1]), null);
emit('demo_flag_anon', $demoAnon['isDemo'] ?? null);
$demoAuthed = visibleProfile(probeRow(['is_demo' => 1]), ['uid' => 'u1']);
emit('demo_flag_authed', $demoAuthed['isDemo'] ?? null);
// A real member must NOT be flagged — this is the case that would mislabel every
// genuine profile on the site if it regressed.
$realAnon = visibleProfile(probeRow(['is_demo' => 0]), null);
emit('real_flag_false', $realAnon['isDemo'] ?? null);
// Absent column (a database predating is_demo) must read as false, not null.
emit('real_flag_missing_column', visibleProfile(probeRow(), null)['isDemo'] ?? null);