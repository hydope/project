// ─── Community data — feed, communities and full-page post threads ──────────
// Remote mode (VITE_API_URL set): everything below is MariaDB through the
// PHP API — shared across devices and members. Local mode keeps ONLY the
// member's own browser-stored rooms/posts — Phase 5.1 (2026-12-17)
// deleted the invented default rooms / posts / reply threads entirely
// (DB-is-truth: local mode shows an EMPTY state, like production
// would, never fabricated rooms, posts or people).
import { read, write } from './api/storage';
import { http, useRemote } from './api/transport';
import { timeAgo } from './format';

const COMMUNITIES_KEY = 'community_communities';
const POSTS_KEY = 'community_posts';
const COMMENTS_KEY = 'community_comments';

export async function listCommunities() {
  if (useRemote) {
    const rooms = await http.get('/api/community');
    const ids = new Set(rooms.map(r => r.id));
    // The 'all' pseudo-room is a client concept; the API returns real rooms.
    return [{ id: 'all', name: 'All', icon: '🌍', members: rooms.reduce((n, r) => n + (r.members || 0), 0) },
      ...rooms.filter(r => r.id !== 'all'),
      ...(!ids.has('general') ? [{ id: 'general', name: 'General', icon: '💬', members: 0 }] : []),
    ];
  }
  const created = read(COMMUNITIES_KEY, []);
  // Empty state, not invented rooms: only rooms this member created.
  return [{ id: 'all', name: 'All', icon: '🌍', members: created.reduce((n, r) => n + (r.members || 0), 0) }, ...created];
}

export async function getCommunity(id) {
  return (await listCommunities()).find(c => c.id === id) || null;
}

export async function createCommunity({ name }) {
  if (useRemote) return http.post('/api/community', { name });
  const id = String(name || '').toLowerCase().replace(/[^a-z0-9]/g, '');
  if (!id || await getCommunity(id)) return null;
  const community = { id, name: String(name).trim(), icon: '🌍', members: 1, created: true };
  write(COMMUNITIES_KEY, [...read(COMMUNITIES_KEY, []), community]);
  return community;
}

// Member posts only — there is no seeded feed any more (Phase 5.1).
export async function listPosts(sub = 'all') {
  if (useRemote) {
    const rows = await http.get(`/api/community/${encodeURIComponent(sub)}/posts`);
    return rows.map(normalizePost);
  }
  return read(POSTS_KEY, []);
}

export async function getPost(id) {
  if (useRemote) {
    try {
      const row = await http.get(`/api/community/post/${encodeURIComponent(id)}`);
      return normalizePost(row, row.repliesList || []);
    } catch {
      return null;
    }
  }
  const wanted = String(id);
  return listPostsSync().find(p => String(p.id) === wanted) || null;
}

function listPostsSync() {
  return read(POSTS_KEY, []);
}

function normalizePost(row, repliesList) {
  return {
    id: String(row.id), sub: row.sub, title: row.title, body: row.body || '',
    author: row.author || 'Member', avatar: String(row.author || 'M').trim().charAt(0).toUpperCase() || 'M',
    replies: row.replies ?? (repliesList ? repliesList.length : 0),
    likes: row.likes ?? 0,
    // The posts API carries the timestamp in `time` (a raw MySQL
    // datetime), not `created_at` — the old either/or read the raw
    // string as the fallback and printed "2026-11-23 19:25:00" on the
    // card (Syed's live audit, 2026-11-29). Both fields now go through
    // timeAgo, which parses the MySQL format via parseServerTime.
    time: timeAgo(row.created_at || row.time || ''),
    tags: row.tags || [], pinned: row.pinned || false,
    _repliesList: repliesList,
  };
}

export async function createPost({ sub, title, body = '', author = 'Anonymous', avatar = 'A' }) {
  if (useRemote) {
    const target = sub && sub !== 'all' ? sub : 'general';
    // The 'general' bucket may not exist yet on a fresh DB — create it once.
    if (target === 'general') {
      try { await http.post('/api/community', { name: 'general' }); } catch { /* exists */ }
    }
    const { id } = await http.post(`/api/community/${encodeURIComponent(target)}/posts`, { title, body, author });
    return { id: String(id), sub: target, title: title.trim(), body: body.trim(), author, avatar };
  }
  const post = {
    id: `m-${Date.now()}`,
    sub: sub && sub !== 'all' ? sub : 'general',
    title: title.trim(),
    body: body.trim(),
    author,
    avatar,
    replies: 0,
    likes: 0,
    time: 'Just now',
    tags: [],
    mine: true,
  };
  write(POSTS_KEY, [post, ...read(POSTS_KEY, [])]);
  return post;
}

export async function listReplies(postId) {
  if (useRemote) {
    const post = await getPost(postId);
    return (post?._repliesList || []).map(r => ({
      id: String(r.id), author: r.author, body: r.body,
      time: r.time ? timeAgo(r.time) : '',
    }));
  }
  return read(COMMENTS_KEY, {})[String(postId)] || [];
}

export async function addReply(postId, { body, author = 'You' }) {
  if (useRemote) {
    const { id } = await http.post(`/api/community/post/${encodeURIComponent(postId)}/replies`, { body });
    return { id: String(id), author, body: body.trim(), time: 'Just now', mine: true };
  }
  const all = read(COMMENTS_KEY, {});
  const key = String(postId);
  const reply = { id: `mr-${Date.now()}`, author, body: body.trim(), time: 'Just now', mine: true };
  all[key] = [...(all[key] || []), reply];
  write(COMMENTS_KEY, all);
  return reply;
}

// ── Moderation (admin only) ────────────────────────────────────────────────
// DELETE /api/community/post/:id removes the post and its replies; the
// server requires an admin session (403 otherwise). Returns the deleted id.
export async function deletePost(id) {
  if (useRemote) return http.del(`/api/community/post/${encodeURIComponent(id)}`);
  write(POSTS_KEY, read(POSTS_KEY, []).filter(p => String(p.id) !== String(id)));
  return { ok: true, id };
}

export async function deleteReply(id) {
  if (useRemote) return http.del(`/api/community/reply/${encodeURIComponent(id)}`);
  const all = read(COMMENTS_KEY, {});
  for (const key of Object.keys(all)) {
    all[key] = all[key].filter(r => String(r.id) !== String(id));
  }
  write(COMMENTS_KEY, all);
  return { ok: true, id };
}

// Every surface links through this so the feed and the post page cannot drift.
export function postPath(post) {
  return `/community/${post.sub}/post/${post.id}`;
}

// Sections of a community that is not a real seeded room (member-created rooms,
// or the "general" bucket used when posting from the All feed).
export async function isKnownCommunity(id) {
  return !!(await getCommunity(id));
}

