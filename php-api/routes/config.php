<?php
/**
 * UI Configuration endpoint for mobile apps (and web).
 *
 * GET /api/config/ui
 *
 * Returns labels, filter options, and feature flags that the mobile apps
 * fetch at launch. Changing these values on the server propagates to the
 * apps automatically — no app code change or store update needed.
 *
 * This is the "API-driven labels" half of the web↔app connection.
 */

function handleUiConfig(): void
{
    // Gender labels used in profile search / browse screens.
    // Keep in sync with the website's search filters.
    $genderOptions = [
        ['label' => 'Female', 'value' => 'female'],
        ['label' => 'Male', 'value' => 'male'],
    ];

    // Profile search filters: which filters the apps should render.
    // The website removed the Marja filter — apps follow via this flag.
    $searchFilters = [
        'gender' => [
            'enabled' => true,
            'options' => $genderOptions,
        ],
        'marja' => [
            'enabled' => false,
        ],
        // Phase 5.4: ONE age range everywhere — ProfileService::AGE_MIN /
        // AGE_MAX (18–100, the registration rule). This endpoint used to
        // hard-code 18–60 while registration, the wizard and browse all
        // used 18–100; the apps now receive the same single value.
        'age' => ['enabled' => true, 'min' => ProfileService::AGE_MIN, 'max' => ProfileService::AGE_MAX],
        'city' => ['enabled' => true],
        'country' => ['enabled' => true],
    ];

    // Feature flags the apps can honor without a code push.
    $features = [
        'blog' => true,
        'community' => true,
        'matchmaker' => true,
        'biodata_maker' => true,
    ];

    // Display behaviour flags (Admin → Settings → Conversion & growth;
    // Syed's rule, 2026-11-29: behaviour changes belong in the panel, not
    // in a code deploy). The web app reads this same block. Defaults here
    // match the settings' defaults, so a missing row changes nothing.
    $display = [
        'heroSearch' => siteSettingBool('hero_search_enabled', true),
        'trustStrip' => siteSettingBool('trust_strip_enabled', true),
        'verifyBanner' => siteSettingBool('verify_banner_enabled', true),
        // Matches & interests (2026-11-30): clients phrase the verify
        // step from this flag so copy stays honest if an admin restores
        // the interest gate from the panel.
        'interestRequireVerified' => siteSettingBool('interest_require_verified', false),
        // Matching batch (2026-12-09): the waiting-interests banner, the
        // active-member suggestions and the pre-send photo nudge. All
        // default ON; clients treat a missing flag as ON so an older
        // cached config can never silently disable them.
        'waitingInterestsBanner' => siteSettingBool('waiting_interests_banner_enabled', true),
        'activeSuggestions' => siteSettingBool('active_suggestions_enabled', true),
        'photoNudge' => siteSettingBool('photo_nudge_enabled', true),
    ];

    json([
        'ok' => true,
        'config' => [
            'genderOptions' => $genderOptions,
            'searchFilters' => $searchFilters,
            'features' => $features,
            'display' => $display,
            // Phase 5.4: the shared values every client renders from —
            // the age range and the ONE photo-privacy sentence
            // (ProfileService::PHOTO_PRIVACY_SENTENCE, mirrored in
            // src/lib/photoPrivacy.js). Clients must not re-word these.
            'ageRange' => ['min' => ProfileService::AGE_MIN, 'max' => ProfileService::AGE_MAX],
            'photoPrivacySentence' => ProfileService::PHOTO_PRIVACY_SENTENCE,
            'matchmakerRetentionDays' => siteSettingInt('matchmaker_retention_days', 60, 1, 365),
            'verificationTokenHours' => 72,
        ],
        // Bump when the shape changes so apps can invalidate caches.
        'version' => 5,
    ]);
}
