import { Link, useParams, useNavigate } from 'react-router-dom';
import Layout from '../layouts/LandingLayout';
import { api } from '../lib/api/client';
import { analytics } from '../lib/analytics';
import { useState, useEffect, useRef } from 'react';
import { useAuth } from '../lib/auth/AuthContext';
import { useDisplaySettings } from '../lib/displaySettings';
import LoginGate from '../components/LoginGate';
import { formatCity, formatCountry, photoObjectPosition, slugifyLocation } from '../lib/format';

// Presence display lives ONLY in the messages window (Syed's clarification,
// 2026-12-17): profiles never render online status or last seen — not even
// for matches. The server still gates the profile payload's exact instant
// to matches (presenceFor), but no profile surface displays it.
import { enumLabel } from '../lib/onboardingData';
import ConfirmDialog from '../components/ConfirmDialog';
import { ShieldCheck, MapPin, Heart, MessageCircle, Bookmark, Lock, Users, Award, Sparkles, ChevronRight, HeartHandshake, Camera } from 'lucide-react';
import VerifiedBadge from '../components/VerifiedBadge';
import CompatibilityIndex from '../components/CompatibilityIndex';
import { ReportFlag } from '../components/ReportFlag';
import { blockMember, unblockMember, muteMember, unmuteMember, listMutes } from '../lib/api/safety';
import { computeCompatibility } from '../lib/compatibility';
import { apiUrl, http } from '../lib/api/transport';
import SampleProfileBadge from '../components/SampleProfileBadge';
import { whatsappShareUrl, copyProfileLink } from '../lib/shareProfile';
import { cmToFeetInches } from '../lib/height';
import { useAuthedImage } from '../lib/api/useAuthedImage';

// Photo nudge (matching batch, 2026-12-09): shown at most once per
// browser session, before a photoless member's first send. sessionStorage
// is the session boundary; private-mode failures fail open (no nudge
// bookkeeping, the send just proceeds as it always did).
const PHOTO_NUDGE_KEY = 'sr_photo_nudge_shown';
function photoNudgeShown() {
  try { return sessionStorage.getItem(PHOTO_NUDGE_KEY) === '1'; } catch { return true; }
}
function markPhotoNudgeShown() {
  try { sessionStorage.setItem(PHOTO_NUDGE_KEY, '1'); } catch { /* bookkeeping only */ }
}

// Post-send suggestion row (matching batch, 2026-12-09): one active real
// member, rendered with the same authenticated photo loading as the
// dashboard's connection rows.
function SuggestionRow({ p }) {
  const { url: photoUrl } = useAuthedImage(p.photo);
  return (
    <Link to={'/profiles/' + p.id} className="flex items-center gap-3 py-3 border-b last:border-0" style={{ borderColor: 'var(--color-border)' }}>
      {photoUrl ? (
        <img src={photoUrl} alt={p.displayName} className="w-12 h-12 rounded-full object-cover flex-shrink-0" loading="lazy" />
      ) : (
        <div className="w-12 h-12 rounded-full flex items-center justify-center font-bold select-none flex-shrink-0"
          role="img" aria-label={`${p.displayName} has not added a photo`}
          style={{ background: 'linear-gradient(160deg, #134e39 0%, #0c1220 70%)', color: 'rgba(212,175,105,0.5)' }}>
          {(p.displayName || '?').trim()[0]?.toUpperCase()}
        </div>
      )}
      <div className="flex-1 min-w-0">
        <p className="text-sm font-semibold truncate" style={{ color: 'var(--color-ink)' }}>
          {p.displayName}{p.age ? `, ${p.age}` : ''}
        </p>
        <p className="text-xs truncate" style={{ color: 'var(--color-ink-secondary)' }}>
          {[formatCity(p.city), formatCountry(p.country)].filter(Boolean).join(', ') || 'Location not set'}
        </p>
      </div>
      <ChevronRight className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-ink-tertiary)' }} />
    </Link>
  );
}

// Last seen (2026-11-11): the actual date, formatted from the raw
// lastActiveAt timestamp — no buckets. A profile not seen for over a week
// reads differently (muted) so a dead profile never looks as live as one
// seen today.

// No stock/placeholder photo is injected into the gallery. A member who hides
// their photos gets an honest "photos are private" state, never someone else's
// face standing in for theirs.

// Profile video (2026-11-10): the <video> element cannot send the bearer
// token, so the bytes are fetched through useAuthedImage (same as photos)
// and handed to the player as a blob URL. The server re-checks the photo
// tier on every request, so a video that stops being visible also stops
// playing.
function ProfileVideo({ src, name }) {
  const { url, loading } = useAuthedImage(src);
  if (loading && !url) return null;
  if (!url) return null;
  return (
    <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
      <h2 className="text-base font-semibold mb-3 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
        <Sparkles className="w-4 h-4" style={{ color: 'var(--color-accent)' }} /> Video introduction
      </h2>
      <video src={url} controls playsInline preload="metadata"
        className="w-full max-w-sm rounded-xl bg-black"
        style={{ border: '1px solid var(--color-border)' }}
        aria-label={`Video introduction from ${name || 'this member'}`} />
    </div>
  );
}

export default function Profile() {
  const { id } = useParams();
  const [profile, setProfile] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const [activePhoto, setActivePhoto] = useState(0);
  const [interestSent, setInterestSent] = useState(false);
  const [shortlisted, setShortlisted] = useState(false);
  const [interestBusy, setInterestBusy] = useState(false);
  const [messageBusy, setMessageBusy] = useState(false);
  const [actionNote, setActionNote] = useState(null);
  const [copied, setCopied] = useState(false);
  const [showLoginGate, setShowLoginGate] = useState(false);
  // Distinct from actionNote (interest/message feedback) — this drives the
  // email-verification interstitial when the server gates the profile view.
  const [verifyNote, setVerifyNote] = useState('');
  const [verifyUrl, setVerifyUrl] = useState('');
  const [verifySending, setVerifySending] = useState(false);
  const [blocked, setBlocked] = useState(false);
  const [muted, setMuted] = useState(false);
  const [muteBusy, setMuteBusy] = useState(false);
  const [blockBusy, setBlockBusy] = useState(false);
  // In-app block confirmation replaces window.confirm() (auto-dismissed by
  // automated browsers, silently cancelling the block).
  const [confirmBlock, setConfirmBlock] = useState(false);
  const { isLoggedIn, user } = useAuth();
  // Message gate, known UP FRONT (Dec 18 fix batch, item 5): messaging
  // requires a verified email (memberGates, D3), but the button used to
  // render fully enabled for an unverified viewer and only explained
  // itself in red text AFTER a click. It now follows the fixed Publish
  // button's pattern — disabled with the reason on the control — using
  // the server-generated reason from the same gates payload.
  const [viewerGates, setViewerGates] = useState(null);
  useEffect(() => {
    if (!isLoggedIn || user?.emailVerified !== false) return;
    let cancelled = false;
    http.get('/api/users/me/completeness')
      .then(r => { if (!cancelled && r?.gates) setViewerGates(r.gates); })
      .catch(() => { /* fallback reason below — same substance */ });
    return () => { cancelled = true; };
  }, [isLoggedIn, user?.emailVerified]);
  const messageBlocked = Boolean(isLoggedIn && user?.emailVerified === false);
  const messageBlockReason = viewerGates?.messageBlockReason || 'Verify your email to message a match.';
  // The viewer is the owner when the signed-in uid is the profile id
  // (profiles are keyed by user id). The server sends no isOwner flag.
  const isOwner = Boolean(isLoggedIn && user?.uid && profile && String(user.uid) === String(profile.id || id));
  const navigate = useNavigate();
  // Matching batch (2026-12-09): panel flags for the photo nudge and
  // the post-send suggestions (both default on, panel-switchable).
  const display = useDisplaySettings();
  const [showPhotoNudge, setShowPhotoNudge] = useState(false);
  // Interest confirmation (2026-12-15): every send ends with an explicit
  // confirmation step before the API call — see handleInterest below.
  const [showInterestConfirm, setShowInterestConfirm] = useState(false);
  const [suggestions, setSuggestions] = useState([]);
  const ownProfileRef = useRef(null);

  // The viewer's own profile, fetched lazily and cached for the page:
  // the photo nudge (do I have a photo?) and the suggestions (the
  // recommendation gender rule) both read it. A failure resolves to
  // null and every consumer fails open — the send itself never
  // depends on this fetch.
  const getOwnProfile = async () => {
    if (ownProfileRef.current) return ownProfileRef.current;
    try {
      const me = await api.getProfile('me');
      ownProfileRef.current = me;
      return me;
    } catch { return null; }
  };

  // Post-send steering (matching batch, 2026-12-09; admin toggle
  // active_suggestions_enabled, default on): after a send, suggest up
  // to three REAL members — the recently-active endpoint is real-only
  // server-side — who fit the recommendation gender rule, were active
  // in the last 7 days, and have not already been contacted (the
  // endpoint now carries the viewer's interest state). Every filter
  // fails closed, mirroring lib/recommendation_gender.php: an
  // unconfirmed signal means no suggestion, never a guess.
  const loadSuggestions = async () => {
    if (!display.activeSuggestions) return;
    try {
      const [rows, me] = await Promise.all([api.getRecentlyActive(), getOwnProfile()]);
      if (!me) return;
      const norm = (v) => { const s = String(v ?? '').trim().toLowerCase(); return s === 'male' || s === 'female' ? s : ''; };
      const own = norm(me.gender);
      const seeking = norm(me.seekingGender || me.seeking_gender);
      const opposite = own ? (own === 'male' ? 'female' : 'male') : '';
      let target = '';
      if (own && seeking) target = seeking === opposite ? seeking : '';
      else target = seeking || opposite;
      if (!target) return;
      const weekAgo = Date.now() - 7 * 86400 * 1000;
      const picks = (Array.isArray(rows) ? rows : [])
        .filter((p) => String(p.id) !== String(id))
        .filter((p) => norm(p.gender) === target)
        .filter((p) => !p.interestSent)
        .filter((p) => {
          const t = p.lastActiveAt ? Date.parse(p.lastActiveAt) : NaN;
          return Number.isFinite(t) && t >= weekAgo;
        })
        .slice(0, 3);
      setSuggestions(picks);
    } catch { /* suggestions are a bonus — a failure changes nothing */ }
  };

  // Interest + messaging: the server enforces the nikah-first rule — a
  // conversation only opens once interest is mutual. Tapping Message without
  // mutual interest sends the interest automatically, so one tap always moves
  // the introduction forward and never dead-ends.
  const doSendInterest = async () => {
    if (interestSent || interestBusy) return;
    setInterestBusy(true);
    try {
      await api.expressInterest(id);
      setInterestSent(true);
      analytics.track('interest_sent', { id });
      setActionNote({ ok: true, text: 'Interest sent — messaging unlocks if they send one back.' });
      loadSuggestions();
    } catch (e) {
      setActionNote({ ok: false, text: e.message || 'Could not send interest.' });
    } finally {
      setInterestBusy(false);
    }
  };

  const handleInterest = async () => {
    if (!isLoggedIn) { setShowLoginGate(true); return; }
    if (interestSent || interestBusy) return;
    // Photo nudge (matching batch, 2026-12-09; admin toggle
    // photo_nudge_enabled, default on): a member with no photo of
    // their own is told ONCE per session, before their first send,
    // that profiles with a photo get far more responses — then they
    // choose: add one, or send anyway. "Add a photo" cancels the flow
    // as before; "Send anyway" now leads to the confirmation step
    // below rather than sending immediately. Any failure in the check
    // falls through to the confirmation step.
    if (display.photoNudge && !isOwner && !photoNudgeShown()) {
      const me = await getOwnProfile();
      if (me && !me.photo) {
        markPhotoNudgeShown();
        setShowPhotoNudge(true);
        return;
      }
    }
    // Confirmation step (2026-12-15): EVERY send — nudge or not — ends
    // here. Only the confirmation panel's Confirm button calls
    // doSendInterest(), which is the only path to the interest API
    // from this button.
    setShowInterestConfirm(true);
  };

  const handleMessage = async () => {
    if (!isLoggedIn) { setShowLoginGate(true); return; }
    if (messageBusy) return;
    setMessageBusy(true);
    try {
      const { id: cid } = await api.startConversation(id);
      navigate(`/messages?c=${cid}`);
    } catch (e) {
      const msg = e.message || '';
      if (/interest/i.test(msg)) {
        try {
          if (!interestSent) await api.expressInterest(id);
          setInterestSent(true);
          analytics.track('interest_sent', { id, via: 'message_gate' });
          setActionNote({ ok: true, text: 'We sent your interest — messaging unlocks when they accept.' });
          loadSuggestions();
        } catch {
          setActionNote({ ok: false, text: msg });
        }
      } else {
        setActionNote({ ok: false, text: msg || 'Could not start the conversation.' });
      }
    } finally {
      setMessageBusy(false);
    }
  };

  // Block / unblock — the server enforces the block both ways (profile hidden,
  // messaging disabled). Blocking is immediate; unblock restores access.
  const handleBlockToggle = async () => {
    if (!isLoggedIn) { setShowLoginGate(true); return; }
    if (blockBusy) return;
    // Blocking is destructive — confirm in-app. Unblocking is safe, no prompt.
    if (!blocked) { setConfirmBlock(true); return; }
    setBlockBusy(true);
    try {
      if (blocked) {
        await unblockMember(String(profile.id || id));
        setBlocked(false);
        setActionNote({ ok: true, text: `You unblocked ${profile.displayName}.` });
      } else {
        await blockMember(String(profile.id || id));
        setBlocked(true);
        setActionNote({ ok: true, text: `${profile.displayName} is blocked — you won't see each other and messaging is off.` });
      }
    } catch (e) {
      setActionNote({ ok: false, text: e.message || 'Could not update the block.' });
    } finally {
      setBlockBusy(false);
    }
  };

  // Mute toggle (2026-11-15, Batch A): silent and one-way — no confirm
  // (it harms nobody), immediate effect on my browse + notifications.
  const handleMuteToggle = async () => {
    if (muteBusy) return;
    setMuteBusy(true);
    try {
      if (muted) {
        await unmuteMember(String(profile.id || id));
        setMuted(false);
        setActionNote({ ok: true, text: `You unmuted ${profile.displayName}. They will appear in your browse again.` });
      } else {
        await muteMember(String(profile.id || id));
        setMuted(true);
        setActionNote({ ok: true, text: `${profile.displayName} is muted — they will no longer appear in your browse or notify you. They are not told.` });
      }
    } catch (e) {
      setActionNote({ ok: false, text: e.message || 'Could not update the mute.' });
    } finally {
      setMuteBusy(false);
    }
  };

  useEffect(() => {
    if (!id) return;
    setLoading(true);
    setError(null);
    // Matching batch: per-profile surfaces reset on navigation.
    setSuggestions([]);
    setShowPhotoNudge(false);
    setShowInterestConfirm(false);
    api.getProfile(id)
      .then(p => {
        // Only real photos. If the server sent none (locked or not yet set),
        // the gallery is empty and we render an honest placeholder instead.
        const gallery = [p.photo].filter(Boolean);
        // The API returns "what I'm looking for" as `expectations`; the
        // page reads `lookingFor`. Without this mapping the Looking-for
        // section never rendered in remote mode even though the answer was
        // collected and stored (2026-11-09).
        setProfile({ ...p, lookingFor: p.expectations ?? p.lookingFor, gallery });
        // Restore interest state from the server so it survives reloads.
        setInterestSent(!!p.interestSent);
        // Mute state (2026-11-15, Batch A): restore from my muted list.
        listMutes().then((rows) => {
          if (rows.some((r) => String(r.id) === String(p.id || id))) setMuted(true);
        }).catch(() => { /* mute state is best-effort */ });
        analytics.track('profile_viewed', { id });
      })
      .catch((e) => {
        // Three genuinely different failures used to collapse into one
        // "Not found" screen. Telling an unverified member that a profile
        // "doesn't exist" is simply false — it does exist, the email gate is
        // what is blocking the view — and on a privacy product it reads as a
        // dead end with no way forward.
        if (e?.status === 403 && e?.payload?.emailVerificationRequired) {
          setError({ kind: 'verify' });
        } else if (e?.status === 404) {
          setError({ kind: 'notfound' });
        } else {
          setError({ kind: 'unavailable' });
        }
      })
      .finally(() => { setLoading(false); setActivePhoto(0); });
  }, [id]);

  const resendVerification = async () => {
    setVerifySending(true);
    setVerifyNote('');
    setVerifyUrl('');
    try {
      const res = await http.post('/api/auth/verify/request', {});
      if (res?.devMode && res?.verifyUrl) {
        setVerifyUrl(res.verifyUrl);
        setVerifyNote('Email sending is not configured yet — use this link to verify:');
      } else if (res?.alreadyVerified) {
        setVerifyNote('Your email is already verified — reload this page.');
      } else {
        setVerifyNote(res?.message || 'Verification email sent — check your inbox.');
      }
    } catch (e) {
      setVerifyNote(e?.message || 'Could not send the verification email. Try again shortly.');
    } finally {
      setVerifySending(false);
    }
  };

  const compat = profile ? computeCompatibility(profile) : null;
  if (loading) return (<Layout><main className="max-w-5xl mx-auto px-6 py-10"><div className="aspect-[3/4] rounded-2xl skeleton" style={{ maxWidth: '340px' }} /></main></Layout>);
  if (error?.kind === 'verify') return (
    <Layout><main className="max-w-3xl mx-auto px-6 py-16"><div className="empty-state">
      <div className="empty-state-icon"><ShieldCheck className="w-16 h-16" /></div>
      <h1 className="empty-state-title">Verify your email to view this profile</h1>
      <p className="empty-state-text">
        This profile exists. We ask every member to confirm their email before
        opening full profiles and messaging, so no one can browse people who
        never verified. It takes one click — the link is already in your inbox.
      </p>
      <div className="mt-5 flex flex-wrap items-center justify-center gap-3">
        <button type="button" className="button primary inline-flex" onClick={resendVerification} disabled={verifySending}>
          {verifySending ? 'Sending…' : 'Resend verification email'}
        </button>
        <Link to="/settings" className="button inline-flex">Account settings</Link>
      </div>
      {verifyNote && <p className="mt-4 text-sm" style={{ color: 'var(--color-ink-secondary)' }}>{verifyNote}</p>}
      {verifyUrl && (
        <p className="mt-3 text-sm">
          <a href={verifyUrl} style={{ color: 'var(--color-primary)' }}>Open the verification link</a>
        </p>
      )}
    </div></main></Layout>
  );

  if (error?.kind === 'unavailable') return (
    <Layout><main className="max-w-3xl mx-auto px-6 py-16"><div className="empty-state">
      <div className="empty-state-icon"><Users className="w-16 h-16" /></div>
      <h1 className="empty-state-title">We couldn't load this profile</h1>
      <p className="empty-state-text">
        Something went wrong on our side — this isn't a missing profile. Please
        try again, and if it keeps happening let us know.
      </p>
      <Link to="/profiles/" className="button primary mt-4 inline-flex">Back to profiles</Link>
    </div></main></Layout>
  );

  if (error || !profile) return (<Layout><main className="max-w-4xl mx-auto px-6 py-10"><div className="empty-state"><div className="empty-state-icon"><Users className="w-16 h-16" /></div><h1 className="empty-state-title">Not found</h1><p className="empty-state-text">The profile you're looking for doesn't exist or may be private.</p><Link to="/profiles/" className="button primary mt-4 inline-flex">Browse Profiles</Link></div></main></Layout>);

  const isGuardianManaged = profile.managementMode === 'guardian' || profile.guardian;

  return (
    <Layout>
      <main className="max-w-5xl mx-auto px-4 sm:px-6 py-6 sm:py-10">
        <nav aria-label="Breadcrumb" className="flex items-center gap-1.5 text-sm mb-5" style={{ color: 'var(--color-ink-faint)' }}>
          <Link to="/" className="hover:underline">Home</Link>
          <ChevronRight className="w-3.5 h-3.5" aria-hidden="true" />
          <Link to="/profiles/" className="hover:underline">Profiles</Link>
          <ChevronRight className="w-3.5 h-3.5" aria-hidden="true" />
          <span aria-current="page" style={{ color: 'var(--color-ink-secondary)' }}>{profile.displayName}</span>
        </nav>
        <div className="grid grid-cols-1 lg:grid-cols-[340px_1fr] gap-6 lg:gap-8">
          <div className="space-y-4 lg:sticky lg:top-24 self-start">
            <div className="rounded-2xl overflow-hidden shadow-lg" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
              <div className="aspect-[3/4] relative" style={{ background: 'var(--color-surface)' }}>
                 {(profile.gallery || []).length > 0 ? (
                  <img src={apiUrl((profile.gallery || [])[activePhoto])} alt={profile.displayName} className="w-full h-full object-cover" style={{ objectPosition: photoObjectPosition(profile) }} onError={e => { e.currentTarget.style.display = 'none'; }} />
                 ) : profile.photosLocked && profile.photoBlur ? (
                  /* Blurred real photo (2026-11-29, Shaadi-style): the
                     server-generated derivative fills the frame — the
                     person is visibly there, no detail survives — with
                     the private note over a bottom scrim. */
                  <>
                    <img src={apiUrl(profile.photoBlur)} alt="" aria-hidden="true" className="w-full h-full object-cover" style={{ objectPosition: photoObjectPosition(profile), filter: 'blur(6px) saturate(1.05)', transform: 'scale(1.05)' }} onError={e => { e.currentTarget.style.display = 'none'; }} />
                    <div className="absolute inset-x-0 bottom-0 p-4 pt-10 text-center" style={{ background: 'linear-gradient(to top, rgba(6,20,15,0.78), transparent)' }}>
                      <p className="text-sm font-medium text-white">Photos are private</p>
                      <p className="text-xs leading-relaxed" style={{ color: 'rgba(255,255,255,0.82)' }}>
                        This member keeps their photos private until they choose to share.
                      </p>
                    </div>
                  </>
                 ) : (
                  /* No photo to show. Never substitute a stock face here — that
                     misrepresents the member and puts a stranger's likeness on
                     their profile. An honest "private" state is correct. */
                  <div className="w-full h-full flex flex-col items-center justify-center gap-2 text-center px-6" role="img" aria-label={profile.photosLocked ? `Photos of ${profile.displayName} are private` : `${profile.displayName} has not added a photo`}>
                    <Lock className="w-7 h-7" style={{ color: 'var(--color-ink-tertiary)' }} aria-hidden="true" />
                    <p className="text-sm font-medium" style={{ color: 'var(--color-ink-secondary)' }}>
                      {profile.photosLocked ? 'Photos are private' : 'No photo yet'}
                    </p>
                    {profile.photosLocked && (
                      <p className="text-xs leading-relaxed" style={{ color: 'var(--color-ink-tertiary)' }}>
                        This member keeps their photos private until they choose to share.
                      </p>
                    )}
                    {/* Photo nudge (2026-11-09): owner-only, and only when the
                        owner has no photo at all. Other viewers see the plain
                        "No photo yet" state above — never a prompt to fix
                        someone else's profile. */}
                    {isOwner && !profile.photosLocked && (
                      <p className="text-xs leading-relaxed" style={{ color: 'var(--color-ink-tertiary)' }}>
                        Members see a lock icon here — <Link to="/settings?tab=privacy" className="underline font-medium" style={{ color: 'var(--color-primary)' }}>add a photo to be recognised</Link>. Optional, and you choose who sees it.
                      </p>
                    )}
                  </div>
                 )}
                <VerifiedBadge verifiedKind={profile.verified_kind} variant="pill" className="absolute top-2 right-2 z-[2]" />
                {profile.photosLocked && (<div className="float-card-lock"><div className="float-card-lock-inner"><Lock className="w-4 h-4" /> Private</div></div>)}
              </div>
              {(profile.gallery || []).length > 1 && (
                <div className="flex gap-2 p-3">
                   {(profile.gallery || []).map((photo, i) => (<button key={i} onClick={() => setActivePhoto(i)} aria-label={`View photo ${i + 1} of ${profile.displayName}`} className="flex-1 aspect-square rounded-lg overflow-hidden" style={{ outline: i === activePhoto ? '2px solid var(--color-primary)' : 'none', opacity: i === activePhoto ? 1 : 0.6 }}><img src={apiUrl(photo)} alt="" className="w-full h-full object-cover" style={{ objectPosition: photoObjectPosition(profile) }} loading="lazy" decoding="async" onError={e => { e.currentTarget.style.display = 'none'; }} /></button>))}
                </div>
              )}
            </div>
            {/* Shortlisting, blocking and reporting are all acts toward a person. None of
                them are meaningful against a sample profile, and a "Block this
                member" button on an example would invite a safety report we
                cannot act on. */}
            {profile.isDemo !== true && (
              <button onClick={() => setShortlisted(!shortlisted)} className="w-full button flex items-center justify-center gap-2 py-2.5 font-semibold text-sm" style={{ background: shortlisted ? 'var(--color-primary)' : 'var(--color-elevated)', color: shortlisted ? '#fff' : 'var(--color-ink)', border: '1px solid var(--color-border)' }}>
                <Bookmark className="w-4 h-4" style={{ fill: shortlisted ? '#fff' : 'none' }} /> {shortlisted ? 'Shortlisted' : 'Shortlist'}
              </button>
            )}
          </div>
          <div className="space-y-5">
{/* A sample profile reads exactly like a real one on this page, so it
                states its nature above everything else and the contact actions
                below are replaced — there is nobody at the other end. */}
            {profile.isDemo === true && (
              <div
                className="p-5 rounded-2xl"
                style={{ background: 'rgba(212,175,105,0.08)', border: '1px solid rgba(212,175,105,0.4)' }}
                role="note"
              >
                <SampleProfileBadge className="mb-3" />
                <h2 className="text-lg font-bold" style={{ color: 'var(--color-ink)' }}>
                  This is an example, not a person
                </h2>
                <p className="text-sm leading-relaxed mt-1.5" style={{ color: 'var(--color-ink-secondary)' }}>
                  We wrote this profile to show what a complete one looks like — the
                  detail on faith practice, expectations and family that makes a real
                  introduction easier. There is no member behind it, so you cannot
                  send it a message. Browsing and filtering stay open to everyone;
                  messaging opens between real members once interest is mutual.
                </p>
                <Link to="/onboard" className="btn btn-primary mt-4 inline-flex items-center gap-2">
                  Create your own profile
                </Link>
              </div>
            )}

            <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
              <div className="flex items-start justify-between gap-4 flex-wrap">
                <div>
                  <h1 className="text-2xl font-bold flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                    {profile.displayName}{profile.age ? `, ${profile.age}` : ''}
                    <VerifiedBadge verifiedKind={profile.verified_kind} iconClassName="w-5 h-5" />
                  </h1>
                  <p className="text-[15px] mt-1.5 flex items-center gap-2" style={{ color: 'var(--color-ink-secondary)' }}>
                    <MapPin className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-primary)' }} />
                    {profile.city || profile.country ? (
                      <span>
                        {profile.city ? (
                          <Link
                            to={`/city/${slugifyLocation(profile.city)}`}
                            className="underline decoration-dotted underline-offset-2 font-semibold px-1 py-1 -mx-1"
                            style={{ color: 'var(--color-primary)' }}
                          >
                            {formatCity(profile.city)}
                          </Link>
                        ) : null}
                        {profile.city && profile.country ? <span style={{ color: 'var(--color-ink-tertiary)' }}>{' · '}</span> : null}
                        {profile.country ? (
                          <Link
                            to={`/country/${slugifyLocation(profile.country)}`}
                            className="underline decoration-dotted underline-offset-2 px-1 py-1 -mx-1"
                            style={{ color: 'var(--color-ink-secondary)' }}
                          >
                            {formatCountry(profile.country)}
                          </Link>
                        ) : null}
                      </span>
                    ) : (
                      <span style={{ color: 'var(--color-ink-tertiary)' }}>Location not set</span>
                    )}
                  </p>
                </div>
                {/* Action row wraps and stacks full-width on phones (2026-11-09,
                    P0 batch): four ~110px buttons in a 318px column overflowed
                    and cut "Copy link" off the edge, untappable. */}
                <div className="flex flex-wrap gap-2">
                  {profile.isDemo === true ? (
                    <span className="text-xs px-3 py-2 rounded-lg flex items-center gap-1.5 w-full sm:w-auto justify-center" style={{ background: 'var(--color-surface)', color: 'var(--color-ink-tertiary)', border: '1px solid var(--color-border)' }}>
                      Example profile — not contactable
                    </span>
                  ) : (
                    <button onClick={handleInterest} disabled={interestBusy} aria-label="Send interest" className="button primary px-4 py-2 text-sm font-semibold flex items-center justify-center gap-1.5 w-full sm:w-auto">
                      <Heart className="w-4 h-4" style={{ fill: interestSent ? '#fff' : 'none' }} /> {interestSent ? 'Interest sent' : 'Send interest'}
                    </button>
                  )}
                  {profile.isDemo !== true && (
                    <button onClick={handleMessage} disabled={messageBusy || messageBlocked} title={messageBlocked ? messageBlockReason : undefined} className="button px-4 py-2 text-sm font-semibold flex items-center justify-center gap-1.5 w-full sm:w-auto disabled:opacity-60" style={{ background: 'var(--color-elevated)', color: 'var(--color-ink)', border: '1px solid var(--color-border)' }}>
                      <MessageCircle className="w-4 h-4" /> Message
                    </button>
                  )}
                  {/* Share — link only, never the photo or bio. WhatsApp opens
                      with a pre-written message; Copy link gives "Copied"
                      feedback. No login gate: sharing is just opening a link.
                      Skipped for sample profiles. */}
                  {profile.isDemo !== true && (
                    <a href={whatsappShareUrl(profile)} target="_blank" rel="noreferrer" className="button px-4 py-2 text-sm font-semibold flex items-center justify-center gap-1.5 w-full sm:w-auto" style={{ background: 'var(--color-elevated)', color: 'var(--color-ink)', border: '1px solid var(--color-border)' }}>
                      <MessageCircle className="w-4 h-4" style={{ color: 'var(--color-primary)' }} /> WhatsApp
                    </a>
                  )}
                  {profile.isDemo !== true && (
                    <button
                      onClick={async () => {
                        const ok = await copyProfileLink(profile);
                        if (ok) { setCopied(true); setTimeout(() => setCopied(false), 2500); }
                      }}
                      className="button px-4 py-2 text-sm font-semibold flex items-center justify-center gap-1.5 w-full sm:w-auto whitespace-nowrap"
                      style={{ background: 'var(--color-elevated)', color: 'var(--color-ink)', border: '1px solid var(--color-border)' }}
                    >
                      {copied ? 'Copied' : 'Copy link'}
                    </button>
                  )}
                </div>
              </div>
              {messageBlocked && !isOwner && (
                <p className="text-xs mt-3" style={{ color: 'var(--color-ink-secondary)' }}>{messageBlockReason}</p>
              )}
              {actionNote && <p className="text-xs mt-3" style={{ color: actionNote.ok ? 'var(--color-primary)' : 'var(--color-danger, #c0392b)' }}>{actionNote.text}</p>}
              {showPhotoNudge && (
                <div className="mt-4 p-4 rounded-xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }} role="dialog" aria-label="Add a photo before sending">
                  <p className="text-sm font-semibold flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                    <Camera className="w-4 h-4" style={{ color: 'var(--color-primary)' }} /> Before you send —
                  </p>
                  <p className="text-sm mt-1" style={{ color: 'var(--color-ink-secondary)' }}>
                    Profiles with a photo get far more responses. You don&rsquo;t have one yet — add one now, or send as you are.
                  </p>
                  <div className="flex flex-wrap gap-2 mt-3">
                    <Link to="/settings?tab=privacy" className="button primary px-4 py-2 text-sm font-semibold">Add a photo</Link>
                    <button
                      onClick={() => { setShowPhotoNudge(false); setShowInterestConfirm(true); }}
                      className="button px-4 py-2 text-sm font-semibold"
                      style={{ background: 'var(--color-elevated)', color: 'var(--color-ink)', border: '1px solid var(--color-border)' }}
                    >
                      Send anyway
                    </button>
                  </div>
                </div>
              )}
              {showInterestConfirm && !interestSent && (
                <div className="mt-4 p-4 rounded-xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }} role="dialog" aria-label="Confirm sending interest">
                  <p className="text-sm font-semibold flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                    <Heart className="w-4 h-4" style={{ color: 'var(--color-primary)' }} /> Send interest to {profile.displayName}?
                  </p>
                  <p className="text-sm mt-1" style={{ color: 'var(--color-ink-secondary)' }}>
                    They&rsquo;ll be notified by email.
                  </p>
                  <div className="flex flex-wrap gap-2 mt-3">
                    <button
                      onClick={() => { setShowInterestConfirm(false); doSendInterest(); }}
                      disabled={interestBusy}
                      className="button primary px-4 py-2 text-sm font-semibold"
                    >
                      {interestBusy ? 'Sending…' : 'Confirm'}
                    </button>
                    <button
                      onClick={() => setShowInterestConfirm(false)}
                      disabled={interestBusy}
                      className="button px-4 py-2 text-sm font-semibold"
                      style={{ background: 'var(--color-elevated)', color: 'var(--color-ink)', border: '1px solid var(--color-border)' }}
                    >
                      Cancel
                    </button>
                  </div>
                </div>
              )}
            </div>
            {interestSent && suggestions.length > 0 && (
              <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                <h2 className="text-base font-semibold mb-1 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                  <Sparkles className="w-4 h-4" style={{ color: 'var(--color-accent)' }} /> More members active this week
                </h2>
                <p className="text-xs mb-1" style={{ color: 'var(--color-ink-secondary)' }}>
                  Real members who were recently active and match who you are looking for.
                </p>
                <div>
                  {suggestions.map((p) => <SuggestionRow key={p.id} p={p} />)}
                </div>
              </div>
            )}
            {profile.bio && (
              <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                <h2 className="text-base font-semibold mb-2 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                  <Sparkles className="w-4 h-4" style={{ color: 'var(--color-accent)' }} /> About
                </h2>
                <p className="text-sm leading-relaxed" style={{ color: 'var(--color-ink-secondary)' }}>{profile.bio}</p>
              </div>
            )}

            <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
              <h2 className="text-base font-semibold mb-3 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                <Sparkles className="w-4 h-4" style={{ color: 'var(--color-accent)' }} /> Profile at a glance
              </h2>
              <div className="grid grid-cols-2 sm:grid-cols-3 gap-3">
                {[
                  { label: 'Religiosity', value: enumLabel(profile.religiosity) },
                  { label: 'Prayer', value: profile.prayer },
                  { label: 'Sect', value: profile.sect },
                  { label: "Marja'", value: profile.marja },
                  { label: 'Lifestyle', value: enumLabel(profile.halalLifestyle) },
                  { label: 'Education', value: profile.educationLevel },
                  { label: 'Ethnicity', value: profile.subEthnicity ? `${profile.ethnicity} / ${profile.subEthnicity}` : profile.ethnicity },
                  { label: 'Marital status', value: enumLabel(profile.maritalStatus) },
                  { label: 'Children', value: profile.children },
                  { label: 'Intentions', value: enumLabel(profile.intentions) },
                  // Fields the profile already collects but the page never
                  // showed (2026-11-09). Only rows with a value render.
                  { label: 'Gender', value: profile.gender ? enumLabel(profile.gender) : null },
                  { label: 'Height', value: cmToFeetInches(profile.heightCm) },
                  { label: 'Seeking', value: profile.seekingGender ? enumLabel(profile.seekingGender) : null },
                  { label: 'Diet', value: enumLabel(profile.diet) },
                  { label: 'Modesty', value: enumLabel(profile.modesty) },
                  { label: 'Languages', value: profile.languages },
                  { label: 'Citizenship', value: profile.citizenships },
                  { label: 'Income range', value: profile.incomeRange },
                  { label: 'Nikah timeline', value: enumLabel(profile.timeline) },
                  { label: 'Relocation', value: enumLabel(profile.relocation) },
                  { label: 'Family involvement', value: enumLabel(profile.familyInvolvement) },
                  { label: 'Children plans', value: enumLabel(profile.childrenPlans) },
                  // Profile depth (2026-11-10): education detail, employer,
                  // residency, build, hobbies, convert status — only rows
                  // with a value render. Last seen is a fact, not a detail:
                  // a date over a week old renders muted so a dead profile
                  // looks different from a live one.
                  { label: 'Field of study', value: profile.educationField },
                  { label: 'Institution', value: profile.educationInstitution },
                  { label: 'Employer', value: profile.employer },
                  { label: 'Residency status', value: enumLabel(profile.residencyStatus) },
                  { label: 'Build', value: enumLabel(profile.build) },
                  { label: 'Hobbies', value: profile.hobbies },
                  { label: 'Muslim background', value: enumLabel(profile.convertStatus) },
                  { label: 'Last seen', value: null },
                ].filter(item => item.value).map(item => (
                  <div key={item.label} className="p-3 rounded-xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
                    <p className="text-[11px] uppercase tracking-wider font-bold mb-0.5" style={{ color: 'var(--color-ink-faint)' }}>{item.label}</p>
                    <p className="text-sm font-medium" style={{ color: item.muted ? 'var(--color-ink-faint)' : 'var(--color-ink)' }}>{item.value}</p>
                  </div>
                ))}
              </div>
            </div>

            {/* Partner preferences (2026-11-10): what this member is looking
                for, in their own words — only when any of it is set. */}
            {(profile.prefAgeMin != null || profile.prefAgeMax != null || profile.prefHeightMinCm != null || profile.prefHeightMaxCm != null || profile.prefEducation || profile.prefLocation || profile.prefMustHaves) && (
              <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                <h2 className="text-base font-semibold mb-3 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                  <HeartHandshake className="w-4 h-4" style={{ color: 'var(--color-accent)' }} /> What they are looking for
                </h2>
                <div className="grid grid-cols-2 sm:grid-cols-3 gap-3">
                  {[
                    { label: 'Age range', value: (profile.prefAgeMin != null || profile.prefAgeMax != null) ? `${profile.prefAgeMin ?? '—'} – ${profile.prefAgeMax ?? '—'}` : null },
                    { label: 'Height range', value: (profile.prefHeightMinCm != null || profile.prefHeightMaxCm != null) ? `${profile.prefHeightMinCm != null ? cmToFeetInches(profile.prefHeightMinCm) : '—'} – ${profile.prefHeightMaxCm != null ? cmToFeetInches(profile.prefHeightMaxCm) : '—'}` : null },
                    { label: 'Education', value: profile.prefEducation },
                    { label: 'Location', value: profile.prefLocation },
                    { label: 'Must-haves', value: profile.prefMustHaves },
                  ].filter(item => item.value).map(item => (
                    <div key={item.label} className="p-3 rounded-xl" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
                      <p className="text-[11px] uppercase tracking-wider font-bold mb-0.5" style={{ color: 'var(--color-ink-faint)' }}>{item.label}</p>
                      <p className="text-sm font-medium" style={{ color: 'var(--color-ink)' }}>{item.value}</p>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {/* Profile video (2026-11-10): a short introduction, served
                through the same tier gate as the photo — profile.video is
                null unless the viewer is entitled to watch it. */}
            {profile.video && <ProfileVideo src={profile.video} name={profile.displayName} />}

            {profile.lookingFor && (
              <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                <h2 className="text-base font-semibold mb-2 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                  <Sparkles className="w-4 h-4" style={{ color: 'var(--color-warning)' }} /> Looking for
                </h2>
                <p className="text-sm leading-relaxed" style={{ color: 'var(--color-ink-secondary)' }}>{profile.lookingFor}</p>
              </div>
            )}

            {compat ? (
              <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                <h2 className="text-base font-semibold mb-3 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                  <Heart className="w-4 h-4" style={{ color: 'var(--color-primary)' }} /> Compatibility
                </h2>
                <CompatibilityIndex profile={profile} />
              </div>
            ) : (
              <div className="p-5 rounded-2xl" style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}>
                <h2 className="text-base font-semibold mb-2 flex items-center gap-2" style={{ color: 'var(--color-ink)' }}>
                  <Heart className="w-4 h-4" style={{ color: 'var(--color-primary)' }} /> Compatibility
                </h2>
                <p className="text-sm" style={{ color: 'var(--color-ink-secondary)' }}>
                  Complete your profile (especially sect and what you're seeking) to see your compatibility score with this member.
                </p>
                <Link to="/onboard" className="btn btn-primary btn-sm mt-3">Complete my profile</Link>
              </div>
            )}

            {isGuardianManaged && (
              <div className="p-4 rounded-xl flex items-start gap-3" style={{ background: 'var(--color-primary-subtle)', border: '1px solid var(--color-border)' }}>
                <div className="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0" style={{ background: 'var(--color-primary)', color: '#fff' }}>
                  <Users className="w-4 h-4" />
                </div>
                <div>
                  <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>Wali / guardian managed</p>
                  <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>Family-involved matchmaking with chaperone support</p>
                </div>
              </div>
            )}

            {/* Matchmaker-uploaded (2026-11-09): an admin-approved submission
                with no member behind it yet. The claim flow already exists
                elsewhere; this box only says what the profile is. */}
            {profile.isMatchmaker === true && (
              <div className="p-4 rounded-xl flex items-start gap-3" style={{ background: 'var(--color-primary-subtle)', border: '1px solid var(--color-border)' }}>
                <div className="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0" style={{ background: 'var(--color-primary)', color: '#fff' }}>
                  <HeartHandshake className="w-4 h-4" />
                </div>
                <div>
                  <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>Uploaded by a matchmaker</p>
                  <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>Submitted by a matchmaker and not yet claimed by the member.</p>
                </div>
              </div>
            )}

            {/* Open to introductions (2026-11-11): the member turned this
                on themselves in Settings — they welcome a first interest
                from new members, who see them among their first suggested
                connections. */}
            {profile.openToIntroductions === true && (
              <div className="p-4 rounded-xl flex items-start gap-3" style={{ background: 'var(--color-primary-subtle)', border: '1px solid var(--color-border)' }}>
                <div className="w-9 h-9 rounded-lg flex items-center justify-center flex-shrink-0" style={{ background: 'var(--color-primary)', color: '#fff' }}>
                  <HeartHandshake className="w-4 h-4" />
                </div>
                <div>
                  <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>Open to introductions</p>
                  <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>This member has said they welcome a first interest from new members.</p>
                </div>
              </div>
            )}

            <div className="p-4 rounded-xl flex items-center gap-3" style={{ background: 'var(--color-primary-subtle)', border: '1px solid var(--color-border)' }}>
              <Award className="w-5 h-5 flex-shrink-0" style={{ color: 'var(--color-primary)' }} />
              <p className="text-xs" style={{ color: 'var(--color-ink-secondary)' }}>
                <strong style={{ color: 'var(--color-ink)' }}>Verified & intentional:</strong> Complete profiles get 4× more meaningful connections.
              </p>
            </div>
          </div>
        </div>
        {/* ── Safety, at the bottom (2026-10-24) ──────────────────────────────
            Blocking and reporting used to sit at the top of the page, under the
            photo — the first thing a visitor saw, before they'd even read the
            profile. Safety actions belong at the end: read the person first,
            then decide. Shortlisting stays at the top (it's a positive act);
            blocking/reporting move here. Same behaviour, same confirm dialog,
            just out of the way until needed. Not shown for sample profiles —
            there is nobody at the other end to block or report. */}
        {profile.isDemo !== true && (
          <section aria-label="Safety" className="mt-8 pt-6" style={{ borderTop: '1px solid var(--color-border)' }}>
            <p className="text-xs font-semibold mb-3" style={{ color: 'var(--color-ink-faint)' }}>
              Safety
            </p>
            <div className="flex flex-wrap items-center gap-3">
              <button
                onClick={handleBlockToggle}
                disabled={blockBusy}
                className="text-xs font-semibold px-4 py-2 rounded-lg"
                style={{
                  background: blocked ? 'var(--color-elevated)' : 'var(--color-danger, #c0392b)',
                  color: blocked ? 'var(--color-ink)' : '#fff',
                  border: '1px solid var(--color-border)',
                  opacity: blockBusy ? 0.6 : 1,
                }}
              >
                {blockBusy ? 'Working…' : blocked ? 'Unblock this member' : 'Block this member'}
              </button>
              <button
                onClick={handleMuteToggle}
                disabled={muteBusy}
                className="text-xs font-semibold px-4 py-2 rounded-lg"
                style={{
                  background: 'var(--color-elevated)',
                  color: 'var(--color-ink)',
                  border: '1px solid var(--color-border)',
                  opacity: muteBusy ? 0.6 : 1,
                }}
              >
                {muteBusy ? 'Working…' : muted ? 'Unmute this member' : 'Mute this member'}
              </button>
              <ReportFlag targetType="profile" targetId={String(profile.id || id)} onDone={null} />
            </div>
            <p className="text-[11px] mt-2" style={{ color: 'var(--color-ink-faint)' }}>
              Reports go to our safety team and are reviewed by a person. Blocking hides you
              from each other and disables messaging both ways. Muting is one-way and silent:
              they leave your browse and stop notifying you, and they are never told.
            </p>
          </section>
        )}
      </main>
      {showLoginGate && <LoginGate reason="interest" onClose={() => setShowLoginGate(false)} />}
      {confirmBlock && (
        <ConfirmDialog
          title={`Block ${profile.displayName}?`}
          message="You will not see each other, and messaging is disabled both ways."
          confirmLabel="Block member"
          danger
          busy={blockBusy}
          onConfirm={async () => {
            setConfirmBlock(false);
            setBlockBusy(true);
            try {
              await blockMember(String(profile.id || id));
              setBlocked(true);
              setActionNote({ ok: true, text: `${profile.displayName} is blocked — you won't see each other and messaging is off.` });
            } catch (e) {
              setActionNote({ ok: false, text: e.message || 'Could not update the block.' });
            } finally {
              setBlockBusy(false);
            }
          }}
          onCancel={() => { if (!blockBusy) setConfirmBlock(false); }}
        />
      )}
    </Layout>
  );
}

