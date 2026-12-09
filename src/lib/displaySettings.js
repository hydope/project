import { useEffect, useState } from 'react';
import { http } from './api/transport';

// Display behaviour flags, owned by Admin → Settings → Conversion &
// growth (Syed's rule, 2026-11-29: behaviour changes belong in the admin
// panel, not in a code deploy). The server exposes them on the public
// GET /api/config/ui payload (`config.display`); this module fetches it
// once per page load and shares the result with every consumer.
//
// Defaults are TRUE while loading and on any fetch failure: the surfaces
// these flags gate (hero search, trust strip, verify banner) are the
// site's current behaviour, so a slow or broken config read must never
// make them vanish. The one exception is interestRequireVerified, whose
// shipped default is FALSE (the 2026-11-30 softened interest gate), so
// it defaults false here too and only reads true when the server says so.
// The matching-batch flags (2026-12-09: waiting-interests banner,
// active-member suggestions, photo nudge) follow the TRUE rule.
const DEFAULTS = {
  heroSearch: true, trustStrip: true, verifyBanner: true, interestRequireVerified: false,
  waitingInterestsBanner: true, activeSuggestions: true, photoNudge: true,
};

let cache = null;
let inflight = null;

function load() {
  if (cache) return Promise.resolve(cache);
  if (!inflight) {
    inflight = http.get('/api/config/ui')
      .then((res) => {
        const d = res?.config?.display || {};
        cache = {
          heroSearch: d.heroSearch !== false,
          trustStrip: d.trustStrip !== false,
          verifyBanner: d.verifyBanner !== false,
          interestRequireVerified: d.interestRequireVerified === true,
          waitingInterestsBanner: d.waitingInterestsBanner !== false,
          activeSuggestions: d.activeSuggestions !== false,
          photoNudge: d.photoNudge !== false,
        };
        return cache;
      })
      .catch(() => DEFAULTS);
  }
  return inflight;
}

export function useDisplaySettings() {
  const [settings, setSettings] = useState(cache || DEFAULTS);
  useEffect(() => {
    let on = true;
    load().then((s) => { if (on) setSettings(s); });
    return () => { on = false; };
  }, []);
  return settings;
}
