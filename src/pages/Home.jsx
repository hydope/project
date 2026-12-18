import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { useReducedMotion } from '../lib/motion';
import Reveal from '../components/Reveal';
import {
  ArrowRight, BadgeCheck, BookOpen, Globe, Heart,
  Lock, ShieldCheck, Sparkles, Users,
} from 'lucide-react';
import Layout from '../layouts/LandingLayout';
import HeroSearch from '../components/HeroSearch.jsx';
import TrustStrip from '../components/TrustStrip.jsx';
import { useDisplaySettings } from '../lib/displaySettings';
import ProfileCard from '../components/ProfileCard.jsx';
import FaqSection from '../components/FaqSection.jsx';
import LeadCapture from '../components/LeadCapture.jsx';
import { useAuth } from '../lib/auth/AuthContext';
import { useProfiles, useStats } from '../lib/api/client';

// Homepage FAQs — genuine questions, keyword-aware, visible on the page so
// the FAQPage JSON-LD in FaqSection is eligible for rich results.
const HOME_FAQS = [
  { q: 'What is Shia Rishta?', a: 'Shia Rishta is a nikah-first matchmaking platform built specifically for Shia Muslims and their families. Unlike generic dating apps, every profile is created with marriage intent, identity verification is available as an optional badge, and wali/family workflows are part of the journey from the start.' },
  { q: 'Is Shia Rishta legit and safe?', a: 'Shia Rishta is a real, operating platform for Shia families seeking nikah. Members can express interest right away; email verification is required before messaging, and identity verification is available as an optional badge. Photos are visible to signed-in members by default, and each member controls who sees theirs (everyone, members only, or only themselves); contact details are never published, conversations open only after mutual interest, and blocking and reporting are instant.' },
  { q: 'Can a woman join without a wali?', a: 'Yes. Anyone can create a profile and search on their own. Wali and guardian involvement is available where a member wants it, but it is not required to join or browse.' },
  { q: 'Is Shia Rishta free?', a: 'Yes. Creating a profile, browsing, expressing interest, and using guardian tools are all free during early access. There is no payment system today, and core access is intended to stay free — paid tiers, if they ever arrive, would only add convenience features.' },
  { q: 'How does Shia Rishta protect my privacy?', a: 'You control exactly who sees your photos: everyone, signed-in members only, or only you. Your contact details are never shown publicly, conversations require mutual interest, and you can block anyone instantly.' },
  { q: 'Can my family or wali be involved?', a: 'Yes — that is the point. Shia Rishta has built-in wali and guardian workflows: approvals, family-to-family introductions, and chaperoned communication. Per Ayatollah Sistani\u2019s Code of Practice for Muslims in the West, in marrying a virgin woman it is necessary to get the consent of her father or paternal grandfather if she is not independent, and it is precautionarily obligatory to seek their consent even if she is independent. Positions vary by marja — follow your own marja — so the platform is designed around family involvement from day one.' },
  { q: 'Who can join Shia Rishta?', a: 'Shia Muslims who are seriously seeking nikah, along with their parents, guardians, and trusted matchmakers acting on their behalf. Profiles are created with marriage intent.' },
  { q: 'How is this different from other matrimonial sites?', a: 'Three things: it is Shia-specific (marja, sect, and practice filters that generic sites don\u2019t have), privacy-first (photo tiers instead of public galleries), and nikah-first (no swiping culture — conversations are limited and purposeful).' },
  { q: 'What is a rishta?', a: 'A rishta is a marriage proposal or match — the person, and usually the family, being considered for marriage. A Shia rishta is a match sought within the Shia community, where sect, marja and practice matter to both families from the start.' },
  { q: 'Does Shia Rishta allow mut\u2019ah (temporary marriage)?', a: 'No. Shia Rishta is for permanent marriage (nikah) only. Every profile is created with permanent-marriage intent.' },
  { q: 'Can parents or a matchmaker search on behalf of their son or daughter?', a: 'Yes. Parents, guardians and trusted matchmakers can search and manage introductions on a member\u2019s behalf through the built-in guardian and matchmaker workflows — and the person the profile concerns stays in control throughout.' },
  { q: 'Is there a Shia Rishta app?', a: 'Yes. Shia Rishta has apps for Android and iOS, and the full platform also works in any web browser — same profiles, same privacy controls.' },
  { q: 'What is the best Shia matrimony site?', a: 'That depends on what a family needs. Shia Rishta is built specifically for Shia marriage: sect, marja, religiosity and prayer practice are searchable fields rather than biography text, photos are visible to signed-in members by default, with each member controlling who sees theirs (everyone, members only, or only themselves), conversations require mutual interest, and it is free. Families comparing sites should check whether a platform is Shia-specific, or a general site with a sect dropdown.' },
];

// ── Reference-parity copy (shiarishta12.netlify.app) ────────────────────────
const HERO_CHIPS = [
  { icon: BadgeCheck, label: 'Optional ID verification', className: 'c1' },
  { icon: Sparkles, label: 'Smart matching', className: 'c2' },
  { icon: Lock, label: 'Photo privacy', className: 'c3' },
  { icon: Users, label: 'Wali workflow', className: 'c4' },
];

const HOW_STEPS = [
  { title: 'Create your free profile', desc: 'Say who you are and what you seek in a spouse — sect, marja, practice and timeline. Your photo stays hidden until you choose who sees it.' },
  { title: 'Browse and express interest', desc: 'Search by country, sect and age. Interest is private; messaging opens only after mutual interest and a verified email. ID or photo verification is optional — badges appear only on profiles that completed it.' },
  { title: 'Introduce the families', desc: 'When both sides agree, bring in your wali or family for a respectful introduction toward nikah. No wali? You can join and search on your own — family involvement is your choice, never a requirement to join.' },
];

// Self-hosted WebP hero (was a hotlinked Unsplash JPEG): 34KB vs 91KB,
// no third-party DNS/TLS on the critical path, immutable-cacheable.
const HERO_IMAGE = '/hero-nikah.webp';


export default function Home() {
  const reduceMotion = useReducedMotion();
  const display = useDisplaySettings();
  const { isLoggedIn, user } = useAuth();
  // Phase 1.5: Featured Profiles is a public rail — test and seeded
  // profiles are excluded at the QUERY level (server ?publicRail=1),
  // not filtered here at render.
  const { data, isLoading: profilesLoading } = useProfiles({ publicRail: 1 });
  // Homepage members: the latest REAL profiles (Phase 1.5 supersedes the
  // 2026-11-23 seeded-included note for this public rail) — the API
  // orders the directory purely by recency, so the first 6 here are the
  // newest real profiles. Unfinished profiles
  // (no city, no country, no bio) are hidden from browse by the API since
  // 2026-11-04 (Syed's call), so they never reach this list. (2026-10-24:
  // a separate "New members" section was tried and rejected by Syed — one
  // members section, not two.)
  // Ordering only (counts/definitions untouched): real profiles before
  // sample/demo ones, then interleave female/male so the row is balanced
  // whenever the fetched data allows it.
  const featured = (() => {
    const all = [...(data || [])].sort((a, b) => Number(a?.isDemo === true) - Number(b?.isDemo === true));
    const f = all.filter((p) => String(p?.gender || '').toLowerCase() === 'female');
    const m = all.filter((p) => String(p?.gender || '').toLowerCase() === 'male');
    const rest = all.filter((p) => !f.includes(p) && !m.includes(p));
    const out = [];
    while ((f.length || m.length) && out.length < 6) { if (f.length) out.push(f.shift()); if (m.length && out.length < 6) out.push(m.shift()); }
    return [...out, ...rest].slice(0, 6);
  })();

  // Community counts, straight from the database. Until this resolves we show
  // nothing rather than a placeholder number — a wrong figure on a marriage
  // site is worse than an absent one, and the endpoint is a single cheap query.
  const { data: stats } = useStats();
  // Sticky mobile CTA dismissal (2026-11-15, Batch C): session-only, so a
  // guest who closes it is not nagged again on every page of the visit.
  const [pastHero, setPastHero] = useState(false);
  useEffect(() => {
    const onScroll = () => setPastHero(window.scrollY > 640);
    onScroll();
    window.addEventListener('scroll', onScroll, { passive: true });
    return () => window.removeEventListener('scroll', onScroll);
  }, []);
  const [ctaDismissed, setCtaDismissed] = useState(() => {
    try { return sessionStorage.getItem('sr_sticky_cta_closed') === '1'; } catch { return false; }
  });
  // One true total (2026-11-09, P0 batch): `browsable` is the count a visitor
  // actually sees in /profiles. `members` counts private and unfinished
  // profiles too, and the featured line used to count the loaded page
  // (98/99) — three different denominators on one page. Fall back to
  // `members` only if the endpoint predates the `browsable` field.
  const memberCount = Number(stats?.browsable ?? stats?.members ?? 0);
  const cityCount = Number(stats?.cities ?? 0);
  const hasStats = !!stats;

  return (
    <Layout>
      <main className="hp-home">
        {/* ── Elite hero ── */}
        <section className="hp-hero">
          <div className="hp-hero-inner">
            <Reveal className="hp-hero-copy">
              <p className="hp-eyebrow"><span aria-hidden="true" /> Private Shia matchmaking</p>
              <h1>{isLoggedIn ? `Welcome back, ${user?.displayName || "friend"}` : "Nikah, with your photo private and your family welcome"}</h1>
              <p className="hp-lede">
                Nikah-first matchmaking built on trust: your photo is visible
                to signed-in members by default, and you choose who sees it —
                everyone, members only, or only you. Your wali can be part of
                the conversation, and messaging opens only after mutual interest and a verified email.
              </p>
              <div className="hp-cta-row">
                {isLoggedIn ? (<Link to="/dashboard" className="hp-btn-primary">Go to your dashboard <ArrowRight className="w-4 h-4" aria-hidden="true" /></Link>) : (<Link to="/auth/register" className="hp-btn-primary">Create free account <ArrowRight className="w-4 h-4" aria-hidden="true" /></Link>)}
                {isLoggedIn ? (<Link to="/profiles/" className="hp-btn-ghost">Continue browsing</Link>) : (<Link to="/profiles/" className="hp-btn-ghost">Browse profiles</Link>)}
              </div>
              {!isLoggedIn && display.heroSearch && <HeroSearch />}
            </Reveal>

            <Reveal
              className="hp-visual"
              delay={0.12}
            >
              <div className="hp-visual-frame">
                <img src={HERO_IMAGE} alt="Nikah celebration" loading="eager" fetchPriority="high" decoding="async" width="1200" height="800" />
              </div>
              {/* The stagger below is deliberately tiny (80ms steps, ~240ms total).
                  It used to be 700ms steps, so the fourth chip waited 2.1s to appear.
                  These badges sit inside the hero, and LCP is re-recorded each time the
                  growing hero paints — a decorative badge appearing 2.1s late was pushing
                  LCP past 5s on a throttled connection. */}
              {HERO_CHIPS.map(({ icon: Icon, label, className }, i) => (
                <span
                  key={label}
                  className={`hp-chip ${className}`}
                  style={reduceMotion ? undefined : { animationDelay: `${i * 0.08}s` }}
                >
                  <Icon className="w-4 h-4" aria-hidden="true" /> {label}
                </span>
              ))}
              {/* Real counts from the database, not a marketing number.
                  This card used to read "96% values match" — a figure no code
                  anywhere computed. A matchmaking site that advertises a
                  statistic it cannot produce is the same trust failure as
                  displaying QA shells, just quieter. */}
              <div className="hp-float-card">
                <span className="hp-float-icon" aria-hidden="true"><Heart className="w-4 h-4" /></span>
                <div>
                  {/* Never print a count that has not loaded: until the stats
                      arrive this card said "0 members and growing" on every
                      first paint (external audit, 2026-11-20). */}
                  <strong>{hasStats ? `${memberCount} ${memberCount === 1 ? 'member' : 'members'}` : 'Members'}</strong>
                  <span>{cityCount > 0 ? `across ${cityCount} ${cityCount === 1 ? 'city' : 'cities'}` : 'and growing'}</span>
                </div>
              </div>
            </Reveal>
          </div>
          <p className="hp-visual-caption">
            <Lock className="w-3.5 h-3.5" aria-hidden="true" />
            You control who sees your photo — everyone, signed-in members only, or only you. Guardian contact and contact details are shared only when both sides agree.
          </p>
        </section>

        {display.trustStrip && (
          <div style={{ maxWidth: 1100, margin: '0 auto', padding: '0 24px' }}>
            <TrustStrip />
          </div>
        )}

        {/* ── How it works (3 steps) + safety / no-wali, high on page ── */}
        <section className="hp-section" aria-label="How it works">
          <Reveal className="hp-section-head">
            <p className="hp-eyebrow"><span aria-hidden="true" /> How it works</p>
            <h2>Three steps, at your pace</h2>
            <p className="hp-lede hp-lede-center">
              Safe by design: photos private until you allow it, contact details never public,
              messaging only after mutual interest — and you can block or report anyone instantly.
              No wali? You can still join and search on your own.
            </p>
          </Reveal>
          <Reveal as="ol" className="hp-steps hp-how-steps">
            {HOW_STEPS.map((step, i) => (
              <li key={step.title}>
                <span className="hp-step-num" aria-hidden="true">{i + 1}</span>
                <div>
                  <h3>{step.title}</h3>
                  <p>{step.desc}</p>
                </div>
              </li>
            ))}
          </Reveal>
        </section>

        {/* ── Community proof ──
            Real numbers only. If the endpoint fails this band renders nothing,
            so a broken API can never leave a stale or invented claim on the
            page — the failure mode of a hardcoded figure. */}
        {hasStats && memberCount > 0 && (
          <section className="hp-stats" aria-label="Community at a glance">
            <p className="hp-eyebrow"><span aria-hidden="true" /> Community at a glance</p>
            <dl className="hp-stats-row">
              <div className="hp-stat">
                <span className="hp-stat-icon" aria-hidden="true"><Users className="w-5 h-5" /></span>
                <dt>Members</dt>
                <dd>{memberCount}</dd>
                <p className="hp-stat-sub">seeking nikah, family welcome</p>
              </div>
              <div className="hp-stat">
                <span className="hp-stat-icon" aria-hidden="true"><Globe className="w-5 h-5" /></span>
                <dt>Cities</dt>
                <dd>{cityCount}</dd>
                <p className="hp-stat-sub">across the diaspora worldwide</p>
              </div>
              <div className="hp-stat">
                <span className="hp-stat-icon" aria-hidden="true"><Lock className="w-5 h-5" /></span>
                <dt>Photos private</dt>
                <dd className="hp-stat-word">Your control</dd>
                <p className="hp-stat-sub">hidden until you allow it — wali &amp; family welcome</p>
              </div>
              <div className="hp-stat">
                <span className="hp-stat-icon" aria-hidden="true"><ShieldCheck className="w-5 h-5" /></span>
                <dt>Cost</dt>
                <dd>Free</dd>
                <p className="hp-stat-sub">join, browse &amp; message a match</p>
              </div>
            </dl>
            <p className="hp-stats-cities">
              For Shia families seeking nikah, at home and across the diaspora
            </p>
            <p className="hp-stats-note">
              Member and city counts are live from our database and update as members join.
              ID &amp; photo verification is available to every member — verified profiles carry
              a badge, reviewed by a human, and your documents are never shown to members.
            </p>
          </section>
        )}

        {/* ── Featured profiles ── */}
        <section className="hp-section">
          <Reveal className="hp-section-head">
            <p className="hp-eyebrow"><span aria-hidden="true" /> Featured profiles</p>
            <h2>Curated profiles that feel premium at first glance</h2>
            <p className="hp-lede hp-lede-center">
              A quiet look at the member experience — privacy is the default. Verification is optional:
              a labelled badge appears only on profiles that completed ID or photo verification.
            </p>
          </Reveal>
          <div className="profile-grid">
            {(featured.length ? featured : profilesLoading ? Array.from({ length: 6 }) : []).map((p, i) => (
              <Reveal key={p?.id || i} delay={(i % 3) * 0.06}>
                {p ? (
                  <ProfileCard profile={p} homepage />
                ) : (
                  /* Geometry-stable skeleton (Phase 2, 2026-11-24, diagnosis
                     F4): the old skeleton used the retired .profiles-card
                     shell with a fixed 250px media block, while the real
                     ProfileCard is a .premium-card whose media is
                     aspect-[4/3.2] sm:aspect-[4/4.6] with a p-3.5 body —
                     so the swap moved everything below the grid. This
                     skeleton mirrors the real card's outer classes, media
                     aspect and body padding/rows so the loaded cards land
                     in the same boxes the skeletons occupied. */
                  <div className="premium-card overflow-hidden flex flex-col" aria-hidden="true">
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
                )}
              </Reveal>
            ))}
          </div>
          {!profilesLoading && featured.length === 0 && (
            <p className="hp-lede hp-lede-center" style={{ textAlign: 'center' }}>New profiles are joining — browse to see who is here.</p>
          )}
          <div className="hp-featured-cta">
            {isLoggedIn ? (<Link to="/dashboard" className="hp-btn-primary">Go to your dashboard <ArrowRight className="w-4 h-4" aria-hidden="true" /></Link>) : (<Link to="/profiles/" className="hp-btn-primary">Browse all profiles <ArrowRight className="w-4 h-4" aria-hidden="true" /></Link>)}
            {/* Reserve two lines of height (Phase 2, 2026-11-24, diagnosis
                F4): the text swaps to the longer "N curated members" when
                stats land, which can wrap to a second line on narrow
                screens and push everything below it down. The reserved
                min-height makes the swap height-neutral. The loading text
                itself changed 2026-11-29 (external CRO audit): the old
                "Finding members…" read as an empty room to a first-time
                visitor during the ~1-2s the stats take to land, so the
                loading state now states the offer instead of the wait. */}
            <span style={{ minHeight: '2.5em' }}>{profilesLoading || !hasStats ? 'Curated member profiles' : `${memberCount} curated members`} · {isLoggedIn ? "welcome back" : "free to join"}</span>
          </div>
        </section>

        {/* ── Guest lead capture: the smaller yes for visitors not ready
            to register (2026-11-15 conversion pass). ── */}
        {!isLoggedIn && (
          <section className="hp-section">
            <LeadCapture source="home" />
          </section>
        )}

        {/* ── FAQ (visible + FAQPage JSON-LD for rich results) ── */}
        <FaqSection heading="Shia matrimony, answered" items={HOME_FAQS} id="home" />

        {/* ── Guidance band ── */}
        <section className="hp-section">
          <Reveal className="hp-guidance">
            <div>
              <p className="hp-eyebrow hp-eyebrow-light"><span aria-hidden="true" /> Guidance and community</p>
              <h2>Trust beyond the profile</h2>
              <p>Islamic guidance, events, and family guidance build trust beyond the profile.</p>
            </div>
            <div className="hp-guidance-actions">
              <Link to="/blog" className="hp-btn-gold">
                <BookOpen className="w-4 h-4" aria-hidden="true" /> Read guidance
              </Link>
              <Link to="/community" className="hp-btn-outline-light">Visit community</Link>
            </div>
          </Reveal>
        </section>
      </main>

      {/* Sticky mobile CTA (2026-11-15, Batch C — homepage→signup funnel):
          guests on phones are most of the traffic and the register CTA
          otherwise scrolls away. Mobile-only, guests-only, dismissible. */}
      {!isLoggedIn && !ctaDismissed && pastHero && (
        <div className="sm:hidden" style={{ position: 'fixed', left: 12, right: 12, bottom: 'calc(12px + env(safe-area-inset-bottom))', zIndex: 60 }}>
          <div className="flex items-center gap-2 rounded-2xl px-3 py-2.5 shadow-2xl" style={{ background: 'var(--color-primary)', color: '#fff' }}>
            <p className="flex-1 text-[13px] font-semibold leading-tight">Join free — see Shia profiles near you</p>
            <Link to="/auth/register" className="shrink-0 rounded-xl px-3.5 py-2 text-[13px] font-bold" style={{ background: '#fff', color: 'var(--color-primary)' }}>
              Create profile
            </Link>
            <button
              type="button"
              aria-label="Dismiss"
              onClick={() => { setCtaDismissed(true); try { sessionStorage.setItem('sr_sticky_cta_closed', '1'); } catch { /* private mode */ } }}
              className="shrink-0 rounded-full px-1.5 py-1 text-white/80"
            >
              ✕
            </button>
          </div>
        </div>
      )}
    </Layout>
  );
}