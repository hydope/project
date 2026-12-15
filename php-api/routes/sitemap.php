<?php
// Dynamic XML sitemap — every public page and blog post gets a crawlable
// URL so Google can index the whole site. (Community posts and individual
// profiles are deliberately excluded — see the notes at their sections.)
//
// GET /api/sitemap.xml
declare(strict_types=1);

function sitemapXml(): void
{
    $base = 'https://shiarishta.com';
    $urls = [];

    // File cache (2026-11-10, speed fix): generating this XML costs 6+ DB
    // queries and ~0.3-0.5s on shared hosting, and it was regenerated on
    // EVERY request. Cache the rendered XML for 1 hour; Google reads the
    // sitemap about once a day, so a 1h staleness window is invisible to
    // crawlers while every hit after the first is a static file read.
    $cacheFile = __DIR__ . '/../storage/sitemap-cache.xml';
    $cacheTtl = 3600;
    if (is_file($cacheFile) && filemtime($cacheFile) > time() - $cacheTtl) {
        $cached = @file_get_contents($cacheFile);
        if ($cached !== false && $cached !== '') {
            header('Content-Type: application/xml; charset=UTF-8');
            header('Cache-Control: public, max-age=3600');
            header('X-Sitemap-Cache: HIT');
            echo $cached;
            exit;
        }
    }

    // lastmod for template-driven pages: OMITTED, deliberately (audit
    // C-SEO, 2026-11-24). History: these pages first stamped date('Y-m-d')
    // (every page "changed today", daily — Google learns to ignore a
    // lastmod that cries wolf), then a hardcoded $templateLastmod of
    // 2026-10-24 that nobody bumped when templates changed, so 300+ URLs
    // carried one stale bulk date. There is no truthful per-URL date
    // available at runtime for these pages: their source data files
    // (src/data/*.js) are not part of the deploy, and the on-disk mtimes
    // of the prerendered HTML are reset by the every-file FTPS mirror on
    // every deploy — filemtime() would stamp "last deploy" on every URL,
    // the same false signal in a new costume. An omitted lastmod is fully
    // valid and honest; Google then relies on crawl scheduling. Pages
    // with real DB timestamps (blog posts, city/country below) keep them.
    $templateLastmod = null;

    // Static public pages.
    $static = [
        '/', '/about', '/safety', '/guardians', '/blog', '/community',
        '/profiles', '/matchmaker', '/biodata-maker',
        '/locations', '/agents', '/support', '/profile-guide',
        '/shia-matrimony-usa', '/shia-brides', '/shia-grooms', '/syed-rishta',
        '/shia-matrimony-chicago', '/shia-matrimony-houston',
        '/shia-matrimony-new-york', '/shia-matrimony-london',
        '/shia-matrimonial', '/shia-marriage', '/shia-nikah',
        '/shia-nikah-guide', '/shia-rishtay', '/shia-rishta-online',
        '/nikah-checklist', '/duas-for-marriage', '/shia-matrimony-toronto',
        '/shia-matrimony-dearborn', '/shia-matrimony-dallas',
        '/shia-matrimony-los-angeles', '/shia-matrimony-bay-area',
        '/shia-matrimony-atlanta', '/shia-matrimony-seattle',
        '/shia-rishta-chicago', '/shia-rishta-houston', '/shia-rishta-new-york',
        '/shia-rishta-london', '/shia-rishta-toronto', '/shia-rishta-dearborn',
        '/shia-rishta-dallas', '/shia-rishta-los-angeles', '/shia-rishta-bay-area',
        '/shia-rishta-atlanta', '/shia-rishta-seattle',
        '/shiamatch-alternative',
        '/terms', '/privacy', '/contact', '/how-it-works',
    ];
    // NOTE: '/faq' intentionally omitted — no /faq route exists (would 404).
    // Every static page here is a prerendered directory on disk, so the
    // server 301s the slash-less URL to the trailing-slash one and only the
    // slash URL returns 200. Sitemap entries must be the final, canonical
    // URLs — the 2026-10-20 audit found 494 of 619 entries redirecting.
    foreach ($static as $p) {
        $urls[] = ['loc' => $base . $p . ($p === '/' ? '' : '/'), 'lastmod' => $templateLastmod, 'priority' => $p === '/' ? '1.0' : '0.7'];
    }
    // ('lastmod' => null above = omit the element; see the note at the
    // $templateLastmod definition.)

    // Programmatic tag landing pages: 11 tag phrases × every profile
    // city/country. Mirrors src/data/tagLandingPages.js — keep in sync.
    // 'nanjing' was removed 2026-11-10: no member is from Nanjing, so its
    // 12 tag pages were thin pages with no members behind them.
    $tagPlaces = [
        'karachi', 'lahore', 'sargodha', 'mumbai', 'chennai', 'bangalore',
        'dubai', 'abu-dhabi', 'toronto', 'london', 'chicago', 'houston',
        'washington-dc', 'silver-spring', 'sydney',
        'pakistan', 'india', 'uae', 'canada', 'usa', 'united-kingdom', 'australia',
    ];
    $tagPatterns = [
        fn($s) => "shia-rishta-$s",
        fn($s) => "shia-rishtay-$s",
        fn($s) => "shia-nikah-$s",
        fn($s) => "shia-marriage-$s",
        fn($s) => "shia-matrimony-$s",
        fn($s) => "$s-shia-brides",
        fn($s) => "$s-shia-grooms",
        fn($s) => "shia-shaadi-$s",
        fn($s) => "find-shia-rishta-$s",
        fn($s) => "$s-shia-matrimonial",
        fn($s) => "shia-nikah-match-$s",
        fn($s) => "shia-match-$s",
    ];
    // Slugs already covered by hand-written pages (don't duplicate).
    $tagSkip = [
        'shia-rishta-toronto', 'shia-matrimony-toronto',
        'shia-rishta-london', 'shia-matrimony-london',
        'shia-rishta-chicago', 'shia-matrimony-chicago',
        'shia-rishta-houston', 'shia-matrimony-houston',
        'shia-matrimony-usa',
    ];
    $staticPaths = array_flip($static);
    foreach ($tagPlaces as $place) {
        foreach ($tagPatterns as $fn) {
            $slug = $fn($place);
            if (in_array($slug, $tagSkip, true)) continue;
            if (isset($staticPaths['/' . $slug])) continue;
            $urls[] = ['loc' => $base . '/' . $slug . '/', 'lastmod' => $templateLastmod, 'priority' => '0.7'];
        }
    }

    $pdo = db();

    // Published blog posts. Cover images go into the sitemap as Google
    // image extensions so post images become indexable. image_url is
    // TEXT and may hold admin-uploaded data: URLs — only real http(s)
    // URLs are emitted.
    try {
        $hasImg = (bool)$pdo->query("SHOW COLUMNS FROM blog_posts LIKE 'image_url'")->fetch();
        $imgSel = $hasImg ? ', image_url' : '';
        $stmt = $pdo->query("SELECT slug, COALESCE(published_at, updated_at, created_at) AS lm{$imgSel} FROM blog_posts WHERE status = 'published' AND (scheduled_for IS NULL OR scheduled_for <= UTC_TIMESTAMP()) ORDER BY published_at DESC LIMIT 2000");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $entry = [
                'loc' => $base . '/blog/' . rawurlencode((string)$row['slug']),
                'lastmod' => substr((string)$row['lm'], 0, 10),
                'priority' => '0.8',
            ];
            $img = $hasImg ? trim((string)($row['image_url'] ?? '')) : '';
            if (str_starts_with($img, 'data:') || $img === '') {
                $img = '';
            } elseif (!preg_match('#^https?://#i', $img)) {
                $img = $base . '/' . ltrim($img, '/');
            }
            if ($img !== '') {
                $entry['images'] = [$img];
            }
            $urls[] = $entry;
        }
    } catch (Throwable $e) { /* table missing — skip */ }

    // Community posts are deliberately NOT in the sitemap (2026-11-19,
    // indexing audit). Unlike blog posts (routes/blog-ssr.php), a community
    // post URL has no server-side render: the Apache fallback serves it the
    // PRERENDERED HOMEPAGE document — homepage title, homepage canonical —
    // with HTTP 200. Listing 77 such URLs told Google they were important
    // pages while their own HTML declared the homepage as canonical, the
    // same conflicting-signal pattern as the G1 profile URLs below. The
    // /community index above stays listed and links to every room and post
    // for human visitors; if community posts ever get an SSR route like
    // blog-ssr.php, they can be re-added here.

    // Individual member profiles are deliberately NOT in the sitemap
    // (2026-11-15, G1). A /profiles/<user-id> URL used to serve the
    // homepage shell with HTTP 200, so 209 sitemap'd profile URLs were
    // judged soft 404s and burned crawl budget. Since 2026-11-19 the
    // profile SSR (routes/profile-ssr.php) serves real content for
    // genuinely public profiles and a true 404 for the rest — but the
    // URLs STAY out of the sitemap: membership is volatile, and a
    // deleted or privatised profile would turn its sitemap entry into a
    // fresh 404. Discovery runs through the browse page (/profiles)
    // above, whose grid links to every public profile. Profiles remain
    // fully browsable in the app; nothing about member privacy changes.
    $noTest = 'user_id NOT IN (SELECT id FROM users WHERE is_test = 1)';
    $unfinished = "(TRIM(COALESCE(city, '')) = '' AND TRIM(COALESCE(country, '')) = '' AND TRIM(COALESCE(bio, '')) = '' AND TRIM(COALESCE(about_family, '')) = '')";

    // City + country pages — the CURATED list from src/data/locationSeo.js.
    // Keep in sync with CITIES/COUNTRIES there. Curated pages are emitted
    // ONLY when at least one qualifying profile is from that place (the
    // live sets below); a curated city/country with zero members is a thin
    // page that wastes crawl budget (2026-11-10, external-audit fixes).
    $curatedCities = [
        'karachi', 'lahore', 'sargodha', 'islamabad', 'rawalpindi', 'dubai', 'london', 'toronto',
        'chicago', 'houston', 'new-york', 'silver-spring', 'detroit', 'tehran', 'qom', 'mashhad',
        'isfahan', 'shiraz', 'tabriz', 'karaj', 'yazd', 'ahvaz', 'kerman', 'najaf',
        'karbala', 'baghdad', 'basra', 'kufa', 'hillah', 'kirkuk', 'multan', 'faisalabad',
        'hyderabad-pakistan', 'quetta', 'peshawar', 'gilgit', 'skardu', 'sialkot', 'gujranwala', 'jhang',
        'parachinar', 'lucknow', 'hyderabad-india', 'mumbai', 'delhi', 'srinagar', 'kargil', 'chennai',
        'bangalore', 'kolkata', 'patna', 'amroha', 'bhopal', 'manama', 'sitra', 'muharraq',
        'beirut', 'baalbek', 'tyre', 'nabatiyeh', 'baku', 'ganja', 'sanaa', 'saada',
        'qatif', 'al-ahsa', 'dammam', 'medina', 'kuwait-city', 'salmiya', 'abu-dhabi', 'sharjah',
        'doha', 'muscat', 'damascus', 'aleppo', 'istanbul', 'ankara', 'izmir', 'kabul',
        'herat', 'mazar-i-sharif', 'washington', 'boston', 'san-francisco', 'miami', 'philadelphia', 'minneapolis',
        'denver', 'phoenix', 'san-diego', 'sacramento', 'portland', 'austin', 'san-antonio', 'baltimore',
        'columbus', 'birmingham', 'manchester', 'bradford', 'leicester', 'glasgow', 'leeds', 'luton',
        'sheffield', 'coventry', 'vancouver', 'montreal', 'ottawa', 'calgary', 'edmonton', 'mississauga',
        'hamilton', 'sydney', 'melbourne', 'perth', 'brisbane', 'adelaide', 'berlin', 'hamburg',
        'munich', 'frankfurt', 'cologne', 'paris', 'lyon', 'marseille', 'stockholm', 'malmo', 'gothenburg',
        'amsterdam', 'the-hague', 'vienna', 'zurich', 'oslo', 'copenhagen', 'madrid', 'rome',
        'dar-es-salaam', 'nairobi', 'johannesburg', 'auckland', 'singapore', 'kuala-lumpur', 'jakarta',
    ];
    // Live places, computed FIRST: distinct cities/countries with at least
    // one qualifying profile — the same browse-list conditions as the
    // profile URLs above (non-blocked, non-test, non-private, finished).
    // Slugs use the shared slugifyLocation() (lib/db.php), the frontend's
    // slugify exactly, so the slug here, the card link, and the page's own
    // API query all agree. lastmod is the newest qualifying profile in
    // that place, so Google sees real change.
    $liveCitySlugs = [];
    $liveCountrySlugs = [];
    // Non-place strings that leak in from raw member-entered locations
    // (2026-11-15, G4): a city literally named "Kapk", a country of "Other",
    // and "D.i.khan" are data noise, not places with pages — publishing them
    // as locations feeds garbage entities to crawlers and AI engines.
    $nonPlaceSlugs = ['kapk', 'other', 'd-i-khan'];
    // Country slug canonicalisation (2026-11-15, G4): members enter both
    // "UK" and "United Kingdom"; /country/uk/ 301s to /country/united-kingdom/
    // in .htaccess, so the sitemap must emit only the canonical slug, merged.
    $countrySlugAliases = ['uk' => 'united-kingdom'];
    try {
        $stmt = $pdo->query("SELECT city, MAX(updated_at) AS lm FROM profiles WHERE is_blocked = 0 AND {$noTest} AND visibility <> 'private' AND NOT {$unfinished} AND TRIM(COALESCE(city, '')) <> '' GROUP BY city");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = slugifyLocation(trim((string)$row['city']));
            if ($slug === '' || in_array($slug, $nonPlaceSlugs, true)) continue;
            $lm = substr((string)($row['lm'] ?? $templateLastmod), 0, 10);
            if (!isset($liveCitySlugs[$slug]) || $lm > $liveCitySlugs[$slug]) {
                $liveCitySlugs[$slug] = $lm;
            }
        }
    } catch (Throwable $e) { /* skip */ }
    try {
        $stmt = $pdo->query("SELECT country, MAX(updated_at) AS lm FROM profiles WHERE is_blocked = 0 AND {$noTest} AND visibility <> 'private' AND NOT {$unfinished} AND TRIM(COALESCE(country, '')) <> '' GROUP BY country");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $slug = slugifyLocation(trim((string)$row['country']));
            if ($slug === '' || in_array($slug, $nonPlaceSlugs, true)) continue;
            $slug = $countrySlugAliases[$slug] ?? $slug;
            $lm = substr((string)($row['lm'] ?? $templateLastmod), 0, 10);
            if (!isset($liveCountrySlugs[$slug]) || $lm > $liveCountrySlugs[$slug]) {
                $liveCountrySlugs[$slug] = $lm;
            }
        }
    } catch (Throwable $e) { /* skip */ }

    // Curated pages are emitted ONLY when they have members. Dynamic slugs
    // (Bhawalpur, D.i.khan) come from the live sets; curated slugs are
    // already emitted above, deduped by slug.
    foreach ($curatedCities as $slug) {
        if (!isset($liveCitySlugs[$slug])) continue;
        $urls[] = [
            'loc' => $base . '/city/' . rawurlencode($slug) . '/',
            'lastmod' => $liveCitySlugs[$slug],
            'priority' => '0.7',
        ];
    }
    $curatedCountries = [
        'pakistan', 'iran', 'uae', 'united-kingdom', 'usa', 'canada', 'iraq', 'india',
        'bahrain', 'lebanon', 'azerbaijan', 'yemen', 'saudi-arabia', 'kuwait', 'qatar', 'oman',
        'syria', 'turkey', 'afghanistan', 'australia', 'germany', 'france', 'sweden', 'netherlands',
        'austria', 'switzerland', 'norway', 'denmark', 'spain', 'italy', 'tanzania', 'kenya',
        'south-africa', 'new-zealand', 'singapore', 'malaysia', 'indonesia',
    ];
    foreach ($curatedCountries as $slug) {
        if (!isset($liveCountrySlugs[$slug])) continue;
        $urls[] = [
            'loc' => $base . '/country/' . rawurlencode($slug) . '/',
            'lastmod' => $liveCountrySlugs[$slug],
            'priority' => '0.7',
        ];
    }
    $seenCitySlugs = array_flip($curatedCities);
    $seenCountrySlugs = array_flip($curatedCountries);
    foreach ($liveCitySlugs as $slug => $lm) {
        if (isset($seenCitySlugs[$slug])) continue;
        $seenCitySlugs[$slug] = 1;
        $urls[] = [
            'loc' => $base . '/city/' . rawurlencode($slug) . '/',
            'lastmod' => $lm,
            'priority' => '0.7',
        ];
    }
    foreach ($liveCountrySlugs as $slug => $lm) {
        if (isset($seenCountrySlugs[$slug])) continue;
        $seenCountrySlugs[$slug] = 1;
        $urls[] = [
            'loc' => $base . '/country/' . rawurlencode($slug) . '/',
            'lastmod' => $lm,
            'priority' => '0.7',
        ];
    }

    // Alignment guard (2026-12-07): never list a city/country page whose
    // served document says noindex. The prerender bakes robots from a
    // build-time roster snapshot while this sitemap reads the live DB,
    // so a freshly seeded city could be listed here while its page told
    // Google not to index it. The prerendered file sits next to this API
    // on the same host (../../city/<slug>/index.html); when it cannot be
    // read, the URL is kept — absence of proof is not proof of noindex.
    $urls = array_values(array_filter($urls, static function (array $u): bool {
        if (!preg_match('#/(city|country)/([^/]+)/?$#', (string)$u['loc'], $m)) return true;
        $file = __DIR__ . '/../../' . $m[1] . '/' . rawurldecode($m[2]) . '/index.html';
        $head = @file_get_contents($file, false, null, 0, 8192);
        if ($head === false) return true;
        if (!preg_match('/<meta[^>]+name="robots"[^>]*>/i', $head, $mm)) return true;
        return strpos($mm[0], 'noindex') === false;
    }));

    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"'
        . ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">' . "\n";
    foreach ($urls as $u) {
        $xml .= '  <url><loc>' . htmlspecialchars($u['loc'], ENT_XML1) . '</loc>'
            . (!empty($u['lastmod']) ? '<lastmod>' . htmlspecialchars((string)$u['lastmod'], ENT_XML1) . '</lastmod>' : '')
            . '<priority>' . $u['priority'] . '</priority>';
        foreach ($u['images'] ?? [] as $img) {
            $xml .= '<image:image><image:loc>' . htmlspecialchars($img, ENT_XML1) . '</image:loc></image:image>';
        }
        $xml .= '</url>' . "\n";
    }
    $xml .= '</urlset>';

    // Store the rendered XML for the next hour (see the cache read at the
    // top of this function). Atomic-ish: write to a temp file, then rename.
    $cacheDir = dirname($cacheFile);
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $tmp = $cacheFile . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $xml) !== false) {
        @rename($tmp, $cacheFile);
    }

    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
    header('X-Sitemap-Cache: MISS');
    echo $xml;
    exit;
}
