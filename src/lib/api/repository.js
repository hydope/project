// ─── Repository: typed CRUD over the storage adapter — or the real API ──────
// When VITE_API_URL is set, every call below goes to MariaDB through the
// PHP backend (privacy tiers + blocks enforced server-side). Otherwise the
// same shapes resolve from per-member local storage (demo/offline mode).
// Every method is async so switching modes changes zero call sites.
import { read, write } from './storage';
import { http, useRemote } from './transport';

const uid = () => `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 8)}`;

function allProfiles() {
  const cached = read('profiles', null);
  if (cached) return cached;
  // No fake profiles: an empty directory is honest. Demo mode shows empty states.
  write('profiles', []);
  return [];
}

export const profilesRepo = {
  async all() {
    if (useRemote) return http.get('/api/profiles');
    return allProfiles();
  },
  async getById(id) {
    if (useRemote) return http.get(`/api/profiles/${encodeURIComponent(id)}`);
    return allProfiles().find((p) => p.id === id) ?? null;
  },
  // Recently Active rail (2026-11-23): real members only, server-ordered by
  // last activity. Local/demo mode has no honest source for it — empty.
  async recentlyActive() {
    if (useRemote) {
      const data = await http.get('/api/profiles/recently-active');
      return Array.isArray(data) ? data : (data?.rows ?? []);
    }
    return [];
  },
  async search(filters = {}) {
    if (useRemote) {
      const q = new URLSearchParams();
      for (const [k, v] of Object.entries(filters)) {
        if (v !== undefined && v !== null && v !== '') q.set(k, String(v));
      }
      const qs = q.toString();
      return http.get(`/api/profiles${qs ? `?${qs}` : ''}`);
    }
    let list = allProfiles();
    // Phase 1.5: public rails exclude test/seeded in local mode too.
    if (filters.publicRail) list = list.filter((p) => !p.isSeeded && !p.isTest && !p.is_seeded && !p.is_test);
    if (filters.minAge) list = list.filter((p) => p.age >= +filters.minAge);
    if (filters.maxAge) list = list.filter((p) => p.age <= +filters.maxAge);
    if (filters.verifiedOnly) list = list.filter((p) => (p.verified_kind ? p.verified_kind !== 'none' : p.is_verified));
    if (filters.gender) list = list.filter((p) => p.gender === filters.gender);
    if (filters.sect && filters.sect !== 'Any sect') list = list.filter((p) => p.sect === filters.sect);
    if (filters.search) {
      const q = filters.search.toLowerCase();
      list = list.filter((p) =>
        [p.displayName, p.profession, p.city, p.country].join(' ').toLowerCase().includes(q),
      );
    }
    return [...list].sort((a, b) => (b.matchScore ?? 0) - (a.matchScore ?? 0));
  },
  async stats() {
    if (useRemote) return http.get('/api/profiles/stats');
    // Offline fallback: count what this device actually has, which is an empty
    // list in demo mode. Returning zeros rather than invented numbers is the
    // whole point — the landing page must never imply members that don't exist.
    const list = allProfiles();
    return {
      members: list.length,
      cities: new Set(list.map((p) => p.city).filter(Boolean)).size,
      verified: list.filter((p) => p.is_verified).length,
      topCities: [...new Set(list.map((p) => p.city).filter(Boolean))].slice(0, 6),
      testShellsHidden: 0,
    };
  },
  // Values actually present in the live roster, for the browse filter panel
  // (citizenship multi-select, income select, height range). Offline there is
  // no roster, so the lists are empty rather than invented.
  async filterOptions() {
    if (useRemote) return http.get('/api/profiles/filter-options');
    return { citizenships: [], incomeRanges: [], height: { min: null, max: null } };
  },
  async save(profile) {
    if (useRemote) return http.put('/api/profiles/me', profile);
    const list = allProfiles();
    const idx = list.findIndex((p) => p.id === profile.id);
    const next = [...list];
    if (idx >= 0) next[idx] = { ...next[idx], ...profile };
    else next.push({ ...profile, id: profile.id ?? uid() });
    write('profiles', next);
    return next[idx >= 0 ? idx : next.length - 1];
  },
  // Photo upload goes to the server only. There is deliberately no local-storage
  // fallback: a photo in demo mode would be a data URL pretending to be a
  // member's real image, which is the exact misrepresentation this product is
  // trying to avoid.
  async uploadPhoto(file) {
    if (!useRemote) throw new Error('Photo upload needs the live platform.');
    const fd = new FormData();
    fd.append('photo', file, file.name || 'photo.jpg');
    return http.upload('/api/profiles/me/photo', fd);
  },
  async deletePhoto() {
    if (!useRemote) throw new Error('Photo upload needs the live platform.');
    return http.del('/api/profiles/me/photo');
  },
  // Profile video (2026-11-10): same rules as the photo — server only, no
  // local-storage fallback, for the same reason.
  async uploadVideo(file) {
    if (!useRemote) throw new Error('Video upload needs the live platform.');
    const fd = new FormData();
    fd.append('video', file, file.name || 'video.mp4');
    return http.upload('/api/profiles/me/video', fd);
  },
  async deleteVideo() {
    if (!useRemote) throw new Error('Video upload needs the live platform.');
    return http.del('/api/profiles/me/video');
  },
};

export const messagesRepo = {
  async conversations() {
    if (useRemote) return http.get('/api/messages');
    return read('conv', [
      {
        id: 'c1',
        participantId: 'p1',
        participantName: 'Zainab H.',
        lastMessage: 'Assalamu Alaikum!',
        timestamp: new Date(Date.now() - 3600000).toISOString(),
        unread: true,
      },
    ]);
  },
  async thread(cid) {
    if (useRemote) return http.get(`/api/messages/${encodeURIComponent(cid)}`);
    const all = read('msg', {});
    return (
      all[cid] ?? [
        {
          id: 'm1',
          senderId: 'them',
          text: 'Assalamu Alaikum! Thank you for reaching out.',
          timestamp: new Date(Date.now() - 7200000).toISOString(),
        },
      ]
    );
  },
  async send(cid, text) {
    if (useRemote) return http.post(`/api/messages/${encodeURIComponent(cid)}`, { text });
    const all = read('msg', {});
    const msg = { id: uid(), senderId: 'me', text, timestamp: new Date().toISOString() };
    write('msg', { ...all, [cid]: [...(all[cid] ?? []), msg] });
    return msg;
  },
  // Chat image (2026-11-10): same photo validation pipeline server-side,
  // same gates as a text message. Server only — an image in demo mode
  // would be a data URL pretending to be a member's real photo.
  async sendImage(cid, file) {
    if (!useRemote) throw new Error('Image messages need the live platform.');
    const fd = new FormData();
    fd.append('photo', file, file.name || 'photo.jpg');
    return http.upload(`/api/messages/${encodeURIComponent(cid)}/image`, fd);
  },
  // Polite unmatch (2026-12-17): dissolves the match for both members and
  // closes the thread; an optional final note is delivered first.
  async unmatch(cid, note) {
    if (useRemote) return http.post(`/api/messages/${encodeURIComponent(cid)}/unmatch`, { note: note || '' });
    return { ok: true, closed: true };
  },
};

export const matchesRepo = {
  // suggestions() was removed in Phase 7.2 (2026-12-17): defined here and
  // in client.js as api.getSuggestions, called by no page — a local-only
  // ranking over profilesRepo.all() that would have silently disagreed
  // with the server's recommendation rules if ever wired in.
  // Deterministic: idempotent, no Math.random() — mutual match resolved server-side later.
  async expressInterest(profileId) {
    if (useRemote) return http.post(`/api/profiles/${encodeURIComponent(profileId)}/interest`, {});
    const existing = read('int', []);
    if (!existing.some((i) => i.profileId === profileId)) {
      write('int', [...existing, { profileId, timestamp: new Date().toISOString() }]);
    }
    return { success: true, matched: false };
  },
  // People who expressed interest in me (Request Center). Server is source of truth.
  async receivedInterests() {
    if (useRemote) return http.get('/api/profiles/interests/received');
    return [];
  },
  // Interests I sent (Messages → Sent). Server is source of truth; callers
  // degrade to an empty list when the endpoint is unavailable (older deploy).
  async sentInterests() {
    if (useRemote) return http.get('/api/profiles/interests/sent');
    return [];
  },
  // Withdraw your own sent interest.
  async withdrawInterest(profileId) {
    if (useRemote) return http.del(`/api/profiles/${encodeURIComponent(profileId)}/interest`);
    return { success: true };
  },
  // Decline a received interest: server deletes their interest row and records
  // the decline, so the request never reappears and they cannot re-send.
  async declineInterest(profileId) {
    if (useRemote) return http.post(`/api/profiles/${encodeURIComponent(profileId)}/decline`, {});
    return { success: true };
  },
  // ── Favourites ──
  // Remote-only by design. A localStorage fallback would let a signed-out
  // visitor save profiles they could never see again after signing in, which
  // reads as silent data loss. The API requires a session.
  async favourites() {
    if (!useRemote) return [];
    const res = await http.get('/api/profiles/me/favourites');
    return res?.rows ?? res ?? [];
  },
  async addFavourite(profileId) {
    return http.post(`/api/profiles/${encodeURIComponent(profileId)}/favourite`, {});
  },
  async removeFavourite(profileId) {
    return http.del(`/api/profiles/${encodeURIComponent(profileId)}/favourite`);
  },

  // Interest-gated conversation start (server enforces mutual interest).
  async startConversation(profileId) {
    if (useRemote) return http.post('/api/messages', { userId: profileId });
    const list = read('conv', []);
    const existing = list.find((c) => c.participantId === profileId);
    if (existing) return { id: existing.id };
    const conv = {
      id: `c-${Date.now().toString(36)}`,
      participantId: profileId,
      participantName: profileId,
      lastMessage: '',
      timestamp: new Date().toISOString(),
      unread: false,
    };
    write('conv', [conv, ...list]);
    return { id: conv.id };
  },

  async submitVerification({ kind, imageBase64 }) {
    if (useRemote) return http.post('/api/verifications', { kind, imageBase64 });
    throw new Error('Verification runs on the live platform — connect the backend.');
  },

  async myVerifications() {
    if (useRemote) return http.get('/api/verifications/mine');
    return [];
  },

  async createWaliLink() {
    if (useRemote) return http.post('/api/wali/link');
    throw new Error('Wali links work on the live platform — connect the backend.');
  },
};

// ticketsRepo was removed in Phase 7.2 (2026-12-17): a localStorage-only
// facade (all()/create() never went remote in any mode) that no page
// called — Support.jsx posts to /api/contact directly. A facade that
// advertises ticket creation but silently keeps tickets in the browser
// is a data-loss trap for whoever wires it in next, so it is gone, along
// with api.getTickets / api.createTicket / useTickets in client.js.
