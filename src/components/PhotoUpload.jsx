import { useEffect, useRef, useState } from 'react';
import { api } from '../lib/api/client';
import { useAuth } from '../lib/auth/AuthContext';
import { useAuthedImage } from '../lib/api/useAuthedImage';
import { photoObjectPosition } from '../lib/format';
import { Upload, Trash2, Loader2, Move } from 'lucide-react';

const MAX_BYTES = 5_000_000;
const ACCEPT = ['image/jpeg', 'image/png', 'image/webp'];

// Uploads the member's own photo to the server. The checks here are for fast
// feedback only - the server re-validates the real bytes, so a client-side check
// is never what stands between a payload and disk.
export default function PhotoUpload() {
  const { user } = useAuth();
  const [photo, setPhoto] = useState(null);
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState(false);
  const [msg, setMsg] = useState('');
  const [err, setErr] = useState('');
  const inputRef = useRef(null);
  const hasLoadedOnce = useRef(false);
  const [bust, setBust] = useState(0);
  // Drag-to-position editor (2026-11-29): the member's saved focal
  // point (percentages) or null for automatic framing; `draft` is the
  // in-editor value, `natural` the photo's real pixel size (the drag
  // maths needs the aspect ratio to know which axis actually crops).
  const [focus, setFocus] = useState(null);
  const [editing, setEditing] = useState(false);
  const [draft, setDraft] = useState({ x: 50, y: 30 });
  const [natural, setNatural] = useState(null);
  const [savingPos, setSavingPos] = useState(false);
  const frameRef = useRef(null);
  const dragRef = useRef(null);
  // The preview must be fetched with the bearer token, like every other photo:
  // a plain <img src> cannot send Authorization and would 401 on a private tier.
  const { url: photoUrl } = useAuthedImage(photo, bust);

  const loadPhoto = async () => {
    // Background refreshes (after upload/remove) must not flash a loading
    // state over a photo the user can already see — only the first load may.
    const firstLoad = !hasLoadedOnce.current;
    if (firstLoad) setLoading(true);
    setLoadError(false);
    try {
      const p = await api.getProfile('me');
      setPhoto(p?.photo ?? null);
      setFocus(p?.photoFocus ?? null);
      hasLoadedOnce.current = true;
    } catch {
      // A failed fetch is NOT "no photo" — it is an unknown state. Showing
      // "Upload a photo" here would be a lie that hides the real problem.
      if (firstLoad) setLoadError(true);
    } finally {
      if (firstLoad) setLoading(false);
    }
  };

  useEffect(() => {
    let cancelled = false;
    (async () => {
      if (cancelled) return;
      await loadPhoto();
    })();
    return () => { cancelled = true; };
    // Intentionally not reacting to loadPhoto identity changes — the effect
    // re-runs on uid/bust, which are the only inputs that need a reload.
  }, [user?.uid, bust]);

  const onPick = async (e) => {
    const file = e.target.files?.[0];
    e.target.value = '';               // allow re-picking the same file
    if (!file) return;
    setMsg(''); setErr('');

    if (!ACCEPT.includes(file.type)) {
      setErr('Please choose a JPEG, PNG or WebP image.');
      return;
    }
    if (file.size > MAX_BYTES) {
      setErr('That photo is over 5 MB. Please choose a smaller one.');
      return;
    }

    setBusy(true);
    try {
      await api.uploadPhoto(file);
      // Verify the photo actually persisted before claiming success: a
      // "Photo uploaded." message for a photo the server did not keep is a
      // false success, which is worse than an honest error.
      const me = await api.getProfile('me').catch(() => null);
      if (me?.photo) {
        setPhoto(me.photo);
        // The server resets the focal point on a new photo — mirror it.
        setFocus(me?.photoFocus ?? null);
        setEditing(false);
        setBust((b) => b + 1);           // bust any cached copy
        setMsg('Photo uploaded.');
      } else {
        setErr('The upload reached the server but the photo did not save. Please try again.');
      }
    } catch (ex) {
      setErr(ex?.message || 'Could not upload that photo.');
    } finally {
      setBusy(false);
    }
  };

  const onRemove = async () => {
    setBusy(true); setMsg(''); setErr('');
    try {
      await api.deletePhoto();
      setPhoto(null);
      setFocus(null);
      setEditing(false);
      setBust((b) => b + 1);
      setMsg('Photo removed.');
    } catch (ex) {
      setErr(ex?.message || 'Could not remove your photo.');
    } finally {
      setBusy(false);
    }
  };

  // ── Drag-to-position editor ──────────────────────────────────────
  // The frames members actually see are portrait (cards 4/4.6, profile
  // page 3/4). object-position % anchors the cover crop; dragging the
  // photo converts pointer movement into anchor movement on whichever
  // axis the frame actually crops (a wider-than-frame photo crops
  // horizontally, a taller one vertically — the other axis is fully
  // visible and has nothing to position).
  const clampPct = (v) => Math.min(100, Math.max(0, v));
  const openEditor = () => {
    setDraft(focus ?? { x: 50, y: 30 });
    setMsg(''); setErr('');
    setEditing(true);
  };
  const onDragStart = (e) => {
    if (!natural) return;
    e.currentTarget.setPointerCapture?.(e.pointerId);
    dragRef.current = { x: e.clientX, y: e.clientY, fx: draft.x, fy: draft.y };
  };
  const onDragMove = (e) => {
    const d = dragRef.current;
    const rect = frameRef.current?.getBoundingClientRect();
    if (!d || !natural || !rect) return;
    const A = natural.w / natural.h;   // photo aspect
    const F = 4 / 4.6;                 // card frame aspect
    let fx = d.fx;
    let fy = d.fy;
    if (A - F > 0.02) {
      fx = d.fx - ((e.clientX - d.x) / rect.width) * 100 * (F / (A - F));
    }
    if (F - A > 0.02) {
      fy = d.fy - ((e.clientY - d.y) / rect.height) * 100 * (A / (F - A));
    }
    setDraft({ x: clampPct(fx), y: clampPct(fy) });
  };
  const onDragEnd = () => { dragRef.current = null; };
  const saveFocus = async () => {
    setSavingPos(true); setMsg(''); setErr('');
    try {
      const fx = Math.round(draft.x);
      const fy = Math.round(draft.y);
      await api.updateProfile('me', { photoFocusX: fx, photoFocusY: fy });
      setFocus({ x: fx, y: fy });
      setEditing(false);
      setMsg('Photo position saved.');
    } catch (ex) {
      setErr(ex?.message || 'Could not save the position.');
    } finally {
      setSavingPos(false);
    }
  };
  const useAutomatic = async () => {
    setSavingPos(true); setMsg(''); setErr('');
    try {
      await api.updateProfile('me', { photoFocusX: null, photoFocusY: null });
      setFocus(null);
      setDraft({ x: 50, y: 30 });
      setEditing(false);
      setMsg('Automatic framing restored.');
    } catch (ex) {
      setErr(ex?.message || 'Could not reset the position.');
    } finally {
      setSavingPos(false);
    }
  };

  return (
    <div className="flex items-center gap-4 flex-wrap">
      <div
        className="w-24 h-24 rounded-xl overflow-hidden flex items-center justify-center flex-shrink-0"
        style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}
      >
        {loading ? (
          <span className="text-xs text-muted px-2 text-center animate-pulse">Loading…</span>
        ) : loadError ? (
          <button type="button" onClick={loadPhoto} className="text-xs underline px-2 text-center" style={{ color: 'var(--color-primary)' }}>
            Couldn’t load — retry
          </button>
        ) : photoUrl ? (
          <img src={photoUrl} alt="Your photo" className="w-full h-full object-cover" style={{ objectPosition: photoObjectPosition({ photoFocus: focus }) }} />
        ) : (
          <span className="text-xs text-muted px-2 text-center">No photo</span>
        )}
      </div>

      <div className="flex flex-col gap-2">
        <div className="flex gap-2">
          <button type="button" onClick={() => inputRef.current?.click()} disabled={busy}
            className="button primary px-4 py-2 text-sm font-semibold inline-flex items-center gap-2 disabled:opacity-60">
            {busy ? <Loader2 className="w-4 h-4 animate-spin" /> : <Upload className="w-4 h-4" />}
            {loading ? 'Loading…' : photo ? 'Replace photo' : 'Upload a photo'}
          </button>
          {photo && (
            <button type="button" onClick={onRemove} disabled={busy}
              className="button px-4 py-2 text-sm font-semibold inline-flex items-center gap-2 disabled:opacity-60"
              style={{ border: '1px solid var(--color-border)' }}>
              <Trash2 className="w-4 h-4" /> Remove
            </button>
          )}
          {photo && !editing && (
            <button type="button" onClick={openEditor} disabled={busy}
              className="button px-4 py-2 text-sm font-semibold inline-flex items-center gap-2 disabled:opacity-60"
              style={{ border: '1px solid var(--color-border)' }}>
              <Move className="w-4 h-4" /> Position photo
            </button>
          )}
        </div>
        {msg && <p className="text-sm text-success font-medium">{msg}</p>}
        {err && <p className="text-sm font-medium" style={{ color: 'var(--color-danger, #dc2626)' }} role="alert">{err}</p>}
      </div>

      {editing && photoUrl && (
        <div className="w-full mt-2">
          <p className="text-sm mb-3" style={{ color: 'var(--color-ink-secondary)' }}>
            Drag your photo inside the frame — this is exactly how members will see it on cards and on your profile page.
          </p>
          <div className="flex gap-4 flex-wrap items-start">
            <div>
              <div
                ref={frameRef}
                className="relative overflow-hidden rounded-xl select-none"
                style={{ width: '220px', aspectRatio: '4 / 4.6', background: 'var(--color-surface)', border: '1px solid var(--color-border)', touchAction: 'none', cursor: 'grab' }}
                onPointerDown={onDragStart}
                onPointerMove={onDragMove}
                onPointerUp={onDragEnd}
                onPointerCancel={onDragEnd}
                role="application"
                aria-label="Drag to position your photo as it appears on profile cards"
              >
                <img
                  src={photoUrl}
                  alt=""
                  draggable={false}
                  className="w-full h-full object-cover pointer-events-none"
                  style={{ objectPosition: `${draft.x}% ${draft.y}%` }}
                  onLoad={(e) => setNatural({ w: e.currentTarget.naturalWidth, h: e.currentTarget.naturalHeight })}
                />
              </div>
              <p className="text-xs text-muted mt-2 text-center">Profile cards</p>
            </div>
            <div>
              <div
                className="relative overflow-hidden rounded-xl"
                style={{ width: '150px', aspectRatio: '3 / 4', background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}
              >
                <img
                  src={photoUrl}
                  alt=""
                  draggable={false}
                  className="w-full h-full object-cover pointer-events-none"
                  style={{ objectPosition: `${draft.x}% ${draft.y}%` }}
                />
              </div>
              <p className="text-xs text-muted mt-2 text-center">Profile page</p>
            </div>
          </div>
          <div className="flex gap-2 mt-4 flex-wrap">
            <button type="button" onClick={saveFocus} disabled={savingPos}
              className="button primary px-4 py-2 text-sm font-semibold inline-flex items-center gap-2 disabled:opacity-60">
              {savingPos ? <Loader2 className="w-4 h-4 animate-spin" /> : null}
              Save position
            </button>
            <button type="button" onClick={useAutomatic} disabled={savingPos}
              className="button px-4 py-2 text-sm font-semibold disabled:opacity-60"
              style={{ border: '1px solid var(--color-border)' }}>
              Use automatic
            </button>
            <button type="button" onClick={() => setEditing(false)} disabled={savingPos}
              className="button px-4 py-2 text-sm font-semibold disabled:opacity-60">
              Cancel
            </button>
          </div>
        </div>
      )}

      <input ref={inputRef} type="file" accept="image/jpeg,image/png,image/webp" onChange={onPick} className="sr-file-input" />
    </div>
  );
}