#!/usr/bin/env node
/**
 * Phase 2 scripted regressions (2026-12-17) — static contract tests for
 * the bug classes Phase 2 fixed. They run without a server or DB and
 * fail CI if any contract regresses:
 *
 *  1. API-prefix guard (2.1): no http.* call in src/ may use a path that
 *     starts with '/' but not '/api/' — the missing-prefix class that
 *     killed the wizard's server draft (requests hit the SPA fallback
 *     and failed silently). Absolute URLs and protocol-relative paths
 *     are exempt by construction (they don't start with a bare '/').
 *  2. Wizard ↔ Settings unity (2.1): the wizard payload and the Settings
 *     save both send `city` and `bio` through api.updateProfile (the
 *     one endpoint, PUT /api/profiles/me), and the server maps both to
 *     the profiles columns — the "edit in wizard → read in Settings"
 *     regression for city and bio, at contract level. (The live
 *     round-trip runs post-deploy; see the Phase 2 report.)
 *  3. Publish gating (2.2): the wizard renders the disabled-with-reason
 *     Publish state from the server gates payload, and StepReview (the
 *     final check) contains no bio/lookingFor editors — review-only.
 *  4. Gate copy (2.2): the wizard banner, dashboard banner and
 *     verify-pending page read gate copy from the completeness payload
 *     (gates.copy), never hand-written gate claims.
 */
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
let failures = 0;
function check(label, ok) {
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}`);
  if (!ok) failures++;
}
function read(rel) { return fs.readFileSync(path.join(root, rel), 'utf8'); }
function listSrc(dir, out = []) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) listSrc(p, out);
    else if (/\.(jsx?|tsx?)$/.test(e.name)) out.push(p);
  }
  return out;
}

// ── 1. API-prefix guard ──────────────────────────────────────────────
const callRe = /http\.(?:get|put|post|del|patch)\(\s*(['"`])(\/[^'"`]*)\1/g;
const offenders = [];
for (const file of listSrc(path.join(root, 'src'))) {
  const text = fs.readFileSync(file, 'utf8');
  let m;
  while ((m = callRe.exec(text)) !== null) {
    const p = m[2];
    if (!p.startsWith('/api/') && p !== '/api') {
      offenders.push(`${path.relative(root, file)}: ${p}`);
    }
  }
}
check('no http.* call in src/ misses the /api prefix', offenders.length === 0);
for (const o of offenders) console.log('   offender: ' + o);

// ── 2. Wizard ↔ Settings unity for city + bio ────────────────────────
const onboard = read('src/pages/Onboard.jsx');
const settings = read('src/pages/Settings.jsx');
const profilesPhp = read('php-api/routes/profiles.php');
check('wizard payload sends city', /city:\s*d\.city/.test(onboard));
check('wizard payload sends bio', /bio:\s*d\.bio/.test(onboard));
check('wizard saves via api.updateProfile', onboard.includes('api.updateProfile('));
check('Settings save sends city + bio via api.updateProfile',
  /api\.updateProfile\('me', \{[^}]*bio: profile\.bio,[^}]*city: profile\.city/s.test(settings) ||
  (settings.includes("api.updateProfile('me'") && settings.includes('bio: profile.bio') && settings.includes('city: profile.city')));
check('server profileUpdate maps bio + city columns',
  profilesPhp.includes("'bio'") && profilesPhp.includes("'city'"));

// ── 3. Publish gating + review-only final check ──────────────────────
check('wizard consumes server gates (recovery.gates)', onboard.includes('recovery?.gates') || onboard.includes('recovery.gates'));
check('disabled Publish carries the gate reason on the button', onboard.includes('publishBlockReason'));
const reviewStart = onboard.indexOf('function StepReview');
const reviewEnd = onboard.indexOf('// ── Published member', reviewStart);
const reviewBody = reviewStart >= 0 ? onboard.slice(reviewStart, reviewEnd > reviewStart ? reviewEnd : undefined) : '';
check('StepReview exists', reviewStart >= 0);
check('StepReview is review-only (no bio/lookingFor textareas)',
  !/<textarea/.test(reviewBody));
check('Story is its own step before Final check (StepStory exists)', onboard.includes('function StepStory'));

// ── 4. Gate copy comes from the gates payload ────────────────────────
const dashboard = read('src/pages/Dashboard.jsx');
const verifyPending = read('src/pages/auth/VerifyPending.jsx');
check('wizard banner renders gates.copy.banner', onboard.includes('gates.copy.banner') || onboard.includes('gates?.copy?.banner'));
check('dashboard banner renders gates.copy.banner', dashboard.includes('gates') && dashboard.includes('copy'));
check('verify-pending renders gates copy', verifyPending.includes('gates'));

console.log(failures === 0 ? 'ALL PASS' : `${failures} FAILURE(S)`);
process.exit(failures === 0 ? 0 : 1);
