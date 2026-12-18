// Phase 5.2c (2026-12-17): client-side mirror of the server name-sanity
// guard (ProfileService::displayNameError). The server is the authority —
// this exists so the register form and the wizard can tell the member
// immediately instead of after a round trip. Keep the two in step.
const BLOCKED_NAMES = new Set([
  'xyz', 'abc', 'abcd', 'test', 'testing', 'asdf', 'qwerty', 'unknown',
  'anonymous', 'n/a', 'na', 'none', 'null', 'user', 'member', 'name',
  'first name', 'last name', 'your name', 'any', 'any name', 'demo', 'sample',
]);

export function displayNameError(name) {
  const v = String(name || '').replace(/\s+/g, ' ').trim();
  if (v === '') return 'Please enter your name.';
  if (v.length < 2) return 'Please enter your full name.';
  if (!/\p{L}/u.test(v)) return 'Please enter your real name.';
  if (/\d/.test(v)) return 'Your name cannot contain numbers — please enter your real name.';
  const lower = v.toLowerCase();
  if (BLOCKED_NAMES.has(lower)) return 'Please enter your real name.';
  if (/^(.)\1+$/u.test(lower.replace(/ /g, ''))) return 'Please enter your real name.';
  if (/(.)\1{3,}/u.test(lower)) return 'Please enter your real name.';
  return null;
}

// The ONE age range (Phase 5.4): mirrors ProfileService::AGE_MIN/MAX and
// the /api/config/ui ageRange the apps consume. 18–100 everywhere.
export const AGE_MIN = 18;
export const AGE_MAX = 100;
