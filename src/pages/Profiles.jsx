import { usePageTitle } from '../lib/usePageTitle';
import { useSearchParams, useNavigate, Link } from 'react-router-dom';
import Layout from '../layouts/LandingLayout';
import MemberLayout from '../layouts/MainLayout';
import ProfileCard from '../components/ProfileCard.jsx';
import CuratedMatchFeed from '../components/CuratedMatchFeed.jsx';
import LeadCapture from '../components/LeadCapture.jsx';
import LoginGate from '../components/LoginGate';
import { useAuth } from '../lib/auth/AuthContext';
import { api } from '../lib/api/client';
import { useAuthedImage } from '../lib/api/useAuthedImage';
import { useState, useEffect, useMemo, useCallback, useRef } from 'react';
import { logEvent } from '../lib/eventLog';
import { motion, AnimatePresence } from '../lib/motion';
import { cmToFeetInches, heightPartsToCm } from '../lib/height';
import { photoObjectPosition } from '../lib/format';
import HeightChooser from '../components/HeightChooser';
import { COUNTRIES, MARJA_OPTIONS } from '../lib/onboardingData';
import {
  Search, SlidersHorizontal, LayoutGrid, Heart, AlertCircle, Shield, Bookmark, Users, X, User
} from 'lucide-react';

const SECT_FILTERS = ['Any sect', 'Ithna Ashari (Twelver)', 'Ismaili', 'Bohra', 'Zaydi'];
const RELIGIOSITY_FILTERS = ['Any level', 'Very practicing', 'Practicing', 'Moderately practicing', 'Reconnecting'];
const EDUCATION_FILTERS = ['Any education', "Bachelor's degree", "Master's degree", 'Doctorate', 'Some college'];
// Modesty options are gender-neutral (2026-11-09): one union list — hijab
// and beard choices together — instead of swapping the list by the gender
// filter, which hid options and mislabeled the filter itself. Values must
// match the modesty options in onboardingData.js exactly.
const MODESTY_FILTERS = ['Any', 'Hijab — always observed', 'Hijab — working towards it', 'Modest dress, no hijab yet', 'Beard — always kept', 'Beard — sometimes kept', 'Clean shaven', 'Prefer not to say'];
const SORTS = [
  { value: 'match', label: 'Best match' },
  { value: 'newest', label: 'Newest members' },
  { value: 'age-asc', label: 'Age: low to high' },
  { value: 'age-desc', label: 'Age: high to low' }
];

const DEFAULT_FILTERS = {
  search: '', gender: '', minAge: '', maxAge: '', country: '', city: '',
  sect: 'Any sect', marja: 'Any marja', religiosity: 'Any level', education: 'Any education',
  syedStatus: 'Any', modesty: 'Any', photo: 'any', verifiedOnly: false, sort: 'match',
  // Height is picked with the chooser (2026-11-14) and derived to cm for
  // the server; citizenship is a multi-select of values actually present.
  // Profile depth (2026-11-10): hobbies + language are multi-selects of
  // values actually present; residency, marital and convert status are
  // single selects from the fixed onboarding lists.
  minHeightParts: { feet: '', inches: '' }, maxHeightParts: { feet: '', inches: '' }, citizenship: [], incomeRange: 'Any',
  hobbies: [], language: [], residencyStatus: 'Any', maritalStatus: 'Any', convertStatus: 'Any'
};

// Placeholder sentinels must be stripped before hitting the API, otherwise the
// server would filter for the literal string "Any sect" and return nothing.
const sentinels = new Set(['Any sect', 'Any marja', 'Any level', 'Any education', 'Any', 'any', '']);
const clean = (v) => (v === undefined || sentinels.has(String(v)) ? undefined : String(v));

// Filter params that can arrive in the URL (hero search / shared links).
// `view` is deliberately not one of them: it is display state, so clearing
// filters or switching view must never silently drop the other.
const URL_FILTER_KEYS = ['gender', 'country', 'city', 'sect', 'search', 'minAge', 'maxAge'];

// Initial filters from the URL (conversion batch, 2026-11-29): the hero
// search on the homepage and landing pages links here as
// /profiles/?gender=…&country=…&minAge=…&maxAge=…&sect=…&search=… so a
// guest lands on their search already run. Values are validated against
// the same lists the filter UI offers; anything unrecognised is dropped
// rather than sent to the API as a filter that matches nothing. Gender
// is normalised to the drawer's lowercase values — the hero sends
// Male/Female, and storing that verbatim left the "Looking for" select
// showing "Any" while the API filtered by gender.
function filtersFromSearchParams(searchParams) {
  // Fresh nested defaults every call: DEFAULT_FILTERS' arrays/objects must
  // never be shared into state, or a chip toggle could mutate the default.
  const init = {
    ...DEFAULT_FILTERS,
    minHeightParts: { feet: '', inches: '' }, maxHeightParts: { feet: '', inches: '' },
    citizenship: [], hobbies: [], language: [],
  };
  const g = (searchParams.get('gender') || '').toLowerCase();
  if (g === 'male' || g === 'female') init.gender = g;
  const c = searchParams.get('country');
  if (c && c.length <= 60) init.country = c;
  const ct = searchParams.get('city');
  if (ct && ct.length <= 60) init.city = ct;
  const s = searchParams.get('sect');
  if (s && SECT_FILTERS.includes(s)) init.sect = s;
  const q = searchParams.get('search');
  if (q && q.length <= 80) init.search = q;
  const ageParam = (v) => {
    const n = parseInt(v, 10);
    return Number.isFinite(n) && n >= 18 && n <= 99 ? String(n) : '';
  };
  const mn = ageParam(searchParams.get('minAge'));
  if (mn) init.minAge = mn;
  const mx = ageParam(searchParams.get('maxAge'));
  if (mx) init.maxAge = mx;
  if (init.minAge && init.maxAge && Number(init.minAge) > Number(init.maxAge)) {
    const t = init.minAge; init.minAge = init.maxAge; init.maxAge = t;
  }
  return init;
}

const FAVOURITES_KEY = 'sr.favourites.v1';

// Filter options arrive most-common-first; "Other" (and its variants)
// always pins last in the chip rows, however common it is.
const pinOtherLast = (list) => {
  const arr = Array.isArray(list) ? list : [];
  const isOther = (v) => /^other\b/i.test(String(v).trim());
  return [...arr.filter((v) => !isOther(v)), ...arr.filter(isOther)];
};

// ── Saved profiles ───────────────────────────────────────────────────────────
// A private, per-member list. Backed by the API so it survives a reload and a
// new device; localStorage is a read-through cache only, and is scoped to this
// user id so two accounts on one browser never see each other's list.
export function Favourites() {
  usePageTitle('Saved Profiles');
  const { isLoggedIn } = useAuth();
  const navigate = useNavigate();
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [loginOpen, setLoginOpen] = useState(false);

  const cacheKey = useMemo(() => {
    try {
      const raw = localStorage.getItem('sr.user');
      const u = raw ? JSON.parse(raw) : null;
      return u?.id ? `${FAVOURITES_KEY}.${u.id}` : null;
    } catch { return null; }
  }, [isLoggedIn]);

  const load = useCallback(async () => {
    if (!isLoggedIn) { setRows([]); setLoading(false); return; }
    setLoading(true); setError(null);
    // Paint the cached list immediately so the page is never blank, then let the
    // API confirm it. A cache that disagrees with the server is overwritten.
    if (cacheKey) {
      try {
        const cached = JSON.parse(localStorage.getItem(cacheKey) || '[]');
        if (Array.isArray(cached) && cached.length) setRows(cached);
      } catch { /* corrupt cache is not worth surfacing */ }
    }
    try {
      const data = await api.getFavourites();
      const list = Array.isArray(data) ? data : (data?.rows ?? []);
      setRows(list);
      if (cacheKey) localStorage.setItem(cacheKey, JSON.stringify(list.map(p => p.id)));
    } catch (e) {
      setError(e.message || 'Could not load your saved profiles.');
    } finally {
      setLoading(false);
    }
  }, [isLoggedIn, cacheKey]);

  useEffect(() => { load(); }, [load]);

  const remove = async (id) => {
    const snapshot = rows;
    // Optimistic, with a real rollback — a failed unfavourite must not silently
    // look like it worked.
    setRows(prev => prev.filter(p => p.id !== id));
    try {
      await api.removeFavourite(id);
      if (cacheKey) localStorage.setItem(cacheKey, JSON.stringify(snapshot.filter(p => p.id !== id).map(p => p.id)));
    } catch (e) {
      setRows(snapshot);
      setError(e.message || 'Could not remove that profile.');
    }
  };

  if (!isLoggedIn) {
    return (
      <Layout>
        <div className="max-w-2xl mx-auto px-4 py-20 text-center">
          <h1 className="text-2xl font-semibold mb-3">Saved profiles</h1>
          <p className="mb-6" style={{ color: 'var(--color-ink-secondary)' }}>
            Sign in to save profiles and find them again on any device.
          </p>
          <button className="btn btn-primary" onClick={() => setLoginOpen(true)}>Sign in to see favourites</button>
          {loginOpen && (
            <LoginGate
              reason="favourites"
              onClose={() => setLoginOpen(false)}
              onSuccess={() => { setLoginOpen(false); load(); }}
            />
          )}
        </div>
      </Layout>
    );
  }

  return (
    <MemberLayout>
      <div className="max-w-6xl mx-auto px-4 py-10">
        <div className="flex items-center justify-between mb-6 flex-wrap gap-3">
          <div>
            <h1 className="text-2xl font-semibold">Saved profiles</h1>
            <p className="text-sm" style={{ color: 'var(--color-ink-secondary)' }}>
              Private to you. Only you can see this list.
            </p>
          </div>
          {/* Empty state carries its own Browse CTA; showing both was a duplicate. */}
          {rows.length > 0 && (
            <button className="btn btn-secondary" onClick={() => navigate('/profiles/')}>Browse more profiles</button>
          )}
        </div>

        {error && (
          <p className="mb-4 text-sm" style={{ color: 'var(--color-danger, #b3261e)' }}>{error}</p>
        )}

        {loading && rows.length === 0 && <p style={{ color: 'var(--color-ink-tertiary)' }}>Loading your saved profiles…</p>}

        {!loading && rows.length === 0 && !error && (
          <div className="card p-10 text-center">
            <Bookmark className="w-8 h-8 mx-auto mb-3" style={{ color: 'var(--color-ink-tertiary)' }} />
            <p className="mb-4" style={{ color: 'var(--color-ink-secondary)' }}>
              You have not saved any profiles yet.
            </p>
            <button className="btn btn-primary" onClick={() => navigate('/profiles/')}>Browse profiles</button>
          </div>
        )}

        {rows.length > 0 && (
          <div className="grid gap-5" style={{ gridTemplateColumns: 'repeat(auto-fill, minmax(260px, 1fr))' }}>
            {rows.map(p => (
              <div key={p.id} className="relative">
                <ProfileCard profile={p} />
                <button
                  onClick={() => remove(p.id)}
                  className="btn btn-secondary"
                  aria-label={`Remove ${p.displayName} from saved profiles`}
                  style={{ position: 'absolute', top: 8, right: 8, zIndex: 2, minWidth: 32, minHeight: 32, padding: '0 10px', fontSize: 11 }}
                >
                  Remove
                </button>
              </div>
            ))}
          </div>
        )}
      </div>
    </MemberLayout>
  );
}

// Recently Active rail (2026-11-23, Syed's order): real members only —
// seeded and test accounts are excluded server-side by
// /api/profiles/recently-active. Deliberately shows NO activity timestamps:
// last-seen display stays off (2026-11-14 decision), the order alone is the
// signal. The parent mounts it only in the unfiltered default view, and it
// renders nothing until at least 4 members qualify.
function RecentlyActiveCard({ profile }) {
  const photoLocked = profile.photosLocked === true;
  const { url: photoUrl } = useAuthedImage(photoLocked ? null : profile.photo);
  const rawInitials = (profile.displayName || '?').trim().split(/\s+/).map(w => w[0]).slice(0, 2).join('').toUpperCase();
  // Non-Latin initials (Arabic/Urdu names) rendered as tofu in a Latin
  // serif — fall back to the neutral silhouette (Syed's audit, 2026-11-29).
  const initials = /[A-Za-z]/.test(rawInitials) ? rawInitials : null;
  return (
    <Link to={'/profiles/' + profile.id} className="flex flex-col items-center gap-2 shrink-0 w-24 text-center">
      <span
        className="relative block w-16 h-16 rounded-full overflow-hidden"
        style={{ background: 'linear-gradient(150deg, #1a5c40 0%, #0d1f16 55%, #0a0f1a 100%)', border: '1px solid rgba(212,175,105,0.35)' }}
      >
        {photoUrl ? (
          <img src={photoUrl} alt={profile.displayName} loading="lazy" decoding="async" className="w-full h-full object-cover" style={{ objectPosition: photoObjectPosition(profile) }} />
        ) : photoLocked && profile.photoBlur ? (
          /* Blurred real photo (2026-11-29): the server derivative at
             avatar size — silhouette and colours, no detail. */
          <img src={profile.photoBlur} alt="" aria-hidden="true" loading="lazy" decoding="async" className="w-full h-full object-cover" style={{ objectPosition: photoObjectPosition(profile), filter: 'blur(3px) saturate(1.05)', transform: 'scale(1.12)' }} />
        ) : (
          <span className="absolute inset-0 flex items-center justify-center text-lg font-bold" style={{ color: '#d4af69', fontFamily: 'var(--font-display)' }}>
            {initials || <User className="w-6 h-6" aria-hidden="true" />}
          </span>
        )}
      </span>
      <span className="w-full">
        <span className="block text-sm font-medium truncate" style={{ color: 'var(--color-ink)' }}>{profile.displayName}</span>
        <span className="block text-xs truncate" style={{ color: 'var(--color-ink-secondary)' }}>
          {[profile.age ? String(profile.age) : null, profile.city].filter(Boolean).join(' · ')}
        </span>
      </span>
    </Link>
  );
}

function RecentlyActiveRail() {
  const [rows, setRows] = useState([]);
  const [loading, setLoading] = useState(true);
  useEffect(() => {
    let cancelled = false;
    api.getRecentlyActive()
      .then(data => { if (!cancelled) setRows(Array.isArray(data) ? data : []); })
      .catch(() => { /* the rail is an extra — browse works without it */ })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, []);
  if (rows.length < 4) {
    // Geometry reservation (Phase 2, 2026-11-24, diagnosis F4): the rail
    // used to render nothing until its fetch landed, then pop in above
    // the results grid and push the whole page down by the rail's height
    // (~148px: heading + 64px avatars + two text lines). While loading,
    // hold that exact space with a skeleton of the same shape; if the
    // rail genuinely has too few members it collapses as before.
    if (!loading) return null;
    return (
      <section aria-hidden="true" className="mb-6">
        <div className="flex items-baseline gap-2 mb-3">
          <div className="skeleton" style={{ height: 24, width: 130 }} />
          <div className="skeleton" style={{ height: 16, width: 210 }} />
        </div>
        <div className="flex gap-4 overflow-hidden pb-2">
          {Array.from({ length: 8 }).map((_, i) => (
            <div key={i} className="flex flex-col items-center gap-2 shrink-0 w-24">
              <div className="skeleton rounded-full" style={{ width: 64, height: 64 }} />
              <div className="skeleton" style={{ height: 20, width: '80%' }} />
              <div className="skeleton" style={{ height: 16, width: '60%' }} />
            </div>
          ))}
        </div>
      </section>
    );
  }
  return (
    <section aria-label="Recently active members" className="mb-6">
      <div className="flex items-baseline gap-2 mb-3">
        <h2 className="text-base font-semibold" style={{ color: 'var(--color-ink)' }}>Recently active</h2>
        <span className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>Members, most recently active first</span>
      </div>
      <div className="flex gap-4 overflow-x-auto pb-2">
        {rows.map(p => <RecentlyActiveCard key={p.id} profile={p} />)}
      </div>
    </section>
  );
}

export function BrowseProfiles() {
  const { isLoggedIn } = useAuth();
  const [searchParams, setSearchParams] = useSearchParams();
  const [profiles, setProfiles] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  // Server-side pagination: the directory used to hard-cap at 100 rows, so
  // the oldest members were unreachable. serverHasMore comes from the API
  // envelope (?paged=1) and is authoritative — a short page is not the end.
  const [serverHasMore, setServerHasMore] = useState(false);
  // The filtered total across ALL pages (2026-11-09, P0 batch): the count
  // line must show this, not the number of rows loaded so far — "100 members
  // found" was the page size, not the roster.
  const [serverTotal, setServerTotal] = useState(null);
  const [loadingMore, setLoadingMore] = useState(false);
  const [filters, setFilters] = useState(() => filtersFromSearchParams(searchParams));
  // The gender the page was opened with (URL or nothing). The
  // auto-gender effect below must never override a search the visitor
  // explicitly arrived with.
  const initialGenderRef = useRef(filters.gender);
  const [filtersOpen, setFiltersOpen] = useState(false);
  // Filter options (2026-11-09): the citizenships/incomes actually present
  // in the live roster, from /api/profiles/filter-options. Loaded once;
  // a failed load leaves the selects empty rather than inventing options.
  const [filterOptions, setFilterOptions] = useState(null);
  useEffect(() => {
    let cancelled = false;
    api.getFilterOptions()
      .then(o => { if (!cancelled && o) setFilterOptions(o); })
      .catch(() => { /* filters work without the option lists */ });
    return () => { cancelled = true; };
  }, []);
  const minHeightParsed = heightPartsToCm(filters.minHeightParts);
  const maxHeightParsed = heightPartsToCm(filters.maxHeightParts);
  const [visibleCount, setVisibleCount] = useState(9);
  // True when the gender filter was set automatically from the member's own
  // seekingGender (not chosen by them). Shown as a transparent notice — never
  // filter silently.
  const [autoGender, setAutoGender] = useState(false);

  // Default the gender filter to the signed-in member's seekingGender, so a
  // woman looking for a husband sees men (not women) ranked as top matches.
  // Only applies when the member hasn't chosen a gender filter themselves.
  useEffect(() => {
    if (!isLoggedIn) return;
    if (initialGenderRef.current) return;
    let cancelled = false;
    api.getProfile('me')
      .then(me => {
        // Normalise like the URL path: the drawer/API speak male/female,
        // whatever case the profile payload carries.
        const seeking = String(me?.seekingGender || '').toLowerCase();
        if (cancelled || initialGenderRef.current) return;
        if (seeking !== 'male' && seeking !== 'female') return;
        setFilters(prev => (prev.gender ? prev : { ...prev, gender: seeking }));
        setAutoGender(true);
      })
      .catch(() => { /* browse works without it */ });
    return () => { cancelled = true; };
  }, [isLoggedIn]);

  const view = searchParams.get('view') === 'curated' ? 'curated' : 'grid';

  // Keep state and URL in agreement when the URL filter params change
  // underneath us (back/forward, a fresh hero-search link to this same
  // route). Drawer edits never write the URL, so they cannot trip this;
  // view switches preserve the params, so they cannot either. The
  // signature guard makes the mount run and param-preserving updates
  // no-ops instead of resetting filters the member just chose.
  const urlFilterSignature = URL_FILTER_KEYS.map(k => `${k}=${searchParams.get(k) ?? ''}`).join('&');
  const lastUrlFilterSignatureRef = useRef(urlFilterSignature);
  useEffect(() => {
    if (lastUrlFilterSignatureRef.current === urlFilterSignature) return;
    lastUrlFilterSignatureRef.current = urlFilterSignature;
    initialGenderRef.current = filtersFromSearchParams(searchParams).gender;
    setAutoGender(false);
    setFilters(filtersFromSearchParams(searchParams));
  }, [urlFilterSignature, searchParams]);

  // Switching view touches only the view param — the old version replaced
  // the whole query string, so the URL stopped describing the filters
  // still applied in state (and a reload silently lost the search).
  const setView = (v) => {
    const next = new URLSearchParams(searchParams);
    if (v === 'curated') next.set('view', 'curated');
    else next.delete('view');
    setSearchParams(next, { replace: true });
  };
  const setFilter = (key, value) => {
    // A manual gender choice replaces the auto-applied default — the
    // transparency notice must not linger after the member takes control,
    // and a late auto-gender fetch must not re-apply over the choice.
    if (key === 'gender') { setAutoGender(false); initialGenderRef.current = value || 'chosen'; }
    setFilters(prev => ({ ...prev, [key]: value }));
  };
  // Clear state AND the URL filter params together: clearing state alone
  // left ?gender=…&country=… in the address bar, so a reload or a shared
  // link resurrected filters the member had just removed. The view param
  // stays — clearing filters is not a request to leave the curated feed.
  const clearAllFilters = () => {
    setAutoGender(false);
    initialGenderRef.current = 'chosen';
    setFilters(filtersFromSearchParams(new URLSearchParams()));
    const next = new URLSearchParams(searchParams);
    URL_FILTER_KEYS.forEach(k => next.delete(k));
    // This URL change is ours, not an external navigation — mark it seen
    // so the sync effect above does not treat it as a fresh arrival
    // (which would re-arm the auto-gender default just cleared).
    lastUrlFilterSignatureRef.current = URL_FILTER_KEYS.map(k => `${k}=${next.get(k) ?? ''}`).join('&');
    setSearchParams(next, { replace: true });
  };

  const load = useCallback(() => {
    let cancelled = false;
    setLoading(true); setError(null);
    api.getProfiles({}).then(data => { if (!cancelled) { setProfiles(data); setLoading(false); } })
      .catch(() => { if (!cancelled) { setError("We couldn't load profiles right now. Check your connection and try again."); setLoading(false); } });
    return () => { cancelled = true; };
  }, []);

  // Re-fetch when a filter that the server owns changes. Previously every filter
  // was applied client-side against fields the API never returned, so six of the
  // seven silently produced an empty list.
  const serverFilterKey = useMemo(() => JSON.stringify({
    gender: clean(filters.gender),
    minAge: clean(filters.minAge),
    maxAge: clean(filters.maxAge),
    country: clean(filters.country),
    city: clean(filters.city),
    sect: clean(filters.sect),
    marja: clean(filters.marja),
    religiosity: clean(filters.religiosity),
    education: clean(filters.education),
    syedStatus: clean(filters.syedStatus),
    modesty: clean(filters.modesty),
    // The API param is `photoAccess`; the UI state key is `photo`.
    photoAccess: clean(filters.photo),
    verifiedOnly: filters.verifiedOnly,
    search: clean(filters.search),
    // Height is stored in cm; the inputs take feet/inches or cm and parse
    // here. An unparseable entry is ignored (never sent as 0 or garbage).
    minHeightCm: minHeightParsed ?? undefined,
    maxHeightCm: maxHeightParsed ?? undefined,
    citizenship: filters.citizenship?.length ? filters.citizenship.join(',') : undefined,
    incomeRange: clean(filters.incomeRange),
    // Profile depth (2026-11-10): hobbies + language multi-selects,
    // residency / marital / convert single selects.
    hobbies: filters.hobbies?.length ? filters.hobbies.join(',') : undefined,
    language: filters.language?.length ? filters.language.join(',') : undefined,
    residencyStatus: clean(filters.residencyStatus),
    maritalStatus: clean(filters.maritalStatus),
    convertStatus: clean(filters.convertStatus),
    // Match-score ranking (2026-11-10): 'match' asks the server to rank
    // the roster by compatibility for the signed-in viewer, so the best
    // matches are the ones that come back — not just the newest 100.
    // Any other sort is local-only and the server keeps its default order.
    sort: filters.sort === 'match' ? 'match' : undefined,
  }), [filters, minHeightParsed, maxHeightParsed]);

  useEffect(() => {
    let cancelled = false;
    setLoading(true); setError(null);
    // Pass the params as an OBJECT. getProfiles() builds the query string itself
    // via Object.entries(); handing it a pre-built '?marja=Sistani' string made
    // it iterate the characters, sending ?0=%3F&1=m&2=a... and filtering nothing.
    // Paged mode fetches page 1 as an envelope {rows, total, hasMore}.
    api.getProfiles({ ...JSON.parse(serverFilterKey), paged: 1, limit: 100, offset: 0 })
      .then(resp => { if (cancelled) return; const rows = resp?.rows ?? resp ?? []; setProfiles(Array.isArray(rows) ? rows : []); setServerHasMore(resp?.hasMore ?? false); setServerTotal(typeof resp?.total === 'number' ? resp.total : null); setLoading(false); })
      .catch(() => { if (!cancelled) { setError("We couldn't load profiles right now. Check your connection and try again."); setLoading(false); } });
    return () => { cancelled = true; };
  }, [serverFilterKey]);

  useEffect(() => { setVisibleCount(9); setServerHasMore(false); }, [filters]);

  const filtered = useMemo(() => {
    // Filtering is server-side now. Only the sort stays local, plus a guard that
    // never lets a private row reach the grid even if the server were to change.
    let list = profiles.filter(p => {
      // A signed-out visitor receives teasers, and the server marks every teaser
      // locked:true because the payload is withheld. Filtering on `locked` alone
      // therefore discarded the ENTIRE anonymous roster — the API returned the
      // profiles and the grid threw all of them away, so /profiles looked empty
      // to anyone not signed in. Only genuinely locked rows (members-only,
      // viewed by someone not entitled) are dropped; a teaser is a public
      // profile that is meant to be browsed.
      if (p.locked && !p.teaser) return false;
      if (p.visibility === 'private' && !p.isOwner) return false;
      return true;
    });

    switch (filters.sort) {
      case 'newest': list = [...list].reverse(); break;
      case 'age-asc': list = [...list].sort((a, b) => (a.age ?? 99) - (b.age ?? 99)); break;
      case 'age-desc': list = [...list].sort((a, b) => (b.age ?? 0) - (a.age ?? 0)); break;
      default: list = [...list].sort((a, b) => (b.matchScore ?? 0) - (a.matchScore ?? 0));
    }
    return list;
  }, [profiles, filters]);

  // Zero-result search instrumentation (2026-11-15, Batch B #5): when a
  // filter combination returns nobody, log it ONCE per combination so
  // the admin User Logs show which searches dead-end (kind 'search').
  // Only the filter KEYS are sent — never a typed search value.
  //
  // ORDER IS LOAD-BEARING: this effect reads `filtered`, so it must sit
  // AFTER the useMemo above. A dependency array is evaluated during
  // render, at the call site — when this block sat above the declaration
  // (as shipped 2026-11-16), every render of this page threw
  // "Cannot access 'filtered' before initialization" and /profiles
  // crashed for every visitor until the member who reported it had
  // already deleted his account. The eslint no-use-before-define gate
  // and the post-deploy smoke test now both guard this spot.
  const zeroLoggedRef = useRef(new Set());
  useEffect(() => {
    if (loading || error) return;
    if (filtered.length !== 0) return;
    const activeKeys = Object.entries(filters || {})
      .filter(([, v]) => v !== '' && v !== null && v !== undefined && v !== 'all')
      .map(([k]) => k).sort().join(',');
    if (!activeKeys) return; // an empty directory is not a failed search
    if (zeroLoggedRef.current.has(activeKeys)) return;
    zeroLoggedRef.current.add(activeKeys);
    logEvent('search', 'zero_results', { form: 'browse', message: `filters: ${activeKeys}`.slice(0, 300) });
  }, [loading, error, filtered.length, filters]);

  const visible = filtered.slice(0, visibleCount);
  // Reveal already-fetched rows first; when those run out, fetch the next
  // server page. The button disappears only when the server says hasMore.
  const hasMore = visibleCount < filtered.length || serverHasMore;
  const handleLoadMore = () => {
    if (visibleCount < filtered.length) { setVisibleCount(c => c + 9); return; }
    if (!serverHasMore || loadingMore) return;
    setLoadingMore(true);
    api.getProfiles({ ...JSON.parse(serverFilterKey), paged: 1, limit: 100, offset: profiles.length })
      .then(resp => {
        const rows = resp?.rows ?? [];
        const known = new Set(profiles.map(p => p.id));
        const fresh = rows.filter(p => !known.has(p.id));
        setProfiles(prev => [...prev, ...fresh]);
        setServerHasMore(resp?.hasMore ?? false);
        setVisibleCount(c => c + 9);
      })
      .catch(() => { /* keep the button so the member can retry */ })
      .finally(() => setLoadingMore(false));
  };
  const activeFilterEntries = Object.entries(filters).filter(([k, v]) => {
    if (k === 'sort') return v !== 'match';
    if (k === 'verifiedOnly') return v === true;
    // A multi-select counts when anything is chosen.
    if (Array.isArray(v)) return v.length > 0;
    // Height chooser parts count when they form a complete height.
    if (k === 'minHeightParts' || k === 'maxHeightParts') return heightPartsToCm(v) !== null;
    // An "Any …" value is a default, not a selection — the bare value is
    // what the syedStatus/modesty selects send (the others send 'Any sect',
    // 'Any marja', etc). Never count a default-valued filter as active:
    // a fresh load must show 0 active, not "1 active: Marja': Any marja".
    // The generic /^any\b/ test covers every current and future
    // Any-prefixed default, not just the ones listed in `sentinels`.
    if (typeof v === 'string') return !!v && !sentinels.has(String(v)) && !/^any\b/i.test(String(v));
    return false;
  });
  const activeFilterCount = activeFilterEntries.length;
  // Country options for the drawer: the live-roster list from
  // /api/profiles/filter-options when the API provides one, otherwise the
  // same canonical list the hero search sends in the URL. The active
  // value is always present as an option — a country that arrived via
  // URL (e.g. "United States" vs the list's "USA") must show selected,
  // not fall back to "Anywhere" while still filtering the results.
  const countryOptions = useMemo(() => {
    const fromApi = Array.isArray(filterOptions?.countries) ? filterOptions.countries.filter(Boolean) : [];
    const base = fromApi.length ? fromApi : COUNTRIES;
    return filters.country && !base.includes(filters.country) ? [filters.country, ...base] : base;
  }, [filterOptions, filters.country]);
  // The badge count alone never said WHICH filters were on — name them for
  // the tooltip and screen readers.
  const activeFilterNames = activeFilterEntries.map(([k, v]) => {
    const labels = { gender: 'Looking for', minAge: 'Min age', maxAge: 'Max age', country: 'Country', city: 'City', sect: 'Sect', marja: "Marja'", religiosity: 'Religiosity', education: 'Education', syedStatus: 'Syed status', modesty: 'Modesty', photo: 'Photo', verifiedOnly: 'Verified only', sort: 'Sort', search: 'Search', minHeightParts: 'Min height', maxHeightParts: 'Max height', citizenship: 'Citizenship', incomeRange: 'Income', hobbies: 'Hobbies', language: 'Language', residencyStatus: 'Residency', maritalStatus: 'Marital status', convertStatus: 'Muslim background' };
    return `${labels[k] || k}: ${v === true ? 'on' : Array.isArray(v) ? v.join(', ') : (k === 'minHeightParts' || k === 'maxHeightParts') ? (cmToFeetInches(heightPartsToCm(v)) || '') : v}`;
  }).join(', ');
  // The Recently Active rail belongs to the untouched default view. The one
  // exception is the auto-applied gender default, which the member never
  // chose (see the seekingGender effect above).
  const onlyAutoGender = autoGender && activeFilterEntries.length === 1 && activeFilterEntries[0][0] === 'gender';
  // A name/city search alone also keeps the rail (Syed's live audit,
  // 2026-11-29): typing in the search box used to make the rail vanish
  // mid-keystroke, which read as the page breaking. It stays, dimmed,
  // while the search runs.
  const onlySearch = activeFilterEntries.length === 1 && activeFilterEntries[0][0] === 'search';
  const showRecentlyActive = view === 'grid' && (activeFilterCount === 0 || onlyAutoGender || onlySearch);

  return (
    <Layout>
      <main className="max-w-6xl mx-auto px-4 sm:px-6 pt-8 sm:pt-10 pb-28">
        {/* Header */}
        <div className="mb-8">
          <h1 className="text-display-lg font-bold" style={{ color: 'var(--color-ink)' }}>
            Browse <span className="text-gradient">profiles</span>
          </h1>
          <p className="text-body mt-2 max-w-2xl">
            Intentional matchmaking for serious members. Take your time — every profile represents a real person seeking a meaningful connection.
          </p>
        </div>

        {/* View toggle + search */}
        <div className="flex flex-col sm:flex-row items-start sm:items-center gap-4 mb-6">
          <div className="flex items-center gap-2 p-1 rounded-lg" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
            <button
              onClick={() => setView('grid')}
              className={'flex items-center gap-2 px-3 py-1.5 rounded-md text-sm font-medium transition-all ' + (view === 'grid' ? 'shadow-sm' : '')}
              style={view === 'grid' ? { background: 'var(--color-elevated)', color: 'var(--color-ink)' } : { color: 'var(--color-ink-secondary)' }}
            >
              <LayoutGrid className="w-4 h-4" /> Grid
            </button>
            <button
              onClick={() => setView('curated')}
              className={'flex items-center gap-2 px-3 py-1.5 rounded-md text-sm font-medium transition-all ' + (view === 'curated' ? 'shadow-sm' : '')}
              style={view === 'curated' ? { background: 'var(--color-elevated)', color: 'var(--color-ink)' } : { color: 'var(--color-ink-secondary)' }}
            >
              <Heart className="w-4 h-4" /> Curated
            </button>
          </div>

          <div className="flex-1 w-full sm:w-auto">
            <div className="relative">
              <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4" style={{ color: 'var(--color-ink-faint)' }} />
              <input
                type="text"
                placeholder="Search by name, profession, city..."
                value={filters.search}
                onChange={e => setFilter('search', e.target.value)}
                className="input input-with-icon"
                style={{ background: 'var(--color-surface)', paddingRight: filters.search ? '2.25rem' : undefined }}
                aria-label="Search profiles"
              />
              {filters.search && (
                <button
                  type="button"
                  onClick={() => setFilter('search', '')}
                  className="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 rounded-full"
                  style={{ color: 'var(--color-ink-faint)' }}
                  aria-label="Clear search"
                >
                  <X className="w-4 h-4" />
                </button>
              )}
            </div>
          </div>

          <button
            onClick={() => setFiltersOpen(!filtersOpen)}
            className={'btn btn-secondary flex items-center gap-2 ' + (activeFilterCount > 0 ? 'btn-primary' : '')}
            title={activeFilterCount > 0 ? `Active filters — ${activeFilterNames}` : 'Open filters'}
            aria-label={activeFilterCount > 0 ? `Filters, ${activeFilterCount} active: ${activeFilterNames}` : 'Filters'}
          >
            <SlidersHorizontal className="w-4 h-4" />
            Filters
            {activeFilterCount > 0 && (
              <span className="w-5 h-5 rounded-full text-[10px] font-bold flex items-center justify-center" style={{ background: 'var(--color-primary)', color: '#fff' }}>
                {activeFilterCount}
              </span>
            )}
          </button>
        </div>

        {/* Transparency notice: the gender filter was pre-applied from the
            member's own seekingGender — never filter silently. One tap shows
            everyone. */}
        {autoGender && filters.gender && (
          <div className="mb-4 flex flex-wrap items-center gap-2 rounded-xl px-4 py-2.5 text-sm" style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-ink)' }}>
            <SlidersHorizontal className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-primary)' }} />
            <span>
              Showing {filters.gender === 'female' ? 'brides' : filters.gender === 'male' ? 'grooms' : 'profiles'} based on your profile preferences.
            </span>
            <button
              onClick={() => { setFilter('gender', ''); }}
              className="font-semibold underline underline-offset-2"
              style={{ color: 'var(--color-primary)' }}
            >
              Show everyone
            </button>
          </div>
        )}

        {/* Filter panel */}
        <AnimatePresence>
          {filtersOpen && (
            <motion.div
              initial={{ opacity: 0, height: 0 }}
              animate={{ opacity: 1, height: 'auto' }}
              exit={{ opacity: 0, height: 0 }}
              transition={{ duration: 0.15, ease: [0.16, 1, 0.3, 1] }}
              className="overflow-hidden mb-6"
            >
              <div className="card p-5 space-y-4">
                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Looking for</label>
                    <select value={filters.gender} onChange={e => setFilter('gender', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="">Any</option>
                      <option value="female">Female</option>
                      <option value="male">Male</option>
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Age range</label>
                    <div className="flex gap-2">
                      <input type="number" min="18" max="100" placeholder="Min" value={filters.minAge} onChange={e => setFilter('minAge', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }} aria-label="Minimum age" />
                      <input type="number" min="18" max="100" placeholder="Max" value={filters.maxAge} onChange={e => setFilter('maxAge', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }} aria-label="Maximum age" />
                    </div>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Country</label>
                    <select value={filters.country} onChange={e => setFilter('country', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="">Anywhere</option>
                      {countryOptions.map(c => <option key={c} value={c}>{c}</option>)}
                    </select>
                  </div>
                  <div>
                    {/* Phase 5.3c: CITY filter — members search by city
                        first in practice. Options are the live canonical
                        cities from filter-options (never a static list). */}
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>City</label>
                    <select value={filters.city} onChange={e => setFilter('city', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="">Any city</option>
                      {(filterOptions?.cities || []).map(c => <option key={c} value={c}>{c}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Sect</label>
                    <select value={filters.sect} onChange={e => setFilter('sect', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      {SECT_FILTERS.map(s => <option key={s} value={s}>{s}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Marja' (members who chose to show it)</label>
                    <select value={filters.marja} onChange={e => setFilter('marja', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="Any marja">Any marja</option>
                      {MARJA_OPTIONS.filter(m => m !== 'Prefer not to say').map(m => <option key={m} value={m}>{m}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Religiosity</label>
                    <select value={filters.religiosity} onChange={e => setFilter('religiosity', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      {RELIGIOSITY_FILTERS.map(s => <option key={s} value={s}>{s}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Education</label>
                    <select value={filters.education} onChange={e => setFilter('education', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      {EDUCATION_FILTERS.map(s => <option key={s} value={s}>{s}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Syed / Sadat</label>
                    <select value={filters.syedStatus} onChange={e => setFilter('syedStatus', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="Any">Any</option>
                      <option value="sadat-both">Syed / Sadat — both sides</option>
                      <option value="syed-paternal">Syed (paternal)</option>
                      <option value="non-syed">Non-Syed</option>
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Modesty</label>
                    <select value={filters.modesty} onChange={e => setFilter('modesty', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      {MODESTY_FILTERS.map(s => <option key={s} value={s}>{s}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Height range — from</label>
                    <HeightChooser compact parts={filters.minHeightParts} onChange={p => setFilter('minHeightParts', p)} ariaLabel="Minimum height" />
                    <label className="block mb-1.5 mt-3 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Height range — to</label>
                    <HeightChooser compact parts={filters.maxHeightParts} onChange={p => setFilter('maxHeightParts', p)} ariaLabel="Maximum height" />
                    {(minHeightParsed !== null || maxHeightParsed !== null) && (
                      <p className="text-xs mt-1" style={{ color: 'var(--color-ink-secondary)' }}>
                        {minHeightParsed !== null ? `From ${cmToFeetInches(minHeightParsed)}` : ''}
                        {minHeightParsed !== null && maxHeightParsed !== null ? ' · ' : ''}
                        {maxHeightParsed !== null ? `To ${cmToFeetInches(maxHeightParsed)}` : ''}
                      </p>
                    )}
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Citizenship</label>
                    {filterOptions?.citizenships?.length ? (
                      <div className="flex flex-wrap gap-1.5">
                        {pinOtherLast(filterOptions.citizenships).map(c => {
                          const on = filters.citizenship.includes(c);
                          return (
                            <button key={c} type="button" onClick={() => setFilter('citizenship', on ? filters.citizenship.filter(x => x !== c) : [...filters.citizenship, c])} className="filter-chip" aria-pressed={on}>
                              {c}
                            </button>
                          );
                        })}
                      </div>
                    ) : (
                      <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>No citizenships listed yet.</p>
                    )}
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Income range</label>
                    <select value={filters.incomeRange} onChange={e => setFilter('incomeRange', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="Any">Any</option>
                      {(filterOptions?.incomeRanges || []).map(r => <option key={r} value={r}>{r}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Hobbies</label>
                    {filterOptions?.hobbies?.length ? (
                      <div className="flex flex-wrap gap-1.5">
                        {pinOtherLast(filterOptions.hobbies).map(h => {
                          const on = filters.hobbies.includes(h);
                          return (
                            <button key={h} type="button" onClick={() => setFilter('hobbies', on ? filters.hobbies.filter(x => x !== h) : [...filters.hobbies, h])} className="filter-chip" aria-pressed={on}>
                              {h}
                            </button>
                          );
                        })}
                      </div>
                    ) : (
                      <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>No hobbies listed yet.</p>
                    )}
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Language</label>
                    {filterOptions?.languages?.length ? (
                      <div className="flex flex-wrap gap-1.5">
                        {pinOtherLast(filterOptions.languages).map(l => {
                          const on = filters.language.includes(l);
                          return (
                            <button key={l} type="button" onClick={() => setFilter('language', on ? filters.language.filter(x => x !== l) : [...filters.language, l])} className="filter-chip" aria-pressed={on}>
                              {l}
                            </button>
                          );
                        })}
                      </div>
                    ) : (
                      <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>No languages listed yet.</p>
                    )}
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Residency status</label>
                    <select value={filters.residencyStatus} onChange={e => setFilter('residencyStatus', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="Any">Any</option>
                      {(filterOptions?.residencyStatuses || []).map(r => <option key={r} value={r}>{r}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Marital status</label>
                    <select value={filters.maritalStatus} onChange={e => setFilter('maritalStatus', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="Any">Any</option>
                      {(filterOptions?.maritalStatuses || []).map(r => <option key={r} value={r}>{r}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Muslim background</label>
                    <select value={filters.convertStatus} onChange={e => setFilter('convertStatus', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="Any">Any</option>
                      {(filterOptions?.convertStatuses || []).map(r => <option key={r} value={r}>{r}</option>)}
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Photo access</label>
                    <select value={filters.photo} onChange={e => setFilter('photo', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      <option value="any">Any</option>
                      <option value="public">Photos public</option>
                      <option value="members">Members tier</option>
                      <option value="private">Photos private</option>
                    </select>
                  </div>
                  <div>
                    <label className="block mb-1.5 text-xs font-medium" style={{ color: 'var(--color-ink-secondary)' }}>Sort by</label>
                    <select value={filters.sort} onChange={e => setFilter('sort', e.target.value)} className="input" style={{ background: 'var(--color-surface)' }}>
                      {SORTS.map(s => <option key={s.value} value={s.value}>{s.label}</option>)}
                    </select>
                  </div>
                </div>
                <div className="flex flex-wrap items-center gap-4 pt-2" style={{ borderTop: '1px solid var(--color-border)' }}>
                  <label className="flex items-center gap-2 text-sm cursor-pointer" style={{ color: 'var(--color-ink-secondary)' }}>
                    <input
                      type="checkbox"
                      checked={filters.verifiedOnly}
                      onChange={e => setFilter('verifiedOnly', e.target.checked)}
                      className="w-4 h-4 rounded"
                      style={{ accentColor: 'var(--color-primary)' }}
                    />
                    <Shield className="w-4 h-4" /> Verified only
                  </label>
                  {activeFilterCount > 0 && (
                    <button onClick={clearAllFilters} className="btn btn-ghost btn-sm">
                      Clear all filters
                    </button>
                  )}
                </div>
              </div>
            </motion.div>
          )}
        </AnimatePresence>

        {/* Results count — the server total for the active filters, not the
            number of rows loaded onto this page (2026-11-09, P0 batch). */}
        <div className="flex items-center justify-between mb-4">
          <p className="text-sm" style={{ color: 'var(--color-ink-secondary)' }}>
            {loading ? 'Loading profiles...' : ((serverTotal ?? filtered.length) + ' member' + ((serverTotal ?? filtered.length) !== 1 ? 's' : '') + ' found')}
          </p>
        </div>

        {showRecentlyActive && (
          <div style={loading ? { opacity: 0.45, pointerEvents: 'none' } : undefined} aria-busy={loading || undefined}>
            <RecentlyActiveRail />
          </div>
        )}

        {/* Content */}
        {loading ? (
          <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-5" aria-hidden="true">
            {Array.from({ length: 6 }).map((_, i) => (
              /* Geometry-stable skeleton (Phase 2, 2026-11-24, diagnosis
                 F4): the old skeleton was a fixed h-52 (208px) media block
                 + two lines, far shorter than the real ProfileCard
                 (.premium-card, media aspect-[4/3.2] sm:aspect-[4/4.6],
                 p-3.5 body with name/location/profession/about rows), so
                 the loaded grid landed at different offsets and shoved
                 the page down. Mirror the real card's geometry instead. */
              <div key={i} className="premium-card overflow-hidden flex flex-col">
                <div className="relative aspect-[4/3.2] sm:aspect-[4/4.6] overflow-hidden">
                  <div className="skeleton absolute inset-0" />
                </div>
                <div className="p-3.5 space-y-2">
                  <div className="skeleton" style={{ height: 20, width: '55%' }} />
                  <div className="skeleton" style={{ height: 16, width: '40%' }} />
                  <div className="skeleton" style={{ height: 24, width: '70%' }} />
                  <div className="skeleton" style={{ height: 16, width: '50%' }} />
                  <div className="skeleton" style={{ height: 32, width: '85%' }} />
                </div>
              </div>
            ))}
          </div>
        ) : error ? (
          <div className="empty-state">
            <AlertCircle className="w-8 h-8 mx-auto mb-3" style={{ color: 'var(--color-danger)' }} />
            <h3 className="empty-state-title">Couldn&apos;t load profiles</h3>
            <p className="empty-state-text mb-4">{error}</p>
            <button onClick={load} className="btn btn-primary">Try again</button>
          </div>
        ) : filtered.length === 0 ? (
          <div className="empty-state">
            <Users className="w-8 h-8 mx-auto mb-3" style={{ color: 'var(--color-ink-tertiary)' }} />
            <h3 className="empty-state-title">
              {activeFilterCount > 0 ? 'No profiles match your filters' : 'No members here yet — be the first'}
            </h3>
            <p className="empty-state-text mb-5 max-w-md mx-auto">
              {activeFilterCount > 0
                ? 'Try widening the filters. Our member base is growing, and the right person may be one field away.'
                : 'Shia Rishta is early access, so the member list is still short. Every real profile here is someone a family could actually reach — we would rather show you twelve honest members than a grid of invented ones.'}
            </p>
            <div className="flex flex-wrap items-center justify-center gap-3">
              {activeFilterCount > 0 ? (
                <button onClick={clearAllFilters} className="btn btn-secondary">Clear filters</button>
              ) : (
                <>
                  <Link to="/auth/register" className="btn btn-primary">Create your free profile</Link>
                  <Link to="/profile-guide" className="btn btn-secondary">
                    See what a strong profile looks like
                  </Link>
                </>
              )}
            </div>
          </div>
        ) : view === 'curated' ? (
          <CuratedMatchFeed profiles={filtered} />
        ) : (
          <>
            <div className="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-5">
              {visible.map((p, i) => (
                <motion.div
                  key={p.id}
                  className="h-full"
                  initial={{ opacity: 0, y: 16 }}
                  animate={{ opacity: 1, y: 0 }}
                  transition={{ delay: i * 0.04, duration: 0.2, ease: [0.16, 1, 0.3, 1] }}
                >
                  <ProfileCard profile={p} />
                </motion.div>
              ))}
            </div>
            {hasMore && (
              <div className="flex justify-center mt-8">
                <button
                  onClick={handleLoadMore}
                  disabled={loadingMore}
                  className="btn btn-secondary disabled:opacity-60"
                >
                  {loadingMore ? 'Loading more profiles…' : 'Load more profiles'}
                </button>
              </div>
            )}
          </>
        )}
        {!isLoggedIn && (
          <div className="mt-10 max-w-2xl mx-auto">
            <LeadCapture source="browse" />
          </div>
        )}
      </main>
    </Layout>
  );
}
