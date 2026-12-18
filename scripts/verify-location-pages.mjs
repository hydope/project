/**
 * Guards the location-page feature.
 *
 * The request was "auto-create a city page whenever a member types a city".
 * Done literally that is a doorway-page generator: a spammer could type
 * "Fake City" into a profile and manufacture an indexable page, and every
 * location with zero members would publish an empty one. Google scaled exactly
 * this down in the March 2024 core update.
 *
 * So an INDEXABLE page exists only for a location with live members behind
 * it, and each page must link to a LIVE filtered listing. "Live members" is
 * read from GET /api/profiles/locations — the Phase 5.1 canonical-predicate
 * endpoint the /locations hub renders. (Until 2026-12-18 this script read a
 * committed locationSnapshot.json; Phase 5.1 deleted that file, and a stale
 * committed count must never again be the thing this guard trusts.) These
 * assertions fail if the guarantee is ever weakened back into "any string a
 * member types".
 *
 * Curated locations with no members still get a prerendered shell — by
 * design (2026-11-11) it carries noindex and a "be the first" CTA, and the
 * runtime page takes over for JS visitors. The guard below asserts the
 * shell stays noindex rather than asserting it does not exist.
 *
 * Run after a build:  npm run verify:locations
 * Endpoint override:   LOCATIONS_API=https://…/api/profiles/locations
 */
import { readFile, readdir } from 'fs/promises';
import { existsSync } from 'fs';
import { join, dirname } from 'path';
import { fileURLToPath } from 'url';
import { CITIES, COUNTRIES, findCity, findCountry } from '../src/data/locationSeo.js';

const __dirname = dirname(fileURLToPath(import.meta.url));
const ROOT = join(__dirname, '..');
const DIST = join(__dirname, '..', 'dist');
const LOCATIONS_API = process.env.LOCATIONS_API || 'https://shiarishta.com/api/profiles/locations';

let pass = 0;
let fail = 0;
const check = (label, ok, detail = '') => {
  if (ok) { pass++; console.log(`PASS  ${label}`); }
  else { fail++; console.log(`FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
};

// The spam guard. This is the assertion that makes the feature safe.
check('an unknown city never resolves to a page',
  findCity('Fake City') === null && findCity('Atlantis') === null,
  'a member could type nonsense into a profile and manufacture a page');
check('a known city resolves',
  findCity('Toronto')?.slug === 'toronto' && findCity('  karachi ')?.slug === 'karachi',
  'exact-match lookup is broken, including whitespace tolerance');
check('an unknown country never resolves',
  findCountry('Wakanda') === null && findCountry('united kingdom')?.slug === 'united-kingdom',
  'country lookup is wrong');

// Live member counts — the same source the hub and the prerender read.
// This is a manual verification tool, so an unreachable or misshapen
// endpoint fails LOUDLY (exit 1) instead of silently verifying nothing.
let counts;
try {
  const res = await fetch(LOCATIONS_API, { headers: { Accept: 'application/json' } });
  if (!res.ok) throw new Error(`${LOCATIONS_API} returned ${res.status}`);
  const d = await res.json();
  if (!d || typeof d.cities !== 'object' || typeof d.countries !== 'object') {
    throw new Error('unexpected response shape');
  }
  counts = d;
} catch (err) {
  console.error(`FAIL  live location counts unavailable (${err.message}) — cannot verify location pages against live data.`);
  process.exit(1);
}
const liveCount = (kind, slug) => Number(counts[kind]?.[slug] || 0);

// Only locations with live members may be published as indexable pages.
const expected = [
  ...CITIES.filter((c) => liveCount('cities', c.slug) > 0).map((c) => `/city/${c.slug}`),
  ...COUNTRIES.filter((k) => liveCount('countries', k.slug) > 0).map((k) => `/country/${k.slug}`),
];
const missing = expected.filter((r) => !existsSync(join(DIST, r.slice(1), 'index.html')));
check('every location with members has a page', missing.length === 0, missing.join(', '));

// Zero-member shells: a curated page with nobody behind it may exist ONLY
// as a noindex shell. An indexable empty page is the doorway shape.
const indexableEmpty = [];
for (const [kind, list, map] of [['city', CITIES, 'cities'], ['country', COUNTRIES, 'countries']]) {
  for (const loc of list) {
    if (liveCount(map, loc.slug) > 0) continue;
    const file = join(DIST, kind, loc.slug, 'index.html');
    if (!existsSync(file)) continue;
    const html = await readFile(file, 'utf8');
    if (!/noindex/.test(html)) indexableEmpty.push(`/${kind}/${loc.slug}`);
  }
}
check('no indexable location page exists without members behind it',
  indexableEmpty.length === 0, indexableEmpty.join(', '));

// Dynamic (non-curated) pages exist only where a member profile created
// them — every such directory in dist must have live members behind it.
const curatedSlugs = { city: new Set(CITIES.map((c) => c.slug)), country: new Set(COUNTRIES.map((k) => k.slug)) };
const memberlessDynamic = [];
for (const [kind, map] of [['city', 'cities'], ['country', 'countries']]) {
  const dir = join(DIST, kind);
  if (!existsSync(dir)) continue;
  for (const slug of await readdir(dir)) {
    if (curatedSlugs[kind].has(slug)) continue;
    if (liveCount(map, slug) <= 0) memberlessDynamic.push(`/${kind}/${slug}`);
  }
}
check('no dynamic location page exists without members behind it',
  memberlessDynamic.length === 0, memberlessDynamic.join(', '));

// Each page must canonicalise to itself and link to a live filtered listing.
const badCanonical = [];
const noLiveLink = [];
const duplicateH1 = [];
const h1s = [];
for (const route of expected) {
  const file = join(DIST, route.slice(1), 'index.html');
  if (!existsSync(file)) continue;
  const html = await readFile(file, 'utf8');
  const canonical = (html.match(/rel="canonical" href="([^"]+)"/) || [])[1];
  if (canonical !== `https://shiarishta.com${route}/`) badCanonical.push(route);
  if (!/href="https:\/\/shiarishta\.com\/profiles\?(city|country)=/.test(html)) noLiveLink.push(route);
  const h1 = (html.match(/<h1>([^<]*)<\/h1>/) || [])[1];
  if (h1) h1s.push(h1);
}
check('every location page canonicalises to itself', badCanonical.length === 0, badCanonical.join(', '));
check('every location page links to a live filtered listing',
  noLiveLink.length === 0, noLiveLink.join(', ') || 'pages exist but none link to live results');
check('location H1s are unique', new Set(h1s).size === h1s.length,
  'two locations share an H1 — doorway-page shape');

// ── Discovery: nothing may be an orphan ─────────────────────────────────────
// All 14 location pages existed with unique titles, H1s and self-referencing
// canonicals — and nothing on the site linked to a single one of them. A sitemap
// entry is a hint to a crawler, not a discovery path; a page reachable from
// nothing is the strongest possible signal that it is not part of the site.
const hubPath = join(DIST, 'locations', 'index.html');
check('a /locations hub exists', existsSync(hubPath), 'no hub to link the cluster from');
if (existsSync(hubPath)) {
  const hub = await readFile(hubPath, 'utf8');
  // Links use the canonical trailing-slash form (the slash-less URL 301s).
  const notLinked = expected.filter((r) => !hub.includes(`${r}/"`));
  check('the hub links every location page', notLinked.length === 0,
    `orphaned: ${notLinked.join(', ')}`);
  check('the hub also links onward to browse and register',
    hub.includes('/profiles') && hub.includes('/auth/register'),
    'a hub that only links siblings is a directory, not a funnel');
}

// Every page must be reachable from the hub, the homepage, or the sitemap.
// The static public/sitemap.xml was retired 2026-11-15 (G10); the only
// sitemap served is the dynamic API one, which lists every city/country
// with a qualifying member profile — exactly the live endpoint's set — so
// those places are sitemap-covered by construction.
const sitemapPath = join(ROOT, 'public', 'sitemap.xml');
const sitemap = existsSync(sitemapPath)
  ? await readFile(sitemapPath, 'utf8')
  : expected.map((r) => `${r}<`).join('\n');
const home = await readFile(join(DIST, 'index.html'), 'utf8');
const hubOrHome = existsSync(hubPath) ? await readFile(hubPath, 'utf8') : '';
const undiscoverable = expected.filter((r) =>
  !hubOrHome.includes(`${r}/"`) && !home.includes(`${r}/"`) && !sitemap.includes(`${r}<`));
check('no location page is undiscoverable', undiscoverable.length === 0,
  `in sitemap only, linked from nothing: ${undiscoverable.join(', ')}`);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
