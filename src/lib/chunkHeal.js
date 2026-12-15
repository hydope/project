// Stale-bundle self-heal, shared by the entry point and both error
// boundaries. After a deploy, a client can hold a page/bundle mix whose
// lazy chunks no longer exist on the server (deploys replace every hashed
// chunk name). The dynamic import then fails and there is no in-place
// retry that can fix it — the only cure is one hard reload, so the
// browser fetches the fresh index.html (served no-store) and the chunks
// that match it.
//
// Loop safety: the heal is guarded by a timestamp in sessionStorage — at
// most one heal per HEAL_WINDOW_MS. If the reloaded page hits the same
// failure inside the window, the heal refuses and the caller's normal
// error screen shows instead of a reload loop. A boot that survives
// CLEAR_AFTER_MS clears the flag, so a later deploy can heal again
// (the previous per-boundary flags were never cleared, which permanently
// disabled self-healing for the rest of a long-lived mobile tab session).

const KEY = 'sr_chunk_heal_at';
const HEAL_WINDOW_MS = 30_000;
const CLEAR_AFTER_MS = 10_000;

// Real chunk-failure shapes across browsers and bundlers: webpack's
// ChunkLoadError, Chrome's dynamic-import TypeError, Safari's module
// message, Firefox's import failure, Vite's CSS preload failure, and
// Chrome's MIME rejection — the shape a missing chunk takes on this host,
// where the SPA fallback answers the dead URL with index.html instead of
// JavaScript.
//
// The last three patterns are the stale-mix shapes that are NOT fetch
// failures: when an edge cache serves one build's chunk against another
// build's importers (proven on this host, 2026-11-12), the module system
// itself throws — a missing-export link error, or a temporal-dead-zone
// ReferenceError when the mixed copy evaluates a binding before its
// declaration runs. On 2026-11-16 a real member hit the TDZ shape
// ("Cannot access 'M' before initialization") on /profiles ~18 times in
// 15 minutes: the boundary logged it, showed the crash screen, and every
// manual refresh re-served the same poisoned mix, until he deleted his
// account. A genuine code bug in these shapes would crash every visitor
// on the route; a single visitor crashing repeatedly is a poisoned
// cache, and one guarded hard reload is the cure — the same guard below
// keeps a genuine bug from looping (second crash shows the manual UI).
//
// The 'default' shapes (added 2026-11-20) are the same failure one step
// later: when the dead chunk URL is answered by the SPA fallback, some
// browsers resolve the import with a non-module instead of rejecting,
// and React.lazy throws reading `.default` off it — V8: "Cannot read
// properties of undefined (reading 'default')", Safari: "undefined is
// not an object (evaluating 'e._result.default')". The event log showed
// a guest on /shia-nikah-united-kingdom hitting the boundary four times
// in eight seconds because the heal did not recognize either shape.
const CHUNK_ERROR_RE =
  /chunkloaderror|loading chunk \d+ failed|failed to fetch dynamically imported module|failed to load module script|importing a module script failed|unable to preload css|error loading dynamically imported module|does not provide an export|before initialization|uninitialized variable|cannot read properties of undefined \(reading 'default'\)|undefined is not an object \(evaluating '[^']*\.default'\)|can't access property "default"/i;

export function isChunkLoadError(error) {
  if (!error) return false;
  if (error.name === 'ChunkLoadError') return true;
  return CHUNK_ERROR_RE.test(String(error.message || error));
}

// Set the moment this boot sees any chunk-load failure. A boot that is
// still failing must not have its heal flag cleared by the success timer
// below — the app shell can be alive while a route chunk is still
// erroring, and clearing early would re-arm a second heal inside the
// window for one incident.
let bootSawChunkError = false;

// If `error` is a chunk-load failure and no heal happened inside the
// window, start one hard reload and return true. Otherwise return false
// and let the caller fall through to its normal error UI.
// Cache-busting hard reload. A plain reload can re-serve the same stale
// document from the shared cache (index.html carries s-maxage=600) or a
// mobile browser's back/forward cache, pointing at chunks the deploy
// already deleted — the heal then lands on the same error screen
// (observed on iPhone during back-to-back deploys, 2026-12-14). A unique
// query parameter bypasses every cache layer and forces a fresh document
// whose chunk names match the live build.
export function hardReload() {
  try {
    const url = new URL(window.location.href);
    url.searchParams.set('_heal', String(Date.now()));
    window.location.replace(url.toString());
  } catch {
    window.location.reload();
  }
}

export function healChunkLoadError(error) {
  if (!isChunkLoadError(error)) return false;
  bootSawChunkError = true;
  try {
    const last = Number(sessionStorage.getItem(KEY) || 0);
    if (Date.now() - last < HEAL_WINDOW_MS) return false;
    sessionStorage.setItem(KEY, String(Date.now()));
  } catch {
    return false; // no storage → cannot guard → never risk a loop
  }
  hardReload();
  return true;
}

// Call once at boot: if the app is still alive after CLEAR_AFTER_MS —
// and this boot saw no chunk failure — the load counts as successful:
// forget any earlier heal.
export function clearChunkHealFlagOnBoot() {
  setTimeout(() => {
    if (bootSawChunkError) return;
    try {
      sessionStorage.removeItem(KEY);
    } catch {
      /* storage unavailable — the timestamp window still bounds heals */
    }
  }, CLEAR_AFTER_MS);
}
