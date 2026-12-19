import { usePageTitle } from '../lib/usePageTitle';
import { useState, useRef, useEffect, useCallback } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { motion } from '../lib/motion';
import Layout from '../layouts/MainLayout';
import { analytics } from '../lib/analytics';
import { computeCompatibility } from '../lib/compatibility';
import {
  Send, Search, ArrowLeft, MoreVertical, ShieldCheck, Sparkles, Check, X,
  MessageCircle, UserPlus, Info, Heart, Timer, ImagePlus, ChevronDown
} from 'lucide-react';
import { useAuthedImage } from '../lib/api/useAuthedImage';

// ── Curated icebreakers — meaningful, marriage-focused conversation starters ─
// Polite closing notes offered when a member ends a match (2026-12-17).
// Short, dignified, no blame — the difference between an unmatch and a
// block is tone, and the note is where the tone lives.
const POLITE_NOTES = [
  'JazakAllah khair for the conversation. I don’t feel we are the right fit, so I’ll step back here. May Allah bless your search.',
  'Assalamu alaikum — after thought and istikhara, I don’t think we should continue. Wishing you and your family the very best.',
  'Thank you for your time and honesty. I’m ending our match here, with duas for your search.',
];

const ICEBREAKERS = [
  "What does a peaceful home look like to you?",
  "How do you balance deen with daily work life?",
  "What role do you see family playing in the nikah process?",
  "What is one goal you are working toward this year?",
  "How would you describe your relationship with faith?",
  "What does an ideal weekend look like for your future family?",
  "What is something you are grateful for lately?",
  "What is a family tradition you would love to carry into your own home?",
  "How do you like to spend your evenings after a long day?",
  "What city feels most like home to you, and why?",
  "What is one quality you value most in a spouse?",
  "How important is living near family to you?"
];

// ── Real data — every conversation, request, and message comes from the API ──
// There are no demo conversations, no seeded threads, and no scripted members.
// An empty inbox is an honest empty inbox.
import { api } from '../lib/api/client';
import { http } from '../lib/api/transport';
import { blockMember } from '../lib/api/safety';
import { ReportFlag } from '../components/ReportFlag';
import ConfirmDialog from '../components/ConfirmDialog';
import FamilyIntroduction from '../components/FamilyIntroduction';

function initials(name) {
  const parts = String(name || 'M').trim().split(/\s+/);
  return ((parts[0]?.[0] || 'M') + (parts[1]?.[0] || '')).toUpperCase();
}

// Phase 6 (S2-2): the local timeAgo/clockTime duplicates that lived here
// parsed raw timestamps with bare `new Date(iso)`; both now come from
// lib/format, where parseServerTime normalises MySQL datetimes first.
import { timeAgo, clockTime, parseServerTime, formatDateShort } from '../lib/format';

// Matches-only presence for the chat header (2026-12-17): the server sends
// convo.presence only for mutual matches — null for everyone else.
function chatPresence(presence) {
  if (!presence) return null;
  if (presence.state === 'online') return 'Online now';
  const pt = presence.lastActiveAt ? parseServerTime(presence.lastActiveAt) : NaN;
  const t = Number.isNaN(pt) ? null : new Date(pt);
  if (!t) return null;
  const time = t.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  if (presence.state === 'today') return `Last seen today at ${time}`;
  if (presence.state === 'week') return `Last seen ${t.toLocaleDateString([], { weekday: 'short' })} at ${time}`;
  return `Last seen ${t.toLocaleDateString([], { month: 'short', day: 'numeric' })}`;
}

// Thread bubbles show the member's own local clock time (like the apps),
// not a relative label: "8:21 PM" today, "Yesterday · 8:21 PM", then
// "Dec 12 · 8:21 PM" — clockTime in lib/format (imported above).

function Avatar({ name, size = 'w-10 h-10' }) {
  return (
    <span aria-hidden
      className={`${size} rounded-full flex-shrink-0 flex items-center justify-center text-xs font-bold`}
      style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)', border: '2px solid var(--color-border)' }}>
      {initials(name)}
    </span>
  );
}

// ── (Removed: demo intro requests, seeded threads, and per-browser message ──
// stores. Requests now come from GET /api/profiles/interests/received; threads
// from GET /api/messages/:id. Nothing here is fabricated.)

// ── Messages: Request Center + Chats with Chaperone mode ───────────────────
export default function Messages() {
  usePageTitle('Messages');
  const [searchParams, setSearchParams] = useSearchParams();
  const [convos, setConvos] = useState([]);
  const [convosLoading, setConvosLoading] = useState(true);
  const [convosError, setConvosError] = useState('');
  const [messagesByConvo, setMessagesByConvo] = useState({});
  const [disappearingByConvo, setDisappearingByConvo] = useState({});
  const [closedByConvo, setClosedByConvo] = useState({});
  const [threadLoading, setThreadLoading] = useState(false);
  const [threadError, setThreadError] = useState('');
  const [requests, setRequests] = useState([]);
  const [requestsLoading, setRequestsLoading] = useState(true);
  const [requestError, setRequestError] = useState('');
  const [sentInterests, setSentInterests] = useState([]);
  const [sentLoading, setSentLoading] = useState(true);
  const [sentError, setSentError] = useState('');
  const [sending, setSending] = useState(false);
  const [sendError, setSendError] = useState('');
  // Deep-link support: ?c=<conversationId> (e.g. from notifications) opens
  // that conversation directly. Previously the param was ignored, so
  // notification taps landed on an empty inbox.
  const [activeId, setActiveId] = useState(() => searchParams.get('c'));
  const [tab, setTab] = useState('chats'); // 'chats' | 'requests' | 'sent'
  // Keep the ?c= param in sync when the user opens/closes conversations,
  // so the URL is shareable and refresh-safe.
  const selectConvo = (id) => {
    setActiveId(id);
    setSearchParams(id ? { c: id } : {}, { replace: true });
  };

  // Requests were buried in a tab nobody opened. When introductions are
  // waiting and no conversation is active, land on Requests so they are
  // impossible to miss.
  useEffect(() => {
    if (!requestsLoading && requests.length > 0 && !activeId) setTab('requests');
  }, [requestsLoading, requests.length, activeId]);
  const [search, setSearch] = useState('');
  const [notice, setNotice] = useState(null); // { ok, text } — transient safety confirmations
  // In-app block confirmation replaces window.confirm() (auto-dismissed by
  // automated browsers, silently cancelling the block).
  const [confirmBlock, setConfirmBlock] = useState(null); // convo awaiting confirmation
  const [blockBusy, setBlockBusy] = useState(false);
  const [confirmUnmatch, setConfirmUnmatch] = useState(null); // convo awaiting polite-unmatch confirmation
  const [unmatchNote, setUnmatchNote] = useState(''); // '' = end without a note
  const [unmatchBusy, setUnmatchBusy] = useState(false);
  const messagesEndRef = useRef(null);
  // Thread scroll ownership (2026-12-19): the parent drives the log element
  // directly through this ref — no closest() hunting, no scrollIntoView.
  const threadRef = useRef(null);
  const stickRef = useRef(true);
  const prevLenRef = useRef(0);
  const [unseen, setUnseen] = useState(0);
  const [convosNonce, setConvosNonce] = useState(0);

  // Load real conversations + real intro requests from the API.
  useEffect(() => {
    let alive = true;
    api.getConversations()
      .then((list) => { if (alive) setConvos(Array.isArray(list) ? list : []); })
      .catch((e) => {
        if (!alive) return;
        if (e?.status === 401) {
          // Dead session: the shell still renders the member as signed in,
          // so the old behaviour parked them on a misleading "couldn't
          // load" card forever (Syed's laptop, 2026-12-18). Clear the token
          // and go to the login page — the honest state.
          try { localStorage.removeItem('sh_token'); } catch { /* ignore */ }
          window.location.assign('/auth/login');
          return;
        }
        setConvosError('Could not load your conversations.');
      })
      .finally(() => { if (alive) setConvosLoading(false); });
    api.getReceivedInterests()
      .then((list) => { if (alive) setRequests(Array.isArray(list) ? list : []); })
      .catch(() => { if (alive) setRequests([]); })
      .finally(() => { if (alive) setRequestsLoading(false); });
    // Sent interests: if the endpoint 404s (older deploy), degrade to the
    // empty state rather than erroring the page.
    api.getSentInterests()
      .then((list) => { if (alive) setSentInterests(Array.isArray(list) ? list : []); })
      .catch(() => { if (alive) setSentInterests([]); })
      .finally(() => { if (alive) setSentLoading(false); });
    return () => { alive = false; };
  }, [convosNonce]);

  const retryConvos = () => {
    setConvosError('');
    setConvosLoading(true);
    setConvosNonce((n) => n + 1);
  };

  // Load the thread when a conversation is opened, then keep it fresh.
  // Previously the thread loaded exactly once — new messages from the other
  // person never appeared until a full page reload.
  const loadThread = useRef(null);
  loadThread.current = async (cid, silent = false) => {
    if (!silent) { setThreadLoading(true); setThreadError(''); }
    try {
      const res = await api.getMessages(cid);
      // Server returns { messages, disappearing_after }; be tolerant of the
      // legacy bare-array shape too.
      const msgs = Array.isArray(res) ? res : (res?.messages ?? []);
      const disappearing = Array.isArray(res) ? 0 : (res?.disappearing_after ?? 0);
      setDisappearingByConvo((prev) => ({ ...prev, [cid]: disappearing }));
      if (res && !Array.isArray(res)) {
        setClosedByConvo((prev) => ({ ...prev, [cid]: { closed: !!res.closed, byMe: !!res.closed_by_me, at: res.closed_at || null } }));
      }
      const normalized = msgs.map((m) => ({
        id: m.id,
        sender: m.senderId === 'me' ? 'me' : 'them',
        text: m.text,
        time: clockTime(m.timestamp),
        // Image messages (2026-11-10): the server carries `type` + the
        // gated `image` URL; the bubble renders it through useAuthedImage.
        type: m.type === 'image' ? 'image' : 'text',
        image: m.image || null,
      }));
      setMessagesByConvo((prev) => {
        const existing = prev[cid] || [];
        const seen = new Set(existing.map((m) => m.id));
        const merged = [...existing];
        for (const m of normalized) {
          if (!seen.has(m.id)) { merged.push(m); seen.add(m.id); }
        }
        // Keep chronological order by id fallback
        return { ...prev, [cid]: merged };
      });
    } catch {
      if (!silent) setThreadError('Could not load these messages.');
    } finally {
      if (!silent) setThreadLoading(false);
    }
  };

  useEffect(() => {
    if (!activeId) return;
    // Only do the full loading state the first time this thread opens.
    if (!messagesByConvo[activeId]) loadThread.current(activeId, false);
    const poll = setInterval(() => loadThread.current(activeId, true), 3000);
    return () => clearInterval(poll);
  }, [activeId]);

  // Keep the conversation list (unread badges, last message) fresh too.
  // 10s: shared hosting has no persistent process for true push, so polling
  // is the realtime mechanism — 10s keeps badges honest without hammering it.
  useEffect(() => {
    const poll = setInterval(() => {
      api.getConversations()
        .then((list) => setConvos(Array.isArray(list) ? list : []))
        .catch(() => {});
    }, 10000);
    return () => clearInterval(poll);
  }, []);

  const activeConvo = convos.find((c) => c.id === activeId) || null;
  const messages = activeId ? (messagesByConvo[activeId] || []) : [];

  // Thread scroll management (rewritten 2026-12-19, root cause measured on
  // the live thread: the log div was missing min-h-0, so it grew to its full
  // content height — 1,463px in an 895px shell — and every scroll/focus
  // action shifted the overflow-hidden ancestors instead). Rules here:
  // opening a conversation lands on the latest message; new messages follow
  // only while the member is already at the bottom; when they have scrolled
  // up to read, a "new messages" pill counts what arrived instead of
  // yanking the thread. Never scrollIntoView — it drags every scrollable
  // ancestor including the window.
  const scrollThreadToBottom = useCallback(() => {
    const scroller = threadRef.current;
    if (scroller) scroller.scrollTop = scroller.scrollHeight;
  }, []);

  useEffect(() => {
    stickRef.current = true;
    prevLenRef.current = 0;
    setUnseen(0);
  }, [activeId]);

  useEffect(() => {
    const prev = prevLenRef.current;
    prevLenRef.current = messages.length;
    if (threadLoading) return undefined;
    if (stickRef.current) {
      scrollThreadToBottom();
      // Late layout (images, fonts) can grow the thread after the first
      // jump — re-assert on the next frame and once shortly after, but
      // only while the member is still parked at the bottom.
      const raf = requestAnimationFrame(() => { if (stickRef.current) scrollThreadToBottom(); });
      const t = setTimeout(() => { if (stickRef.current) scrollThreadToBottom(); }, 250);
      return () => { cancelAnimationFrame(raf); clearTimeout(t); };
    }
    if (messages.length > prev) setUnseen((n) => n + (messages.length - prev));
    return undefined;
  }, [messages.length, activeId, threadLoading, scrollThreadToBottom]);

  // Pin-keeping: content inside the thread can grow after the initial
  // jump (webfont swap, async cards settling) — measured at ~60px on the
  // live thread, enough to leave the latest message below the fold. While
  // the member is parked at the bottom, any growth of the thread's inner
  // content re-pins it. When they scroll up, the observer stands down.
  useEffect(() => {
    const scroller = threadRef.current;
    if (!scroller || typeof ResizeObserver === 'undefined') return undefined;
    const content = scroller.querySelector(':scope > div');
    if (!content) return undefined;
    const ro = new ResizeObserver(() => { if (stickRef.current) scrollThreadToBottom(); });
    ro.observe(content);
    // The log's own box can shrink late too (the intro/compat card above
    // it arrives async and takes height) — that grows the scrollable
    // distance by the same amount, so watch the scroller itself as well.
    ro.observe(scroller);
    return () => ro.disconnect();
  }, [activeId, activeConvo, scrollThreadToBottom]);

  const handleThreadScroll = () => {
    const scroller = threadRef.current;
    if (!scroller) return;
    const dist = scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight;
    stickRef.current = dist < 140;
    if (stickRef.current) setUnseen(0);
  };

  const jumpToLatest = () => {
    stickRef.current = true;
    setUnseen(0);
    scrollThreadToBottom();
  };

  // The pane can mount AFTER the thread data has already loaded (the
  // conversation list resolves separately), in which case no state change
  // remains to trigger the scroll effect above. The pane calls this on
  // mount so an opened conversation always lands on its latest message,
  // with the same late-layout re-asserts.
  const handleThreadMount = useCallback(() => {
    if (!stickRef.current) return;
    scrollThreadToBottom();
    requestAnimationFrame(() => { if (stickRef.current) scrollThreadToBottom(); });
    setTimeout(() => { if (stickRef.current) scrollThreadToBottom(); }, 250);
  }, [scrollThreadToBottom]);

  const sendMessage = async (text) => {
    const t = (text || '').trim();
    if (!t || !activeId || sending) return;
    setSending(true);
    setSendError('');
    try {
      const saved = await api.sendMessage(activeId, t);
      stickRef.current = true;
      setMessagesByConvo((prev) => {
        const list = prev[activeId] || [];
        const savedMsg = { id: saved.id || `m${Date.now()}`, sender: 'me', text: saved.text || t, time: clockTime(saved.timestamp || new Date().toISOString()) };
        // The 3s thread poll may already have merged this very message
        // while the POST was in flight — appending blindly rendered the
        // sender's own message twice (Syed's thread, 2026-12-18).
        if (list.some((m) => m.id === savedMsg.id)) return prev;
        return { ...prev, [activeId]: [...list, savedMsg] };
      });
      setConvos((prev) => prev.map((c) => (c.id === activeId ? { ...c, lastMessage: t } : c)));
      analytics.track('message_sent', { thread: activeId });
    } catch (e) {
      // Surface the server's actual reason (e.g. "Please verify your email…")
      // instead of blaming the connection — a wrong error message sends the
      // member debugging their wifi for a problem they cannot fix that way.
      setSendError(e?.payload?.error || e?.cause?.payload?.error || 'Could not send. Check your connection and try again.');
    } finally {
      setSending(false);
    }
  };

  // Send a photo in the chat (2026-11-10): same gates as text (verified
  // email + mutual interest, enforced server-side) and the same photo
  // validation pipeline (byte-sniff, 5 MB, EXIF strip). Fast client checks
  // only — the server re-validates the real bytes.
  const sendImage = async (file) => {
    if (!file || !activeId || sending) return;
    if (file.size > 5_000_000) {
      setSendError('Photo must be under 5 MB.');
      return;
    }
    if (!/^image\/(jpeg|png|webp)$/.test(file.type || '')) {
      setSendError('Photo must be a JPEG, PNG or WebP image.');
      return;
    }
    setSending(true);
    setSendError('');
    try {
      const saved = await api.sendImage(activeId, file);
      stickRef.current = true;
      setMessagesByConvo((prev) => {
        const list = prev[activeId] || [];
        const savedMsg = { id: saved.id || `m${Date.now()}`, sender: 'me', text: '', time: clockTime(saved.timestamp || new Date().toISOString()), type: 'image', image: saved.image || null };
        if (list.some((m) => m.id === savedMsg.id)) return prev;
        return { ...prev, [activeId]: [...list, savedMsg] };
      });
      setConvos((prev) => prev.map((c) => (c.id === activeId ? { ...c, lastMessage: 'Sent a photo' } : c)));
    } catch (e) {
      setSendError(e?.payload?.error || e?.cause?.payload?.error || 'Could not send that photo.');
    } finally {
      setSending(false);
    }
  };

  const respondToRequest = async (userId, accept) => {
    const req = requests.find((r) => r.userId === userId);
    if (!req) return;
    setRequestError('');
    try {
      if (accept) {
        // Accepting expresses mutual interest and opens the real conversation.
        await api.expressInterest(userId);
        const { id: convoId } = await api.startConversation(userId);
        setRequests((prev) => prev.filter((r) => r.userId !== userId));
        setConvos((prev) => [
          { id: convoId, participantId: userId, participantName: req.name, lastMessage: '', timestamp: new Date().toISOString(), unread: false },
          ...prev.filter((c) => c.id !== convoId),
        ]);
        selectConvo(convoId);
        setTab('chats');
      } else {
        await api.declineInterest(userId);
        setRequests((prev) => prev.filter((r) => r.userId !== userId));
      }
    } catch (e) {
      // Keep the request visible so the member can retry — never silently drop it.
      // Surface the reason: most often the email-verification gate on messaging.
      const msg = (e && e.message) || '';
      setRequestError(
        /verify/i.test(msg)
          ? 'Please verify your email to accept introductions and start conversations. Check your inbox for the verification link.'
          : (msg || 'Could not respond to this request. Please try again.')
      );
    }
  };

  // Withdraw a sent interest (DELETE /api/profiles/:id/interest). The row is
  // removed only on success; on failure it stays so the member can retry.
  const withdrawSentInterest = async (userId) => {
    setSentError('');
    try {
      await api.withdrawInterest(userId);
      setSentInterests((prev) => prev.filter((r) => r.userId !== userId));
    } catch (e) {
      setSentError((e && e.message) || 'Could not withdraw this interest. Please try again.');
    }
  };

  // Block the other participant from inside a conversation. The conversation is
  // removed from the inbox immediately and the server cuts messaging both ways.
  const handleBlock = (convo) => setConfirmBlock(convo);

  const confirmBlockNow = async () => {
    const convo = confirmBlock;
    if (!convo || blockBusy) return;
    const name = convo.participantName || 'this member';
    setBlockBusy(true);
    try {
      await blockMember(String(convo.participantId || ''));
      setConvos((prev) => prev.filter((c) => c.id !== convo.id));
      setMessagesByConvo((prev) => {
        const next = { ...prev };
        delete next[convo.id];
        return next;
      });
      if (activeId === convo.id) selectConvo(null);
      setNotice({ ok: true, text: `${name} is blocked — the conversation was removed and messaging is off.` });
      analytics.track('member_blocked', { thread: convo.id });
      setConfirmBlock(null);
    } catch (e) {
      setNotice({ ok: false, text: e.message || 'Could not block this member.' });
    } finally {
      setBlockBusy(false);
    }
  };

  // Polite unmatch: ends the match for both members and closes the thread,
  // optionally with a kind closing note. Not a block — no safety record,
  // and the pair can match again if both ever choose to.
  const handleUnmatch = (convo) => { setUnmatchNote(POLITE_NOTES[0]); setConfirmUnmatch(convo); };

  const confirmUnmatchNow = async () => {
    const convo = confirmUnmatch;
    if (!convo || unmatchBusy) return;
    const name = convo.participantName || 'this member';
    setUnmatchBusy(true);
    try {
      await api.unmatchConversation(convo.id, unmatchNote || '');
      setClosedByConvo((prev) => ({ ...prev, [convo.id]: { closed: true, byMe: true, at: new Date().toISOString() } }));
      setConvos((prev) => prev.map((c) => (c.id === convo.id ? { ...c, closed: true } : c)));
      setConfirmUnmatch(null);
      setNotice({ ok: true, text: `You ended the match with ${name} politely. The conversation is closed.` });
      if (loadThread.current) loadThread.current(convo.id);
    } catch (e) {
      setNotice({ ok: false, text: e.message || 'Could not end this match.' });
    } finally {
      setUnmatchBusy(false);
    }
  };

  const filteredConvos = convos.filter((c) => (c.participantName || '').toLowerCase().includes(search.toLowerCase()));
  const totalUnread = convos.reduce((n, c) => n + (c.unread ? 1 : 0), 0);

  return (
    <Layout>
      <main className="chat-shell flex flex-col overflow-hidden" style={{ background: 'var(--bg)' }}>
        {notice && (
          <div
            role="status"
            className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm font-medium flex-shrink-0"
            style={{
              background: notice.ok ? 'var(--color-success-subtle, #eef7ee)' : 'var(--color-danger-subtle, #fdecec)',
              color: notice.ok ? 'var(--color-success, #1e7e34)' : 'var(--color-danger, #c0392b)',
              borderBottom: '1px solid var(--color-border)',
            }}
          >
            <span>{notice.text}</span>
            <button onClick={() => setNotice(null)} aria-label="Dismiss" className="p-1 hover:opacity-70">
              <X className="w-4 h-4" />
            </button>
          </div>
        )}
        <div className="flex flex-1 overflow-hidden min-h-0">
        {/* ── Sidebar ── */}
        <div className={`w-full md:w-80 lg:w-96 flex-col ${activeId ? 'hidden md:flex' : 'flex'}`}
          style={{ borderRight: '1px solid var(--border)' }}>
          <div className="p-4" style={{ borderBottom: '1px solid var(--border)' }}>
            <h1 className="text-xl font-bold text-ink mb-3">Messages</h1>
            {/* Tabs */}
            <div className="flex gap-2 mb-4">
              {[{ id: 'chats', label: 'Chats', badge: totalUnread }, { id: 'requests', label: 'Requests', badge: requests.length }, { id: 'sent', label: 'Sent', badge: sentInterests.length }].map(t => (
                <button key={t.id} onClick={() => setTab(t.id)} aria-pressed={tab === t.id}
                  className={'btn btn-' + (tab === t.id ? 'primary' : 'ghost') + ' mb-2'}>
                  {t.label}
                  {t.badge > 0 && (
                    <span className="badge badge-secondary ml-2">{t.badge}</span>
                  )}
                </button>
              ))}
            </div>
            {tab === 'chats' && (
              <div className="relative">
                <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4" style={{ color: 'var(--color-ink-tertiary)' }} />
                <input type="text" value={search} onChange={e => setSearch(e.target.value)}
                  placeholder="Search conversations…" aria-label="Search conversations"
                  className="input w-full input-with-icon" />
              </div>
            )}
          </div>

          {tab === 'chats' ? (
            <ConversationList convos={filteredConvos} activeId={activeId} onSelect={selectConvo}
              loading={convosLoading} error={convosError} onRetry={retryConvos} />
          ) : tab === 'requests' ? (
            <>
              {requestError && (
                <div className="mx-4 mt-3 p-3 rounded-lg text-sm" role="alert" style={{ background: 'var(--color-danger-subtle)', color: 'var(--color-danger)' }}>
                  {requestError}
                </div>
              )}
              <RequestList requests={requests} onRespond={respondToRequest} loading={requestsLoading} />
            </>
          ) : (
            <>
              {sentError && (
                <div className="mx-4 mt-3 p-3 rounded-lg text-sm" role="alert" style={{ background: 'var(--color-danger-subtle)', color: 'var(--color-danger)' }}>
                  {sentError}
                </div>
              )}
              <SentList sent={sentInterests} onWithdraw={withdrawSentInterest} loading={sentLoading} />
            </>
          )}
        </div>

        {/* ── Chat pane ── */}
        <div className={`flex-1 min-w-0 flex-col ${activeId ? 'flex' : 'hidden md:flex'}`}>
          {activeConvo ? (
            <ChatPane convo={activeConvo} messages={messages} onBack={() => selectConvo(null)}
              onSend={sendMessage} onSendImage={sendImage} onBlock={handleBlock} onUnmatch={handleUnmatch} messagesEndRef={messagesEndRef}
              threadRef={threadRef} onThreadScroll={handleThreadScroll} unseenCount={unseen} onJumpToLatest={jumpToLatest} onThreadMount={handleThreadMount}
              closedInfo={closedByConvo[activeId] || (activeConvo.closed ? { closed: true, byMe: false, at: null } : null)}
              loading={threadLoading} error={threadError} sendError={sendError} sending={sending}
              disappearingAfter={disappearingByConvo[activeId] || 0}
              onSetDisappearing={async (cid, seconds) => {
                await http.post(`/api/messages/${encodeURIComponent(cid)}/disappearing`, { seconds });
                setDisappearingByConvo((prev) => ({ ...prev, [cid]: seconds }));
              }} />
          ) : (
            <EmptyState hasRequests={requests.length > 0} onOpenRequests={() => setTab('requests')} />
          )}
        </div>
        </div>
      </main>
      {confirmBlock && (
        <ConfirmDialog
          title={`Block ${confirmBlock.participantName || 'this member'}?`}
          message="The conversation will be removed and messaging disabled both ways."
          confirmLabel="Block member"
          danger
          busy={blockBusy}
          onConfirm={confirmBlockNow}
          onCancel={() => { if (!blockBusy) setConfirmBlock(null); }}
        />
      )}
      {confirmUnmatch && (
        <ConfirmDialog
          title={`End this match with ${confirmUnmatch.participantName || 'this member'}?`}
          message="The match is removed for both of you and this conversation closes — neither of you can send more messages here. This is not a block: there is no safety report, and you may see each other in browse again."
          confirmLabel={unmatchNote ? 'Send note & end match' : 'End match'}
          busy={unmatchBusy}
          onConfirm={confirmUnmatchNow}
          onCancel={() => { if (!unmatchBusy) setConfirmUnmatch(null); }}
        >
          <div className="mt-3 space-y-2" role="radiogroup" aria-label="Polite closing note">
            {POLITE_NOTES.map((note) => (
              <label key={note} className="flex items-start gap-2 text-sm cursor-pointer" style={{ color: 'var(--color-ink)' }}>
                <input type="radio" name="unmatch-note" className="mt-1" checked={unmatchNote === note} onChange={() => setUnmatchNote(note)} />
                <span>{note}</span>
              </label>
            ))}
            <label className="flex items-start gap-2 text-sm cursor-pointer" style={{ color: 'var(--color-ink)' }}>
              <input type="radio" name="unmatch-note" className="mt-1" checked={unmatchNote === ''} onChange={() => setUnmatchNote('')} />
              <span>End without a note</span>
            </label>
          </div>
        </ConfirmDialog>
      )}
    </Layout>
  );
}

// ── Sidebar: conversation list ──────────────────────────────────────────────
function ConversationList({ convos, activeId, onSelect, loading, error, onRetry }) {
  if (loading) {
    return (
      <div className="flex-1 flex flex-col items-center justify-center p-8 text-center" role="status">
        <div className="w-8 h-8 rounded-full animate-pulse mb-3" style={{ background: 'var(--color-primary-subtle)' }} />
        <p className="text-sm text-muted">Loading conversations…</p>
      </div>
    );
  }
  if (error) {
    return (
      <div className="flex-1 flex flex-col items-center justify-center p-8 text-center" role="alert">
        <p className="text-sm font-semibold text-ink">Couldn't load conversations</p>
        <p className="text-xs text-muted mt-1">{error}</p>
        {onRetry && (
          <button type="button" onClick={onRetry}
            className="mt-4 px-4 py-2 rounded-full text-xs font-semibold"
            style={{ background: 'var(--color-primary)', color: '#fff' }}>
            Try again
          </button>
        )}
      </div>
    );
  }
  if (convos.length === 0) {
    return (
      <div className="flex-1 flex flex-col items-center justify-center p-8 text-center">
        <div className="w-14 h-14 rounded-2xl flex items-center justify-center mb-4"
          style={{ background: 'var(--color-primary-subtle)' }}>
          <MessageCircle className="w-7 h-7" style={{ color: 'var(--color-primary)' }} />
        </div>
        <p className="text-sm font-semibold text-ink">No conversations yet</p>
        <p className="text-xs text-muted mt-1.5 leading-relaxed max-w-[220px]">
          When you and another member both express interest, your conversation appears here.
        </p>
      </div>
    );
  }
  return (
    <div className="flex-1 min-h-0 overflow-y-auto p-2 space-y-1" role="list" aria-label="Conversations">
      {convos.map((c, i) => (
        <motion.button key={c.id} role="listitem" initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }}
          transition={{ delay: i * 0.04, duration: 0.25 }} onClick={() => onSelect(c.id)}
          aria-current={activeId === c.id ? 'true' : undefined}
          className={`w-full flex items-center gap-3 p-3 rounded-xl transition-all duration-150 text-left ${
            activeId === c.id
              ? 'shadow-sm'
              : 'hover:shadow-sm'
          }`}
          style={{
            background: activeId === c.id ? 'var(--color-primary-subtle)' : 'var(--color-surface)',
            border: activeId === c.id ? '1px solid var(--color-primary)' : '1px solid transparent',
          }}>
          <Avatar name={c.participantName} />
          <span className="flex-1 min-w-0">
            <span className="flex items-center justify-between gap-2">
              <span className="text-sm font-semibold text-ink truncate">{c.participantName || 'Member'}</span>
              {c.closed && (
                <span className="text-[9px] font-bold uppercase tracking-wide px-1.5 py-0.5 rounded flex-shrink-0" style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink-tertiary)' }}>Ended</span>
              )}
              {c.timestamp && (
                <span className="text-[10px] flex-shrink-0" style={{ color: 'var(--color-ink-tertiary)' }}>
                  {timeAgo(c.timestamp)}
                </span>
              )}
            </span>
            <span className="flex items-center justify-between gap-2 mt-0.5">
              <span className={`text-xs truncate ${c.unread ? 'font-medium text-ink' : 'text-muted'}`}>
                {c.lastMessage || 'Say salaam to start the conversation'}
              </span>
              {c.unread ? (
                <span className="flex-shrink-0 min-w-[20px] h-5 px-1.5 rounded-full flex items-center justify-center text-[10px] font-bold text-white"
                  style={{ background: 'var(--color-primary)' }} aria-label="Unread messages">
                  {typeof c.unreadCount === 'number' && c.unreadCount > 1 ? c.unreadCount : '•'}
                </span>
              ) : null}
            </span>
          </span>
        </motion.button>
      ))}
    </div>
  );
}

// ── Sidebar: introduction requests awaiting approval ────────────────────────
function RequestList({ requests, onRespond, loading }) {
  if (loading) {
    return (
      <div className="flex-1 flex flex-col items-center justify-center p-8 text-center" role="status">
        <p className="text-sm text-muted">Loading requests…</p>
      </div>
    );
  }
  if (requests.length === 0) {
    return (
      <div className="empty-state">
        <div className="empty-state-icon">
          <Check className="w-12 h-12" style={{ color: 'var(--color-success)' }} />
        </div>
        <h1 className="empty-state-title">All caught up</h1>
        <p className="empty-state-text">
          When someone expresses interest in your profile, their request appears here for your review.
        </p>
      </div>
    );
  }
  return (
    <div className="flex-1 min-h-0 overflow-y-auto p-4 space-y-4" role="list" aria-label="Introduction requests">
      {requests.map((r, i) => {
        const location = [r.city, r.country].filter(Boolean).join(', ');
        return (
          <motion.article key={r.userId} role="listitem" initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }}
            transition={{ delay: i * 0.05, duration: 0.3 }}
            className="rounded-2xl p-4 border hover:shadow-md transition-all duration-200"
            style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
            <header className="flex items-start gap-3">
              <Avatar name={r.name} />
              <div className="flex-1 min-w-0">
                <div className="flex items-center gap-1.5 flex-wrap">
                  <h3 className="text-sm font-semibold text-ink">{r.name}</h3>
                  {r.mutual && (
                    <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-full"
                      style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}>
                      Mutual interest
                    </span>
                  )}
                </div>
                <p className="text-xs text-muted mt-0.5">
                  {[location, timeAgo(r.receivedAt)].filter(Boolean).join(' · ') || 'Recently'}
                </p>
              </div>
            </header>
            <p className="text-xs text-muted leading-relaxed mt-2.5">
              Expressed interest in your profile. Accept to open a conversation, or decline to pass.
            </p>
            <div className="flex gap-3 mt-4">
              <button onClick={() => onRespond(r.userId, true)}
                className="btn btn-primary w-full">
                <Heart className="w-3 h-3" /> Accept
              </button>
              <button onClick={() => onRespond(r.userId, false)}
                className="btn btn-ghost w-full">
                <X className="w-3 h-3" /> Decline
              </button>
            </div>
          </motion.article>
        );
      })}
    </div>
  );
}

// ── Sidebar: interests I sent, with withdraw ────────────────────────────────
function SentList({ sent, onWithdraw, loading }) {
  if (loading) {
    return (
      <div className="flex-1 flex flex-col items-center justify-center p-8 text-center" role="status">
        <p className="text-sm text-muted">Loading sent interests…</p>
      </div>
    );
  }
  if (sent.length === 0) {
    return (
      <div className="empty-state">
        <div className="empty-state-icon">
          <Heart className="w-12 h-12" style={{ color: 'var(--color-primary)' }} />
        </div>
        <h1 className="empty-state-title">No sent interests</h1>
        <p className="empty-state-text">
          You haven&rsquo;t sent any interests yet. When you send interest to a member, it appears here.
        </p>
      </div>
    );
  }
  return (
    <div className="flex-1 min-h-0 overflow-y-auto p-4 space-y-4" role="list" aria-label="Sent interests">
      {sent.map((r, i) => {
        const location = [r.city, r.country].filter(Boolean).join(', ');
        return (
          <motion.article key={r.userId} role="listitem" initial={{ opacity: 0, y: 10 }} animate={{ opacity: 1, y: 0 }}
            transition={{ delay: i * 0.05, duration: 0.3 }}
            className="rounded-2xl p-4 border hover:shadow-md transition-all duration-200"
            style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)' }}>
            <header className="flex items-start gap-3">
              <Avatar name={r.name} />
              <div className="flex-1 min-w-0">
                <div className="flex items-center gap-1.5 flex-wrap">
                  <h3 className="text-sm font-semibold text-ink">{r.name}</h3>
                  {r.mutual && (
                    <span className="text-[10px] font-bold px-1.5 py-0.5 rounded-full"
                      style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)' }}>
                      Mutual interest
                    </span>
                  )}
                </div>
                <p className="text-xs text-muted mt-0.5">
                  {[location, timeAgo(r.sentAt || r.receivedAt)].filter(Boolean).join(' · ') || 'Recently'}
                </p>
              </div>
            </header>
            <p className="text-xs text-muted leading-relaxed mt-2.5">
              You expressed interest in this profile. Withdraw to take it back.
            </p>
            <div className="flex gap-3 mt-4">
              <button onClick={() => onWithdraw(r.userId)}
                className="btn btn-ghost w-full">
                <X className="w-3 h-3" /> Withdraw
              </button>
            </div>
          </motion.article>
        );
      })}
    </div>
  );
}

// ── Chat pane placeholder ───────────────────────────────────────────────────
function EmptyState({ hasRequests, onOpenRequests }) {
  return (
    <div className="flex-1 flex flex-col items-center justify-center p-8 text-center" style={{ background: 'var(--color-canvas)' }}>
      <div className="empty-state max-w-sm">
        <div className="w-20 h-20 rounded-3xl mx-auto mb-5 flex items-center justify-center"
          style={{ background: 'var(--color-primary-subtle)' }}>
          <MessageCircle className="w-10 h-10" style={{ color: 'var(--color-primary)' }} />
        </div>
        <h1 className="empty-state-title text-lg">Your conversations live here</h1>
        <p className="empty-state-text mt-2 leading-relaxed">
          Every conversation begins with an accepted introduction — intentional, respectful, and protected from the start.
        </p>
        {hasRequests && (
          <div className="mt-5 flex justify-center">
            <button onClick={onOpenRequests}
              className="btn btn-primary">
              <UserPlus className="w-3 h-3" /> Review pending requests
            </button>
          </div>
        )}
        <p className="mt-6 text-xs flex items-center justify-center gap-2" style={{ color: 'var(--color-ink-tertiary)' }}>
          <ShieldCheck className="w-3 h-3" /> Only the two of you can read this · Encrypted at rest · No contact details shared
        </p>
      </div>
    </div>
  );
}

// ── Chat pane: header, icebreakers, composer ────────────────────────────────
function ChatPane({ convo, messages, onBack, onSend, onSendImage, onBlock, onUnmatch, closedInfo, messagesEndRef, threadRef, onThreadScroll, unseenCount, onJumpToLatest, onThreadMount, loading, error, sendError, sending, disappearingAfter, onSetDisappearing }) {
  // Land on the latest message when this pane mounts (see the parent's
  // handleThreadMount — the data may have beaten the pane into existence).
  useEffect(() => { onThreadMount?.(); }, [onThreadMount]);
  const isClosed = !!(closedInfo && closedInfo.closed);
  const [draft, setDraft] = useState('');
  const [menuOpen, setMenuOpen] = useState(false);
  const [showReport, setShowReport] = useState(false);
  const [compat, setCompat] = useState(null);
  const [timerBusy, setTimerBusy] = useState(false);
  const imageRef = useRef(null);
  const name = convo.participantName || 'Member';
  const firstName = name.split(' ')[0];
  const profileId = convo.participantId;

  const setTimer = async (seconds) => {
    setMenuOpen(false);
    setTimerBusy(true);
    try {
      await onSetDisappearing(convo.id, seconds);
    } finally {
      setTimerBusy(false);
    }
  };

  const timerLabel = disappearingAfter === 86400 ? '24 hours' : disappearingAfter === 604800 ? '7 days' : 'Off';

  // Icebreaker rotation (2026-12-18): this row used to render
  // ICEBREAKERS.slice(0, 4) — the same four questions, in the same order,
  // in every conversation, for the whole life of the thread (Syed's
  // report: "same suggested question for every chat or every message").
  // The window now starts at a per-conversation offset (hashed from the
  // conversation id, so each chat opens on different questions) and
  // advances as the thread grows, so the suggestions change with the
  // conversation instead of repeating.
  const iceHash = (() => { let h = 0; const k = String(convo?.id || ''); for (let i = 0; i < k.length; i++) h = (h * 31 + k.charCodeAt(i)) >>> 0; return h; })();
  const iceStartAt = (iceHash + (messages?.length || 0)) % ICEBREAKERS.length;
  const iceWindow = [0, 1, 2, 3].map((i) => ICEBREAKERS[(iceStartAt + i) % ICEBREAKERS.length]);

  // Compatibility at a glance inside the chat — members asked where the match
  // score went after the conversation started. Fetched once per conversation.
  useEffect(() => {
    if (!profileId) return;
    let alive = true;
    api.getProfile(profileId)
      .then((p) => {
        if (!alive || !p) return;
        try {
          const c = computeCompatibility(p);
          if (alive && c) setCompat(c.overall);
        } catch { /* no score, no chip */ }
      })
      .catch(() => {});
    return () => { alive = false; };
  }, [profileId]);

  return (
    <div className="relative flex-1 flex flex-col min-w-0 min-h-0" style={{ background: 'var(--color-canvas)' }}>
      {/* Header — avatar + name link straight to the member's profile */}
      <header className="flex items-center gap-3 px-4 py-3 flex-shrink-0" style={{ borderBottom: '1px solid var(--color-border)', background: 'var(--color-surface)' }}>
        <button onClick={onBack} aria-label="Back to conversations"
          className="btn btn-ghost btn-sm md:hidden">
          <ArrowLeft className="w-3 h-3" />
        </button>
        <Link to={profileId ? `/profiles/${profileId}` : '#'} aria-label={`View ${name}'s profile`}
          className="flex items-center gap-3 flex-1 min-w-0 rounded-lg hover:opacity-80 transition-opacity">
          <Avatar name={name} size="w-9 h-9" />
          <div className="flex-1 min-w-0 text-left">
            <h2 className="text-sm font-semibold text-ink truncate">{name}</h2>
            <p className="text-xs text-muted truncate">
              Private conversation{typeof compat === 'number' ? ` · ${compat}% match` : ''}
            </p>
            {chatPresence(convo.presence) && (
              <p className="text-[11px] truncate flex items-center gap-1" style={{ color: 'var(--color-ink-tertiary)' }}>
                <span aria-hidden className="inline-block w-1.5 h-1.5 rounded-full flex-shrink-0" style={{ background: convo.presence.state === 'online' ? '#2e9e5b' : 'var(--color-ink-faint)' }} />
                {chatPresence(convo.presence)}
              </p>
            )}
          </div>
        </Link>
        {/* NOTE: there is deliberately no "invite chaperone" control here.
            An earlier version had one, but it only flipped local React state —
            it never called the API, granted nobody access, and told the user
            "Chaperone present". A safety affordance that silently does nothing
            is worse than no affordance at all, so it was removed rather than
            relabelled. Family involvement happens through introductions. */}
        <div className="relative">
          <button
            aria-label="Conversation options"
            aria-haspopup="menu"
            aria-expanded={menuOpen}
            onClick={() => setMenuOpen((v) => !v)}
            className="btn btn-ghost btn-sm"
          >
            <MoreVertical className="w-2.5 h-2.5" />
          </button>
          {menuOpen && (
            <div
              role="menu"
              className="absolute right-0 top-full mt-1 w-48 rounded-xl shadow-lg z-20 py-1"
              style={{ background: 'var(--color-elevated)', border: '1px solid var(--color-border)' }}
            >
              <button
                role="menuitem"
                onClick={() => { setMenuOpen(false); setShowReport((v) => !v); }}
                className="w-full text-left px-4 py-2.5 text-sm hover:bg-black/5"
                style={{ color: 'var(--color-ink)' }}
              >
                Report {firstName}
              </button>
              {!isClosed && (
                <button
                  role="menuitem"
                  onClick={() => { setMenuOpen(false); onUnmatch?.(convo); }}
                  className="w-full text-left px-4 py-2.5 text-sm hover:bg-black/5"
                  style={{ color: 'var(--color-ink)' }}
                >
                  Unmatch politely
                </button>
              )}
              <button
                role="menuitem"
                onClick={() => { setMenuOpen(false); onBlock?.(convo); }}
                className="w-full text-left px-4 py-2.5 text-sm hover:bg-black/5"
                style={{ color: 'var(--color-danger, #c0392b)' }}
              >
                Block {firstName}
              </button>
              {!isClosed && (
              <>
              <div className="my-1" style={{ borderTop: '1px solid var(--color-border)' }} />
              <p className="px-4 pt-1 pb-0.5 text-[10px] font-bold uppercase tracking-wide" style={{ color: 'var(--color-ink-tertiary)' }}>
                Disappearing messages · {timerBusy ? '…' : timerLabel}
              </p>
              {[{ s: 0, label: 'Off' }, { s: 86400, label: '24 hours' }, { s: 604800, label: '7 days' }].map(o => (
                <button key={o.s} role="menuitemradio" aria-checked={disappearingAfter === o.s}
                  disabled={timerBusy}
                  onClick={() => setTimer(o.s)}
                  className="w-full text-left px-4 py-2 text-sm hover:bg-black/5 flex items-center justify-between"
                  style={{ color: 'var(--color-ink)' }}>
                  {o.label}
                  {disappearingAfter === o.s && <span aria-hidden>✓</span>}
                </button>
              ))}
              </>
              )}
            </div>
          )}
        </div>
      </header>

      {/* Safety banner — short, always visible, never dismissible. Scams in
          the diaspora almost always start in a private thread like this one. */}
      <div className="px-4 py-2 flex-shrink-0 text-xs text-center" style={{ background: 'var(--color-primary-subtle)', borderBottom: '1px solid var(--color-border)', color: 'var(--color-ink-secondary)' }}>
        Never send money to someone you have only met here. Meet in public, with family present. Report anything suspicious. <Link to="/safety" className="font-semibold hover:underline" style={{ color: 'var(--color-primary)' }}>Stay safe →</Link>
      </div>

      {/* Family Introduction stages (2026-12-14): the next family step,
          agreed by both sides, without reading any message content. */}
      {profileId && <FamilyIntroduction otherId={String(profileId)} otherName={name} />}

      {showReport && (
        <div className="px-4 py-3 flex-shrink-0" style={{ borderBottom: '1px solid var(--color-border)', background: 'var(--color-surface)' }}>
          <ReportFlag
            targetType="profile"
            targetId={String(convo.participantId || '')}
            onDone={() => setShowReport(false)}
          />
        </div>
      )}

      {/* Messages — constrained width on desktop so the thread doesn't feel
          zoomed-in on wide screens (WhatsApp Web-style centered column). */}
      <div ref={threadRef} onScroll={onThreadScroll} className="flex-1 min-h-0 overflow-y-auto overscroll-contain py-4" role="log" aria-label={`Conversation with ${name}`} aria-live="polite">
        <div className="px-3 space-y-2 max-w-2xl mx-auto">
        {loading && <p className="text-center text-xs text-muted py-6" role="status">Loading messages…</p>}
        {error && <p className="text-center text-xs text-muted py-6" role="alert">{error}</p>}
        {!loading && !error && messages.length === 0 && (
          <div className="text-center py-10 px-4">
            <div className="w-16 h-16 rounded-full mx-auto mb-4 flex items-center justify-center text-lg font-bold"
              style={{ background: 'var(--color-primary-subtle)', color: 'var(--color-primary)', border: '2px solid var(--color-border)' }}>
              {initials(name)}
            </div>
            <h3 className="text-sm font-semibold text-ink mb-1">Your conversation with {firstName} starts here</h3>
            <p className="text-xs text-muted flex items-center justify-center gap-1.5 mb-1">
              <ShieldCheck className="w-3 h-3" style={{ color: 'var(--color-success)' }} />
              Private — only you and {firstName} can read these messages.
            </p>
            <p className="text-xs text-muted">Say salaam to begin, or tap a starter below.</p>
          </div>
        )}
        {disappearingAfter > 0 && messages.length > 0 && (
          <p className="text-center text-[10px] py-1 flex items-center justify-center gap-1" style={{ color: 'var(--color-ink-tertiary)' }}>
            <Timer className="w-2.5 h-2.5" /> New messages disappear after {timerLabel.toLowerCase()}.
          </p>
        )}
        {messages.map(m => <Bubble key={m.id} msg={m} />)}
        </div>
        <div ref={messagesEndRef} />
      </div>

      {unseenCount > 0 && !isClosed && (
        <button type="button" onClick={onJumpToLatest}
          className="absolute right-4 bottom-24 z-10 flex items-center gap-1 pl-3 pr-2 py-2 rounded-full text-xs font-semibold shadow-lg"
          style={{ background: 'var(--color-primary)', color: '#fff' }}
          aria-label={`${unseenCount} new message${unseenCount === 1 ? '' : 's'} — jump to the latest`}>
          {unseenCount} new <ChevronDown className="w-4 h-4" />
        </button>
      )}

      {isClosed ? (
        <div className="px-4 py-4 flex-shrink-0 text-center" style={{ borderTop: '1px solid var(--color-border)', background: 'var(--color-surface)' }} role="status">
          <p className="text-sm font-semibold" style={{ color: 'var(--color-ink)' }}>
            {closedInfo.byMe ? 'You ended this conversation politely' : 'This conversation has ended'}
            {closedInfo.at ? ` · ${formatDateShort(closedInfo.at) || ''}` : ''}
          </p>
          <p className="text-xs mt-1" style={{ color: 'var(--color-ink-tertiary)' }}>
            The match was removed for both of you. You can still read everything above.
          </p>
        </div>
      ) : (
      <>
      {/* Icebreakers */}
      <div className="flex gap-2 px-3 pb-3 overflow-x-auto flex-shrink-0" aria-label="Icebreaker suggestions">
        {iceWindow.map(prompt => (
          <button key={prompt} type="button" onClick={() => setDraft(prompt)}
            className="btn btn-ghost btn-xs flex items-center gap-1.5 px-2.5 py-1.5 text-[10px] font-medium whitespace-nowrap"
            style={{ border: '1px dashed var(--color-border)', background: 'var(--color-surface)' }}>
            <Sparkles className="w-2 h-2" style={{ color: 'var(--color-primary)' }} /> {prompt}
          </button>
        ))}
      </div>

      {/* Composer */}
      <form onSubmit={e => { e.preventDefault(); if (draft.trim() && !sending) { onSend(draft); setDraft(''); } }}
        className="flex items-end gap-2 p-3 flex-shrink-0" style={{ borderTop: '1px solid var(--color-border)', background: 'var(--color-surface)' }}>
        <input ref={imageRef} type="file" accept="image/jpeg,image/png,image/webp" className="sr-file-input" aria-label="Attach a photo"
          onChange={e => { const f = e.target.files?.[0]; e.target.value = ''; if (f) onSendImage?.(f); }} />
        <button type="button" onClick={() => imageRef.current?.click()} disabled={sending} aria-label="Send a photo"
          className="btn btn-ghost flex-shrink-0" title="Send a photo">
          <ImagePlus className="w-4 h-4" />
        </button>
        <input type="text" name="composer" value={draft} onChange={e => setDraft(e.target.value)}
          placeholder={`Write a respectful message to ${name.split(' ')[0]}…`} aria-label="Message"
          maxLength={2000} autoComplete="off"
          className="input w-full"
          style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }} />
        <button type="submit" disabled={!draft.trim() || sending} aria-label="Send message"
          className="btn btn-primary">
          <Send className="w-3 h-3" />
        </button>
      </form>
      {sendError && <p className="px-3 pb-2 text-xs" role="alert" style={{ color: 'var(--color-danger)' }}>{sendError}</p>}
      </>
      )}
    </div>
  );
}

// Image bubble (2026-11-10): the image is fetched with the bearer token
// through useAuthedImage — a plain <img src> cannot send Authorization and
// would 401, and the serve endpoint re-checks membership on every request.
function ImageBubble({ msg }) {
  const mine = msg.sender === 'me';
  const { url, loading } = useAuthedImage(msg.image);
  return (
    <motion.div initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} className={`flex ${mine ? 'justify-end' : 'justify-start'}`}>
      <div className="max-w-[85%] sm:max-w-[75%] md:max-w-[65%]">
        <div className={`px-1.5 py-1.5 rounded-2xl ${mine ? 'rounded-br-md bg-primary text-white' : 'rounded-bl-md'}`}
          style={mine ? undefined : { background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }}>
          {url ? (
            <img src={url} alt="Photo sent in chat" className="max-w-full max-h-72 rounded-xl object-cover" />
          ) : (
            <span className="text-xs px-2 py-1 inline-block">{loading ? 'Loading photo…' : 'Photo unavailable'}</span>
          )}
        </div>
        <span className={`text-[10px] mt-0.5 block ${mine ? 'text-right' : ''}`} style={{ color: 'var(--color-ink-tertiary)' }}>{msg.time}</span>
      </div>
    </motion.div>
  );
}

// Message bubble — distinguishes me / them / guardian / system
function Bubble({ msg }) {
  if (msg.type === 'image') {
    return <ImageBubble msg={msg} />;
  }
  if (msg.sender === 'system') {
    return (
      <motion.p initial={{ opacity: 0, scale: 0.96 }} animate={{ opacity: 1, scale: 1 }}
        className="mx-auto max-w-md text-center text-[11px] leading-relaxed px-3 py-2 rounded-xl"
        style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink-tertiary)' }}>
        <Info className="w-2.5 h-2.5 inline mr-1 -mt-0.5" style={{ color: 'var(--color-primary)' }} />{msg.text}
      </motion.p>
    );
  }
  if (msg.sender === 'guardian') {
    return (
      <motion.div initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} className="flex justify-start">
        <div className="max-w-[80%] md:max-w-[65%]">
          <span className="inline-flex items-center gap-1 text-[10px] font-bold mb-1" style={{ color: 'var(--color-accent)' }}>
            <ShieldCheck className="w-2.5 h-2.5" /> {msg.guardianName || 'Guardian'}
          </span>
          <div className="px-3 py-2 rounded-2xl rounded-bl-md text-sm leading-relaxed"
            style={{ background: 'var(--color-surface)', border: '1px solid var(--color-border)', borderLeft: '3px solid var(--color-accent)', color: 'var(--color-ink)' }}>
            {msg.text}
          </div>
          <span className="text-[10px] mt-1 inline-block" style={{ color: 'var(--color-ink-tertiary)' }}>{msg.time}</span>
        </div>
      </motion.div>
    );
  }
  const mine = msg.sender === 'me';
  return (
    <motion.div initial={{ opacity: 0, y: 8 }} animate={{ opacity: 1, y: 0 }} className={`flex ${mine ? 'justify-end' : 'justify-start'}`}>
      <div className="max-w-[85%] sm:max-w-[75%] md:max-w-[65%]">
        <div className={`px-3 py-1.5 rounded-2xl text-[13px] sm:text-sm leading-relaxed ${mine ? 'rounded-br-md bg-primary text-white' : 'rounded-bl-md'}`}
          style={mine ? undefined : { background: 'var(--color-surface)', border: '1px solid var(--color-border)', color: 'var(--color-ink)' }}>
          {msg.text}
        </div>
        <span className={`text-[10px] mt-0.5 block ${mine ? 'text-right' : ''}`} style={{ color: 'var(--color-ink-tertiary)' }}>{msg.time}</span>
      </div>
    </motion.div>
  );
}

// ── Removed: ChaperoneModal ────────────────────────────────────────────────
// This modal asked for a guardian's name, then told the user "Your guardian
// will see this conversation in real time" and "They'll receive a secure email
// invitation to join as a participant". Neither was true: onConfirm only set
// local React state, no invitation was ever sent, and no server-side record
// existed. Removing a control is the correct fix — re-labelling it would still
// imply a guarantee the platform cannot make.
// ───────────────────────────────────────────────────────────────────────────





