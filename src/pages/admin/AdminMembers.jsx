import { useState, useEffect, useCallback, useRef } from 'react';
import { useSearchParams } from 'react-router-dom';
import Layout from '@/layouts/AdminLayout';
import { http } from '@/lib/api/transport';
import { useAuthedImage } from '@/lib/api/useAuthedImage';
import { Search, Users, RefreshCw, X, ShieldCheck, Ban, History, Mail, Check, Pencil, Upload, Sprout, FlaskConical, Trash2, Loader2, Send } from 'lucide-react';

// Prefilled admin-to-member message templates (2026-12-16). The template is
// a starting point only — subject and body land in editable fields and the
// admin reviews every word before sending. {firstName} is replaced with the
// member's first name when the template is picked.
const MESSAGE_TEMPLATES = [
  {
    id: 'incorrect-age',
    label: 'Incorrect age / date of birth',
    subject: 'Please correct your date of birth on Shia Rishta',
    body: (firstName) => `Assalamu alaikum ${firstName},\n\nWe noticed your profile shows your age as 99, which looks like the date of birth was entered incorrectly. Please update your date of birth so your profile shows your correct age: open Shia Rishta → Settings → Date of birth.\n\nProfiles with correct details get better matches. If you need help, just reply to this email.\n\nJazakumullah khairan,\nShia Rishta Admin Team`,
  },
];

/**
 * Member directory â€” searchable, paginated, with a full detail drawer.
 *
 * Replaces AdminRoles, which listed a flat LIMIT 100 of users with no search, so
 * nobody could be found. Search matches email, display name or exact id.
 * Selecting a member loads /api/admin/user/:id, which returns their reports,
 * verifications, interests, prior admin actions and message count in one call.
 */
// Member photo through the admin-only endpoint GET /api/admin/users/:id/photo
// (2026-12-16). An <img> cannot send the Bearer header, so — the same
// mechanism the member-facing cards use — the bytes are fetched with the
// admin token via useAuthedImage and rendered from a blob URL; no credential
// ever appears in an image URL. The endpoint ignores the member's photo tier
// and profile visibility, which is the point: moderation can inspect locked
// photos, and only inside this panel. Locked-photo views are audit-logged
// server-side.
function MemberPhoto({ userId, hasPhoto, className = '', style, reloadKey = 0 }) {
  const { url } = useAuthedImage(hasPhoto && userId ? `/api/admin/users/${userId}/photo` : null, reloadKey);
  if (!hasPhoto) {
    return (
      <div className={`flex items-center justify-center bg-hover text-muted text-[10px] ${className}`} style={style} aria-label="No photo">
        No photo
      </div>
    );
  }
  if (!url) {
    return <div className={`bg-hover ${className}`} style={style} aria-label="Member photo loading" />;
  }
  return <img src={url} alt="Member" className={`object-cover ${className}`} style={style} />;
}

export default function AdminMembers() {
  const [q, setQ] = useState('');
  const [data, setData] = useState({ rows: [], hasMore: false, count: 0 });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [limit, setLimit] = useState(25);
  const [selected, setSelected] = useState(null);
  const [detail, setDetail] = useState(null);
  const [detailBusy, setDetailBusy] = useState(false);
  // "Message member" composer state — declared up here because open()
  // (below) resets it, and this file has been bitten before by referencing
  // state before its declaration line.
  const [msgTemplate, setMsgTemplate] = useState('');
  const [msgSubject, setMsgSubject] = useState('');
  const [msgBody, setMsgBody] = useState('');
  const [msgArmed, setMsgArmed] = useState(false);
  const [msgBusy, setMsgBusy] = useState(false);
  const [msgFeedback, setMsgFeedback] = useState(null);
  // Bumped after an admin photo upload so every MemberPhoto on screen
  // refetches through the admin endpoint instead of showing the old bytes
  // (useAuthedImage caches per reload key).
  const [photoVersion, setPhotoVersion] = useState(0);

  // ?seeded=1 (from the "Seed Members" nav item) filters the directory to
  // synthetic seeder profiles only. Declared BEFORE load(): load() reads
  // seededOnly in its deps array, and a later declaration threw
  // "Cannot access ... before initialization" on every render.
  const [searchParams, setSearchParams] = useSearchParams();
  const seededOnly = searchParams.get('seeded') === '1';
  // Arriving from the Analytics leak list (/admin/members?q=...) pre-fills
  // the search box, so the admin lands on that member, not the full list.
  useEffect(() => {
    const qParam = searchParams.get('q');
    if (qParam) setQ(qParam);
    // Mount only: the param is a landing hint, not a live binding.
  }, []);
  // Test accounts are hidden by default; admins can reveal them for cleanup.
  const [showTest, setShowTest] = useState(false);

  // Monotonic request id — see load() below.
  const reqId = useRef(0);

  const load = useCallback(async () => {
    // Monotonic request id. Search is debounced, but a slow response for "a" can
    // still land AFTER a fast response for "ali" — without this guard the older
    // result overwrote the newer one and the list showed the wrong members.
    // Only the newest request is allowed to write state.
    const id = ++reqId.current;
    setLoading(true);
    setError('');
    try {
      const params = new URLSearchParams({ limit: String(limit) });
      if (q.trim()) params.set('q', q.trim());
      if (seededOnly) params.set('seeded', '1');
      if (showTest) params.set('include_test', '1');
      const result = await http.get(`/api/admin/users?${params}`);
      if (id !== reqId.current) return; // a newer search already won
      setData(result);
    } catch (e) {
      if (id !== reqId.current) return;
      setError(e?.message || 'Could not load members.');
    } finally {
      if (id === reqId.current) setLoading(false);
    }
  }, [q, limit, seededOnly, showTest]);

  // Debounce so typing does not fire a request per keystroke.
  useEffect(() => {
    const t = setTimeout(load, q ? 300 : 0);
    return () => clearTimeout(t);
  }, [load, q]);

  const open = async (row) => {
    setSelected(row);
    setDetail(null);
    setDetailBusy(true);
    // A half-written message to the previous member must never follow the
    // admin into the next member's drawer.
    setMsgTemplate(''); setMsgSubject(''); setMsgBody('');
    setMsgArmed(false); setMsgFeedback(null);
    try {
      setDetail(await http.get(`/api/admin/user/${row.id}`));
    } catch (e) {
      setError(e?.message || 'Could not load that member.');
    } finally {
      setDetailBusy(false);
    }
  };

  const [blockTarget, setBlockTarget] = useState(null);
  const [blockReason, setBlockReason] = useState('');
  const [blockDuration, setBlockDuration] = useState('permanent');
  const [blockBusy, setBlockBusy] = useState(false);
  const [editOpen, setEditOpen] = useState(false);
  const [editForm, setEditForm] = useState({});
  const [editBusy, setEditBusy] = useState(false);
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [deleteAck, setDeleteAck] = useState(false);
  const [deleteBusy, setDeleteBusy] = useState(false);
  const [uploadBusy, setUploadBusy] = useState(false);
  const [uploadError, setUploadError] = useState('');
  const fileRef = useRef(null);

  const unblock = async (id) => {
    try {
      await http.post(`/api/admin/users/${id}/unblock`, {});
      await load();
      setDetail(await http.get(`/api/admin/user/${id}`));
    } catch (e) {
      setError(e?.message || 'Could not unblock that member.');
    }
  };

  const confirmBlock = async () => {
    if (!blockTarget) return;
    setBlockBusy(true);
    try {
      await http.post(`/api/admin/users/${blockTarget}/block`, { reason: blockReason, duration: blockDuration });
      setBlockTarget(null); setBlockReason(''); setBlockDuration('permanent');
      await load();
      setDetail(await http.get(`/api/admin/user/${blockTarget}`));
    } catch (e) {
      setError(e?.message || 'Could not block that member.');
    } finally {
      setBlockBusy(false);
    }
  };

  const verifyEmail = async (id) => {
    try {
      await http.post(`/api/admin/users/${id}/verify-email`, {});
      await load();
      setDetail(await http.get(`/api/admin/user/${id}`));
    } catch (e) {
      setError(e?.message || 'Could not verify email.');
    }
  };

  // Message member (2026-12-16) — a custom email from the admin portal,
  // sent by POST /api/admin/users/:id/message and recorded in the member's
  // audit trail. Two-step send: the first click arms the button so a stray
  // tap can never fire off a half-written warning.
  const applyTemplate = (id) => {
    setMsgTemplate(id);
    setMsgArmed(false);
    setMsgFeedback(null);
    const t = MESSAGE_TEMPLATES.find((x) => x.id === id);
    if (!t) return;
    const name = (detail?.user?.display_name || selected?.display_name || '').trim();
    const firstName = name.split(/\s+/)[0] || 'there';
    setMsgSubject(t.subject);
    setMsgBody(t.body(firstName));
  };

  const sendMessage = async () => {
    if (!selected) return;
    if (!msgArmed) { setMsgArmed(true); return; }
    setMsgBusy(true);
    setMsgFeedback(null);
    try {
      await http.post(`/api/admin/users/${selected.id}/message`, { subject: msgSubject.trim(), body: msgBody.trim() });
      setMsgFeedback({ ok: true, text: `Message sent to ${selected.email}. It is recorded in the audit trail below.` });
      setMsgTemplate(''); setMsgSubject(''); setMsgBody(''); setMsgArmed(false);
      setDetail(await http.get(`/api/admin/user/${selected.id}`));
    } catch (e) {
      setMsgFeedback({ ok: false, text: e?.message || 'Could not send the message.' });
      setMsgArmed(false);
    } finally {
      setMsgBusy(false);
    }
  };

  // Mark/unmark as test (P2, 2026-11-23) — test accounts disappear from
  // browse, counts and recommendations. Until now only code migrations
  // could set this flag.
  const toggleTest = async (id, isTest) => {
    try {
      await http.post(`/api/admin/users/${id}/test`, { isTest: !isTest });
      await load();
      setDetail(await http.get(`/api/admin/user/${id}`));
      setSelected((s) => (s && s.id === id ? { ...s, is_test: !isTest } : s));
    } catch (e) {
      setError(e?.message || 'Could not change the test flag.');
    }
  };

  // Permanent delete (P2) — the server refuses admins, self-deletion and
  // any call without confirm:true; the modal's checkbox is the human half
  // of that safeguard.
  const confirmDelete = async () => {
    if (!selected) return;
    setDeleteBusy(true);
    try {
      await http.del(`/api/admin/users/${selected.id}`, { confirm: true });
      setDeleteOpen(false); setDeleteAck(false);
      setSelected(null); setDetail(null);
      await load();
    } catch (e) {
      setError(e?.message || 'Could not delete that member.');
    } finally {
      setDeleteBusy(false);
    }
  };

  const openEdit = () => {
    const u = detail?.user || {};
    // Phase 1 addendum (2026-12-17): adminUserDetail returns ONE flat
    // `user` object (profile fields included) — there is no `profile`
    // key. Reading detail.profile made EVERY profile field open blank,
    // and the first save then wiped the member's city/country. Prefill
    // from the flat record, falling back to the list row.
    const p = detail?.profile || detail?.user || {};
    const sel = selected || {};
    setEditForm({
      display_name: u.display_name || sel.display_name || '',
      city: p.city || sel.city || '', country: p.country || sel.country || '', age: p.age || '',
      bio: p.bio || '', profession: p.profession || '',
      education_level: p.education_level || '', marital_status: p.marital_status || '',
      height_cm: p.height_cm || '', photo_url: p.photo_url || '',
      prayer: p.prayer || '', marja: p.marja || '', languages: p.languages || '', sect: p.sect || '',
    });
    setUploadError('');
    setUploadBusy(false);
    if (fileRef.current) fileRef.current.value = '';
    setEditOpen(true);
  };

  // Admin photo upload. Applies immediately server-side (profiles.photo_url is
  // updated and the old uploaded file removed) — the edit form then carries
  // the new photo URL, so Save persists it alongside the other fields.
  const uploadPhoto = async (file) => {
    if (!file || !selected) return;
    setUploadBusy(true);
    setUploadError('');
    try {
      const fd = new FormData();
      fd.append('photo', file);
      const res = await http.upload(`/api/admin/users/${selected.id}/photo`, fd);
      setEditForm((f) => ({ ...f, photo_url: res.photo }));
      setPhotoVersion((v) => v + 1);
    } catch (e) {
      setUploadError(e?.message || 'Photo upload failed.');
    } finally {
      setUploadBusy(false);
      if (fileRef.current) fileRef.current.value = '';
    }
  };

  const saveEdit = async () => {
    if (!selected) return;
    setEditBusy(true);
    try {
      await http.patch(`/api/admin/users/${selected.id}`, editForm);
      setEditOpen(false);
      await load();
      setDetail(await http.get(`/api/admin/user/${selected.id}`));
    } catch (e) {
      setError(e?.message || 'Could not save changes.');
    } finally {
      setEditBusy(false);
    }
  };

  return (
    <Layout>
      <main className="max-w-6xl mx-auto px-4 sm:px-6 py-8">
        <header className="flex flex-wrap items-end justify-between gap-4 mb-6">
          <div>
            <h1 className="text-2xl font-bold text-ink flex items-center gap-2">
              {seededOnly ? 'Seed Members' : 'Members'}
              {seededOnly && (
                <span className="inline-flex items-center gap-1 text-[11px] font-bold px-2 py-0.5 rounded-full bg-warning/10 text-warning">
                  <Sprout className="w-3 h-3" /> Seeded profiles
                </span>
              )}
            </h1>
            <p className="text-sm text-muted mt-1">
              {seededOnly ? (
                <>Showing synthetic seeder profiles only. <button onClick={() => setSearchParams({})} className="text-primary hover:underline font-semibold">Show all members</button></>
              ) : (
                'Search by email, display name or member id.'
              )}
            </p>
          </div>
          <div className="flex items-center gap-2">
            {!seededOnly && (
              <button onClick={() => setShowTest((v) => !v)}
                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border ${showTest ? 'border-warning/50 text-warning bg-warning/10' : 'border-line/20 text-muted hover:border-line/40'}`}
                title="QA/test accounts are hidden by default">
                {showTest ? 'Hide test accounts' : 'Show test accounts'}
              </button>
            )}
            <button onClick={load} disabled={loading}
            className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-elevated text-muted border border-line/20 hover:border-line/40 disabled:opacity-50">
            <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} /> Refresh
          </button>
          </div>
        </header>

        <div className="relative mb-5">
          <Search className="absolute left-3.5 top-1/2 -translate-y-1/2 w-4 h-4 text-muted" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search members"
            className="input w-full pl-10" aria-label="Search members" />
        </div>

        {error && (
          <div className="mb-4 rounded-xl border border-line/20 bg-elevated p-3 text-sm text-muted">{error}</div>
        )}

        {loading && !data.rows.length ? (
          <div className="space-y-2">{[0, 1, 2].map((i) => <div key={i} className="skeleton h-14 rounded-xl" />)}</div>
        ) : !data.rows.length ? (
          <div className="empty-state">
            <div className="text-muted mb-3 flex justify-center"><Users className="w-12 h-12" /></div>
            <h2 className="empty-state-title">No members found</h2>
            <p className="empty-state-text">
              {q ? `Nothing matched "${q}". Try an email, a display name or a full member id.`
                  : 'There are no members yet.'}
            </p>
          </div>
        ) : (
          <div className="rounded-xl border border-line/20 bg-elevated overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-hover/50">
                <tr className="text-left text-xs text-muted">
                  <th className="px-4 py-3 font-semibold">Member</th>
                  <th className="px-4 py-3 font-semibold">Location</th>
                  <th className="px-4 py-3 font-semibold">Role</th>
                  <th className="px-4 py-3 font-semibold">Status</th>
                  <th className="px-4 py-3" />
                </tr>
              </thead>
              <tbody>
                {data.rows.map((r) => (
                  <tr key={r.id} className="border-t border-line/15 hover:bg-hover/30 transition-colors">
                    <td className="px-4 py-3">
                      <div className="flex items-center gap-3">
                        <MemberPhoto userId={r.id} hasPhoto={!!r.has_photo} reloadKey={photoVersion}
                          className="w-10 h-10 rounded-lg flex-shrink-0" />
                        <div className="min-w-0">
                      <p className="font-semibold text-ink">
                        {r.display_name}
                        {r.is_seeded && (
                          <span title="Seeded profile" className="ml-1.5 text-[10px] font-bold px-1.5 py-0.5 rounded bg-warning/10 text-warning align-middle">seed</span>
                        )}
                        {r.is_test && (
                          <span title="QA/test account" className="ml-1.5 text-[10px] font-bold px-1.5 py-0.5 rounded bg-hover text-muted align-middle">test</span>
                        )}
                      </p>
                      <p className="text-xs text-muted flex items-center gap-1"><Mail className="w-3 h-3" />{r.email}</p>
                        </div>
                      </div>
                    </td>
                    <td className="px-4 py-3 text-xs text-muted">{[r.city, r.country].filter(Boolean).join(', ') || '-'}</td>
                    <td className="px-4 py-3"><span className="text-xs font-semibold px-2 py-0.5 rounded-full bg-hover">{r.role}</span></td>
                    <td className="px-4 py-3">
                      <div className="flex items-center gap-1.5">
                        {r.email_verified && <span title="Email verified" className="text-primary"><ShieldCheck className="w-4 h-4" /></span>}
                        {r.id_verified && <span title="ID verified" className="text-success"><ShieldCheck className="w-4 h-4" /></span>}
                        {r.is_blocked && <span title="Blocked" className="text-danger"><Ban className="w-4 h-4" /></span>}
                        {!r.email_verified && !r.id_verified && !r.is_blocked && <span className="text-xs text-muted">Unverified</span>}
                      </div>
                    </td>
                    <td className="px-4 py-3 text-right">
                      <button onClick={() => open(r)}
                        className="px-2.5 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted hover:border-line/50">
                        View
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        <div className="flex items-center justify-between mt-4">
          {/* A real total beats "25+": the operator can tell whether the page is showing
              everything or a slice of something much larger. */}
          <p className="text-xs text-muted">
  Showing {data.rows.length}{data.total ? ` of ${data.total}` : ''}{data.hasMore ? ' — more available' : ''}
</p>
          <div className="flex items-center gap-2">
            <button onClick={() => setLimit((l) => Math.max(25, l - 25))} disabled={limit <= 25}
              className="px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/20 text-muted disabled:opacity-40">Fewer</button>
            <button onClick={() => setLimit((l) => l + 25)} disabled={!data.hasMore}
              className="px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/20 text-muted disabled:opacity-40">More</button>
          </div>
        </div>
{selected && (
          <div className="fixed inset-0 z-50 flex justify-end" role="dialog" aria-label={`Member ${selected.display_name}`}>
            <div className="absolute inset-0" onClick={() => setSelected(null)} />
            <aside className="relative w-full max-w-lg bg-elevated border-l border-line/20 overflow-y-auto p-6">
              <button onClick={() => setSelected(null)} aria-label="Close"
                className="absolute right-4 top-4 text-muted hover:text-ink"><X className="w-5 h-5" /></button>
              <h2 className="text-lg font-bold text-ink pr-8">{detail?.user?.display_name || selected.display_name}</h2>
              <p className="text-xs text-muted mt-0.5 break-all">{detail?.user?.email || selected.email}</p>
              {(detail?.user?.has_photo ?? selected.has_photo) && (
                <div className="mt-4">
                  <MemberPhoto userId={selected.id} hasPhoto reloadKey={photoVersion}
                    className="w-full max-w-[240px] aspect-[4/4.6] rounded-2xl" />
                  <p className="text-[11px] text-muted mt-1.5">
                    The member&rsquo;s photo as stored — shown here to admins only, whatever their photo
                    privacy setting{detail?.user?.photos_visibility ? ` (theirs: ${detail.user.photos_visibility})` : ''}.
                  </p>
                </div>
              )}
              {selected.is_blocked ? (
                <button onClick={() => unblock(selected.id)}
                  className="mt-3 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted">
                  <Ban className="w-3.5 h-3.5" /> Unblock this member
                </button>
              ) : (
                <button onClick={() => setBlockTarget(selected.id)}
                  className="mt-3 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border border-danger/40 text-danger hover:bg-danger/10">
                  <Ban className="w-3.5 h-3.5" /> Restrict / ban this member
                </button>
              )}
              {!selected.email_verified && (
                <button onClick={() => verifyEmail(selected.id)}
                  className="mt-3 ml-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted">
                  <Check className="w-3.5 h-3.5" /> Verify email
                </button>
              )}
              <button onClick={openEdit}
                className="mt-3 ml-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted">
                <Pencil className="w-3.5 h-3.5" /> Edit details
              </button>
              <button onClick={() => toggleTest(selected.id, !!selected.is_test)}
                className="mt-3 ml-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted">
                <FlaskConical className="w-3.5 h-3.5" /> {selected.is_test ? 'Unmark as test' : 'Mark as test'}
              </button>
              <div className="mt-4 pt-4 border-t border-line/20">
                <button onClick={() => { setDeleteAck(false); setDeleteOpen(true); }}
                  className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold border border-danger/40 text-danger hover:bg-danger/10">
                  <Trash2 className="w-3.5 h-3.5" /> Delete member permanently
                </button>
                <p className="text-[11px] text-muted mt-1.5">
                  Removes the account, profile, messages and interests for good. The exit is recorded in Deleted Profiles, like a member leaving on their own.
                </p>
              </div>
              <div className="mt-4 pt-4 border-t border-line/20">
                <h3 className="text-xs font-semibold text-muted uppercase tracking-wide mb-2 flex items-center gap-1.5">
                  <Mail className="w-3.5 h-3.5" /> Message member
                </h3>
                <p className="text-[11px] text-muted mb-2">
                  Emails this member from the Shia Rishta admin team. Sent messages are recorded under
                  “Admin actions on this member” below.
                </p>
                <label className="text-[11px] font-semibold text-muted block mb-1">Template</label>
                <select value={msgTemplate} onChange={(e) => applyTemplate(e.target.value)}
                  className="input w-full mb-2" aria-label="Message template">
                  <option value="">No template — write your own</option>
                  {MESSAGE_TEMPLATES.map((t) => (
                    <option key={t.id} value={t.id}>{t.label}</option>
                  ))}
                </select>
                <label className="text-[11px] font-semibold text-muted block mb-1">Subject</label>
                <input value={msgSubject} maxLength={120}
                  onChange={(e) => { setMsgSubject(e.target.value); setMsgArmed(false); }}
                  placeholder="e.g. Please correct your date of birth on Shia Rishta"
                  className="input w-full mb-2" aria-label="Message subject" />
                <label className="text-[11px] font-semibold text-muted block mb-1">Message</label>
                <textarea value={msgBody} maxLength={4000} rows={7}
                  onChange={(e) => { setMsgBody(e.target.value); setMsgArmed(false); }}
                  placeholder="Write the message to this member…"
                  className="input w-full mb-1" aria-label="Message body" />
                <p className="text-[11px] text-muted mb-2">{msgBody.length}/4000 characters</p>
                {msgFeedback && (
                  <div className={`mb-2 rounded-lg border p-2.5 text-xs ${msgFeedback.ok ? 'border-success/40 text-success' : 'border-danger/40 text-danger'}`}>
                    {msgFeedback.text}
                  </div>
                )}
                <div className="flex items-center gap-2">
                  <button onClick={sendMessage}
                    disabled={msgBusy || !msgSubject.trim() || !msgBody.trim()}
                    className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold text-white disabled:opacity-40 ${msgArmed ? 'bg-danger' : 'bg-primary'}`}>
                    {msgBusy ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <Send className="w-3.5 h-3.5" />}
                    {msgBusy ? 'Sending…' : msgArmed ? `Confirm send to ${selected.email}` : 'Send message'}
                  </button>
                  {msgArmed && !msgBusy && (
                    <button onClick={() => setMsgArmed(false)}
                      className="px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted">
                      Cancel
                    </button>
                  )}
                </div>
              </div>
              {detailBusy && <div className="skeleton h-40 rounded-xl mt-4" />}
              {!detailBusy && detail && (
                <div className="space-y-5 mt-5">
                  {[
                    { label: 'Reports', rows: detail.reports, render: (x) => `${x.reason} (${x.status})` },
                    { label: 'Verifications', rows: detail.verifications, render: (x) => `${x.kind} - ${x.status}` },
                    { label: 'Interests', rows: detail.interests, render: (x) => `${x.from_user_id === selected.id ? 'sent to' : 'received from'} ${x.from_user_id === selected.id ? x.to_user_id : x.from_user_id}` },
                    { label: 'Admin actions on this member', rows: detail.audit, render: (x) => `${x.action} by ${x.actor_email || 'system'}` },
                  ].map(({ label, rows, render }) => (
                    <section key={label}>
                      <h3 className="text-xs font-semibold text-muted uppercase tracking-wide mb-2">{label} ({rows.length})</h3>
                      {!rows.length ? <p className="text-xs text-muted">None</p> : (
                        <ul className="space-y-1">
                          {rows.map((x, i) => (
                            <li key={x.id || i} className="text-xs text-ink bg-hover/40 rounded px-2.5 py-1.5 truncate">{render(x)}</li>
                          ))}
                        </ul>
                      )}
                    </section>
                  ))}
                  <section>
                    <h3 className="text-xs font-semibold text-muted uppercase tracking-wide mb-2">Messages</h3>
                    <p className="text-xs text-muted flex items-center gap-1.5">
                      <History className="w-3.5 h-3.5" />{detail.messageCount} sent or received
                    </p>
                  </section>
                </div>
              )}
            </aside>
          </div>
        )}

        {/* Delete member confirm modal (P2) */}
        {deleteOpen && selected && (
          <div className="fixed inset-0 z-[60] flex items-center justify-center p-4" role="dialog" aria-label="Delete member">
            <div className="absolute inset-0 bg-black/60" onClick={() => !deleteBusy && setDeleteOpen(false)} />
            <div className="relative rounded-2xl p-6 w-full max-w-md" style={{ background: '#161b22', border: '1px solid #21262d' }}>
              <h2 className="text-lg font-bold mb-2" style={{ color: '#f0f6fc' }}>Delete this member permanently?</h2>
              <p className="text-sm mb-1" style={{ color: '#f0f6fc' }}>{selected.display_name}</p>
              <p className="text-xs mb-4 break-all" style={{ color: '#8b949e' }}>{selected.email}</p>
              <p className="text-sm mb-4" style={{ color: '#8b949e' }}>
                The account, profile, photos, messages, interests and sessions are removed and cannot be
                restored. This is recorded in the audit trail and in Deleted Profiles.
              </p>
              <label className="flex gap-2 items-start cursor-pointer mb-5">
                <input type="checkbox" checked={deleteAck} onChange={(e) => setDeleteAck(e.target.checked)} className="mt-0.5" />
                <span className="text-sm" style={{ color: '#f0f6fc' }}>I understand this is permanent</span>
              </label>
              <div className="flex gap-3 justify-end">
                <button onClick={() => setDeleteOpen(false)} disabled={deleteBusy}
                  className="px-4 py-2 rounded-lg text-sm font-semibold disabled:opacity-40"
                  style={{ border: '1px solid #21262d', color: '#8b949e' }}>
                  Cancel
                </button>
                <button onClick={confirmDelete} disabled={!deleteAck || deleteBusy}
                  className="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg text-sm font-semibold text-white disabled:opacity-40"
                  style={{ background: '#da3633' }}>
                  {deleteBusy && <Loader2 className="w-4 h-4 animate-spin" />}
                  Delete permanently
                </button>
              </div>
            </div>
          </div>
        )}

        {/* Edit user modal */}
        {editOpen && selected && (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-label="Edit member">
            <div className="absolute inset-0 bg-black/60" onClick={() => !editBusy && setEditOpen(false)} />
            <div className="relative rounded-2xl p-6 w-full max-w-lg max-h-[85vh] overflow-y-auto" style={{ background: '#161b22', border: '1px solid #21262d' }}>
              <h2 className="text-lg font-bold mb-4" style={{ color: '#f0f6fc' }}>Edit member</h2>
              <div className="grid grid-cols-2 gap-3">
                {[
                  ['display_name', 'Display name'], ['city', 'City'], ['country', 'Country'], ['age', 'Age'],
                  ['profession', 'Profession'], ['education_level', 'Education'], ['marital_status', 'Marital status'],
                  ['height_cm', 'Height (cm)'], ['prayer', 'Prayer'], ['marja', 'Marja'], ['languages', 'Languages'], ['sect', 'Sect'],
                ].map(([k, label]) => (
                  <div key={k}>
                    <label className="text-[11px] font-semibold block mb-1" style={{ color: '#8b949e' }}>{label}</label>
                    <input value={editForm[k] || ''} onChange={e => setEditForm(f => ({ ...f, [k]: e.target.value }))}
                      className="w-full rounded-lg px-3 py-2 text-sm"
                      style={{ background: '#0d1117', border: '1px solid #21262d', color: '#f0f6fc' }} />
                  </div>
                ))}
                <div className="col-span-2">
                  <label className="text-[11px] font-semibold block mb-1" style={{ color: '#8b949e' }}>Photo</label>
                  <div className="flex items-start gap-3">
                    {editForm.photo_url ? (
                      <MemberPhoto userId={selected.id} hasPhoto reloadKey={photoVersion}
                        className="w-20 h-20 rounded-xl flex-shrink-0"
                        style={{ border: '1px solid #21262d' }} />
                    ) : (
                      <div className="w-20 h-20 rounded-xl flex-shrink-0 flex items-center justify-center text-[10px]"
                        style={{ background: '#0d1117', border: '1px dashed #21262d', color: '#8b949e' }}>
                        No photo
                      </div>
                    )}
                    <div className="flex-1">
                      <label
                        className={`inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-bold cursor-pointer ${uploadBusy ? 'opacity-50 pointer-events-none' : ''}`}
                        style={{ background: '#238636', color: '#fff' }}>
                        <Upload className="w-3.5 h-3.5" />
                        {uploadBusy ? 'Uploading…' : 'Upload new photo'}
                        <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp"
                          className="sr-file-input" disabled={uploadBusy}
                          onChange={(e) => uploadPhoto(e.target.files?.[0])} />
                      </label>
                      <p className="text-[11px] mt-1.5" style={{ color: '#8b949e' }}>
                        JPEG, PNG or WebP, under 5 MB. The upload replaces the photo immediately.
                      </p>
                      {uploadError && <p className="text-xs mt-1" style={{ color: '#f85149' }}>{uploadError}</p>}
                    </div>
                  </div>
                </div>
                <div className="col-span-2">
                  <label className="text-[11px] font-semibold block mb-1" style={{ color: '#8b949e' }}>Photo URL</label>
                  <input value={editForm.photo_url || ''} onChange={e => setEditForm(f => ({ ...f, photo_url: e.target.value }))}
                    className="w-full rounded-lg px-3 py-2 text-sm"
                    style={{ background: '#0d1117', border: '1px solid #21262d', color: '#f0f6fc' }} />
                </div>
                <div className="col-span-2">
                  <label className="text-[11px] font-semibold block mb-1" style={{ color: '#8b949e' }}>Bio</label>
                  <textarea value={editForm.bio || ''} onChange={e => setEditForm(f => ({ ...f, bio: e.target.value }))} rows={3}
                    className="w-full rounded-lg px-3 py-2 text-sm"
                    style={{ background: '#0d1117', border: '1px solid #21262d', color: '#f0f6fc' }} />
                </div>
              </div>
              <div className="flex gap-2 justify-end mt-5">
                <button onClick={() => setEditOpen(false)} disabled={editBusy}
                  className="px-4 py-2 rounded-lg text-xs font-semibold" style={{ color: '#8b949e' }}>Cancel</button>
                <button onClick={saveEdit} disabled={editBusy}
                  className="px-4 py-2 rounded-lg text-xs font-bold" style={{ background: '#238636', color: '#fff' }}>
                  {editBusy ? 'Saving…' : 'Save changes'}
                </button>
              </div>
            </div>
          </div>
        )}

        {/* Block dialog — duration + reason, no window.prompt */}
        {blockTarget && (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-label="Restrict member">
            <div className="absolute inset-0 bg-black/60" onClick={() => !blockBusy && setBlockTarget(null)} />
            <div className="relative rounded-2xl p-6 w-full max-w-md" style={{ background: '#161b22', border: '1px solid #21262d' }}>
              <h2 className="text-lg font-bold mb-1" style={{ color: '#f0f6fc' }}>Restrict member</h2>
              <p className="text-xs mb-4" style={{ color: '#8b949e' }}>Temporary restrictions lift automatically. Permanent bans stay until unblocked.</p>
              <label className="text-xs font-semibold block mb-1.5" style={{ color: '#c9d1d9' }}>Duration</label>
              <div className="grid grid-cols-2 gap-2 mb-4">
                {[['24h', '24 hours'], ['7d', '7 days'], ['30d', '30 days'], ['permanent', 'Permanent ban']].map(([v, label]) => (
                  <button key={v} onClick={() => setBlockDuration(v)}
                    className="px-3 py-2 rounded-lg text-xs font-semibold"
                    style={{
                      background: blockDuration === v ? 'rgba(248,81,73,0.15)' : 'transparent',
                      border: blockDuration === v ? '1px solid #f85149' : '1px solid #21262d',
                      color: blockDuration === v ? '#f85149' : '#8b949e',
                    }}>
                    {label}
                  </button>
                ))}
              </div>
              <label className="text-xs font-semibold block mb-1.5" style={{ color: '#c9d1d9' }}>Reason (audit log)</label>
              <textarea value={blockReason} onChange={e => setBlockReason(e.target.value)} rows={3}
                placeholder="e.g. Spam messages reported by 3 members"
                className="w-full rounded-lg px-3 py-2 text-sm mb-4"
                style={{ background: '#0d1117', border: '1px solid #21262d', color: '#f0f6fc' }} />
              <div className="flex gap-2 justify-end">
                <button onClick={() => setBlockTarget(null)} disabled={blockBusy}
                  className="px-4 py-2 rounded-lg text-xs font-semibold" style={{ color: '#8b949e' }}>
                  Cancel
                </button>
                <button onClick={confirmBlock} disabled={blockBusy}
                  className="px-4 py-2 rounded-lg text-xs font-bold" style={{ background: '#da3633', color: '#fff' }}>
                  {blockBusy ? 'Applying…' : blockDuration === 'permanent' ? 'Ban permanently' : 'Restrict'}
                </button>
              </div>
            </div>
          </div>
        )}
      </main>
    </Layout>
  );
}