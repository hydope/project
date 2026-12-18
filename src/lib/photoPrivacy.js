// Phase 5.4 (2026-12-17): THE photo-privacy sentence. One string, used
// on every surface that states the private-tier rule — Privacy policy,
// Settings, the photo control centre, help copy. The server serves the
// identical string from ProfileService::PHOTO_PRIVACY_SENTENCE via
// /api/config/ui (photoPrivacySentence) and both apps carry the same
// fallback in their uiConfig defaults. Do not re-word it anywhere;
// change it here and in ProfileService together.
export const PHOTO_PRIVACY_SENTENCE =
  'Private photos are blurred for everyone — clear only for people you approve or match with.';
