<?php
// ─── Profile service ─────────────────────────────────────────────────────────
// Business logic for profiles, extracted from routes/profiles.php.
// Routes handle HTTP (parse input, call service, format response).
// This class handles domain rules (validation, privacy, normalization).
//
// Pattern for future extractions:
//   PhotoService  ← photoUpload/photoServe/photoDelete
//   InterestService ← profileInterest/profileUninterest
//   NotificationService ← notifyUser/notificationsList

declare(strict_types=1);

class ProfileService
{
    /**
     * Canonical country names (2026-11-24 audit E-01a, Phase 4B).
     *
     * The stored country is free text, and the title-casing in
     * normalizeLocation() below actively manufactures variants — "USA"
     * becomes "Usa", "UAE" becomes "Uae" — so the same country ends up
     * stored three ways and exact-match filters miss rows. Keys are the
     * lowercase spellings members actually type; values are the canonical
     * forms the product already uses: the onboarding COUNTRIES list
     * (src/lib/onboardingData.js) spells them 'USA', 'United Kingdom',
     * 'UAE', 'Saudi Arabia', and the live data's majority forms agree
     * (audit sample: USA 20 vs Usa 3, UAE 6 vs Uae 2, United Kingdom 2
     * vs UK 1). Unknown countries pass through title-cased, unchanged —
     * this maps variants, it does not validate against a closed list.
     * Existing rows are NOT rewritten here; the backfill is a separate,
     * backup-gated step (E-01c).
     */
    private const COUNTRY_CANONICAL = [
        'usa' => 'USA', 'u.s.a.' => 'USA', 'us' => 'USA', 'u.s.' => 'USA',
        'united states' => 'USA', 'united states of america' => 'USA', 'america' => 'USA',
        'uae' => 'UAE', 'u.a.e.' => 'UAE', 'united arab emirates' => 'UAE', 'emirates' => 'UAE',
        'uk' => 'United Kingdom', 'u.k.' => 'United Kingdom', 'united kingdom' => 'United Kingdom',
        'england' => 'United Kingdom', 'great britain' => 'United Kingdom', 'britain' => 'United Kingdom',
        'ksa' => 'Saudi Arabia', 'saudi' => 'Saudi Arabia', 'kingdom of saudi arabia' => 'Saudi Arabia',
        'nz' => 'New Zealand',
        'korea' => 'South Korea',
        'holland' => 'Netherlands',
        // Demonyms (2026-12-14): members type their nationality into the
        // country/citizenship fields ("Pakistani") and the value then
        // never matches the country filter or mints a /country/pakistani
        // page. Map the demonym to the country at save time.
        'pakistani' => 'Pakistan', 'indian' => 'India',
        'bangladeshi' => 'Bangladesh', 'afghan' => 'Afghanistan',
        'iranian' => 'Iran', 'iraqi' => 'Iraq', 'lebanese' => 'Lebanon',
        'syrian' => 'Syria', 'yemeni' => 'Yemen', 'bahraini' => 'Bahrain',
        'kuwaiti' => 'Kuwait', 'qatari' => 'Qatar', 'omani' => 'Oman',
        'emirati' => 'UAE', 'saudi arabian' => 'Saudi Arabia',
        'azerbaijani' => 'Azerbaijan', 'turkish' => 'Turkey',
        'british' => 'United Kingdom', 'american' => 'USA',
        'canadian' => 'Canada', 'australian' => 'Australia',
        'german' => 'Germany', 'french' => 'France', 'dutch' => 'Netherlands',
        'swedish' => 'Sweden', 'norwegian' => 'Norway', 'danish' => 'Denmark',
        'spanish' => 'Spain', 'italian' => 'Italy', 'austrian' => 'Austria',
        'swiss' => 'Switzerland', 'singaporean' => 'Singapore',
        'malaysian' => 'Malaysia', 'indonesian' => 'Indonesia',
        'kenyan' => 'Kenya', 'tanzanian' => 'Tanzania',
        'south african' => 'South Africa', 'new zealander' => 'New Zealand',
        'sri lankan' => 'Sri Lanka', 'nepali' => 'Nepal',
    ];

    /** City aliases members actually type (old names / abbreviations). */
    private const CITY_CANONICAL = [
        'bombay' => 'Mumbai', 'madras' => 'Chennai', 'calcutta' => 'Kolkata',
        'bangalore' => 'Bengaluru', 'nyc' => 'New York',
        'new york city' => 'New York', 'washington dc' => 'Washington',
        'washington d.c.' => 'Washington', 'kuwait' => 'Kuwait City', 'mutan' => 'Multan', 'karchi' => 'Karachi',
    ];

    /** Hobby spellings that mean the same chip in the filter list. */
    private const HOBBY_CANONICAL = [
        'reading books' => 'Reading', 'books' => 'Reading',
        'travelling' => 'Travel', 'traveling' => 'Travel', 'travels' => 'Travel',
        'cooking food' => 'Cooking', 'gym' => 'Fitness', 'workout' => 'Fitness',
        'working out' => 'Fitness', 'football' => 'Football',
        'soccer' => 'Football', 'movies' => 'Films', 'movie' => 'Films',
        'watching movies' => 'Films', 'music listening' => 'Music',
        'listening to music' => 'Music', 'gardening' => 'Gardening',
        'photography' => 'Photography', 'cricket' => 'Cricket',
    ];

    /** Canonicalise a comma-joined citizenship list (demonyms included). */
    public static function canonicalCitizenships(?string $csv): ?string
    {
        if ($csv === null) return null;
        $out = [];
        foreach (explode(',', $csv) as $tok) {
            $v = self::canonicalCountry(trim($tok));
            if ($v !== null && $v !== '' && !in_array($v, $out, true)) $out[] = $v;
        }
        return $out === [] ? null : implode(', ', $out);
    }

    /** Canonicalise a comma-joined hobby list: alias, title-case, dedupe. */
    public static function canonicalHobbies(?string $csv): ?string
    {
        if ($csv === null) return null;
        $out = [];
        foreach (explode(',', $csv) as $tok) {
            $v = trim((string)preg_replace('/\s+/', ' ', $tok));
            if ($v === '') continue;
            $v = self::HOBBY_CANONICAL[mb_strtolower($v, 'UTF-8')]
                ?? mb_convert_case($v, MB_CASE_TITLE, 'UTF-8');
            if (!in_array($v, $out, true)) $out[] = $v;
        }
        return $out === [] ? null : implode(', ', $out);
    }

    /** Map a free-text country to its canonical form (null/'' pass through). */
    public static function canonicalCountry(?string $country): ?string
    {
        if ($country === null) return null;
        $v = trim((string)preg_replace('/\s+/', ' ', $country));
        if ($v === '') return null;
        // Unknown countries title-case ("pakistan" -> "Pakistan") so a
        // citizenship typed lowercase still dedupes/matches the filter.
        return self::COUNTRY_CANONICAL[mb_strtolower($v, 'UTF-8')]
            ?? mb_convert_case($v, MB_CASE_TITLE, 'UTF-8');
    }

    /**
     * Normalize city/country: trim, collapse whitespace, title-case.
     * "hyderabad", "HYDERABAD", "  hyderabad " → "Hyderabad".
     * "Hyderabad, India" in city field → city="Hyderabad", country="India".
     * Country then passes through canonicalCountry(), so "usa", "Usa" and
     * "United States" all store as "USA" (see E-01a note above). City gets
     * case/whitespace normalisation only — correcting misspellings
     * ("Bradfird") by fuzzy matching would silently rewrite real places.
     *
     * @param array<string,mixed> $data reference to the input array
     */
    public static function normalizeLocation(array &$data): void
    {
        foreach (['city', 'country'] as $key) {
            if (!isset($data[$key]) || !is_string($data[$key])) continue;
            $v = trim((string)preg_replace('/\s+/', ' ', $data[$key]));
            if ($key === 'city' && str_contains($v, ',')) {
                $parts = array_map('trim', explode(',', $v, 2));
                $v = $parts[0];
                if (!empty($parts[1]) && empty($data['country'])) {
                    $data['country'] = $parts[1];
                }
            }
            $v = mb_convert_case($v, MB_CASE_TITLE, 'UTF-8');
            if ($key === 'country') {
                $v = self::canonicalCountry($v) ?? '';
            }
            if ($key === 'city') {
                // Phase 5.2c/5.3: alias + known-pool spellcheck in one
                // place ("Karchi" → "Karachi", "Any City" → no city);
                // unknown real places pass through title-cased.
                $v = self::canonicalCity($v) ?? '';
            }
            $data[$key] = $v === '' ? null : $v;
        }
    }

    /**
     * Build the location slug for SEO URLs: "New York" → "new-york".
     */
    public static function slugify(string $name): string
    {
        $slug = strtolower((string)preg_replace('/[^a-z0-9]+/i', '-', $name));
        return trim($slug, '-');
    }

    /**
     * Validate profile update input. Returns ValidationResult.
     */
    public static function validateUpdate(array $input): ValidationResult
    {
        return validate($input, [
            'displayName'  => 'max:60',
            'age'          => 'int|min:18|max:100',
            'city'         => 'max:120',
            'country'      => 'max:120',
            'profession'   => 'max:120',
            'bio'          => 'max:2000',
            'heightCm'     => 'int|min:100|max:250',
        ]);
    }

    // ─── Phase 5 (2026-12-17): ONE config for age, ONE photo-privacy ───────
    // sentence, name sanity, city spellcheck and income-band canonicals.
    // Every surface (public UI config, browse filters, both apps via
    // /api/config/ui, register + wizard validation) reads THESE values —
    // the 18–60 hard-code in routes/config.php was the drift this kills.
    public const AGE_MIN = 18;
    public const AGE_MAX = 100;

    /** The one photo-privacy sentence. Mirrored byte-for-byte in
     *  src/lib/photoPrivacy.js (web) and both apps' uiConfig defaults;
     *  /api/config/ui also serves it so clients can render it verbatim. */
    public const PHOTO_PRIVACY_SENTENCE = 'Private photos are blurred for everyone — clear only for people you approve or match with.';

    /**
     * Name sanity for register + wizard (Phase 5.2c): reject the obvious
     * placeholder patterns that produced live junk rows ("Xyz",
     * "Imran 555"). Returns an error string, or null when the name is
     * plausible. Deliberately conservative: real names with hyphens,
     * apostrophes and multiple words all pass; digits never do.
     */
    public static function displayNameError(?string $name): ?string
    {
        $v = trim((string)preg_replace('/\s+/', ' ', (string)$name));
        if ($v === '') return 'Please enter your name.';
        if (mb_strlen($v) < 2) return 'Please enter your full name.';
        if (!preg_match('/\p{L}/u', $v)) return 'Please enter your real name.';
        if (preg_match('/\d/u', $v)) return 'Your name cannot contain numbers — please enter your real name.';
        $lower = mb_strtolower($v, 'UTF-8');
        $blocked = ['xyz', 'abc', 'abcd', 'test', 'testing', 'asdf', 'qwerty', 'unknown',
            'anonymous', 'n/a', 'na', 'none', 'null', 'user', 'member', 'name',
            'first name', 'last name', 'your name', 'any', 'any name', 'demo', 'sample'];
        if (in_array($lower, $blocked, true)) return 'Please enter your real name.';
        if (preg_match('/^(.)\1+$/u', str_replace(' ', '', $lower))) return 'Please enter your real name.';
        if (preg_match('/(.)\1{3,}/u', $lower)) return 'Please enter your real name.';
        return null;
    }

    /**
     * City spellcheck against the known pool (Phase 5.2c, lightest form):
     * exact/alias matches pass; "Any City" and friends are not places and
     * return ''; a value within edit distance 2 of exactly one pooled
     * city is corrected to it ("Karchi" → "Karachi"); anything else is
     * accepted as free text, title-cased — a real small town must never
     * be rejected for not being in the pool.
     */
    public static function canonicalCity(?string $city): ?string
    {
        if ($city === null) return null;
        $v = trim((string)preg_replace('/\s+/', ' ', $city));
        if ($v === '') return null;
        $lower = mb_strtolower($v, 'UTF-8');
        if (in_array($lower, ['any city', 'any', 'anywhere', 'unknown', 'n/a', 'none'], true)) return '';
        if (isset(self::CITY_CANONICAL[$lower])) return self::CITY_CANONICAL[$lower];
        $v = mb_convert_case($v, MB_CASE_TITLE, 'UTF-8');
        require_once __DIR__ . '/known_cities.php';
        $pool = knownCityPool();
        foreach ($pool as $known) {
            if (mb_strtolower($known, 'UTF-8') === mb_strtolower($v, 'UTF-8')) return $known;
        }
        // Fuzzy pass: only correct when ONE pooled city is close — two
        // candidates means a guess, and a guess rewrites a real place.
        // Short names are never fuzzied (too many near-neighbours).
        if (mb_strlen($v) < 5) return $v;
        $best = null; $bestDist = 3; $ties = 0;
        foreach ($pool as $known) {
            $d = levenshtein(mb_strtolower($v, 'UTF-8'), mb_strtolower($known, 'UTF-8'));
            if ($d < $bestDist) { $bestDist = $d; $best = $known; $ties = 1; }
            elseif ($d === $bestDist && $d < 3) { $ties++; }
        }
        if ($best !== null && $bestDist <= 2 && $ties === 1 && abs(strlen($best) - strlen($v)) <= 2) return $best;
        return $v;
    }

    /**
     * Income-band canonicalization (Phase 5.3): ONE non-overlapping band
     * set per currency — the exact sets src/lib/onboardingData.js offers
     * (incomeBandsFor). A stored value that is not exactly one of its
     * currency's canonical bands is re-bucketed by its lower bound, so
     * overlapping legacy bands ("$50k – $100k") and case/format variants
     * collapse onto the canonical band. Unparseable values pass through
     * trimmed; 'Prefer not to say' is always preserved.
     */
    public static function canonicalIncomeRange(?string $range, ?string $currency = null): ?string
    {
        if ($range === null) return null;
        $v = trim((string)preg_replace('/\s+/', ' ', $range));
        if ($v === '') return null;
        if (mb_strtolower($v, 'UTF-8') === 'prefer not to say') return 'Prefer not to say';
        $code = strtoupper(trim((string)$currency));
        if ($code === '') {
            // Infer from the symbol the stored label carries.
            $code = match (true) {
                str_contains($v, '£') => 'GBP', str_contains($v, '€') => 'EUR',
                str_contains($v, '₹') => 'INR', str_contains($v, '৳') => 'BDT',
                str_contains($v, '₦') => 'NGN', str_contains($v, 'KD') => 'KWD',
                str_contains($v, 'RM') => 'MYR', str_contains($v, 'KSh') => 'KES',
                str_contains($v, 'TSh') => 'TZS', str_contains($v, 'AED') => 'AED',
                str_contains($v, 'SAR') => 'SAR', str_contains($v, 'QAR') => 'QAR',
                str_contains($v, 'Rs') => 'PKR', str_contains($v, 'R ') => 'ZAR',
                default => 'USD',
            };
        }
        $bands = self::incomeBandSet($code);
        if ($bands === null) return $v;
        foreach ($bands as $b) {
            if (mb_strtolower($b, 'UTF-8') === mb_strtolower($v, 'UTF-8')) return $b;
        }
        // Re-bucket by lower bound, expressed in the band set's own unit.
        $unit = self::incomeUnitScale($code); // [regex-unit => multiplier to set unit]
        if (!preg_match('/([\d.,]+)\s*(crore|lakh|k|m)?/i', str_replace([','], '', $v), $m)) return $v;
        $num = (float)$m[1];
        $u = strtolower((string)($m[2] ?? ''));
        $inUnit = $num * ($unit[$u] ?? $unit['']);
        $thresholds = self::incomeThresholds($code);
        $idx = 0;
        if (!preg_match('/^(under|below|less|<)/i', $v)) {
            foreach ($thresholds as $t) { if ($inUnit >= $t) $idx++; }
        }
        $idx = min($idx, count($bands) - 1);
        return $bands[$idx];
    }

    /** Canonical band labels per currency — mirror of INCOME_BAND_SETS in
     *  src/lib/onboardingData.js (and both apps' onboardingOptions.js). */
    private static function incomeBandSet(string $code): ?array
    {
        $sym = ['USD' => '$', 'GBP' => '£', 'EUR' => '€', 'CAD' => '$', 'AUD' => '$',
            'AED' => 'AED ', 'SAR' => 'SAR ', 'QAR' => 'QAR ', 'KWD' => 'KD ',
            'INR' => '₹', 'PKR' => 'Rs ', 'BDT' => '৳', 'LKR' => 'Rs ',
            'MYR' => 'RM ', 'ZAR' => 'R ', 'KES' => 'KSh ', 'TZS' => 'TSh ', 'NGN' => '₦'][$code] ?? null;
        if ($sym === null) return null;
        $s = $sym;
        return match ($code) {
            'AED', 'SAR', 'QAR' => ["Under {$s}150k", "{$s}150k – {$s}275k", "{$s}275k – {$s}450k", "{$s}450k – {$s}750k", "{$s}750k+"],
            'KWD' => ["Under {$s}15k", "{$s}15k – {$s}25k", "{$s}25k – {$s}40k", "{$s}40k – {$s}65k", "{$s}65k+"],
            'INR' => ["Under {$s}5 lakh", "{$s}5–10 lakh", "{$s}10–20 lakh", "{$s}20–35 lakh", "{$s}35 lakh+"],
            'PKR' => ["Under {$s}15 lakh", "{$s}15–30 lakh", "{$s}30–60 lakh", "{$s}60 lakh – 1 crore", "{$s}1 crore+"],
            'BDT' => ["Under {$s}6 lakh", "{$s}6–12 lakh", "{$s}12–24 lakh", "{$s}24–40 lakh", "{$s}40 lakh+"],
            'LKR' => ["Under {$s}3m", "{$s}3–6m", "{$s}6–10m", "{$s}10–18m", "{$s}18m+"],
            'MYR' => ["Under {$s}50k", "{$s}50–90k", "{$s}90–150k", "{$s}150–250k", "{$s}250k+"],
            'ZAR' => ["Under {$s}300k", "{$s}300–550k", "{$s}550–900k", "{$s}900k – 1.5m", "{$s}1.5m+"],
            'KES' => ["Under {$s}500k", "{$s}500–900k", "{$s}900k – 1.5m", "{$s}1.5–2.5m", "{$s}2.5m+"],
            'TZS' => ["Under {$s}10m", "{$s}10–20m", "{$s}20–35m", "{$s}35–60m", "{$s}60m+"],
            'NGN' => ["Under {$s}3m", "{$s}3–6m", "{$s}6–10m", "{$s}10–18m", "{$s}18m+"],
            default => ["Under {$s}40k", "{$s}40k – {$s}75k", "{$s}75k – {$s}120k", "{$s}120k – {$s}200k", "{$s}200k+"],
        };
    }

    /** Band lower-bound thresholds, in each set's own unit (k / lakh / m). */
    private static function incomeThresholds(string $code): array
    {
        return match ($code) {
            'AED', 'SAR', 'QAR' => [150, 275, 450, 750],
            'KWD' => [15, 25, 40, 65],
            'INR' => [5, 10, 20, 35],
            'PKR' => [15, 30, 60, 100],
            'BDT' => [6, 12, 24, 40],
            'LKR' => [3, 6, 10, 18],
            'MYR' => [50, 90, 150, 250],
            'ZAR' => [300, 550, 900, 1500],
            'KES' => [500, 900, 1500, 2500],
            'TZS' => [10, 20, 35, 60],
            'NGN' => [3, 6, 10, 18],
            default => [40, 75, 120, 200],
        };
    }

    /** Multipliers converting a parsed number+unit into the set's unit. */
    private static function incomeUnitScale(string $code): array
    {
        return match ($code) {
            // Sets counted in lakh: 1 crore = 100 lakh, 1m ≈ 10 lakh is NOT
            // assumed — plain numbers are already in lakh for these sets.
            'INR', 'BDT' => ['' => 1, 'lakh' => 1, 'crore' => 100, 'k' => 0.01, 'm' => 10],
            'PKR' => ['' => 1, 'lakh' => 1, 'crore' => 100, 'k' => 0.01, 'm' => 10],
            // Sets counted in m (millions).
            'LKR', 'TZS', 'NGN' => ['' => 1, 'm' => 1, 'k' => 0.001, 'lakh' => 0.1, 'crore' => 10],
            // Sets counted in k (thousands).
            default => ['' => 1, 'k' => 1, 'm' => 1000, 'lakh' => 100, 'crore' => 10000],
        };
    }

    // canView() was removed 2026-11-24 (Phase 4): it had no caller anywhere
    // in the codebase and its rule ("members" profiles require sign-in)
    // contradicted the live behaviour, where visibleProfile() in lib/db.php
    // is the single source of truth — profiles are browsable by visitors
    // and only `private` hides one (owner decision, 2026-11-24). Keeping a
    // second, contradictory privacy rule in the tree invited a future
    // caller to enforce the wrong one.

    /**
     * Determine photo access tier for a viewer.
     * Returns: 'open' | 'locked' | 'hidden'
     */
    public static function photoAccess(array $profileRow, ?array $viewer): string
    {
        $isOwner = $viewer !== null && (string)$viewer['uid'] === (string)$profileRow['user_id'];
        if ($isOwner) return 'open';
        $tier = (string)($profileRow['photos_visibility'] ?? 'members');
        // Private tier (2026-12-15): blurred for everyone, clear only on
        // approval or a match — 'locked', not 'hidden'. The serve-time
        // gate (photoAccessDecision) decides the clear photo per viewer.
        if ($tier === 'private') return 'locked';
        if ($tier === 'public') return 'open';
        // members/request/match — locked for anonymous, open for signed-in
        // (the photo endpoint enforces mutual-interest for match tier).
        return $viewer === null ? 'locked' : 'open';
    }
}
