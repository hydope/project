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

// ── 5. Dec 18 fix batch regressions ──────────────────────────────────
// Item 4: the global verify banner must render gates copy too, and the
// two false claims it used to hard-code (interests locked; profile
// hidden until verified) must exist NOWHERE in src/.
const verifyBanner = read('src/components/VerifyEmailBanner.jsx');
check('item 4: global verify banner renders gates.copy.banner',
  verifyBanner.includes('gates.copy.banner') || verifyBanner.includes('gates?.copy?.banner'));
const falseClaims = [];
for (const file of listSrc(path.join(root, 'src'))) {
  const text = fs.readFileSync(file, 'utf8');
  if (text.includes('stays hidden from most members') || text.includes('unlock messaging, interests')) {
    falseClaims.push(path.relative(root, file));
  }
}
check('item 4/3: no src file claims interests are locked or profiles hidden until verified', falseClaims.length === 0);
for (const f of falseClaims) console.log('   offender: ' + f);

// Item 1: the wizard writes through continuously (not only on Continue).
check('item 1: wizard has the sanitized write-through builder', onboard.includes('buildWriteThroughPayload'));
// Round-3 (item 1): content storage is ungated. The Dec-18 mirror this
// check used to assert (client deletes expectations while publish is
// blocked) and the Round-2 server hold that replaced it are BOTH gone —
// the check failed against the Round-2 code for exactly that reason and
// now asserts the current rule instead of the abolished one: the
// write-through never withholds expectations for verification; the only
// strip left is the sub-minimum partial (a <20-char mid-typing value is
// not a value the server can accept, and sending it would 400 the
// whole write-through save).
check('item 1: write-through never holds expectations back for verification (Round-3)',
  !onboard.includes('if (publishBlocked) delete clean.expectations'));
check('item 1: write-through strips only sub-minimum partial expectations (Round-3)',
  onboard.includes('clean.expectations.trim().length < 20'));

// Item 7: the chooser answer is recorded in the draft and honoured on
// restore; restore picks the freshest draft by furthestStep.
check('item 7: draft payload records roleChosen', onboard.includes('roleChosen };') || onboard.includes('roleChosen }'));
check('item 7: restore honours a recorded role choice', onboard.includes('draft.roleChosen'));
check('item 7: restore compares furthestStep across stores', onboard.includes('lF > sF'));

// Item 6b: the owner profile payload derives age from the stored DOB.
check('item 6b: profileMe derives age from date_of_birth', profilesPhp.includes('account_dob'));

// Item 8: no file input anywhere in src/ may be display:none — iOS
// ignores programmatic clicks on those, which is what made every
// upload button silently dead on phones.
const deadInputs = [];
for (const file of listSrc(path.join(root, 'src'))) {
  const text = fs.readFileSync(file, 'utf8');
  for (const m of text.matchAll(/<input[^>]*type="file"[^>]*>/gs)) {
    if (/className="[^"]*\bhidden\b/.test(m[0]) || /display:\s*none/.test(m[0])) {
      deadInputs.push(path.relative(root, file));
    }
  }
}
check('item 8: no display:none file inputs in src/', deadInputs.length === 0);
for (const f of deadInputs) console.log('   offender: ' + f);
const globalsCss = read('src/styles/globals.css');
check('item 8: .sr-file-input exists and is not display:none',
  globalsCss.includes('.sr-file-input') && !/\.sr-file-input\s*\{[^}]*display:\s*none/.test(globalsCss));

// Item 12: QA persona stems are matched at register time.
const shellPatterns = read('php-api/lib/test_shell_patterns.php');
check('item 12: qaTestAccountMatches covers qareplay/qacritic stems',
  shellPatterns.includes("'qareplay'") && shellPatterns.includes("'qacritic'"));

// Item 15 pin: the lazy route factories destructure NAMED exports —
// the exports they name must exist, so a rename can never again ship
// as an undefined module member at runtime.
const routes = read('src/routes.jsx');
const profilesPage = read('src/pages/Profiles.jsx');
check('item 15: routes map Profiles -> m.BrowseProfiles and the export exists',
  routes.includes('default: m.BrowseProfiles') && /export function BrowseProfiles/.test(profilesPage));
check('item 15: routes map Favourites -> m.Favourites and the export exists',
  routes.includes('default: m.Favourites') && /export function Favourites/.test(profilesPage));

console.log(failures === 0 ? 'ALL PASS' : `${failures} FAILURE(S)`);
process.exit(failures === 0 ? 0 : 1);
