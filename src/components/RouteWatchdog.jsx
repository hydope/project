import { useEffect } from 'react';
import { useLocation } from 'react-router-dom';
import { logEvent } from '../lib/eventLog';

// Route-transition watchdog (Round-2, item 1 — diagnostic-first).
//
// The stale-navigation defect — the URL changes but the PREVIOUS page's
// content keeps rendering until a manual reload — reproduced twice in
// live verification replays (two different builds) but did NOT reproduce
// in a local scripted-navigation pass over the production build
// (verify-pending → /onboard, the full wizard, and header navigations
// all rendered the correct page). No mechanism is claimed. This
// watchdog makes the next live occurrence identify itself: after every
// client-side navigation it waits for the route to settle, fingerprints
// the rendered page (document.title + first heading), and if the new
// path renders a fingerprint IDENTICAL to the previous path's — the
// exact reported symptom — it logs 'route_stale_suspect' to the admin
// User Logs pipeline with both paths and the shared fingerprint. The
// error kind also attaches the build tag (see lib/eventLog.js), so the
// report names the exact build the member was holding.
//
// The fingerprint lives in module scope, not component state: LazyRoute
// remounts per route, so only a module-level value survives a
// navigation. Best-effort by design — logging must never break the page
// it observes (same contract as eventLog itself).
let lastSettled = null;

function pageSignature() {
  try {
    const h1 = document.querySelector('h1')?.textContent?.trim().slice(0, 60) || '';
    return `${document.title} :: ${h1}`;
  } catch {
    return '';
  }
}

export default function RouteWatchdog() {
  const { pathname } = useLocation();
  useEffect(() => {
    const path = pathname;
    const t = setTimeout(() => {
      const sig = pageSignature();
      if (lastSettled && lastSettled.path !== path && sig && sig === lastSettled.sig) {
        logEvent('error', 'route_stale_suspect', {
          form: 'route-watchdog',
          message: `path ${path} renders the same title/heading as previous path ${lastSettled.path}: ${sig}`.slice(0, 300),
        });
      }
      lastSettled = { path, sig };
    }, 3000);
    return () => clearTimeout(t);
  }, [pathname]);
  return null;
}
