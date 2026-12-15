import { useState } from 'react';
import { Link } from 'react-router-dom';
import { useReducedMotion } from '../lib/motion';
import Reveal from '../components/Reveal';
import {
  ArrowRight, BadgeCheck, BookOpen, CheckCircle2, Eye, EyeOff, Globe, Heart,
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
  { q: 'Is Shia Rishta free?', a: 'Yes. Creating a profile, browsing, expressing interest, and using guardian tools are all free during early access. There is no payment system today, and core access is intended to stay free — paid tiers, if they ever arrive, would only add convenience features.' },
  { q: 'How does Shia Rishta protect my privacy?', a: 'You control exactly who sees your photos: everyone, signed-in members only, or only you. Your contact details are never shown publicly, conversations require mutual interest, and you can block anyone instantly.' },
  { q: 'Can my family or wali be involved?', a: 'Yes — that is the point. Shia Rishta has built-in wali and guardian workflows: approvals, family-to-family introductions, and chaperoned communication. Per Ayatollah Sistani\u2019s Code of Practice for Muslims in the West, in marrying a virgin woman it is necessary to get the consent of her father or paternal grandfather if she is not independent, and it is precautionarily obligatory to seek their consent even if she is independent. Positions vary by marja — follow your own marja — so the platform is designed around family involvement from day one.' },
  { q: 'Who can join Shia Rishta?', a: 'Shia Muslims who are seriously seeking nikah, along with their parents, guardians, and trusted matchmakers acting on their behalf. Profiles are created with marriage intent.' },
  { q: 'How is this different from other matrimonial sites?', a: 'Three things: it is Shia-specific (marja, sect, and practice filters that generic sites don\u2019t have), privacy-first (photo tiers instead of public galleries), and nikah-first (no swiping culture — conversations are limited and purposeful).' },
  { q: 'What is a rishta?', a: 'A rishta is a marriage proposal or match — the person, and usually the family, being considered for marriage. A Shia rishta is a match sought within the Shia community, where sect, marja and practice matter to both families from the start.' },
  { q: 'How much does Shia Rishta cost?', a: 'Nothing. Creating a profile, browsing, expressing interest, messaging a match and using the guardian tools are all free. There is no payment system and no paid tier.' },
  { q: 'Does Shia Rishta allow mut\u2019ah (temporary marriage)?', a: 'No. Shia Rishta is for permanent marriage (nikah) only. Every profile is created with permanent-marriage intent.' },
  { q: 'Can parents or a matchmaker search on behalf of their son or daughter?', a: 'Yes. Parents, guardians and trusted matchmakers can search and manage introductions on a member\u2019s behalf through the built-in guardian and matchmaker workflows — and the person the profile concerns stays in control throughout.' },
  { q: 'Can a woman join without a wali?', a: 'Yes. Anyone can create a profile and search on their own. Wali and guardian involvement is available where a member wants it, but it is not required to join or browse.' },
  { q: 'Is there a Shia Rishta app?', a: 'Yes. Shia Rishta has apps for Android and iOS, and the full platform also works in any web browser — same profiles, same privacy controls.' },
  { q: 'What is the best Shia matrimony site?', a: 'That depends on what a family needs. Shia Rishta is built specifically for Shia marriage: sect, marja, religiosity and prayer practice are searchable fields rather than biography text, photos are private by default, conversations require mutual interest, and it is free. Families comparing sites should check whether a platform is Shia-specific, or a general site with a sect dropdown.' },
  { q: 'Is Shia Rishta legit and safe?', a: 'Shia Rishta is a real, operating platform for Shia families seeking nikah. Members can express interest right away; email verification is required before messaging, and identity verification is available as an optional badge. Photos stay private by default, contact details are never published, conversations open only after mutual interest, and blocking and reporting are instant.' },
];

// ── Reference-parity copy (shiarishta12.netlify.app) ────────────────────────
const HERO_CHIPS = [
  { icon: BadgeCheck, label: 'ID-verified badges', className: 'c1' },
  { icon: Sparkles, label: 'Smart matching', className: 'c2' },
  { icon: Lock, label: 'Photo privacy', className: 'c3' },
  { icon: Users, label: 'Wali workflow', className: 'c4' },
];

const QUIET_FEATURES = [
  { icon: BadgeCheck, title: 'Stated marriage intent', desc: 'Every profile is created with nikah as its stated purpose.' },
  { icon: EyeOff, title: 'Privacy-first photos', desc: 'Members can show photos to everyone, signed-in members only, or no one but themselves.' },
  { icon: Users, title: 'Family supported', desc: 'Wali and family workflows are built into the journey from the start.' },
  { icon: Sparkles, title: 'Daily suggestions', desc: 'A limited number of higher-quality matches based on values, practice, and life stage.' },
];

const TRUST_STEPS = [
  { title: 'Intent assessment', desc: 'Marriage goals, religious practice, family background, and timeline.' },
  { title: 'ID-verified badge', desc: 'Members can earn an ID-verified badge (government ID) or a Photo-verified badge (selfie).' },
  { title: 'Private introduction', desc: 'Intro messages are limited, contact exchange requires agreement, and families can be included.' },
];

const PREMIUM_TOOLS = [
  'Email-verified members only access',
  'Contact exchange after mutual agreement',
  'Family-to-family communication tools',
  'Nikah planning and guidance resources',
];

// Self-hosted WebP hero (was a hotlinked Unsplash JPEG): 34KB vs 91KB,
// no third-party DNS/TLS on the critical path, immutable-cacheable.
const HERO_IMAGE = '/hero-nikah.webp';


export default function Home() {
  const reduceMotion = useReducedMotion();
  const display = useDisplaySettings();
  const { isLoggedIn, user } = useAuth();
  const { data, isLoading: profilesLoading } = useProfiles({});
  // Homepage members: the latest profiles, seeded included (Syed's order,
  // 2026-11-23) — the API orders the directory purely by recency, so the
  // first 6 here are the newest profiles of any kind. Unfinished profiles
  // (no city, no country, no bio) are hidden from browse by the API since
  // 2026-11-04 (Syed's call), so they never reach this list. (2026-10-24:
  // a separate "New members" section was tried and rejected by Syed — one
  // members section, not two.)
  const featured = (data || []).slice(0, 6);

  // Community counts, straight from the database. Until this resolves we show
  // nothing rather than a placeholder number — a wrong figure on a marriage
  // site is worse than an absent one, and the endpoint is a single cheap query.
  const { data: stats } = useStats();
  // Sticky mobile CTA dismissal (2026-11-15, Batch C): session-only, so a
  // guest who closes it is not nagged again on every page of the visit.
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
              <h1>{isLoggedIn ? `Welcome back, ${user?.displayName || "friend"}` : "Shia Rishta"}</h1>
              <p className="hp-lede">
                Nikah-first matchmaking built on trust: your photo stays hidden
                until you allow it, your wali can be part of the conversation,
                and messaging opens only after mutual interest and a verified email.
              </p>
              <div className="hp-cta-row">
                {isLoggedIn ? (<Link to="/dashboard" className="hp-btn-primary">Go to your dashboard <ArrowRight className="w-4 h-4" aria-hidden="true" /></Link>) : (<Link to="/profiles/" className="hp-btn-primary">Browse profiles <ArrowRight className="w-4 h-4" aria-hidden="true" /></Link>)}
                {isLoggedIn ? (<Link to="/profiles/" className="hp-btn-ghost">Continue browsing</Link>) : (<Link to="/auth/register" className="hp-btn-ghost">Create free account</Link>)}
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
            Photo access, guardian contact, and contact details can unlock only when both sides agree.
          </p>
        </section>

        {display.trustStrip && (
          <div style={{ maxWidth: 1100, margin: '0 auto', padding: '0 24px' }}>
            <TrustStrip />
          </div>
        )}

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
            {stats.topCities?.length > 0 && (
              <p className="hp-stats-cities">
                {`Families from ${stats.topCities.join(', ')}`}
              </p>
            )}
            <p className="hp-stats-note">
              Member and city counts are live from our database and update as members join.
              ID &amp; photo verification is available to every member — verified profiles carry
              a badge, reviewed by a human, and your documents are never shown to members.
            </p>
          </section>
        )}

        {/* ── Quiet feature grid ── */}
        <section className="hp-features" aria-label="Platform principles">
          {QUIET_FEATURES.map(({ icon: Icon, title, desc }, i) => (
            <Reveal as="article" key={title} className="hp-feature" delay={i * 0.06}>
              <span className="hp-feature-icon"><Icon className="w-5 h-5" aria-hidden="true" /></span>
              <h3>{title}</h3>
              <p>{desc}</p>
            </Reveal>
          ))}
        </section>

        {/* ── Designed for trust (split + steps) ── */}
        <section className="hp-section">
          <div className="hp-split">
            <Reveal className="hp-split-copy">
              <p className="hp-eyebrow"><span aria-hidden="true" /> Privacy by design</p>
              <h2>Designed for trust</h2>
              <p className="hp-lede">Attractive, simple, and protective by design.</p>
              <div className="hp-member-cards">
                <div className="hp-member-card">
                  <span className="hp-feature-icon"><Sparkles className="w-4 h-4" aria-hidden="true" /></span>
                  <div>
                    <strong>For female members</strong>
                    <p>Present themselves beautifully without giving up control.</p>
                  </div>
                </div>
                <div className="hp-member-card">
                  <span className="hp-feature-icon"><Eye className="w-4 h-4" aria-hidden="true" /></span>
                  <div>
                    <strong>For male members</strong>
                    <p>See enough to understand compatibility, while private details open through respectful steps.</p>
                  </div>
                </div>
              </div>
            </Reveal>
            <Reveal as="ol" className="hp-steps" delay={0.1}>
              {TRUST_STEPS.map((step, i) => (
                <li key={step.title}>
                  <span className="hp-step-num" aria-hidden="true">{i + 1}</span>
                  <div>
                    <h3>{step.title}</h3>
                    <p>{step.desc}</p>
                  </div>
                </li>
              ))}
            </Reveal>
          </div>
        </section>

        {/* ── Featured profiles ── */}
        <section className="hp-section">
          <Reveal className="hp-section-head">
            <p className="hp-eyebrow"><span aria-hidden="true" /> Featured profiles</p>
            <h2>Curated profiles that feel premium at first glance</h2>
            <p className="hp-lede hp-lede-center">
              A quiet look at the member experience — privacy is the default, and members who have
              completed identity verification carry a visible badge.
            </p>
          </Reveal>
          <div className="profile-grid">
            {(featured.length ? featured : Array.from({ length: 6 })).map((p, i) => (
              <Reveal key={p?.id || i} delay={(i % 3) * 0.06}>
                {p ? (
                  <ProfileCard profile={p} actions={false} />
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

        {/* ── Premium experience ── */}
        <section className="hp-section">
          <div className="hp-premium">
            <Reveal>
              <p className="hp-eyebrow"><span aria-hidden="true" /> Serious tools</p>
              <h2>Serious tools for serious nikah conversations</h2>
              <p className="hp-lede">
                Everything is built to protect dignity while keeping momentum toward nikah.
              </p>
              <div className="hp-cta-row">
                <Link to={isLoggedIn ? "/dashboard" : "/auth/register"} className="hp-btn-primary">
                  {isLoggedIn ? "Go to your dashboard" : "Create free account"} <ArrowRight className="w-4 h-4" aria-hidden="true" />
                </Link>
              </div>
            </Reveal>
            <Reveal as="ul" className="hp-checklist" delay={0.1}>
              {PREMIUM_TOOLS.map((tool) => (
                <li key={tool}>
                  <CheckCircle2 className="w-4 h-4" aria-hidden="true" /> {tool}
                </li>
              ))}
            </Reveal>
          </div>
        </section>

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
      {!isLoggedIn && !ctaDismissed && (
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