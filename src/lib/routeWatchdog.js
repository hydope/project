// Route-transition watchdog (Round-2, item 1 — diagnostic-first;
// Round-3, item 2 — rebuilt after the mechanism was proven).
//
// The stale-navigation defect: the URL changes but the PREVIOUS page's
// content keeps rendering under it. Round-3 reproduced it in the local
// harness and proved the mechanism: React Router navigations run as
// React transitions, and the Suspense boundary in LazyRoute sat at the
// same tree position for every route, so a transition waiting on a lazy
// route chunk kept the boundary's already-revealed content (the old
// page) on screen instead of showing the skeleton fallback — for
// exactly as long as the chunk took (1.44s under a 1.5s harness delay;
// ~2s in the live replay). The fix is the pathname-keyed Suspense
// boundary in routes.jsx.
//
// Why this watchdog lives OUTSIDE React: the Round-2 version was a
// component inside the route tree, and the harness showed it can never
// see the transition shape of the defect — while the old page is being
// retained, the new route's tree (watchdog included) has not mounted
// yet, so its effect only ever ran after the stale window had already
// closed. This version subscribes to the router directly (the same
// mechanism as the route-progress bar in routes.jsx) and polls the DOM
// from plain JS, so it observes the page exactly as the member sees it,
// mid-transition included. It also covers the second shape — a page
// that commits but renders the previous screen's content from app state
// (the verify-pending-under-/onboard render in replay #2) — because
// both shapes present identically from outside: after the location
// changes, the rendered fingerprint still equals the previous page's.
//
// Behaviour: on every location change it fingerprints the rendered page
// (document.title + first heading) every 200ms. If the new path is
// STILL rendering the previous path's fingerprint 1s after the change,
// it logs 'route_stale_suspect' to the admin User Logs pipeline with
// both paths and the estimated stale duration (staleMs). Sub-second
// matches are not logged: a fast chunk load is normal, and the
// Round-2 version's single check at 3s structurally could never see
// the ~1.5–2s flashes members actually hit. After a page settles, a
// short refresh window keeps the settled fingerprint tracking the
// page's final content (a skeleton signature must not become the
// baseline the next navigation is compared against).
//
// Best-effort by design — logging must never break the page it
// observes (same contract as eventLog itself).
import { logEvent } from './eventLog.js';

function pageSignature() {
  try {
    const h1 = document.querySelector('h1')?.textContent?.trim().slice(0, 60) || '';
    return `${document.title} :: ${h1}`;
  } catch {
    return '';
  }
}

let installed = false;

export function watchNavigation(router) {
  if (installed || typeof window === 'undefined' || typeof document === 'undefined') return;
  installed = true;

  let lastPath = window.location.pathname;
  let lastSettled = null; // { path, sig } — fingerprint of the page the member was last settled on
  let watchIv = null;
  let refreshIv = null;

  const stopWatch = () => { if (watchIv) { clearInterval(watchIv); watchIv = null; } };
  const stopRefresh = () => { if (refreshIv) { clearInterval(refreshIv); refreshIv = null; } };

  // After a settle, keep the baseline honest for a few seconds: the
  // first stable signature can be a loading skeleton, and the page's
  // real title/heading lands a moment later.
  function startRefresh(path) {
    stopRefresh();
    const until = Date.now() + 8000;
    let cand = null;
    let seen = 0;
    refreshIv = setInterval(() => {
      if (window.location.pathname !== path || Date.now() > until) { stopRefresh(); return; }
      const sig = pageSignature();
      if (sig && sig === cand) seen += 1; else { cand = sig; seen = 1; }
      if (cand && seen >= 2 && lastSettled && lastSettled.path === path && lastSettled.sig !== cand) {
        lastSettled = { path, sig: cand };
      }
    }, 500);
  }

  function beginWatch(path, prev) {
    stopWatch();
    stopRefresh();
    const startedAt = Date.now();
    let logged = false;
    let candidate = null;
    let candidateSeen = 0;
    watchIv = setInterval(() => {
      const elapsed = Date.now() - startedAt;
      const sig = pageSignature();
      if (prev && prev.path !== path && sig && sig === prev.sig) {
        // The new path is rendering the previous page's content.
        if (elapsed >= 1000 && !logged) {
          logged = true;
          try {
            logEvent('error', 'route_stale_suspect', {
              form: 'route-watchdog',
              message: `path ${path} still renders the previous page (${prev.path}) ${elapsed}ms after navigation: ${sig}`.slice(0, 300),
              staleMs: elapsed,
            });
          } catch { /* best-effort */ }
        }
        return; // still stale — keep watching for the settle
      }
      // Settled once a non-stale signature holds for two consecutive
      // polls (~400ms): a single glimpse can be a transient state,
      // which must not become the fingerprint later navigations are
      // compared against.
      if (sig && sig === candidate) {
        candidateSeen += 1;
      } else {
        candidate = sig;
        candidateSeen = 1;
      }
      if (candidate && candidateSeen >= 2) {
        lastSettled = { path, sig: candidate };
        stopWatch();
        startRefresh(path);
        return;
      }
      if (elapsed > 10000) stopWatch(); // never watch forever
    }, 200);
  }

  function checkPath() {
    const path = window.location.pathname;
    if (path !== lastPath) {
      const prev = lastSettled;
      lastPath = path;
      beginWatch(path, prev);
    }
  }

  // Baseline: settle the fingerprint of the page we landed on, so the
  // first navigation has something to compare against.
  beginWatch(lastPath, null);
  if (router && typeof router.subscribe === 'function') {
    router.subscribe(checkPath);
  }
  // Backstop: subscription timing varies across router states; a slow
  // poll guarantees the change is noticed within 250ms regardless.
  setInterval(checkPath, 250);
}
