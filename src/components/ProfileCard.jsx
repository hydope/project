import { Link } from 'react-router-dom';
import { useState, useMemo } from 'react';
import { motion } from '../lib/motion';
import { Heart, Bookmark, MapPin, Briefcase, Lock, Sparkles, MessageCircle, User } from 'lucide-react';
import { whatsappShareUrl } from '../lib/shareProfile';
import { cmToFeetInches } from '../lib/height';
import VerifiedBadge from './VerifiedBadge';
import { useAuthedImage } from '../lib/api/useAuthedImage';
import { apiUrl } from '../lib/api/transport';
import { computeCompatibility, getMyProfile } from '../lib/compatibility';
import { formatCity, formatCountry, formatDateShort, isStaleActivity, SHOW_LAST_SEEN, photoObjectPosition, slugifyLocation } from '../lib/format';
import { enumLabel } from '../lib/onboardingData';
import { useAuth } from '../lib/auth/AuthContext';
import LoginGate from './LoginGate';
import SampleProfileBadge from './SampleProfileBadge';

// Display name, gently normalised (Syed's live audit, 2026-11-29): a
// name typed all-lowercase ("fatima yousuf") renders title-cased, while
// a name the member already styled ("McDonald", "al-Sayyid") and any
// non-Latin script (Arabic/Urdu names have no case to fix) pass through
// untouched. Render-time only — the stored name is never rewritten.
function prettyName(name) {
  const n = String(name || '').trim();
  if (!n) return n;
  if ([...n].some(ch => ch.codePointAt(0) > 127)) return n;
  if (n !== n.toLowerCase() && n !== n.toUpperCase()) return n;
  return n.toLowerCase().replace(/(^|\s|-)(\p{L})/gu, (m, sep, ch) => sep + ch.toUpperCase());
}

// Two-letter monogram from a display name, or null when the initials
// carry no Latin letter (an Arabic/Urdu name's initials rendered in a
// Latin serif showed as tofu boxes — Syed's live audit, 2026-11-29).
// Null means the card draws a neutral silhouette instead.
function monogramFor(name) {
  const n = String(name || '?').trim();
  // Strip non-letter characters from each token and skip tokens with no
  // letters at all, so a name like "Syed Ali Rizvi (Prince)" yields "SP"
  // instead of taking "(" as the last initial ("S(").
  const parts = n.split(/\s+/)
    .map((token) => token.replace(/[^\p{L}]/gu, ''))
    .filter(Boolean);
  if (!parts.length) return null;
  const initials = parts.length > 1
    ? (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
    : parts[0].slice(0, 2).toUpperCase();
  return /[A-Za-z]/.test(initials) ? initials : null;
}

function excerptText(value, maxLength = 90) {
  const text = String(value || '').trim();
  // Empty bio returns null — the card hides the bio line instead of stamping
  // a dead-end "No profile summary yet." onto the member (2026-10-24).
  if (!text) return null;
  if (text.length <= maxLength) return text;
  return text.slice(0, maxLength).replace(/\s+\S*$/, '').trim() + '...';
}

export default function ProfileCard({ profile, className = '', homepage = false }) {
  // ── Favourites ──
  // Persisted on the server so a save survives a reload and a new device.
  // Seeded from the profile payload (favourited) the server sends, then driven
  // by the API. The old version was pure local state: it reset to false on
  // every remount, so the bookmark silently undid itself.
  const [saved, setSaved] = useState(profile.favourited === true);
  const [saveBusy, setSaveBusy] = useState(false);
  const [saveError, setSaveError] = useState('');
  const { isLoggedIn } = useAuth();
  const [loginGateOpen, setLoginGateOpen] = useState(false);
  const [gateReason, setGateReason] = useState('favourites');

  const toggleSaved = async (e) => {
    e.preventDefault();
    e.stopPropagation();
    if (saveBusy) return;    // Sample profiles cannot receive messages, so saving one would put it on a
    // favourites list the member could never act on. Say so instead of storing it.
    if (profile.isDemo === true) {
      setSaveError('This is a sample profile, so it cannot be saved. Create your own profile to start building your list.');
      return;
    }
    // Favourites need an account — the API is session-scoped and there is no
    // anonymous save, so send a signed-out visitor to the login gate instead of
    // pretending the bookmark worked.
    if (!isLoggedIn) { setGateReason('favourites'); setLoginGateOpen(true); return; }
    const next = !saved;
    setSaveBusy(true);
    setSaveError('');
    setSaved(next); // optimistic
    try {
      const { api } = await import('../lib/api/client');
      if (next) await api.addFavourite(profile.id);
      else await api.removeFavourite(profile.id);
    } catch (err) {
      setSaved(!next); // roll back — never show a save that did not happen
      setSaveError(err.message || (next ? 'Could not save this profile.' : 'Could not remove this favourite.'));
    } finally {
      setSaveBusy(false);
    }
  };
  // Interest state is server truth: initialise from the profile payload when
  // the API provides it, and persist every tap via the API — the button used
  // to be a local-only toggle that silently dropped the interest on reload.
  const [interested, setInterested] = useState(() => profile.interestSent === true);
  // Interest is per-account server state. The moment the viewer is signed out,
  // no "Interested / Withdraw" chrome may render — the card must read as a
  // guest card, never leak the previous account's action state.
  const showInterested = isLoggedIn && interested;
  const [interestBusy, setInterestBusy] = useState(false);
  const [interestError, setInterestError] = useState('');

  const handleInterest = async (e) => {
    e.preventDefault();
    if (interestBusy) return;
    // Interest is the highest-intent action on the site. A signed-out guest
    // gets the signup-nudge modal — never the silent failure that used to
    // swallow the tap with no feedback at all.
    if (!isLoggedIn) { setGateReason('interest'); setLoginGateOpen(true); return; }
    // Sending interest is what opens a conversation, and a sample profile has
    // nobody on the other end. Block it here and explain, rather than letting the
    // request succeed against a person who does not exist.
    if (profile.isDemo === true) {
      setInterestError('This is a sample profile written to show the format — there is no one behind it. Browse real members to send interest.');
      return;
    }
    setInterestBusy(true);
    setInterestError('');
    try {
      const { api } = await import('../lib/api/client');
      if (interested) {
        await api.withdrawInterest(profile.id);
        setInterested(false);
      } else {
        await api.expressInterest(profile.id);
        setInterested(true);
      }
    } catch (err) {
      setInterestError(err.message || (interested ? 'Could not withdraw interest.' : 'Could not send interest.'));
    } finally {
      setInterestBusy(false);
    }
  };
  // Real compatibility score — computed from the viewer's onboarding answers
  // vs this profile. Null when the viewer hasn't onboarded (no honest basis
  // for a score), so we show nothing rather than a fabricated number.
  const matchScore = useMemo(() => {
    try {
      const me = getMyProfile();
      if (!me || !me.sect) return null;
      return computeCompatibility(profile, me)?.overall ?? null;
    } catch {
      return null;
    }
  }, [profile.id]);
  // The server sends `photosVisibility` / `photosLocked`. The old `photoAccess`
  // field was never returned, so this always evaluated false and the "blurred"
  // state could never appear.
  const photoLocked = profile.photosLocked === true;
  // Photos are fetched with the bearer token: a plain <img src> cannot send the
  // Authorization header, so a members/private tier would 401 and render broken.
  const { url: photoUrl } = useAuthedImage(photoLocked ? null : profile.photo);
  const hasPhoto = Boolean(photoUrl);
  // Shaadi-style blurred preview (2026-11-29): when the photo is locked
  // for this viewer, the server offers photoBlur — a heavily blurred
  // derivative of the REAL photo, generated server-side so the detail
  // is destroyed, not CSS-hidden. The original is never sent to a
  // locked viewer. Needs no auth header: the derivative itself is the
  // protection, so a plain <img> is correct here.
  const blurUrl = photoLocked && profile.photoBlur ? apiUrl(profile.photoBlur) : null;
  // The API returns `bio` (and `expectations` / `aboutFamily`). There is no
  // `about` field on the payload — reading it made excerptText() fall through
  // to "No profile summary yet." for EVERY member, no matter what they wrote.
  // Fall back to aboutFamily so a member who only filled that in still shows
  // something meaningful on the card.
  const about = excerptText(profile.bio || profile.aboutFamily);
  // The API marks the minimal signed-out payload with teaser:true. Everything
  // below the name is withheld in that mode, so the card must not try to draw it.
  const isTeaser = profile.teaser === true;
  const displayName = prettyName(profile.displayName);
  const monogram = monogramFor(displayName);

  return (
    <motion.article
      className={'premium-card relative overflow-hidden flex flex-col h-full group ' + className}
      whileHover={{ y: -4 }}
      transition={{ duration: 0.15, ease: [0.16, 1, 0.3, 1] }}
    >
      <div className="flex-1">
        {/* Photo */}
        <div className="relative aspect-[4/4.6] overflow-hidden" style={{ background: 'var(--color-surface)' }}>
          {/* Only ever render a real photo. The old `|| stock-unsplash-url`
              fallback put the same stranger's face on every card and
              misrepresented every member shown. */}
          {hasPhoto && (
            <img
              className="w-full h-full object-cover transition-transform duration-500 group-hover:scale-[1.06]"
              src={photoUrl}
              alt={displayName}
              loading="lazy"
              decoding="async"
              onError={e => { e.currentTarget.style.display = 'none'; }}
              style={{ objectPosition: photoObjectPosition(profile), position: 'relative', zIndex: 1 }}
            />
          )}
          {/* Blurred real photo for locked viewers — covers the monogram
              backdrop exactly like the clear photo does. A whisper of
              extra CSS blur on top of the server's crush-and-blur keeps
              edges soft at card size; the privacy comes from the server. */}
          {blurUrl && (
            <img
              className="w-full h-full object-cover"
              src={blurUrl}
              alt=""
              aria-hidden="true"
              loading="lazy"
              decoding="async"
              onError={e => { e.currentTarget.style.display = 'none'; }}
              style={{ objectPosition: photoObjectPosition(profile), position: 'absolute', inset: 0, zIndex: 1, filter: 'blur(5px) saturate(1.05)', transform: 'scale(1.05)' }}
            />
          )}
          {/* Elegant fallback monogram — two initials, brand gradient, decorative ring.
              The backdrop carries a soft silhouette and a warm glow so a grid of
              photoless cards does not read as identical dark rectangles, and it
              warms toward plum for women, stays emerald for men (Syed's live
              audit, 2026-11-29). A name whose initials carry no Latin letter
              (Arabic/Urdu scripts) gets the neutral silhouette alone — never
              tofu glyphs in a Latin serif. */}
          <div
            aria-hidden={hasPhoto || undefined}
            role={hasPhoto ? undefined : 'img'}
            aria-label={
              photoLocked
                ? `Photos of ${displayName} are private`
                : `${displayName} has not added a photo`
            }
            className="absolute inset-0 flex items-center justify-center select-none overflow-hidden"
            style={{
              background: (profile.gender || '').toLowerCase() === 'female'
                ? 'linear-gradient(150deg, #6d3a4d 0%, #2a1622 55%, #120a12 100%)'
                : 'linear-gradient(150deg, #1a5c40 0%, #0d1f16 55%, #0a0f1a 100%)',
              zIndex: 0,
            }}
          >
            <div className="absolute inset-0" style={{ background: 'radial-gradient(ellipse 85% 55% at 50% 0%, rgba(212,175,105,0.16), transparent 70%)' }} />
            <User className="absolute w-44 h-44" style={{ color: 'rgba(212,175,105,0.07)', transform: 'translateY(18%)' }} aria-hidden="true" />
            {/* Decorative concentric rings */}
            <div className="absolute w-28 h-28 rounded-full" style={{ border: '1px solid rgba(212,175,105,0.25)' }} />
            <div className="absolute w-32 h-32 rounded-full" style={{ border: '1px solid rgba(212,175,105,0.12)' }} />
            <div className="absolute w-24 h-24 rounded-full flex items-center justify-center"
              style={{ background: 'rgba(212,175,105,0.08)', border: '1px solid rgba(212,175,105,0.35)' }}>
              {monogram ? (
                <span className="text-3xl font-bold tracking-wide" style={{ color: '#d4af69', fontFamily: 'var(--font-display)' }}>
                  {monogram}
                </span>
              ) : (
                <User className="w-9 h-9" style={{ color: '#d4af69' }} aria-hidden="true" />
              )}
            </div>
          </div>
          {/* Bottom gradient scrim — zIndex 2 keeps every media overlay
              ABOVE the photo layers (clear/blurred photos sit at zIndex 1);
              without it the scrim and chips painted under the blurred
              photo and the lock chip was invisible on blurred cards. */}
          <div className="absolute inset-x-0 bottom-0 h-1/3 bg-gradient-to-t from-black/60 to-transparent" style={{ zIndex: 2 }} />

          {/* Photo-privacy signal — a small chip, not a full-cover overlay
              (2026-11-09, P0 batch): the old overlay dimmed the whole photo
              area with a dark scrim, so the monogram initials underneath
              rendered small, faded and half-hidden behind the lock. */}
          {photoLocked && (
            <div
              className="absolute bottom-2.5 left-2.5 flex items-center gap-1.5 px-2.5 py-1.5 rounded-full text-[11px] font-semibold text-white"
              style={{ background: 'rgba(11,15,23,0.65)', border: '1px solid rgba(255,255,255,0.18)', backdropFilter: 'blur(8px)', zIndex: 2 }}
            >
              <Lock className="w-3.5 h-3.5" />
              {profile.photosVisibility === 'match' ? 'After match'
                : profile.photosVisibility === 'request' ? 'After interest'
                : profile.photosVisibility === 'private' ? 'Private'
                : 'Members only'}
            </div>
          )}

          {/* Match score — only when honestly computable */}
          {typeof matchScore === 'number' && !Number.isNaN(matchScore) && (
            <div
              className="absolute top-2.5 left-2.5 px-2 py-1 rounded-full text-[10px] font-bold backdrop-blur-md"
              style={{ background: 'rgba(11,15,23,0.6)', border: '1px solid rgba(255,255,255,0.18)', color: 'var(--color-success)', boxShadow: '0 4px 16px rgba(0,0,0,0.35)', zIndex: 2 }}
              title="Compatibility based on your onboarding answers: faith alignment, values, lifestyle, and timeline."
            >
              {matchScore}% match
            </div>
          )}

          {/* Verified — two-tier badge (ID gold / selfie blue) */}
          <VerifiedBadge
            verifiedKind={profile.verified_kind}
            variant="icon"
            size={28}
            className="absolute top-2.5 right-2.5 z-[2]"
          />

          {/* Syed / Sadat badge — stacked ABOVE the photo-privacy chip when
              both are present (2026-11-09): both were `absolute bottom-2.5
              left-2.5`, so the gold pill sat directly on top of "Members
              only", covering its lock icon. The privacy chip is ~30px tall,
              so 3rem clears it with a gap. */}
          {(profile.syedStatus === 'sadat-both' || profile.syedStatus === 'syed-paternal') && (
            <div
              className="absolute left-2.5 px-2 py-0.5 rounded-full text-[10px] font-semibold"
              style={{
                bottom: photoLocked ? '3rem' : '0.625rem',
                background: 'linear-gradient(135deg,#d4af37,#b8860b)',
                color: '#1a1a1a',
                boxShadow: '0 2px 8px rgba(0,0,0,0.3)',
                zIndex: 2,
              }}
              title={profile.syedStatus === 'sadat-both' ? 'Syed / Sadat — both sides' : 'Syed (paternal)'}
            >
              Syed
            </div>
          )}
        </div>

        {/* Body */}
        <div className="p-3.5 space-y-2">
          <div className="flex items-center justify-between">
            <h3 className="font-semibold text-sm truncate" style={{ color: 'var(--color-ink)' }}>
              {/* Stretched link: the pseudo-element covers the whole card
                  (the article is relative), so the card stays one big
                  target without wrapping the city/country anchors in
                  another anchor. Those links and the action row sit
                  above it with relative z-10. */}
              <Link
                to={'/profiles/' + profile.id}
                className="after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2"
                aria-label={`View profile of ${displayName}`}
              >
                {displayName}{profile.age ? ', ' + profile.age : ''}
              </Link>
            </h3>
            <Sparkles className="w-3.5 h-3.5 flex-shrink-0" style={{ color: 'var(--color-primary)', opacity: 0.7 }} />
          </div>
          {/* Gender + height (2026-11-09): the profile already collects
              both, the card never showed them. One short line, only when
              either exists. Income stays off the card by design. */}
          {(profile.gender || profile.heightCm) && (
            <p className="text-xs truncate" style={{ color: 'var(--color-ink-secondary)' }}>
              {[profile.gender ? profile.gender.charAt(0).toUpperCase() + profile.gender.slice(1) : null,
                cmToFeetInches(profile.heightCm)].filter(Boolean).join(' · ')}
            </p>
          )}
          {/* Last seen (2026-11-11): the actual date, formatted from the
              raw lastActiveAt timestamp — no buckets. A profile not seen
              for over a week reads muted so a dead profile never looks as
              live as one seen today. Nothing renders when the server never
              recorded activity — never claim inactivity without data. */}
          {SHOW_LAST_SEEN && formatDateShort(profile.lastActiveAt) && (
            <p className="text-xs truncate" style={{ color: isStaleActivity(profile.lastActiveAt) ? 'var(--color-ink-faint)' : 'var(--color-ink-secondary)' }}>
              Last seen {formatDateShort(profile.lastActiveAt)}
            </p>
          )}
          {/* Labelled before anything else the card says. A sample profile is
              fully written and could otherwise read as a real person. */}
          {profile.isDemo === true && (
            <SampleProfileBadge className="w-fit" />
          )}
          {homepage && (profile.verified_kind === 'id_document' || profile.verified_kind === 'selfie') && (
            <VerifiedBadge verifiedKind={profile.verified_kind} variant="pill" className="w-fit" />
          )}
          {profile.city || profile.country ? (
            <p className="flex items-center gap-1.5 text-[13px] leading-6 truncate mt-1" style={{ color: 'var(--color-ink-secondary)' }}>
              <MapPin className="w-4 h-4 flex-shrink-0" style={{ color: 'var(--color-primary)' }} />
              {/* City and country link to indexable landing pages (e.g. /city/hyderabad,
                  /country/india) so every profile maps to canonical location pages.
                  Links are always underlined + have padding for touch targets. */}
              <span className="truncate">
                {profile.city ? (
                  <Link
                    to={`/city/${slugifyLocation(formatCity(profile.city))}`}
                    className="relative z-10 underline decoration-dotted underline-offset-2 font-semibold px-1 py-1 -mx-1"
                    style={{ color: 'var(--color-primary)' }}
                    onClick={(e) => e.stopPropagation()}
                  >
                    {formatCity(profile.city)}
                  </Link>
                ) : null}
                {profile.city && profile.country ? <span style={{ color: 'var(--color-ink-tertiary)' }}>{' · '}</span> : null}
                {profile.country ? (
                  <Link
                    to={`/country/${slugifyLocation(profile.country)}`}
                    className="relative z-10 underline decoration-dotted underline-offset-2 px-1 py-1 -mx-1"
                    style={{ color: 'var(--color-ink-secondary)' }}
                    onClick={(e) => e.stopPropagation()}
                  >
                    {formatCountry(profile.country)}
                  </Link>
                ) : null}
              </span>
            </p>
          ) : null}

          {/* A teaser payload (what a signed-out visitor gets) carries only
              name/age/location — no profession, bio or religiosity. Rendering
              those rows unconditionally stamped the same three fallback
              strings onto every card, which read as a broken page rather than
              as a gated one. Hide what we were never sent and say plainly why. */}
          {isTeaser ? (
            <p className="text-[11px] leading-relaxed" style={{ color: 'var(--color-ink-tertiary)' }}>
              Sign in to see occupation, background and expectations.
            </p>
          ) : (
            <>
              {profile.profession && !/prefer not to say/i.test(profile.profession) && (
                <p className="flex items-center gap-1 text-xs" style={{ color: 'var(--color-ink-secondary)' }}>
                  <Briefcase className="w-3 h-3 flex-shrink-0" /> {profile.profession}
                </p>
              )}
              {about && (
                <p className="text-xs leading-relaxed line-clamp-2" style={{ color: 'var(--color-ink-secondary)' }}>{about}</p>
              )}
              {/* Badge row is a flex wrap with a real gap: bare inline
                  spans merged into one word ("practicingWali") whenever
                  two badges sat side by side. */}
              {(profile.religiosity || profile.managementMode === 'guardian' || profile.isMatchmaker === true || profile.openToIntroductions === true) && (
              <span className="flex flex-wrap gap-1.5">
              {profile.religiosity && profile.religiosity !== 'prefer-not-to-say' && (
                <span className="badge-primary text-[10px] px-2 py-0.5 rounded-full font-semibold" style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}>{enumLabel(profile.religiosity)}</span>
              )}
              {/* Guardian-managed (2026-11-09): the same wording as the
                  detail page, so a browser can tell at a glance who manages
                  this profile. Shown only when the API says so — the payload
                  carries managementMode, never the guardian's name/email. */}
              {profile.managementMode === 'guardian' && (
                <span className="text-[10px] px-2 py-0.5 rounded-full font-semibold" style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }} title="Wali / guardian managed">Wali / guardian managed</span>
              )}
              {/* Matchmaker-uploaded (2026-11-09): same pattern as the
                  guardian badge. An approved matchmaker submission has no
                  member behind it yet — the payload carries isMatchmaker so
                  a browser can tell it apart from a personal profile. */}
              {profile.isMatchmaker === true && (
                <span className="text-[10px] px-2 py-0.5 rounded-full font-semibold" style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }} title="Uploaded by a matchmaker — this profile is unclaimed">Uploaded by a matchmaker</span>
              )}
              {/* Open to introductions (2026-11-11): the member opted in
                  to being suggested to new members as a first connection.
                  A consent badge — shown only when the API flag is on. */}
              {profile.openToIntroductions === true && (
                <span className="text-[10px] px-2 py-0.5 rounded-full font-semibold" style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }} title="This member welcomes a first interest from new members">Open to introductions</span>
              )}
              </span>
              )}
            </>
          )}
        </div>
      </div>

      {/* Actions — above the stretched link so every button stays tappable */}
      <div className="relative z-10 px-3.5 pb-3.5 flex gap-2">
        <button
          onClick={handleInterest}
          disabled={interestBusy || profile.isDemo === true}
          className={'flex-1 py-2.5 min-h-[42px] text-xs font-semibold flex items-center justify-center gap-1 rounded-lg transition-all disabled:opacity-60 ' + (showInterested ? '' : 'btn-primary')}
          style={{ minHeight: '42px', ...(showInterested ? { background: 'var(--color-primary-subtle)', color: 'var(--color-primary)', border: '1px solid var(--color-primary-subtle)' } : undefined) }}
          title={interestError || (showInterested ? 'Click to withdraw interest' : undefined)}
          aria-label={showInterested ? `Withdraw interest in ${displayName}` : `Express interest in ${displayName}`}
        >
          <Heart className={'w-3.5 h-3.5 ' + (showInterested ? 'fill-current' : '')} />
          {interestBusy ? (showInterested ? 'Withdrawing…' : 'Sending…') : showInterested ? 'Interested' : profile.isDemo === true ? 'Sample' : 'Interest'}
        </button>
        <button
          onClick={toggleSaved}
          disabled={saveBusy}
          className="btn-secondary p-2.5"
          aria-pressed={saved}
          aria-label={saved ? `Remove ${displayName} from favourites` : `Save ${displayName} to favourites`}
          title={saveError || (saved ? 'Remove from favourites' : 'Save to favourites')}
          style={{ minWidth: '42px', minHeight: '42px', height: '42px' }}
        >
          <Bookmark
            className="w-3.5 h-3.5"
            style={{ color: saved ? 'var(--color-primary)' : 'var(--color-ink-tertiary)', fill: saved ? 'var(--color-primary)' : 'none' }}
          />
        </button>
        {/* WhatsApp share — one tap opens WhatsApp with a pre-written
            message (link only, never the photo or bio). No login needed:
            sharing is just opening a link. Skipped for sample profiles,
            same as interest/save. The actions row sits outside the card
            Link, so a plain anchor works here. */}
        {!homepage && profile.isDemo !== true && (
          <a
            href={whatsappShareUrl(profile)}
            target="_blank"
            rel="noreferrer"
            className="btn-secondary p-2.5 flex items-center justify-center"
            aria-label={`Share ${displayName} on WhatsApp`}
            title="Share on WhatsApp"
            style={{ minWidth: '42px', minHeight: '42px', height: '42px' }}
          >
            <MessageCircle className="w-3.5 h-3.5" style={{ color: 'var(--color-primary)' }} />
          </a>
        )}
      </div>
      {saveError && (
        <p className="px-3.5 pb-3 -mt-2 text-[11px]" style={{ color: 'var(--color-danger, #b3261e)' }}>{saveError}</p>
      )}
      {loginGateOpen && (
        <LoginGate reason={gateReason} onClose={() => setLoginGateOpen(false)} />
      )}
    </motion.article>
  );
}
