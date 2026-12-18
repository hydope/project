// ── API facade — the ONLY import pages/components should use ─────────────────
// Thin, typed, sync-fast. Backed by the repository layer today, HTTP tomorrow.
// SWR-ready: every getter returns a promise; use `api.getProfiles` as SWR fetcher.
import useSWR from 'swr';
import { auth } from './authService';
import { profilesRepo, messagesRepo, matchesRepo, ticketsRepo } from './repository';

async function unwrap(promise, message) {
  try {
    return await promise;
  } catch (e) {
    // The server's own error message wins when there is one (2026-12-16):
    // transport.js already builds err.message from the response's `error`
    // field, and payload.error carries the same text. Collapsing every
    // failure into the generic per-call copy hid real refusals — a 403
    // "Please confirm your date of birth…" reached the member only as
    // "Could not save this profile." The generic copy remains the fallback
    // for network/unknown failures, which carry no server message; a
    // client-side timeout keeps its own descriptive message.
    const serverMessage =
      (typeof e?.payload?.error === 'string' && e.payload.error) ||
      (e?.status && typeof e?.message === 'string' && e.message && !/^Request failed \(\d+\)$/.test(e.message) ? e.message : null) ||
      (e?.code === 'timeout' && typeof e?.message === 'string' ? e.message : null);
    const err = new Error(serverMessage || message);
    if (e?.status !== undefined) err.status = e.status;
    if (e?.payload) err.payload = e.payload;
    err.cause = e;
    throw err;
  }
}

export const api = {
  // ── Auth ──
  login: (email, password) => unwrap(auth.login({ email, password }), 'Login failed. Please try again.'),
  register: (data) => unwrap(auth.register(data), 'Registration failed. Please try again.'),
  logout: async () => {
    auth.logout();
    return { ok: true };
  },
  getMe: () => Promise.resolve(auth.current()),

  // ── Profiles ──
  getProfiles: (filters = {}) => unwrap(profilesRepo.search(filters), 'Could not load profiles.'),
  getRecentlyActive: () => unwrap(profilesRepo.recentlyActive(), 'Could not load recently active members.'),
  getStats: () => unwrap(profilesRepo.stats(), 'Could not load community stats.'),
  getFilterOptions: () => unwrap(profilesRepo.filterOptions(), 'Could not load filter options.'),
  getProfile: (id) => unwrap(profilesRepo.getById(id), 'Could not load this profile.'),
  updateProfile: (id, data) => unwrap(profilesRepo.save({ ...data, id }), 'Could not save this profile.'),
  uploadPhoto: (file) => unwrap(profilesRepo.uploadPhoto(file), 'Could not upload that photo.'),
  deletePhoto: () => unwrap(profilesRepo.deletePhoto(), 'Could not remove your photo.'),
  uploadVideo: (file) => unwrap(profilesRepo.uploadVideo(file), 'Could not upload that video.'),
  deleteVideo: () => unwrap(profilesRepo.deleteVideo(), 'Could not remove your video.'),

  // ── Messages ──
  getConversations: () => unwrap(messagesRepo.conversations(), 'Could not load conversations.'),
  getMessages: (cid) => unwrap(messagesRepo.thread(cid), 'Could not load messages.'),
  sendMessage: (cid, text) => unwrap(messagesRepo.send(cid, text), 'Could not send your message.'),
  sendImage: (cid, file) => unwrap(messagesRepo.sendImage(cid, file), 'Could not send that photo.'),
  unmatchConversation: (cid, note) => unwrap(messagesRepo.unmatch(cid, note), 'Could not end this match.'),

  // ── Matches ──
  getSuggestions: () => unwrap(matchesRepo.suggestions(), 'Could not load suggestions.'),
  expressInterest: (pid) => unwrap(matchesRepo.expressInterest(pid), 'Could not send interest.'),
  withdrawInterest: (pid) => unwrap(matchesRepo.withdrawInterest(pid), 'Could not withdraw interest.'),
  declineInterest: (pid) => unwrap(matchesRepo.declineInterest(pid), 'Could not decline this request.'),
  getReceivedInterests: () => unwrap(matchesRepo.receivedInterests(), 'Could not load requests.'),
  getSentInterests: () => unwrap(matchesRepo.sentInterests(), 'Could not load sent interests.'),
  startConversation: (pid) => unwrap(matchesRepo.startConversation(pid), 'Could not start the conversation.'),

  // ── Favourites (saved profiles) ──
  // Server-backed so a save survives a reload and a new device. Sign-in is
  // required; there is no anonymous fallback, because a local-only save would
  // silently look like it persisted and then vanish.
  getFavourites: () => unwrap(matchesRepo.favourites(), 'Could not load your favourites.'),
  addFavourite: (pid) => unwrap(matchesRepo.addFavourite(pid), 'Could not save this profile.'),
  removeFavourite: (pid) => unwrap(matchesRepo.removeFavourite(pid), 'Could not remove this favourite.'),

  // ── Verification (trust ladder) ──
  submitVerification: (payload) => unwrap(matchesRepo.submitVerification(payload), 'Could not submit for verification.'),
  myVerifications: () => unwrap(matchesRepo.myVerifications(), 'Could not load your submissions.'),
  createWaliLink: () => unwrap(matchesRepo.createWaliLink(), 'Could not create the wali link.'),

  // ── Support ──
  getTickets: () => unwrap(ticketsRepo.all(), 'Could not load tickets.'),
  createTicket: async (ticket) => {
    await unwrap(ticketsRepo.create(ticket), 'Could not create your ticket.');
    return { ok: true };
  },
};

// ── SWR hooks — drop-in caching/dedup for any page ──
export const keys = {
  profiles: (filters = {}) => ['profiles', filters],
  profile: (id) => ['profile', id],
  conversations: () => ['conversations'],
  messages: (cid) => ['messages', cid],
  suggestions: () => ['suggestions'],
  tickets: () => ['tickets'],
  stats: () => ['profiles', 'stats'],
};

export const useProfiles = (filters) => useSWR(keys.profiles(filters), () => api.getProfiles(filters));
export const useProfile = (id) => useSWR(id ? keys.profile(id) : null, () => api.getProfile(id));
export const useConversations = () => useSWR(keys.conversations(), api.getConversations);
export const useMessages = (cid) => useSWR(cid ? keys.messages(cid) : null, () => api.getMessages(cid));
export const useSuggestions = () => useSWR(keys.suggestions(), api.getSuggestions);
export const useTickets = () => useSWR(keys.tickets(), api.getTickets);
// Public community counts. Cached for 10 minutes: these numbers move slowly, and
// they sit above the fold, so a visitor scrolling back up should not re-fetch.
// The homepage's prerendered HTML carries the same counts as
// window.__SR_STATS__ (fetched live at build time by prerender-routes.mjs);
// they seed the first render so the hero shows the real member count on
// frame one instead of a "Members and growing" placeholder, and SWR
// revalidates against the live endpoint immediately after boot.
const bootStats = () => {
  try {
    const s = typeof window !== 'undefined' ? window.__SR_STATS__ : null;
    if (s && Number(s.browsable) > 0) return s;
  } catch { /* a malformed boot payload must never break the hook */ }
  return undefined;
};
export const useStats = () =>
  useSWR(keys.stats(), () => api.getStats(), {
    refreshInterval: 10 * 60 * 1000,
    revalidateOnFocus: false,
    fallbackData: bootStats(),
  });

export default api;
