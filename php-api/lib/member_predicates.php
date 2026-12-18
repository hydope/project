<?php
/**
 * Phase 1 (2026-12-17) canonical helpers, split out of lib/db.php for the
 * same reason test_shell_patterns.php exists: lib/db.php declares
 * requestJson()/sanitizeText(), which every offline test harness stubs
 * itself, so requiring db.php from a probe is a fatal redeclare. These
 * helpers are pure string builders or call only db() (which harnesses
 * stub), so they live here and lib/db.php requires this file — the
 * production code and the tested code are the same bytes.
 */
declare(strict_types=1);

// ── Phase 1 (2026-12-17): ONE canonical definition of a "real member" ──────
// Every count on every surface — public stats, SSR headings, admin overview,
// analytics, SEO analytics, the AI signup KPI, the verification queue — must
// use these helpers instead of hand-rolling its own variant. Before this,
// the homepage counted seeded/demo/admin accounts while the admin panel
// counted real members only, so the same word ("members") meant two
// different numbers on two screens.
//
// Canonical predicate (aliases: users $u, profiles $p):
//   not an admin, not a test account, not a seeder email, profile not seeded.
function realMemberPredicate(string $u = 'u', string $p = 'p'): string
{
    return "{$u}.is_admin = 0 AND {$u}.is_test = 0 AND {$u}.email NOT LIKE 'seeded-%' AND COALESCE({$p}.is_seeded, 0) = 0";
}

/** The JOIN that pairs with realMemberPredicate() for the same aliases. */
function realMemberJoin(string $u = 'u', string $p = 'p'): string
{
    return "LEFT JOIN profiles {$p} ON {$p}.user_id = {$u}.id";
}

/**
 * EXISTS() form of the predicate for the OTHER side of a relationship
 * (message/interest/conversation partner), given that side's user-id
 * expression, e.g. realMemberExistsSql('c.user_a'). Rendered with fixed
 * inner aliases (ux/px) so it can nest inside any outer query.
 */
function realMemberExistsSql(string $userIdExpr): string
{
    return 'EXISTS (SELECT 1 FROM users ux LEFT JOIN profiles px ON px.user_id = ux.id WHERE ux.id = '
        . $userIdExpr . ' AND ' . realMemberPredicate('ux', 'px') . ')';
}

/**
 * The browse "unfinished" rule as a PHP predicate — the SAME rule the
 * browse SQL uses (routes/profiles.php): a profile is hidden from browse
 * only when city AND country AND bio AND about_family are ALL empty.
 * Completeness' `visible` flag and the public stats' `browsable` count
 * both call this so they can never drift from browse again.
 */
function profileIsUnfinished(array $row): bool
{
    return trim((string)($row['city'] ?? '')) === ''
        && trim((string)($row['country'] ?? '')) === ''
        && trim((string)($row['bio'] ?? '')) === ''
        && trim((string)($row['about_family'] ?? '')) === '';
}

/**
 * Phase 1.3: ONE blog count query. Dashboard "Live Posts", the Blog admin
 * tabs and the Settings queue card all read this — no surface caches or
 * computes its own number. Counts are by the status column only.
 */
function blogCounts(): array
{
    $out = ['published' => 0, 'scheduled' => 0, 'drafts' => 0];
    try {
        foreach (db()->query('SELECT status, COUNT(*) AS n FROM blog_posts GROUP BY status')->fetchAll() as $r) {
            $s = (string)($r['status'] ?? '');
            if ($s === 'published') $out['published'] = (int)$r['n'];
            elseif ($s === 'scheduled') $out['scheduled'] = (int)$r['n'];
            elseif ($s === 'draft') $out['drafts'] = (int)$r['n'];
        }
    } catch (Throwable) { /* table not migrated yet — zeros, never a 500 */ }
    return $out;
}

/**
 * Phase 1.3 guard: scheduled blog posts whose normalized title duplicates
 * another scheduled post. The queue must never hold two scheduled posts
 * with the same title (the "Are Shia matrimonial sites safe?" duplicate).
 * Returns a list of ['title' => …, 'count' => n, 'ids' => […]] for the
 * admin-visible warning; resolving a live duplicate (retitle/drop) stays
 * a human admin action.
 */
function blogScheduledDuplicateTitles(): array
{
    $out = [];
    try {
        $rows = db()->query(
            "SELECT id, title FROM blog_posts WHERE status = 'scheduled' ORDER BY created_at ASC"
        )->fetchAll();
        $byKey = [];
        foreach ($rows as $r) {
            $key = mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)($r['title'] ?? ''))));
            if ($key === '') continue;
            $byKey[$key]['title'] = (string)$r['title'];
            $byKey[$key]['ids'][] = (string)$r['id'];
        }
        foreach ($byKey as $g) {
            if (count($g['ids']) > 1) $out[] = ['title' => $g['title'], 'count' => count($g['ids']), 'ids' => $g['ids']];
        }
    } catch (Throwable) { /* advisory only */ }
    return $out;
}

/** Normalized blog title key for the duplicate guard. */
function blogTitleKey(string $title): string
{
    return mb_strtolower(trim(preg_replace('/\s+/', ' ', $title)));
}

/** True when a DIFFERENT scheduled post already holds this normalized title. */
function blogScheduledTitleTaken(string $title, ?string $excludeId = null): bool
{
    $key = blogTitleKey($title);
    if ($key === '') return false;
    try {
        $stmt = db()->prepare("SELECT id, title FROM blog_posts WHERE status = 'scheduled'");
        $stmt->execute();
        foreach ($stmt->fetchAll() as $r) {
            if ($excludeId !== null && (string)$r['id'] === $excludeId) continue;
            if (blogTitleKey((string)$r['title']) === $key) return true;
        }
    } catch (Throwable) { /* guard is best-effort on an unmigrated DB */ }
    return false;
}

/**
 * Phase 1.2: ONE verification count function. Every "verified" number —
 * Verify Accounts, the dashboard, ID Verifications, Analytics — derives
 * from these named sub-counts over REAL members (canonical predicate):
 *   emailVerified  — users.email_verified = 1
 *   photoVerified  — distinct real members with an approved 'selfie' row
 *   idVerified     — distinct real members with an approved 'id_document' row
 *   documentVerified — distinct real members with either approved document
 * No bare "Verified" number exists any more; surfaces must pick a label.
 */
function verificationCounts(): array
{
    $out = ['emailVerified' => 0, 'photoVerified' => 0, 'idVerified' => 0, 'documentVerified' => 0];
    try {
        $row = db()->query(
            'SELECT COUNT(*) AS n FROM users u ' . realMemberJoin() . ' WHERE ' . realMemberPredicate() . ' AND u.email_verified = 1'
        )->fetch();
        $out['emailVerified'] = (int)($row['n'] ?? 0);
    } catch (Throwable) { /* degrade to zero */ }
    try {
        $stmt = db()->query(
            "SELECT v.kind AS kind, COUNT(DISTINCT v.user_id) AS n
               FROM verifications v
               JOIN users u ON u.id = v.user_id
               " . realMemberJoin() . "
              WHERE v.status = 'approved' AND v.kind IN ('selfie', 'id_document') AND " . realMemberPredicate() . "
              GROUP BY v.kind"
        );
        foreach ($stmt->fetchAll() as $r) {
            if ($r['kind'] === 'selfie') $out['photoVerified'] = (int)$r['n'];
            if ($r['kind'] === 'id_document') $out['idVerified'] = (int)$r['n'];
        }
        $out['documentVerified'] = $out['photoVerified'] + $out['idVerified'];
        // Distinct-any needs its own count (a member can hold both kinds).
        $row = db()->query(
            "SELECT COUNT(DISTINCT v.user_id) AS n
               FROM verifications v
               JOIN users u ON u.id = v.user_id
               " . realMemberJoin() . "
              WHERE v.status = 'approved' AND v.kind IN ('selfie', 'id_document') AND " . realMemberPredicate()
        )->fetch();
        $out['documentVerified'] = (int)($row['n'] ?? 0);
    } catch (Throwable) { /* verifications table not migrated yet */ }
    return $out;
}

/** Phase 1.4: the completeness formula, published for Admin → Settings → Matching. */
function completenessFormulaText(): string
{
    return 'Profile completeness (server-computed, the only number shown anywhere): '
        . 'verified email 20, city + country 20, bio (or about-family) 20, photo 10, '
        . 'profile depth (at least 3 of education field / institution / employer / residency / build / hobbies / convert status) 15, '
        . 'partner preferences 15 — total 100. A member with no photo and no bio can score at most 70.';
}

