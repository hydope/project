import { useState, useEffect, useCallback } from 'react';
import Layout from '@/layouts/AdminLayout';
import { http } from '@/lib/api/transport';
import AiSettingsPanel from './AiSettingsPanel';
import { renderInlineLinks } from '@/lib/inlineLinks';
import { Sparkles, RefreshCw, Calendar, Send, Trash2, FileText, Eye, Image as ImageIcon, Pencil } from 'lucide-react';

/**
 * Admin content desk — AI-drafted blog posts with scheduling.
 *
 * Generated content is a draft, never a publish. An AI-drafted article about
 * marriage guidance goes live to real readers, so a human reads it, edits it and
 * decides when. The generator saves nothing on its own: it returns a draft into
 * the editor, and only an explicit save writes a row. A post the admin then
 * SCHEDULES publishes automatically at its slot (the publish-due cron) — the
 * header copy says exactly that, never "nothing goes live without you".
 */

const STATUS_TONE = {
  draft: 'text-muted bg-hover',
  scheduled: 'text-warning bg-warning/10',
  published: 'text-success bg-success/10',
};
export default function AdminContent() {
  const [posts, setPosts] = useState([]);
  // Phase 1.3: tab counts come from the server's ONE blogCounts() query
  // (payload.counts), never from counting this page of rows.
  const [blogCounts, setBlogCounts] = useState(null);
  const [dupTitles, setDupTitles] = useState([]);
  const [available, setAvailable] = useState(true);
  const [aiReady, setAiReady] = useState(false);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [flash, setFlash] = useState('');
  // 'scheduled' = pending queue (auto-published when due), 'published' = live archive
  const [postTab, setPostTab] = useState('scheduled');

  const [topic, setTopic] = useState('');
  const [angle, setAngle] = useState('');
  const [draft, setDraft] = useState(null);
  // When set, the editor below is editing this existing post (PUT) instead
  // of creating a new one (POST). The editor UI is shared on purpose.
  const [editingId, setEditingId] = useState(null);
  const [generating, setGenerating] = useState(false);
  const [scheduledFor, setScheduledFor] = useState('');
  const [busy, setBusy] = useState(false);
  const [topics, setTopics] = useState([]);
  // Pending destructive action: { kind: 'delete' | 'publish', id, title }.
  // Delete and list-Publish used to fire on one click with no confirmation.
  const [confirmAction, setConfirmAction] = useState(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const [list, status, sugg] = await Promise.all([
        http.get('/api/ai/posts'),
        // Phase 1.3: ONE key-presence check — the same admin ai-settings
        // endpoint (and the same server aiApiKey()) the settings banner
        // above reads, so the banner and "Write with AI" can never
        // disagree about whether a key exists.
        http.get('/api/admin/ai-settings').catch(() => ({ available: false })),
        http.get('/api/ai/blog-topics').catch(() => ({ topics: [] })),
      ]);
      setPosts(list.rows || []);
      setBlogCounts(list.counts || null);
      setDupTitles(list.duplicateScheduledTitles || []);
      setAvailable(list.available !== false);
      setTopics(sugg.topics || []);
      // `available` means a credential is CONFIGURED, not that the model
      // answers. The two diverge — a reasoning model can accept every request
      // and still return no text — which is why the panel also offers "Test
      // connection", a real end-to-end completion. Gating the form on
      // `available` is right: it only blocks when there is no key at all.
      setAiReady(!!status?.available);
    } catch (e) {
      setError(e?.message || 'Could not load posts.');
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const generate = async (e) => {
    e.preventDefault();
    if (!topic.trim() || generating) return;
    setGenerating(true);
    setError('');
    setFlash('');
    try {
      const res = await http.post('/api/ai/generate-post', {
        topic: topic.trim(),
        angle: angle.trim() || undefined,
      }, { timeout: 55000 });
      setDraft(res.draft);
      setEditingId(null);
      setFlash('Draft ready. Read it, edit anything, then save.');
    } catch (err) {
      setError(err?.message || 'The writer could not draft that.');
    } finally {
      setGenerating(false);
    }
  };

  const save = async (status) => {
    if (!draft) return;
    // A past datetime must never be scheduled: the old code only disabled
    // the button when no datetime was chosen at all, so a past one sailed
    // through and its fate (immediate publish vs error) was unknowable.
    if (status === 'scheduled' && scheduledFor && new Date(scheduledFor) <= new Date()) {
      setError('Choose a future date and time to schedule.');
      return;
    }
    setBusy(true);
    setError('');
    try {
      if (editingId) {
        // Edit of an existing post — the update endpoint the status buttons
        // already use, now with the content fields too. (It does not accept
        // a cover image, which is why the image field hides in edit mode.)
        await http.put(`/api/ai/posts/${editingId}`, {
          title: draft.title,
          excerpt: draft.excerpt,
          category: draft.category,
          readTime: draft.readTime,
          body: draft.body,
          status,
          scheduledFor: status === 'scheduled' ? scheduledFor || undefined : undefined,
        });
        setFlash(status === 'published'
          ? 'Saved — the updated post is live on the blog now.'
          : status === 'scheduled'
            ? 'Saved and scheduled. It goes live automatically at that time.'
            : 'Saved. The post is now a draft and no longer live.');
      } else {
        await http.post('/api/ai/posts', {
          draft: { ...draft, status, scheduledFor: scheduledFor || undefined },
        });
        setFlash(status === 'published'
          ? 'Published — it is live on the blog now.'
          : status === 'scheduled'
            ? 'Scheduled. It goes live automatically at that time.'
            : 'Saved as a draft.');
      }
      setDraft(null);
      setEditingId(null);
      setTopic('');
      setAngle('');
      setScheduledFor('');
      await load();
    } catch (err) {
      setError(err?.message || 'Could not save that post.');
    } finally {
      setBusy(false);
    }
  };

  // Load a published post into the shared editor. The list endpoint does
  // not return bodies; the public single-post endpoint does, and it only
  // serves published posts — which is why Edit is offered for those.
  const startEdit = async (p) => {
    setBusy(true);
    setError('');
    setFlash('');
    try {
      const res = await http.get(`/api/ai/posts/${encodeURIComponent(p.slug)}`);
      const full = res?.post || res;
      if (!full || !Array.isArray(full.body)) {
        throw new Error('That post could not be loaded for editing.');
      }
      setDraft({
        title: full.title || '',
        excerpt: full.excerpt || '',
        category: full.category || 'Guidance',
        readTime: full.read_time || '5 min',
        imageUrl: full.image_url || '',
        body: full.body.map((b) => ({ t: b.t || 'p', x: b.x || '' })),
      });
      setEditingId(p.id);
      setScheduledFor('');
      setFlash(`Editing “${p.title}”. Saving replaces the live text.`);
      setTimeout(() => document.getElementById('post-editor')?.scrollIntoView({ behavior: 'smooth' }), 50);
    } catch (err) {
      setError(err?.message || 'Could not load that post for editing.');
    } finally {
      setBusy(false);
    }
  };

  const setBlock = (i, patch) =>
    setDraft((d) => ({ ...d, body: d.body.map((b, j) => (j === i ? { ...b, ...patch } : b)) }));
  const addBlock = () =>
    setDraft((d) => ({ ...d, body: [...(d.body || []), { t: 'p', x: '' }] }));
  const removeBlock = (i) =>
    setDraft((d) => ({ ...d, body: d.body.filter((_, j) => j !== i) }));

  const setStatus = async (id, status) => {
    setBusy(true);
    setError('');
    try {
      await http.put(`/api/ai/posts/${id}`, { status });
      await load();
    } catch (err) {
      setError(err?.message || 'Could not change that post.');
    } finally {
      setBusy(false);
    }
  };

  const remove = async (id) => {
    setBusy(true);
    setError('');
    try {
      await http.del(`/api/ai/posts/${id}`);
      await load();
    } catch (err) {
      setError(err?.message || 'Could not delete that post.');
    } finally {
      setBusy(false);
    }
  };

  const runConfirmed = async () => {
    if (!confirmAction) return;
    const { kind, id } = confirmAction;
    setConfirmAction(null);
    if (kind === 'delete') await remove(id);
    else await setStatus(id, 'published');
  };

  const autoSchedule = async () => {
    setBusy(true);
    setError('');
    try {
      const res = await http.post('/api/ai/posts/auto-schedule', { count: 7 });
      setFlash(res?.count
        ? `Scheduled ${res.count} draft${res.count === 1 ? '' : 's'}, one per day.`
        : 'No drafts to schedule — write or generate some first.');
      await load();
    } catch (err) {
      setError(err?.message || 'Could not auto-schedule.');
    } finally {
      setBusy(false);
    }
  };

  return (
    <Layout>
      <main className="max-w-6xl mx-auto px-4 sm:px-6 py-8">
        <header className="flex flex-wrap items-end justify-between gap-4 mb-6">
          <div>
            <h1 className="text-2xl font-bold text-ink">Content</h1>
            <p className="text-sm text-muted mt-1">
              Draft, schedule and publish articles. Drafts never publish on their own — but scheduled posts go live automatically at their slot.
            </p>
          </div>
          <div className="flex items-center gap-2">
            <button onClick={autoSchedule} disabled={busy}
              title="Schedule draft posts automatically, one per day"
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-elevated text-muted border border-line/20 hover:border-line/40 disabled:opacity-50">
              <Calendar className={`w-3.5 h-3.5 ${busy ? 'animate-spin' : ''}`} /> Auto-schedule 1/day
            </button>
            <button onClick={load} disabled={loading}
              className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-elevated text-muted border border-line/20 hover:border-line/40 disabled:opacity-50">
              <RefreshCw className={`w-3.5 h-3.5 ${loading ? 'animate-spin' : ''}`} /> Refresh
            </button>
          </div>
        </header>

        {error && (
          <div className="mb-4 rounded-xl border border-danger/30 bg-danger/5 p-3 text-sm text-danger">{error}</div>
        )}
        {flash && (
          <div className="mb-4 rounded-xl border border-success/30 bg-success/5 p-3 text-sm text-success">{flash}</div>
        )}

<AiSettingsPanel onChanged={load} />


        <section className="rounded-xl border border-line/20 bg-elevated p-5 mb-8">
          <h2 className="text-base font-bold text-ink mb-1 flex items-center gap-2">
            <Sparkles className="w-4 h-4 text-primary" /> Write with AI
          </h2>
          <p className="text-xs text-muted mb-4">
            {aiReady
              ? 'Give a topic. It returns a full draft you can edit before anything is saved.'
              : 'No API key is configured, so drafting is unavailable. Publishing and scheduling still work below.'}
          </p>

          <form onSubmit={generate} className="space-y-3">
            <div>
              <label htmlFor="topic" className="block text-sm font-semibold text-ink mb-1.5">Topic</label>
              <input id="topic" value={topic} onChange={(e) => setTopic(e.target.value)}
                placeholder="e.g. Talking to family about marriage expectations" className="input w-full"
                disabled={!aiReady || generating} required />
            </div>
            {/* Topic suggestions — tap one to fill the form */}
            {topics.length > 0 && (
              <div>
                <p className="text-xs font-semibold text-muted mb-1.5">Suggestions — tap to use</p>
                <div className="flex flex-wrap gap-1.5">
                  {topics.slice(0, 8).map((t, i) => (
                    <button key={i} type="button"
                      onClick={() => { setTopic(t.topic); setAngle(t.angle || ''); }}
                      className="text-xs px-2.5 py-1.5 rounded-full border border-line/30 text-muted hover:text-ink hover:border-line/60 text-left">
                      {t.ai && '✨ '}{t.topic}
                    </button>
                  ))}
                </div>
              </div>
            )}
            <div>
              <label htmlFor="angle" className="block text-sm font-semibold text-ink mb-1.5">Angle (optional)</label>
              <input id="angle" value={angle} onChange={(e) => setAngle(e.target.value)}
                placeholder="e.g. keep it practical, avoid quoting scripture" className="input w-full"
                disabled={!aiReady || generating} />
            </div>
            <button type="submit" disabled={!aiReady || generating || !topic.trim()}
              className="inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-semibold bg-primary text-white disabled:opacity-50">
              <Sparkles className={`w-4 h-4 ${generating ? 'animate-pulse' : ''}`} />
              {generating ? 'Writing…' : 'Draft article'}
            </button>
          </form>
        </section>
        {draft && (
          <section id="post-editor" className="rounded-xl border border-primary/30 bg-primary/5 p-5 mb-8">
            <h2 className="text-base font-bold text-ink mb-3">{editingId ? 'Edit post' : 'Review the draft'}</h2>
            <input value={draft.title} onChange={(e) => setDraft({ ...draft, title: e.target.value })}
              className="input w-full font-semibold mb-2" aria-label="Draft title" />
            <div className="flex flex-wrap gap-2 mb-3 text-xs">
              <select value={draft.category} onChange={(e) => setDraft({ ...draft, category: e.target.value })}
                className="input" aria-label="Category">
                {['Guidance', 'Safety', 'Community', 'Profiles'].map((c) => <option key={c}>{c}</option>)}
              </select>
              <input value={draft.readTime} onChange={(e) => setDraft({ ...draft, readTime: e.target.value })}
                className="input w-24" aria-label="Read time" />
              <span className="self-center text-muted">{draft.body.length} blocks</span>
            </div>
            <textarea value={draft.excerpt} onChange={(e) => setDraft({ ...draft, excerpt: e.target.value })}
              className="input w-full mb-3" rows={2} aria-label="Excerpt" />

            {/* Cover image: URL or file upload. Shows a live preview.
                Hidden in edit mode — the update endpoint cannot change a
                post's cover, and a field that silently does nothing lies. */}
            {!editingId && (
            <div className="mb-3">
              <div className="flex flex-wrap gap-2 mb-2">
                <input value={draft.imageUrl || ''} onChange={(e) => setDraft({ ...draft, imageUrl: e.target.value })}
                  className="input flex-1 min-w-[200px]" placeholder="Cover image URL (https://…)" aria-label="Cover image URL" />
                <label className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-semibold border border-line/30 text-muted cursor-pointer hover:border-primary">
                  <ImageIcon className="w-3.5 h-3.5" /> Upload
                  <input type="file" accept="image/*" className="sr-file-input" onChange={(e) => {
                    const f = e.target.files?.[0];
                    if (!f) return;
                    const rd = new FileReader();
                    rd.onload = () => setDraft(d => ({ ...d, imageUrl: rd.result }));
                    rd.readAsDataURL(f);
                  }} />
                </label>
              </div>
              {(draft.imageUrl) && (
                <img src={draft.imageUrl} alt="Cover preview" className="w-full max-h-48 object-cover rounded-lg border border-line/20" />
              )}
            </div>
            )}

            {/* Body blocks — editable text, one block per row. Links are
                written [link text](https://example.com) and render as real
                anchors on the post page (see src/lib/inlineLinks.jsx). */}
            <div className="space-y-3 mb-3">
              {draft.body.map((b, i) => (
                <div key={i} className="rounded-lg border border-line/20 bg-elevated p-3">
                  <div className="flex items-center gap-2 mb-2">
                    <select value={b.t} onChange={(e) => setBlock(i, { t: e.target.value })}
                      className="input" aria-label={`Block ${i + 1} type`}>
                      {['p', 'h2', 'ul', 'ol', 'quote'].map((t) => <option key={t} value={t}>{t}</option>)}
                    </select>
                    <button type="button" onClick={() => removeBlock(i)}
                      className="px-2 py-1.5 rounded-lg text-xs font-semibold text-muted hover:text-danger">
                      Remove block
                    </button>
                  </div>
                  <textarea value={b.x} onChange={(e) => setBlock(i, { x: e.target.value })}
                    rows={b.t === 'h2' ? 1 : 3} className="input w-full" aria-label={`Block ${i + 1} text`} />
                </div>
              ))}
              <div className="flex flex-wrap items-center gap-3">
                <button type="button" onClick={addBlock}
                  className="px-3 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted">
                  Add paragraph
                </button>
                <p className="text-[11px] text-muted">
                  Links: [link text](https://example.com) inside a paragraph, quote or list item.
                  Lists hold one item per line.
                </p>
              </div>
            </div>

            <div className="max-h-72 overflow-y-auto rounded-lg border border-line/20 bg-elevated p-4 mb-4 space-y-3">
              {draft.body.map((b, i) => {
                if (b.t === 'h2') return <h3 key={i} className="text-sm font-bold text-ink">{b.x}</h3>;
                if (b.t === 'ul' || b.t === 'ol') {
                  const items = String(b.x || '').split('\n').map(s => s.trim()).filter(Boolean);
                  const Tag = b.t === 'ol' ? 'ol' : 'ul';
                  return <Tag key={i} className="text-sm text-muted leading-relaxed list-inside ml-3" style={{ listStyleType: b.t === 'ol' ? 'decimal' : 'disc' }}>{items.map((it, j) => <li key={j}>{renderInlineLinks(it)}</li>)}</Tag>;
                }
                if (b.t === 'quote') return <blockquote key={i} className="text-sm text-ink leading-relaxed italic border-l-2 border-gold pl-3">{renderInlineLinks(b.x)}</blockquote>;
                return <p key={i} className="text-sm text-muted leading-relaxed">{renderInlineLinks(b.x)}</p>;
              })}
            </div>

            <div className="flex flex-wrap items-center gap-3">
              <input type="datetime-local" value={scheduledFor}
                onChange={(e) => setScheduledFor(e.target.value)}
                className="input" aria-label="Schedule for" />
              <button onClick={() => save('scheduled')} disabled={busy || !scheduledFor || new Date(scheduledFor) <= new Date()}
                title={scheduledFor && new Date(scheduledFor) <= new Date() ? 'Choose a future date and time' : undefined}
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-semibold border border-line/30 text-muted disabled:opacity-50">
                <Calendar className="w-3.5 h-3.5" /> Schedule
              </button>
              <button onClick={() => save('published')} disabled={busy}
                className="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg text-xs font-semibold bg-primary text-white disabled:opacity-50">
                <Send className="w-3.5 h-3.5" /> {editingId ? 'Save changes' : 'Publish now'}
              </button>
              <button onClick={() => save('draft')} disabled={busy}
                className="px-3 py-2 rounded-lg text-xs font-semibold border border-line/30 text-muted disabled:opacity-50">
                Save as draft
              </button>
              <button onClick={() => { setDraft(null); setEditingId(null); }}
                className="px-3 py-2 rounded-lg text-xs font-semibold text-muted hover:text-ink">{editingId ? 'Cancel edit' : 'Discard'}</button>
            </div>
          </section>
        )}

        {dupTitles.length > 0 && (
          <div className="mb-4 rounded-xl border border-warning/40 bg-warning/5 p-3 text-sm text-ink" role="alert">
            <strong>Duplicate scheduled titles:</strong>{' '}
            {dupTitles.map((d) => `“${d.title}” ×${d.count}`).join('; ')}.
            The queue guard now blocks new duplicates — retitle or unschedule one of each pair to clear this.
          </div>
        )}

        <section>
          <div className="flex items-center justify-between mb-3">
            <h2 className="text-base font-bold text-ink">Posts</h2>
            <div className="flex rounded-lg border border-line/30 overflow-hidden text-xs font-semibold">
              {[
                { id: 'scheduled', label: `Scheduled (${blogCounts ? blogCounts.scheduled : posts.filter(p => p.status === 'scheduled').length})` },
                { id: 'published', label: `Published (${blogCounts ? blogCounts.published : posts.filter(p => p.status === 'published').length})` },
                { id: 'draft', label: `Drafts (${blogCounts ? blogCounts.drafts : posts.filter(p => p.status === 'draft').length})` },
              ].map((t) => (
                <button key={t.id} onClick={() => setPostTab(t.id)}
                  className={`px-3 py-1.5 ${postTab === t.id ? 'bg-primary text-white' : 'text-muted hover:text-ink'}`}>
                  {t.label}
                </button>
              ))}
            </div>
          </div>
          {(() => {
            const visible = posts.filter((p) => p.status === postTab);
            if (!available) return <p className="text-sm text-muted">Post storage is not available on this database yet.</p>;
            if (loading && !posts.length) return <div className="space-y-2">{[0, 1].map((i) => <div key={i} className="skeleton h-14 rounded-xl" />)}</div>;
            if (!visible.length) return (
              <div className="empty-state">
                <div className="text-muted mb-3 flex justify-center"><FileText className="w-12 h-12" /></div>
                <h3 className="empty-state-title">
                  {postTab === 'scheduled' ? 'No scheduled posts' : postTab === 'published' ? 'Nothing published yet' : 'No drafts'}
                </h3>
                <p className="empty-state-text">
                  {postTab === 'scheduled'
                    ? 'The daily queue tops this up to 30 automatically — one goes live each day at 09:00 UTC.'
                    : postTab === 'published'
                      ? 'Scheduled posts move here automatically once their go-live time arrives.'
                      : 'Write one above and it will appear here as a draft you can schedule.'}
                </p>
              </div>
            );
            return (
            <ul className="space-y-2">
              {visible.map((p) => (
                <li key={p.id} className="flex flex-wrap items-center gap-3 rounded-xl border border-line/20 bg-elevated p-4">
                  <div className="min-w-0 flex-1">
                    <p className="text-sm font-semibold text-ink truncate">{p.title}</p>
                    <p className="text-xs text-muted truncate">
                      {p.category} · {p.read_time}
                      {p.status === 'scheduled' && p.scheduled_for && ` · goes live ${String(p.scheduled_for).slice(0, 16)}`}
                      {p.status === 'published' && p.published_at && ` · published ${String(p.published_at).slice(0, 10)}`}
                    </p>
                  </div>
                  <span className={`text-[11px] font-semibold px-2 py-0.5 rounded ${STATUS_TONE[p.status] || STATUS_TONE.draft}`}>
                    {p.status}
                  </span>
                  <div className="flex items-center gap-1.5">
                    {p.status !== 'published' && (
                      <button onClick={() => setConfirmAction({ kind: 'publish', id: p.id, title: p.title })} disabled={busy}
                        className="px-2.5 py-1.5 rounded-lg text-xs font-semibold bg-primary text-white disabled:opacity-50">Publish</button>
                    )}
                    {p.status === 'published' && (
                      <button onClick={() => startEdit(p)} disabled={busy}
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted disabled:opacity-50">
                        <Pencil className="w-3.5 h-3.5" /> Edit
                      </button>
                    )}
                    {p.status === 'published' && (!p.scheduled_for || new Date(p.scheduled_for) <= new Date()) && (
                      <a href={`/blog/${p.slug}`} target="_blank" rel="noreferrer"
                        className="inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg text-xs font-semibold border border-line/30 text-muted">
                        <Eye className="w-3.5 h-3.5" /> View
                      </a>
                    )}
                    <button onClick={() => setConfirmAction({ kind: 'delete', id: p.id, title: p.title })} disabled={busy}
                      aria-label={`Delete ${p.title}`}
                      className="p-1.5 rounded-lg text-muted hover:text-danger disabled:opacity-50">
                      <Trash2 className="w-4 h-4" />
                    </button>
                  </div>
                </li>
              ))}
            </ul>
            );
          })()}
        </section>
      </main>

      {confirmAction && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/40">
          <div role="dialog" aria-modal="true" aria-label={confirmAction.kind === 'delete' ? 'Confirm delete' : 'Confirm publish'}
            className="w-full max-w-sm rounded-xl bg-elevated border border-line/20 p-5 shadow-xl">
            <h3 className="text-base font-bold text-ink">
              {confirmAction.kind === 'delete' ? 'Delete this post?' : 'Publish this post?'}
            </h3>
            <p className="text-sm text-muted mt-2 break-words">
              “{confirmAction.title}”
              {confirmAction.kind === 'delete'
                ? ' will be permanently deleted.'
                : ' will go live on the blog immediately.'}
            </p>
            <div className="flex justify-end gap-2 mt-5">
              <button onClick={() => setConfirmAction(null)}
                className="px-3 py-2 rounded-lg text-sm font-semibold border border-line/30 text-muted">
                Cancel
              </button>
              <button onClick={runConfirmed} disabled={busy}
                className={`px-3 py-2 rounded-lg text-sm font-semibold text-white disabled:opacity-50 ${
                  confirmAction.kind === 'delete' ? 'bg-danger' : 'bg-primary'}`}>
                {confirmAction.kind === 'delete' ? 'Delete' : 'Publish'}
              </button>
            </div>
          </div>
        </div>
      )}
    </Layout>
  );
}
