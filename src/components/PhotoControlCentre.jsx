import { useCallback, useEffect, useRef, useState } from 'react';
import { http } from '../lib/api/transport';
import { PHOTO_PRIVACY_SENTENCE } from '../lib/photoPrivacy';
import { Eye, EyeOff, Lock, ShieldCheck } from 'lucide-react';

// Photo Control Centre (2026-12-14): current tier + who can see the photo,
// per-person expiring reveal grants with revoke, the access audit log, and
// one-tap hide/pause. Every control takes effect immediately server-side —
// nothing here is a local-only promise. onChange lets Settings keep its
// privacy selects in sync with changes made here.
const TIER_COPY = {
  public: 'Anyone can see your photo, even without an account.',
  members: 'Only signed-in members can see your photo.',
  private: 'Blurred for everyone — clear only for people you approve below or match with.',
  request: 'Only members you have matched with can see your photo.',
  match: 'Only members you have matched with can see your photo.',
};
const VIA_COPY = {
  public: 'public photo',
  members: 'signed-in member',
  mutual: 'mutual match',
  reveal: 'your private reveal',
};

function fmtDate(iso) {
  if (!iso) return '';
  const d = new Date(String(iso).replace(' ', 'T') + (String(iso).endsWith('Z') ? '' : 'Z'));
  return Number.isNaN(d.getTime()) ? String(iso) : d.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
}

export default function PhotoControlCentre({ onChange }) {
  const [state, setState] = useState(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);
  const [candidate, setCandidate] = useState('');
  const [days, setDays] = useState(7);
  const [note, setNote] = useState('');

  // Emit discipline (2026-12-20, Syed's "I can't edit my profile" report):
  // onChange is an inline arrow in Settings, so its identity changes on
  // every parent render. Depending on it made `apply` — and the fetch
  // effect below — re-run on every render, and each emission slammed the
  // server tier back into the Settings form, silently reverting a member's
  // unsaved photo-visibility edit seconds after they made it (the select
  // snapped back; "Privacy saved" then saved the old value). So: keep the
  // callback in a ref, keep `apply` stable, and emit only when the tier or
  // profile visibility actually changed — heartbeats are not changes.
  const onChangeRef = useRef(onChange);
  onChangeRef.current = onChange;
  const lastEmittedRef = useRef(null);
  const apply = useCallback((data) => {
    setState(data);
    const cb = onChangeRef.current;
    if (!cb || !data) return;
    const next = { tier: data.tier, visibility: data.visibility };
    const last = lastEmittedRef.current;
    if (last && last.tier === next.tier && last.visibility === next.visibility) return;
    lastEmittedRef.current = next;
    cb(data);
  }, []);

  useEffect(() => {
    let alive = true;
    http.get('/api/profiles/me/photo-control')
      .then((d) => { if (alive) apply(d); })
      .catch((e) => { if (alive) setError(e.message || 'Could not load photo controls.'); });
    return () => { alive = false; };
  }, [apply]);

  const act = async (fn, successNote) => {
    setBusy(true);
    setNote('');
    setError('');
    try {
      apply(await fn());
      if (successNote) setNote(successNote);
    } catch (e) {
      setError(e.message || 'That did not save. Please try again.');
    } finally {
      setBusy(false);
    }
  };

  if (!state) {
    return (
      <div className="pt-4 border-t border-line/10">
        <h3 className="text-base font-semibold text-ink mb-1">Photo Control Centre</h3>
        <p className="text-sm text-muted">{error || 'Loading your photo controls…'}</p>
      </div>
    );
  }

  const activeGrants = (state.grants || []).filter((g) => g.active);
  const pastGrants = (state.grants || []).filter((g) => !g.active);

  return (
    <div className="pt-4 border-t border-line/10 space-y-4">
      <div>
        <h3 className="text-base font-semibold text-ink mb-1 flex items-center gap-2">
          <ShieldCheck className="w-4 h-4" /> Photo Control Centre
        </h3>
        <p className="text-sm text-muted">
          {state.hasPhoto
            ? (TIER_COPY[state.tier] || TIER_COPY.members)
            : 'You have not added a photo yet. When you do, you decide exactly who sees it — person by person, for as long as you choose.'}
          {state.paused && ' Your profile is currently hidden, so nobody can see your photo at all.'}
        </p>
      </div>

      {error && <p className="text-sm" role="alert" style={{ color: 'var(--color-danger)' }}>{error}</p>}
      {note && <p className="text-sm font-medium" role="status" style={{ color: 'var(--color-primary)' }}>{note}</p>}

      {/* Tier + one-tap pause, immediate effect */}
      <div className="flex flex-wrap items-center gap-3">
        <label className="flex items-center gap-2 text-sm">
          <span className="font-medium text-ink">Who can see my photo</span>
          <select
            value={['public', 'members', 'private'].includes(state.tier) ? state.tier : 'members'}
            disabled={busy}
            onChange={(e) => act(
              () => http.post('/api/profiles/me/photo-control', { tier: e.target.value }),
              'Photo visibility updated — effective immediately.'
            )}
            aria-label="Who can see your photo"
            className="px-3 py-2 rounded-lg border border-line/30 bg-base text-sm text-ink"
          >
            <option value="private">Private — blurred until approved/matched</option>
            <option value="members">Members only</option>
            <option value="public">Public — anyone</option>
          </select>
        </label>
        <button
          type="button"
          disabled={busy}
          onClick={() => act(
            () => http.post('/api/profiles/me/photo-control', { paused: !state.paused }),
            state.paused ? 'Your profile is visible again.' : 'Profile hidden. Nobody can see you or your photo until you unhide.'
          )}
          className="button px-4 py-2 text-sm font-semibold inline-flex items-center gap-2"
          style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}
        >
          {state.paused ? <Eye className="w-4 h-4" /> : <EyeOff className="w-4 h-4" />}
          {state.paused ? 'Unhide my profile' : 'Hide my profile now'}
        </button>
        <p className="text-xs text-muted basis-full">Profiles with photos get more matches. {PHOTO_PRIVACY_SENTENCE}</p>
      </div>

      {/* Per-person reveal */}
      <div className="rounded-xl p-4" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
        <h4 className="text-sm font-semibold text-ink flex items-center gap-2">
          <Lock className="w-4 h-4" /> Reveal my photo to one person
        </h4>
        <p className="text-xs text-muted mt-1 mb-3">
          Keep your photo private for everyone, and reveal it to one person you have exchanged
          interest with — for a few days only. Their copy is watermarked with their name, and you
          can revoke it at any moment. Revoking works instantly.
        </p>
        {!state.available && (
          <p className="text-xs text-muted">Reveals are being set up on the server — check back shortly.</p>
        )}
        {state.available && (state.candidates || []).length === 0 && (
          <p className="text-xs text-muted">
            Nobody to reveal to yet. When you exchange interest with someone, they will appear here.
          </p>
        )}
        {state.available && (state.candidates || []).length > 0 && (
          <div className="flex flex-wrap items-center gap-2">
            <select
              value={candidate}
              onChange={(e) => setCandidate(e.target.value)}
              aria-label="Member to reveal your photo to"
              className="px-3 py-2 rounded-lg border border-line/30 bg-base text-sm text-ink"
            >
              <option value="">Choose a member…</option>
              {state.candidates.map((c) => (
                <option key={c.userId} value={c.userId}>
                  {c.name}{c.city ? ` · ${c.city}` : ''}{c.mutual ? ' · mutual match' : ''}
                </option>
              ))}
            </select>
            <select
              value={days}
              onChange={(e) => setDays(Number(e.target.value))}
              aria-label="Reveal duration"
              className="px-3 py-2 rounded-lg border border-line/30 bg-base text-sm text-ink"
            >
              {[1, 3, 7, 14, 30].map((d) => (
                <option key={d} value={d}>{d} day{d === 1 ? '' : 's'}</option>
              ))}
            </select>
            <button
              type="button"
              disabled={busy || !candidate || !state.hasPhoto}
              onClick={() => act(
                () => http.post('/api/profiles/me/photo-reveals', { viewerId: candidate, days }),
                'Photo revealed privately. You can revoke it below at any time.'
              )}
              className="button primary px-4 py-2 text-sm font-semibold"
            >
              Reveal privately
            </button>
            {!state.hasPhoto && <span className="text-xs text-muted">Add a photo above first.</span>}
          </div>
        )}

        {activeGrants.length > 0 && (
          <ul className="mt-3 space-y-2">
            {activeGrants.map((g) => (
              <li key={g.viewerId} className="flex items-center justify-between gap-2 text-sm">
                <span className="text-ink">
                  {g.name}{g.city ? ` · ${g.city}` : ''}
                  <span className="block text-xs text-muted">Can see your photo until {fmtDate(g.expiresAt)}</span>
                </span>
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => act(
                    () => http.del(`/api/profiles/me/photo-reveals/${encodeURIComponent(g.viewerId)}`),
                    `Reveal revoked for ${g.name} — effective immediately.`
                  )}
                  className="text-xs font-semibold hover:underline"
                  style={{ color: 'var(--color-danger)' }}
                >
                  Revoke now
                </button>
              </li>
            ))}
          </ul>
        )}
        {pastGrants.length > 0 && (
          <p className="text-xs text-muted mt-3">
            Past reveals: {pastGrants.map((g) => `${g.name} (${g.revokedAt ? 'revoked' : 'expired'})`).join(', ')}
          </p>
        )}
      </div>

      {/* Access audit log */}
      <div>
        <h4 className="text-sm font-semibold text-ink mb-1">Who has seen my photo</h4>
        {(state.accessLog || []).length === 0 ? (
          <p className="text-xs text-muted">
            No signed-in member has viewed your photo yet. When someone does, their name and the
            time appear here. (Anonymous views of a public photo have no identity to record.)
          </p>
        ) : (
          <ul className="space-y-1.5">
            {state.accessLog.slice(0, 20).map((l, i) => (
              <li key={`${l.viewerId}-${l.viewedAt}-${i}`} className="text-sm flex items-baseline justify-between gap-2">
                <span className="text-ink">
                  {l.name}{l.city ? ` · ${l.city}` : ''}
                  <span className="text-xs text-muted"> · {VIA_COPY[l.via] || l.via}</span>
                </span>
                <span className="text-xs text-muted whitespace-nowrap">{fmtDate(l.viewedAt)}</span>
              </li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
}
