// Unit tests: analytics queue, segmented-input helpers, SEO resolution.
// Pure Node — no browser, no server, no network.
const assert = require('node:assert/strict');
const path = require('node:path');
const os = require('node:os');
const fs = require('node:fs');

const root = path.join(__dirname, '..');
const tmp = path.join(os.tmpdir(), 'sh-unit-imports');
fs.mkdirSync(tmp, { recursive: true });
// Copy ESM sources to .mjs so Node can import them from a CJS test.
for (const [src, out] of [
  ['src/lib/analytics.js', 'analytics.mjs'],
  ['src/lib/onboardingData.js', 'onboardingData.mjs'],
  ['src/lib/dobParts.js', 'dobParts.mjs'],
  ['src/lib/height.js', 'height.mjs'],
  ['src/lib/citizenship.js', 'citizenship.mjs'],
  ['src/lib/locationQuery.js', 'locationQuery.mjs'],
]) {
  fs.copyFileSync(path.join(root, src), path.join(tmp, out));
}

const results = [];
const pass = (name) => { results.push(name); console.log('PASS:', name); };

// seoResolve.js is NOT self-contained (it imports six data modules), so it
// is copied with its import tree preserved and a type:module marker —
// importing it standalone from a bare copy would fail on relative paths.
const seoTmp = path.join(os.tmpdir(), 'sh-unit-seo');
for (const rel of [
  'lib/seoResolve.js',
  'pages/landing/landingPageMeta.js',
  'data/tagLandingPages.js',
  'data/articleMeta.js',
  'data/locationSeo.js',
  'data/placeGrammar.js',
  'data/routeSeo.js',
  'data/socialLinks.js',
]) {
  const dest = path.join(seoTmp, rel);
  fs.mkdirSync(path.dirname(dest), { recursive: true });
  fs.copyFileSync(path.join(root, 'src', rel), dest);
}
fs.writeFileSync(path.join(seoTmp, 'package.json'), JSON.stringify({ type: 'module' }));

(async () => {
  const { createAnalytics, captureFirstTouch, signupAttribution } = await import('file:///' + path.join(tmp, 'analytics.mjs').replace(/\\/g, '/'));
  const onboardingData = await import('file:///' + path.join(tmp, 'onboardingData.mjs').replace(/\\/g, '/'));
  const { daysInMonth, applyDobPart, dobIso, splitDobParts, dobPartsFromDraft, emptyDobParts } = await import('file:///' + path.join(tmp, 'dobParts.mjs').replace(/\\/g, '/'));
  const { parseHeightToCm, heightPartsToCm, cmToHeightParts, heightStringToParts } = await import('file:///' + path.join(tmp, 'height.mjs').replace(/\\/g, '/'));
  const { normalizeCitizenship, addCitizenship } = await import('file:///' + path.join(tmp, 'citizenship.mjs').replace(/\\/g, '/'));
  const { resolveMeta, canonicalFor } = await import('file:///' + path.join(seoTmp, 'lib', 'seoResolve.js').replace(/\\/g, '/'));

  // ── In-memory storage stand-in (no DOM required) ──────────────────────────
  const memoryStorage = () => {
    const map = new Map();
    return {
      getItem: k => (map.has(k) ? map.get(k) : null),
      setItem: (k, v) => map.set(k, String(v)),
      removeItem: k => map.delete(k),
    };
  };

  // 1. Records, counts, exports, clears.
  const a = createAnalytics(memoryStorage());
  assert.equal(a.count(), 0);
  a.track('profile_viewed', { id: 'p1' });
  a.track('interest_sent', { id: 'p1' });
  a.track('profile_viewed', { id: 'p2' });
  assert.equal(a.count(), 3);
  assert.equal(a.count('profile_viewed'), 2);
  const events = a.getEvents();
  assert.equal(events[0].event, 'profile_viewed');
  assert.ok(events[0].ts);
  assert.equal(events[1].props.id, 'p1');
  assert.equal(JSON.parse(a.exportJson()).length, 3);
  a.clear();
  assert.equal(a.count(), 0);
  pass('analytics records, counts, exports, clears');

  // 2. Queue caps at MAX_EVENTS (500), keeping the newest.
  const b = createAnalytics(memoryStorage());
  for (let i = 0; i < 600; i++) b.track('filler', { i });
  const kept = b.getEvents();
  assert.equal(kept.length, 500);
  assert.equal(kept[0].props.i, 100); // oldest 100 dropped
  assert.equal(kept[499].props.i, 599);
  pass('analytics queue caps at 500 keeping newest');

  // 3. Garbage input rejected; corrupted storage tolerated; failures silent.
  const c = createAnalytics(memoryStorage());
  assert.equal(c.track(''), null);
  assert.equal(c.track(null), null);
  // Permanently-corrupt reads: every getItem returns invalid JSON.
  const broken = { getItem: () => 'not json', setItem: () => {}, removeItem: () => {} };
  const d = createAnalytics(broken);
  assert.equal(d.count(), 0);           // corrupted queue tolerated
  assert.doesNotThrow(() => d.track('still_works')); // never throws
  assert.equal(d.count(), 0);           // reads stay corrupt; writes are best-effort
  pass('analytics tolerates bad input and corrupted storage without throwing');

  // 3b. Durable first touch (2026-12-16): localStorage-backed, 30-day
  // TTL, first external referrer host + landing path; first recorded
  // values win and later visits only fill gaps.
  const ftStorage = memoryStorage();
  const ftSession = memoryStorage();
  const setScene = (storage, search, pathname, referrer) => {
    globalThis.window = {
      localStorage: storage,
      sessionStorage: ftSession,
      location: { search, pathname, host: 'shiarishta.com' },
    };
    globalThis.document = { referrer };
  };
  setScene(ftStorage, '?utm_source=instagram&utm_medium=social', '/profiles/abc', 'https://www.instagram.com/reel/xyz');
  const ft1 = captureFirstTouch();
  assert.equal(ft1.utm_source, 'instagram');
  assert.equal(ft1.referrer_host, 'www.instagram.com');
  assert.equal(ft1.landing_path, '/profiles/abc');
  assert.ok(JSON.parse(ftStorage.getItem('shiarishta_first_touch_v1')));
  // A later, different arrival must NOT overwrite the first touch.
  setScene(ftStorage, '?utm_source=google', '/', 'https://www.google.com/search?q=x');
  const ft2 = captureFirstTouch();
  assert.equal(ft2.utm_source, 'instagram');
  assert.equal(ft2.referrer_host, 'www.instagram.com');
  pass('first touch persists and first recorded values win');

  // Gap fill: a direct first visit records no referrer; the first
  // EXTERNAL referrer seen later fills the gap (and re-pins the path).
  const gapStorage = memoryStorage();
  setScene(gapStorage, '', '/', '');
  const g1 = captureFirstTouch();
  assert.equal(g1.referrer_host, '');
  setScene(gapStorage, '', '/city/dallas', 'https://www.google.com/');
  const g2 = captureFirstTouch();
  assert.equal(g2.referrer_host, 'www.google.com');
  assert.equal(g2.landing_path, '/city/dallas');
  // An internal referrer is not a source.
  const intStorage = memoryStorage();
  setScene(intStorage, '', '/profiles', 'https://shiarishta.com/onboard');
  assert.equal(captureFirstTouch().referrer_host, '');
  pass('first touch fills the first external referrer and ignores internal ones');

  // TTL: a touch older than 30 days is wiped and re-captured.
  const oldStorage = memoryStorage();
  oldStorage.setItem('shiarishta_first_touch_v1', JSON.stringify({
    utm_source: 'old', utm_medium: '', utm_campaign: '',
    referrer_host: 'old.example.com', landing_path: '/old',
    ts: Date.now() - 31 * 24 * 60 * 60 * 1000,
  }));
  setScene(oldStorage, '?utm_source=fresh', '/new', '');
  const g3 = captureFirstTouch();
  assert.equal(g3.utm_source, 'fresh');
  assert.equal(g3.landing_path, '/new');
  pass('first touch expires after 30 days and re-captures');

  // signupAttribution carries the durable fields to the register payload.
  setScene(ftStorage, '', '/onboard', 'https://shiarishta.com/profiles');
  const attr = signupAttribution();
  assert.equal(attr.utm_source, 'instagram');
  assert.equal(attr.signup_referrer_host_first, 'www.instagram.com');
  assert.equal(attr.signup_landing_path, '/profiles/abc');
  delete globalThis.window;
  delete globalThis.document;
  pass('signupAttribution sends first-touch host and landing path');

  // 4. Completeness is SERVER-ONLY (Phase 1.4, 2026-12-17): the client
  // formula computeProfileCompleteness was deleted because it scored the
  // same profile differently from the server percent in the same minute.
  // The invariant this test now guards is the deletion itself — a locally
  // computed rival number must never come back. The one completeness
  // number is GET /api/users/me/completeness.
  assert.equal(onboardingData.computeProfileCompleteness, undefined,
    'client completeness formula must not exist — server percent only');
  pass('completeness is server-only: no client formula in onboardingData');

  // 5. Segmented DOB: a PARTIAL pick must survive (2026-11-13 P0 regression
  // guard — the first segmented picker derived the parts from the assembled
  // ISO string, so picking Day alone wrote '' and the select snapped back
  // to its placeholder; the trio could never be completed and signup was
  // blocked on web + both apps).
  let parts = applyDobPart(emptyDobParts(), 'day', '15');
  assert.deepEqual(parts, { day: '15', month: '', year: '' });
  assert.equal(dobIso(parts), ''); // not a date yet — but the pick is KEPT
  parts = applyDobPart(parts, 'month', '09');
  assert.deepEqual(parts, { day: '15', month: '09', year: '' });
  parts = applyDobPart(parts, 'year', '1992');
  assert.equal(dobIso(parts), '1992-09-15'); // assembles only when complete
  pass('DOB partial picks survive and assemble when complete');

  // 6. DOB day clamp follows the NEW parts, leap years included.
  let feb = applyDobPart({ day: '31', month: '01', year: '1998' }, 'month', '02');
  assert.equal(feb.day, '28'); // 1998 is not a leap year
  feb = applyDobPart({ day: '31', month: '01', year: '' }, 'month', '02');
  assert.equal(feb.day, '29'); // no year yet — February allows 29
  feb = applyDobPart(feb, 'year', '1999');
  assert.equal(feb.day, '28'); // the year pick re-clamps
  assert.equal(daysInMonth('2000', '02'), 29);
  pass('DOB day clamps against the new month/year');

  // 7. DOB draft restore: stored parts win; a legacy draft carrying only a
  // complete dateOfBirth (the buggy build could save nothing else) splits.
  assert.deepEqual(dobPartsFromDraft({ dobDay: '05', dobMonth: '', dobYear: '' }), { day: '05', month: '', year: '' });
  assert.deepEqual(dobPartsFromDraft({ dateOfBirth: '1992-09-10' }), { day: '10', month: '09', year: '1992' });
  assert.deepEqual(dobPartsFromDraft(null), { day: '', month: '', year: '' });
  assert.equal(dobIso(splitDobParts('1992-09-10')), '1992-09-10');
  pass('DOB draft restore: parts kept, legacy ISO drafts split');

  // 8. Filtered browse is faceted navigation, not a landing page (GSC
  // 2026-11-08: 29 /profiles?… variants under "Crawled – not indexed" and
  // "Soft 404"). Any real query string on /profiles → noindex, follow with
  // the browse title kept; the clean route stays indexable; a bare "?"
  // changes nothing; queries on other routes are ignored; the canonical
  // never carries the query.
  const cleanBrowse = resolveMeta('/profiles');
  assert.equal(cleanBrowse.index, true);
  const filtered = resolveMeta('/profiles', '?city=Leeds');
  assert.equal(filtered.index, false);
  assert.equal(filtered.robots, 'noindex, follow');
  assert.equal(filtered.title, cleanBrowse.title);
  assert.equal(resolveMeta('/profiles/', '?country=Iran').index, false);
  assert.equal(resolveMeta('/profiles', '?').index, true);
  assert.equal(resolveMeta('/profiles', '').index, true);
  assert.equal(resolveMeta('/blog', '?utm_source=x').index, true);
  assert.equal(canonicalFor('/profiles'), 'https://shiarishta.com/profiles/');
  pass('filtered browse: noindex+follow with clean canonical, clean route indexable');

  // 9. Height parsing must survive phone keyboards (2026-11-14: iOS smart
  // punctuation turned 5'10" into curly quotes and the old parser rejected
  // the member's own height at onboarding). Every quote style a keyboard
  // can produce parses to the same cm; the chooser parts are independent
  // state and a partial pick derives to null, never a snapped-back value.
  assert.equal(parseHeightToCm('5\'10"'), 178);
  assert.equal(parseHeightToCm('5’10”'), 178);
  assert.equal(parseHeightToCm('5′10″'), 178);
  assert.equal(parseHeightToCm('5\'10\'\''), 178);
  assert.equal(parseHeightToCm('170 cm'), 170);
  assert.equal(parseHeightToCm('abc'), null);
  assert.equal(heightPartsToCm({ feet: '5', inches: '10' }), 178);
  assert.equal(heightPartsToCm({ feet: '5', inches: '' }), null);
  assert.equal(heightPartsToCm({ feet: '', inches: '' }), null);
  assert.deepEqual(cmToHeightParts(178), { feet: '5', inches: '10' });
  assert.deepEqual(heightStringToParts('5’10”'), { feet: '5', inches: '10' });
  assert.deepEqual(heightStringToParts(''), { feet: '', inches: '' });
  pass('height: smart quotes parse; chooser parts derive cm, partial pick is null');

  // 10. Citizenship write-your-own (2026-11-14): a typed value normalizes
  // (case, spacing), adopts the listed spelling when it matches one, and
  // rejects commas (the storage separator), digits, and over-length text.
  assert.equal(normalizeCitizenship('  kashmiri  '), 'Kashmiri');
  assert.equal(normalizeCitizenship('US, UK'), null);
  assert.equal(normalizeCitizenship('Indian2'), null);
  assert.equal(normalizeCitizenship(''), null);
  assert.deepEqual(addCitizenship([], 'pakistan', ['Pakistan', 'India']), ['Pakistan']);
  assert.deepEqual(addCitizenship(['Pakistan'], 'PAKISTAN', ['Pakistan']), null);
  assert.deepEqual(addCitizenship(['India'], 'Kashmiri', ['Pakistan']), ['India', 'Kashmiri']);
  pass('citizenship: typed values normalize, listed spelling wins, junk rejected');

  // Location page queries: a curated city+country slug (hyderabad-india)
  // must query the API by its real stored fields — the slug-derived
  // display name ("Hyderabad India") matched zero members live and the
  // page stamped itself "Page Not Found". Regression guard (2026-11-16).
  const { locationQueryParams } = await import('file:///' + path.join(tmp, 'locationQuery.mjs').replace(/\\/g, '/'));
  assert.deepEqual(
    locationQueryParams({ isCountry: false, curatedEntry: { slug: 'hyderabad-india', name: 'Hyderabad', country: 'India' }, displayName: 'Hyderabad India' }),
    { city: 'Hyderabad', country: 'India' });
  assert.deepEqual(
    locationQueryParams({ isCountry: false, curatedEntry: { slug: 'hyderabad-pakistan', name: 'Hyderabad', country: 'Pakistan' }, displayName: 'Hyderabad Pakistan' }),
    { city: 'Hyderabad', country: 'Pakistan' });
  assert.deepEqual(
    locationQueryParams({ isCountry: false, curatedEntry: { slug: 'karachi', name: 'Karachi', country: 'Pakistan' }, displayName: 'Karachi' }),
    { city: 'Karachi', country: 'Pakistan' });
  assert.deepEqual(
    locationQueryParams({ isCountry: true, curatedEntry: { slug: 'usa', name: 'United States' }, displayName: 'Usa' }),
    { country: 'United States' });
  assert.deepEqual(
    locationQueryParams({ isCountry: false, curatedEntry: null, displayName: 'D I Khan' }),
    { city: 'D I Khan' });
  assert.deepEqual(
    locationQueryParams({ isCountry: true, curatedEntry: null, displayName: 'Canada' }),
    { country: 'Canada' });
  pass('locationQuery: curated city+country slugs query by stored fields, dynamic slugs by display name');

  fs.mkdirSync('C:/Users/Mitchell/AppData/Local/Temp/member-audit', { recursive: true });
  fs.writeFileSync('C:/Users/Mitchell/AppData/Local/Temp/member-audit/unit-tests.json',
    JSON.stringify({ passed: results, ts: new Date().toISOString() }, null, 2));
  console.log(`ALL PASS: ${results.length} unit checks`);
})().catch(e => { console.error(e); process.exitCode = 1; });

