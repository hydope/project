/**
 * Display normalization for user-entered location data.
 *
 * Cities and countries are free-text in profiles, so the stored values vary
 * ("Usa", "USA", "usa", "  Dubai "). Rendering them raw produces visible
 * inconsistency ("Baltimore, Usa" on a card vs "Baltimore, USA" on the
 * detail page for the same place). This normalizes for DISPLAY only — the
 * stored data is never mutated.
 */

// Abbreviations that must always render fully uppercased.
const UPPER_ABBREVIATIONS = new Set(['usa', 'uk', 'uae', 'ksa', 'qatar']);

// CSS object-position for a profile photo (2026-11-29): the member's
// own drag-to-position focal point when they set one in the photo
// editor (photoFocus {x, y} percentages from the API), otherwise the
// automatic face-biased anchor — faces in portrait selfies sit in the
// upper-middle band, so 50% 30% survives a cover crop far better than
// the top edge or dead centre did.
export function photoObjectPosition(profile) {
  const f = profile?.photoFocus;
  if (f && Number.isFinite(f.x) && Number.isFinite(f.y)) return `${f.x}% ${f.y}%`;
  return '50% 30%';
}

export function formatCountry(raw) {
  const s = String(raw || '').trim();
  if (!s) return '';
  const lower = s.toLowerCase();
  if (UPPER_ABBREVIATIONS.has(lower)) return lower.toUpperCase();
  // Title-case each word: "united states" -> "United States".
  return s
    .split(/\s+/)
    .map((w) => (w ? w.charAt(0).toUpperCase() + w.slice(1).toLowerCase() : w))
    .join(' ');
}

// Location slug with diacritic transliteration (2026-12-14 P1): the old
// inline slugify dropped every non-[a-z0-9] run, so "Malmö" became
// "malm" and "Zürich" became "z-rich". NFD decomposition strips the
// combining marks (ö -> o, ü -> u, ã -> a); the few letters NFD cannot
// decompose (ß, æ, ø, đ, ł, þ) are mapped by hand. Must stay identical
// to slugifyLocation() in php-api/lib/db.php and scripts/prerender-routes.mjs.
const SLUG_CHAR_MAP = { 'ß': 'ss', 'æ': 'ae', 'œ': 'oe', 'ø': 'o', 'đ': 'd', 'ł': 'l', 'þ': 'th', 'ð': 'd' };
export function slugifyLocation(raw) {
  return String(raw || '')
    .toLowerCase()
    .replace(/[ßæœøđłþð]/g, (ch) => SLUG_CHAR_MAP[ch])
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-+|-+$/g, '');
}

// Slugs minted by the old non-transliterating slugify, kept working:
// CityPage redirects them to the canonical slug, and the API resolver
// accepts them as lookup aliases. Only unambiguous, known places.
export const LEGACY_LOCATION_SLUGS = {
  malm: 'malmo',
  'z-rich': 'zurich',
  's-o-paulo': 'sao-paulo',
  'i-zmir': 'izmir',
};

// Display-only city typo aliases (mirrors CITY_CANONICAL in
// php-api/lib/ProfileService.php, which fixes them at save time).
const CITY_DISPLAY_ALIASES = {
  mutan: 'Multan', karchi: 'Karachi', bombay: 'Mumbai', madras: 'Chennai',
  calcutta: 'Kolkata', bangalore: 'Bengaluru', nyc: 'New York',
};
export function formatCity(raw) {
  const s = String(raw || '').trim().replace(/\s+/g, ' ');
  if (!s) return '';
  const alias = CITY_DISPLAY_ALIASES[s.toLowerCase()];
  if (alias) return alias;
  // Title-case only all-lower/all-upper input; styled names pass through.
  if (s === s.toLowerCase() || s === s.toUpperCase()) {
    return s.toLowerCase().replace(/(^|\s|-)(\p{L})/gu, (m, sep, ch) => sep + ch.toUpperCase());
  }
  return s;
}

const SHORT_MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

// Last-seen display switch (Syed's order, 2026-11-14): OFF. Profile cards
// and profile pages no longer show "Last seen <date>" — a browsing visitor
// kept meeting weeks-old dates on dormant profiles, which reads as a dead
// site. The API still sends lastActiveAt and the formatters below still
// work; only the display is gated, so flipping this one constant back to
// true restores the label exactly as it was.
export const SHOW_LAST_SEEN = false;

/** Parse a server timestamp to epoch ms. The API returns MySQL
 * datetimes ("2026-11-23 19:25:00", UTC) in some payloads — a format
 * Safari refuses to parse at all and Chrome reads as LOCAL time.
 * Normalising to ISO-UTC here keeps every formatter below honest in
 * every browser (2026-11-29: community posts showed the raw string
 * because the field that carried it never parsed). */
export function parseServerTime(value) {
  if (!value) return NaN;
  const s = String(value);
  const norm = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(s) ? `${s.replace(' ', 'T')}Z` : s;
  return new Date(norm).getTime();
}

/** "8 Nov 2026" — the actual calendar date of an ISO timestamp, in the
 * viewer's local timezone. Fixed English month abbreviations so the label
 * reads identically for every viewer. Null for missing/invalid input. */
export function formatDateShort(iso) {
  if (!iso) return null;
  const t = parseServerTime(iso);
  if (Number.isNaN(t)) return null;
  const d = new Date(t);
  return `${d.getDate()} ${SHORT_MONTHS[d.getMonth()]} ${d.getFullYear()}`;
}

/** "Nov 29, 2026" — the blog's one date format (2026-11-29, Syed's
 * audit: cards mixed the static articles' "Aug 20, 2026" with raw
 * "2026-11-29" sliced out of the API timestamp). Read in UTC so the
 * printed day is the publish day everywhere. */
export function formatBlogDate(value) {
  if (!value) return '';
  const t = parseServerTime(value);
  if (Number.isNaN(t)) return '';
  const d = new Date(t);
  return `${SHORT_MONTHS[d.getUTCMonth()]} ${d.getUTCDate()}, ${d.getUTCFullYear()}`;
}

/** True when a last-active instant is more than a week old — the stale
 * (muted) styling a profile not seen recently has always carried. */
export function isStaleActivity(iso) {
  if (!iso) return false;
  const t = parseServerTime(iso);
  if (Number.isNaN(t)) return false;
  return Date.now() - t > 7 * 24 * 3600 * 1000;
}

/** "29 Nov 2026, 14:05" — full local date-time of a server timestamp.
 * Null for missing/invalid input. Added Phase 6 (2026-12-17) so admin
 * surfaces stop hand-rolling `new Date(rawMysqlString)` (S2-2 class). */
export function formatDateTime(value) {
  if (!value) return null;
  const t = parseServerTime(value);
  if (Number.isNaN(t)) return null;
  const d = new Date(t);
  return `${d.getDate()} ${SHORT_MONTHS[d.getMonth()]} ${d.getFullYear()}, ${d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' })}`;
}

/** Thread clock label: "8:21 PM" today, "Yesterday · 8:21 PM", then
 * "Dec 12 · 8:21 PM". Moved here from Messages.jsx (Phase 6, S2-2) so
 * the one implementation parses through parseServerTime. */
export function clockTime(value) {
  const t = parseServerTime(value);
  if (Number.isNaN(t)) return '';
  const d = new Date(t);
  const time = d.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
  const startOf = (x) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
  const days = Math.round((startOf(new Date()) - startOf(d)) / 86400000);
  if (days <= 0) return time;
  if (days === 1) return `Yesterday · ${time}`;
  return `${d.toLocaleDateString([], { month: 'short', day: 'numeric' })} · ${time}`;
}

/** Relative time ("2h ago", "3d ago") — falls back to a short date for old items. */
export function timeAgo(iso) {
  const t = parseServerTime(iso);
  if (Number.isNaN(t)) return '';
  const s = Math.max(0, Math.floor((Date.now() - t) / 1000));
  if (s < 60) return 'just now';
  const m = Math.floor(s / 60);
  if (m < 60) return `${m}m ago`;
  const h = Math.floor(m / 60);
  if (h < 24) return `${h}h ago`;
  const d = Math.floor(h / 24);
  if (d < 7) return `${d}d ago`;
  return new Date(t).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
}
