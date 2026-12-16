<?php
// Server-side render for DB-published blog posts.
//
// GET /api/blog-ssr/:slug — returns a complete HTML document for a published
// blog post: the SPA shell (index.html) with the article's title, meta tags,
// canonical, Article JSON-LD and the full article body injected server-side.
//
// ── Why this exists ─────────────────────────────────────────────────────────
// /blog/:slug is a client-rendered route: the article body only appears after
// JavaScript fetches /api/ai/posts/:slug. Google's renderer intermittently
// snapshots the page before that fetch resolves (or the fetch fails for the
// crawler), sees the 404 view, and flags the URL as a soft 404 — even though
// the post exists and the API answers 200. Serving the article HTML in the
// first response removes the crawler's dependence on JavaScript entirely.
//
// Unknown slugs get a real HTTP 404 (the SPA shell still renders the pretty
// 404 page). Serving 200 for a missing post is a soft-404: crawlers flag it
// and it pollutes indexing. A genuine 404 tells Google to drop the URL.
//
// The SPA stays interactive: the post payload is embedded as
// window.__SSR_POST__ so BlogPost.jsx skips its fetch (see BlogPost.jsx).
declare(strict_types=1);

// The 8 static articles live in the JS bundle (src/data/articles.js), not the
// DB. They must keep serving the SPA shell with HTTP 200 — keep this list in
// sync with src/data/articles.js if a static article is ever added/renamed.
// (Declared after declare(strict_types=1): strict_types must be the first
// statement in the file.)
const BLOG_STATIC_SLUGS = [
    'the-art-of-intentional-matchmaking',
    'family-involvement-in-your-search',
    'a-profile-that-reflects-your-values',
    'privacy-and-safety-online',
    'wali-in-modern-matchmaking',
    'red-flags-and-green-flags',
    'cultural-compatibility',
    'preparing-for-first-meeting',
];

function blogSsrFetchPost(string $slug): ?array
{
    $hasImageUrl = false;
    try {
        $hasImageUrl = (bool)db()->query("SHOW COLUMNS FROM blog_posts LIKE 'image_url'")->fetch();
    } catch (Throwable $e) { /* assume missing */ }
    $imgCol = $hasImageUrl ? 'image_url, ' : '';
    $st = db()->prepare(
        "SELECT id, slug, title, excerpt, {$imgCol}category, read_time, body, published_at
           FROM blog_posts
          WHERE slug = ? AND status = 'published'
            AND (scheduled_for IS NULL OR scheduled_for <= UTC_TIMESTAMP())
          LIMIT 1"
    );
    $st->execute([$slug]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    $decoded = json_decode((string)$row['body'], true);
    $row['body'] = is_array($decoded) ? $decoded : [];
    return $row;
}

/** Escape a plain-text fragment of post body. */
function blogSsrEsc(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Render body text with markdown-style inline links as HTML.
 *
 * Authors write [link text](https://example.com); only http/https URLs
 * become anchors and every other byte stays escaped plain text, exactly
 * as before this existed. Mirrors src/lib/inlineLinks.jsx so the served
 * HTML and the SPA render the same post the same way. */
function blogSsrInlineLinks(string $text): string
{
    if (!str_contains($text, '[')) {
        return blogSsrEsc($text);
    }
    $parts = preg_split(
        '/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/',
        $text,
        -1,
        PREG_SPLIT_DELIM_CAPTURE
    );
    if ($parts === false || count($parts) === 1) {
        return blogSsrEsc($text);
    }
    $out = '';
    // With two capture groups the split yields [text, linkText, url, text, …].
    for ($i = 0; $i < count($parts); $i += 3) {
        $out .= blogSsrEsc($parts[$i]);
        if (isset($parts[$i + 1], $parts[$i + 2])) {
            $out .= '<a href="' . blogSsrEsc($parts[$i + 2]) . '">' . blogSsrEsc($parts[$i + 1]) . '</a>';
        }
    }
    return $out;
}

/** Render [{t:'p'|'h2'|'ul'|'ol'|'quote', x:'...'}] body blocks as HTML. List
 * items arrive newline-separated in x (see aiNormalizeBlock).
 *
 * $asideHtml (the D-04 "Continue reading" block) is spliced INTO the
 * article flow — after the 3rd block, or at the end when the post has
 * 3 or fewer — never appended outside the article. BlogPost.jsx applies
 * the identical position rule so the served HTML and the app agree. */
function blogSsrBodyHtml(array $body, string $asideHtml = ''): string
{
    $chunks = [];
    foreach ($body as $b) {
        if (!is_array($b)) {
            continue;
        }
        $text = htmlspecialchars((string)($b['x'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        switch ($b['t'] ?? 'p') {
            case 'h2':
                $chunks[] = "<h2>{$text}</h2>";
                break;
            case 'ul':
            case 'ol': {
                $tag = ($b['t'] ?? 'ul') === 'ol' ? 'ol' : 'ul';
                $items = array_values(array_filter(
                    array_map('trim', preg_split('/\r\n|\r|\n/', (string)($b['x'] ?? '')) ?: []),
                    static fn($l) => $l !== ''
                ));
                $chunks[] = "<{$tag}>" . implode('', array_map(
                    static fn($i) => '<li>' . blogSsrInlineLinks($i) . '</li>',
                    $items
                )) . "</{$tag}>";
                break;
            }
            case 'quote':
                $chunks[] = '<blockquote>' . blogSsrInlineLinks((string)($b['x'] ?? '')) . '</blockquote>';
                break;
            default:
                $chunks[] = '<p>' . blogSsrInlineLinks((string)($b['x'] ?? '')) . '</p>';
        }
    }
    if ($asideHtml !== '') {
        array_splice($chunks, count($chunks) > 3 ? 3 : count($chunks), 0, [$asideHtml]);
    }
    return implode('', $chunks);
}

/** Related posts for the in-article links (2026-11-24 audit, D-04).
 * Same category first, then the latest others — published only, so every
 * link target is a live post (DB-is-truth). Returns [] on any failure:
 * a missing links block must never break the article. */
function blogSsrRelatedPosts(string $slug, string $category, int $limit = 2): array
{
    try {
        $rows = [];
        if ($category !== '') {
            $st = db()->prepare(
                "SELECT slug, title FROM blog_posts
                  WHERE status = 'published'
                    AND (scheduled_for IS NULL OR scheduled_for <= UTC_TIMESTAMP())
                    AND slug <> ? AND category = ?
                  ORDER BY published_at DESC
                  LIMIT " . (int)$limit
            );
            $st->execute([$slug, $category]);
            $rows = $st->fetchAll();
        }
        if (count($rows) < $limit) {
            $have = array_map(static fn($r) => (string)$r['slug'], $rows);
            $have[] = $slug;
            $in = implode(',', array_fill(0, count($have), '?'));
            $st = db()->prepare(
                "SELECT slug, title FROM blog_posts
                  WHERE status = 'published'
                    AND (scheduled_for IS NULL OR scheduled_for <= UTC_TIMESTAMP())
                    AND slug NOT IN ({$in})
                  ORDER BY published_at DESC
                  LIMIT " . (int)($limit - count($rows))
            );
            $st->execute($have);
            $rows = array_merge($rows, $st->fetchAll());
        }
        return array_map(
            static fn($r) => ['slug' => (string)$r['slug'], 'title' => (string)$r['title']],
            $rows
        );
    } catch (Throwable $e) {
        return [];
    }
}

/** Place candidates for the in-article place link: every city/country
 * route that exists as a prerendered directory on this host. Derived
 * from the filesystem the web server actually serves (local checkouts
 * keep the same pages under dist/), cached for a day in storage/ — a
 * place is only ever linked when its page exists. */
function blogSsrPlaceCandidates(): array
{
    $cacheFile = __DIR__ . '/../storage/blog-place-links.json';
    if (is_file($cacheFile) && filemtime($cacheFile) > time() - 86400) {
        $cached = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $root = dirname(__DIR__, 2);
    $acronyms = ['dc' => 'DC', 'usa' => 'USA', 'uk' => 'UK', 'uae' => 'UAE'];
    $byHref = [];
    foreach (['city', 'country'] as $kind) {
        foreach ([$root . '/' . $kind, $root . '/dist/' . $kind] as $base) {
            if (!is_dir($base)) {
                continue;
            }
            foreach (scandir($base) ?: [] as $slug) {
                if ($slug === '.' || $slug === '..' || !is_file($base . '/' . $slug . '/index.html')) {
                    continue;
                }
                $words = array_map(
                    static fn($w) => $acronyms[$w] ?? ucfirst($w),
                    explode('-', $slug)
                );
                $href = '/' . $kind . '/' . $slug . '/';
                $byHref[$href] = ['href' => $href, 'name' => implode(' ', $words)];
            }
        }
    }
    $out = array_values($byHref);
    // Longest names first, so "Washington DC" wins over "Washington".
    usort($out, static fn($a, $b) => strlen($b['name']) <=> strlen($a['name']));
    $cacheDir = dirname($cacheFile);
    if (is_dir($cacheDir)) {
        @file_put_contents($cacheFile, json_encode($out));
    }
    return $out;
}

/** The one place link for a post, or null when the post's own title/body
 * never mentions a place that has a page. Word-boundary, case-insensitive
 * match against the post's own text — no place is invented. */
function blogSsrPlaceLink(string $title, array $body): ?array
{
    $text = $title;
    foreach ($body as $b) {
        if (is_array($b)) {
            $text .= ' ' . (string)($b['x'] ?? '');
        }
    }
    foreach (blogSsrPlaceCandidates() as $c) {
        if (strlen($c['name']) < 4) {
            continue;
        }
        if (preg_match('/\b' . preg_quote($c['name'], '/') . '\b/i', $text)) {
            $needsThe = in_array($c['name'], ['USA', 'UK', 'UAE', 'United States', 'United Kingdom', 'Netherlands'], true)
                || str_starts_with($c['name'], 'United ');
            return [
                'href' => $c['href'],
                'label' => 'Shia matrimony in ' . ($needsThe ? 'the ' : '') . $c['name'],
            ];
        }
    }
    return null;
}

/** The in-article "Continue reading" block (D-04): up to 2 related posts
 * plus the place link when the post mentions a place with a page. */
function blogSsrInlineLinksAside(array $related, ?array $place): string
{
    if ($related === [] && $place === null) {
        return '';
    }
    $items = '';
    foreach ($related as $r) {
        $items .= '<li><a href="/blog/' . blogSsrEsc($r['slug']) . '">' . blogSsrEsc($r['title']) . '</a></li>';
    }
    if ($place !== null) {
        $items .= '<li><a href="' . blogSsrEsc($place['href']) . '">' . blogSsrEsc($place['label']) . '</a></li>';
    }
    return '<aside aria-label="Continue reading"><h2>Continue reading</h2><ul>' . $items . '</ul></aside>';
}

/** Crawlable cross-links between posts (2026-11-19, indexing audit).
 * Posts were discoverable ONLY via the sitemap — the /blog index renders
 * its list client-side and a post's SSR HTML linked nowhere but the
 * register page — and Search Console filed 193 URLs as "Discovered –
 * currently not indexed", the classic sitemap-only signature on a
 * low-authority domain. Every post now links to the latest dozen others,
 * and blogIndexSsr() below puts the full list on /blog itself. Returns
 * '' on any failure: a missing nav must never break the article. */
function blogSsrRelatedNav(string $excludeSlug, int $limit = 12): string
{
    try {
        $st = db()->prepare(
            "SELECT slug, title FROM blog_posts
              WHERE status = 'published'
                AND (scheduled_for IS NULL OR scheduled_for <= UTC_TIMESTAMP())
                AND slug <> ?
              ORDER BY published_at DESC
              LIMIT " . (int)$limit
        );
        $st->execute([$excludeSlug]);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        return '';
    }
    if ($rows === []) {
        return '';
    }
    $esc = static fn($s): string => htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $items = '';
    foreach ($rows as $r) {
        $items .= '<li><a href="/blog/' . $esc($r['slug']) . '">' . $esc($r['title']) . '</a></li>';
    }
    return '<nav aria-label="More guidance"><h2>More guidance</h2><ul>' . $items . '</ul></nav>';
}

/** Server-side render for the /blog index: the prerendered blog shell
 * with a crawlable list of every published post injected (see
 * blogSsrRelatedNav for why). 5-minute file cache, sitemap pattern;
 * any failure serves the plain shell, exactly what /blog served before. */
function blogIndexSsr(): void
{
    $root = dirname(__DIR__, 2);
    $shellPath = $root . '/blog/index.html';
    if (!is_readable($shellPath)) {
        $shellPath = $root . '/index.html';
    }
    $shell = is_readable($shellPath) ? file_get_contents($shellPath) : false;
    if ($shell === false) {
        json(['error' => 'Service unavailable'], 503);
    }

    $cacheFile = __DIR__ . '/../storage/blog-index-ssr-cache.html';
    $html = null;
    if (is_file($cacheFile) && filemtime($cacheFile) > time() - 300) {
        $cached = @file_get_contents($cacheFile);
        if ($cached !== false && $cached !== '') {
            $html = $cached;
        }
    }
    if ($html === null) {
        $html = $shell;
        try {
            $rows = db()->query(
                "SELECT slug, title FROM blog_posts
                  WHERE status = 'published'
                    AND (scheduled_for IS NULL OR scheduled_for <= UTC_TIMESTAMP())
                  ORDER BY published_at DESC
                  LIMIT 500"
            )->fetchAll();
        } catch (Throwable $e) {
            $rows = [];
        }
        if ($rows !== []) {
            $esc = static fn($s): string => htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $items = '';
            foreach ($rows as $r) {
                $items .= '<li><a href="/blog/' . $esc($r['slug']) . '">' . $esc($r['title']) . '</a></li>';
            }
            $section = '<section aria-label="All guidance articles"><h2>All guidance articles</h2><ul>' . $items . '</ul></section>';
            $injected = preg_replace(
                '/<\/div>\s*<\/body>/',
                $section . '</div></body>',
                $shell,
                1
            );
            if (is_string($injected) && $injected !== $shell) {
                $html = $injected;
                $cacheDir = dirname($cacheFile);
                if (!is_dir($cacheDir)) {
                    @mkdir($cacheDir, 0775, true);
                }
                $tmp = $cacheFile . '.' . getmypid() . '.tmp';
                if (@file_put_contents($tmp, $html) !== false) {
                    @rename($tmp, $cacheFile);
                }
            }
        }
    }

    header('Content-Type: text/html; charset=utf-8');
    // Phase 2 (2026-11-24, diagnosis F2): the blog index document is
    // public and identical for every requester (published-post list only;
    // this route never reads a token or cookie), so a shared cache may
    // hold it — 300s, matching the server file cache above — while
    // browsers revalidate on every load. /api/* keeps its own no-store.
    header('Cache-Control: public, max-age=0, s-maxage=300, must-revalidate');
    echo $html;
}

function blogSsr(string $slug): void
{
    // Shell lives two levels above this file on the deployed host:
    // php-api/routes/blog-ssr.php → public_html/api/routes/blog-ssr.php,
    // while dist/index.html → public_html/index.html.
    $shellPath = dirname(__DIR__, 2) . '/index.html';
    $shell = is_readable($shellPath) ? file_get_contents($shellPath) : false;
    if ($shell === false) {
        json(['error' => 'Service unavailable'], 503);
    }

    $post = blogSsrFetchPost($slug);
    if ($post === null && !in_array($slug, BLOG_STATIC_SLUGS, true)) {
        // Unknown slug — genuine 404 so crawlers drop the URL (no soft-404).
        // The SPA shell still renders the styled 404 page client-side.
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo $shell;
        return;
    }
    if ($post === null) {
        // Static article (JS bundle) — serve the SPA shell unchanged.
        header('Content-Type: text/html; charset=utf-8');
        echo $shell;
        return;
    }

    $esc = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $title = (string)($post['title'] ?? '');
    $excerpt = (string)($post['excerpt'] ?? '');
    $category = (string)($post['category'] ?? 'Guidance');
    // Stored read_time is "N min" (aiComputeReadTime), but AI-written rows
    // can carry "N min read" or "N minread" — normalize to "N min" before
    // the byline below appends " read", so it never renders "4 minread
    // read" or "4 min read read". The SPA normalizes the same way.
    $readTime = (string)($post['read_time'] ?? '5 min');
    if (preg_match('/(\d+)\s*min/i', $readTime, $rtm)) {
        $readTime = $rtm[1] . ' min';
    }
    $date = substr((string)($post['published_at'] ?? ''), 0, 10);
    $image = (string)($post['image_url'] ?? '');
    if ($image === '') {
        $image = '/og-cover.jpg';
    }
    $imageAbs = str_starts_with($image, 'http') ? $image : 'https://shiarishta.com' . $image;
    $url = 'https://shiarishta.com/blog/' . $slug;
    $fullTitle = $title . ' — Shia Rishta';
    // Title/meta length fit (2026-11-24 audit, Phase 8 / Track C): SERPs
    // truncate titles around 60 chars and descriptions around 160. The
    // brand suffix is dropped when it alone pushes the title over, and
    // the meta description is cut on a word boundary. The article's own
    // H1 and the JSON-LD keep the full title/excerpt — only the SERP
    // snippets are fitted.
    if (mb_strlen($fullTitle) > 60) {
        $fullTitle = $title;
    }
    $metaDesc = $excerpt;
    if (mb_strlen($metaDesc) > 160) {
        $cut = mb_substr($metaDesc, 0, 157);
        $lastSpace = mb_strrpos($cut, ' ');
        if ($lastSpace !== false && $lastSpace > 100) {
            $cut = mb_substr($cut, 0, $lastSpace);
        }
        $metaDesc = rtrim($cut, " \t,;—-") . '…';
    }

    // ── <head>: title, description, canonical, Open Graph ──
    $html = preg_replace(
        '/<title>.*?<\/title>/s',
        '<title>' . $esc($fullTitle) . '</title>',
        $shell,
        1
    );
    $html = preg_replace(
        '/<meta name="description" content="[^"]*" \/>/',
        '<meta name="description" content="' . $esc($metaDesc) . '" />',
        $html,
        1
    );
    $html = preg_replace(
        '/<link rel="canonical" href="[^"]*" \/>/',
        '<link rel="canonical" href="' . $esc($url) . '" />',
        $html,
        1
    );
    $ogReplacements = [
        '/<meta property="og:type" content="[^"]*" \/>/' =>
            '<meta property="og:type" content="article" />',
        '/<meta property="og:url" content="[^"]*" \/>/' =>
            '<meta property="og:url" content="' . $esc($url) . '" />',
        '/<meta property="og:title" content="[^"]*" \/>/' =>
            '<meta property="og:title" content="' . $esc($fullTitle) . '" />',
        '/<meta property="og:description" content="[^"]*" \/>/' =>
            '<meta property="og:description" content="' . $esc($metaDesc) . '" />',
        '/<meta property="og:image" content="[^"]*" \/>/' =>
            '<meta property="og:image" content="' . $esc($imageAbs) . '" />',
    ];
    foreach ($ogReplacements as $pattern => $replacement) {
        $html = preg_replace($pattern, $replacement, $html, 1);
    }

    // ── Article JSON-LD (mirrors the SPA's BlogPost schema) ──
    $jsonLd = [
        '@context' => 'https://schema.org',
        '@type' => 'Article',
        'headline' => $title,
        'description' => $excerpt,
        'image' => $imageAbs,
        'datePublished' => $date,
        'dateModified' => $date,
        'author' => [
            '@type' => 'Organization',
            'name' => 'Shia Rishta',
            'url' => 'https://shiarishta.com/',
        ],
        'publisher' => [
            '@type' => 'Organization',
            'name' => 'Shia Rishta',
            'logo' => ['@type' => 'ImageObject', 'url' => 'https://shiarishta.com/icon-512.png'],
        ],
        'mainEntityOfPage' => $url,
        'inLanguage' => 'en',
    ];
    $jsonLdTag = '<script type="application/ld+json" id="article-jsonld">' .
        json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) .
        '</script>';
    $html = str_replace('</head>', $jsonLdTag . "\n</head>", $html);

    // ── #root: the article body as real HTML ──
    // D-04: in-article contextual links (related posts + the place link),
    // spliced into the body by blogSsrBodyHtml — the end-of-article nav
    // below stays as the crawlable cross-link list it already was.
    $related = blogSsrRelatedPosts($slug, $category);
    $place = blogSsrPlaceLink($title, $post['body']);
    $articleHtml = '<article>'
        . '<p><span>' . $esc($category) . '</span></p>'
        . '<h1>' . $esc($title) . '</h1>'
        . '<p>' . $esc($readTime) . ' read · ' . $esc($date) . '</p>'
        . '<img src="' . $esc($image) . '" alt="' . $esc($title) . '" />'
        . blogSsrBodyHtml($post['body'], blogSsrInlineLinksAside($related, $place))
        . '<p><a href="/auth/register">Start your journey — it&rsquo;s free</a></p>'
        . '</article>'
        . blogSsrRelatedNav($slug);
    // #root's closing tag is the last </div> before </body> (the boot loader
    // markup ships inside #root and is replaced by React on hydration anyway).
    $html = preg_replace(
        '/<div id="root">.*<\/div>\s*<\/body>/s',
        '<div id="root">' . $articleHtml . '</div></body>',
        $html,
        1
    );

    // ── Post payload for the SPA: BlogPost.jsx picks this up and skips its
    // own fetch, so users see no content flash when React takes over. ──
    $ssrPost = [
        'slug' => $slug,
        'title' => $title,
        'excerpt' => $excerpt,
        'category' => $category,
        'image_url' => $image === '/og-cover.jpg' ? null : $image,
        'read_time' => $readTime,
        'published_at' => (string)($post['published_at'] ?? ''),
        'body' => $post['body'],
        // D-04: BlogPost.jsx renders the same in-article links block from
        // these fields, so hydration keeps what the crawler was served.
        'related' => $related,
        'place' => $place,
    ];
    $dataTag = '<script>window.__SSR_POST__=' .
        json_encode($ssrPost, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) .
        ';</script>';
    $html = str_replace('</body>', $dataTag . "\n</body>", $html);

    header('Content-Type: text/html; charset=utf-8');
    // Phase 2 (2026-11-24, diagnosis F2): a published article document is
    // public and identical for every requester (the __SSR_POST__ payload
    // is the published post itself), so a shared cache may hold it for
    // 300s while browsers revalidate on every load. This header() call
    // replaces the front controller's blanket `Cache-Control: no-store`
    // for this response only; the 404 and static-shell paths above keep
    // the default, and /api/* is untouched.
    header('Cache-Control: public, max-age=0, s-maxage=300, must-revalidate');
    echo $html;
}
