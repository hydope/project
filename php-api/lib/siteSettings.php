<?php
// Site behaviour settings — values an admin can change from the portal
// (Admin → Settings) with NO code change and NO deploy. Stored in
// app_settings like the AI and scheduler settings, encrypted at rest.
//
// Why this exists (Syed's order, 2026-11-23): flipping the public profile
// listing order took a code change plus a ~35-minute deploy. Behaviour
// choices like that belong in the admin portal; code keeps only the
// default and the validation.

/** Raw decrypted value of one app_settings row, '' when unset/unreadable. */
function siteSettingRaw(string $key): string
{
    static $cache = [];
    if (array_key_exists($key, $cache)) return $cache[$key];
    try {
        $stmt = db()->prepare('SELECT value_enc FROM app_settings WHERE setting_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) return $cache[$key] = '';
        $raw = decAtRest($row['value_enc'] ?? null);
        return $cache[$key] = is_string($raw) ? trim($raw) : '';
    } catch (Throwable $e) {
        error_log('[site-settings] read failed: ' . substr($e->getMessage(), 0, 120));
        return $cache[$key] = '';
    }
}

/** Integer setting clamped to [$min, $max]; $default when unset/invalid. */
function siteSettingInt(string $key, int $default, int $min, int $max): int
{
    $raw = siteSettingRaw($key);
    if ($raw === '' || !is_numeric($raw)) return $default;
    return max($min, min($max, (int)$raw));
}

/** Boolean setting stored as '1'/'0'; $default when unset. */
function siteSettingBool(string $key, bool $default): bool
{
    $raw = siteSettingRaw($key);
    if ($raw === '') return $default;
    return $raw === '1' || strtolower($raw) === 'true';
}

/**
 * Public profile listing order.
 *   'latest'     — newest first, seeded profiles mixed in by recency
 *                  (Syed's order, 2026-11-23; the default).
 *   'real_first' — real members first, seeded after, newest-first within
 *                  each group (the 2026-10-12 order).
 * Anything unreadable or unrecognised falls back to 'latest'.
 */
function profileListingOrder(): string
{
    static $cached = null;
    if ($cached !== null) return $cached;
    $value = siteSettingRaw('profile_listing_order');
    $cached = ($value === 'real_first') ? 'real_first' : 'latest';
    return $cached;
}

/**
 * ORDER BY fragment for the public listings, per profileListingOrder().
 * Callers must alias profiles `p` and LEFT JOIN users `u` (both do).
 *
 * Ghost demotion (2026-12-14): a REAL profile whose last activity
 * (users.last_active_at, falling back to profile creation for accounts
 * predating activity tracking) is over 90 days old sorts after every
 * active profile, so browse stops leading with people who left months
 * ago. Seeded profiles are bucket 0 unconditionally — the seeded
 * ordering decision (mixed by recency in 'latest', after real members
 * in 'real_first') is preserved exactly, and no count changes: this
 * only reorders rows the listing already returned.
 */
function profileListingOrderBy(): string
{
    $ghost = "CASE WHEN COALESCE(p.is_seeded, 0) = 0"
        . " AND COALESCE(u.last_active_at, p.created_at) < UTC_TIMESTAMP() - INTERVAL 90 DAY"
        . " THEN 1 ELSE 0 END";
    return profileListingOrder() === 'real_first'
        ? "p.is_seeded ASC, {$ghost} ASC, p.created_at DESC"
        : "{$ghost} ASC, p.created_at DESC";
}
