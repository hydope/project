<?php
// AI + content routes.
//
// The NVIDIA credential is read from the environment only. Nothing in this file
// returns it, and the browser never sees it: the client posts a question here and
// receives an answer.

declare(strict_types=1);

function routeAI(string $method, array $segments): void
{
    $action = $segments[0] ?? '';

    // GET /api/ai/status/admin — ADMIN-ONLY full status (Phase 3.10).
    // Must be matched before the public 'status' branch below.
    if ($method === 'GET' && $action === 'status' && ($segments[1] ?? null) === 'admin') {
        requireAdminUser();
        // Never assign the credential to a local that could reach a response
        // body: the boolean is derived from a function call and the
        // fingerprint is computed inside aiKeyFingerprint(), which returns
        // only the digest.
        json([
            'available' => aiApiKey() !== '',
            'model' => aiModel(),
            // A non-reversible fingerprint of the key currently in use.
            //
            // Why: after rotating a compromised credential there is no way to
            // tell whether the new key actually took effect, because nothing
            // exposed WHICH key is live. The only previous signal was "a key
            // exists". An operator rotating a burned key had to trust the
            // deploy worked.
            //
            // SHA-256 of the key, first 12 hex chars. This reveals nothing
            // useful: NVIDIA keys are high-entropy random strings, so the
            // digest cannot be brute-forced or reversed, and it is not a
            // secret that can be replayed. It is a receipt, not a credential.
            //
            // Before rotating, note the current fingerprint. After rotating,
            // it MUST change — if it does not, the old key is still serving
            // traffic.
            'keyFingerprint' => aiKeyFingerprint(),
            'keySource' => aiApiKey() !== '' ? aiApiKeySource() : null,
        ]);
    }

    if ($method === 'GET' && $action === 'status') {
        // PUBLIC status (Phase 3.10, critic §1.12): availability + model
        // ONLY. keySource/keyFingerprint moved to the admin-only route
        // above — the public response used to confirm a key exists, where
        // it came from, and when it changed, to anyone on the internet.
        //
        // Reads through aiApiKey() so it reflects a key pasted into
        // /admin/content, not just the environment variable. Before this it
        // reported `available: false` forever whenever the GitHub secret was
        // missing, which made the panel look permanently broken even after an
        // operator had configured a working key.
        json([
            'available' => aiApiKey() !== '',
            'model' => aiModel(),
        ]);
    }

    if ($method === 'POST' && $action === 'chat') {
        requireAdminOrGuest();
        aiChat();
        return;
    }

    if ($method === 'POST' && $action === 'generate-post') {
        requireAdminUser();
        aiGeneratePost();
        return;
    }

    // POST /api/ai/queue-run — autonomous daily blog queue. Authenticated by a
    // service key (X-Blog-Cron-Key header vs BLOG_CRON_KEY env), NOT by admin
    // session, so the scheduled GitHub workflow can trigger it. Picks the next
    // queued topic, generates the article, and schedules it for the next free
    // day. Safe to call when the queue is empty (returns ok:false, reason).
    if ($method === 'POST' && $action === 'queue-run') {
        aiQueueRun();
        return;
    }

    // GET /api/ai/queue-next — returns the next queued topic for external
    // generation (GitHub Actions calls NVIDIA directly because the shared host
    // cannot reliably reach the NVIDIA API). Marks the topic 'in_progress'.
    if ($method === 'GET' && $action === 'queue-next') {
        aiQueueNext();
        return;
    }

    // POST /api/ai/queue-save — saves a pre-generated post (from queue-next)
    // as scheduled. Body: { topic_id, post: { title, excerpt, category,
    // readTime, body: [{t, x}] } }.
    if ($method === 'POST' && $action === 'queue-save') {
        aiQueueSave();
        return;
    }

    // POST /api/ai/queue-update — replace an existing post's content by
    // slug (blog rewrite program). Service-key authed, quality-gated.
    if ($method === 'POST' && $action === 'queue-update') {
        aiQueueUpdate();
        return;
    }

    // POST /api/ai/hold-templates — flip scheduled fallback-template posts
    // to draft so they can never publish. Service-key authed.
    if ($method === 'POST' && $action === 'hold-templates') {
        aiHoldTemplates();
        return;
    }

    // POST /api/ai/publish-due — flip scheduled posts whose time has arrived
    // to published. Service-key authed. Called by the daily workflow before
    // generating new posts.
    if ($method === 'POST' && $action === 'publish-due') {
        aiPublishDue();
        return;
    }

    // GET /api/ai/scheduled-count — how many posts are currently scheduled
    // (pending). Service-key authed. The workflow uses this to top up to 30.
    if ($method === 'GET' && $action === 'scheduled-count') {
        aiScheduledCount();
        return;
    }

    // GET /api/ai/signup-stats — real-member signup counts for the 10/day KPI.
    // Service-key authed (same key as the blog endpoints). Excludes seeded
    // synthetic profiles and admin accounts. Only aggregates, no PII.
    if ($method === 'GET' && $action === 'signup-stats') {
        aiSignupStats();
        return;
    }

    // GET /api/ai/blog-topics — curated + AI topic suggestions for the blog
    // queue. Interactive: the admin picks a suggestion and it becomes a draft.
    if ($method === 'GET' && $action === 'blog-topics') {
        requireAdminUser();
        aiBlogTopics();
        return;
    }

    // GET /api/ai/posts/:slug — a public, single published post.
    if ($method === 'GET' && $action === 'posts' && count($segments) === 2) {
        aiGetPost((string)$segments[1]);
        return;
    }

    if ($segments === [] || $action === 'posts') {
        // NOTE: more specific /posts/* routes must be checked BEFORE this
        // general block, otherwise they are swallowed by aiCreatePost().
        if ($method === 'POST' && ($segments[1] ?? null) === 'auto-schedule') {
            requireAdminUser();
            aiAutoSchedule();
            return;
        }
        if ($method === 'GET' && count($segments) <= 1) { aiListPosts(); return; }
        if ($method === 'POST' && count($segments) <= 1) { requireAdminUser(); aiCreatePost(); return; }
    }

    if ($action === 'posts' && count($segments) >= 2) {
        requireAdminUser();
        $id = (string)$segments[1];
        if ($method === 'PUT' || $method === 'PATCH') { aiUpdatePost($id); return; }
        if ($method === 'DELETE') { aiDeletePost($id); return; }
    }

    json(['error' => 'AI endpoint not found'], 404);
}

/** Chat is open to signed-out visitors but the auth gate is still rate limited. */
function requireAdminOrGuest(): void
{
    rateCheck('ai:chat', cip(), 20, 900, 'Too many assistant questions. Try again in a few minutes.');
}

/**
 * POST /api/ai/chat { question, history[], context{} }
 */
function aiChat(): void
{
    $body = requestJson();
    $question = sanitizeText($body['question'] ?? '', 500);
    if ($question === '') {
        je('Ask a question.', 400);
    }

    // Guardrails run before the model so a blocked request never leaves the
    // server. This is the same list the old client-side guard used.
    $blocked = '/\b(nude|naked|porn|sexual|sex|hookup|onlyfans|erotic|escort|sext|fuck|'
        . 'nigga|nigger|faggot|tranny|camgirl|chaturbite|money for sex|kill myself|suicide|'
        . 'self[- ]harm|underage|minor|deepfake|send (me )?(a )?nude)\b/i';
    if (preg_match($blocked, $question)) {
        json([
            'answer' => "That request is outside what I can help with. Shia Rishta is a nikah-first platform, so I "
                . "will not assist with anything explicit, sexual, deceptive, financial or harmful.\n\n"
                . "Use the ⚠ flag on a profile or message, or email support@shiarishta.com — reports are reviewed "
                . "by a human, usually within 24 hours.",
            'source' => 'guardrail',
        ]);
        return;
    }

    $history = is_array($body['history'] ?? null) ? $body['history'] : [];
    $context = is_array($body['context'] ?? null) ? $body['context'] : [];

    // Personalise when we can: a signed-in member asking "what should I do next"
    // should not get the anonymous answer.
    try {
        $user = currentUser();
        if ($user) {
            $context['signedIn'] = true;
            $context['verified'] = !empty($user['emailVerified']);
        }
    } catch (Throwable) {
        // Anonymous: context stays as the client sent it.
    }

    $result = aiAnswerQuestion($question, $history, $context);
    json($result);
}

// ── Admin content: AI-drafted blog posts with scheduling ─────────────────────

/** GET /api/ai/blog-topics — topic suggestions for the blog queue. */
function aiBlogTopics(): void
{
    // Curated evergreen topics that rank for real search queries in this niche.
    $curated = [
        ['topic' => 'How to write an Islamic marriage biodata that gets responses', 'angle' => 'Practical checklist with examples', 'category' => 'Guidance'],
        ['topic' => 'Shia marriage: questions to ask before saying yes', 'angle' => 'Faith, family and lifestyle questions', 'category' => 'Guidance'],
        ['topic' => 'How to involve your wali in online matchmaking', 'angle' => 'Balancing tradition and modern platforms', 'category' => 'Guidance'],
        ['topic' => 'Red flags in online rishta conversations', 'angle' => 'Safety-first guide with examples', 'category' => 'Safety'],
        ['topic' => 'How to verify someone you met on a matrimony site', 'angle' => 'Step-by-step verification checklist', 'category' => 'Safety'],
        ['topic' => 'Keeping photos private while searching for a spouse', 'angle' => 'Privacy features explained', 'category' => 'Safety'],
        ['topic' => 'Syed marriages: what families actually look for', 'angle' => 'Cultural expectations, respectfully covered', 'category' => 'Community'],
        ['topic' => 'Long-distance rishta: making it work across continents', 'angle' => 'USA, UK, Gulf and India perspectives', 'category' => 'Community'],
        ['topic' => 'What to put in your matrimony profile bio', 'angle' => 'Before/after examples', 'category' => 'Profiles'],
        ['topic' => 'First message examples that get replies', 'angle' => 'Respectful openers, not pickup lines', 'category' => 'Profiles'],
        ['topic' => 'Marja and marriage: why scholars matter in spouse search', 'angle' => 'Explainer for younger members', 'category' => 'Guidance'],
        ['topic' => 'Duas for finding a righteous spouse', 'angle' => 'With Arabic, transliteration and meaning', 'category' => 'Community'],
    ];
    // Exclude topics already covered.
    $existing = [];
    try {
        foreach (db()->query('SELECT title FROM blog_posts ORDER BY created_at DESC LIMIT 40')->fetchAll() as $r) {
            $existing[] = strtolower((string)$r['title']);
        }
    } catch (Throwable) { /* ignore */ }
    $fresh = array_values(array_filter($curated, function ($t) use ($existing) {
        foreach ($existing as $e) {
            if ($e !== '' && stripos($t['topic'], substr($e, 0, 20)) !== false) return false;
        }
        return true;
    }));

    // Ask the model for 4 fresh, trending angles to keep the queue surprising.
    $aiTopics = [];
    $raw = aiComplete(
        [['role' => 'system', 'content' => 'You suggest blog topics for Shia Rishta, a Shia Muslim marriage platform. Return STRICT JSON: an array of 4 objects with keys "topic" (under 70 chars, SEO-friendly, something people actually search), "angle" (under 80 chars), "category" (one of: Guidance, Safety, Community, Profiles). Topics must be fresh, specific and respectful. Return only the JSON array.']],
        ['temperature' => 0.9, 'max_tokens' => 400, 'timeout' => 30]
    );
    if (is_string($raw)) {
        $start = strpos($raw, '[');
        $end = strrpos($raw, ']');
        if ($start !== false && $end !== false && $end > $start) {
            $decoded = json_decode(substr($raw, $start, $end - $start + 1), true);
            if (is_array($decoded)) {
                foreach ($decoded as $t) {
                    if (is_array($t) && !empty($t['topic'])) {
                        $aiTopics[] = [
                            'topic' => sanitizeText((string)$t['topic'], 90),
                            'angle' => sanitizeText((string)($t['angle'] ?? ''), 100),
                            'category' => sanitizeText((string)($t['category'] ?? 'Guidance'), 20),
                            'ai' => true,
                        ];
                    }
                }
            }
        }
    }

    json(['ok' => true, 'topics' => array_merge($aiTopics, $fresh)]);
}

/** POST /api/ai/generate-post { topic, angle, audience } */
function aiGeneratePost(): void
{
    $body = requestJson();
    $topic = sanitizeText($body['topic'] ?? '', 160);
    if ($topic === '') {
        je('Give the post a topic.', 400);
    }
    $angle = sanitizeText($body['angle'] ?? '', 200);
    $audience = sanitizeText($body['audience'] ?? 'members seeking a serious marriage', 120);

    $existing = [];
    try {
        foreach (db()->query('SELECT title FROM blog_posts ORDER BY created_at DESC LIMIT 15')->fetchAll() as $r) {
            $existing[] = (string)$r['title'];
        }
    } catch (Throwable) {
        // First post on a fresh database.
    }

    $system = "You write for Shia Rishta, a Shia Muslim marriage platform that publishes long-form guidance "
        . "articles for people searching for a spouse.\n\n"
        . "Voice: warm, specific, respectful, never preachy. British-leaning international English. "
        . "Assume a Muslim reader who takes faith seriously; reference Islamic practice where natural but do "
        . "not lecture or quote scripture as authority.\n\n"
        . "Return STRICT JSON with keys: title, excerpt, category, readTime, body.\n"
        . "'excerpt' is one sentence under 160 characters. 'category' is one of: Guidance, Safety, Community, "
        . "Profiles. 'readTime' is like '5 min'. 'body' is an ARRAY of objects, each {\"t\": \"p\"|\"h2\"|\"ul\"|\"ol\"|\"quote\", "
        . "\"x\": \"...\"} — never markdown fences. A list block carries its items newline-separated in \"x\"; "
        . "a quote block carries the quoted words.\n\n"
        . "Write a focused piece of roughly 500 words, 5-8 paragraphs with an h2 heading or two. "
        . "Where a checklist or steps help, use one short bullet or numbered list; where a saying or a member's "
        . "words would land, use one quote block. Never more than two lists and one quote per article. "
        . "Do not invent statistics, user counts or claims about the site's features beyond what is stated.\n\n"
        . ($existing ? "Recently published (do not repeat these angles): " . implode(' | ', $existing) . "\n\n" : '')
        . "TOPIC: " . $topic . ($angle !== '' ? "\nANGLE: " . $angle : '')
        . "\nAUDIENCE: " . $audience . "\n\nReturn only the JSON object.";

    $raw = aiComplete(
        [['role' => 'system', 'content' => $system]],
        // Model, timeout and token budget are all tuned for SHARED HOSTING.
        //
        // The host terminates any request that outlives roughly 60s and returns
        // an HTML "Request Timeout" page, which the client cannot parse. Measured
        // on this stack with the real article prompt:
        //
        //   max_tokens=3000 -> 112s  (killed by the host)
        //   max_tokens=1200 ->  31s  (fits, with headroom)
        //
        // 1200 tokens yields a complete ~500 word article. The previous 8000
        // could never finish here regardless of model: the large MoE models in
        // this catalogue all take 80s+ for a 1000-word piece, and
        // `reasoning_effort` produced empty content outright.
        //
        // Streaming was tried first (2026-11-21) and reverted the same day:
        // in production the streamed call returned null twice — no usable
        // bytes arrived through the host proxy within the cap — while the
        // admin panel's short buffered test completion (max_tokens ~400)
        // succeeded. Buffered at a smaller budget is the proven path here:
        // 800 tokens at the 45s cap, and on a null result one retry at the
        // proven-working size (400 tokens, 30s), whose truncated output
        // parseGeneratedPost's existing salvage can still recover a draft
        // from.
        ['temperature' => 0.9, 'max_tokens' => 800, 'timeout' => 45, 'stream' => false]
    );

    if ($raw === null) {
        $raw = aiComplete(
            [['role' => 'system', 'content' => $system]],
            ['temperature' => 0.9, 'max_tokens' => 400, 'timeout' => 30, 'stream' => false]
        );
    }

    if ($raw === null) {
        je('The writing assistant is unavailable right now. Try again shortly.', 503);
    }

    $post = parseGeneratedPost($raw);
    if ($post === null) {
        je('The assistant returned something unreadable. Try rephrasing the topic.', 502);
    }

    json(['ok' => true, 'draft' => $post]);
}

/**
 * Normalize one body block from a model response or an admin save.
 *
 * Block vocabulary (2026-11-09): p | h2 | ul | ol | quote. Lists carry
 * their items newline-separated in "x" (or as a JSON array, which the
 * model sometimes emits despite the prompt); a leading marker on an item
 * ("-", "•", "1.") is stripped so the renderer never double-bullets.
 * Unknown types degrade to 'p'; an empty block is dropped (null). Every
 * parse/save path uses this — the old per-site allowlist coerced lists
 * and quotes to paragraphs, so they never survived create → save → render.
 */
/**
 * Honest read time, computed from the post's actual words (200 wpm,
 * minimum 1). The AI queue and the column default both claim '5 min'
 * regardless of length — a 110-word post carried a "5 min read" label
 * until an external audit flagged it (2026-11-20). Every save path
 * recomputes from the blocks being stored; the claimed value is never
 * trusted.
 */
function aiComputeReadTime(array $blocks): string
{
    $text = '';
    $walk = function ($v) use (&$walk, &$text) {
        if (is_string($v)) { $text .= ' ' . $v; return; }
        if (is_array($v)) { foreach ($v as $vv) $walk($vv); }
    };
    $walk($blocks);
    $words = str_word_count(strip_tags($text));
    $mins = max(1, (int)round($words / 200));
    return $mins . ' min';
}

/**
 * Blog quality gate (2026-11-22, Syed's order after the duplicate audit).
 *
 * The old Actions fallback_post.py substituted a deterministic 94-word
 * template whenever NVIDIA generation failed, and no save path checked
 * length or content — 117 identical posts reached the blog. These helpers
 * are the server-side last line of defence, shared by aiQueueSave() and
 * aiQueueUpdate(): a post below the gate is never stored.
 */
function aiBodyText(array $blocks): string
{
    $parts = [];
    foreach ($blocks as $b) {
        if (is_array($b) && isset($b['x']) && is_string($b['x'])) {
            $parts[] = $b['x'];
        }
    }
    return implode("\n", $parts);
}

function aiBodyWordCount(array $blocks): int
{
    return str_word_count(strip_tags(aiBodyText($blocks)));
}

/** Stock phrases from the retired fallback template. Any hit = template. */
function aiTemplatePhrases(): array
{
    return [
        'in the journey toward nikah',
        'provide clear guidance on marriage',
        'begin with clear intention',
        'may allah bless your search',
    ];
}

function aiTemplateHitCount(array $blocks): int
{
    $lower = strtolower(aiBodyText($blocks));
    $hits = 0;
    foreach (aiTemplatePhrases() as $p) {
        if (str_contains($lower, $p)) $hits++;
    }
    return $hits;
}

/** True when a body is a real article: >=600 words and zero template text. */
function aiPassesQualityGate(array $blocks): bool
{
    return aiBodyWordCount($blocks) >= 600 && aiTemplateHitCount($blocks) === 0;
}

function aiNormalizeBlock(array $b): ?array
{
    $t = (string)($b['t'] ?? 'p');
    if (!in_array($t, ['p', 'h2', 'ul', 'ol', 'quote'], true)) $t = 'p';
    $raw = $b['x'] ?? '';
    if (is_array($raw)) $raw = implode("\n", array_map('strval', $raw));
    $x = sanitizeText((string)$raw, 4000);
    if ($x === '') return null;
    if ($t === 'ul' || $t === 'ol') {
        $items = [];
        foreach (preg_split('/\r\n|\r|\n/', $x) ?: [] as $line) {
            $line = trim((string)$line);
            if ($line === '') continue;
            $line = (string)preg_replace('/^(?:[-•*]|\d+[.)])\s+/u', '', $line);
            $line = trim($line);
            if ($line !== '') $items[] = $line;
        }
        if (!$items) return null;
        $x = implode("\n", $items);
    }
    return ['t' => $t, 'x' => $x];
}

/**
 * Pull a JSON object out of a model response and validate its shape.
 *
 * Returns null rather than half a post: a truncated body would publish an
 * article with missing paragraphs.
 */
function parseGeneratedPost(string $raw): ?array
{
    $start = strpos($raw, '{');
    $end = strrpos($raw, '}');
    if ($start === false || $end === false || $end <= $start) return null;

    $decoded = json_decode(substr($raw, $start, $end - $start + 1), true);

    // Truncated output is the common failure, not a rare one: a token ceiling
    // cut mid-object leaves valid-but-incomplete JSON, and json_decode returns
    // null for the whole thing. Discarding every complete "x" block salvages the
    // finished paragraphs instead of failing the entire draft.
    if (!is_array($decoded)) {
        $decoded = salvageTruncatedPost($raw);
        if ($decoded === null) return null;
    }

    $title = sanitizeText($decoded['title'] ?? '', 160);
    if ($title === '') return null;

    $body = [];
    foreach ((array)($decoded['body'] ?? []) as $block) {
        if (!is_array($block)) continue;
        $norm = aiNormalizeBlock($block);
        if ($norm !== null) $body[] = $norm;
    }
    if (count($body) < 3) return null;

    $allowedCategories = ['Guidance', 'Safety', 'Community', 'Profiles'];
    $category = in_array($decoded['category'] ?? '', $allowedCategories, true)
        ? $decoded['category']
        : 'Guidance';

    return [
        'title' => $title,
        'excerpt' => sanitizeText($decoded['excerpt'] ?? '', 300),
        'category' => $category,
        'readTime' => sanitizeText($decoded['readTime'] ?? '5 min', 16),
        'body' => $body,
    ];
}

/**
 * Recover what we can from a JSON response the token ceiling cut short.
 *
 * Regex-based and deliberately narrow: it only matches a body block whose
 * closing brace is actually present, so it can never invent content. Returns
 * null when there is not enough intact structure to be worth showing — a
 * partial article with no title is worse than a clear "try again".
 */
function salvageTruncatedPost(string $raw): ?array
{
    // A title that was emitted before the cut is enough to render something.
    if (!preg_match('/"title"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $raw, $tm)) {
        return null;
    }
    $title = json_decode('"' . $tm[1] . '"');
    if (!is_string($title) || trim($title) === '') return null;

    $body = [];
    // Only complete blocks: the lookahead requires a closing brace after "x".
    preg_match_all(
        '/\{\s*"t"\s*:\s*"(p|h2|ul|ol|quote)"\s*,\s*"x"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"\s*\}/',
        $raw,
        $bm,
        PREG_SET_ORDER
    );
    foreach ($bm as $m) {
        $x = json_decode('"' . $m[2] . '"');
        if (is_string($x) && trim($x) !== '') {
            $norm = aiNormalizeBlock(['t' => $m[1], 'x' => $x]);
            if ($norm !== null) $body[] = $norm;
        }
    }
    // parseGeneratedPost() already requires 3 blocks; bail early if we have fewer.
    if (count($body) < 3) return null;

    $excerpt = '';
    if (preg_match('/"excerpt"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $raw, $em)) {
        $excerpt = json_decode('"' . $em[1] . '"');
        $excerpt = is_string($excerpt) ? $excerpt : '';
    }

    $readTime = '5 min';
    if (preg_match('/"readTime"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $raw, $rm)) {
        $rt = json_decode('"' . $rm[1] . '"');
        if (is_string($rt) && trim($rt) !== '') $readTime = $rt;
    }

    $category = 'Guidance';
    if (preg_match('/"category"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $raw, $cm)) {
        $cat = json_decode('"' . $cm[1] . '"');
        if (in_array($cat, ['Guidance', 'Safety', 'Community', 'Profiles'], true)) $category = $cat;
    }

    return [
        'title' => $title,
        'excerpt' => $excerpt,
        'category' => $category,
        'readTime' => $readTime,
        'body' => $body,
    ];
}

/** Slug that is stable, URL-safe and guaranteed unique. */
function aiSlugify(string $title): string
{
    $slug = strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $title), '-'));
    if (strlen($slug) > 80) {
        // Cut on a word boundary: end at the last '-' within the first 80
        // chars so a long title never leaves a slug ending mid-word
        // (the old substr cut produced e.g. "...searching-wel").
        $cut = strrpos(substr($slug, 0, 80), '-');
        $slug = ($cut !== false && $cut > 0) ? substr($slug, 0, $cut) : substr($slug, 0, 80);
    }
    $slug = trim($slug, '-');
    if ($slug === '') $slug = 'post-' . substr(bin2hex(random_bytes(4)), 0, 8);

    $base = $slug;
    $n = 2;
    $check = db()->prepare('SELECT id FROM blog_posts WHERE slug = ? LIMIT 1');
    for ($i = 0; $i < 50; $i++) {
        $check->execute([$slug]);
        if (!$check->fetch()) return $slug;
        $slug = $base . '-' . $n++;
    }
    return $base . '-' . bin2hex(random_bytes(3));
}

/**
 * Validate a publish schedule.
 *
 * Returns null when the post should go live immediately. A past timestamp is
 * treated as "publish now" rather than rejected, because an admin setting a time
 * slightly in the past has meant "now", not "fail".
 */
function normaliseSchedule(?string $when): ?string
{
    $when = trim((string)$when);
    if ($when === '') return null;
    $ts = strtotime($when);
    if ($ts === false) {
        je('That publish date could not be read.', 400);
    }
    return gmdate('Y-m-d H:i:s', $ts);
}

/** GET /api/ai/posts — public: only published posts, newest first. */
function aiListPosts(): void
{
    // Draft/future posts are visible only to a CURRENT admin — the DB
    // decides, not the stale isAdmin JWT claim (A-03 sweep).
    $aiViewer = currentUser();
    $includeAll = $aiViewer !== null && userIsAdmin((string)$aiViewer['uid']);
    // Phase 6.1: /blog's first paint waits on this list, and the guest
    // variant is one deterministic payload (published-only, newest 100).
    // It joins the guest browse cache (60s, anonymous only — the helper
    // keys on the query string, so ?limit= variants stay distinct).
    // Admins and signed-in members always bypass: their payload differs.
    $guestCache = (!$includeAll && $aiViewer === null && function_exists('guestBrowseCacheFile'))
        ? guestBrowseCacheFile('blog-posts', true)
        : null;
    if ($guestCache !== null) guestBrowseCacheServe($guestCache);
    // image_url was added by a later migration; if it hasn't run yet in
    // production, selecting it kills the whole query. Detect the column first.
    $hasImageUrl = false;
    try {
        $hasImageUrl = (bool)db()->query("SHOW COLUMNS FROM blog_posts LIKE 'image_url'")->fetch();
    } catch (Throwable $e) { /* assume missing */ }
    $imgCol = $hasImageUrl ? 'image_url, ' : '';
    $sql = "SELECT id, slug, title, excerpt, {$imgCol}category, read_time, status, created_at,
                   scheduled_for, published_at
              FROM blog_posts";
    if (!$includeAll) {
        // Phase 1.3: no future display dates on public lists — a published
        // post whose publish date is still in the future stays hidden, and
        // the list date IS the publish date (published_at, falling back to
        // created_at only when a post was published without one).
        $sql .= " WHERE status = 'published' AND (scheduled_for IS NULL OR scheduled_for <= UTC_TIMESTAMP())"
            . " AND COALESCE(published_at, created_at) <= UTC_TIMESTAMP()";
    }
    $sql .= ' ORDER BY COALESCE(published_at, created_at) DESC LIMIT 100';

    try {
        $rows = db()->query($sql)->fetchAll();
    } catch (Throwable $e) {
        error_log('[ai] post list unavailable: ' . substr($e->getMessage(), 0, 120));
        json(['rows' => [], 'available' => false]);
    }

    // An admin sees drafts and future posts; a visitor sees only what is live.
    if (!$includeAll) {
        $rows = array_map(static fn($r) => array_intersect_key(
            $r,
            array_flip(['id', 'slug', 'title', 'excerpt', 'image_url', 'category', 'read_time', 'published_at'])
        ), $rows);
    }

    // Phase 1.3: tab counts on the Blog admin come from the ONE
    // blogCounts() query, not from counting this (LIMITed) page of rows.
    $payload = ['rows' => $rows, 'available' => true, 'counts' => blogCounts(),
        'duplicateScheduledTitles' => blogScheduledDuplicateTitles()];
    if ($guestCache !== null) guestBrowseCacheStore($guestCache, $payload);
    json($payload);
}

/** GET /api/ai/posts/:slug — a single published post with its body. */
function aiGetPost(string $slug): void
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
        json(['error' => 'Post not found'], 404);
    }
    $decoded = json_decode((string)$row['body'], true);
    $row['body'] = is_array($decoded) ? $decoded : [];
    // D-04 (2026-11-24 audit, Phase 8): the in-article "Continue reading"
    // links, computed by the same helpers the SSR document uses
    // (routes/blog-ssr.php, required before this file in index.php) so a
    // client-side navigation renders the identical block.
    $row['related'] = function_exists('blogSsrRelatedPosts')
        ? blogSsrRelatedPosts($slug, (string)($row['category'] ?? ''))
        : [];
    $row['place'] = function_exists('blogSsrPlaceLink')
        ? blogSsrPlaceLink((string)($row['title'] ?? ''), $row['body'])
        : null;
    json(['post' => $row]);
}

/** POST /api/ai/posts — save an AI draft as a post. */
function aiCreatePost(): void
{
    $body = requestJson();
    $draft = is_array($body['draft'] ?? null) ? $body['draft'] : $body;

    $title = sanitizeText($draft['title'] ?? '', 160);
    if ($title === '') {
        je('The post needs a title.', 400);
    }
    $status = in_array($draft['status'] ?? '', ['draft', 'scheduled', 'published'], true)
        ? $draft['status']
        : 'draft';
    $schedule = normaliseSchedule($draft['scheduledFor'] ?? $draft['scheduled_for'] ?? null);
    // A scheduled post needs a FUTURE date (2026-11-11 sweep fix): a past
    // date was accepted and the publish-due cron then flipped the post
    // live at its next run, silently. The update path already required a
    // date; create now requires one too, and both reject the past.
    if ($status === 'scheduled') {
        if ($schedule === null) {
            je('A scheduled post needs a publish date.', 400);
        }
        if (strtotime($schedule) <= time()) {
            je('The publish date must be in the future.', 400);
        }
        // Phase 1.3 duplicate guard: the queue may not hold two scheduled
        // posts with the same normalized title.
        if (blogScheduledTitleTaken($title)) {
            je('Another scheduled post already has this title. Retitle it or unschedule the other one first.', 409);
        }
    }

    $blocks = [];
    foreach ((array)($draft['body'] ?? []) as $b) {
        if (!is_array($b)) continue;
        $norm = aiNormalizeBlock($b);
        if ($norm !== null) $blocks[] = $norm;
    }
    if (!$blocks) {
        je('The post has no body.', 400);
    }

    $actor = currentUser();
    $id = uuid();
    $slug = aiSlugify($title);
    $category = sanitizeText($draft['category'] ?? 'Guidance', 40);
    $readTime = sanitizeText($draft['readTime'] ?? '5 min', 16);
    $excerpt = sanitizeText($draft['excerpt'] ?? '', 300);
    // image_url is TEXT (holds data URLs from admin uploads). Cap at 2MB to
    // reject absurd payloads without silently truncating a valid image.
    $rawImage = trim((string)($draft['imageUrl'] ?? $draft['image_url'] ?? ''));
    $imageUrl = $rawImage !== '' && strlen($rawImage) <= 2097152 ? $rawImage : null;

    db()->prepare(
        'INSERT INTO blog_posts
            (id, slug, title, excerpt, image_url, category, read_time, body, status, scheduled_for,
             published_at, author_email, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
    )->execute([
        $id, $slug, $title, $excerpt, $imageUrl, $category, aiComputeReadTime($blocks),
        json_encode($blocks, JSON_UNESCAPED_UNICODE),
        $status,
        $status === 'scheduled' ? $schedule : null,
        $status === 'published' ? gmdate('Y-m-d H:i:s') : null,
        (string)($actor['email'] ?? ''),
    ]);

    auditLog('post.created', 'blog_post', $id, ['slug' => $slug, 'status' => $status]);
    json(['ok' => true, 'id' => $id, 'slug' => $slug, 'status' => $status]);
}

/**
 * PUT /api/ai/posts/:id — edit content, or change status / schedule.
 *
 * Publishing and scheduling are idempotent transitions rather than separate
 * endpoints, because "schedule it" and "publish it now" are the same intent
 * with a different timestamp, and two buttons for one thing is how an admin ends
 * up with a post stuck in draft.
 */
function aiUpdatePost(string $id): void
{
    $body = requestJson();

    $probe = db()->prepare('SELECT id, slug, status FROM blog_posts WHERE id = ? LIMIT 1');
    $probe->execute([$id]);
    $post = $probe->fetch();
    if (!$post) {
        je('Post not found.', 404);
    }

    $sets = [];
    $args = [];

    if (array_key_exists('title', $body)) {
        $title = sanitizeText($body['title'] ?? '', 160);
        if ($title === '') {
            je('The post needs a title.', 400);
        }
        $sets[] = 'title = ?';
        $args[] = $title;
    }
    foreach (['excerpt' => 300, 'category' => 40] as $col => $max) {
        if (array_key_exists($col, $body)) {
            $sets[] = "{$col} = ?";
            $args[] = sanitizeText($body[$col] ?? '', $max);
        }
    }
    if (array_key_exists('readTime', $body)) {
        $sets[] = 'read_time = ?';
        $args[] = sanitizeText($body['readTime'] ?? '', 16);
    }
    if (array_key_exists('body', $body)) {
        $blocks = [];
        foreach ((array)$body['body'] as $b) {
            if (!is_array($b)) continue;
            $norm = aiNormalizeBlock($b);
            if ($norm !== null) $blocks[] = $norm;
        }
        if (!$blocks) {
            je('The post has no body.', 400);
        }
        $sets[] = 'body = ?';
        $args[] = json_encode($blocks, JSON_UNESCAPED_UNICODE);
        // A body edit invalidates any claimed read time — recompute it
        // from the new blocks. If this same request also sent a
        // readTime, replace its binding ($sets/$args are paired).
        $computedRt = aiComputeReadTime($blocks);
        $rtIdx = array_search('read_time = ?', $sets, true);
        if ($rtIdx !== false) { $args[$rtIdx] = $computedRt; }
        else { $sets[] = 'read_time = ?'; $args[] = $computedRt; }
    }

    $status = $post['status'];
    if (array_key_exists('status', $body)) {
        $status = in_array($body['status'], ['draft', 'scheduled', 'published'], true)
            ? $body['status']
            : $post['status'];
        $sets[] = 'status = ?';
        $args[] = $status;
    }

    if ($status === 'scheduled') {
        $schedule = normaliseSchedule($body['scheduledFor'] ?? $body['scheduled_for'] ?? null);
        if ($schedule === null) {
            je('A scheduled post needs a publish date.', 400);
        }
        if (strtotime($schedule) <= time()) {
            je('The publish date must be in the future.', 400);
        }
        // Phase 1.3 duplicate guard (see aiCreatePost).
        $titleForGuard = array_key_exists('title', $body) ? sanitizeText($body['title'] ?? '', 160) : null;
        if ($titleForGuard !== null && blogScheduledTitleTaken($titleForGuard, $id)) {
            je('Another scheduled post already has this title. Retitle it or unschedule the other one first.', 409);
        }
        $sets[] = 'scheduled_for = ?';
        $args[] = $schedule;
        // Moving back to scheduled must not leave a stale published_at behind,
        // or the post would appear in the sitemap while "scheduled".
        $sets[] = 'published_at = NULL';
    } elseif ($status === 'published') {
        $sets[] = 'published_at = ?';
        $args[] = gmdate('Y-m-d H:i:s');
        $sets[] = 'scheduled_for = NULL';
    }

    if (!$sets) {
        je('Nothing to update.', 400);
    }

    $args[] = $id;
    db()->prepare('UPDATE blog_posts SET ' . implode(', ', $sets) . ', updated_at = UTC_TIMESTAMP() WHERE id = ?')
        ->execute($args);

    auditLog('post.updated', 'blog_post', $id, [
        'from' => $post['status'],
        'to' => $status,
    ]);
    json(['ok' => true, 'id' => $id, 'status' => $status]);
}

/** DELETE /api/ai/posts/:id — accepts the slug too (2026-11-11 sweep
 * fix): every public URL names a post by slug, so an admin working from
 * the live page had no deletable identifier. */
function aiDeletePost(string $id): void
{
    $probe = db()->prepare('SELECT id, slug FROM blog_posts WHERE id = ? LIMIT 1');
    $probe->execute([$id]);
    $post = $probe->fetch();
    if (!$post) {
        $probe = db()->prepare('SELECT id, slug FROM blog_posts WHERE slug = ? LIMIT 1');
        $probe->execute([$id]);
        $post = $probe->fetch();
    }
    if (!$post) {
        je('Post not found.', 404);
    }
    db()->prepare('DELETE FROM blog_posts WHERE id = ?')->execute([(string)$post['id']]);
    auditLog('post.deleted', 'blog_post', (string)$post['id'], ['slug' => $post['slug']]);
    json(['ok' => true]);
}

/**
 * POST /api/ai/posts/auto-schedule — schedule draft posts, one per day.
 *
 * Takes the oldest drafts (up to `count`, default 7) and schedules them for
 * 09:00 UTC on consecutive days, starting after the last already-scheduled or
 * published post. Idempotent: drafts that are already scheduled/published are
 * never touched, and days that already have a post are skipped.
 */
function aiAutoSchedule(): void
{
    $body = requestJson();
    $count = max(1, min(30, (int)($body['count'] ?? 7)));

    // Find the latest date that already has a post going live, so we never
    // double-book a day.
    $last = db()->query(
        "SELECT GREATEST(
            COALESCE(MAX(scheduled_for), '1970-01-01'),
            COALESCE(MAX(published_at), '1970-01-01')
        ) AS last_day FROM blog_posts WHERE status IN ('scheduled','published')"
    )->fetch();
    $cursor = new DateTimeImmutable($last['last_day'] ?? '1970-01-01', new DateTimeZone('UTC'));
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    if ($cursor < $today) $cursor = $today;

    $drafts = db()->prepare(
        "SELECT id, title FROM blog_posts WHERE status = 'draft' ORDER BY created_at ASC LIMIT ?"
    );
    $drafts->bindValue(1, $count, PDO::PARAM_INT);
    $drafts->execute();
    $rows = $drafts->fetchAll();

    $scheduled = [];
    foreach ($rows as $d) {
        // Next free day at 09:00 UTC.
        $cursor = $cursor->modify('+1 day')->setTime(9, 0, 0);
        $slot = $cursor->format('Y-m-d H:i:s');
        db()->prepare("UPDATE blog_posts SET status = 'scheduled', scheduled_for = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?")
            ->execute([$slot, $d['id']]);
        $scheduled[] = ['id' => $d['id'], 'title' => $d['title'], 'scheduled_for' => $slot];
        auditLog('post.auto_scheduled', 'blog_post', (string)$d['id'], ['scheduled_for' => $slot]);
    }

    json(['ok' => true, 'scheduled' => $scheduled, 'count' => count($scheduled)]);
}
/**
 * POST /api/ai/queue-run — one autonomous blog post per call.
 *
 * Service-key auth (X-Blog-Cron-Key vs BLOG_CRON_KEY env) so a scheduled job
 * can trigger it without an admin session. Flow:
 *   1. Take the oldest 'queued' blog_queue row.
 *   2. Generate the article with the same prompt/shape as the admin
 *      "generate post" flow (SEO-tuned: keyword woven into title/opening).
 *   3. Insert into blog_posts as 'scheduled' for the next free fixed slot (09:00 / 15:00 / 21:00 UTC)
 *      (lazy publication picks it up — no separate publisher needed).
 *   4. Mark the queue row 'done' (or 'failed' if generation/parse failed).
 *
 * Idempotent per call: one topic per call, and a failed generation marks the
 * row failed rather than retrying forever.
 */
function aiQueueRun(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    $row = db()->query(
        "SELECT * FROM blog_queue WHERE status = 'queued' ORDER BY position ASC LIMIT 1"
    )->fetch();
    if (!$row) {
        json(['ok' => false, 'reason' => 'queue_empty']);
    }
    $qid = (string)$row['id'];

    $mark = function (string $status) use ($qid): void {
        db()->prepare('UPDATE blog_queue SET status = ? WHERE id = ?')->execute([$status, $qid]);
    };

    // Retry logic: a transient NVIDIA failure (throttle/timeout) should not
    // permanently kill a topic. Increment attempts; only mark 'failed' after
    // 3 failures, otherwise leave it queued for tomorrow's run.
    $fail = function () use ($qid, $row): array {
        $attempts = (int)($row['attempts'] ?? 0) + 1;
        if ($attempts >= 3) {
            db()->prepare("UPDATE blog_queue SET status = 'failed', attempts = ? WHERE id = ?")
                ->execute([$attempts, $qid]);
            return ['permanent' => true, 'attempts' => $attempts];
        }
        db()->prepare('UPDATE blog_queue SET attempts = ? WHERE id = ?')->execute([$attempts, $qid]);
        return ['permanent' => false, 'attempts' => $attempts];
    };

    // Recently published titles so we do not repeat an angle.
    $existing = [];
    try {
        foreach (db()->query('SELECT title FROM blog_posts ORDER BY created_at DESC LIMIT 15')->fetchAll() as $r) {
            $existing[] = (string)$r['title'];
        }
    } catch (Throwable) {
    }

    $topic = (string)$row['topic'];
    $angle = (string)($row['angle'] ?? '');
    $seoTerm = (string)$row['keyword'];
    $category = (string)($row['category'] ?? 'Guidance');

    $system = "You write for Shia Rishta, a Shia Muslim marriage platform that publishes long-form guidance "
        . "articles for people searching for a spouse.\n\n"
        . "Voice: warm, specific, respectful, never preachy. British-leaning international English. "
        . "Assume a Muslim reader who takes faith seriously; reference Islamic practice where natural but do "
        . "not lecture or quote scripture as authority.\n\n"
        . "SEO: this article targets the search query \"" . $seoTerm . "\". Work the query naturally into "
        . "the title and the opening paragraph, then write for humans — no keyword stuffing, no repetitive "
        . "phrasing.\n\n"
        . "Return STRICT JSON with keys: title, excerpt, category, readTime, body.\n"
        . "'excerpt' is one sentence under 160 characters. 'category' must be exactly \"" . $category . "\". "
        . "'readTime' is exactly like '5 min read' (number, space, 'min', space, 'read'). 'body' is an ARRAY of objects, each {\"t\": \"p\"|\"h2\"|\"ul\"|\"ol\"|\"quote\", "
        . "\"x\": \"...\"} — never markdown fences. A list block carries its items newline-separated in \"x\"; "
        . "a quote block carries the quoted words.\n\n"
        . "Write a focused piece of roughly 500 words, 5-8 paragraphs with an h2 heading or two. "
        . "Where a checklist or steps help, use one short bullet or numbered list; where a saying or a member's "
        . "words would land, use one quote block. Never more than two lists and one quote per article. "
        . "Do not invent statistics, user counts or claims about the site's features beyond what is stated.\n\n"
        . ($existing ? "Recently published (do not repeat these angles): " . implode(' | ', $existing) . "\n\n" : '')
        . "TOPIC: " . $topic . ($angle !== '' ? "\nANGLE: " . $angle : '')
        . "\nAUDIENCE: members seeking a serious marriage\n\nReturn only the JSON object.";

    $raw = aiComplete(
        [['role' => 'system', 'content' => $system]],
        ['temperature' => 0.9, 'max_tokens' => 1200, 'timeout' => 45]
    );
    if ($raw === null) {
        $r = $fail();
        json(['ok' => false, 'reason' => 'generation_failed', 'topic' => $topic, 'attempt' => $r['attempts'], 'will_retry' => !$r['permanent']]);
    }
    $post = parseGeneratedPost($raw);
    if ($post === null) {
        $r = $fail();
        json(['ok' => false, 'reason' => 'parse_failed', 'topic' => $topic, 'attempt' => $r['attempts'], 'will_retry' => !$r['permanent']]);
    }

    $title = sanitizeText((string)($post['title'] ?? $topic), 160);
    $excerpt = sanitizeText((string)($post['excerpt'] ?? ''), 300);
    $readTime = sanitizeText((string)($post['readTime'] ?? '5 min'), 16);
    $blocks = [];
    foreach ((array)($post['body'] ?? []) as $b) {
        if (!is_array($b)) continue;
        $norm = aiNormalizeBlock($b);
        if ($norm !== null) $blocks[] = $norm;
    }
    if (!$blocks) {
        $r = $fail();
        json(['ok' => false, 'reason' => 'empty_body', 'topic' => $topic, 'attempt' => $r['attempts'], 'will_retry' => !$r['permanent']]);
    }

    // Phase 1.3 duplicate guard: never schedule a second post whose
    // normalized title is already held by a scheduled post.
    if (blogScheduledTitleTaken($title)) {
        $r = $fail();
        json(['ok' => false, 'reason' => 'duplicate_scheduled_title', 'topic' => $topic, 'attempt' => $r['attempts'], 'will_retry' => !$r['permanent']]);
    }

    // Next free day at 09:00 UTC (same rule as the admin auto-scheduler).
    $last = db()->query(
        "SELECT GREATEST(
            COALESCE(MAX(scheduled_for), '1970-01-01'),
            COALESCE(MAX(published_at), '1970-01-01')
        ) AS last_day FROM blog_posts WHERE status IN ('scheduled','published')"
    )->fetch();
    $cursor = new DateTimeImmutable($last['last_day'] ?? '1970-01-01', new DateTimeZone('UTC'));
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    if ($cursor < $today) $cursor = $today;
    $slot = $cursor->modify('+1 day')->setTime(9, 0, 0)->format('Y-m-d H:i:s');

    $id = uuid();
    $slug = aiSlugify($title);
    // Slug collision guard — append a short suffix rather than failing.
    try {
        $chk = db()->prepare('SELECT id FROM blog_posts WHERE slug = ? LIMIT 1');
        $chk->execute([$slug]);
        if ($chk->fetch()) $slug .= '-' . substr($id, 0, 8);
    } catch (Throwable) {
    }

    db()->prepare(
        'INSERT INTO blog_posts
            (id, slug, title, excerpt, category, read_time, body, status, scheduled_for,
             published_at, author_email, image_url, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
    )->execute([
        $id, $slug, $title, $excerpt, $category, aiComputeReadTime($blocks),
        json_encode($blocks, JSON_UNESCAPED_UNICODE),
        'scheduled', $slot, null, 'queue@shiarishta.com',
        isset($post['image_url']) ? sanitizeText((string)$post['image_url'], 500) : null,
    ]);

    $mark('done');
    auditLog('post.queue_generated', 'blog_post', $id, ['slug' => $slug, 'keyword' => $seoTerm, 'scheduled_for' => $slot]);
    json(['ok' => true, 'id' => $id, 'slug' => $slug, 'title' => $title, 'keyword' => $seoTerm, 'scheduled_for' => $slot]);
}

/**
 * GET /api/ai/queue-next — fetch the next queued topic for external generation.
 *
 * The shared host cannot reliably reach the NVIDIA API, so generation happens
 * in GitHub Actions (which can). This endpoint hands out the next topic and
 * marks it 'in_progress' so concurrent runs don't double-claim it.
 */
function aiQueueNext(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    // Reset stale 'in_progress' (a crashed run shouldn't block the queue forever).
    // Since 2026-11-22 a reset also costs the topic an attempt: with the
    // template fallback gone, a topic whose generation keeps failing would
    // otherwise sit at the head of the queue forever. Three strikes and it
    // is marked 'failed' like every other path.
    db()->exec("UPDATE blog_queue SET status = 'failed', attempts = attempts + 1 WHERE status = 'in_progress' AND attempts >= 2");
    db()->exec("UPDATE blog_queue SET status = 'queued', attempts = attempts + 1 WHERE status = 'in_progress' AND attempts < 2");

    $row = db()->query(
        "SELECT * FROM blog_queue WHERE status = 'queued' ORDER BY position ASC LIMIT 1"
    )->fetch();
    if (!$row) {
        json(['ok' => false, 'reason' => 'queue_empty']);
    }

    db()->prepare("UPDATE blog_queue SET status = 'in_progress' WHERE id = ?")
        ->execute([(string)$row['id']]);

    json(['ok' => true, 'topic' => [
        'id' => (string)$row['id'],
        'topic' => (string)$row['topic'],
        'angle' => (string)($row['angle'] ?? ''),
        'category' => (string)($row['category'] ?? 'Guidance'),
        'keyword' => (string)$row['keyword'],
    ]]);
}

/**
 * POST /api/ai/queue-save — save a pre-generated post as scheduled.
 *
 * Body: { topic_id, post: { title, excerpt, category, readTime, body: [{t, x}] } }
 * Validates the shape, finds the next free fixed slot (09:00 / 15:00 / 21:00
 * UTC — morning / afternoon / night), inserts as 'scheduled', and
 * marks the topic 'done'. On validation failure the topic goes back to
 * 'queued' with attempts incremented.
 */
function aiQueueSave(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    $body = requestJson();
    $topicId = (string)($body['topic_id'] ?? '');
    $post = $body['post'] ?? null;
    if ($topicId === '' || !is_array($post)) {
        json(['ok' => false, 'reason' => 'bad_request'], 400);
    }

    $row = db()->prepare('SELECT * FROM blog_queue WHERE id = ? LIMIT 1');
    $row->execute([$topicId]);
    $topic = $row->fetch();
    if (!$topic) {
        json(['ok' => false, 'reason' => 'unknown_topic'], 404);
    }

    $release = function () use ($topicId, $topic): array {
        $attempts = (int)($topic['attempts'] ?? 0) + 1;
        $status = $attempts >= 3 ? 'failed' : 'queued';
        db()->prepare('UPDATE blog_queue SET status = ?, attempts = ? WHERE id = ?')
            ->execute([$status, $attempts, $topicId]);
        return ['attempts' => $attempts, 'will_retry' => $status === 'queued'];
    };

    $title = sanitizeText((string)($post['title'] ?? ''), 160);
    $excerpt = sanitizeText((string)($post['excerpt'] ?? ''), 300);
    $category = sanitizeText((string)($post['category'] ?? 'Guidance'), 40);
    $readTime = sanitizeText((string)($post['readTime'] ?? '5 min'), 16);
    $blocks = [];
    foreach ((array)($post['body'] ?? []) as $b) {
        if (!is_array($b)) continue;
        $norm = aiNormalizeBlock($b);
        if ($norm !== null) $blocks[] = $norm;
    }
    if ($title === '' || !$blocks) {
        $r = $release();
        json(['ok' => false, 'reason' => 'invalid_post', 'attempt' => $r['attempts'], 'will_retry' => $r['will_retry']]);
    }

    // Phase 1.3 duplicate guard (see aiQueueRun).
    if (blogScheduledTitleTaken($title)) {
        $r = $release();
        json(['ok' => false, 'reason' => 'duplicate_scheduled_title', 'attempt' => $r['attempts'], 'will_retry' => $r['will_retry']]);
    }

    // Quality gate (2026-11-22): never store a short or templated post,
    // whatever produced it. The topic returns to the queue (or fails after
    // 3 attempts) instead of the blog gaining another duplicate.
    if (!aiPassesQualityGate($blocks)) {
        $r = $release();
        json(['ok' => false, 'reason' => 'below_quality_gate',
              'words' => aiBodyWordCount($blocks),
              'template_hits' => aiTemplateHitCount($blocks),
              'attempt' => $r['attempts'], 'will_retry' => $r['will_retry']]);
    }

    // Next free slot: fixed daily slots at 09:00, 15:00, 21:00 UTC
    // (morning / afternoon / night). The workflow runs publish-due at
    // 09:15, 15:15 and 21:15 UTC, so each post goes live ~15 min after
    // its slot.
    //
    // Fill the EARLIEST free slot at/after now rather than blindly
    // appending after MAX(scheduled_for): if near-term slots were ever
    // lost (outage, cleanup), MAX+1 leaves a publishing gap of days or
    // weeks that never heals on its own. In steady state (no gaps) the
    // earliest free slot IS MAX+1, so behaviour is unchanged.
    // Publish slots per day are an admin setting (Admin → Settings → Blog):
    // 1 → morning only, 2 → morning + night, 3 → morning/afternoon/night.
    // The workflow runs publish-due at 09:15/15:15/21:15 UTC, so these are
    // the only hours that publish promptly.
    $slotHours = [1 => [9], 2 => [9, 21], 3 => [9, 15, 21]][siteSettingInt('blog_posts_per_day', 3, 1, 3)];

    $slot = null;
    try {
        $takenRows = db()->query(
            "SELECT DISTINCT scheduled_for FROM blog_posts
              WHERE status = 'scheduled' AND scheduled_for > UTC_TIMESTAMP()"
        )->fetchAll(PDO::FETCH_COLUMN);
        $taken = [];
        foreach ($takenRows as $t) {
            $taken[substr((string)$t, 0, 16)] = true; // 'Y-m-d H:i'
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $midnight = (clone $now)->setTime(0, 0, 0);
        for ($d = 0; $d < 120 && $slot === null; $d++) {
            foreach ($slotHours as $h) {
                $cand = (clone $midnight)->modify('+' . $d . ' days')->setTime($h, 0, 0);
                if ($cand <= $now) {
                    continue;
                }
                if (!isset($taken[$cand->format('Y-m-d H:i')])) {
                    $slot = $cand->format('Y-m-d H:i:s');
                    break;
                }
            }
        }
    } catch (Throwable $e) {
        $slot = null;
    }
    if ($slot === null) {
        // Fallback: previous MAX(scheduled_for)+1 behaviour.
        $last = db()->query(
            "SELECT GREATEST(
                COALESCE(MAX(scheduled_for), '1970-01-01'),
                COALESCE(MAX(published_at), '1970-01-01')
            ) AS last_day FROM blog_posts WHERE status IN ('scheduled','published')"
        )->fetch();
        $cursor = new DateTimeImmutable($last['last_day'] ?? '1970-01-01', new DateTimeZone('UTC'));
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($cursor < $now) {
            $cursor = $now;
        }
        foreach ($slotHours as $h) {
            $cand = (clone $cursor)->setTime($h, 0, 0);
            if ($cand > $cursor) {
                $slot = $cand->format('Y-m-d H:i:s');
                break;
            }
        }
    }
    if ($slot === null) {
        $slot = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+1 day')->setTime(9, 0, 0)->format('Y-m-d H:i:s');
    }

    $id = uuid();
    $slug = aiSlugify($title);
    try {
        $chk = db()->prepare('SELECT id FROM blog_posts WHERE slug = ? LIMIT 1');
        $chk->execute([$slug]);
        if ($chk->fetch()) $slug .= '-' . substr($id, 0, 8);
    } catch (Throwable) {
    }

    db()->prepare(
        'INSERT INTO blog_posts
            (id, slug, title, excerpt, category, read_time, body, status, scheduled_for,
             published_at, author_email, image_url, created_at, updated_at)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())'
    )->execute([
        $id, $slug, $title, $excerpt, $category, aiComputeReadTime($blocks),
        json_encode($blocks, JSON_UNESCAPED_UNICODE),
        'scheduled', $slot, null, 'queue@shiarishta.com',
        isset($post['image_url']) ? sanitizeText((string)$post['image_url'], 500) : null,
    ]);

    db()->prepare("UPDATE blog_queue SET status = 'done' WHERE id = ?")->execute([$topicId]);
    auditLog('post.queue_generated', 'blog_post', $id, [
        'slug' => $slug, 'keyword' => (string)$topic['keyword'], 'scheduled_for' => $slot, 'via' => 'actions',
    ]);
    json(['ok' => true, 'id' => $id, 'slug' => $slug, 'title' => $title, 'scheduled_for' => $slot]);
}

/**
 * POST /api/ai/queue-update — replace an existing post's content by slug.
 *
 * Service-key auth (same X-Blog-Cron-Key as queue-save). Body:
 * { slug, post: { title, excerpt, category, body: [{t, x}] } }.
 * Built for the 2026-11-22 blog rewrite program: the admin session route
 * (PUT /api/ai/posts/:id) is the interactive path, but batch-applying 117
 * verified rewrites needs the same service-key route the generator uses.
 * Only content fields change — slug, status, schedule and dates are kept,
 * so a published post stays published at the same URL. The quality gate
 * applies here too: a rewrite below the gate is refused, never stored.
 */
function aiQueueUpdate(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    $body = requestJson();
    $slug = sanitizeText((string)($body['slug'] ?? ''), 200);
    $post = $body['post'] ?? null;
    if ($slug === '' || !is_array($post)) {
        json(['ok' => false, 'reason' => 'bad_request'], 400);
    }

    $stmt = db()->prepare('SELECT id, status FROM blog_posts WHERE slug = ? LIMIT 1');
    $stmt->execute([$slug]);
    $existing = $stmt->fetch();
    if (!$existing) {
        json(['ok' => false, 'reason' => 'unknown_slug'], 404);
    }

    $title = sanitizeText((string)($post['title'] ?? ''), 160);
    $excerpt = sanitizeText((string)($post['excerpt'] ?? ''), 300);
    $category = sanitizeText((string)($post['category'] ?? 'Guidance'), 40);
    $blocks = [];
    foreach ((array)($post['body'] ?? []) as $b) {
        if (!is_array($b)) continue;
        $norm = aiNormalizeBlock($b);
        if ($norm !== null) $blocks[] = $norm;
    }
    if ($title === '' || !$blocks) {
        json(['ok' => false, 'reason' => 'invalid_post'], 400);
    }
    if (!aiPassesQualityGate($blocks)) {
        json(['ok' => false, 'reason' => 'below_quality_gate',
              'words' => aiBodyWordCount($blocks),
              'template_hits' => aiTemplateHitCount($blocks)], 422);
    }

    db()->prepare(
        'UPDATE blog_posts SET title = ?, excerpt = ?, category = ?, read_time = ?,
                body = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?'
    )->execute([
        $title, $excerpt, $category, aiComputeReadTime($blocks),
        json_encode($blocks, JSON_UNESCAPED_UNICODE), (string)$existing['id'],
    ]);
    auditLog('post.queue_updated', 'blog_post', (string)$existing['id'], [
        'slug' => $slug, 'words' => aiBodyWordCount($blocks), 'via' => 'actions',
    ]);
    json(['ok' => true, 'slug' => $slug, 'status' => (string)$existing['status'],
          'words' => aiBodyWordCount($blocks)]);
}

/**
 * POST /api/ai/hold-templates — unpublish scheduled template posts.
 *
 * Service-key auth. The retired fallback template also filled the
 * scheduled queue (up to 90 posts waiting their slot). Any SCHEDULED post
 * whose body carries at least two of the template's signature phrases and
 * is under 250 words is unmistakably a fallback product: it is flipped to
 * 'draft' (held, reviewable in admin, never deleted) so it can never
 * publish. Published posts are NOT touched here — those are being
 * rewritten through aiQueueUpdate().
 */
function aiHoldTemplates(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    $held = [];
    $rows = db()->query(
        "SELECT id, slug, body FROM blog_posts WHERE status = 'scheduled'"
    )->fetchAll();
    foreach ($rows as $r) {
        $blocks = json_decode((string)($r['body'] ?? ''), true);
        if (!is_array($blocks)) continue;
        if (aiTemplateHitCount($blocks) >= 2 && aiBodyWordCount($blocks) < 250) {
            db()->prepare(
                "UPDATE blog_posts SET status = 'draft', updated_at = UTC_TIMESTAMP() WHERE id = ?"
            )->execute([(string)$r['id']]);
            $held[] = (string)$r['slug'];
        }
    }
    auditLog('post.templates_held', 'blog_post', '', ['count' => count($held)]);
    json(['ok' => true, 'held' => count($held), 'slugs' => $held]);
}

/**
 * POST /api/ai/publish-due — flip scheduled posts whose time has arrived.
 *
 * Service-key authed. Finds all blog_posts with status='scheduled' and
 * scheduled_for <= now, flips them to 'published' and stamps published_at.
 * This is the "automatic publishing" — without it, scheduled posts sit in
 * limbo forever and never appear on the public blog.
 */
function aiPublishDue(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    $stmt = db()->prepare(
        "SELECT id, slug, title FROM blog_posts
          WHERE status = 'scheduled' AND scheduled_for <= UTC_TIMESTAMP()"
    );
    $stmt->execute();
    $due = $stmt->fetchAll();

    $published = [];
    foreach ($due as $row) {
        $id = (string)$row['id'];
        db()->prepare(
            "UPDATE blog_posts SET status = 'published', published_at = UTC_TIMESTAMP()
              WHERE id = ? AND status = 'scheduled'"
        )->execute([$id]);
        auditLog('post.auto_published', 'blog_post', $id, ['slug' => (string)$row['slug']]);
        $published[] = (string)$row['title'];
    }

    json(['ok' => true, 'published_count' => count($published), 'titles' => $published]);
}

/**
 * GET /api/ai/scheduled-count — how many posts are awaiting their slot.
 *
 * Service-key authed. The daily workflow tops up to 90 scheduled posts
 * (30 days × 3 posts/day).
 */
function aiScheduledCount(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    // Phase 1.3: the scheduled count comes from the ONE blogCounts()
    // query every surface uses — this endpoint no longer counts its own.
    $counts = blogCounts();
    $n = $counts['scheduled'];
    // Queue target is an admin setting (Admin → Settings → Blog); the
    // workflow tops up to whatever this endpoint reports.
    $target = siteSettingInt('blog_queue_target', 90, 0, 300);
    json(['ok' => true, 'scheduled' => $n, 'counts' => $counts, 'target' => $target, 'deficit' => max(0, $target - $n),
        // Duplicate-title guard (Phase 1.3): two scheduled posts may not
        // share a normalized title; offenders are surfaced, never silently
        // retitled or dropped — resolving one is a human admin action.
        'duplicateScheduledTitles' => blogScheduledDuplicateTitles()]);
}

/**
 * GET /api/ai/signup-stats — real signup counts for the 10/day KPI.
 *
 * Service-key authed (X-Blog-Cron-Key). Counts only real members: excludes
 * seeded synthetic profiles (seeded-%@shiarishta.com), QA/test accounts and admin accounts.
 * Aggregates only — no PII leaves the server.
 */
function aiSignupStats(): void
{
    $providedKey = $_SERVER['HTTP_X_BLOG_CRON_KEY'] ?? '';
    $wantKey = (string)($_ENV['BLOG_CRON_KEY'] ?? getenv('BLOG_CRON_KEY') ?? '');
    if ($wantKey === '' || !hash_equals($wantKey, (string)$providedKey)) {
        json(['error' => 'Unauthorized'], 401);
    }

    // Phase 1.1: the canonical real-member predicate (incl. the is_seeded
    // profile join the old users-only definition missed) and
    // America/New_York day bounds — the old CURDATE() version disagreed
    // with the admin panel between 00:00–05:00 EST every night. The KPI
    // target is panel-owned (Admin → Settings → Goals, signup_target).
    $w = realMemberPredicate();
    $join = realMemberJoin();
    $q = function (string $cond, array $params = []) use ($w, $join): int {
        $stmt = db()->prepare("SELECT COUNT(*) AS n FROM users u {$join} WHERE {$w} AND {$cond}");
        $stmt->execute($params);
        return (int)($stmt->fetch()['n'] ?? 0);
    };
    $ny = new DateTimeZone('America/New_York');
    $utc = new DateTimeZone('UTC');
    $asUtc = fn(DateTimeImmutable $d): string => $d->setTimezone($utc)->format('Y-m-d H:i:s');
    $todayNy = (new DateTimeImmutable('now', $ny))->setTime(0, 0, 0);
    $todayStart = $asUtc($todayNy);
    $tomorrowStart = $asUtc($todayNy->modify('+1 day'));
    $yesterdayStart = $asUtc($todayNy->modify('-1 day'));
    $nowUtc = $asUtc(new DateTimeImmutable('now', $ny));

    json(['ok' => true, 'kpi_target' => siteSettingInt('signup_target', 10, 1, 50), 'signups' => [
        'today' => $q('u.created_at >= ? AND u.created_at < ?', [$todayStart, $tomorrowStart]),
        'yesterday' => $q('u.created_at >= ? AND u.created_at < ?', [$yesterdayStart, $todayStart]),
        'last_7d' => $q('u.created_at >= DATE_SUB(?, INTERVAL 7 DAY)', [$nowUtc]),
        'last_30d' => $q('u.created_at >= DATE_SUB(?, INTERVAL 30 DAY)', [$nowUtc]),
        'total_real' => $q('1 = 1'),
    ]]);
}
