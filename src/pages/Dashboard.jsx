import { usePageTitle } from '../lib/usePageTitle';
import { Link } from 'react-router-dom';
import Layout from '../layouts/MainLayout';
import { useAuth } from '../lib/auth/AuthContext';
import { useDisplaySettings } from '../lib/displaySettings';
import { api } from '../lib/api/client';
import { http } from '../lib/api/transport';
import { useAuthedImage } from '../lib/api/useAuthedImage';
import { getMyProfile } from '../lib/storage';
import { computeCompatibility } from '../lib/compatibility';
import { formatCity, formatCountry } from '../lib/format';
import { useState, useEffect, useMemo } from 'react';
import { motion } from '../lib/motion';
import {
  User, MessageCircle, Eye, Users, Sparkles, Flame, ArrowRight, Camera, Heart
} from 'lucide-react';
import VerifiedBadge from '../components/VerifiedBadge';

// Match card with authenticated photo loading and monogram fallback.
function MatchCard({ p, i }) {
  const { url: photoUrl } = useAuthedImage(p.photo);
  const hasPhoto = Boolean(photoUrl);
  return (
    <motion.div
      initial={{ opacity: 0, y: 12 }}
      animate={{ opacity: 1, y: 0 }}
      transition={{ delay: i * 0.06, duration: 0.15, ease: [0.16, 1, 0.3, 1] }}
    >
      <Link to={'/profiles/' + p.id} className="card card-interactive overflow-hidden block group">
        <div className="aspect-[4/3] overflow-hidden relative" style={{ background: 'var(--color-surface)' }}>
          {hasPhoto ? (
            <img src={photoUrl} alt={p.displayName} className="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300" loading="lazy" onError={e => { e.currentTarget.style.display = 'none'; }} />
          ) : (
            <div className="absolute inset-0 flex items-center justify-center text-4xl font-bold select-none"
              role="img" aria-label={`${p.displayName} has not added a photo`}
              style={{ background: 'linear-gradient(160deg, #134e39 0%, #0c1220 70%)', color: 'rgba(212,175,105,0.35)' }}>
              {(p.displayName || '?').trim()[0]?.toUpperCase()}
            </div>
          )}
        </div>
        <div className="p-3">
          <p className="font-medium text-sm truncate" style={{ color: 'var(--color-ink)' }}>{p.displayName}{p.age ? `, ${p.age}` : ''}</p>
          <p className="text-xs truncate" style={{ color: 'var(--color-ink-secondary)' }}>{[formatCity(p.city), formatCountry(p.country)].filter(Boolean).join(', ') || 'Location not set'}</p>
          <div className="mt-2 flex items-center gap-1">
            {typeof p.score === 'number' && !Number.isNaN(p.score) && (
              <span className="badge badge-success text-xs font-bold">{p.score}%</span>
            )}
            <VerifiedBadge verifiedKind={p.verified_kind} iconClassName="w-3.5 h-3.5" />
          </div>
        </div>
      </Link>
    </motion.div>
  );
}

// First Connections (2026-11-11): one row of the "New this week" / "Your
// first connections" cards — photo, name, city, the honest match reason
// when the server sent one, and a one-tap Send interest that reuses the
// exact interest endpoint (and all of its gates) the profile cards use.
// A gate refusal (e.g. an unverified member) shows the server's own
// message under the row — never a silent failure.
function ConnectionRow({ p, showReason }) {
  const { url: photoUrl } = useAuthedImage(p.photo);
  const [sent, setSent] = useState(p.interestSent === true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const send = async () => {
    if (busy || sent) return;
    setBusy(true);
    setError('');
    try {
      await api.expressInterest(p.id);
      setSent(true);
    } catch (e) {
      setError(e?.message || 'Could not send interest.');
    } finally {
      setBusy(false);
    }
  };
  // Plain words, facts only: where they live, plus the server's own top
  // match reason on the first-connections card. Nothing is invented —
  // a member with no city and no reason shows their location line.
  const reasonBits = [];
  if (p.city) reasonBits.push('Lives in ' + formatCity(p.city));
  if (showReason && Array.isArray(p.matchReasons) && p.matchReasons.length) {
    reasonBits.push(p.matchReasons[0]);
  }
  return (
    <div className="flex items-center gap-3 py-3 border-b last:border-0" style={{ borderColor: 'var(--color-border)' }}>
      <Link to={'/profiles/' + p.id} className="flex-shrink-0" aria-label={p.displayName}>
        {photoUrl ? (
          <img src={photoUrl} alt={p.displayName} className="w-12 h-12 rounded-full object-cover" loading="lazy" />
        ) : (
          <div className="w-12 h-12 rounded-full flex items-center justify-center font-bold select-none"
            role="img" aria-label={`${p.displayName} has not added a photo`}
            style={{ background: 'linear-gradient(160deg, #134e39 0%, #0c1220 70%)', color: 'rgba(212,175,105,0.5)' }}>
            {(p.displayName || '?').trim()[0]?.toUpperCase()}
          </div>
        )}
      </Link>
      <div className="flex-1 min-w-0">
        <Link to={'/profiles/' + p.id} className="text-sm font-semibold truncate block" style={{ color: 'var(--color-ink)' }}>
          {p.displayName}{p.age ? `, ${p.age}` : ''}
        </Link>
        <p className="text-xs truncate" style={{ color: 'var(--color-ink-secondary)' }}>
          {reasonBits.length ? reasonBits.join(' · ') : ([formatCity(p.city), formatCountry(p.country)].filter(Boolean).join(', ') || 'Location not set')}
        </p>
        {p.openToIntroductions === true && (
          <span className="inline-block mt-1 text-[10px] px-2 py-0.5 rounded-full font-semibold" style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}>Open to introductions</span>
        )}
        {error && <p className="text-xs mt-1" style={{ color: 'var(--color-danger)' }}>{error}</p>}
      </div>
      <button
        onClick={send}
        disabled={busy || sent}
        className={'flex-shrink-0 px-3.5 py-2 text-xs font-semibold rounded-lg flex items-center gap-1.5 disabled:opacity-70 ' + (sent ? '' : 'btn-primary')}
        style={sent ? { background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' } : undefined}
        aria-label={sent ? `Interest sent to ${p.displayName}` : `Send interest to ${p.displayName}`}
      >
        <Heart className={'w-3.5 h-3.5 ' + (sent ? 'fill-current' : '')} />
        {busy ? 'Sending…' : sent ? 'Interest sent' : 'Send interest'}
      </button>
    </div>
  );
}

// A First Connections card hides entirely when its list is empty — the
// server only ever sends real, finished, visible members, and an empty
// card would be filler.
function ConnectionsCard({ title, subtitle, profiles, showReason }) {
  // Phase 2.4: dedupe by user id — a member never appears twice in a list.
  const seen = new Set();
  const rows = (profiles || []).filter(p => {
    const id = String(p?.id ?? '');
    if (!id || seen.has(id)) return false;
    seen.add(id);
    return true;
  });
  if (!rows.length) return null;
  return (
    <div className="card p-4 sm:p-5 mb-8">
      <h2 className="text-base font-semibold" style={{ color: 'var(--color-ink)' }}>{title}</h2>
      <p className="text-xs mt-0.5" style={{ color: 'var(--color-ink-secondary)' }}>{subtitle}</p>
      <div>
        {rows.map(p => <ConnectionRow key={p.id} p={p} showReason={showReason} />)}
      </div>
    </div>
  );
}

export default function Dashboard() {
  usePageTitle('Dashboard');
  const { user } = useAuth();
  const [profiles, setProfiles] = useState([]);
  const [conversations, setConversations] = useState([]);
  const [loading, setLoading] = useState(true);
  // Server profile (has seekingGender). localStorage draft is stale — it was
  // saved before seekingGender existed, so it cannot be trusted for filtering.
  const [serverProfile, setServerProfile] = useState(null);
  // Profile-completion banner (2026-10-24): persistent until the profile is
  // complete — Syed's order is to keep reminding until they finish.
  const [recoveryStatus, setRecoveryStatus] = useState(null);
  // First Connections (2026-11-11): the server's two real-member lists.
  // first-connections comes back empty for accounts older than 14 days
  // (the server owns that rule); both cards hide when their list is empty.
  const [newThisWeek, setNewThisWeek] = useState([]);
  const [firstConnections, setFirstConnections] = useState([]);
  // Waiting-interests banner (matching batch, 2026-12-09): how many
  // received interests are still unanswered — the same payload the
  // Messages Requests view reads. Unanswered = no reciprocal interest
  // yet (declines delete the row server-side; mutual pairs already in
  // a conversation are excluded server-side). Panel toggle:
  // waiting_interests_banner_enabled, default on.
  const display = useDisplaySettings();
  const [waitingCount, setWaitingCount] = useState(0);
  // Phase 2.4 greeting: "Welcome" on the member's first dashboard
  // session on this device, "Welcome back" only on a return. The flag
  // is per-account so a shared device doesn't inherit a greeting.
  const [firstSession, setFirstSession] = useState(false);
  useEffect(() => {
    if (!user?.uid) return;
    try {
      const key = `shiarishta_dash_seen::${user.uid}`;
      if (!localStorage.getItem(key)) {
        localStorage.setItem(key, new Date().toISOString());
        setFirstSession(true);
      }
    } catch { /* storage unavailable — default to the return greeting */ }
  }, [user?.uid]);

  useEffect(() => {
    // NOTE: the /api prefix is required. Production builds set VITE_API_URL
    // to the site origin (not /api), so a bare "/users/..." path hits the SPA
    // fallback (index.html) instead of the API — readApiResponse then returns
    // {error: <html>} and the banner rendered "Your profile is% complete"
    // with no number. That exact bug shipped 2026-10-24.
    http.get("/api/users/me/completeness").then(setRecoveryStatus).catch(() => { /* banner hidden on error */ });
    api.getReceivedInterests().then((rows) => { if (Array.isArray(rows)) setWaitingCount(rows.filter((r) => !r.mutual).length); }).catch(() => { /* banner hidden on error */ });
    http.get("/api/profiles/new-this-week").then((r) => { if (Array.isArray(r)) setNewThisWeek(r); }).catch(() => { /* card hidden on error */ });
    http.get("/api/profiles/first-connections").then((r) => { if (Array.isArray(r)) setFirstConnections(r); }).catch(() => { /* card hidden on error */ });
  }, []);

  // Verification-state refresh lives in AuthContext (boot + window focus), which
  // is the only place that sees the user at the right time. A mount effect
  // here would read `user` before the context hydrates it (always null on
  // first render) and never re-fire — that was the stale-banner bug.

  useEffect(() => {
    Promise.all([
      api.getProfiles().catch(() => []),
      api.getConversations().catch(() => []),
      api.getProfile('me').catch(() => null),
    ]).then(([p, c, me]) => {
      // Phase 2.4: dedupe by user id — the same member must never
      // appear twice in a list the counts are computed from.
      const seen = new Set();
      const deduped = (Array.isArray(p) ? p : []).filter(row => {
        const id = String(row?.id ?? row?.user_id ?? '');
        if (!id || seen.has(id)) return false;
        seen.add(id);
        return true;
      });
      setProfiles(deduped);
      setConversations(c);
      setServerProfile(me);
      setLoading(false);
    }).catch(() => setLoading(false));
  }, []);

  const ranked = useMemo(() => {
    if (!profiles.length) return { list: [], survivors: 0, ageRangeStated: false };
    // Never show the member their own profile as a match.
    const me = String(user?.uid || '');
    const myProfile = serverProfile || (typeof getMyProfile === 'function' ? getMyProfile() : null);
    // Hard gender filter (Syed's order): automatic recommendations show
    // ONLY opposite-gender profiles — fail closed, the same rule the
    // server applies to first-connections / new-this-week. Target = the
    // seeking gender when it is also the opposite of the member's own
    // gender; one recorded signal decides alone; a conflict or no
    // signal means NO recommendations, never "show everyone". A
    // candidate with no recorded gender is excluded — "opposite" can't
    // be confirmed. (Manual Profiles browsing is untouched.)
    const normGender = (v) => { const s = String(v ?? '').trim().toLowerCase(); return s === 'male' || s === 'female' ? s : ''; };
    const ownGender = normGender(myProfile?.gender);
    const seekingGender = normGender(myProfile?.seekingGender || myProfile?.seeking_gender);
    const oppositeGender = ownGender ? (ownGender === 'male' ? 'female' : 'male') : '';
    let targetGender = '';
    if (ownGender && seekingGender) targetGender = seekingGender === oppositeGender ? seekingGender : '';
    else targetGender = seekingGender || oppositeGender;
    // Phase 2.4: HARD-filter by the member's stated preferred age range
    // BEFORE scoring — an out-of-range profile can never be scored into
    // the rail, no matter how compatible. A candidate with no recorded
    // age cannot be confirmed in-range and is excluded while a range is
    // stated (same fail-closed discipline as the gender rule).
    const prefMin = parseInt(myProfile?.prefAgeMin ?? myProfile?.pref_age_min, 10);
    const prefMax = parseInt(myProfile?.prefAgeMax ?? myProfile?.pref_age_max, 10);
    const hasMin = Number.isFinite(prefMin);
    const hasMax = Number.isFinite(prefMax);
    const ageRangeStated = hasMin || hasMax;
    const inAgeRange = (p) => {
      if (!ageRangeStated) return true;
      const age = parseInt(p.age, 10);
      if (!Number.isFinite(age)) return false;
      if (hasMin && age < prefMin) return false;
      if (hasMax && age > prefMax) return false;
      return true;
    };
    const eligible = profiles
      .filter(p => String(p.id ?? p.user_id ?? p.uid ?? '') !== me)
      // Matching batch (2026-12-09): already-contacted members are not
      // a fresh "top match" — the browse payload carries the viewer's
      // interest state, so a member they already reached out to drops
      // out and the slot goes to someone new.
      .filter(p => !p.interestSent)
      .filter(p => targetGender !== '' && normGender(p.gender) === targetGender)
      .filter(inAgeRange);
    const list = eligible
      .map(p => {
        // Honest score only when the viewer has onboarded; otherwise null.
        let score = null;
        try {
          if (myProfile?.sect) {
            score = computeCompatibility(p, myProfile)?.overall ?? null;
          }
        } catch { /* ignore */ }
        return { ...p, score };
      })
      .filter(p => typeof p.score === 'number' && !Number.isNaN(p.score))
      .sort((a, b) => b.score - a.score)
      // Honesty floor: a 5% compatibility is not a "top match" no matter how
      // few members there are. Below 30% the widget shows an honest empty
      // state instead of mislabeling a poor fit.
      .filter(p => p.score >= 30)
      .slice(0, 4);
    // survivors = how many profiles passed EVERY hard filter (gender +
    // stated age range) before scoring/slicing — the rail reports this
    // honestly instead of padding with out-of-range profiles (2.4).
    return { list, survivors: eligible.length, ageRangeStated };
  }, [profiles, user, serverProfile]);

  const rankedMatches = ranked.list;
  const topMatch = rankedMatches[0];
  // Completeness: ONE number on this page — the server's activation
  // percent (email 20 / location 20 / bio 20 / photo 10 / depth 15 /
  // preferences 15), the same value the banner shows.
  const serverPercent = typeof recoveryStatus?.percent === 'number' ? recoveryStatus.percent : null;
  // Phase 1.4: the server percent is the ONLY completeness number. The
  // client fallback formula is deleted as a display source — when the
  // endpoint fails, completeness stays null and the card shows "—".
  const completeness = serverPercent;
  // Real counts from the API — never fabricated figures.
  const unreadCount = conversations.reduce((n, c) => n + (c.unread_count || 0), 0);
  const activeConvos = conversations.length;

  const statCards = [
    {
      label: 'Profile Completeness',
      value: completeness === null ? '—' : completeness + '%',
      icon: User,
      color: 'var(--color-primary)',
      bg: 'var(--color-primary-subtle)',
      trend: completeness === null ? 'Complete onboarding to get started' : completeness >= 80 ? 'On track' : 'Add more details to attract better matches',
    },
    {
      label: 'Top Match Score',
      value: topMatch?.score ? topMatch.score + '%' : '—',
      icon: Flame,
      color: 'var(--color-danger)',
      bg: 'var(--color-danger-subtle)',
      trend: topMatch ? 'with ' + topMatch.displayName : 'Complete onboarding for match scores',
    },
    {
      label: 'Active Conversations',
      value: String(activeConvos),
      icon: MessageCircle,
      color: 'var(--color-success)',
      bg: 'var(--color-success-subtle)',
      trend: unreadCount > 0 ? `${unreadCount} unread message${unreadCount === 1 ? '' : 's'}` : 'No unread messages',
    },
    {
      label: 'Potential Matches',
      value: String(rankedMatches.length),
      icon: Eye,
      color: 'var(--color-accent)',
      bg: 'var(--color-accent-subtle)',
      trend: rankedMatches.length > 0 ? 'Based on your preferences' : 'Complete your profile for matches',
    },
  ];

  const [verifyMsg, setVerifyMsg] = useState('');
  const [verifySending, setVerifySending] = useState(false);
  const [verifyUrl, setVerifyUrl] = useState('');
  const resendVerification = async () => {
    setVerifySending(true);
    setVerifyMsg('');
    setVerifyUrl('');
    try {
      // Must be /api-prefixed. transport.js resolves paths against VITE_API_URL
      // (https://shiarishta.com in production), so a bare '/auth/verify/request'
      // hit the SPA fallback and returned index.html with a 200 — the resend
      // button reported success while sending no email at all.
      const res = await http.post('/api/auth/verify/request', {});
      if (res?.devMode && res?.verifyUrl) {
        setVerifyUrl(res.verifyUrl);
        setVerifyMsg('Email sending is not configured yet — use this link to verify:');
      } else if (res?.alreadyVerified) {
        setVerifyMsg('Your email is already verified.');
      } else {
        setVerifyMsg(res?.message || 'Verification email sent — check your inbox.');
      }
    } catch (e) {
      setVerifyMsg(e?.message || 'Could not send verification email.');
    } finally {
      setVerifySending(false);
    }
  };

  return (
    <Layout>
      <main className="max-w-6xl mx-auto px-4 sm:px-6 py-8 sm:py-10">
        {display.waitingInterestsBanner && waitingCount > 0 && (
          <div className="mb-6 rounded-xl px-4 py-4 flex flex-col sm:flex-row sm:items-center gap-3" style={{ background: 'var(--color-primary)' }}>
            <div className="flex-1">
              <p className="text-sm font-semibold" style={{ color: '#fff' }}>
                <Heart className="w-4 h-4 inline-block mr-1.5 -mt-0.5" />
                {waitingCount} {waitingCount === 1 ? 'person is' : 'people are'} waiting for your response
              </p>
              <p className="text-xs mt-1" style={{ color: 'rgba(255,255,255,0.85)' }}>
                They expressed interest in you. Accept to open a conversation — or pass quietly; they are never told.
              </p>
            </div>
            <Link
              to="/messages"
              className="shrink-0 px-4 py-2 rounded-lg text-sm font-semibold text-center"
              style={{ background: '#fff', color: 'var(--color-primary)' }}
            >
              Review requests
            </Link>
          </div>
        )}
        {user && user.emailVerified === false && (
          <div className="mb-6 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 flex flex-col sm:flex-row sm:items-center gap-3">
            <p className="text-sm flex-1" style={{ color: 'var(--color-ink)' }}>
              {/* Gate copy generated server-side from the gate function
                  (recoveryStatus.gates.copy.banner) — the same function
                  the API enforces, so the words cannot drift (2.2/D3). */}
              {recoveryStatus?.gates?.copy?.banner || 'Verify your email to unlock messaging and publishing. Check your inbox for the verification link.'}
              {verifyMsg && <span className="block mt-1 text-xs opacity-80">{verifyMsg}</span>}
              {verifyUrl && (
                <a href={verifyUrl} className="block mt-1 text-xs font-semibold underline break-all" style={{ color: 'var(--color-primary)' }}>
                  {verifyUrl}
                </a>
              )}
            </p>
            <div className="flex gap-2 shrink-0">
              <button
                onClick={resendVerification}
                disabled={verifySending}
                className="px-4 py-2 rounded-lg text-sm font-semibold text-white disabled:opacity-60"
                style={{ background: 'var(--color-primary)' }}
              >
                {verifySending ? 'Sending…' : 'Resend email'}
              </button>
              <Link
                to="/verify-pending"
                className="px-4 py-2 rounded-lg text-sm font-semibold text-center"
                style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }}
              >
                Change email
              </Link>
            </div>
          </div>
        )}
        {recoveryStatus && typeof recoveryStatus.percent === 'number' && !recoveryStatus.complete && (
          <div className="mb-6 rounded-xl border px-4 py-4" style={{ borderColor: 'var(--color-primary)', background: 'var(--color-primary-soft)' }}>
            <div className="flex flex-col sm:flex-row sm:items-center gap-3">
              <div className="flex-1">
                <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>
                  Your profile is {recoveryStatus.percent}% complete
                </p>
                <p className="text-sm mt-1" style={{ color: 'var(--color-ink-secondary)' }}>
                  {recoveryStatus.nextStep === 'email' && 'Verify your email to unlock messaging and publishing.'}
                  {recoveryStatus.nextStep === 'location' && 'Add your city and country — members search by location first.'}
                  {recoveryStatus.nextStep === 'bio' && 'Write a short bio — profiles with a bio get seen far more.'}
                  {recoveryStatus.nextStep === 'photo' && 'Add a photo — profiles with photos get the most interest.'}
                  {recoveryStatus.nextStep === 'depth' && 'Add more about yourself — education, work and interests help families know you.'}
                  {recoveryStatus.nextStep === 'preferences' && 'Say what you are looking for — your preferences power better matches.'}
                  {' '}Finish in 2 minutes and complete your profile.
                </p>
                <div className="mt-3 h-2 rounded-full overflow-hidden" style={{ background: 'var(--color-border)' }}>
                  <div className="h-full rounded-full" style={{ width: `${recoveryStatus.percent}%`, background: 'var(--color-primary)' }} />
                </div>
              </div>
              <Link
                to="/onboard"
                className="shrink-0 px-5 py-2.5 rounded-lg text-sm font-semibold text-white text-center"
                style={{ background: 'var(--color-primary)' }}
              >
                Finish my profile →
              </Link>
            </div>
          </div>
        )}
        {recoveryStatus && Array.isArray(recoveryStatus.checklist) && (
          <div className="card p-4 sm:p-5 mb-6">
            <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>
              {recoveryStatus.visible ? '✓ Visible in browse' : 'Not visible in browse yet'}
            </p>
            <p className="text-sm mt-1" style={{ color: 'var(--color-ink-secondary)' }}>{recoveryStatus.visibleReason}</p>
            <ul className="mt-3 grid sm:grid-cols-2 gap-x-6 gap-y-1.5">
              {recoveryStatus.checklist.map(item => (
                <li key={item.key} className="text-sm flex items-center gap-2" style={{ color: item.done ? 'var(--color-ink-secondary)' : 'var(--color-ink)' }}>
                  <span aria-hidden="true">{item.done ? '✓' : '○'}</span>{item.label}
                </li>
              ))}
            </ul>
            {recoveryStatus.trust && (
              <div className="mt-4 pt-3 border-t border-line/10">
                <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>Trust ladder</p>
                <p className="text-sm mt-1" style={{ color: 'var(--color-ink-secondary)' }}>
                  {recoveryStatus.trust.email ? '✓' : '○'} Email verified · {recoveryStatus.trust.photo ? '✓' : '○'} Photo added · {recoveryStatus.trust.isVerified ? '✓' : '○'} ID / selfie verified
                </p>
                {!recoveryStatus.trust.isVerified && (
                  <p className="text-sm mt-2" style={{ color: 'var(--color-ink-secondary)' }}>
                    Families trust verified profiles first. <Link to="/settings?tab=privacy" className="font-semibold underline">Get verified in Settings → Privacy &amp; Safety</Link> — your documents are never shown to members.
                  </p>
                )}
              </div>
            )}
          </div>
        )}
        <div className="mb-8">
          <h1 className="text-2xl sm:text-3xl font-bold" style={{ color: 'var(--color-ink)' }}>
            {firstSession ? 'Welcome' : 'Welcome back'}, {user?.displayName || 'there'}
          </h1>
          <p className="mt-1 text-sm" style={{ color: 'var(--color-ink-secondary)' }}>
            Your matchmaking journey at a glance.
          </p>
        </div>

        {loading ? (
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
            {[...Array(4)].map((_, i) => <div key={i} className="h-28 rounded-xl skeleton" />)}
          </div>
        ) : (
          <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
            {statCards.map((card, i) => (
              <motion.div
                key={card.label}
                initial={{ opacity: 0, y: 12 }}
                animate={{ opacity: 1, y: 0 }}
                transition={{ delay: i * 0.06, duration: 0.15, ease: [0.16, 1, 0.3, 1] }}
                className="card p-4 sm:p-5"
              >
                <div className="flex items-center justify-between mb-3">
                  <span className="text-xs sm:text-sm" style={{ color: 'var(--color-ink-secondary)' }}>{card.label}</span>
                  <div className="h-9 w-9 rounded-lg flex items-center justify-center" style={{ background: card.bg }}>
                    <card.icon className="w-4 h-4" style={{ color: card.color }} />
                  </div>
                </div>
                <p className="text-2xl sm:text-3xl font-bold" style={{ color: 'var(--color-ink)' }}>{card.value}</p>
                <p className="text-xs mt-1" style={{ color: 'var(--color-ink-tertiary)' }}>{card.trend}</p>
              </motion.div>
            ))}
          </div>
        )}

        {/* Photo nudge (2026-11-09): a quiet suggestion, never a requirement.
            Shown only while the member has no photo. No number is quoted:
            the live data proves no lift — 0 interests received by any real
            member, with or without a photo — so any "7x" claim would be
            invented. Publishing is never blocked by a missing photo. */}
        {serverProfile && !serverProfile.photo && (
          <div className="card p-4 sm:p-5 mb-8 flex flex-col sm:flex-row sm:items-center gap-4">
            <div className="h-11 w-11 rounded-lg flex items-center justify-center flex-shrink-0" style={{ background: 'var(--color-primary-subtle)' }}>
              <Camera className="w-5 h-5" style={{ color: 'var(--color-primary)' }} />
            </div>
            <div className="flex-1">
              <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>Add your photo — you&rsquo;re almost there</p>
              <p className="text-xs mt-0.5" style={{ color: 'var(--color-ink-secondary)' }}>A photo helps families recognise you. You choose who sees it — public, members only, or only you.</p>
            </div>
            <Link to="/settings?tab=privacy" className="btn btn-primary btn-sm flex-shrink-0">Upload a photo</Link>
          </div>
        )}

        {/* First Connections (2026-11-11): real members only — the server
            never pads these lists. "Your first connections" is ranked for
            brand-new accounts (the server returns it empty after 14 days);
            "New this week" shows the newest real joiners to everyone. */}
        <ConnectionsCard
          title="Your first connections"
          subtitle="A good place to start — beginning with members who said they welcome a first hello."
          profiles={firstConnections}
          showReason
        />
        <ConnectionsCard
          title="New this week"
          subtitle="The newest real members to join Shia Rishta."
          profiles={newThisWeek}
          showReason={false}
        />

        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
          <div className="lg:col-span-1">
            <h2 className="text-heading mb-4" style={{ color: 'var(--color-ink)' }}>Quick actions</h2>
            <div className="space-y-3">
              {[
                { to: '/profiles/', icon: Users, label: 'Browse profiles', desc: 'Discover your ideal match', color: 'var(--color-primary)', bg: 'var(--color-primary-subtle)' },
                { to: '/messages', icon: MessageCircle, label: 'Messages', desc: 'Check your conversations', color: 'var(--color-success)', bg: 'var(--color-success-subtle)' },
                { to: '/onboard', icon: Sparkles, label: 'Update profile', desc: 'Improve your match quality', color: 'var(--color-warning)', bg: 'var(--color-warning-subtle)' },
                // C1 fix: members had no way to see their own published
                // profile as others see it — the directory excludes your own
                // row by design, so without this link "is my profile live?"
                // was unanswerable. Accounts with no completed profile get an
                // onboarding route instead of a dead "Not found" UUID page.
                ...(user?.uid ? (completeness === null
                  ? [{ to: '/onboard', icon: Eye, label: 'Create my profile', desc: 'Finish setup so others can find you', color: 'var(--color-accent)', bg: 'var(--color-accent-subtle)' }]
                  : [{ to: `/profiles/${user.uid}`, icon: Eye, label: 'Preview my profile', desc: 'See exactly what others see', color: 'var(--color-accent)', bg: 'var(--color-accent-subtle)' }]) : []),
              ].map(action => {
              const ActionIcon = action.icon;
              return (
                <Link key={action.to} to={action.to} className="card card-interactive flex items-center gap-3 p-4">
                  <div className="h-10 w-10 rounded-lg flex items-center justify-center flex-shrink-0" style={{ background: action.bg }}>
                    <ActionIcon className="w-5 h-5" style={{ color: action.color }} />
                  </div>
                  <div className="flex-1 min-w-0">
                    <p className="font-medium text-sm" style={{ color: 'var(--color-ink)' }}>{action.label}</p>
                    <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>{action.desc}</p>
                  </div>
                  <ArrowRight className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-ink-tertiary)' }} />
                </Link>
              );
            })}
            </div>
          </div>

          <div className="lg:col-span-2">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-heading" style={{ color: 'var(--color-ink)' }}>Top matches for you</h2>
              <Link to="/profiles/" className="link-primary text-sm font-semibold">View all</Link>
            </div>
            {/* Phase 2.4: when fewer than a full rail of profiles survive
                the member's own hard filters, the rail SAYS SO — it never
                pads with out-of-range profiles to look fuller. */}
            {!loading && ranked.ageRangeStated && ranked.survivors < 4 && (
              <p className="text-xs mb-4" style={{ color: 'var(--color-ink-secondary)' }}>
                Only {ranked.survivors} {ranked.survivors === 1 ? 'profile matches' : 'profiles match'} your stated age range right now — we show only those, never out-of-range profiles. Widen your preferred age range in your profile to see more.
              </p>
            )}
            {loading ? (
              <div className="grid grid-cols-2 gap-4">
                {[...Array(4)].map((_, i) => <div key={i} className="h-48 rounded-xl skeleton" />)}
              </div>
            ) : rankedMatches.length > 0 ? (
              <div className="grid grid-cols-2 gap-4">
                {rankedMatches.slice(0, 4).map((p, i) => (
                  <MatchCard key={p.id} p={p} i={i} />
                ))}
              </div>
            ) : (
              <div className="rounded-2xl p-6 text-center" style={{ border: '1px dashed var(--color-border)' }}>
                <p className="text-sm font-semibold mb-1" style={{ color: 'var(--color-ink)' }}>No strong matches yet</p>
                <p className="text-xs mb-4" style={{ color: 'var(--color-ink-secondary)' }}>
                  Complete your profile for better matches, or browse everyone.
                </p>
                <Link to="/profiles/" className="link-primary text-sm font-semibold">Browse profiles</Link>
              </div>
            )}
          </div>
        </div>
      </main>
    </Layout>
  );
}
