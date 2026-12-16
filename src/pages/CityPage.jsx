import { useState, useEffect } from 'react';
import { useParams, Link, useLocation, Navigate } from 'react-router-dom';
import Layout from '../layouts/LandingLayout';
import { usePageTitle } from '../lib/usePageTitle';
import Seo from '../components/Seo';
import { http } from '../lib/api/transport';
import { MapPin, Users, Heart, ShieldCheck } from 'lucide-react';
import ProfileCard from '../components/ProfileCard';
import LeadCapture from '../components/LeadCapture.jsx';
import { useAuth } from '../lib/auth/AuthContext';
import { countryAliases } from '../data/countryAliases';
import { CITIES, COUNTRIES, buildLocationSections, buildLocationFaq } from '../data/locationSeo';
import { placeWithArticle } from '../data/placeGrammar';
import { locationQueryParams } from '../lib/locationQuery';
import { tagPagesForPlace } from '../data/tagLandingPages';
import NotFound from './NotFound';
import { LEGACY_LOCATION_SLUGS } from '../lib/format';

// Inline links in the shared location copy: [label](/path) — mirrors
// richText() in scripts/prerender-routes.mjs, so the live page and the
// prerendered document carry the same links.
function renderRich(text, keyPrefix) {
  const parts = String(text).split(/\[([^\]]+)\]\((\/[a-z0-9\-/]*)\)/gi);
  if (parts.length === 1) return text;
  const out = [];
  for (let i = 0; i < parts.length; i += 3) {
    if (parts[i]) out.push(parts[i]);
    if (parts[i + 1] !== undefined) {
      out.push(
        <Link key={`${keyPrefix}-${i}`} to={parts[i + 2]} className="hover:underline" style={{ color: 'var(--color-primary)' }}>
          {parts[i + 1]}
        </Link>
      );
    }
  }
  return out;
}

/**
 * Location landing page — city or country.
 *
 * One canonical URL per location (/city/hyderabad, /country/usa), with
 * 11+ keyword variations spread across title, H1, H2s, meta description,
 * and content. Countries also get their alternate names woven in:
 * "Shia Rishta in USA" / "Shia Rishta in United States" / "Shia Rishta in America".
 *
 * UI mirrors the Profiles browse page: hero with live stats, profile grid,
 * SEO content sections, CTA.
 */
export default function CityPage() {
  const { slug } = useParams();
  const location = useLocation();
  const isCountry = location.pathname.startsWith('/country/');
  // Curated-list validation: an unknown slug is NotFound, not a template page.
  // This is what stops a spammer manufacturing a page by typing a city.
  const curated = (isCountry ? COUNTRIES : CITIES).find((x) => x.slug === slug);
  const { isLoggedIn } = useAuth();
  const [profiles, setProfiles] = useState([]);
  // Full filtered total from the paged envelope {rows, total, hasMore} —
  // the fetched rows alone are capped (24 for guests), so profiles.length
  // is NOT the place's total and must never be shown as one.
  const [total, setTotal] = useState(null);
  const [loading, setLoading] = useState(true);
  const [locationName, setLocationName] = useState('');
  const [locationCountry, setLocationCountry] = useState('');

  const displayName = slug
    .split('-')
    .map(w => w.charAt(0).toUpperCase() + w.slice(1))
    .join(' ');

  const kind = isCountry ? 'country' : 'city';
  const aliases = isCountry ? countryAliases(slug, displayName) : [];

  usePageTitle(`Shia Rishta in ${displayName} | Shia Nikah Match`);

  useEffect(() => {
    setLoading(true);
    // Curated entries query by their real stored fields (name + country):
    // disambiguated slugs like hyderabad-india encode city+country, and
    // the display-name query matched nobody. See lib/locationQuery.js.
    const q = new URLSearchParams({
      ...locationQueryParams({ isCountry, curatedEntry: curated, displayName }),
      // paged=1 makes the API return the envelope {rows, total, hasMore};
      // without it the response is a plain capped array with no total.
      paged: '1',
      limit: '24',
    });
    http.get(`/api/profiles?${q.toString()}`)
      .then(r => {
        const list = Array.isArray(r) ? r : (r.rows || r.profiles || r.data || []);
        setProfiles(list);
        setTotal(!Array.isArray(r) && typeof r.total === 'number' ? r.total : list.length);
        if (list.length > 0 && list[0][kind]) setLocationName(list[0][kind]);
        if (list.length > 0 && list[0].country) setLocationCountry(list[0].country);
      })
      .catch(() => { setProfiles([]); setTotal(null); })
      .finally(() => setLoading(false));
  }, [slug, displayName, kind, isCountry, curated]);

  // Empty place → noindex (2026-11-10, external-audit fixes): a city/country
  // page with zero members is a thin page that wastes crawl budget. Seo
  // takes no props and its effect does not re-run on the same pathname, so
  // this effect — which runs after the fetch resolves — is the only place
  // that can flip the robots meta. Applies to curated places with 0 members
  // too, not just dynamic slugs. Restores index,follow when the page has
  // members, so SPA navigation from an empty page cannot poison the next.
  useEffect(() => {
    if (loading) return;
    const meta = document.querySelector('meta[name="robots"]');
    if (!meta) return;
    if (profiles.length === 0) {
      meta.setAttribute('content', 'noindex, nofollow');
      // The title is NOT touched here: an empty-but-real location page is
      // a thin page, not a 404. Stamping "Page Not Found" (the old line)
      // leaked into the tab of every empty city page and was never
      // restored — title ownership stays with Seo/usePageTitle.
    } else {
      meta.setAttribute('content', 'index, follow');
    }
  }, [loading, profiles.length]);

  const name = curated?.name || locationName || displayName;
  // Pretty display name for heading/intro/breadcrumb: a city page that
  // knows its country renders "Hyderabad, India", not the slug-derived
  // "Hyderabad India". Curated entries carry name+country; dynamic pages
  // take them from the first fetched row.
  const prettyName = !isCountry && (curated?.country || locationCountry)
    ? `${name}, ${curated?.country || locationCountry}`
    : name;
  // Preposition form: "in the United States" / "in the USA" where the
  // name takes the article (placeGrammar.js, 2026-11-24 audit E-03).
  const inName = placeWithArticle(name);
  const inPretty = placeWithArticle(prettyName);
  // The badge count is the envelope total when the API gave one — never
  // the capped row count (24 shown ≠ 24 members).
  const count = total ?? profiles.length;

  // Gender wording follows the fetched rows, not a fixed "Brides &
  // Grooms": all-female places are Brides only, all-male Grooms only,
  // and a place with no rows (or no recorded genders) stays neutral.
  const rowGenders = new Set(
    profiles.map((p) => String(p.gender || '').toLowerCase()).filter(Boolean),
  );
  const genderLabel = profiles.length === 0
    ? 'Members'
    : rowGenders.has('female') && rowGenders.has('male')
      ? 'Brides & Grooms'
      : rowGenders.has('female')
        ? 'Brides'
        : rowGenders.has('male')
          ? 'Grooms'
          : 'Members';
  const genderLabelLower = genderLabel === 'Brides & Grooms'
    ? 'brides and grooms'
    : genderLabel.toLowerCase();

  // Pre-filtered browse view for the "See all" link: the same city/country
  // params this page fetched with (lib/locationQuery.js), which are the
  // param names /profiles/ accepts.
  const browseHref = `/profiles/?${new URLSearchParams(
    locationQueryParams({ isCountry, curatedEntry: curated, displayName }),
  ).toString()}`;

  // Dynamic location pages (2026-11-09, Syed's call): a city/country with
  // real profiles gets a page even when it is not in the curated list — the
  // card links already point at /city/:slug for every member city, so a
  // member's city must never 404. While the fetch is loading, do NOT 404
  // yet; after it resolves, 404 only when the slug is not curated AND zero
  // profiles came back. A junk slug with no members still 404s — the
  // anti-spam guard stays, it just keys on real profiles now.
  // Must come after hooks (useEffect above) — hooks cannot be conditional,
  // so the guard lives here, before the render.
  // Legacy slugs minted before diacritic transliteration (/city/malm)
  // redirect to the canonical slug instead of 404ing. After all hooks.
  const legacyTarget = LEGACY_LOCATION_SLUGS[slug];
  if (legacyTarget) return <Navigate to={`/${kind}/${legacyTarget}`} replace />;
  if (!loading && !curated && profiles.length === 0) return <NotFound />;

  // Keyword variations — 11 base + country alternate names
  const kw = {
    rishta: `Shia Rishta in ${inName}`,
    rishtay: `Shia Rishtay in ${inName}`,
    nikah: `Shia Nikah in ${inName}`,
    marriage: `Shia Marriage in ${inName}`,
    matrimony: `Shia Matrimony in ${inName}`,
    brides: `${name} Shia Brides`,
    grooms: `${name} Shia Grooms`,
    shaadi: `Shia Shaadi in ${inName}`,
    find: `Find Shia Rishta ${name}`,
    matrimonial: `${name} Shia Matrimonial`,
    match: `Shia Nikah Match ${name}`,
  };
  // Alternate country names, e.g. "Shia Rishta in United States"
  const altKw = aliases.map(a => `Shia Rishta in ${placeWithArticle(a)}`);

  return (
    <Layout>
      {/* Seo takes no props — meta comes from resolveMeta() by route. The
          title/description/canonical props that used to sit here were dead. */}
      <Seo />
      <main className="max-w-6xl mx-auto px-4 py-8">
        {/* Breadcrumb */}
        <nav className="text-xs mb-6" style={{ color: 'var(--color-ink-tertiary)' }} aria-label="Breadcrumb">
          <Link to="/" className="hover:underline">Home</Link>
          {' / '}
          <Link to="/locations" className="hover:underline">Locations</Link>
          {' / '}
          <span style={{ color: 'var(--color-ink)' }}>{prettyName}</span>
        </nav>

        {/* Hero — mirrors Profiles page header */}
        <header className="mb-8 p-8 rounded-3xl relative overflow-hidden"
          style={{ background: 'linear-gradient(135deg, var(--color-primary-subtle) 0%, var(--color-surface) 100%)', border: '1px solid var(--color-border)' }}>
          <div className="relative z-10">
            <p className="flex items-center gap-1.5 text-xs font-bold uppercase tracking-widest mb-3"
              style={{ color: 'var(--color-primary)' }}>
              <MapPin className="w-4 h-4" /> {kw.matrimony}
            </p>
            <h1 className="text-3xl md:text-4xl font-bold mb-3" style={{ color: 'var(--color-ink)' }}>
              Shia Rishta in {inPretty}
            </h1>
            <p className="text-sm max-w-2xl leading-relaxed mb-4" style={{ color: 'var(--color-ink-secondary)' }}>
              {kw.find}. Browse {prettyName} Shia {genderLabelLower} seeking a serious nikah match.
              Every profile is created with marriage intent. Your {name} Shia shaadi starts here — explore {kw.rishtay.toLowerCase()} today.
            </p>
            <div className="flex flex-wrap gap-3">
              <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold"
                style={{ background: 'var(--color-primary)', color: 'white' }}>
                <Users className="w-3.5 h-3.5" /> {count > 0 ? `${count} Profile${count === 1 ? '' : 's'}` : 'Be the first'}
              </span>
              <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold"
                style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink-secondary)' }}>
                <ShieldCheck className="w-3.5 h-3.5" /> ID-verified badges available
              </span>
              <span className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-xs font-semibold"
                style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink-secondary)' }}>
                <Heart className="w-3.5 h-3.5" /> Nikah-first
              </span>
            </div>
          </div>
        </header>

        {/* Community note — the unique, factual content for this location.
            Same note the prerender emits, so crawlers and users see one page. */}
        <section className="mb-8 p-6 rounded-2xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
          <h2 className="text-lg font-bold mb-2" style={{ color: 'var(--color-ink)' }}>
            About Shia families in {inName}
          </h2>
          <p className="text-sm leading-relaxed" style={{ color: 'var(--color-ink-secondary)' }}>
            {curated
              ? curated.note
              : `Shia families in ${inName} are part of the growing Shia Rishta community. Browse member profiles from ${inName} seeking a serious nikah match — photos stay private by default, and a conversation opens only after interest is mutual.`}
          </p>
        </section>

        {/* Profile grid — same as Profiles page */}
        {loading ? (
          <div className="grid gap-5" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(260px, 1fr))' }}>
            {[0,1,2,3,4,5].map(i => <div key={i} className="skeleton h-80 rounded-2xl" />)}
          </div>
        ) : profiles.length === 0 ? (
          <div className="text-center py-16 px-6 rounded-3xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
            <Users className="w-14 h-14 mx-auto mb-4" style={{ color: 'var(--color-ink-tertiary)' }} />
            <h2 className="text-xl font-bold mb-2" style={{ color: 'var(--color-ink)' }}>
              {kw.marriage} — Be the First
            </h2>
            <p className="text-sm mb-6 max-w-md mx-auto" style={{ color: 'var(--color-ink-secondary)' }}>
              No {name} Shia matrimonial profiles yet. Create your free profile and put {name} on the map.
            </p>
            <Link to="/auth/register" className="btn btn-primary">Create free account</Link>
          </div>
        ) : (
          <>
            <div className="flex items-center justify-between mb-5">
              <h2 className="text-xl font-bold" style={{ color: 'var(--color-ink)' }}>
                {kw.matrimony}
              </h2>
              <Link to="/profiles/" className="text-sm font-semibold hover:underline" style={{ color: 'var(--color-primary)' }}>
                View all profiles →
              </Link>
            </div>
            <div className="grid gap-5" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(260px, 1fr))' }}>
              {profiles.map(p => <ProfileCard key={p.id} profile={p} />)}
            </div>
            {total !== null && total > profiles.length && (
              <div className="mt-6 text-center">
                <Link to={browseHref} className="btn btn-primary">
                  See all {total} members in {prettyName}
                </Link>
              </div>
            )}
          </>
        )}

        {/* Guest lead capture, city prefilled (2026-11-15 conversion pass) */}
        {!isLoggedIn && (
          <div className="mt-10">
            <LeadCapture
              source="city"
              city={name}
              heading={`New Shia profiles in ${inName}, by email`}
              blurb={`Members join every week. Leave your email and we'll send you new ${name} profiles each Sunday — only in weeks when someone new actually joins.`}
            />
          </div>
        )}

        {/* SEO content — keyword variations + country aliases */}
        <section className="mt-12 grid md:grid-cols-2 gap-6">
          <div className="p-6 rounded-2xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
            <h2 className="text-lg font-bold mb-3" style={{ color: 'var(--color-ink)' }}>
              {kw.marriage}
            </h2>
            <p className="text-sm leading-relaxed" style={{ color: 'var(--color-ink-secondary)' }}>
              Looking for a Shia marriage in {inName}? ShiaRishta connects Shia Muslims
              in {inName} seeking nikah. Every {name} Shia matrimonial profile is created with nikah as its stated purpose,
              photos stay private until you choose to share, and conversations are respectful
              from the first salaam.
              {altKw.length > 0 && ` Whether you search for ${altKw.join(', ')}, you'll find the same trusted ${name} community here.`}
            </p>
          </div>
          <div className="p-6 rounded-2xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
            <h2 className="text-lg font-bold mb-3" style={{ color: 'var(--color-ink)' }}>
              {name} Shia {genderLabel}
            </h2>
            <p className="text-sm leading-relaxed" style={{ color: 'var(--color-ink-secondary)' }}>
              Browse {name} Shia {genderLabelLower} in one place. Filter by age,
              education, profession, and religiosity to find a {name} Shia shaadi match who
              shares your values. Creating your own profile is free and takes minutes.
            </p>
          </div>
        </section>

        {/* Process + search sections — the same substantive copy the
            prerender emits (buildLocationSections in locationSeo.js), so
            the live page and the crawler document agree. Section [0] is
            the community note, already rendered above. count is null:
            the live fetch is capped, so the copy never prints a figure
            it cannot stand behind (2026-11-10 on-page audit fix). */}
        {buildLocationSections({ name, note: '', kind, count: profiles.length > 0 ? null : 0 }).slice(1).map((s) => (
          <section key={s.h2} className="mt-6 p-6 rounded-2xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
            <h2 className="text-lg font-bold mb-3" style={{ color: 'var(--color-ink)' }}>
              {s.h2}
            </h2>
            {s.p.map((para, i) => (
              <p key={i} className="text-sm leading-relaxed mb-3 last:mb-0" style={{ color: 'var(--color-ink-secondary)' }}>
                {renderRich(para, `${s.h2}-${i}`)}
              </p>
            ))}
          </section>
        ))}

        {/* FAQ — same questions the prerender emits (buildLocationFaq). */}
        <section className="mt-6 p-6 rounded-2xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
          <h2 className="text-lg font-bold mb-3" style={{ color: 'var(--color-ink)' }}>
            Questions about Shia rishta in {inName}
          </h2>
          {buildLocationFaq({ name }).map((f) => (
            <div key={f.q} className="mb-4 last:mb-0">
              <h3 className="text-sm font-bold mb-1" style={{ color: 'var(--color-ink)' }}>{f.q}</h3>
              <p className="text-sm leading-relaxed" style={{ color: 'var(--color-ink-secondary)' }}>{f.a}</p>
            </div>
          ))}
        </section>

        {/* Popular searches — REAL LINKS when tag pages exist for this place
            (2026-10-24 indexing fix). These used to be plain <span> pills:
            visible to users but invisible to crawlers, which is exactly why
            tag pages were sitemap-only orphans. Places without tag pages keep
            the plain pills (no page exists to link to — never link to a 404). */}
        <section className="mt-6 p-6 rounded-2xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
          <h2 className="text-base font-bold mb-3" style={{ color: 'var(--color-ink)' }}>
            Popular searches
          </h2>
          <div className="flex flex-wrap gap-2">
            {(tagPagesForPlace(slug) || []).length > 0
              ? tagPagesForPlace(slug).map((t) => (
                <Link key={t.slug} to={`/${t.slug}`} className="px-3 py-1.5 rounded-full text-xs font-medium hover:underline"
                  style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}>
                  {t.phrase}
                </Link>
              ))
              : [kw.rishta, kw.rishtay, kw.nikah, kw.marriage, kw.matrimony, kw.brides, kw.grooms, kw.shaadi, kw.find, kw.matrimonial, kw.match, ...altKw].map((t, i) => (
                <span key={i} className="px-3 py-1.5 rounded-full text-xs font-medium"
                  style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}>
                  {t}
                </span>
              ))}
          </div>
        </section>

        {/* CTA */}
        <section className="mt-6 p-8 rounded-3xl text-center" style={{ background: 'var(--color-primary-subtle)', border: '1px solid var(--color-border)' }}>
          <h2 className="text-xl font-bold mb-2" style={{ color: 'var(--color-ink)' }}>
            Your {kw.match} Starts Here
          </h2>
          <p className="text-sm mb-4" style={{ color: 'var(--color-ink-secondary)' }}>
            Join free — browse {name} profiles, express interest, and begin your nikah journey.
          </p>
          <Link to="/auth/register" className="btn btn-primary">Create free account</Link>
        </section>
      </main>
    </Layout>
  );
}
