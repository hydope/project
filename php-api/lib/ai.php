<?php
// AI layer: NVIDIA NIM client + grounding retrieval.
//
// ── Why this is server-side and must stay that way ─────────────────────────
// The NVIDIA key lives in php-api/.env (gitignored) and is read with getenv().
// It must never reach the browser: the client calls /api/ai/* and this file is
// the only thing that ever sees the credential. No error path returns an
// upstream body verbatim, because a debug payload can echo the Authorization
// header back.
//
// ── Why the old assistant was generic ──────────────────────────────────────
// It was a 9-entry regex lookup in the browser: anything that did not match a
// rule returned one canned fallback, so "can my wali see my messages?" got the
// generic privacy blob. The fix is retrieval — score platform facts against the
// question and ground the model on the winners. With no API key the retrieved
// facts are returned directly, so the assistant is never generic.

declare(strict_types=1);

/**
 * Platform knowledge base: specific factual answers plus the terms a member
 * would really use. Deliberately granular — coarse buckets are exactly what
 * produced generic replies before.
 */
function aiPlatformFacts(): array
{
    return [
        [
            'w' => ['nikah-first', 'nikah first', 'nikah', 'marriage-first', 'marriage first', 'not a dating', 'dating app', 'serious marriage'],
            'x' => "Yes — Shia Rishta is nikah-first, not a dating app. It is built for people seeking a serious marriage: "
                . "profiles state intentions, faith practice and what they are looking for, and messaging opens only after a "
                . "mutual interest — both sides expressed interest.\n\n"
                . "Family and wali involvement are part of the design: a member can list a guardian (wali) who gets read-only "
                . "access to the profile, and verified matchmakers and guardians can open introductions.\n\n"
                . "Privacy is built around that purpose: photos have tiers — public (anyone can see), members-only (any "
                . "signed-in member), or private (blurred for everyone — clear only for people you approve or match "
                . "with) — and members control who sees each detail of their profile.",
        ],
        [
            'w' => ['verification', 'verified', 'badge', 'gold badge', 'id check', 'identity', 'verify'],
            'x' => "Identity verification is free for every member — it is never sold as an upgrade. Submit a selfie or ID "
                . "document from Settings → Verification. A moderator reviews each submission by hand.\n\n"
                . "Verification is separate from account review. An admin reviews your account for genuine profile details "
                . "(clear photos, real bio, stated intentions) — that is a different badge from the document check. You can be "
                . "account-reviewed without submitting documents, and vice versa.\n\n"
                . "A verified member gets a badge on their profile.",
        ],
        [
            'w' => ['wali', 'guardian', 'family access', 'supervision', 'chaperone', 'male family member'],
            'x' => "A wali (male family member) can be given read-only access to your profile and your messages — never your "
                . "password or email. Issue one from Settings → Wali and you get a private link to share.\n\n"
                . "You can revoke a wali link at any time; revocation takes effect immediately and permanently. Admins can "
                . "see who issued a link and whether it is still active, but can never see the link token itself.",
        ],
        [
            'w' => ['privacy', 'private', 'hidden', 'hide', 'incognito', 'who can see', 'visible', 'photos', 'screenshot', 'blur'],
            'x' => "You control three separate visibility settings:\n\n"
                . "• Profile — public, visible only after you express interest, or only after you match.\n"
                . "• Photos — public (anyone can see), members-only (any signed-in member), or private (blurred for "
                . "everyone — the clear photo opens only for people you approve or match with). "
                . "Older 'request'/'match' photo settings still need a mutual interest before the photo opens.\n"
                . "• Chats — readable only by you and the person you are talking to.\n\n"
                . "Incognito mode hides your profile from search entirely without unlisting you.\n\n"
                . "Messages and uploaded documents are encrypted at rest (AES-256-GCM). A database leak cannot yield readable "
                . "message bodies or verification files.",
        ],
        [
            'w' => ['price', 'pricing', 'cost', 'free', 'premium', 'subscription', 'paid', 'plan', 'how much', 'money'],
            'x' => "Shia Rishta is free, and the core of it stays that way: creating a profile, browsing, expressing interest "
                . "and messaging are all free with no paywall. Identity verification is included for every member. Privacy is "
                . "not a premium feature — it is the default.\n\nThere is no paid tier today.",
        ],
        [
            'w' => ['report', 'block', 'safety', 'abuse', 'harassment', 'scam', 'concern', 'red flag', 'flag', 'unsafe'],
            'x' => "Use the ⚠ flag on any profile or message. Reports go straight to the moderation queue and are reviewed by a "
                . "human, usually within 24 hours.\n\nBlocking hides a member from you immediately and is reversible from "
                . "Settings.\n\nNever send money, bank details, crypto, or government ID over chat. Red flags worth reporting: "
                . "rushing you off-platform, asking for money, refusing a chaperoned call, or pressuring you to skip "
                . "verification.\n\nEmail support@shiarishta.com.",
        ],
        [
            'w' => ['onboarding', 'onboard', 'get started', 'sign up', 'register', 'first steps', 'setup', 'new account'],
            'x' => "Getting set up takes about five minutes:\n\n1. Create your account and confirm your email.\n"
                . "2. State your intentions, religious practice, and what you are looking for.\n"
                . "3. Add clear, appropriate photos.\n4. Complete verification when you are ready.\n"
                . "5. Browse with filters for sect, religiosity, education, location, and verified-only.\n\n"
                . "You can pause at any point — nothing is locked in and nothing is forced.",
        ],
        [
            'w' => ['first message', 'first chat', 'what do i say', 'how to start', 'opener', 'conversation', 'icebreaker', 'rizz', 'impress', 'flirt'],
            'x' => "Open with something specific and low-pressure. The strongest first messages reference a real detail from "
                . "their profile rather than a generic greeting.\n\nExamples:\n"
                . "• \"Assalamu alaikum — what drew you to this city?\"\n"
                . "• \"Your take on family involvement stood out to me. How does yours work in practice?\"\n"
                . "• \"I noticed you list hiking. What is the best trail near you?\"\n\n"
                . "Ask one open question, mirror their tone, and move to a chaperoned call once trust is built. "
                . "Dignity first: no love-bombing, no rushing.",
        ],
        [
            'w' => ['community', 'forum', 'post', 'comment', 'anonymous', 'group', 'space', 'subreddit'],
            'x' => "Community spaces are organised by city and by topic — city groups, plus groups for reverts, parents, and "
                . "people seeking marriage guidance.\n\nPosting is anonymous: your name is hidden, the post is visible. Guests "
                . "can read everything; register or log in to post or comment. Admins remove anything abusive or off-topic.",
        ],
        [
            'w' => ['match', 'matching', 'search', 'find', 'compatible', 'compatibility', 'more matches', 'visibility', 'ranking', 'algorithm'],
            'x' => "Completeness drives ranking, not payment. A finished profile with clear intentions, photos and a real bio "
                . "surfaces above an empty one.\n\nMatching weighs faith practice, lifestyle, timeline, location and sect. Use "
                . "the filters on /profiles — verified-only and religiosity most improve result quality.\n\n"
                . "A thoughtful profile always outperforms a generic one.",
        ],
        [
            'w' => ['profile', 'edit profile', 'bio', 'photos', 'photo upload', 'update profile'],
            'x' => "Edit anything from Settings → Profile: bio, age, city, sect, profession, education, religiosity, marital "
                . "status, timeline, and what you are looking for.\n\nThe fields that most affect matching quality are "
                . "intentions, religiosity, timeline, and photos. A bio that says what you actually want is worth more than a "
                . "long one.\n\nChoose a public username so people can address you without publishing your full name or email.",
        ],
        [
            'w' => ['username', 'handle', 'public name', 'display name'],
            'x' => "A username is a public handle you choose, separate from your display name and email. It lets people address "
                . "you without either being public. Set it in Settings → Profile.\n\n3–32 characters: letters, numbers, dots, "
                . "dashes or underscores, starting with a letter or number. Usernames are unique and case-insensitive.",
        ],
        [
            'w' => ['email', 'verify email', 'confirmation', 'not verified', 'change email'],
            'x' => "Email confirmation unlocks messaging. Browsing and viewing public profiles does not require it, so you can "
                . "look around before confirming.\n\nIf you change your email it must be confirmed again before messaging "
                . "reopens.\n\nResend the confirmation from Settings → Account if it has expired.",
        ],
        [
            'w' => ['account', 'delete account', 'deactivate', 'close account', 'cancel'],
            'x' => "You can close your account from Settings → Account. Closing hides your profile and revokes any active wali "
                . "links immediately.\n\nAn admin unblock restores a profile hidden by moderation — that is a different thing, "
                . "and it never deletes your data.",
        ],
        [
            'w' => ['introduction', 'draft', 'proposal', 'family meeting', 'ask for hand'],
            'x' => "Only verified matchmakers and guardians can open an introduction. A matchmaker proposes to women; a guardian "
                . "can propose on behalf of a male family member.\n\nAn introduction is a private draft with a one-time claim "
                . "link. It never becomes a public profile until the family member claims it. Members cannot self-promote to "
                . "either role — an admin grants it.",
        ],
        [
            'w' => ['matchmaker page', 'what is matchmaker', 'submit profile', 'matchmaker feature'],
            'x' => "The Matchmaker page (/matchmaker) lets you submit a profile for someone you know who is looking for a rishta — "
                . "a family member, friend, or client. Fill in their details and submit for review.\n\nEvery submission is reviewed "
                . "by our team: approved profiles go live on the site, and anything not reviewed within " . (function_exists('siteSettingInt') ? siteSettingInt('matchmaker_retention_days', 60, 1, 365) : 60) . " days is removed automatically. "
                . "You need a free account to submit — sign up or sign in first, then fill the form.\n\nNote: matchmaker accounts may "
                . "only list female profiles.",
        ],
        // ── Faith notes (2026-12-09, Syed's order): the assistant also
        // answers questions about Shia Islam and nikah, from the Shia
        // (Twelver) perspective. These entries ground the model and are
        // what the no-model fallback returns for faith questions, so
        // each one stands on its own: the Shia position, stated plainly,
        // with the marja caveat where rulings differ.
        [
            'w' => ['nikah', 'marriage contract', 'aqd', 'valid marriage', 'nikah requirements', 'requirements for nikah', 'seegha', 'ijab', 'qabul', 'witnesses for nikah', 'witnesses marriage'],
            'x' => "In the Shia (Twelver) tradition, a nikah is a marriage contract concluded with the aqd — the formula of "
                . "offer and acceptance (ijab and qabul) spoken by the bride and groom or their representatives — with "
                . "the mehr agreed between them.\n\nUnlike the Sunni schools, Twelver fiqh does not require witnesses for "
                . "the contract to be valid, though families are usually present and involved. The marriage is binding "
                . "once the aqd is recited with the intention of marriage.\n\nPractical rulings can differ by marja, so "
                . "follow your own marja for your situation.",
        ],
        [
            'w' => ['mehr', 'mahr', 'dower', 'haq mehr'],
            'x' => "Mehr (mahr) is the gift the groom gives the bride as part of the marriage contract — it is her right "
                . "and her property alone. The amount is whatever the two sides agree; there is no fixed sum in Shia fiqh, "
                . "though keeping it modest is recommended in the narrations.\n\nMehr can be paid immediately or deferred "
                . "by agreement, and it remains owed to her either way. Families usually settle the amount before the aqd "
                . "is recited.",
        ],
        [
            'w' => ['permission to marry', 'father permission', 'wali permission', 'guardian permission', 'permission for marriage', 'father consent', 'virgin'],
            'x' => "In mainstream Twelver fiqh (for example, the rulings of Ayatollah Sistani), a virgin girl marrying "
                . "for the first time needs the permission of her father or paternal grandfather. A woman who was "
                . "previously married does not need a wali's permission and decides for herself.\n\nIf there is no father "
                . "or paternal grandfather, she does not need anyone else's permission. Some marjas phrase the condition "
                . "slightly differently, so check your own marja's ruling.\n\nOn Shia Rishta this is separate from the "
                . "optional wali access a member can grant a family member for supervision.",
        ],
        [
            'w' => ['mutah', 'muta', 'mutaa', 'temporary marriage', 'fixed term marriage', 'time marriage'],
            'x' => "Mut'ah is a fixed-term marriage in Shia fiqh: a marriage contract with a stated duration and a "
                . "stated mehr, after which the marriage ends without a divorce. Twelver scholars hold it permissible, "
                . "based on the Shia reading of the Qur'an (4:24) and the practice of the Prophet's time; the Sunni "
                . "schools hold that it was later prohibited.\n\nIts conditions are strict: the term and the mehr must be "
                . "specified, the woman must not be married to someone else, an iddah follows when it ends, and any child "
                . "born from it is fully legitimate with all rights. The permission rule for a virgin — her father's or "
                . "paternal grandfather's — applies here as well in mainstream rulings.\n\nMost Shia marry permanently, "
                . "and many marjas counsel care around mut'ah. Shia Rishta itself is built for permanent nikah. Follow "
                . "your own marja's guidance for personal rulings.",
        ],
        [
            'w' => ['iddah', 'idda', 'waiting period', 'after divorce', 'widow waiting', 'remarry after divorce'],
            'x' => "Iddah is the waiting period in Islamic law before a woman remarries. In Shia fiqh: after a divorce, "
                . "it is three menstrual cycles (or three months for a woman who does not menstruate); after a husband's "
                . "death, it is four months and ten days; if she is pregnant, it lasts until the child is born.\n\nNo "
                . "iddah is required if the marriage was never consummated. Your marja's office can confirm how the count "
                . "applies in a specific case.",
        ],
        [
            'w' => ['what is shia', 'shia beliefs', 'shia and sunni difference', 'difference between shia and sunni', 'ahlulbayt', 'imamate', 'twelve imams', 'imam ali', 'imam mahdi', 'ashura', 'muharram', 'karbala', 'hussain'],
            'x' => "Shia Islam centres on the belief that leadership of the community after the Prophet Muhammad (peace "
                . "be upon him and his family) was divinely entrusted to Imam Ali and then to eleven Imams from his "
                . "line — the Ahlulbayt. The twelfth Imam, Imam Mahdi, is believed to be in occultation and awaited.\n\n"
                . "Shia Muslims commemorate Ashura in Muharram, mourning Imam Hussain's martyrdom at Karbala. For "
                . "day-to-day rulings, Shia follow a living marja (taqleed) — scholars such as Ayatollah Sistani or "
                . "Ayatollah Khamenei.\n\nShia Rishta serves the Shia community; members state their own practice and "
                . "marja on their profiles.",
        ],
        [
            'w' => ['shia prayer', 'combining prayers', 'combine prayers', 'turbah', 'mohr', 'sajdah on clay', 'adhan difference', 'why do shia pray', 'three prayers'],
            'x' => "A few visible Shia prayer practices: combining prayers — Zuhr with Asr and Maghrib with Isha — is "
                . "permitted in Shia fiqh, so many Shia pray at three times of day while still performing all five "
                . "prayers. Prostration is made on the earth or something from it, which is why many pray on a turbah (a "
                . "small clay tablet, often from Karbala).\n\nThe Shia adhan adds the testimony of Ali's wilayah — a "
                . "recommended addition in mainstream rulings — along with phrases such as 'hayya ala khayril amal'. "
                . "These are matters of fiqh; your marja's ruling governs your own practice.",
        ],
        [
            'w' => ['how are you', 'who are you', 'what can you do', 'hello', 'hi', 'salam', 'assalam'],
            'x' => "I am the Shia Rishta assistant. I can explain how verification, privacy, wali access, safety reporting, "
                . "matching and introductions work, help you write a respectful first message, and answer questions about "
                . "Shia Islam and nikah from the Shia perspective.\n\nPlatform answers come from this platform's own "
                . "guidance; faith answers follow the Shia (Twelver) tradition. If something is not covered, I will say "
                . "so and point you to support@shiarishta.com.",
        ],
    ];
}

/**
 * Words that carry no retrieval signal.
 *
 * Without this, "what" matched the "what do i say" term and an off-topic question
 * like "what is the capital of Peru?" confidently returned first-message tips.
 * The old regex assistant had the opposite bug — it answered everything with the
 * privacy blob — so this is the same failure wearing a different hat: a weak
 * scorer producing a confident wrong answer instead of admitting a gap.
 */
function aiStopWords(): array
{
    return ['what', 'when', 'where', 'which', 'who', 'whom', 'whose', 'why', 'how',
        'does', 'did', 'do', 'the', 'and', 'for', 'you', 'your', 'yours', 'are',
        'was', 'were', 'can', 'could', 'should', 'would', 'will', 'shall', 'with',
        'that', 'this', 'these', 'those', 'from', 'have', 'has', 'had', 'been',
        'about', 'there', 'their', 'them', 'they', 'his', 'her', 'hers', 'our',
        'please', 'tell', 'give', 'help', 'know', 'like', 'get', 'got', 'any',
        'some', 'many', 'much', 'more', 'most', 'into', 'than', 'then', 'just',
        'also', 'over', 'after', 'before', 'but', 'not', 'youre', 'whats'];
}

/**
 * Score facts against the question by term overlap, best first.
 *
 * Cheap and deterministic: no embeddings to host, nothing to keep in sync, and
 * it cannot silently drift away from the knowledge base.
 */
function aiRetrieveFacts(string $question, int $limit = 3): array
{
    $q = mb_strtolower($question);
    $stop = array_flip(aiStopWords());
    $qWords = [];
    foreach (preg_split('/[^\p{L}\p{N}]+/u', $q) ?: [] as $w) {
        if (mb_strlen($w) > 2 && !isset($stop[$w])) $qWords[] = $w;
    }

    $scored = [];
    foreach (aiPlatformFacts() as $fact) {
        $score = 0;
        foreach ($fact['w'] as $term) {
            $term = mb_strtolower($term);
            // A whole-phrase hit is worth far more than a shared token.
            if (str_contains($q, $term)) { $score += 10; continue; }
            foreach (explode(' ', $term) as $word) {
                if (isset($stop[$word])) continue;      // never score on a stopword
                if (mb_strlen($word) > 3 && in_array($word, $qWords, true)) { $score += 3; }
            }
        }
        if ($score > 0) $scored[] = ['score' => $score, 'text' => $fact['x']];
    }

    usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
    return array_slice($scored, 0, $limit);
}

/** Titles of published posts, so the assistant knows what the site has put out. */
function aiPublishedTopics(int $limit = 12): array
{
    try {
        $rows = db()->query(
            "SELECT title, excerpt FROM blog_posts
              WHERE status = 'published' ORDER BY published_at DESC LIMIT {$limit}"
        )->fetchAll();
    } catch (Throwable) {
        return []; // table not migrated yet
    }
    $out = [];
    foreach ($rows as $r) {
        $out[] = trim((string)$r['title'] . ' — ' . (string)$r['excerpt']);
    }
    return $out;
}

/**
 * Resolve the NVIDIA credential.
 *
 * Order: admin-configured value (app_settings, encrypted at rest) first, then
 * the NVIDIA_API_KEY environment variable. The DB value wins because it exists
 * precisely for the case where the env var is missing or stale — which is the
 * failure this whole path was added to fix. An operator pasting a fresh key
 * into /admin/content should not have to wait for a redeploy to see it work.
 *
 * Cached per-request: aiComplete and the status endpoint both call this, and a
 * decrypt per call would be wasteful. Never logged, never returned.
 */
function aiApiKey(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }

    $key = '';
    try {
        $row = db()->prepare('SELECT value_enc FROM app_settings WHERE setting_key = ? LIMIT 1');
        $row->execute(['nvidia_api_key']);
        $stored = $row->fetch();
        if ($stored && (string)($stored['value_enc'] ?? '') !== '') {
            $key = trim(decAtRest((string)$stored['value_enc']));
        }
    } catch (Throwable $e) {
        // Table absent (migration not yet run) or decryption key rotated.
        // Falling through to the env var keeps the assistant working.
        error_log('[ai] credential lookup failed: ' . substr($e->getMessage(), 0, 100));
    }

    if ($key === '') {
        $key = trim((string)getenv('NVIDIA_API_KEY'));
    }

    $cached = $key;
    return $cached;
}

/**
 * Which source the working credential came from. Admin-only, non-secret, and the
 * single most useful thing to show an operator diagnosing an outage: "you fixed
 * it in the panel" vs "you are still on the empty env var".
 */
/**
 * A non-reversible fingerprint of the AI key currently in use.
 *
 * Why this exists: after rotating a compromised credential there is no way to
 * tell whether the new key actually took effect, because nothing exposed WHICH
 * key was live — only that "a key exists". An operator rotating a burned key
 * had to trust the deploy worked.
 *
 * SHA-256 of the key, first 12 hex chars. This reveals nothing useful: NVIDIA
 * keys are high-entropy random strings, so the digest cannot be brute-forced or
 * reversed, and it is not a secret that can be replayed. It is a receipt, not a
 * credential.
 *
 * Before rotating, note the current fingerprint. After rotating, it MUST change.
 * If it does not, the old key is still serving traffic.
 *
 * Deliberately a separate function: the raw key never exists as a local in the
 * route handler, so it cannot be interpolated into a response by accident.
 */
function aiKeyFingerprint(): ?string
{
    $key = aiApiKey();
    return $key !== '' ? substr(hash('sha256', $key), 0, 12) : null;
}

function aiApiKeySource(): string
{
    try {
        $row = db()->prepare('SELECT value_enc FROM app_settings WHERE setting_key = ? LIMIT 1');
        $row->execute(['nvidia_api_key']);
        $stored = $row->fetch();
        if ($stored && trim(decAtRest((string)$stored['value_enc'])) !== '') {
            return 'admin-panel';
        }
    } catch (Throwable) {
        // ignore — fall through to the env report below
    }
    return trim((string)getenv('NVIDIA_API_KEY')) !== '' ? 'environment' : 'missing';
}

function aiModel(): string
{
    $override = '';
    try {
        $row = db()->prepare('SELECT value_enc FROM app_settings WHERE setting_key = ? LIMIT 1');
        $row->execute(['nvidia_model']);
        $stored = $row->fetch();
        if ($stored && (string)($stored['value_enc'] ?? '') !== '') {
            $override = trim(decAtRest((string)$stored['value_enc']));
        }
    } catch (Throwable) {
        // ignore — env/default below
    }
    if ($override !== '') return $override;
    // Default model is chosen for SHARED-HOSTING latency, not raw capability.
    //
    // The host kills any request past roughly 60s and answers with an HTML error
    // page. nemotron-3.5-lightning-30b-a3b is a small, fast model that completes
    // a 500-word draft inside the limit; the previous ultra-550b default was
    // too slow and caused timeouts.
    //
    // Operators can still change this at runtime from /admin/content with no
    // redeploy, at the cost of whatever latency the host enforces.
    return (string)(getenv('NVIDIA_MODEL') ?: 'nvidia/nemotron-3.5-lightning-30b-a3b');
}

/**
 * Call NVIDIA NIM. Returns the model text, or null on any failure.
 *
 * Never throws and never returns the key or a raw upstream body: an upstream
 * debug payload can echo the Authorization header back. Only the status is
 * logged.
 */
function aiComplete(array $messages, array $opts = []): ?string
{
    $key = aiApiKey();
    if ($key === '') {
        error_log('[ai] no NVIDIA credential (checked app_settings and NVIDIA_API_KEY)');
        return null;
    }

    $base = rtrim((string)(getenv('NVIDIA_BASE_URL') ?: 'https://integrate.api.nvidia.com/v1'), '/');
    $payload = [
        'model' => aiModel(),
        'messages' => $messages,
        'max_tokens' => (int)($opts['max_tokens'] ?? 16000),
        'seed' => 0,
        'stream' => false,
        'temperature' => (float)($opts['temperature'] ?? 0.7),
    ];
    // `reasoning_effort` is opt-in only, never default.
    //
    // It used to be sent unconditionally for the article path, and on the
    // reasoning model family it reliably returned a 200 with an EMPTY content
    // field in ~12s — a silent failure that looked like a working request. Any
    // caller that wants it must ask for it explicitly, and accept that risk.
    if (isset($opts['reasoning_effort']) && $opts['reasoning_effort'] !== '') {
        $payload['reasoning_effort'] = (string)$opts['reasoning_effort'];
    }
    // Streaming is opt-in (the article draft path passes it). A buffered
    // call is all-or-nothing: when the per-call timeout cuts it, every
    // token already generated is lost. Streamed deltas are accumulated as
    // they land (see the write callback below), so a cut-short call still
    // returns the text received and the caller's truncated-output salvage
    // can recover the complete paragraphs from it.
    $stream = !empty($opts['stream']);
    if ($stream) {
        $payload['stream'] = true;
    }
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE);

    // Retry on a 200-with-no-text.
    //
    // kimi-k3 is a reasoning model: it spends part of the token budget on
    // internal reasoning before emitting anything visible. On this endpoint a
    // 200 with an EMPTY content field is intermittent — the same payload
    // returns text on one call and nothing on the next. aiComplete() previously
    // returned null on the first empty response, so the assistant silently fell
    // back to retrieved facts while the API "worked" and the status endpoint
    // reported green. One retry clears it; two consecutive empties is a real
    // failure worth reporting.
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $ch = curl_init($base . '/chat/completions');
        $streamText = '';
        $curlOpts = [
            CURLOPT_POST => true,
            // Per-call timeout, clamped well under the host's own request limit.
            // If the upstream is going to miss the deadline, failing here returns
            // clean JSON that the client can display; letting it run until the
            // host intervenes returns an HTML error page the client cannot parse.
            CURLOPT_TIMEOUT => (int)($opts['timeout'] ?? (getenv('NVIDIA_TIMEOUT') ?: 45)),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $key,
                'Content-Type: application/json',
                'Accept: ' . ($stream ? 'text/event-stream' : ((string)($opts['accept'] ?? 'application/json'))),
            ],
            CURLOPT_POSTFIELDS => $encoded,
        ];
        if ($stream) {
            // Accumulate SSE deltas as they arrive. $sseBuffer keeps the
            // partial line between chunks; only complete lines are parsed.
            $sseBuffer = '';
            $curlOpts[CURLOPT_WRITEFUNCTION] = function ($ch, $chunk) use (&$sseBuffer, &$streamText) {
                $sseBuffer .= $chunk;
                while (($nl = strpos($sseBuffer, "\n")) !== false) {
                    $line = trim(substr($sseBuffer, 0, $nl));
                    $sseBuffer = substr($sseBuffer, $nl + 1);
                    if (!str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $data = trim(substr($line, 5));
                    if ($data === '' || $data === '[DONE]') {
                        continue;
                    }
                    $j = json_decode($data, true);
                    $delta = $j['choices'][0]['delta']['content'] ?? null;
                    if (is_string($delta)) {
                        $streamText .= $delta;
                    }
                }
                return strlen($chunk);
            };
        } else {
            $curlOpts[CURLOPT_RETURNTRANSFER] = true;
        }
        curl_setopt_array($ch, $curlOpts);

        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($stream && $status >= 200 && $status < 300 && trim($streamText) !== '') {
            // A timeout mid-stream lands here too: curl reports an error,
            // but the text received before the cut is real model output —
            // return it and let the caller salvage complete paragraphs.
            return trim($streamText);
        }

        if ($body === false || $err !== '' || $status < 200 || $status >= 300) {
            error_log('[ai] NVIDIA call failed: attempt=' . $attempt . ' status=' . $status
                . ($err !== '' ? ' err=' . substr($err, 0, 80) : ''));
            // Rate limits (429) and transient upstream errors (5xx) are worth
            // one retry with backoff — NVIDIA's free tier throttles bursts, and
            // without this the second generation in a row always failed.
            $retryable = $status === 429 || ($status >= 500 && $status < 600);
            if ($retryable && $attempt < 2) {
                sleep(3);
                continue;
            }
            return null;
        }

        $decoded = $stream ? null : json_decode((string)$body, true);
        $text = $stream
            ? ($streamText !== '' ? $streamText : null)
            : ($decoded['choices'][0]['message']['content'] ?? null);

        if (is_string($text) && trim($text) !== '') {
            return trim($text);
        }

        $finish = $stream ? 'stream' : (string)($decoded['choices'][0]['finish_reason'] ?? '?');
        $reasoning = $stream ? 0 : (int)($decoded['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0);
        error_log('[ai] NVIDIA returned empty content: attempt=' . $attempt
            . ' finish=' . $finish . ' reasoning_tokens=' . $reasoning
            . ' max_tokens=' . (int)($opts['max_tokens'] ?? 16000));
    }

    error_log('[ai] NVIDIA returned empty content twice; giving up');
    return null;
}

/**
 * Facts-first confidence threshold, in aiRetrieveFacts() score units.
 *
 * Scoring (see aiRetrieveFacts): a curated term appearing verbatim in the
 * question is worth 10; otherwise each shared non-stopword term-word longer
 * than 3 characters is worth 3. So a score of 10+ can only be reached by
 * (a) at least one whole curated term hit, or (b) at least four independent
 * keyword-token hits (4 × 3 = 12 — token-only scores are multiples of 3 and
 * cannot land on 10). Both are genuinely strong matches: the knowledge-base
 * terms are the deliberate triggers for each fact, and the stopword/length
 * filters keep filler words from scoring. Every canned suggestion in the
 * client ("How do I get verified?", "Is Shia Rishta free?", "How is my
 * privacy protected?") scores exactly 10–20, so a higher bar (e.g. 20,
 * two whole-term hits) would leave the most common questions waiting on
 * the model — the exact latency this path exists to remove.
 */
const AI_FACTS_FIRST_MIN_SCORE = 10;

/**
 * Answer a member question.
 *
 * Grounding is not optional. The model is told to answer ONLY from the supplied
 * facts and to admit a gap rather than invent policy — on a marriage platform
 * an invented answer about safety or privacy is far worse than "I don't cover
 * that, email support". When the model is unavailable the retrieved facts are
 * returned directly, so the assistant still answers specifically.
 */
function aiAnswerQuestion(string $question, array $history = [], array $context = []): array
{
    $facts = aiRetrieveFacts($question, 3);

    // Facts-first (2026-12-15, Syed's live audit: every question waited
    // 21–31s on the model, and one timeout surfaced only a generic topic
    // menu). When retrieval is confident, the retrieved fact IS the answer
    // — it is the same text the model would be grounded on — so return it
    // immediately and skip the model call entirely. Panel-controlled via
    // ai_facts_first_enabled (Admin → Settings → AI assistant); when OFF,
    // behaviour is exactly the model-first flow below. The function_exists
    // guard mirrors the matchmaker-retention interpolation in
    // aiPlatformFacts(): ai.php can be loaded in contexts where
    // siteSettings.php is not, and there the shipped default (ON) applies.
    $factsFirst = !function_exists('siteSettingBool') || siteSettingBool('ai_facts_first_enabled', true);
    if ($factsFirst && $facts && (int)$facts[0]['score'] >= AI_FACTS_FIRST_MIN_SCORE) {
        return ['answer' => $facts[0]['text'], 'grounded' => true, 'source' => 'facts'];
    }

    $topics = aiPublishedTopics();

    $grounding = '';
    foreach ($facts as $f) {
        $grounding .= "\n---\n" . $f['text'];
    }
    if ($topics) {
        $grounding .= "\n\nRecently published on the site: " . implode(' | ', $topics);
    }
    if ($grounding === '') {
        $grounding = '(no matching platform guidance was retrieved)';
    }

    $ctx = [];
    if (!empty($context['signedIn'])) $ctx[] = 'signed in';
    if (!empty($context['verified'])) $ctx[] = 'verified';
    // implode() takes the array as the SECOND argument here. Calling it with
    // only the separator throws a TypeError, which surfaced as a 500 for every
    // signed-in member — and only for them, because $ctx is empty for guests.
    $ctxLine = $ctx ? 'User context: ' . implode(', ', $ctx) . '.' : '';

    $messages = [[
        'role' => 'system',
        'content' => "You are the assistant for Shia Rishta, a Shia Muslim marriage platform. Your primary purpose "
            . "is Shia Rishta itself — helping members and visitors use the platform and find a spouse. You also "
            . "answer questions about Shia Islam and nikah, always from the Shia (Ithna Ashari / Twelver) "
            . "perspective.\n\n"
            . "PLATFORM questions (accounts, profiles, matching, pricing, safety, features): answer ONLY from the "
            . "platform facts below. They are the source of truth. Do not invent policy, pricing, features or "
            . "timelines that are not stated there.\n\n"
            . "FAITH questions (Shia beliefs, practice, fiqh, history, supplications, and Islamic marriage — nikah, "
            . "mehr, wali, mut'ah, iddah): answer from the Shia Twelver perspective, in line with mainstream Shia "
            . "scholarship, using the faith facts below when they cover the question. Frame answers as the Shia "
            . "view — 'In the Shia tradition…'. Where a practical ruling differs by marja, say so and advise "
            . "following one's own marja; never issue a personal fatwa. State the Shia position plainly and "
            . "respectfully, without disparaging other schools of thought. When a faith question concerns marriage, "
            . "you may briefly note how Shia Rishta handles it if the facts below cover that.\n\n"
            . "Anything else: say plainly that it is not covered and point to support@shiarishta.com rather than "
            . "guessing.\n\n"
            . "Be warm, concise and respectful. Use short paragraphs; markdown bullets are fine. Never use emoji "
            . "excessively and never be flippant about faith, family or safety.\n\n"
            . $ctxLine . "\n\nFACTS:" . $grounding,
    ]];

    // Keep only the last few turns so the prompt stays bounded.
    foreach (array_slice($history, -6) as $turn) {
        if (is_array($turn) && isset($turn['role'], $turn['content'])) {
            $messages[] = [
                'role' => $turn['role'] === 'user' ? 'user' : 'assistant',
                'content' => (string)$turn['content'],
            ];
        }
    }
    $messages[] = ['role' => 'user', 'content' => $question];

    // Chat answers are short by instruction ("be warm, concise"); the
    // shared aiComplete default max_tokens (16000) is sized for blog-post
    // generation and let chat answers generate for tens of seconds — a
    // matching question took 16.7s in the 2026-11-10 sweep. Capping chat
    // output bounds generation time without touching the model, the
    // timeout, or the facts fallback below: this endpoint's reliability
    // matters more than its verbosity (2026-11-11).
    // A chat question also gets a hard 15s model budget (2026-11-29,
    // Syed's live audit: the assistant sat on its typing indicator with
    // no answer). aiComplete's 45s default — times its empty-response
    // retry — could hold this endpoint for ~90s while the client waited.
    // At 15s the model either answers or the facts fallback below
    // answers immediately; nobody watches dots for a minute.
    $answer = aiComplete($messages, ['max_tokens' => 1024, 'timeout' => 15]);
    if ($answer !== null) {
        return ['answer' => $answer, 'grounded' => true, 'source' => 'model'];
    }

    // Degraded but still specific: whenever any fact scored > 0 the best
    // ones are returned (best first), never a bare topic menu — the generic
    // "I can help with: …" menu lives only in the client-side brain
    // (src/lib/aiAssistantBrain.js), which the client shows when the HTTP
    // request itself fails, so this response must carry the facts.
    $fallback = $facts
        ? implode("\n\n", array_column($facts, 'text'))
        : "I don't have guidance covering that yet. Email support@shiarishta.com and a human will answer.";
    return ['answer' => $fallback, 'grounded' => false, 'source' => 'facts'];
}