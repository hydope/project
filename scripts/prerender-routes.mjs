/**
 * Build-time per-route prerendering.
 *
 * ── Why this exists ─────────────────────────────────────────────────────────
 * This is a client-rendered SPA behind an Apache fallback, so EVERY route used
 * to serve one identical index.html. A static shell was later added for
 * crawlers that never execute JavaScript, but it carried the HOMEPAGE's H1,
 * title and copy — so /privacy was served a document that confidently claimed
 * to be the homepage. That is worse than serving nothing: a crawler learns the
 * wrong thing, and a privacy page with an unrelated H1 reads as duplicate
 * content.
 *
 * The fix must be per-route and must happen at build time, because the crawler
 * that needs it will never run the JavaScript that would otherwise fill it in.
 *
 * ── The subtle failure this guards against ──────────────────────────────────
 * Apache's fallback is `RewriteCond %{REQUEST_FILENAME} !-d`, so /privacy
 * reaches the fallback ONLY because no such directory exists. Once this script
 * creates dist/privacy/, the request resolves to a real directory and Apache
 * serves its index.html. That is the goal — but it means the directory must
 * contain a usable document or the route breaks, and it means no trailing-slash
 * redirect is added for free. Both are asserted by the tests, not assumed.
 *
 * Run after `vite build`. Copying the built homepage's <head> (rather than
 * hand-writing tags) guarantees the hashed asset graph, modulepreload hints and
 * font links stay identical to what Vite actually emitted.
 */
import { readFile, writeFile, mkdir, readdir } from 'fs/promises';
import { existsSync } from 'fs';
import { join, dirname } from 'path';
import { fileURLToPath } from 'url';
import { ROUTE_SEO, SHARED_NAV, SITE_URL } from '../src/data/routeSeo.js';
import { landingRouteSeo } from '../src/data/landingRouteSeo.js';
import { CITIES, COUNTRIES, locationRouteSeo, buildLocationSections, buildLocationFaq, locationMetaDesc, locationCountryTitle } from '../src/data/locationSeo.js';
import { placeWithArticle } from '../src/data/placeGrammar.js';
import { fileURLToPath as __f2u } from 'url';
import { LANDING_PAGE_META } from '../src/pages/landing/landingPageMeta.js';
import { tagLandingSeo, tagPagesForPlace, placeForTagSlug, TAG_PLACES } from '../src/data/tagLandingPages.js';

const __dirname = dirname(fileURLToPath(import.meta.url));
const ROOT = join(__dirname, '..');
const DIST = join(ROOT, 'dist');

/** Escape for HTML text and double-quoted attribute contexts. */
const esc = (s = '') =>
  String(s)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const attr = esc;

/**
 * Inline links in body copy: [label](/path) — the ONLY markup section copy
 * may carry (2026-11-10 internal-linking fix: the audit found zero links
 * between the money pages in any body copy). Everything else is escaped as
 * before. Only site-internal paths are honoured — anything else renders as
 * plain text, so copy can never smuggle in an external or script URL.
 * LandingPage.jsx renderRich() mirrors this for the runtime page. FAQ
 * answers deliberately do NOT pass through here: the FAQPage JSON-LD is
 * generated from the same strings, and schema text must stay plain.
 */
function richText(text) {
  const parts = String(text).split(/\[([^\]]+)\]\((\/[a-z0-9\-/]*)\)/gi);
  // split with two capture groups: [text, label, href, text, label, href, …]
  let out = '';
  for (let i = 0; i < parts.length; i += 3) {
    out += esc(parts[i]);
    if (parts[i + 1] !== undefined) {
      const href = parts[i + 2].endsWith('/') ? parts[i + 2] : `${parts[i + 2]}/`;
      out += `<a href="${SITE_URL}${href}">${esc(parts[i + 1])}</a>`;
    }
  }
  return out;
}

// Landing pages merged into the core routes. Before this they served the homepage
// document, canonical tag included, which told Google to index each of them AS the
// homepage - so none of the 14 could rank for their own keywords.
// Location pages: ALL curated locations in locationSeo.js (~143 cities + ~37
// countries), each with a unique community note. Member counts are LIVE:
// ALL_LOCATIONS is built below from GET /api/profiles/locations — the same
// endpoint the /locations hub renders (Phase 5.1 retired the committed
// locationSnapshot.json; a build must never bake a stale file's numbers
// into served pages). Locations with no members yet get count 0 and a
// "be the first" CTA. Curated list, not member free-text — a spammer
// cannot manufacture a page by typing a city.

// Dynamic location pages (2026-11-09, Syed's call): cities/countries with
// real profiles that are NOT in the curated list get a page too, prerendered
// like curated ones. CI has no database access, so the source is the PUBLIC
// /api/profiles endpoint, fetched live at build time — a new city is
// prerendered on the very next deploy. A fetch failure must NOT fail the
// build: dynamic pages fall back to client-rendered (still indexable at
// runtime) and the next deploy retries.
const DYNAMIC_API = process.env.DYNAMIC_LOCATIONS_API || 'https://shiarishta.com/api/profiles';

const SLUG_CHAR_MAP = { 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', 'ø': 'o', 'đ': 'd', 'ł': 'l', 'þ': 'th', 'ð': 'd' };
const slugifyLocation = (s) =>
  String(s).toLowerCase()
    .replace(/[ßæœøđłþð]/g, (ch) => SLUG_CHAR_MAP[ch])
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
const displayNameFromSlug = (slug) =>
  slug.split('-').map((w) => w.charAt(0).toUpperCase() + w.slice(1)).join(' ');

// Country spelling groups (2026-11-11): the same groups the API's
// resolveLocationFilterValues() merges (and src/data/countryAliases.js
// lists as variations). First entry is the group's canonical key — used
// only to bucket counts consistently, never as a URL.
const COUNTRY_SLUG_GROUPS = [
  ['united-kingdom', 'uk', 'great-britain', 'britain', 'england'],
  ['usa', 'united-states', 'united-states-of-america', 'america', 'us'],
  ['uae', 'united-arab-emirates', 'emirates'],
  ['saudi-arabia', 'saudi', 'ksa', 'kingdom-of-saudi-arabia'],
  ['south-korea', 'korea', 'republic-of-korea'],
  ['netherlands', 'holland'],
  ['new-zealand', 'nz'],
  ['ivory-coast', 'cote-d-ivoire'],
];
const canonicalCountrySlug = (slug) => {
  for (const g of COUNTRY_SLUG_GROUPS) if (g.includes(slug)) return g[0];
  return slug;
};

// Generic community note for a location with no curated note. The runtime
// CityPage renders this exact sentence for non-curated places, so the
// prerendered document and the live page agree.
const dynamicLocationNote = (name) =>
  `Shia families in ${name} are part of the growing Shia Rishta community. Browse member profiles from ${name} seeking a serious nikah match — photos stay private by default, and a conversation opens only after interest is mutual.`;

function dynamicLocationRouteSeo(dynamic) {
  const out = {};
  for (const c of dynamic.cities) {
    const note = dynamicLocationNote(c.name);
    out[`/city/${c.slug}`] = {
      title: `Shia Matrimony in ${c.name} | Shia Rishta & Matchmaking`,
      desc: locationMetaDesc(c.name, note),
      h1: `Shia matrimony in ${c.name}`,
      lede: `Shia Rishta profiles in ${c.name}${c.country ? `, ${c.country}` : ''}. Every profile is created with marriage intent, photos stay private by default, and a conversation opens only after interest is mutual.`,
      // Same expanded sections as curated pages (2026-11-10 audit fix).
      // count is null: the page exists because profiles exist, but this
      // pass does not total them, so the copy stays neutral rather than
      // printing a figure it cannot stand behind.
      sections: buildLocationSections({ name: c.name, note, kind: 'city', count: null }),
      faq: buildLocationFaq({ name: c.name }),
      liveFilter: `/profiles?city=${encodeURIComponent(c.name)}`,
    };
  }
  for (const k of dynamic.countries) {
    const note = dynamicLocationNote(k.name);
    out[`/country/${k.slug}`] = {
      title: locationCountryTitle(k.name),
      desc: locationMetaDesc(k.name, note),
      h1: `Shia matrimony in ${placeWithArticle(k.name)}`,
      lede: `Shia matrimonial profiles across ${placeWithArticle(k.name)}, filterable by city, sect, marja and practice. Free to browse, and no account is needed to view public profiles.`,
      sections: buildLocationSections({ name: k.name, note, kind: 'country', count: null }),
      faq: buildLocationFaq({ name: k.name }),
      liveFilter: `/profiles?country=${encodeURIComponent(k.name)}`,
    };
  }
  return out;
}

async function fetchDynamicLocations() {
  const curatedCitySlugs = new Set(CITIES.map((c) => c.slug));
  const curatedCountrySlugs = new Set(COUNTRIES.map((c) => c.slug));
  const cities = new Map(); // slug -> { slug, name, countryVotes: Map }
  const countries = new Map(); // slug -> { slug, name }
  // Live profile counts for EVERY location slug (curated included) — the
  // noindex decision for zero-profile pages is made from these, never
  // from the stale committed snapshot, when the fetch succeeds.
  const liveCounts = { cities: new Map(), countries: new Map() };
  // Every page of the sweep carries a unique srbuild token (2026-12-07):
  // the API's guest cache keys on the full query string, so without it a
  // sweep can mix cached pages from different moments and silently drop
  // the newest profiles — 13 freshly seeded cities counted as zero and
  // their pages shipped noindex. expectedTotal cross-checks the sweep
  // against the API's own envelope count.
  const sweepBust = Date.now();
  let rowsFetched = 0;
  let expectedTotal = null;
  try {
    let offset = 0;
    const limit = 100;
    for (;;) {
      const ctrl = new AbortController();
      const timer = setTimeout(() => ctrl.abort(), 20000);
      let res;
      try {
        res = await fetch(`${DYNAMIC_API}?paged=1&limit=${limit}&offset=${offset}&srbuild=${sweepBust}`, {
          headers: { Accept: 'application/json' },
          signal: ctrl.signal,
        });
      } finally {
        clearTimeout(timer);
      }
      if (!res.ok) throw new Error(`${DYNAMIC_API} returned ${res.status}`);
      const data = await res.json();
      if (expectedTotal === null && data && typeof data.total === 'number') expectedTotal = data.total;
      const rows = Array.isArray(data) ? data : (data.rows || []);
      rowsFetched += rows.length;
      for (const p of rows) {
        const cityCountSlug = slugifyLocation(String(p.city || '').trim());
        if (cityCountSlug) {
          liveCounts.cities.set(cityCountSlug, (liveCounts.cities.get(cityCountSlug) || 0) + 1);
        }
        const countryCountSlug = canonicalCountrySlug(slugifyLocation(String(p.country || '').trim()));
        if (countryCountSlug) {
          liveCounts.countries.set(countryCountSlug, (liveCounts.countries.get(countryCountSlug) || 0) + 1);
        }
        const city = String(p.city || '').trim();
        if (city) {
          const slug = slugifyLocation(city);
          const name = displayNameFromSlug(slug);
          // No round-trip check: the API matches ?city= on the slug
          // (resolveLocationFilterValues), so the page's query for `name`
          // finds the city however it was spelled ("D.i.khan" → slug
          // d-i-khan → page queries "D I Khan" → same slug → match).
          if (slug && !curatedCitySlugs.has(slug)) {
            const entry = cities.get(slug) || { slug, name, countryVotes: new Map() };
            const country = String(p.country || '').trim();
            if (country) entry.countryVotes.set(country, (entry.countryVotes.get(country) || 0) + 1);
            cities.set(slug, entry);
          }
        }
        const country = String(p.country || '').trim();
        if (country) {
          const slug = slugifyLocation(country);
          const name = displayNameFromSlug(slug);
          // Same as cities above: the API matches ?country= on the slug.
          if (slug && !curatedCountrySlugs.has(slug)) {
            countries.set(slug, { slug, name });
          }
        }
      }
      const hasMore = !Array.isArray(data) && data.hasMore;
      if (!hasMore || rows.length === 0) break;
      offset += rows.length;
    }
    if (expectedTotal !== null && rowsFetched < expectedTotal) {
      console.warn(`dynamic locations: roster sweep fetched ${rowsFetched}/${expectedTotal} profiles — location counts may understate new cities this build.`);
    }
  } catch (err) {
    console.warn(`dynamic locations: live API fetch failed (${err.message}) — prerendering curated locations only.`);
    return { cities: [], countries: [], liveCounts: { cities: new Map(), countries: new Map() }, live: false };
  }
  const cityList = [...cities.values()].map((c) => {
    let country = '';
    let best = 0;
    for (const [name, votes] of c.countryVotes) {
      if (votes > best) { best = votes; country = name; }
    }
    return { slug: c.slug, name: c.name, country };
  });
  const out = { cities: cityList, countries: [...countries.values()], liveCounts, live: true };
  console.log(`dynamic locations: ${out.cities.length} cities, ${out.countries.length} countries with member profiles (not in the curated list)`);
  return out;
}

const DYNAMIC_LOCATIONS = await fetchDynamicLocations();

// Curated location counts, LIVE (2026-12-18): GET /api/profiles/locations —
// the Phase 5.1 canonical-predicate endpoint the /locations hub renders —
// fetched at build time so the prerendered shell and the runtime page read
// the same numbers from the same source. The committed locationSnapshot.json
// this used to read was deleted by Phase 5.1; a stale file must never come
// back as a build input. Fallback chain, all live data: the roster sweep's
// counts (same public API, bucketed over the whole browsable roster) when
// the endpoint is unreachable or misshapen, then zeros when the API is down
// entirely — in which case zero-count pages ship noindex (below) and the
// runtime page corrects the numbers on load. A failed fetch must NOT fail
// the build, exactly like the dynamic sweep above.
async function fetchLocationCounts() {
  try {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 20000);
    try {
      const res = await fetch(`${DYNAMIC_API}/locations`, {
        headers: { Accept: 'application/json' },
        signal: ctrl.signal,
      });
      if (!res.ok) throw new Error(`${DYNAMIC_API}/locations returned ${res.status}`);
      const d = await res.json();
      if (!d || typeof d.cities !== 'object' || typeof d.countries !== 'object') {
        throw new Error('locations endpoint returned an unexpected shape');
      }
      return { cities: d.cities, countries: d.countries, source: 'endpoint' };
    } finally {
      clearTimeout(timer);
    }
  } catch (err) {
    console.warn(`location counts: live endpoint fetch failed (${err.message}) — falling back to the roster sweep counts.`);
    if (DYNAMIC_LOCATIONS.live) {
      return {
        cities: Object.fromEntries(DYNAMIC_LOCATIONS.liveCounts.cities),
        countries: Object.fromEntries(DYNAMIC_LOCATIONS.liveCounts.countries),
        source: 'roster-sweep',
      };
    }
    return { cities: {}, countries: {}, source: 'none' };
  }
}
const LOCATION_COUNTS = await fetchLocationCounts();
console.log(
  `location counts: source=${LOCATION_COUNTS.source}, ` +
  `${Object.keys(LOCATION_COUNTS.cities).length} cities / ${Object.keys(LOCATION_COUNTS.countries).length} countries with members`,
);
const ALL_LOCATIONS = {
  cities: CITIES.map((c) => ({ ...c, count: LOCATION_COUNTS.cities[c.slug] || 0 })),
  countries: COUNTRIES.map((c) => ({ ...c, count: LOCATION_COUNTS.countries[c.slug] || 0 })),
};

// Live community totals for the homepage hero (2026-11-11 sweep fix): the
// member count used to exist only in the React render, so the served HTML
// showed crawlers and first paint NO number at all. Same source the client
// uses (the public stats endpoint, `browsable` = the count a visitor
// actually sees in /profiles); the client keeps refreshing it live after
// boot. A failed fetch simply omits the line — never a stale figure.
async function fetchSiteStats() {
  try {
    const ctrl = new AbortController();
    const timer = setTimeout(() => ctrl.abort(), 20000);
    try {
      const res = await fetch(DYNAMIC_API.replace(/\/profiles\/?$/, '/profiles/stats'), {
        headers: { Accept: 'application/json' },
        signal: ctrl.signal,
      });
      if (!res.ok) return null;
      const d = await res.json();
      const browsable = Number(d.browsable ?? d.members ?? 0);
      if (!Number.isFinite(browsable) || browsable <= 0) return null;
      return {
        members: browsable,
        cities: Number(d.cities ?? 0),
        verified: Number(d.verified ?? 0),
        topCities: Array.isArray(d.topCities) ? d.topCities : [],
      };
    } finally {
      clearTimeout(timer);
    }
  } catch {
    return null;
  }
}
const SITE_STATS = await fetchSiteStats();

const ALL = {
  ...ROUTE_SEO,
  ...tagLandingSeo(DYNAMIC_LOCATIONS.liveCounts),
  ...landingRouteSeo(LANDING_PAGE_META),
  ...locationRouteSeo(ALL_LOCATIONS),
  ...dynamicLocationRouteSeo(DYNAMIC_LOCATIONS),
  '/locations': { title: 'Shia Matrimony by City & Country | Shia Rishta', desc: 'Find Shia matrimonial profiles by city or country. Browse verified Shia rishta in Karachi, London, Toronto, Dubai and more. Free to browse.', h1: 'Shia matrimony by location', lede: 'Find Shia matrimonial profiles by city or country. Every location listed is a real Shia community with its own page, and each page links to live, filtered results.', sections: [{ h2: 'Where are members?', p: ['This directory lists every city and country with a real Shia community. Pages with members show live profiles; pages without members yet describe the community and invite the first profile.', 'Where a location is not listed here, it has no curated community page yet — but any city or country with member profiles has its own page, linked from those members\' profiles.'] }], faq: [] },
};

// Zero-profile location pages carry noindex in the SERVED document
// (2026-11-11 sweep fix). The runtime CityPage already flips the robots
// meta after its fetch resolves, but a crawler that never runs JS read
// "index, follow" here — the audit's noindex never reached the raw HTML.
// Counts come from the SAME live roster fetch as the dynamic pages
// (bucketed over the whole browsable roster, curated slugs included);
// the curated counts above (live locations endpoint) are the fallback
// when that fetch failed, and dynamic routes have profiles by
// construction. Countries are counted
// through the alias groups, so "UK" profiles keep the united-kingdom
// page indexable exactly as the merged filter sees them.
for (const [route, meta] of Object.entries(ALL)) {
  const m = route.match(/^\/(city|country)\/([^/]+)$/);
  if (!m) continue;
  const kind = m[1] === 'city' ? 'cities' : 'countries';
  const slug = m[1] === 'country' ? canonicalCountrySlug(m[2]) : m[2];
  let count;
  if (DYNAMIC_LOCATIONS.live) {
    count = DYNAMIC_LOCATIONS.liveCounts[kind].get(slug) || 0;
  } else {
    const snap = (m[1] === 'city' ? ALL_LOCATIONS.cities : ALL_LOCATIONS.countries)
      .find((x) => (m[1] === 'country' ? canonicalCountrySlug(x.slug) : x.slug) === slug);
    count = snap?.count || 0;
  }
  if (count === 0) meta.noindex = true;
}

// Homepage hero count (same fix batch): the live browsable total, baked
// into the served hero; React refreshes it from the same endpoint.
if (ALL['/'] && SITE_STATS) {
  ALL['/'].memberCount = SITE_STATS.members;
  ALL['/'].memberCities = SITE_STATS.cities;
}

/**
 * BreadcrumbList for a route. Only real routes appear, and the homepage has
 * none (a breadcrumb pointing at itself is noise).
 */
function breadcrumbJsonLd(pathname) {
  if (pathname === '/') return null;
  const segs = pathname.split('/').filter(Boolean);
  return {
    '@context': 'https://schema.org',
    '@type': 'BreadcrumbList',
    itemListElement: [
      { '@type': 'ListItem', position: 1, name: 'Home', item: `${SITE_URL}/` },
      ...segs.map((s, i) => ({
        '@type': 'ListItem',
        position: i + 2,
        name: s.replace(/-/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase()),
        // The leaf item is this page itself — use its canonical (trailing
        // slash) form; intermediate segments keep the plain path form.
        item:
          i === segs.length - 1
            ? `${SITE_URL}/${segs.join('/')}/`
            : `${SITE_URL}/${segs.slice(0, i + 1).join('/')}`,
      })),
    ],
  };
}

/**
 * FAQPage for a route that declares `faq`.
 *
 * Only emitted when the route has a faq array, and those answers are the same
 * strings rendered as visible <h3>/<p> below, so the structured data always
 * matches on-page copy. Google requires that, and inventing questions nobody on
 * the page answers would be both useless and a policy risk.
 */
function faqJsonLd(route) {
  const meta = ALL[route];
  if (!meta?.faq?.length) return null;
  return {
    '@context': 'https://schema.org',
    '@type': 'FAQPage',
    mainEntity: meta.faq.map((f) => ({
      '@type': 'Question',
      name: f.q,
      acceptedAnswer: { '@type': 'Answer', text: f.a },
    })),
  };
}

/** Organization node, plus the same SearchAction sitelinks box Seo.jsx emits. */
function websiteNode() {
  return {
    '@context': 'https://schema.org',
    '@type': 'WebSite',
    '@id': `${SITE_URL}/#website`,
    url: `${SITE_URL}/`,
    name: 'Shia Rishta',
    alternateName: 'ShiaRishta',
    publisher: { '@id': `${SITE_URL}/#organization` },
    potentialAction: {
      '@type': 'SearchAction',
      target: {
        '@type': 'EntryPoint',
        urlTemplate: `${SITE_URL}/profiles?search={search_term_string}`,
      },
      'query-input': 'required name=search_term_string',
    },
  };
}

function organizationJsonLd() {
  return {
    '@context': 'https://schema.org',
    '@type': 'Organization',
    '@id': `${SITE_URL}/#organization`,
    name: 'Shia Rishta',
    url: `${SITE_URL}/`,
    logo: `${SITE_URL}/icon-512.png`,
    description:
      'A nikah-first Shia matrimony platform for serious families, with privacy-protected profiles and wali-supported introductions.',
    areaServed: 'Worldwide',
    knowsAbout: ['Shia Islam', 'Nikah', 'Islamic marriage', 'Wali', 'Matrimony'],
    // Entity links for search/AI disambiguation (2026-11-15, G7): the
    // verified official profiles only. Address-free by policy — the
    // contactPoint is the contact page URL, never a postal address.
    sameAs: [
      'https://www.linkedin.com/company/shiarishtaofficial/',
      'https://shiarishta.wordpress.com',
      'https://www.facebook.com/shiarishtaofficial',
      'https://www.instagram.com/shiarishta.official/',
      'https://www.youtube.com/@shiarishta',
    ],
    contactPoint: {
      '@type': 'ContactPoint',
      url: `${SITE_URL}/contact`,
      contactType: 'customer support',
    },
  };
}

/** The service the Organization provides (2026-11-15, G12). */
function serviceJsonLd() {
  return {
    '@context': 'https://schema.org',
    '@type': 'Service',
    '@id': `${SITE_URL}/#service`,
    name: 'Shia Rishta',
    serviceType: 'Shia matrimony / matchmaking',
    provider: { '@id': `${SITE_URL}/#organization` },
    url: `${SITE_URL}/`,
    description:
      'Nikah-first Shia matrimony and matchmaking: browse Shia brides and grooms, keep photos private, and involve family through wali and guardian workflows.',
    offers: {
      '@type': 'Offer',
      price: '0',
      priceCurrency: 'USD',
      url: `${SITE_URL}/`,
    },
  };
}

/**
 * The /locations hub body.
 *
 * Its entire job is to link every location page. Before it existed, all 14 were
 * orphans: present in the sitemap with unique metadata, and reachable from
 * nothing. A sitemap entry is a hint to a crawler, not a discovery path.
 */
function locationsHubHtml() {
  const parts = ['<article class="seo-section">', '<h2>Cities</h2>', '<ul>'];
  for (const c of ALL_LOCATIONS.cities) {
    parts.push(
      `<li><a href="${SITE_URL}/city/${c.slug}/">Shia matrimony in ${esc(c.name)}</a>` +
      ` — <a href="${SITE_URL}/profiles?city=${encodeURIComponent(c.name)}">browse profiles in ${esc(c.name)}</a></li>`
    );
  }
  parts.push('</ul>', '</article>');

  parts.push('<article class="seo-section">', '<h2>Countries</h2>', '<ul>');
  for (const k of ALL_LOCATIONS.countries) {
    parts.push(
      `<li><a href="${SITE_URL}/country/${k.slug}/">Shia matrimony in ${esc(placeWithArticle(k.name))}</a>` +
      ` — <a href="${SITE_URL}/profiles?country=${encodeURIComponent(k.name)}">browse profiles in ${esc(placeWithArticle(k.name))}</a></li>`
    );
  }
  parts.push('</ul>', '</article>');

  // Grouped by country, so the hub also answers "where are people?"
  parts.push('<article class="seo-section">', '<h2>Locations grouped by country</h2>');
  for (const k of ALL_LOCATIONS.countries) {
    const inCountry = ALL_LOCATIONS.cities.filter((x) => x.countrySlug === k.slug);
    if (!inCountry.length) continue;
    parts.push(`<h3><a href="${SITE_URL}/country/${k.slug}/">${esc(k.name)}</a></h3>`, '<ul>');
    for (const x of inCountry) {
      parts.push(`<li><a href="${SITE_URL}/city/${x.slug}/">${esc(x.name)}</a></li>`);
    }
    parts.push('</ul>');
  }
  parts.push('</article>');

  // Contextual links to the money pages. A hub that only links siblings is a
  // directory; one that also routes visitors onward is a funnel.
  parts.push(
    '<article class="seo-section">',
    '<h2>Before you search</h2>',
    '<p>Photos are private by default: a member can show photos to everyone, only to people they have mutual interest with, or only to matches. Contact details are never published, and a conversation opens only after interest is mutual from both sides. Browsing is free and needs no account.</p>',
    `<p>Looking for something specific? Try <a href="${SITE_URL}/syed-rishta/">Syed rishta</a>, <a href="${SITE_URL}/shia-nikah/">what nikah involves</a>, or the <a href="${SITE_URL}/profile-guide/">profile guide</a>.</p>`,
    // The five money pages (2026-11-10 internal-linking fix): the hub linked
    // 180+ location pages and none of the pages that explain the process.
    `<p>New to the process? Start with the guides: <a href="${SITE_URL}/shia-rishtay/">how Shia rishtay work</a>, <a href="${SITE_URL}/shia-marriage/">the Shia marriage journey</a>, <a href="${SITE_URL}/shia-nikah/">what a Shia nikah involves</a>, the <a href="${SITE_URL}/shia-nikah-guide/">complete Shia nikah guide</a>, and the <a href="${SITE_URL}/shiamatch-alternative/">free ShiaMatch alternative</a>.</p>`,
    '</article>'
  );

  return parts.join('\n');
}

/** The no-JS body: this route's own copy, never another route's. */
// Build the "Related searches" link block for a route, or null when the route
// has no tag relationship. Keeps every crawlable page one click from the tag
// web (see the 2026-10-24 indexing fix): tag pages were sitemap-only orphans.
function relatedSearchLinks(route) {
  // /locations hub → one primary tag page per place (the 'rishta' variant).
  // Sibling links on those tag pages reach the other 11 variants each.
  if (route === '/locations') {
    const items = [];
    for (const place of TAG_PLACES) {
      const pages = tagPagesForPlace(place.slug);
      if (pages?.length) {
        items.push(`<li><a href="${SITE_URL}/${pages[0].slug}/">${esc(pages[0].phrase)}</a></li>`);
      }
    }
    if (!items.length) return null;
    return `<h2>Popular Shia rishta searches</h2>\n<ul>\n${items.join('\n')}\n</ul>`;
  }

  // City / country page → all tag variants for that place (when it has any).
  const locMatch = route.match(/^\/(city|country)\/([^/]+)$/);
  if (locMatch) {
    const pages = tagPagesForPlace(locMatch[2]);
    if (!pages?.length) return null;
    const items = pages.map(p => `<li><a href="${SITE_URL}/${p.slug}/">${esc(p.phrase)}</a></li>`);
    return `<h2>Related searches</h2>\n<ul>\n${items.join('\n')}\n</ul>`;
  }

  // Tag page → sibling variants for the same place + parent location page.
  const tagSlug = route.replace(/^\//, '');
  const found = placeForTagSlug(tagSlug);
  if (found) {
    const { place } = found;
    const pages = tagPagesForPlace(place.slug) || [];
    const items = pages
      .filter(p => p.slug !== tagSlug)
      .map(p => `<li><a href="${SITE_URL}/${p.slug}/">${esc(p.phrase)}</a></li>`);
    const parentPath = place.type === 'city' ? `/city/${place.slug}/` : `/country/${place.slug}/`;
    items.push(`<li><a href="${SITE_URL}${parentPath}">Shia matrimony in ${esc(placeWithArticle(place.name))}</a></li>`);
    return `<h2>More searches in ${esc(placeWithArticle(place.name))}</h2>\n<ul>\n${items.join('\n')}\n</ul>`;
  }

  return null;
}

function renderBody(meta, route) {
  const parts = [];

  // Landmarks first. A crawler — and an AI assistant asked to summarise or cite
  // this page — needs to know which part is the navigation, which is the
  // content, and which is boilerplate. Without <main> the whole document reads
  // as an undifferentiated blob, and "the article" is genuinely ambiguous.
  parts.push('<header><nav aria-label="Main"><ul>');
  for (const item of SHARED_NAV) {
    // Static HTML should link to the URL that serves 200, not the one that
    // 301s to it: prerendered routes get their trailing-slash form here.
    // (The SPA's own nav keeps the plain paths — client-side routing never
    // hits the redirect.)
    const href =
      item.href !== '/' && ALL[item.href] ? `${item.href}/` : item.href;
    parts.push(`<li><a href="${attr(href)}">${esc(item.label)}</a></li>`);
  }
  parts.push('</ul></nav></header>');

  parts.push('<main id="main-content">');

  // The hero lives in the shell, not only in React.
  //
  // LCP is recorded when the largest contentful element paints. With the shell
  // carrying only text, the app's hero became the LCP element — and it cannot
  // paint until 102KB of critical JS has downloaded, parsed and executed. That
  // is what put LCP at ~4.3s on a throttled connection.
  //
  // Putting the same hero image and headline into the shell makes the LCP
  // candidate paint at first paint (~1.9s) instead. The image is preloaded in
  // index.html with fetchpriority=high, and width/height are declared so the
  // box is reserved and nothing reflows when the real hero arrives.
  //
  // It also cuts CLS, because the prerendered first screen and the app's first
  // screen now occupy roughly the same space. The badges are omitted here on
  // purpose: they are decorative, and reproducing them would re-introduce the
  // entrance animation that was itself an LCP contributor.
  const heroCount = meta.memberCount
    ? `<p class="seo-hero-count"><strong>${meta.memberCount} ${meta.memberCount === 1 ? 'member' : 'members'}</strong>${meta.memberCities ? ` across ${meta.memberCities} ${meta.memberCities === 1 ? 'city' : 'cities'}` : ''}</p>`
    : '';
  parts.push(
    '<section class="seo-hero">',
    '<div class="seo-hero-copy">',
    `<h1>${esc(meta.h1)}</h1>`,
    `<p>${esc(meta.lede)}</p>`,
    heroCount,
    '<p class="seo-cta">',
    `<a class="seo-btn" href="${SITE_URL}/profiles">Browse profiles</a>`,
    `<a class="seo-btn-ghost" href="${SITE_URL}/auth/register">Create free account</a>`,
    '</p>',
    '</div>',
    '<img class="seo-hero-img" src="/hero-nikah.webp" alt="Nikah celebration" ' +
      'width="1200" height="800" decoding="async" fetchpriority="high" />',
    '</section>',
  );

  if (meta.price) {
    parts.push(
      '<p class="seo-price">Free to join. There is no payment system today and no paid tier ' +
        'is required to browse, express interest, message a match, or use the guardian tools.</p>',
    );
  }

  for (const section of meta.sections || []) {
    // Each section is an <article>: a crawler (and an assistant asked "what does
    // this page say about photo privacy?") can then point at a specific section
    // instead of quoting the whole document. It also gives the page real
    // structure rather than one undifferentiated run of headings and <p>.
    parts.push('<article class="seo-section">');
    parts.push(`<h2>${esc(section.h2)}</h2>`);
    // `p` may be a string or an array of paragraphs. It only ever accepted a
    // string, so every second and third paragraph written in routeSeo.js was
    // silently dropped at prerender — the copy existed but never reached the
    // page, which is why measured word count sat near 527 no matter how much was
    // written.
    const paras = Array.isArray(section.p)
      ? section.p
      : section.p
        ? [section.p]
        : [];
    for (const para of paras) parts.push(`<p>${richText(para)}</p>`);
    for (const step of section.steps || []) {
      parts.push(`<h3>${esc(step.h3)}</h3>`);
      const stepParas = Array.isArray(step.p) ? step.p : [step.p];
      for (const para of stepParas) parts.push(`<p>${richText(para)}</p>`);
    }
    parts.push('</article>');
  }

  // The FAQ block is rendered from meta.faq, the SAME array the FAQPage schema
  // is generated from. Writing the questions twice meant the structured data
  // could describe text that was no longer on the page, which is exactly what
  // Google penalises.
  if (meta.faq?.length) {
    parts.push('<h2>Frequently Asked Questions</h2>');
    for (const f of meta.faq) {
      parts.push(`<article class="seo-faq-item">`);
      parts.push(`<h3>${esc(f.q)}</h3>`);
      parts.push(`<p>${esc(f.a)}</p>`);
      parts.push('</article>');
    }
  }

  // "Keep exploring" — the related-pages block the runtime LandingPage
  // renders for the same pages (2026-11-10 internal-linking fix). Until now
  // the prerendered document had no equivalent, so a crawler saw no links
  // between the money pages in the static document at all.
  if (meta.related?.length) {
    parts.push('<article class="seo-section">', '<h2>Keep exploring</h2>', '<ul>');
    for (const r of meta.related) {
      const href = r.to.endsWith('/') ? r.to : `${r.to}/`;
      parts.push(`<li><a href="${SITE_URL}${href}">${esc(r.label)}</a></li>`);
    }
    parts.push('</ul>', '</article>');
  }

  // Location pages must lead to LIVE results, not a static dead end. A page
  // saying "browse Shia profiles in Toronto" and then showing one hardcoded
  // paragraph is exactly the thin-page pattern these pages exist to avoid.
  // The /locations hub links every location page, so none of them is an orphan.
  if (route === '/locations') {
    parts.push(locationsHubHtml());
  }
  if (meta.liveFilter) {
    parts.push(
      '<p class="seo-cta"><a class="seo-btn" href="' + SITE_URL + meta.liveFilter + '">' +
        'View profiles filtered to this location</a></p>'
    );
  }

  // ── Related-search links (2026-10-24, indexing fix) ──────────────────────
  // Tag pages were sitemap-only orphans: zero internal links pointed at them,
  // so Google crawled them slowly or not at all. Every crawlable page now
  // links into the tag web, and tag pages link back out — no more dead ends.
  // City/country pages link to all 12 tag variants for their place (when the
  // place has tag pages); tag pages link to their 11 siblings + parent
  // location page; the /locations hub links to one primary tag page per
  // place, from which the sibling links reach the rest.
  const relatedLinks = relatedSearchLinks(route);
  if (relatedLinks) {
    parts.push(relatedLinks);
  }

  parts.push('</main>');

  parts.push(
    '<h2>Contact</h2>' +
      '<p>Questions, privacy requests or takedown requests go through our ' +
      '<a href="/contact">contact form</a>, which reaches the operations team directly.</p>',
  );
  parts.push(
    '<footer><p>' +
      '<a href="/privacy/">Privacy policy</a> &middot; ' +
      '<a href="/terms/">Terms of use</a> &middot; ' +
      '<a href="/safety/">Safety</a> &middot; ' +
      '<a href="/contact/">Contact</a> &middot; ' +
      // Money pages: until 2026-10-20 no prerendered page linked to either,
      // so both were sitemap-only orphans. The footer puts them one click
      // from every crawlable page on the site.
      '<a href="/biodata-maker/">Free biodata maker</a> &middot; ' +
      '<a href="/shiamatch-alternative/">ShiaMatch alternative</a>' +
      '</p><p><a href="https://fazier.com" rel="noopener">' +
      // Self-hosted badge (2026-11-10): the SVG lives in public/fazier-badge.svg
      // so prerendered pages make no third-party request. The link to fazier.com
      // stays — a link is not a loaded resource.
      '<img src="/fazier-badge.svg" ' +
      'alt="Featured on Fazier" width="120" height="36" loading="lazy"></a>' +
      '</p></footer>',
  );

  return parts.join('\n');
}

/**
 * Build one route's document by rewriting the built homepage's head, so the
 * asset graph (hashed filenames, modulepreload hints, font links) is guaranteed
 * identical to what Vite produced. Hand-writing the tags would silently drift
 * the first time Vite changed its output.
 */
async function buildRouteHtml(route, meta, baseHtml) {
  // Prerendered routes are directories on disk (dist/<route>/index.html), so
  // the server 301s the slash-less URL to the trailing-slash one and only the
  // slash URL returns 200. The canonical must name the URL that actually
  // serves: a canonical pointing at a redirect is a conflicting signal (the
  // sitemap audit of 2026-10-20 found 494 of 619 submitted URLs redirecting
  // for exactly this reason). Seo.jsx canonicalFor() mirrors this rule.
  const canonical = `${SITE_URL}${route === '/' ? '/' : `${route}/`}`;
  const nodes = [
    organizationJsonLd(),
    websiteNode(),
    serviceJsonLd(),
    breadcrumbJsonLd(route),
    faqJsonLd(route),
  ].filter(Boolean);

  let html = baseHtml;

  // Each replacement is anchored on the exact homepage tag so a title that also
  // appears inside a description cannot be rewritten by accident.
  html = html.replace(/<title>[^<]*<\/title>/, `<title>${esc(meta.title)}</title>`);
  html = html.replace(
    /<meta name="description" content="[^"]*"\s*\/?>/,
    `<meta name="description" content="${attr(meta.desc)}" />`,
  );
  html = html.replace(
    /<link rel="canonical" href="[^"]*"\s*\/?>/,
    `<link rel="canonical" href="${attr(canonical)}" />`,
  );
  // Robots directive. Seo.jsx sets this at runtime on every navigation, but a
  // crawler that does not execute JS saw NO directive at all, which an audit
  // correctly reported as "robots meta not specified". Static is the only
  // version most crawlers ever read, so it must be in the served document.
  // Zero-profile location pages are marked noindex above (meta.noindex) —
  // the same value CityPage's runtime effect applies after its fetch.
  if (!/<meta name="robots"/.test(html)) {
    const robots = meta.noindex
      ? 'noindex, nofollow'
      : 'index, follow, max-image-preview:large, max-snippet:-1';
    html = html.replace(
      /(<link rel="canonical"[^>]*\/?>)/,
      `$1\n    <meta name="robots" content="${robots}" />`,
    );
  }

  html = html.replace(
    /<meta property="og:title" content="[^"]*"\s*\/?>/,
    `<meta property="og:title" content="${attr(meta.title)}" />`,
  );
  html = html.replace(
    /<meta property="og:description" content="[^"]*"\s*\/?>/,
    `<meta property="og:description" content="${attr(meta.desc)}" />`,
  );
  html = html.replace(
    /<meta property="og:url" content="[^"]*"\s*\/?>/,
    `<meta property="og:url" content="${attr(canonical)}" />`,
  );
  html = html.replace(
    /<meta name="twitter:title" content="[^"]*"\s*\/?>/,
    `<meta name="twitter:title" content="${attr(meta.title)}" />`,
  );
  html = html.replace(
    /<meta name="twitter:description" content="[^"]*"\s*\/?>/,
    `<meta name="twitter:description" content="${attr(meta.desc)}" />`,
  );

  // Replace the homepage graph so this route advertises itself, not the root.
  html = html.replace(
    /<script type="application\/ld\+json">[\s\S]*?<\/script>/,
    `<script type="application/ld+json">${JSON.stringify(
      nodes.length === 1 ? nodes[0] : { '@graph': nodes },
    )}</script>`,
  );

  // Boot stats for the homepage (2026-11-29, Syed's live audit): the hero
  // float card and the featured line used to wait on the stats fetch and
  // flash "Members / and growing" meanwhile. The counts already fetched
  // above for the SEO copy ride along as window.__SR_STATS__; useStats
  // takes them as SWR fallbackData and revalidates live after boot, so
  // the first paint shows the real count and it cannot stay stale.
  if (route === '/' && SITE_STATS) {
    const boot = JSON.stringify({
      browsable: SITE_STATS.members,
      members: SITE_STATS.members,
      cities: SITE_STATS.cities,
      verified: SITE_STATS.verified ?? 0,
      topCities: SITE_STATS.topCities ?? [],
    }).replace(/<\//g, '<\\/');
    html = html.replace('</head>', `    <script>window.__SR_STATS__=${boot}</script>\n  </head>`);
  }

  // Swap the body wholesale: the homepage's own shell is discarded, so the
  // served document contains ONLY this route's content. That is the whole point.
  //
  // Matched against the real `<body>` element, NOT the literal text `<div id="root">`
  // — the explanatory comment in index.html contains that exact string, and
  // matching the first occurrence rewrote the comment instead of the document.
  //
  // The module script is captured and re-emitted. It lives inside <body>, so a
  // naive whole-body replacement deletes it and the SPA never boots — a silent
  // total failure that would look like "the site just doesn't load".
  html = html.replace(
    /<body([^>]*)>([\s\S]*?)<\/body>/,
    (match, bodyAttrs, inner) => {
      const scripts = inner.match(/<script[\s\S]*?<\/script>/g) || [];
      const rendered = renderBody(meta, route);
      // What real users see before React mounts: ONLY the branded
      // full-viewport loader (2026-11-24, Syed's order).
      //
      // History: until 2026-11-22 first paint was this loader alone. On
      // 2026-11-22 the route's hero was lifted out of the crawler copy and
      // emitted a second time in a visible .seo-shell wrapper so the
      // headline painted at first paint, with the loader shrunk to a strip
      // beneath it. In practice the shell hero and the React hero are two
      // different trees, so the mount swap read on a phone as a FLASH —
      // shell, jump, app — and Syed ordered the earlier behaviour back:
      // "fix that flash to loading one like we had earlier."
      //
      // So the shell is crawler-only again: the full copy (hero included)
      // sits hidden in .seo-static FIRST inside #root — the exact opening
      // markup verify-prerender.mjs asserts — and the only visible element
      // is the full-viewport branded loader, identical to the one in
      // index.html for non-prerendered routes. One state, then the app:
      // loader → app, no intermediate swap. Crawlers read the same content
      // as before; the hero image preload in index.html now warms the
      // app's own hero instead of the shell's. React's createRoot clears
      // #root on mount, replacing all of it.
      const spinner = `<div style="width:36px;height:36px;margin:0 auto;border:3px solid #e8ddd0;border-top-color:#2f5d4d;border-radius:50%;animation:sr-spin 0.8s linear infinite;"></div><style>@keyframes sr-spin{to{transform:rotate(360deg);}}</style>`;
      const loaderInner = `<div style="text-align:center;"><div style="font-weight:700;font-size:1.75rem;letter-spacing:-0.02em;color:#1a2e25;margin-bottom:1rem;">Shia Rishta</div><div style="font-size:0.75rem;letter-spacing:0.18em;text-transform:uppercase;color:#6b7a72;margin-bottom:1.5rem;">Nikah Matchmaking</div>${spinner}</div>`;
      const loader = `<div id="app-loader" style="display:flex;align-items:center;justify-content:center;min-height:100vh;min-height:100svh;background:#fffaf4;font-family:Inter,system-ui,sans-serif;">${loaderInner}</div>`;
      return (
        `<body${bodyAttrs}>\n` +
        `    <div id="root"><div class="seo-static">\n${rendered}\n    </div>${loader}</div>\n` +
        `    ${scripts.join('\n    ')}\n` +
        `  </body>`
      );
    },
  );

  // Async-load the app bundle CSS (Syed's order, 2026-11-23, after he
  // recorded ~4s of blank white on a cold phone load). The bundle
  // stylesheet was the last render-blocking resource: the browser would
  // not paint ANYTHING — not even the inline-styled hero and loader —
  // until it arrived from the slow host. The hero's critical CSS is
  // inline in index.html, so with the bundle deferred via the same
  // preload + media="print" pattern the fonts already use, first paint
  // shows the branded hero immediately and the app styles swap in when
  // they land. main.jsx holds React's first render until this sheet
  // loads (id="sr-app-css", 1.5s fallback), so the app itself never
  // flashes unstyled. No-JS keeps a plain blocking link via <noscript>.
  const cssMatch = html.match(/<link rel="stylesheet" crossorigin href="(\/assets\/[^"]+\.css)">/);
  if (cssMatch) {
    const href = cssMatch[1];
    html = html.replace(
      cssMatch[0],
      `<link rel="preload" as="style" href="${href}">` +
        `<link id="sr-app-css" rel="stylesheet" href="${href}" media="print" onload="this.media='all'">` +
        `<noscript><link rel="stylesheet" href="${href}"></noscript>`,
    );
  }

  return html;
}

async function main() {
  const indexPath = join(DIST, 'index.html');
  if (!existsSync(indexPath)) {
    throw new Error('dist/index.html not found — run `vite build` before prerendering.');
  }
  const baseHtml = await readFile(indexPath, 'utf8');

  const routes = Object.keys(ALL);
  let written = 0;

  for (const route of routes) {
    const meta = ALL[route];
    if (!meta.h1) {
      throw new Error(
        `route ${route} has no h1 — a prerendered page without one is the exact defect being fixed.`,
      );
    }
    const html = await buildRouteHtml(route, meta, baseHtml);

    if (route === '/') {
      await writeFile(indexPath, html, 'utf8');
    } else {
      const dir = join(DIST, route.replace(/^\//, ''));
      await mkdir(dir, { recursive: true });
      await writeFile(join(dir, 'index.html'), html, 'utf8');
    }
    written++;
  }

  // Verify the swap actually happened rather than assuming the regex matched.
  // A silent regex miss here would ship the homepage's H1 on every route —
  // precisely the bug this script exists to remove.
  const verify = await readFile(join(DIST, 'privacy', 'index.html'), 'utf8');
  if (!verify.includes('<h1>Privacy Policy</h1>')) {
    throw new Error('prerender produced /privacy without its own H1 — the body swap failed.');
  }
  if (verify.includes('nikah-first Shia matrimony</h1>')) {
    throw new Error('/privacy still contains the homepage H1 — duplicate content bug.');
  }
  if (!verify.includes('rel="canonical" href="https://shiarishta.com/privacy/"')) {
    throw new Error('/privacy canonical was not rewritten.');
  }

  const dirs = (await readdir(DIST, { withFileTypes: true }))
    .filter((d) => d.isDirectory() && existsSync(join(DIST, d.name, 'index.html')))
    .map((d) => `/${d.name}`);

  console.log(`prerendered ${written} routes: ${routes.join(' ')}`);
  console.log(`directories now on disk: ${dirs.join(' ')}`);
}

main().catch((err) => {
  console.error(`prerender failed: ${err.message}`);
  process.exit(1);
});