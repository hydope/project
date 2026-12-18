<?php
// Idempotent schema migration — runs db/schema.sql statements on first boot.

function migrateSchema(): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    // Runs before the marker gate below: it is naturally idempotent (no-op
    // once the stale key is gone) and must not wait for a schema.sql change.
    migrateClearStaleNvidiaKey();

    // Fast path: once a full migration has succeeded, a marker file lets us
    // skip all the SHOW COLUMNS / SHOW TABLES probes on every request.
    // (This was adding 5-6 DB round-trips to EVERY API call on shared hosting.)
    //
    // The marker name carries a digest of the schema, NOT a fixed filename. It
    // used to be a constant path with a 6-hour TTL, which meant that shipping a
    // change to migrateAddProfileColumns() did nothing for up to six hours: the
    // stale marker short-circuited before the column was ever added, and every
    // write to that column failed with an opaque 500. Hashing the desired schema
    // means a new column invalidates the marker on the very next request, while
    // an unchanged schema still short-circuits instantly.
    $schemaDigest = substr(sha1((string)@file_get_contents(__DIR__ . '/../db/schema.sql')), 0, 12);
    $marker = sys_get_temp_dir() . '/shiarishta_migrated_' . $schemaDigest;
    if (is_file($marker)) {
        return;
    }

    $file = __DIR__ . '/../db/schema.sql';
    if (!is_file($file)) return;
    $sql = file_get_contents($file);
    if ($sql === false || trim($sql) === '') return;

    // Additive columns run FIRST and unconditionally. They used to sit at the end
    // of this function, which the early-return probe below skipped on any database
    // that already had its tables — so those columns never got created.
    migrateAddProfileColumns();
    migrateAddContactTable();
    migrateAddSessionsTable();
    migrateAddEmailVerificationsTable();
    migrateAddNotificationsTable();
    migrateAddAdminAuditTable();
    migrateAddWaliLinksTable();
    migrateAddUserVerificationColumns();
    migrateAddReportActionColumns();
    migrateAddGuardianColumns();
    migrateAddHiddenFieldsColumn();
    migrateAddPrivacyColumns();
    migrateAddContactColumns();
    migrateAddCitizenshipsColumn();
    migrateAddNotificationPrefsColumn();
    migrateAddBlogPostsTable();
    migrateAddBlogImageColumn();
    migrateAddContactSpamColumn();
    migrateAddContactReplyColumns();
    migrateAddFavouritesTable();
    migrateAddAppSettingsTable();
    migrateAddDisappearingAndMatchmaker();
    migrateAddBlogQueueTable();
    migrateResetBlogQueueBatch2();
    migrateAddBiodataDraftsTable();
    migrateAuditMetaToMediumtext();
    migrateAddPageviewsTable();
    migrateAddSeededFlag();
    migrateAddTestFlag();
    migrateBlogReadTimes();
    migrateAddRecoveryEmailsTable();
    migrateAddOnboardingDraftColumn();
    migrateAddSubEthnicityColumn();
    migrateAddInterestDeclinesTable();
    migrateAddDeletionFeedbackTable();
    migrateAddConversationReadColumns();
    migrateSeedDefaultCommunities();
    migrateAddDateOfBirthColumn();
    migrateAddWaliRevokedAtColumn();
    migrateAddMatchmakerConsentColumns();
    migrateAddReportAppealColumns();
    migrateAddMessageSenderIndex();
    migrateAddConformanceIndexes();
    migrateRepairSeededPhotoPaths();
    migrateUnifyBioField();
    migrateAddProfileDepthColumns();
    migrateAddOpenToIntrosColumn();
    migrateAddMutesTable();
    migrateAddPageviewAttributionColumns();
    migrateAddSocialSchedulerTables();
    migrateAddSocialStorageColumns();
    migrateAddSocialThumbnailColumn();
    migrateAddSocialFirstCommentColumn();
    migrateAddSocialReliability();
    migrateAddPhotoFocusColumns();
    migrateAddSignupAttributionColumns();
    migrateAddMarjaVisibleColumn();
    migrateAddWaliExpiryColumn();
    migrateAddAdminOpsTables();
    migrateAddSignatureMvpTables();
    migrateAddConversationClosedColumns();
    migrateHashCapabilityTokens();
    migrateNormalizeProfileValuesPhase5();

    // Cheap "already migrated" probe. Must check a LATE table too: probing only
    // users.* would skip migration forever after a partial run (a lesson learned
    // the hard way — conversations/messages/profile_drafts never got created).
    try {
        $col = db()->query("SHOW COLUMNS FROM users LIKE 'email_verified'")->fetch();
        $tbl = db()->query("SHOW TABLES LIKE 'profile_drafts'")->fetch();
        if ($col && $tbl) {
            @touch($marker);
            return;
        }
    } catch (Throwable) {
        // Table missing — fall through and create everything.
    }

    try {
        $statements = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
        $errors = 0;
        foreach ($statements as $stmt) {
            // Strip comment lines FIRST: chunks between statements often begin
            // with "-- ..." comments (e.g. profile_drafts) — skipping any chunk
            // that starts with -- would silently never create those tables.
            $lines = array_filter(
                explode("\n", $stmt),
                fn($l) => !preg_match('/^\s*(--|#)/', $l)
            );
            $stmt = trim(implode("\n", $lines));
            // A UTF-8 BOM on the first chunk would otherwise be sent as SQL.
            $stmt = ltrim($stmt, "\xEF\xBB\xBF");
            if ($stmt === '') continue;
            try {
                db()->exec($stmt);
            } catch (Throwable $e) {
                // Keep going: one failing statement must not strand the rest of
                // the schema (the failure mode that left tables missing).
                $errors++;
                $msg = $e->getMessage();
                if (stripos($msg, 'already exists') === false) {
                    error_log('[api] migration statement failed: ' . substr($msg, 0, 200));
                }
            }
        }
        error_log($errors === 0 ? '[api] schema migrated' : "[api] schema migrated with {$errors} tolerated statement error(s)");
        @touch($marker);
    } catch (Throwable $e) {
        error_log('[api] migration issue: ' . $e->getMessage());
    }
}

// Additive column migrations. CREATE TABLE IF NOT EXISTS cannot add a column to
// a table that already exists, and the early-return probe above means a database
// created before a column was introduced never picks it up. That is exactly how
// religiosity/education/marja' ended up collected in onboarding and then silently
// discarded on save: the columns were never there. Every statement is idempotent.
// NOTE: these columns are also declared in db/schema.sql so fresh installs get
// them on the first request; this function remains for databases created earlier.
function migrateAddProfileColumns(): void
{
    $additions = [
        'religiosity'      => "VARCHAR(60) DEFAULT NULL",
        'education_level'  => "VARCHAR(80) DEFAULT NULL",
        'marja'            => "VARCHAR(80) DEFAULT NULL",
        'prayer'           => "VARCHAR(80) DEFAULT NULL",
        'modesty'          => "VARCHAR(80) DEFAULT NULL",
        'diet'             => "VARCHAR(80) DEFAULT NULL",
        'languages'        => "VARCHAR(255) DEFAULT NULL",
        'ethnicity'        => "VARCHAR(120) DEFAULT NULL",
        'income_range'     => "VARCHAR(80) DEFAULT NULL",
        'income_currency'  => "VARCHAR(10) DEFAULT NULL",
        'marital_status'   => "VARCHAR(60) DEFAULT NULL",
        'children'         => "VARCHAR(60) DEFAULT NULL",
        'children_plans'   => "VARCHAR(80) DEFAULT NULL",
        'relocation'       => "VARCHAR(80) DEFAULT NULL",
        'family_involvement' => "VARCHAR(80) DEFAULT NULL",
        'height_cm'        => "INT DEFAULT NULL",
        'timeline'         => "VARCHAR(80) DEFAULT NULL",
        'photo_url'        => "VARCHAR(500) DEFAULT NULL",
        // Converged definition (Phase 7.1, 2026-12-17): this array once
        // said VARCHAR(20) while migrateAddContactColumns() and
        // db/schema.sql both said VARCHAR(16) NOT NULL — first migration
        // to run won on old DBs. schema.sql is authoritative; the values
        // in use ('public' | 'members' | 'private') fit VARCHAR(16).
        'contact_visibility' => "VARCHAR(16) NOT NULL DEFAULT 'members'",
        'syed_status'        => "VARCHAR(40) DEFAULT NULL",
        // Public handle chosen by the member, distinct from display_name, so
        // they can be addressed without publishing a full name or an email.
        'username'           => "VARCHAR(32) DEFAULT NULL",
        // Marks a profile as illustrative sample content rather than a real
        // member. Set only by scripts/seed-production-profiles.php. The API
        // surfaces it so the UI can badge the card honestly — a demo profile
        // must never be mistakable for someone a member could write to.
        'is_demo'            => "TINYINT(1) NOT NULL DEFAULT 0",
        // Who the member is looking for ('male' / 'female'). Collected as a
        // required onboarding field but never persisted until now — which is
        // why browse/matching could not honor it and members saw same-gender
        // profiles ranked as top matches.
        'seeking_gender'       => "VARCHAR(20) DEFAULT NULL",
        // Temporary restriction: when set and in the future, the block is
        // active; when it passes, the block lapses automatically. NULL means
        // a permanent ban (or no block when is_blocked = 0).
        'blocked_until'        => "DATETIME DEFAULT NULL",
        // Human-readable reason for the current block, shown to the member
        // and recorded in the audit log.
        'block_reason'         => "VARCHAR(255) DEFAULT NULL",
        // Matchmaker-submitted profile: 1 when this row was added by a
        // matchmaker and approved by an admin. matchmaker_by is the
        // submitter's user id (interests go to them).
        'is_matchmaker'        => "TINYINT(1) NOT NULL DEFAULT 0",
        'matchmaker_by'        => "CHAR(36) DEFAULT NULL",
        // Two-tier verification badge: 'none' | 'selfie' | 'id_document'.
        // Mirrors verifications.kind at the moment an admin approves. Kept as
        // a denormalized column so every profile read path gets it for free.
        'verified_kind'        => "VARCHAR(20) NOT NULL DEFAULT 'none'",
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE profiles ADD COLUMN `$col` $def");
                error_log("[api] migration: added profiles.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add $col — " . substr($e->getMessage(), 0, 120));
            }
        }
        // income_currency shipped for a few hours with DEFAULT 'USD', which
        // made "never chose a currency" indistinguishable from "chose USD"
        // and broke the country-based default in the forms. Null means
        // unchosen; every 'USD' row from that window got it from the column
        // default, not from a member's pick, so it is reset too.
        if (isset($existing['income_currency'])) {
            try {
                db()->exec("UPDATE profiles SET income_currency = NULL WHERE income_currency = 'USD'");
                db()->exec("ALTER TABLE profiles MODIFY income_currency VARCHAR(10) DEFAULT NULL");
            } catch (Throwable $e) {
                error_log('[api] migration: income_currency default fix — ' . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (columns) issue: ' . $e->getMessage());
    }

    // Backfill the two-tier badge for profiles verified before verified_kind
    // existed. Without this, every previously-verified member would silently
    // lose their badge on the next read (verified_kind defaults to 'none').
    // ID-document approval outranks a selfie approval for the same member.
    // Idempotent: re-running keeps the same values.
    try {
        db()->exec(
            "UPDATE profiles p SET p.verified_kind = 'id_document'
              WHERE p.is_verified = 1 AND p.verified_kind = 'none'
                AND EXISTS (SELECT 1 FROM verifications v
                             WHERE v.user_id = p.user_id
                               AND v.status = 'approved'
                               AND v.kind = 'id_document')"
        );
        db()->exec(
            "UPDATE profiles p SET p.verified_kind = 'selfie'
              WHERE p.is_verified = 1 AND p.verified_kind = 'none'
                AND EXISTS (SELECT 1 FROM verifications v
                             WHERE v.user_id = p.user_id
                               AND v.status = 'approved'
                               AND v.kind = 'selfie')"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: verified_kind backfill — ' . substr($e->getMessage(), 0, 120));
    }

    // Backfill for existing members: on a nikah platform the overwhelmingly
    // common case is seeking the opposite gender. Members can change it in
    // onboarding/settings; without this, everyone existing would see no
    // gender default until they re-saved their profile. Runs after the column
    // additions above so the column is guaranteed to exist.
    try {
        db()->exec("UPDATE profiles SET seeking_gender = 'female' WHERE seeking_gender IS NULL AND gender = 'male'");
        db()->exec("UPDATE profiles SET seeking_gender = 'male' WHERE seeking_gender IS NULL AND gender = 'female'");
    } catch (Throwable $e) {
        error_log('[api] migration: seeking_gender backfill — ' . substr($e->getMessage(), 0, 120));
    }
}

// One-time: clear a stale NVIDIA key stored via /admin/content.
//
// The panel key takes precedence over the NVIDIA_API_KEY env secret. A dead
// key was sitting in app_settings (fingerprint 065f8465ef9b) while a fresh,
// working key shipped via the GitHub secret — so the assistant kept failing
// despite a valid credential being deployed. This clears the panel copy once
// (only when its fingerprint matches the known-dead one), letting the env
// secret take over. An operator can still paste a new key in /admin/content
// afterwards; that path is untouched.
function migrateClearStaleNvidiaKey(): void
{
    // A stale panel model override (e.g. the slow ultra-550b) would pin the
    // assistant to a model that times out on shared hosting, ignoring the
    // NVIDIA_MODEL env. Clear it so the env/default (fast lightning) takes
    // effect. Runs unconditionally — not gated on the key check below.
    try {
        db()->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute(['nvidia_model']);
    } catch (Throwable $e) {
        error_log('[api] migration: nvidia model clear — ' . substr($e->getMessage(), 0, 100));
    }
    try {
        $row = db()->prepare('SELECT value_enc FROM app_settings WHERE setting_key = ? LIMIT 1');
        $row->execute(['nvidia_api_key']);
        $stored = $row->fetch();
        $enc = (string)($stored['value_enc'] ?? '');
        if ($enc === '') return;
        $key = trim(decAtRest($enc));
        if ($key === '') return;
        if (substr(hash('sha256', $key), 0, 12) !== '065f8465ef9b') return;
        db()->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute(['nvidia_api_key']);
        error_log('[api] migration: cleared stale admin-panel NVIDIA key; env secret now active');
    } catch (Throwable $e) {
        error_log('[api] migration: nvidia key clear — ' . substr($e->getMessage(), 0, 100));
    }
}

// wali_links. Present in db/schema.sql, so a fresh install creates it on the
// first request. This exists because the schema probe below short-circuits on
// any database that already has users + profile_drafts, which meant a database
// created before wali_links was introduced never picked it up: the Guardians
// screen then reported "not available" forever.
function migrateAddWaliLinksTable(): void
{
    try {
        // Must match db/schema.sql exactly: token as PK and a `revoked` flag.
        // An earlier version of this migration invented `revoked_at`, which
        // would have created a table whose shape disagreed with every other
        // reader of wali_links.
        db()->exec(
            "CREATE TABLE IF NOT EXISTS wali_links (
                token      VARCHAR(64) NOT NULL PRIMARY KEY,
                user_id    CHAR(36)    NOT NULL,
                revoked    TINYINT(1)  NOT NULL DEFAULT 0,
                created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_wali_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: wali_links — ' . substr($e->getMessage(), 0, 120));
    }
}

// Manual (admin-driven) account verification.
//
// This is deliberately NOT the same thing as profiles.is_verified, which is the
// public blue badge flipped when an identity document is approved. Those are two
// independent claims: "this person proved their identity with paperwork" and
// "a human moderator reviewed this account and accepts it". Storing the second
// on the same column would let a document approval silently vouch for an
// account nobody ever reviewed.
function migrateAddUserVerificationColumns(): void
{
    $additions = [
        'verification_status' => "VARCHAR(16) NOT NULL DEFAULT 'unverified'",
        'verified_by'         => 'CHAR(36) DEFAULT NULL',
        'verified_at'         => 'DATETIME DEFAULT NULL',
        'verification_note'   => 'TEXT DEFAULT NULL',
        'google_id'           => 'VARCHAR(64) DEFAULT NULL',
        'facebook_id'         => 'VARCHAR(64) DEFAULT NULL',
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM users')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE users ADD COLUMN `$col` $def");
                error_log("[api] migration: added users.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add users.$col — " . substr($e->getMessage(), 0, 120));
            }
        }

        // Oldest-first queue ordering depends on this existing; a database that
        // already has rows would otherwise fall back to a full scan.
        foreach (db()->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_verif'")->fetchAll() as $_) {
            return;
        }
        try {
            db()->exec('CREATE INDEX idx_users_verif ON users (verification_status, created_at)');
        } catch (Throwable $e) {
            error_log('[api] migration: users verification index — ' . substr($e->getMessage(), 0, 120));
        }
    } catch (Throwable $e) {
        error_log('[api] migration (user verification) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Report action columns.
 *
 * AdminService::actionReport() and dismissReport() already reference these
 * columns; without them every report action died with a SQL error and the
 * whole transaction (including the hide) rolled back, so no report could
 * ever be actioned. Adding the columns here AND to schema.sql (which busts
 * the migration marker digest) is what makes production run this.
 */
function migrateAddReportActionColumns(): void
{
    $additions = [
        'actioned_by' => 'CHAR(36) DEFAULT NULL',
        'actioned_at' => 'DATETIME DEFAULT NULL',
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM reports')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE reports ADD COLUMN `$col` $def");
                error_log("[api] migration: added reports.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add reports.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (report action columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Guardian-managed profiles (2026-11-09, Syed's call): onboarding collects
 * a wali's name + email and promises an invite. The columns the code needs
 * did not exist, so the promise was silently discarded. Same add-if-missing
 * pattern as migrateAddReportActionColumns().
 */
function migrateAddGuardianColumns(): void
{
    $additions = [
        'management_mode' => 'VARCHAR(16) DEFAULT NULL',
        'guardian_name'   => 'VARCHAR(120) DEFAULT NULL',
        'guardian_email'  => 'VARCHAR(190) DEFAULT NULL',
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE profiles ADD COLUMN `$col` $def");
                error_log("[api] migration: added profiles.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add profiles.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (guardian columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Hide-any-field (2026-11-09): profiles.hidden_fields is a JSON array of
 * payload keys the member wants hidden from other viewers. The column is
 * also declared in db/schema.sql — migrateSchema() only runs migrations
 * when the schema.sql digest changes, so a migration function alone would
 * never execute on production.
 */
function migrateAddHiddenFieldsColumn(): void
{
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        if (isset($existing['hidden_fields'])) return;
        try {
            db()->exec('ALTER TABLE profiles ADD COLUMN `hidden_fields` TEXT DEFAULT NULL');
            error_log('[api] migration: added profiles.hidden_fields');
        } catch (Throwable $e) {
            error_log('[api] migration: could not add profiles.hidden_fields — ' . substr($e->getMessage(), 0, 120));
        }
    } catch (Throwable $e) {
        error_log('[api] migration (hidden_fields column) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Privacy toggles (2026-11-09, P0 batch): Settings showed "Block unverified
 * members" and "Allow family members to view profile" toggles whose values
 * never left the browser while the copy claimed server enforcement. These
 * columns store them; visibleProfile(), profileInterest() and wali.php
 * enforce them. Declared in db/schema.sql too — migrateSchema() only runs
 * when the schema.sql digest changes.
 */
function migrateAddPrivacyColumns(): void
{
    $additions = [
        'block_unverified'  => 'TINYINT(1) NOT NULL DEFAULT 0',
        'allow_family_view' => 'TINYINT(1) NOT NULL DEFAULT 1',
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE profiles ADD COLUMN `$col` $def");
                error_log("[api] migration: added profiles.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add profiles.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (privacy columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Contact phone + contact visibility (2026-11-09, P0 follow-up): Settings
 * collects a phone number and a contact-visibility choice, and
 * profileUpdate() maps contactPhone/contactVisibility to these columns —
 * but they never existed on `profiles` (contact_phone only exists on
 * matchmaker_profiles). Any PUT containing them 500d the whole upsert, so
 * the Settings save silently saved nothing at all. Same SHOW COLUMNS
 * pattern as the privacy columns; declared in db/schema.sql too.
 */
function migrateAddContactColumns(): void
{
    $additions = [
        'contact_phone'      => 'VARCHAR(40) DEFAULT NULL',
        'contact_visibility' => "VARCHAR(16) NOT NULL DEFAULT 'members'",
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE profiles ADD COLUMN `$col` $def");
                error_log("[api] migration: added profiles.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add profiles.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (contact columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Profile depth (2026-11-10, Builder 3): the audit's Layer 2 gaps — fields
 * the product never collected, so profiles stayed thin and filters could not
 * use them. Education detail (field + institution), employer, residency/visa
 * status, build, hobbies, convert status, structured partner preferences,
 * one profile video, last-active tracking on users, and image attachments
 * on messages. All columns are also declared in db/schema.sql — the
 * migration marker is keyed on its digest, so a function alone would never
 * run on production.
 */
function migrateAddProfileDepthColumns(): void
{
    $profileAdditions = [
        'education_field'       => 'VARCHAR(120) DEFAULT NULL',
        'education_institution' => 'VARCHAR(160) DEFAULT NULL',
        'employer'              => 'VARCHAR(160) DEFAULT NULL',
        'residency_status'      => 'VARCHAR(60) DEFAULT NULL',
        'build'                 => 'VARCHAR(40) DEFAULT NULL',
        'hobbies'               => 'VARCHAR(500) DEFAULT NULL',
        'convert_status'        => 'VARCHAR(40) DEFAULT NULL',
        'pref_age_min'          => 'INT DEFAULT NULL',
        'pref_age_max'          => 'INT DEFAULT NULL',
        'pref_height_min_cm'    => 'INT DEFAULT NULL',
        'pref_height_max_cm'    => 'INT DEFAULT NULL',
        'pref_education'        => 'VARCHAR(80) DEFAULT NULL',
        'pref_location'         => 'VARCHAR(120) DEFAULT NULL',
        'pref_must_haves'       => 'TEXT DEFAULT NULL',
        'video_url'             => 'VARCHAR(500) DEFAULT NULL',
    ];
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($profileAdditions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE profiles ADD COLUMN `$col` $def");
                error_log("[api] migration: added profiles.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add profiles.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (profile depth columns) issue: ' . substr($e->getMessage(), 0, 120));
    }

    // Last-active tracking: updated on login + profile/chat writes (never a
    // per-request write — see touchLastActive in lib/db.php). NULL = never
    // recorded; the UI shows nothing rather than claiming inactivity.
    try {
        $cols = db()->query("SHOW COLUMNS FROM users LIKE 'last_active_at'")->fetchAll();
        if (!$cols) {
            db()->exec('ALTER TABLE users ADD COLUMN last_active_at DATETIME DEFAULT NULL');
            error_log('[api] migration: added users.last_active_at');
        }
    } catch (Throwable $e) {
        error_log('[api] migration (last_active_at) issue: ' . substr($e->getMessage(), 0, 120));
    }

    // Chat image attachments: the file path lives here, the bytes under the
    // shared photo root (photoBaseDir()/messages/). body stays the encrypted
    // text (empty for image-only messages).
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM messages')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach (['attachment_path' => 'VARCHAR(500) DEFAULT NULL', 'attachment_type' => 'VARCHAR(20) DEFAULT NULL'] as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE messages ADD COLUMN `$col` $def");
                error_log("[api] migration: added messages.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add messages.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (message attachment columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Citizenships (2026-11-09): onboarding collected citizenships in the
 * wizard but buildProfilePayload() never sent it and no column existed, so
 * it was silently discarded — same class of bug as managementMode. Stored
 * like languages: a comma-joined string in VARCHAR(255). The column is also
 * declared in db/schema.sql — migrateSchema() only runs migrations when
 * the schema.sql digest changes, so a migration function alone would never
 * execute on production.
 */
function migrateAddCitizenshipsColumn(): void
{
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        if (isset($existing['citizenships'])) return;
        try {
            db()->exec('ALTER TABLE profiles ADD COLUMN `citizenships` VARCHAR(255) DEFAULT NULL');
            error_log('[api] migration: added profiles.citizenships');
        } catch (Throwable $e) {
            error_log('[api] migration: could not add profiles.citizenships — ' . substr($e->getMessage(), 0, 120));
        }
    } catch (Throwable $e) {
        error_log('[api] migration (citizenships column) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

function migrateAddNotificationPrefsColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'notification_prefs'")->fetchAll();
        if (!$cols) {
            db()->exec('ALTER TABLE profiles ADD COLUMN notification_prefs TEXT DEFAULT NULL');
            error_log('[api] migration: added profiles.notification_prefs');
        }
    } catch (Throwable $e) {
        error_log('[api] migration (notification_prefs) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Saved profiles.
 *
 * Created on upgrade as well as on a fresh install. Favourites are private to
 * the owner: the only read path is "my favourites", so there is no way to see
 * who bookmarked you.
 */
function migrateAddFavouritesTable(): void
{
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS favourites (
                user_id    CHAR(36)    NOT NULL,
                profile_id CHAR(36)    NOT NULL,
                created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, profile_id),
                KEY idx_fav_profile (profile_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: favourites — ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Runtime admin-configurable settings (currently the NVIDIA credential).
 *
 * Lets an operator repair a broken API key from /admin/content instead of
 * needing shell access to edit .env on the host. Values are stored encrypted at
 * rest; the API never returns them.
 */
function migrateAddAppSettingsTable(): void
{
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS app_settings (
                setting_key VARCHAR(64)  NOT NULL PRIMARY KEY,
                value_enc   TEXT         DEFAULT NULL,
                updated_by  CHAR(36)     DEFAULT NULL,
                updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                last_status VARCHAR(160) DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: app_settings — ' . substr($e->getMessage(), 0, 120));
    }
}

// Disappearing messages + matchmaker profiles.
//
// conversations.disappearing_after: seconds after which messages vanish
// (0 = off, 86400 = 24h, 604800 = 7 days). messages.expires_at is stamped at
// send time; expired rows are purged lazily when the thread loads (no cron
// on shared hosting).
//
// matchmaker_profiles: profiles submitted by matchmakers. They stay invisible
// until an admin approves; if nobody approves within 7 days they are deleted
// automatically (lazy purge on admin queue load + on public browse).
function migrateAddDisappearingAndMatchmaker(): void
{
    try {
        $cols = [];
        foreach (db()->query('SHOW COLUMNS FROM conversations')->fetchAll() as $c) {
            $cols[] = $c['Field'];
        }
        if (!in_array('disappearing_after', $cols, true)) {
            db()->exec('ALTER TABLE conversations ADD COLUMN disappearing_after INT NOT NULL DEFAULT 0');
        }
    } catch (Throwable $e) {
        error_log('[api] migration: conversations.disappearing_after — ' . substr($e->getMessage(), 0, 100));
    }
    try {
        $cols = [];
        foreach (db()->query('SHOW COLUMNS FROM messages')->fetchAll() as $c) {
            $cols[] = $c['Field'];
        }
        if (!in_array('expires_at', $cols, true)) {
            db()->exec('ALTER TABLE messages ADD COLUMN expires_at DATETIME DEFAULT NULL');
            db()->exec('ALTER TABLE messages ADD KEY idx_messages_expires (expires_at)');
        }
    } catch (Throwable $e) {
        error_log('[api] migration: messages.expires_at — ' . substr($e->getMessage(), 0, 100));
    }
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS matchmaker_profiles (
                id          CHAR(36)     NOT NULL PRIMARY KEY,
                submitted_by CHAR(36)    NOT NULL,
                payload     MEDIUMTEXT   NOT NULL,
                status      VARCHAR(20)  NOT NULL DEFAULT 'pending',
                created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                reviewed_at DATETIME     DEFAULT NULL,
                reviewed_by CHAR(36)     DEFAULT NULL,
                KEY idx_mm_status (status, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: matchmaker_profiles — ' . substr($e->getMessage(), 0, 100));
    }
}

/**
 * Spam flag on the contact inbox.
 *
 * Without it the inbox is untriagable in practice: marketing mail from
 * jmailservice.com sits interleaved with real member enquiries and there is
 * nothing to separate them. Declared in schema.sql too, so the conformance test
 * keeps the two in step.
 */
function migrateAddContactSpamColumn(): void
{
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM contact_messages')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        if (isset($existing['is_spam'])) return;

        db()->exec('ALTER TABLE contact_messages ADD COLUMN is_spam TINYINT(1) NOT NULL DEFAULT 0');
        error_log('[api] migration: added contact_messages.is_spam');
    } catch (Throwable $e) {
        error_log('[api] migration: contact_messages.is_spam — ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * In-admin support replies (Phase 6.3).
 *
 * The Support inbox could mark a message "replied" without any reply
 * existing. These columns are written only by the reply endpoint after a
 * successful mail send: the reply text, when it went, and which admin
 * sent it. Declared in schema.sql too (conformance pair).
 */
function migrateAddContactReplyColumns(): void
{
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM contact_messages')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        $adds = [
            'reply_body' => 'TEXT NULL',
            'replied_at' => 'DATETIME NULL',
            'replied_by' => 'VARCHAR(320) NULL',
        ];
        foreach ($adds as $col => $def) {
            if (isset($existing[$col])) continue;
            db()->exec("ALTER TABLE contact_messages ADD COLUMN {$col} {$def}");
            error_log("[api] migration: added contact_messages.{$col}");
        }
    } catch (Throwable $e) {
        error_log('[api] migration: contact reply columns — ' . substr($e->getMessage(), 0, 120));
    }
}

// Admin-authored blog posts, including scheduled ones. Declared identically in
// db/schema.sql so a fresh install and an upgraded one agree — the schema
// conformance test in tests/ fails if these two ever drift.
function migrateAddBlogPostsTable(): void
{
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS blog_posts (
                id            CHAR(36)     NOT NULL PRIMARY KEY,
                slug          VARCHAR(160) NOT NULL,
                title         VARCHAR(160) NOT NULL,
                excerpt       VARCHAR(300) DEFAULT NULL,
                category      VARCHAR(40)  NOT NULL DEFAULT 'Guidance',
                read_time     VARCHAR(16)  NOT NULL DEFAULT '5 min',
                body          MEDIUMTEXT   NOT NULL,
                status        VARCHAR(16)  NOT NULL DEFAULT 'draft',
                scheduled_for DATETIME     DEFAULT NULL,
                published_at  DATETIME     DEFAULT NULL,
                author_email  VARCHAR(320) DEFAULT NULL,
                created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_blog_slug (slug),
                KEY idx_blog_public (status, scheduled_for),
                KEY idx_blog_published (published_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: blog_posts — ' . substr($e->getMessage(), 0, 120));
    }
}

function migrateAddBlogImageColumn(): void
{
    // Declared in db/schema.sql too (Phase 7.1, 2026-12-17 — it lived
    // only here, breaking the declared-in-both invariant the conformance
    // test now enforces). schema.sql declares the converged TEXT type;
    // this function brings pre-existing databases to the same shape.
    try {
        $cols = db()->query("SHOW COLUMNS FROM blog_posts LIKE 'image_url'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE blog_posts ADD COLUMN image_url VARCHAR(500) DEFAULT NULL AFTER excerpt");
        } else {
            // Data URLs from admin file uploads exceed VARCHAR(500) and were
            // silently truncated, breaking the image. TEXT holds them intact.
            $type = strtoupper($cols[0]['Type'] ?? '');
            if (strpos($type, 'TEXT') === false) {
                db()->exec("ALTER TABLE blog_posts MODIFY COLUMN image_url TEXT DEFAULT NULL");
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration: blog_posts.image_url — ' . substr($e->getMessage(), 0, 120));
    }
}

// Admin audit trail. Created unconditionally (idempotent). auditLog() in
// routes/admin.php swallows its own errors, so an existing database missing this
// table degrades to "no audit entries" rather than breaking every admin action.
function migrateAddAdminAuditTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS admin_audit (
          id          CHAR(36)     NOT NULL PRIMARY KEY,
          actor_id    CHAR(36)     DEFAULT NULL,
          actor_email VARCHAR(320) DEFAULT NULL,
          action      VARCHAR(64)  NOT NULL,
          target_type VARCHAR(32)  NOT NULL,
          target_id   VARCHAR(255) DEFAULT NULL,
          meta        MEDIUMTEXT   DEFAULT NULL,
          created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_audit_created (created_at),
          KEY idx_audit_target (target_type, target_id),
          KEY idx_audit_actor (actor_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (admin_audit): ' . substr($e->getMessage(), 0, 120));
    }
}

// Contact form submissions table. Created unconditionally (idempotent) so
// databases created before this table existed still get it.
function migrateAddContactTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS contact_messages (
          id         BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
          name       VARCHAR(120) NOT NULL,
          email      VARCHAR(320) NOT NULL,
          subject    VARCHAR(200) NOT NULL,
          message    TEXT         NOT NULL,
          status     VARCHAR(16)  NOT NULL DEFAULT 'new',
          created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_contact_status (status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (contact table) issue: ' . $e->getMessage());
    }
}

// Session tracking table. Created unconditionally (idempotent) so databases
// created before this table existed still get it — the early-return probe at
// the top of migrateSchema() would otherwise skip it forever.
function migrateAddSessionsTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS sessions (
          id         CHAR(36)     NOT NULL PRIMARY KEY,
          user_id    CHAR(36)     NOT NULL,
          token_hash VARCHAR(64)  NOT NULL,
          ip         VARCHAR(64)  DEFAULT NULL,
          user_agent VARCHAR(512) DEFAULT NULL,
          created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          last_seen  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_sessions_token (token_hash),
          KEY idx_sessions_user (user_id, last_seen)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (sessions table) issue: ' . $e->getMessage());
    }
}

// Email verification tokens table. Same unconditional-idempotent treatment as
// sessions: existing databases must pick it up on the next boot.
//
// 2026-12-14: one row per TOKEN, not per user. The old user_id PRIMARY KEY
// forced issueVerificationToken() to replace the stored hash on every
// issue, so each recovery-reminder stage invalidated the verify link in
// the previous email. Existing tables get the PK swapped for a unique
// token_hash (the verify lookup key) plus a user_id index (the
// invalidate-on-email-change delete). The schema.sql change re-runs this
// via the marker digest; the SHOW INDEX probe keeps it a no-op after.
function migrateAddEmailVerificationsTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS email_verifications (
          user_id    CHAR(36)     NOT NULL,
          token_hash VARCHAR(64)  NOT NULL,
          expires_at DATETIME     NOT NULL,
          created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY idx_ev_token_hash (token_hash),
          KEY idx_ev_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pkCols = [];
        foreach (db()->query("SHOW INDEX FROM email_verifications WHERE Key_name = 'PRIMARY'")->fetchAll() as $idx) {
            $pkCols[] = (string)($idx['Column_name'] ?? '');
        }
        if ($pkCols === ['user_id']) {
            db()->exec('ALTER TABLE email_verifications
              DROP PRIMARY KEY,
              ADD UNIQUE KEY idx_ev_token_hash (token_hash),
              ADD KEY idx_ev_user (user_id)');
            error_log('[api] migration: email_verifications now keeps one row per token');
        }
    } catch (Throwable $e) {
        error_log('[api] migration (email_verifications table) issue: ' . $e->getMessage());
    }
}

// Notifications table. Created unconditionally (idempotent) so databases
// created before this table existed still get it.
function migrateAddNotificationsTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS notifications (
          id         CHAR(36)     NOT NULL PRIMARY KEY,
          user_id    CHAR(36)     NOT NULL,
          type       VARCHAR(40)  NOT NULL,
          title      VARCHAR(255) NOT NULL,
          body       TEXT         DEFAULT NULL,
          ref_id     CHAR(36)     DEFAULT NULL,
          is_read    TINYINT(1)   NOT NULL DEFAULT 0,
          created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_notif_user (user_id, created_at),
          KEY idx_notif_unread (user_id, is_read)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (notifications table) issue: ' . $e->getMessage());
    }
}

// Autonomous blog queue. Holds a long-tail SEO topic backlog; the daily cron
// endpoint picks the next queued topic, generates the article via the AI
// provider and schedules it. Seeded once — re-runs only top up topics that
// were never seeded (by keyword), so hand-added topics are never wiped.
function migrateAddBlogQueueTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS blog_queue (
          id         CHAR(36)     NOT NULL PRIMARY KEY,
          position   INT          NOT NULL DEFAULT 0,
          topic      VARCHAR(160) NOT NULL,
          angle      VARCHAR(200) DEFAULT NULL,
          category   VARCHAR(40)  NOT NULL DEFAULT 'Guidance',
          keyword    VARCHAR(160) NOT NULL,
          status     VARCHAR(16)  NOT NULL DEFAULT 'queued',
          created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY uq_blog_queue_keyword (keyword),
          KEY idx_blog_queue_status (status, position)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (blog_queue table) issue: ' . $e->getMessage());
        return;
    }

    // Additive: attempts column for retry logic (older installs lack it).
    try {
        $cols = [];
        foreach (db()->query('SHOW COLUMNS FROM blog_queue')->fetchAll() as $c) {
            $cols[(string)$c['Field']] = true;
        }
        if (!isset($cols['attempts'])) {
            db()->exec('ALTER TABLE blog_queue ADD COLUMN attempts INT NOT NULL DEFAULT 0');
        }
    } catch (Throwable $e) {
        error_log('[api] migration (blog_queue attempts) issue: ' . $e->getMessage());
    }

    // 30 long-tail SEO topics — one per day for a month. Each targets a real
    // search query in the Shia matrimony niche that a new domain can
    // realistically rank for (city + niche terms the big sites ignore).
    $topics = [
        ['Shia matrimony in Houston: a practical rishta guide for Texas', 'Mosques, communities and how to search well', 'Guidance', 'shia matrimony houston'],
        ['Shia matrimony in Chicago: finding your rishta in Illinois', 'Where the community gathers + profile tips', 'Guidance', 'shia matrimony chicago'],
        ['Shia matrimony in New York: tri-state rishta guide', 'NY, NJ and CT community overview', 'Guidance', 'shia matrimony new york'],
        ['Shia matrimony in Dallas-Fort Worth', 'DFW mosques, events and searching smart', 'Guidance', 'shia matrimony dallas'],
        ['Shia matrimony in Los Angeles', 'SoCal Shia community and rishta advice', 'Guidance', 'shia matrimony los angeles'],
        ['Shia rishta in Dearborn, Michigan: America\'s Shia heartland', 'Why Dearborn leads + how outsiders connect', 'Community', 'shia rishta dearborn'],
        ['Shia matrimony in London: a UK rishta guide', 'Centres, events and online searching', 'Guidance', 'shia matrimony london'],
        ['Shia matrimony in Toronto: a Canadian rishta guide', 'GTA community and practical tips', 'Guidance', 'shia matrimony toronto'],
        ['Syed rishta in the USA: what Syed families actually look for', 'Lineage, expectations and respect', 'Community', 'syed rishta usa'],
        ['Shia matrimony in the San Francisco Bay Area', 'Bay Area community guide', 'Guidance', 'shia matrimony bay area'],
        // Batch 2 (2026-10-11): second month of topics. Same rules — real
        // long-tail queries in the Shia matrimony niche, city + niche terms.
        ['Shia matrimony in San Diego: Southern California rishta guide', 'Community overview and search tips', 'Guidance', 'shia matrimony san diego'],
        ['Shia matrimony in Seattle: Pacific Northwest rishta guide', 'Where the community gathers', 'Guidance', 'shia matrimony seattle'],
        ['Shia matrimony in Boston: New England rishta guide', 'Community and practical advice', 'Guidance', 'shia matrimony boston'],
        ['Shia matrimony in Atlanta: Georgia rishta guide', 'Community overview', 'Guidance', 'shia matrimony atlanta'],
        ['Shia matrimony in Miami: Florida rishta guide', 'South Florida community', 'Guidance', 'shia matrimony miami'],
        ['Shia matrimony in Phoenix: Arizona rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony phoenix'],
        ['Shia matrimony in Denver: Colorado rishta guide', 'Community overview', 'Guidance', 'shia matrimony denver'],
        ['Shia matrimony in Detroit: Michigan rishta guide', 'Beyond Dearborn', 'Guidance', 'shia matrimony detroit'],
        ['Shia matrimony in Minneapolis: Minnesota rishta guide', 'Community overview', 'Guidance', 'shia matrimony minneapolis'],
        ['Shia matrimony in Philadelphia: Pennsylvania rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony philadelphia'],
        ['Shia matrimony in Washington DC: capital region rishta guide', 'DC, Maryland and Virginia community', 'Guidance', 'shia matrimony washington dc'],
        ['Shia matrimony in Baltimore: Maryland rishta guide', 'Community overview', 'Guidance', 'shia matrimony baltimore'],
        ['Shia matrimony in Austin: Texas rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony austin'],
        ['Shia matrimony in Vancouver: British Columbia rishta guide', 'Community overview', 'Guidance', 'shia matrimony vancouver'],
        ['Shia matrimony in Montreal: Quebec rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony montreal'],
        ['Shia matrimony in Birmingham UK: rishta guide', 'Midlands community overview', 'Guidance', 'shia matrimony birmingham uk'],
        ['Shia matrimony in Manchester UK: rishta guide', 'North West community', 'Guidance', 'shia matrimony manchester uk'],
        ['Shia matrimony in Sydney: Australia rishta guide', 'Community overview', 'Guidance', 'shia matrimony sydney'],
        ['Shia matrimony in Dubai: UAE rishta guide', 'Gulf community and search tips', 'Guidance', 'shia matrimony dubai'],
        ['Shia matrimony in Kuwait: rishta guide', 'Community overview', 'Guidance', 'shia matrimony kuwait'],
        ['Mutah (temporary marriage) in Shia Islam: explained simply', 'What it is, rules and misconceptions', 'Guidance', 'mutah shia islam explained'],
        ['Khula in Shia Islam: the process explained', 'Steps, rights and practical guidance', 'Guidance', 'khula shia islam process'],
        ['Shia-Sunni marriage: what families should know', 'Fiqh differences and practical advice', 'Guidance', 'shia sunni marriage guidance'],
        ['Rishta for Shia doctors: balancing career and marriage search', 'Practical advice for medical professionals', 'Profiles', 'shia doctor rishta'],
        ['How much mehr is appropriate? A practical guide', 'Benchmarks and family discussions', 'Guidance', 'mehr amount guide'],
        ['Meeting your rishta match: halal first-meeting etiquette', 'What to do and what to avoid', 'Guidance', 'halal first meeting rishta'],
        ['Involving your wali the right way in online rishta search', 'Practical steps for families', 'Guidance', 'wali online rishta'],
        ['Shia matrimony red flags in biodata: what to watch for', 'Spotting exaggerated profiles', 'Safety', 'biodata red flags shia'],
        ['After the nikah: first-year advice for Shia couples', 'Faith-centered marriage guidance', 'Community', 'first year marriage advice shia'],
        ['Duas for parents seeking a spouse for their child', 'Arabic, transliteration and translation', 'Community', 'duas parents rishta child'],
        ['Shia nikah requirements: the complete checklist', 'Every requirement explained simply', 'Guidance', 'shia nikah requirements'],
        ['How to write a Shia marriage biodata that gets responses', 'Format, wording and a full sample', 'Profiles', 'shia marriage biodata format'],
        ['Questions to ask a potential Shia spouse before saying yes', 'Faith, family and lifestyle questions', 'Guidance', 'questions to ask potential spouse shia'],
        ['Marja in Shia marriage: why scholars matter in spouse search', 'Explainer for younger members', 'Guidance', 'marja shia marriage'],
        ['Wali consent in Shia nikah: the rules explained simply', 'When it is required and how it works', 'Guidance', 'wali consent shia nikah'],
        ['Mehr in Shia nikah: the complete guide', 'Meaning, amounts and common mistakes', 'Guidance', 'mehr shia nikah'],
        ['Istikhara for marriage: the Shia method step by step', 'How to do it and how to read the answer', 'Community', 'istikhara for marriage shia'],
        ['Duas for finding a righteous spouse', 'Arabic, transliteration and translation', 'Community', 'duas for marriage shia'],
        ['Red flags in online rishta conversations', 'Safety-first guide with real examples', 'Safety', 'rishta red flags'],
        ['How to verify someone you met on a matrimony site', 'Step-by-step verification checklist', 'Safety', 'verify matrimony profile'],
        ['Keeping photos private while searching for a spouse', 'Privacy tiers explained', 'Safety', 'matrimony photo privacy'],
        ['Long-distance Shia rishta: making it work across continents', 'USA, UK, Gulf and India perspectives', 'Community', 'long distance rishta'],
        ['Shia second marriage: guidance for divorcees and widows', 'Faith, family and fresh starts', 'Community', 'shia second marriage'],
        ['How to talk to your parents about your rishta choice', 'Respectful conversation guide', 'Guidance', 'convince parents rishta'],
        ['First message examples that actually get replies', 'Respectful openers, not pickup lines', 'Profiles', 'first message matrimony examples'],
        ['What to put in your matrimony profile bio', 'Before-and-after examples', 'Profiles', 'matrimony profile bio examples'],
        ['Shia wedding traditions: the complete guide', 'From nikah to walima', 'Community', 'shia wedding traditions'],
        ['How long should a Shia engagement be?', 'Balancing caution and momentum', 'Guidance', 'shia engagement period'],
        ['Staying safe on Shia matchmaking sites', 'Scams, catfishing and privacy', 'Safety', 'online shia matchmaking safety'],
        ['Niyaz and Syed status in rishta: explained respectfully', 'What it means and what it does not', 'Community', 'syed status rishta meaning'],
        // Batch 3 (2026-10-12): ShiaMatch-beating keyword universe — geo rishta
        // phrasing, Syed niche, nikah how-tos, free/WhatsApp angles, comparisons.
        ['Shia rishtay in UK: the complete 2026 guide', 'Where to look and how to verify', 'Guidance', 'shia rishtay in uk'],
        ['Shia rishtay in USA: the complete 2026 guide', 'Diaspora search strategies', 'Guidance', 'shia rishtay in usa'],
        ['Shia rishtay in Canada: the complete 2026 guide', 'Community and search tips', 'Guidance', 'shia rishtay in canada'],
        ['Shia rishtay in Australia: the complete 2026 guide', 'Community overview', 'Guidance', 'shia rishtay in australia'],
        ['Shia rishta online: how to search safely in 2026', 'Sites, apps and safety', 'Guidance', 'shia rishta online guide'],
        ['Free Shia matrimonial sites: what is actually free in 2026', 'Honest cost breakdown', 'Guidance', 'free shia matrimonial sites list'],
        ['ShiaMatch vs ShiaRishta: honest comparison 2026', 'Features, cost and who it suits', 'Guidance', 'shiamatch vs shiarishta'],
        ['Best website for Shia marriage: 2026 comparison', 'ShiaMatch, Shia Spouse, ShiaRishta compared', 'Guidance', 'best website for shia marriage'],
        ['Why Shia men in USA, UK and Canada are switching matrimony sites', 'The cost problem nobody talks about', 'Community', 'shia matrimony usa uk canada cost'],
        ['Shia marriage bureau USA: how matchmakers work', 'What bureaus do and what they charge', 'Guidance', 'shia marriage bureau usa guide'],
        ['Syed rishta in UK: where Syed families search', 'Community channels and etiquette', 'Guidance', 'syed rishta uk guide'],
        ['Syed rishta in USA: the complete guide', 'Diaspora Syed networks', 'Guidance', 'syed rishta usa guide'],
        ['Syed rishta in Pakistan: how families search', 'Traditional and online channels', 'Guidance', 'syed rishta pakistan guide'],
        ['Can a Syeda marry a non-Syed? What scholars say', 'Fiqh positions explained respectfully', 'Guidance', 'syeda marry non syed ruling'],
        ['Shia nikah procedure step by step', 'From proposal to nikah day', 'Guidance', 'shia nikah procedure steps'],
        ['Shia nikah seegha in Arabic with transliteration', 'The exact wording and how it is recited', 'Guidance', 'shia nikah seegha arabic'],
        ['Shia nikah nama: every clause explained', 'What you are signing and why it matters', 'Guidance', 'shia nikah nama clauses'],
        ['Shia nikah khutba: text and translation', 'The sermon recited at nikah', 'Guidance', 'shia nikah khutba text'],
        ['Shia nikah rules: the essentials', 'Conditions for a valid nikah', 'Guidance', 'shia nikah rules essentials'],
        ['Shia nikah dua for the wedding day', 'Arabic, transliteration and translation', 'Community', 'shia nikah dua wedding'],
        ['Shia rishta WhatsApp groups: the risks nobody mentions', 'Scams, privacy and better alternatives', 'Safety', 'shia rishta whatsapp group risks'],
        ['Shia rishta photos: privacy guide', 'Sharing photos safely while searching', 'Safety', 'shia rishta photos privacy'],
        ['Shia brides in USA: the 2026 search guide', 'Where American Shia families look', 'Guidance', 'shia brides usa guide'],
        ['Shia grooms in USA: the 2026 search guide', 'Where to find Shia grooms in America', 'Guidance', 'shia grooms usa guide'],
        ['Shia girl for marriage: writing a biodata that works', 'Format and real examples', 'Profiles', 'shia girl marriage biodata'],
        ['How to find a Shia husband: practical guide', 'Online and community channels', 'Guidance', 'how to find shia husband'],
        ['Shia spouse app vs website: which works better', 'Honest pros and cons', 'Guidance', 'shia spouse app vs website'],
        ['Shia matrimony app: what to look for in 2026', 'Features that actually matter', 'Guidance', 'shia matrimony app features'],
        ['Shia second marriage: guidance for divorcees', 'Faith, family and fresh starts', 'Community', 'shia second marriage divorcee'],
        ['Temporary marriage (mutah): rules and misconceptions', 'What it is and is not', 'Guidance', 'mutah rules misconceptions'],
        ['Shia wedding traditions explained', 'Nikah, rukhsati and walima customs', 'Community', 'shia wedding traditions explained'],
        ['Shia wedding card wording: samples', 'Invitation text examples', 'Community', 'shia wedding card wording'],
        ['Does Shia Islam allow dating? The honest answer', 'Courtship rules explained', 'Guidance', 'shia dating allowed'],
        ['Sunni-Shia marriage: can it work?', 'Scholarly views and real couples', 'Guidance', 'sunni shia marriage work'],
        ['Shia marriage contract: what to include', 'Mehr, conditions and clauses', 'Guidance', 'shia marriage contract clauses'],
        ['Shia marriage counseling: when and where', 'Finding faith-aligned counseling', 'Guidance', 'shia marriage counseling'],
        ['Shia rishta in London: where UK families actually search', 'Rishta phrasing for the London community', 'Guidance', 'shia rishta london'],
        ['Shia rishta in New York: tri-state search guide', 'Rishta phrasing for NY, NJ and CT', 'Guidance', 'shia rishta new york'],
        ['Shia matrimony in Houston: Texas rishta guide', 'Community overview', 'Guidance', 'shia matrimony houston guide'],
        ['Shia matrimony in Chicago: rishta guide', 'Midwest community overview', 'Guidance', 'shia matrimony chicago guide'],
        ['Shia matrimony in Toronto: rishta guide', 'GTA community and search tips', 'Guidance', 'shia matrimony toronto guide'],
        ['Shia matrimony in Karachi: rishta guide', 'Community channels', 'Guidance', 'shia matrimony karachi'],
        ['Shia matrimony in Lahore: rishta guide', 'Community channels', 'Guidance', 'shia matrimony lahore'],
        ['Shia matrimony in Lucknow: rishta guide', 'Community overview', 'Guidance', 'shia matrimony lucknow'],
        ['Shia matrimony in Mumbai: rishta guide', 'Community overview', 'Guidance', 'shia matrimony mumbai guide'],
        ['Shia matrimony in Hyderabad: rishta guide', 'Deccan community overview', 'Guidance', 'shia matrimony hyderabad guide'],
        ['Rishta red flags: when to walk away', 'Warning signs with examples', 'Safety', 'rishta red flags walk away'],
        ['Verifying a rishta profile: family checklist', 'Practical verification steps', 'Safety', 'verify rishta profile family'],
        ['First meeting with a rishta prospect: etiquette', 'Halal guidelines for families', 'Guidance', 'rishta first meeting etiquette'],
        ['Long-distance Shia rishta: USA to Pakistan', 'Making it work across continents', 'Community', 'long distance shia rishta pakistan'],
        ['Shia rishta for doctors and professionals', 'Career and marriage balance', 'Profiles', 'shia rishta professionals'],
        ['Duas for marriage in Shia Islam', 'Powerful duas with translation', 'Community', 'duas for marriage shia islam'],
        // Batch 4 (2026-10-12): ShiaMatch brand-capture — "shiamatch" is the
        // highest-volume keyword in the niche (10K-100K/mo per Keyword Planner).
        ['ShiaMatch alternative: free options compared', 'Best free alternatives to ShiaMatch', 'Guidance', 'shiamatch alternative'],
        ['Is ShiaMatch free? The honest answer', 'What ShiaMatch charges and who pays', 'Guidance', 'is shiamatch free'],
        ['Sites like ShiaMatch: 2026 options', 'Every ShiaMatch competitor compared', 'Guidance', 'sites like shiamatch'],
        ['ShiaMatch review 2026: features and pricing', 'Honest review with the pricing fine print', 'Guidance', 'shiamatch review 2026'],
        // Batch 5 (2026-10-12): second Planner pass — more 10K-100K brands.
        ['NikahForever vs ShiaRishta: honest comparison', 'Features and pricing compared', 'Guidance', 'nikahforever vs shiarishta'],
        ['ShiaSpouse vs ShiaRishta: honest comparison', 'Which suits your family', 'Guidance', 'shiaspouse vs shiarishta'],
        ['Temporary nikah in Islam: rules explained', 'What it is, rules and misconceptions', 'Guidance', 'temporary nikah in islam rules'],
        ['Dawoodi Bohra matrimony: community guide', 'Bohra rishta channels and etiquette', 'Guidance', 'dawoodi bohra matrimony guide'],
        // Batch 6 (2026-10-12): GSC question-query tactic (additive) — PAA
        // questions from the keyword universe + Planner photo-privacy angle.
        // Syed approved: extra on top, nothing removed.
        ['How do Shias get married? Nikah explained simply', 'Seegha, mahr and witnesses — the whole process', 'Guidance', 'how do shias get married'],
        ['What is mahr in Shia nikah? How it works', 'Amount, types and when it is paid', 'Guidance', 'what is mahr shia nikah'],
        ['How to find a Shia rishta in 2026: every channel ranked', 'Apps, mosques, matchmakers and family networks', 'Guidance', 'how to find shia rishta'],
        ['Is there a WhatsApp group for Shia marriage?', 'What the groups are really like — and safer options', 'Safety', 'shia marriage whatsapp group'],
        ['Locked photos on ShiaRishta: how photo privacy works', 'You control exactly who sees your pictures', 'Guidance', 'shiarishta locked photos'],
        ['Why your rishta photos stay hidden until you allow it', 'Photo privacy vs public photo galleries', 'Safety', 'rishta photo privacy settings'],
        // Batch 7 (2026-10-13): third month of topics. Fresh long-tail
        // keywords — geo expansion (Europe/Gulf/APAC diaspora), life-stage
        // niches, rulings questions, competitor comparisons. All keywords
        // verified absent from batches 1-6.
        ['Shia rishtay in Germany: a European rishta guide', 'Berlin, Hamburg and Munich communities', 'Guidance', 'shia rishtay in germany'],
        ['Shia rishtay in France: Paris community guide', 'Centres and searching from abroad', 'Guidance', 'shia rishtay in france'],
        ['Shia rishtay in the Netherlands: Dutch community guide', 'Amsterdam, Rotterdam and The Hague', 'Guidance', 'shia rishtay in netherlands'],
        ['Shia rishta in Melbourne: Victoria guide', 'Community and practical search tips', 'Guidance', 'shia rishta melbourne'],
        ['Shia rishta in Brisbane and Perth: Australia guide', 'Queensland and WA communities', 'Guidance', 'shia rishta brisbane perth'],
        ['Shia rishtay in Saudi Arabia: Riyadh and Jeddah guide', 'Searching well within the Kingdom', 'Guidance', 'shia rishtay in saudi arabia'],
        ['Shia rishtay in Qatar: Doha community guide', 'Small community, smart searching', 'Guidance', 'shia rishtay in qatar'],
        ['Shia rishtay in Oman: Muscat guide', 'Community overview and channels', 'Guidance', 'shia rishtay in oman'],
        ['Shia rishtay in Bahrain: island community guide', 'Local networks and family routes', 'Guidance', 'shia rishtay in bahrain'],
        ['Shia rishta in Singapore and Malaysia: Southeast Asia guide', 'KL and Singapore communities', 'Guidance', 'shia rishta singapore malaysia'],
        ['Shia rishta in New Zealand: Auckland guide', 'Small-community playbook', 'Guidance', 'shia rishta new zealand'],
        ['Shia rishta in Sweden: Stockholm community guide', 'Scandinavian searching, done right', 'Guidance', 'shia rishta sweden'],
        ['Shia divorcee rishta: a dignified second chance', 'What families should actually know', 'Guidance', 'shia divorcee rishta'],
        ['Shia rishta after 30: honest advice', 'For late-20s and 30s seekers', 'Guidance', 'shia rishta after 30'],
        ['Shia rishta for single mothers', 'Compassionate, practical guidance', 'Family', 'shia rishta single mothers'],
        ['A Shia father\'s guide to finding his daughter\'s rishta', 'Leading the search well', 'Family', 'shia father daughter rishta guide'],
        ['Shia revert rishta: marrying into the community', 'What converts should know', 'Guidance', 'shia revert rishta guide'],
        ['Shia rishta for engineers and tech professionals', 'Career-focused searching', 'Guidance', 'shia rishta engineers'],
        ['Is online nikah valid in Shia Islam?', 'Rulings on remote nikah, explained', 'Guidance', 'online nikah shia valid'],
        ['Shia nikah without a wali: is it valid?', 'The rulings, explained carefully', 'Guidance', 'shia nikah without wali'],
        ['Shia matrimony scams: red flags that save you', 'Fraud patterns to watch for', 'Safety', 'shia matrimony scams'],
        ['Shia rishta events in the USA: where to meet', 'Conventions, camps and centres', 'Community', 'shia rishta events usa'],
        ['Shia wedding on a budget: dignified and simple', 'Costs, priorities and mahr', 'Guidance', 'shia wedding budget guide'],
        ['Average mahr amounts in the USA: what\'s realistic', 'Ranges families actually agree on', 'Guidance', 'average mahr amount usa'],
        ['Muzmatch vs ShiaRishta: honest comparison', 'General apps vs Shia-first platform', 'Guidance', 'muzmatch vs shiarishta'],
        ['Salams app vs ShiaRishta: which fits Shia seekers', 'App comparison for Shia Muslims', 'Guidance', 'salams app vs shiarishta'],
        ['Shia rishta Facebook groups: using them safely', 'Groups vs a real platform', 'Safety', 'shia rishta facebook groups'],
        ['Shia simple nikah: a minimal, beautiful guide', 'Stripping it to the essentials', 'Guidance', 'shia simple nikah guide'],
        ['Shia nikah before the visa arrives: long-distance rules', 'Paperwork, patience and rulings', 'Guidance', 'shia nikah before visa'],
        ['Shia rishta from Pakistan to the USA: the full playbook', 'Immigration-aware searching', 'Guidance', 'shia rishta pakistan to usa'],
        // Batch 8 (2026-11-04): fourth month of topics. Topic queue was empty
        // (queue_empty on 2026-11-03 and 2026-11-04 runs) with scheduled at
        // 87/90 and deficit 3 — refill blocked until new topics exist. Same
        // rules: real long-tail queries, geo expansion (US cities, UK/CA,
        // Europe, Africa) + life-stage and profession angles. All keywords
        // verified absent from batches 1-7 and from published /blog/ slugs.
        ['Shia matrimony in San Jose: Silicon Valley rishta guide', 'Tech-community searching in the Bay Area', 'Guidance', 'shia matrimony san jose'],
        ['Shia matrimony in Portland: Oregon rishta guide', 'Pacific Northwest community overview', 'Guidance', 'shia matrimony portland'],
        ['Shia matrimony in Charlotte: North Carolina rishta guide', 'Community overview and search tips', 'Guidance', 'shia matrimony charlotte'],
        ['Shia matrimony in Nashville: Tennessee rishta guide', 'Community overview', 'Guidance', 'shia matrimony nashville'],
        ['Shia matrimony in Columbus: Ohio rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony columbus ohio'],
        ['Shia matrimony in Pittsburgh: Pennsylvania rishta guide', 'Steel City community overview', 'Guidance', 'shia matrimony pittsburgh'],
        ['Shia matrimony in St. Louis: Missouri rishta guide', 'Community overview', 'Guidance', 'shia matrimony st louis'],
        ['Shia matrimony in Orlando: Central Florida rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony orlando'],
        ['Shia matrimony in Tampa: Florida Gulf Coast rishta guide', 'Community overview', 'Guidance', 'shia matrimony tampa'],
        ['Shia matrimony in Las Vegas: Nevada rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony las vegas'],
        ['Shia matrimony in Salt Lake City: Utah rishta guide', 'Small-community playbook', 'Guidance', 'shia matrimony salt lake city'],
        ['Shia matrimony in Raleigh: North Carolina Triangle guide', 'Community overview', 'Guidance', 'shia matrimony raleigh'],
        ['Shia matrimony in New Orleans: Louisiana rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony new orleans'],
        ['Shia matrimony in Indianapolis: Indiana rishta guide', 'Community overview', 'Guidance', 'shia matrimony indianapolis'],
        ['Shia matrimony in Leeds: Yorkshire rishta guide', 'UK community overview', 'Guidance', 'shia matrimony leeds uk'],
        ['Shia matrimony in Glasgow: Scotland rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony glasgow'],
        ['Shia matrimony in Calgary: Alberta rishta guide', 'Community overview', 'Guidance', 'shia matrimony calgary'],
        ['Shia matrimony in Ottawa: Canada capital rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony ottawa'],
        ['Shia rishtay in Dublin: Ireland community guide', 'Small community, smart searching', 'Guidance', 'shia rishtay in dublin'],
        ['Shia rishtay in Norway: Oslo community guide', 'Scandinavian searching, done right', 'Guidance', 'shia rishtay in norway'],
        ['Shia rishtay in Denmark: Copenhagen community guide', 'Community overview and channels', 'Guidance', 'shia rishtay in denmark'],
        ['Shia rishtay in Austria: Vienna community guide', 'Community overview', 'Guidance', 'shia rishtay in austria'],
        ['Shia rishtay in Switzerland: Zurich and Geneva guide', 'Community and practical search tips', 'Guidance', 'shia rishtay in switzerland'],
        ['Shia rishtay in South Africa: Johannesburg and Cape Town guide', 'Community overview and channels', 'Guidance', 'shia rishtay in south africa'],
        ['Shia rishtay in Kenya: Nairobi community guide', 'Small-community playbook', 'Guidance', 'shia rishtay in kenya'],
        ['Shia rishta after divorce for men: starting again with dignity', 'What men and families should know', 'Guidance', 'shia rishta divorced men'],
        ['Rishta for Shia teachers: balancing school and the marriage search', 'Practical advice for educators', 'Profiles', 'shia teacher rishta'],
        ['Rishta for Shia nurses and healthcare workers', 'Shift work, schedules and searching well', 'Profiles', 'shia nurse rishta'],
        ['Shia rishta and financial compatibility: money talks before nikah', 'Expectations, debts and honest conversations', 'Guidance', 'shia rishta financial compatibility'],
        ['Shia rishta in Ramadan: searching during the holy month', 'Timing, etiquette and practical tips', 'Guidance', 'shia rishta ramadan'],
        // ── Batch 2 (2026-11-29): the original 186 topics were all consumed
        // by 2026-11-23 and the daily blog stopped (queue_empty). Fresh
        // cities + topics, deduped against batch 1 keywords and every
        // published title. Add future batches the same way.
        ['Shia matrimony in Islamabad: capital city rishta guide', 'Community overview', 'Guidance', 'shia matrimony islamabad'],
        ['Shia matrimony in Rawalpindi: twin city rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony rawalpindi'],
        ['Shia matrimony in Multan: saints city rishta guide', 'Community overview', 'Guidance', 'shia matrimony multan'],
        ['Shia matrimony in Faisalabad: textile city rishta guide', 'Community overview', 'Guidance', 'shia matrimony faisalabad'],
        ['Shia matrimony in Peshawar: Khyber rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony peshawar'],
        ['Shia matrimony in Quetta: Balochistan rishta guide', 'Small-community playbook', 'Guidance', 'shia matrimony quetta'],
        ['Shia matrimony in Delhi: capital rishta guide', 'Community overview', 'Guidance', 'shia matrimony delhi'],
        ['Shia matrimony in Kolkata: eastern India rishta guide', 'Community overview', 'Guidance', 'shia matrimony kolkata'],
        ['Shia matrimony in Amroha: UP community rishta guide', 'Small-community playbook', 'Guidance', 'shia matrimony amroha'],
        ['Shia matrimony in Bhopal: central India rishta guide', 'Community overview', 'Guidance', 'shia matrimony bhopal'],
        ['Shia matrimony in Srinagar: Kashmir rishta guide', 'Community and search tips', 'Guidance', 'shia matrimony srinagar'],
        ['Shia matrimony in Patna: Bihar rishta guide', 'Small-community playbook', 'Guidance', 'shia matrimony patna'],
        ['Shia matrimony in Bradford: Yorkshire community guide', 'UK community overview', 'Guidance', 'shia matrimony bradford'],
        ['Shia matrimony in Leicester: East Midlands rishta guide', 'UK community overview', 'Guidance', 'shia matrimony leicester'],
        ['Shia matrimony in Luton: Bedfordshire rishta guide', 'UK community overview', 'Guidance', 'shia matrimony luton'],
        ['Shia matrimony in Sheffield: South Yorkshire guide', 'UK community overview', 'Guidance', 'shia matrimony sheffield'],
        ['Shia matrimony in Mississauga: GTA rishta guide', 'Community overview', 'Guidance', 'shia matrimony mississauga'],
        ['Shia matrimony in Edmonton: Alberta rishta guide', 'Community overview', 'Guidance', 'shia matrimony edmonton'],
        ['Shia matrimony in Adelaide: South Australia guide', 'Community overview', 'Guidance', 'shia matrimony adelaide'],
        ['Shia matrimony in Berlin: Germany community guide', 'Community overview', 'Guidance', 'shia matrimony berlin'],
        ['Shia matrimony in Hamburg: northern Germany guide', 'Community and search tips', 'Guidance', 'shia matrimony hamburg'],
        ['Shia matrimony in Munich: Bavaria rishta guide', 'Community overview', 'Guidance', 'shia matrimony munich'],
        ['Shia matrimony in Amsterdam: Netherlands guide', 'Community overview', 'Guidance', 'shia matrimony amsterdam'],
        ['Shia matrimony in Vienna: Austria community guide', 'Community overview', 'Guidance', 'shia matrimony vienna'],
        ['Shia matrimony in Stockholm: Sweden community guide', 'Community overview', 'Guidance', 'shia matrimony stockholm'],
        ['Shia matrimony in Copenhagen: Denmark guide', 'Community overview', 'Guidance', 'shia matrimony copenhagen'],
        ['Shia matrimony in Manama: Bahrain community guide', 'Community overview', 'Guidance', 'shia matrimony manama'],
        ['Shia matrimony in Doha: Qatar community guide', 'Community overview', 'Guidance', 'shia matrimony doha'],
        ['Shia matrimony in Muscat: Oman community guide', 'Community overview', 'Guidance', 'shia matrimony muscat'],
        ['Shia matrimony in Dammam: Eastern Province guide', 'Community and search tips', 'Guidance', 'shia matrimony dammam'],
        ['Shia matrimony in Baghdad: Iraq community guide', 'Community overview', 'Guidance', 'shia matrimony baghdad'],
        ['Shia matrimony in Tehran: Iran community guide', 'Community overview', 'Guidance', 'shia matrimony tehran'],
        ['Shia matrimony in Mashhad: Khorasan rishta guide', 'Community overview', 'Guidance', 'shia matrimony mashhad'],
        ['Shia matrimony in Baku: Azerbaijan community guide', 'Community overview', 'Guidance', 'shia matrimony baku'],
        ['Shia matrimony in Beirut: Lebanon community guide', 'Community overview', 'Guidance', 'shia matrimony beirut'],
        ['Shia matrimony in Cincinnati: Ohio community guide', 'Community overview', 'Guidance', 'shia matrimony cincinnati'],
        ['Shia matrimony in Cleveland: Ohio rishta guide', 'Community overview', 'Guidance', 'shia matrimony cleveland'],
        ['Shia matrimony in Milwaukee: Wisconsin rishta guide', 'Small-community playbook', 'Guidance', 'shia matrimony milwaukee'],
        ['Shia matrimony in Sacramento: California capital guide', 'Community overview', 'Guidance', 'shia matrimony sacramento'],
        ['Shia matrimony in San Antonio: Texas rishta guide', 'Community overview', 'Guidance', 'shia matrimony san antonio'],
        ['Shia matrimony in Jacksonville: Florida rishta guide', 'Community overview', 'Guidance', 'shia matrimony jacksonville'],
        ['Shia matrimony in Oklahoma City: rishta guide', 'Small-community playbook', 'Guidance', 'shia matrimony oklahoma city'],
        ['Shia matrimony in Richmond: Virginia rishta guide', 'Community overview', 'Guidance', 'shia matrimony richmond'],
        ['Shia matrimony in Buffalo: upstate New York guide', 'Small-community playbook', 'Guidance', 'shia matrimony buffalo'],
        ['Rishta for Shia IT professionals and software engineers', 'Remote work, relocations and searching well', 'Profiles', 'shia it professional rishta'],
        ['Rishta for Shia dentists: building a practice and a marriage search', 'Practical advice for dental professionals', 'Profiles', 'shia dentist rishta'],
        ['Rishta for Shia business owners and entrepreneurs', 'Irregular hours, risk and honest biodatas', 'Profiles', 'shia entrepreneur rishta'],
        ['Rishta for Shia students and PhD researchers', 'Marrying during studies: what families ask', 'Profiles', 'shia student rishta'],
        ['Rishta for Shia lawyers and legal professionals', 'Practical advice for legal careers', 'Profiles', 'shia lawyer rishta'],
        ['Rishta for Shia pharmacists and allied health workers', 'Shift patterns and searching well', 'Profiles', 'shia pharmacist rishta'],
        ['Shia rishta in your 40s: a calm, honest guide', 'Later marriage without the stigma', 'Guidance', 'shia rishta after 40'],
        ['Shia rishta for widowers: grieving and beginning again', 'What widowers and families should know', 'Guidance', 'shia rishta widowers'],
        ['Shia rishta for single fathers: custody, care and candour', 'Practical guidance for fathers', 'Family', 'shia rishta single fathers'],
        ['Shia rishta with a chronic illness: disclosure done right', 'When and how to tell, honestly', 'Guidance', 'shia rishta chronic illness disclosure'],
        ['Shia rishta and disability: searching with dignity', 'Honest profiles and fair questions', 'Guidance', 'shia rishta disability'],
        ['An introvert guide to the Shia rishta process', 'Low-pressure meetings and written-first contact', 'Guidance', 'introvert shia rishta guide'],
        ['Cousin marriage in Shia families: a balanced guide', 'Fiqh, health and family expectations', 'Family', 'cousin marriage shia families'],
        ['Desi and Arab Shia marriages: culture gaps that matter', 'Intercultural rishta, honestly handled', 'Guidance', 'desi arab shia marriage'],
        ['Desi and Iranian Shia marriages: what differs, what does not', 'Intercultural rishta, honestly handled', 'Guidance', 'desi iranian shia marriage'],
        ['Second-generation diaspora rishta: marrying back home vs locally', 'The honest trade-offs on both sides', 'Guidance', 'diaspora rishta back home vs local'],
        ['Caring for elderly parents after marriage: the rishta conversation', 'Expectations to settle before nikah', 'Family', 'elderly parents after marriage rishta'],
        ['Joint family or separate home: settling it before the nikah', 'The conversation that prevents conflict', 'Family', 'joint family vs separate home nikah'],
        ['Registering your nikah in the UK: the civil side explained', 'Paperwork, certificates and order of steps', 'Guidance', 'register nikah uk civil'],
        ['Registering your nikah in the USA: state paperwork explained', 'Marriage licences and certificates, step by step', 'Guidance', 'register nikah usa paperwork'],
        ['Registering your nikah in Canada: provincial paperwork explained', 'Licences, solemnisation and certificates', 'Guidance', 'register nikah canada paperwork'],
        ['Registering your nikah in Pakistan: NADRA and union council steps', 'Nikah nama registration, explained simply', 'Guidance', 'register nikah pakistan nadra'],
        ['Prompt vs deferred mahr: what the choice really means', 'Mahr structures and their consequences', 'Guidance', 'prompt vs deferred mahr'],
        ['Iddah after divorce or khula: periods and rules explained', 'Waiting periods in Shia fiqh, simply', 'Guidance', 'iddah after divorce shia'],
        ['Scheduling a wedding around Muharram: rulings and respect', 'Dates, majalis season and family feelings', 'Guidance', 'wedding during muharram shia'],
        ['Video-call first meetings in the rishta process: etiquette', 'Mahram boundaries and practical setup', 'Guidance', 'video call rishta meeting etiquette'],
        ['Handling rejection in the rishta process: both directions', 'Saying no, hearing no, and moving on well', 'Guidance', 'rishta rejection gracefully'],
        ['Ghosting in the rishta process: why it happens, what to do', 'Silence, closure and moving forward', 'Guidance', 'ghosting rishta process'],
        ['Considering two proposals at once: the ethical way', 'Parallel rishtas without deception', 'Guidance', 'two proposals at once rishta'],
        ['Istikhara dreams: what they do and do not mean', 'Common misreadings, calmly corrected', 'Guidance', 'istikhara dreams meaning'],
        ['Catfishing in matrimony: signs a profile is not real', 'Photo theft, scripted stories and checks', 'Safety', 'catfishing matrimony signs'],
        ['Money requests in a rishta: the fraud pattern to know', 'Loans, visas and gift asks before nikah', 'Safety', 'rishta money request fraud'],
        ['Keeping your rishta search private from colleagues and extended family', 'Visibility settings and discreet searching', 'Safety', 'rishta search privacy discreet'],
        ['Ismaili Shia matrimony: community guide', 'Traditions and search channels', 'Guidance', 'ismaili shia matrimony guide'],
        ['Zaydi Shia matrimony: community guide', 'Traditions and search channels', 'Guidance', 'zaydi shia matrimony guide'],
        ['Asking your local imam or mosque for rishta help: how it works', 'Community matchmaking through the mosque', 'Community', 'mosque imam rishta help'],
        ['Walima planning on a budget: guest lists and honest costs', 'The sunnah feast without the debt', 'Guidance', 'walima planning budget'],
        ['Engagement rings in Shia nikah culture: customs and choices', 'Rings, exchanges and what is actually required', 'Guidance', 'engagement ring shia nikah customs'],
        ['A simple nikah at the mosque: how families arrange it', 'Small ceremonies done beautifully', 'Guidance', 'simple nikah mosque ceremony'],
        ['Premarital questions for Shia couples: the full checklist', 'Money, family, faith, children and relocation', 'Guidance', 'premarital questions shia couples checklist'],
        ['Shia rishta for converts raised in Shia families vs born Shia homes', 'Two paths, one process, handled fairly', 'Guidance', 'shia convert born shia rishta'],
        ['Long engagements in Shia rishta: benefits and risks', 'How long is too long, honestly assessed', 'Guidance', 'long engagement shia rishta risks'],
        ['Shia matrimony in Dar es Salaam: Tanzania community guide', 'Community overview and channels', 'Guidance', 'shia matrimony dar es salaam'],
        ['Shia matrimony in Auckland: New Zealand community guide', 'Community overview and channels', 'Guidance', 'shia matrimony auckland'],
        ['Shia matrimony in Kuala Lumpur: Malaysia community guide', 'Community overview and channels', 'Guidance', 'shia matrimony kuala lumpur'],
    ];

    try {
        $have = [];
        foreach (db()->query('SELECT keyword FROM blog_queue')->fetchAll() as $r) {
            $have[(string)$r['keyword']] = true;
        }
        $ins = db()->prepare(
            'INSERT INTO blog_queue (id, position, topic, angle, category, keyword, status)
             VALUES (?,?,?,?,?,?,\'queued\')'
        );
        $pos = 0;
        foreach ($topics as $t) {
            $pos++;
            if (isset($have[$t[3]])) continue;
            $ins->execute([uuid(), $pos, $t[0], $t[1], $t[2], $t[3]]);
        }
    } catch (Throwable $e) {
        error_log('[api] migration (blog_queue seed) issue: ' . $e->getMessage());
    }
}

// 2026-11-29: the reasoning-model truncation storm (see build_payload.py)
// pushed the fresh batch-2 topics to their attempt limit (status 'failed')
// without a single saved post. Batch-2 rows are the ones created on/after
// 2026-11-29 — resurrect exactly those. Older failed topics stay failed.
function migrateResetBlogQueueBatch2(): void
{
    try {
        db()->exec("UPDATE blog_queue SET status = 'queued', attempts = 0 WHERE status = 'failed' AND created_at >= '2026-11-29 00:00:00'");
    } catch (Throwable $e) {
        error_log('[api] migration (blog_queue batch2 reset) issue: ' . $e->getMessage());
    }
}

// Biodata drafts. One encrypted draft per member — the biodata holds PII
// (name, phone, email, address, photo), so the payload is AES-256-GCM
// encrypted at rest via encAtRest(). Guests never touch this table.
function migrateAddBiodataDraftsTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS biodata_drafts (
          user_id    CHAR(36)     NOT NULL PRIMARY KEY,
          data_enc   MEDIUMTEXT   NOT NULL,
          template   VARCHAR(20)  NOT NULL DEFAULT 'essential',
          lang       VARCHAR(5)   NOT NULL DEFAULT 'en',
          updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          CONSTRAINT fk_biodata_drafts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (biodata_drafts table) issue: ' . $e->getMessage());
    }
}

// Audit log storage: meta was TEXT (64KB) — too small once biodata logs
// started carrying photo data. MEDIUMTEXT gives 16MB of headroom.
function migrateAuditMetaToMediumtext(): void
{
    try {
        $col = db()->query("SHOW COLUMNS FROM admin_audit LIKE 'meta'")->fetch();
        $type = strtolower((string)($col['Type'] ?? ''));
        if ($type !== '' && !str_contains($type, 'mediumtext')) {
            db()->exec('ALTER TABLE admin_audit MODIFY meta MEDIUMTEXT DEFAULT NULL');
        }
    } catch (Throwable $e) {
        error_log('[api] migration (admin_audit meta mediumtext) issue: ' . $e->getMessage());
    }
}

// First-party pageview log — powers the admin SEO & Growth dashboard.
// Privacy design: NO ip, NO user agent, NO full referrer URL is stored.
// visitor_hash is a day-scoped sha256(ip + ua + date): enough to count unique
// visitors per day, useless for identifying anyone afterwards.
function migrateAddPageviewsTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS pageviews (
          id            BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
          path          VARCHAR(255) NOT NULL,
          referrer_host VARCHAR(255) DEFAULT NULL,
          device        VARCHAR(16)  NOT NULL DEFAULT 'desktop',
          visitor_hash  CHAR(64)     NOT NULL,
          created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_pv_created (created_at),
          KEY idx_pv_path (path, created_at),
          KEY idx_pv_ref (referrer_host, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (pageviews) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

// Seeded-profile flag: marks synthetic profiles created by the daily seeder.
// Used ONLY for ordering (real profiles first) and admin identification —
// unlike is_demo, it does NOT trigger any UI badge or interaction block,
// so seeded profiles keep looking realistic to members.
function migrateAddSeededFlag(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'is_seeded'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN is_seeded TINYINT(1) NOT NULL DEFAULT 0 AFTER is_demo");
            db()->exec("ALTER TABLE profiles ADD KEY idx_profiles_seeded (is_seeded, created_at)");
        }
        // Backfill: any profile whose user email matches the seeder pattern.
        db()->exec(
            "UPDATE profiles p
             JOIN users u ON u.id = p.user_id
             SET p.is_seeded = 1
             WHERE u.email LIKE 'seeded-%@shiarishta.com' AND p.is_seeded = 0"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: profiles.is_seeded — ' . substr($e->getMessage(), 0, 120));
    }
}

// QA/test-account flag: marks accounts created by E2E/QA runs (qatest bots,
// e2e personas, critic personas). These are NOT seeded profiles and NOT real
// members — they must never appear in the admin member directory, the public
// browse directory, member counts or the signup KPI. Hidden everywhere by
// default; the admin directory can opt in with ?include_test=1. Backfill keys
// off email patterns (exact), not display names (the critic persona uses a
// real-looking name like "Zahra Fatima", which pattern filters miss).
function migrateAddTestFlag(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM users LIKE 'is_test'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE users ADD COLUMN is_test TINYINT(1) NOT NULL DEFAULT 0 AFTER is_admin");
            db()->exec("ALTER TABLE users ADD KEY idx_users_test (is_test)");
        }
        // Backfill: every account created by QA/E2E runs. Runs on every
        // deploy (idempotent) so accounts created between deploys get flagged.
        // Email patterns cover the bots and personas; the profile patterns
        // cover E2E debris whose email doesn't match (e.g. asqatest13@,
        // cities like "test-profile-for-qa-please-ignore"). Patterns are the
        // established test-shell labels — never bare 'TEST%', which would
        // catch genuine names like "Testament".
        db()->exec(
            "UPDATE users u
             LEFT JOIN profiles p ON p.user_id = u.id
             SET u.is_test = 1
             WHERE u.is_test = 0 AND u.is_admin = 0 AND (
                 u.email LIKE '%qatest%@example.com'
                 OR u.email LIKE 'qatest%@%'
                 OR u.email LIKE 'qareplay%@%'
                 OR u.email LIKE 'qacritic%@%'
                 OR u.email LIKE '%qaverify%@%'
                 OR u.email LIKE 'syedmohammedali1512+e2e%@gmail.com'
                 OR u.email LIKE 'syedmohammedali1512+critic%@gmail.com'
                 OR u.email = 'syedmohammedali1512+b3aafm8hb@gmail.com'
                 OR u.email = 'syedmohammedali1512+b3bafm8hb@gmail.com'
                 OR u.email = 'syedmohammedali1512+retest1111a@gmail.com'
                 OR p.display_name LIKE 'TEST PROFILE%'
                 OR p.display_name LIKE 'QA Test%'
                 OR p.display_name LIKE 'QA Replay%'
                 OR p.display_name LIKE 'QA Critic%'
                 OR p.display_name LIKE 'QATest%'
                 OR p.display_name LIKE 'E2E QA%'
                 OR p.display_name LIKE 'E2E Test%'
                 OR p.city LIKE 'TEST PROFILE%'
                 OR p.city LIKE 'test-profile-for-qa%'
                 OR p.city LIKE 'DATA-%'
             )"
        );
    } catch (Throwable $e) {
        error_log('[api] migration: users.is_test — ' . substr($e->getMessage(), 0, 120));
    }
}

// Blog read_time honesty (2026-11-20): the column default and the AI
// queue both store '5 min' regardless of length, so short posts carried
// inflated "5 min read" labels. Recompute every post's read_time from
// its stored body (200 wpm, minimum 1) — same rule the save paths now
// apply (aiComputeReadTime in routes/ai.php). Idempotent.
function migrateBlogReadTimes(): void
{
    try {
        $rows = db()->query('SELECT id, body, read_time FROM blog_posts')->fetchAll();
        $upd = db()->prepare('UPDATE blog_posts SET read_time = ? WHERE id = ?');
        foreach ($rows as $r) {
            $blocks = json_decode((string)($r['body'] ?? ''), true);
            if (!is_array($blocks)) continue;
            $text = '';
            $walk = function ($v) use (&$walk, &$text) {
                if (is_string($v)) { $text .= ' ' . $v; return; }
                if (is_array($v)) { foreach ($v as $vv) $walk($vv); }
            };
            $walk($blocks);
            $mins = max(1, (int)round(str_word_count(strip_tags($text)) / 200));
            $label = $mins . ' min';
            if ((string)$r['read_time'] !== $label) $upd->execute([$label, $r['id']]);
        }
    } catch (Throwable $e) {
        error_log('[api] migration: blog read_time — ' . substr($e->getMessage(), 0, 120));
    }
}

// Recovery-email tracking: records which recovery drip stage was sent to
// which member, so the daily recovery cron never spams (max 4 verify + 3
// complete emails per member) and never misses anyone. Added 2026-10-24 for
// the incomplete-signup recovery plan.
function migrateAddRecoveryEmailsTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS recovery_emails (
          id            BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
          user_id       CHAR(36)     NOT NULL,
          stage         VARCHAR(32)  NOT NULL,
          sent_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          UNIQUE KEY idx_re_user_stage (user_id, stage),
          KEY idx_re_sent (sent_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (recovery_emails) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

// Server-side onboarding draft column (2026-10-24): lets a member resume
// onboarding from any device instead of losing a localStorage-only draft.
function migrateAddOnboardingDraftColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'onboarding_draft'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN onboarding_draft MEDIUMTEXT DEFAULT NULL AFTER bio");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (onboarding_draft) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

// Optional sub-ethnicity (2026-10-24): e.g. ethnicity "South Asian" +
// sub-ethnicity "Indian" or "Pakistani". Displayed as "South Asian / Indian".
// Nullable, never required — members who prefer just the broad group skip it.
function migrateAddConversationReadColumns(): void
{
    try {
        foreach (['last_read_a', 'last_read_b'] as $col) {
            $cols = db()->query("SHOW COLUMNS FROM conversations LIKE '$col'")->fetchAll();
            if (!$cols) {
                db()->exec("ALTER TABLE conversations ADD COLUMN $col DATETIME DEFAULT NULL");
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (conversation read columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

function migrateAddInterestDeclinesTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS interest_declines (
          decliner_id CHAR(36) NOT NULL,
          sender_id   CHAR(36) NOT NULL,
          created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (decliner_id, sender_id),
          KEY idx_declines_sender (sender_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (interest_declines) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

function migrateAddDeletionFeedbackTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS account_deletion_feedback (
          id            CHAR(36)     NOT NULL PRIMARY KEY,
          user_id       CHAR(36)     NOT NULL,
          display_name  VARCHAR(120) DEFAULT NULL,
          email         VARCHAR(190) DEFAULT NULL,
          city          VARCHAR(120) DEFAULT NULL,
          country       VARCHAR(120) DEFAULT NULL,
          joined_at     DATETIME     DEFAULT NULL,
          reason        VARCHAR(64)  DEFAULT NULL,
          detail        TEXT         DEFAULT NULL,
          is_test       TINYINT(1)   NOT NULL DEFAULT 0,
          created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY idx_adf_created (created_at),
          KEY idx_adf_reason (reason)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (account_deletion_feedback) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

function migrateAddSubEthnicityColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'sub_ethnicity'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN sub_ethnicity VARCHAR(120) DEFAULT NULL AFTER ethnicity");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (sub_ethnicity) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Seed the curated community rooms.
 *
 * The frontend's DEFAULT_COMMUNITIES (src/lib/communityData.js) defines the
 * eight curated rooms (hyderabad, dubai, dallas, london, toronto, reverts,
 * parents, newlywed), and the daily community seeder writes posts into them —
 * but in remote mode the app lists rooms ONLY from the DB `communities`
 * table. Until this migration, that table held just `general` (plus QA debris),
 * so /community/dallas etc. rendered "Community not found" while seeded posts
 * piled up in rooms nobody could open. Idempotent: INSERT IGNORE.
 */
function migrateSeedDefaultCommunities(): void
{
    try {
        $rooms = [
            ['hyderabad', 'Hyderabad', '🇮🇳'],
            ['dubai',     'Dubai',     '🇦🇪'],
            ['dallas',    'Dallas',    '🇺🇸'],
            ['london',    'London',    '🇬🇧'],
            ['toronto',   'Toronto',   '🇨🇦'],
            ['reverts',   'Reverts',   '🧘'],
            ['parents',   'Parents',   '👨‍👩‍👧‍👦'],
            ['newlywed',  'Newlywed',  '💍'],
        ];
        $ins = db()->prepare(
            "INSERT IGNORE INTO communities (id, name, icon) VALUES (?, ?, ?)"
        );
        foreach ($rooms as [$id, $name, $icon]) {
            $ins->execute([$id, $name, $icon]);
        }
        // QA debris must never surface in member-facing lists.
        db()->exec("DELETE FROM replies WHERE post_id IN (SELECT id FROM posts WHERE community_id = 'qatestcommunity07')");
        db()->exec("DELETE FROM posts WHERE community_id = 'qatestcommunity07'");
        db()->exec("DELETE FROM communities WHERE id = 'qatestcommunity07'");
    } catch (Throwable $e) {
        error_log('[api] migration: seed default communities — ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Date of birth on users (2026-11-10, external-audit fixes): the Terms
 * require members to be 18+, but registration never collected a DOB and no
 * date_of_birth existed anywhere — the age rule was self-declared in
 * onboarding only. authRegister() now validates age >= 18 server-side and
 * stores it here. Also declared in db/schema.sql (marker digest).
 */
function migrateAddDateOfBirthColumn(): void
{
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM users')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        if (isset($existing['date_of_birth'])) return;
        try {
            db()->exec('ALTER TABLE users ADD COLUMN `date_of_birth` DATE DEFAULT NULL');
            error_log('[api] migration: added users.date_of_birth');
        } catch (Throwable $e) {
            error_log('[api] migration: could not add users.date_of_birth — ' . substr($e->getMessage(), 0, 120));
        }
    } catch (Throwable $e) {
        error_log('[api] migration (date of birth) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Wali link revocation timestamp (2026-11-10, external-audit fixes): a
 * revoked link can be restored by the member within 24h of revocation.
 * Without revoked_at there was no way to know when the 24h window ends.
 * Also declared in db/schema.sql (marker digest).
 */
function migrateAddWaliRevokedAtColumn(): void
{
    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM wali_links')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        if (isset($existing['revoked_at'])) return;
        try {
            db()->exec('ALTER TABLE wali_links ADD COLUMN `revoked_at` DATETIME DEFAULT NULL');
            error_log('[api] migration: added wali_links.revoked_at');
        } catch (Throwable $e) {
            error_log('[api] migration: could not add wali_links.revoked_at — ' . substr($e->getMessage(), 0, 120));
        }
    } catch (Throwable $e) {
        error_log('[api] migration (wali revoked_at) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Matchmaker subject consent (2026-11-10, external-audit fixes): a
 * matchmaker-submitted profile must NOT go live until the subject confirms
 * by email. Submission stores the subject's email + a consent token and
 * sits in status 'pending-consent' until the confirm endpoint flips it to
 * 'pending'. Admin approve is blocked while consent is outstanding.
 * Also declared in db/schema.sql (marker digest).
 */
function migrateAddMatchmakerConsentColumns(): void
{
    $additions = [
        'consent_token'       => 'VARCHAR(64) DEFAULT NULL',
        'consent_email'       => 'VARCHAR(320) DEFAULT NULL',
        'consent_confirmed_at' => 'DATETIME DEFAULT NULL',
        // Phase 3.3: 1 = consent_token holds a SHA-256 hash, not the raw
        // token (the raw token is itself 64-hex, so a flag — not format
        // sniffing — records which form a row is in).
        'consent_token_hashed' => 'TINYINT(1) NOT NULL DEFAULT 0',
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM matchmaker_profiles')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE matchmaker_profiles ADD COLUMN `$col` $def");
                error_log("[api] migration: added matchmaker_profiles.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add matchmaker_profiles.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (matchmaker consent columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Phase 3.3 — hash capability tokens at rest, IN PLACE (critic §1.5).
 *
 * Three bearer-capability tokens were stored in plaintext, so a DB or
 * backup leak yielded directly usable links: matchmaker consent tokens,
 * draft claim tokens, wali link tokens. This migration replaces each
 * stored raw token with its SHA-256 — the LINKS ALREADY SENT KEEP
 * WORKING, because every lookup now hashes the presented token (and the
 * code dual-reads raw values during the transition window).
 *
 * GUARDED + IDEMPOTENT — safe to run on every digest pass:
 *  - matchmaker_profiles: raw consent tokens are bin2hex (64 hex chars),
 *    the SAME shape as their hash, so a flag column decides: rows with
 *    consent_token_hashed = 0 are hashed and flagged; flagged rows are
 *    never touched again.
 *  - profile_drafts / wali_links: raw tokens are base64url (43 / 32
 *    chars), hashes are 64-hex — the formats are disjoint, so rows NOT
 *    matching ^[0-9a-f]{64}$ are hashed and hashed rows are skipped.
 *    Draft 'claimed-'/'dead-' tombstone markers are excluded explicitly.
 *  - profile_drafts.short_code widens CHAR(6) → CHAR(10) for the Phase
 *    3.2 code format; existing 6-char codes are untouched values.
 *
 * Declared in db/schema.sql too (this commit changes the digest, which
 * is what makes this pass run — the marker trap rule).
 */
/**
 * Phase 5.3 (2026-12-17): one-time normalization of stored profile
 * values, GUARDED + IDEMPOTENT. Case-canonical countries ("Uae" → "UAE")
 * and hobbies, known-misspelling cities ("Karchi" → "Karachi", "Any
 * City" → no city), and income values re-bucketed onto the ONE
 * non-overlapping band set for their currency — all through the same
 * ProfileService canonicalizers the write paths now use, so the
 * migration and the writers can never disagree. A row is only UPDATEd
 * when a value actually changes, so re-running is a no-op (rollback =
 * nothing to roll back; the transform is value-canonicalizing, and the
 * pre-migration state remains readable by every reader because readers
 * canonicalize on the way out too — see profilesFilterOptions).
 * Declared alongside a schema.sql digest bump in the same commit (the
 * marker trap rule). Post-deploy verification (PENDING-DEPLOY): filter
 * options contain no case-duplicates and a DB read shows no stored
 * country/hobby/income value outside its canonical set.
 */
function migrateNormalizeProfileValuesPhase5(): void
{
    try {
        if (!class_exists('ProfileService')) return;
        $rows = db()->query('SELECT user_id, city, country, hobbies, income_range, income_currency FROM profiles')->fetchAll();
        $upd = db()->prepare('UPDATE profiles SET city = ?, country = ?, hobbies = ?, income_range = ? WHERE user_id = ?');
        $changed = 0;
        foreach ($rows as $r) {
            $city = ProfileService::canonicalCity($r['city'] !== null ? (string)$r['city'] : null);
            $country = ProfileService::canonicalCountry($r['country'] !== null ? (string)$r['country'] : null);
            $hobbies = ProfileService::canonicalHobbies($r['hobbies'] !== null ? (string)$r['hobbies'] : null);
            $income = ProfileService::canonicalIncomeRange(
                $r['income_range'] !== null ? (string)$r['income_range'] : null,
                $r['income_currency'] !== null ? (string)$r['income_currency'] : null
            );
            if ($city !== ($r['city'] ?? null) || $country !== ($r['country'] ?? null)
                || $hobbies !== ($r['hobbies'] ?? null) || $income !== ($r['income_range'] ?? null)) {
                $upd->execute([$city, $country, $hobbies, $income, $r['user_id']]);
                $changed++;
            }
        }
        if ($changed) error_log("[api] migration: Phase 5.3 normalized {$changed} profile row(s)");
    } catch (Throwable $e) {
        error_log('[api] migration (phase5 normalize profile values) issue: ' . substr($e->getMessage(), 0, 160));
    }
}

function migrateHashCapabilityTokens(): void
{
    // Each block is independently guarded: a table that does not exist
    // yet (fresh install — schema.sql creates it with the new shape in
    // the same pass) must not block the other tables' updates.
    try {
        // matchmaker_profiles.consent_token — flag-guarded.
        $flagCols = db()->query("SHOW COLUMNS FROM matchmaker_profiles LIKE 'consent_token_hashed'")->fetchAll();
        if (!$flagCols) {
            db()->exec("ALTER TABLE matchmaker_profiles ADD COLUMN consent_token_hashed TINYINT(1) NOT NULL DEFAULT 0");
        }
        $n = db()->exec("UPDATE matchmaker_profiles
            SET consent_token = SHA2(consent_token, 256), consent_token_hashed = 1
            WHERE consent_token IS NOT NULL AND consent_token <> '' AND consent_token_hashed = 0");
        if ($n) error_log("[api] migration: hashed {$n} matchmaker consent token(s) in place");
    } catch (Throwable $e) {
        error_log('[api] migration (hash matchmaker consent tokens) issue: ' . substr($e->getMessage(), 0, 160));
    }

    try {
        // profile_drafts.claim_token — format-guarded.
        $n = db()->exec("UPDATE profile_drafts
            SET claim_token = SHA2(claim_token, 256)
            WHERE claim_token NOT REGEXP '^[0-9a-f]{64}$'
              AND claim_token NOT LIKE 'claimed-%' AND claim_token NOT LIKE 'dead-%'");
        if ($n) error_log("[api] migration: hashed {$n} draft claim token(s) in place");

        // profile_drafts.short_code — widen for the 10-char format.
        $scCols = db()->query("SHOW COLUMNS FROM profile_drafts LIKE 'short_code'")->fetchAll();
        $scType = strtolower((string)($scCols[0]['Type'] ?? ''));
        if ($scType !== '' && !str_contains($scType, '(10)')) {
            db()->exec("ALTER TABLE profile_drafts MODIFY COLUMN short_code CHAR(10) NOT NULL");
            error_log('[api] migration: widened profile_drafts.short_code to CHAR(10)');
        }
    } catch (Throwable $e) {
        error_log('[api] migration (hash draft claim tokens) issue: ' . substr($e->getMessage(), 0, 160));
    }

    try {
        // wali_links.token — format-guarded (token is the PRIMARY KEY;
        // updating it in place keeps every issued link valid via the
        // hash lookup in routes/wali.php).
        $n = db()->exec("UPDATE wali_links
            SET token = SHA2(token, 256)
            WHERE token NOT REGEXP '^[0-9a-f]{64}$'");
        if ($n) error_log("[api] migration: hashed {$n} wali link token(s) in place");
    } catch (Throwable $e) {
        error_log('[api] migration (hash wali tokens) issue: ' . substr($e->getMessage(), 0, 160));
    }
}

/**
 * Report appeals (2026-11-10, external-audit fixes): a reporter can appeal
 * a closed report, which reopens it for review. appeal_reason is the
 * reporter's free text; appeal_at is when it was filed. Also declared in
 * db/schema.sql (marker digest).
 */
function migrateAddReportAppealColumns(): void
{
    $additions = [
        'appeal_reason' => 'TEXT DEFAULT NULL',
        'appeal_at'     => 'DATETIME DEFAULT NULL',
    ];

    try {
        $existing = [];
        foreach (db()->query('SHOW COLUMNS FROM reports')->fetchAll() as $c) {
            $existing[strtolower((string)$c['Field'])] = true;
        }
        foreach ($additions as $col => $def) {
            if (isset($existing[$col])) continue;
            try {
                db()->exec("ALTER TABLE reports ADD COLUMN `$col` $def");
                error_log("[api] migration: added reports.$col");
            } catch (Throwable $e) {
                error_log("[api] migration: could not add reports.$col — " . substr($e->getMessage(), 0, 120));
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (report appeal columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Per-user message rate limiting (2026-11-10, external-audit fixes):
 * sendMessage() counts recent messages by sender_id, so the count needs an
 * index on (sender_id, created_at) or every message send scans the table.
 * Also declared in db/schema.sql (marker digest).
 */
function migrateAddMessageSenderIndex(): void
{
    try {
        foreach (db()->query("SHOW INDEX FROM messages WHERE Key_name = 'idx_messages_sender'")->fetchAll() as $_) {
            return;
        }
        try {
            db()->exec('CREATE INDEX idx_messages_sender ON messages (sender_id, created_at)');
            error_log('[api] migration: added messages idx_messages_sender');
        } catch (Throwable $e) {
            error_log('[api] migration: messages sender index — ' . substr($e->getMessage(), 0, 120));
        }
    } catch (Throwable $e) {
        error_log('[api] migration (message sender index) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Phase 7.1 (2026-12-17): the two indexes that existed ONLY in
 * db/schema.sql. On a mature database the schema loop never runs, so a
 * database whose contact_messages / pageviews tables were created by
 * the migrate CREATE bodies (which lacked these keys) never got them.
 * Idempotent: each key is probed with SHOW INDEX and added only when
 * missing — a no-op on production, where the schema-created tables
 * already carry both. The reverse drift (migrate-only indexes
 * idx_profiles_seeded / idx_wali_user) is fixed by declaring them in
 * schema.sql; the two-way conformance test in
 * tests/admin-routing-test.php guards both directions.
 */
function migrateAddConformanceIndexes(): void
{
    $wanted = [
        'contact_messages' => ['idx_contact_spam' => 'is_spam'],
        'pageviews'        => ['idx_pv_channel' => 'channel, created_at'],
    ];
    foreach ($wanted as $table => $indexes) {
        foreach ($indexes as $name => $cols) {
            try {
                $found = db()->query("SHOW INDEX FROM `$table` WHERE Key_name = '$name'")->fetchAll();
                if ($found) continue;
                db()->exec("ALTER TABLE `$table` ADD KEY `$name` ($cols)");
                error_log("[api] migration: added $table.$name");
            } catch (Throwable $e) {
                error_log("[api] migration: $table.$name — " . substr($e->getMessage(), 0, 120));
            }
        }
    }
}

/**
 * Repair seeded profile photos (2026-11-10, fix-everything leftover #16).
 *
 * ROOT CAUSE: the seeder wrote photos to php-api/uploads/photos/<uid>/
 * (deployed under public_html/api/uploads/ — INSIDE the web root), but
 * photoServe() only serves files under photoBaseDir(), which resolves to
 * $HOME/uploads/photos (outside the web root). Every seeded public photo
 * therefore 404d at serve time, and the files were also directly fetchable
 * over HTTP, bypassing the photo tiers entirely.
 *
 * Repair, for seeded profiles only (real members' photos were always
 * written by photoUpload() into photoBaseDir()):
 *   - photo already under the current base → leave it.
 *   - file exists at the stored (legacy) path → copy it into
 *     photoBaseDir()/<uid>/, point photo_url at the copy, and unlink the
 *     legacy file (closes the direct-HTTP hole).
 *   - file missing entirely → photo_url NULL so the UI falls back cleanly
 *     to the initials monogram (never a broken-image icon).
 * Idempotent: after the first run every seeded row is either under the
 * base or NULL, so later runs find nothing to do.
 */
function migrateRepairSeededPhotoPaths(): void
{
    try {
        if (!function_exists('photoBaseDir')) return;
        $base = realpath(photoBaseDir()) ?: photoBaseDir();
        $rows = db()->query(
            "SELECT user_id, photo_url FROM profiles WHERE is_seeded = 1 AND photo_url IS NOT NULL AND photo_url <> ''"
        )->fetchAll();
        $copied = 0;
        $cleared = 0;
        foreach ($rows as $row) {
            $stored = (string)$row['photo_url'];
            $real = realpath($stored) ?: '';
            if ($real !== '' && strncmp($real, $base, strlen($base)) === 0) continue;
            if ($real !== '' && is_file($real)) {
                $destDir = $base . '/' . (string)$row['user_id'];
                if (!is_dir($destDir)) {
                    @mkdir($destDir, 0755, true);
                }
                $dest = $destDir . '/' . basename($stored);
                if (@copy($real, $dest)) {
                    db()->prepare('UPDATE profiles SET photo_url = ? WHERE user_id = ?')
                        ->execute([$dest, (string)$row['user_id']]);
                    // The legacy copy lived inside the web root and was
                    // fetchable over plain HTTP with no tier check.
                    @unlink($real);
                    $copied++;
                }
            } else {
                db()->prepare('UPDATE profiles SET photo_url = NULL WHERE user_id = ?')
                    ->execute([(string)$row['user_id']]);
                $cleared++;
            }
        }
        if ($copied > 0 || $cleared > 0) {
            error_log("[api] migration: repaired seeded photos — copied {$copied}, cleared {$cleared}");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (seeded photo repair) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Bio unification (Phase 2.1, 2026-12-17): ONE bio field, ONE column.
 *
 * Determination: the wizard's "About you" and Settings' "Bio" both write
 * profiles.bio through the same endpoint (PUT /api/profiles/me) — there
 * is no second member bio column. The one real split in stored data:
 * members whose only story text sits in profiles.about_family (written
 * by the Biodata Maker / introduction-draft claim flows, which collect
 * family text but not always a bio) while profiles.bio is empty. The
 * completeness rule and ProfileCard already treat about_family as the
 * bio fallback, so those members' stories were effectively their bio —
 * just stored in the wrong column.
 *
 * Merge rule: bio empty + about_family non-empty → bio takes the
 * about_family text (the longer — only — non-empty value wins).
 * about_family itself is KEPT (it is also a genuine family field; no
 * member text is ever deleted or overwritten by this migration). When
 * BOTH are non-empty they hold distinct facts and nothing is touched.
 * Guarded + idempotent: after a fill, bio is non-empty, so later passes
 * find nothing to do. Every fill is counted and logged.
 */
function migrateUnifyBioField(): void
{
    try {
        $rows = db()->query(
            "SELECT user_id FROM profiles
             WHERE (bio IS NULL OR TRIM(bio) = '')
               AND about_family IS NOT NULL AND TRIM(about_family) <> ''"
        )->fetchAll();
        $filled = 0;
        foreach ($rows as $row) {
            $stmt = db()->prepare(
                "UPDATE profiles SET bio = about_family
                 WHERE user_id = ? AND (bio IS NULL OR TRIM(bio) = '')"
            );
            $stmt->execute([(string)$row['user_id']]);
            $filled += $stmt->rowCount();
        }
        if ($filled > 0) {
            error_log("[api] migration: bio unification filled profiles.bio from about_family for {$filled} profile(s)");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (bio unification) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * First Connections opt-in (2026-11-11): profiles.open_to_intros — the
 * member's own choice to be suggested to brand-new members as a first
 * connection. Default 0 (off): nobody is put forward until they opt in
 * from Settings. Also declared in db/schema.sql (marker digest).
 */
function migrateAddOpenToIntrosColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'open_to_intros'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN open_to_intros TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_family_view");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (open_to_intros) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Mute table (2026-11-15, Batch A): one-way silent muting, distinct from
 * blocks. Also declared in db/schema.sql (marker digest bump 2026-11-15b).
 */
function migrateAddMutesTable(): void
{
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS mutes (
          muter_id CHAR(36) NOT NULL,
          muted_id CHAR(36) NOT NULL,
          created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          PRIMARY KEY (muter_id, muted_id),
          KEY idx_mutes_muted (muted_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('[api] migration (mutes) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Pageview attribution columns (2026-11-15, Batch B): referrer_path,
 * channel, utm_source/medium/campaign on pageviews. Also declared in
 * db/schema.sql (marker digest bump 2026-11-15b).
 */
function migrateAddPageviewAttributionColumns(): void
{
    try {
        $have = [];
        foreach (db()->query("SHOW COLUMNS FROM pageviews")->fetchAll() as $c) {
            $have[(string)$c['Field']] = true;
        }
        $add = [
            'referrer_path' => "VARCHAR(255) DEFAULT NULL AFTER referrer_host",
            'channel'       => "VARCHAR(32) DEFAULT NULL AFTER referrer_path",
            'utm_source'    => "VARCHAR(120) DEFAULT NULL AFTER channel",
            'utm_medium'    => "VARCHAR(120) DEFAULT NULL AFTER utm_source",
            'utm_campaign'  => "VARCHAR(160) DEFAULT NULL AFTER utm_medium",
        ];
        foreach ($add as $col => $def) {
            if (!isset($have[$col])) {
                db()->exec("ALTER TABLE pageviews ADD COLUMN {$col} {$def}");
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (pageview attribution) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/** Wali link expiry column (2026-12-14). Declared in schema.sql. */
function migrateAddWaliExpiryColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM wali_links LIKE 'expires_at'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE wali_links ADD COLUMN expires_at DATETIME DEFAULT NULL AFTER revoked_at");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (wali expiry) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/** Marja opt-in column (2026-12-14). Declared in schema.sql. */
function migrateAddMarjaVisibleColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'marja_visible'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN marja_visible TINYINT(1) NOT NULL DEFAULT 0 AFTER open_to_intros");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (marja_visible) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Signup attribution columns on users (2026-12-14; signup_landing_path
 * added 2026-12-16 for the durable first-touch capture). Declared in
 * schema.sql — the schema change is what makes this run on production.
 */
function migrateAddSignupAttributionColumns(): void
{
    try {
        $have = [];
        foreach (db()->query("SHOW COLUMNS FROM users")->fetchAll() as $c) {
            $have[(string)$c['Field']] = true;
        }
        $add = [
            'signup_utm_source'    => "VARCHAR(120) DEFAULT NULL",
            'signup_utm_medium'    => "VARCHAR(120) DEFAULT NULL",
            'signup_utm_campaign'  => "VARCHAR(160) DEFAULT NULL",
            'signup_referrer_host' => "VARCHAR(255) DEFAULT NULL",
            'signup_landing_path'  => "VARCHAR(255) DEFAULT NULL",
        ];
        foreach ($add as $col => $def) {
            if (!isset($have[$col])) {
                db()->exec("ALTER TABLE users ADD COLUMN {$col} {$def}");
            }
        }
    } catch (Throwable $e) {
        error_log('[api] migration (signup attribution) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Social Scheduler tables (Phase 1, 2026-11-21): connected platform
 * accounts (tokens encrypted at rest), scheduled posts, and one target
 * row per post×account. Declared identically in db/schema.sql — the
 * schema.sql digest change is what makes migrateSchema() run this on
 * production (see the marker rule at the top of this file).
 */
function migrateAddSocialSchedulerTables(): void
{
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS social_accounts (
                id                  CHAR(36)     NOT NULL PRIMARY KEY,
                platform            VARCHAR(16)  NOT NULL,
                platform_account_id VARCHAR(128) NOT NULL,
                account_name        VARCHAR(255) DEFAULT NULL,
                access_token_enc    TEXT         DEFAULT NULL,
                refresh_token_enc   TEXT         DEFAULT NULL,
                token_expires_at    DATETIME     DEFAULT NULL,
                scopes              VARCHAR(500) DEFAULT NULL,
                status              VARCHAR(16)  NOT NULL DEFAULT 'connected',
                consecutive_failures INT         NOT NULL DEFAULT 0,
                created_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_social_account (platform, platform_account_id),
                KEY idx_social_accounts_platform (platform, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        db()->exec(
            "CREATE TABLE IF NOT EXISTS social_posts (
                id                CHAR(36)     NOT NULL PRIMARY KEY,
                caption           TEXT         NOT NULL,
                caption_overrides TEXT         DEFAULT NULL,
                first_comment     TEXT         DEFAULT NULL,
                media_path        VARCHAR(500) DEFAULT NULL,
                media_type        VARCHAR(16)  DEFAULT NULL,
                media_url         VARCHAR(1000) DEFAULT NULL,
                thumbnail_path    VARCHAR(500) DEFAULT NULL,
                media_purged_at   DATETIME     DEFAULT NULL,
                media_purge_note  VARCHAR(255) DEFAULT NULL,
                scheduled_at      DATETIME     DEFAULT NULL,
                status            VARCHAR(16)  NOT NULL DEFAULT 'draft',
                source            VARCHAR(16)  NOT NULL DEFAULT 'manual',
                caption_hash      CHAR(64)     DEFAULT NULL,
                created_by        CHAR(36)     DEFAULT NULL,
                created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                KEY idx_social_posts_due (status, scheduled_at),
                UNIQUE KEY uq_social_posts_caption_hash (caption_hash)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        // Column ensures for installs where the tables landed before the
        // autopilot columns were added (CREATE TABLE IF NOT EXISTS cannot
        // add columns to an existing table).
        $ensures = [
            'social_accounts' => ['consecutive_failures' => 'INT NOT NULL DEFAULT 0'],
            'social_posts' => [
                'source' => "VARCHAR(16) NOT NULL DEFAULT 'manual'",
                'caption_hash' => 'CHAR(64) DEFAULT NULL',
                'first_comment' => 'TEXT DEFAULT NULL',
            ],
        ];
        foreach ($ensures as $table => $cols) {
            $have = [];
            foreach (db()->query("SHOW COLUMNS FROM {$table}")->fetchAll() as $c) {
                $have[(string)$c['Field']] = true;
            }
            foreach ($cols as $col => $def) {
                if (!isset($have[$col])) {
                    db()->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
                }
            }
        }
        try {
            db()->exec('ALTER TABLE social_posts ADD UNIQUE KEY uq_social_posts_caption_hash (caption_hash)');
        } catch (Throwable) {
            // Index already exists (fresh install path above) — fine.
        }
        db()->exec(
            "CREATE TABLE IF NOT EXISTS social_post_targets (
                id                CHAR(36)     NOT NULL PRIMARY KEY,
                post_id           CHAR(36)     NOT NULL,
                social_account_id CHAR(36)     NOT NULL,
                platform          VARCHAR(16)  NOT NULL,
                status            VARCHAR(16)  NOT NULL DEFAULT 'pending',
                platform_post_id  VARCHAR(255) DEFAULT NULL,
                platform_url      VARCHAR(1000) DEFAULT NULL,
                error             TEXT         DEFAULT NULL,
                attempts          INT          NOT NULL DEFAULT 0,
                published_at      DATETIME     DEFAULT NULL,
                created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_social_target (post_id, social_account_id),
                KEY idx_social_targets_post (post_id),
                KEY idx_social_targets_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration (social scheduler tables) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Storage lifecycle columns on social_posts (2026-11-21): the publish
 * cron's purge sweep records when/why the server copy of a post's media
 * was deleted (media_purged_at / media_purge_note). Also declared in
 * db/schema.sql, whose digest change reopens the migration pass.
 */
function migrateAddSocialStorageColumns(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM social_posts LIKE 'media_purged_at'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE social_posts ADD COLUMN media_purged_at DATETIME DEFAULT NULL AFTER media_url");
        }
        $cols = db()->query("SHOW COLUMNS FROM social_posts LIKE 'media_purge_note'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE social_posts ADD COLUMN media_purge_note VARCHAR(255) DEFAULT NULL AFTER media_purged_at");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (social storage columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Custom-thumbnail column on social_posts (2026-11-21): the story loop
 * ships a viral-moment thumbnail image with each ingested reel; the
 * path is stored here and the publisher applies it to YouTube via
 * thumbnails.set after a successful upload (best-effort). Also declared
 * in db/schema.sql, whose digest change reopens the migration pass.
 */
function migrateAddSocialThumbnailColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM social_posts LIKE 'thumbnail_path'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE social_posts ADD COLUMN thumbnail_path VARCHAR(500) DEFAULT NULL AFTER media_url");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (social thumbnail column) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * First-comment column on social_posts (2026-11-23): the story loop
 * composes a contrarian first comment per story (the Page taking the
 * unpopular side, to start an argument in the comments) and passes it
 * at ingest; the publisher posts it verbatim as the automatic first
 * comment on Facebook/Instagram when present, falling back to the
 * caption's hook question when NULL. Also declared in db/schema.sql,
 * whose digest change reopens the migration pass.
 */
/**
 * Photo focal point (2026-11-29): photo_focus_x / photo_focus_y on
 * profiles — the member's drag-to-position choice from the photo
 * editor (percentages 0-100, NULL = automatic framing). Also declared
 * in db/schema.sql, whose digest change reopens the migration pass.
 */
function migrateAddPhotoFocusColumns(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'photo_focus_x'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN photo_focus_x INT DEFAULT NULL AFTER photo_url");
        }
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'photo_focus_y'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN photo_focus_y INT DEFAULT NULL AFTER photo_focus_x");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (photo focus columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

function migrateAddSocialFirstCommentColumn(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM social_posts LIKE 'first_comment'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE social_posts ADD COLUMN first_comment TEXT DEFAULT NULL AFTER caption_overrides");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (social first comment column) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Publishing reliability layer (2026-11-22): watchdog backoff columns
 * on social_post_targets (retry_attempts / next_retry_at — a target
 * that keeps failing is retried on an exponential schedule and marked
 * 'dead' after 6 watchdog attempts instead of rotting silently), plus
 * the social_state key/value table (publisher heartbeat + the hourly
 * reconciliation gate). Also declared in db/schema.sql, whose digest
 * change reopens the migration pass.
 */
function migrateAddSocialReliability(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM social_post_targets LIKE 'retry_attempts'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE social_post_targets ADD COLUMN retry_attempts INT NOT NULL DEFAULT 0 AFTER attempts");
        }
        $cols = db()->query("SHOW COLUMNS FROM social_post_targets LIKE 'next_retry_at'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE social_post_targets ADD COLUMN next_retry_at DATETIME DEFAULT NULL AFTER retry_attempts");
        }
        db()->exec(
            "CREATE TABLE IF NOT EXISTS social_state (
                state_key   VARCHAR(64) NOT NULL PRIMARY KEY,
                state_value TEXT        DEFAULT NULL,
                updated_at  DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration (social reliability) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Admin blind-spots batch (2026-12-14): member email unsubscribe +
 * matched status on users, pending-ID purge stamp on verifications,
 * pause-vs-deletion kind on account_deletion_feedback, and the
 * admin_cost_ledger / admin_nudges tables. All additive and probed;
 * also declared in db/schema.sql, whose digest change reopens the
 * migration pass. Every reader/writer of these columns also has a
 * pre-migration fallback, so live never 500s if this has not run yet.
 */
function migrateAddAdminOpsTables(): void
{
    $addCol = static function (string $table, string $col, string $def): void {
        try {
            $cols = db()->query("SHOW COLUMNS FROM {$table} LIKE '{$col}'")->fetchAll();
            if (!$cols) {
                db()->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
            }
        } catch (Throwable $e) {
            error_log("[api] migration (admin ops {$table}.{$col}) issue: " . substr($e->getMessage(), 0, 120));
        }
    };
    $addCol('users', 'email_unsubscribed_at', 'DATETIME DEFAULT NULL');
    $addCol('users', 'matched_status', 'VARCHAR(20) DEFAULT NULL');
    $addCol('users', 'matched_at', 'DATETIME DEFAULT NULL');
    $addCol('verifications', 'purged_at', 'DATETIME DEFAULT NULL');
    $addCol('account_deletion_feedback', 'kind', "VARCHAR(16) NOT NULL DEFAULT 'deletion'");
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS admin_cost_ledger (
                id           CHAR(36)     NOT NULL PRIMARY KEY,
                label        VARCHAR(160) NOT NULL,
                category     VARCHAR(60)  NOT NULL DEFAULT 'other',
                amount_cents BIGINT       NOT NULL DEFAULT 0,
                currency     VARCHAR(3)   NOT NULL DEFAULT 'USD',
                incurred_on  DATE         NOT NULL,
                note         VARCHAR(500) DEFAULT NULL,
                created_by   VARCHAR(320) DEFAULT NULL,
                created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_cost_incurred (incurred_on)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        db()->exec(
            "CREATE TABLE IF NOT EXISTS admin_nudges (
                id           CHAR(36)    NOT NULL PRIMARY KEY,
                user_id      CHAR(36)    NOT NULL,
                segment      VARCHAR(40) NOT NULL,
                sent_at      DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                converted_at DATETIME    DEFAULT NULL,
                KEY idx_nudge_user_segment (user_id, segment, sent_at),
                KEY idx_nudge_segment (segment, sent_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('[api] migration (admin ops tables) issue: ' . substr($e->getMessage(), 0, 120));
    }
}

/**
 * Signature MVP tables (2026-12-14): photo reveals + access audit, family
 * introduction stages + events, biodata expiring shares + view log, and
 * profiles.paused_visibility for one-tap pause restore. All additive and
 * probed; also declared in db/schema.sql, whose digest change reopens the
 * migration pass. Every reader/writer also has a pre-migration fallback
 * (empty grants/log, implicit interest stage, share endpoints 503 with a
 * plain message), so live never 500s if this has not run yet.
 */
function migrateAddSignatureMvpTables(): void
{
    try {
        $cols = db()->query("SHOW COLUMNS FROM profiles LIKE 'paused_visibility'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE profiles ADD COLUMN paused_visibility VARCHAR(16) DEFAULT NULL AFTER visibility");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (paused_visibility) issue: ' . substr($e->getMessage(), 0, 120));
    }
    $tables = [
        "CREATE TABLE IF NOT EXISTS photo_reveals (
            id CHAR(36) NOT NULL PRIMARY KEY,
            owner_id CHAR(36) NOT NULL,
            viewer_id CHAR(36) NOT NULL,
            expires_at DATETIME NOT NULL,
            revoked_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_photo_reveal_pair (owner_id, viewer_id),
            KEY idx_photo_reveal_viewer (viewer_id, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS photo_access_log (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            owner_id CHAR(36) NOT NULL,
            viewer_id CHAR(36) NOT NULL,
            via VARCHAR(16) NOT NULL DEFAULT 'members',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_photo_access_owner (owner_id, created_at),
            KEY idx_photo_access_pair (owner_id, viewer_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS family_introductions (
            id CHAR(36) NOT NULL PRIMARY KEY,
            user_a CHAR(36) NOT NULL,
            user_b CHAR(36) NOT NULL,
            stage VARCHAR(24) NOT NULL DEFAULT 'interest',
            pending_stage VARCHAR(24) DEFAULT NULL,
            pending_by CHAR(36) DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            declined_by CHAR(36) DEFAULT NULL,
            declined_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_family_intro_pair (user_a, user_b)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS family_introduction_events (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            intro_id CHAR(36) NOT NULL,
            actor_id CHAR(36) NOT NULL,
            event VARCHAR(24) NOT NULL,
            from_stage VARCHAR(24) DEFAULT NULL,
            to_stage VARCHAR(24) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_family_event_intro (intro_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS biodata_shares (
            id CHAR(36) NOT NULL PRIMARY KEY,
            token VARCHAR(64) NOT NULL,
            user_id CHAR(36) NOT NULL,
            data_enc MEDIUMTEXT NOT NULL,
            template VARCHAR(20) NOT NULL DEFAULT 'essential',
            lang VARCHAR(5) NOT NULL DEFAULT 'en',
            expires_at DATETIME NOT NULL,
            revoked_at DATETIME DEFAULT NULL,
            view_count INT NOT NULL DEFAULT 0,
            last_viewed_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_biodata_share_token (token),
            KEY idx_biodata_share_user (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS biodata_share_views (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            share_id CHAR(36) NOT NULL,
            viewer_hash CHAR(64) NOT NULL,
            viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_biodata_view_share (share_id, viewed_at),
            KEY idx_biodata_view_pair (share_id, viewer_hash, viewed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
    foreach ($tables as $sql) {
        try {
            db()->exec($sql);
        } catch (Throwable $e) {
            error_log('[api] migration (signature MVP tables) issue: ' . substr($e->getMessage(), 0, 120));
        }
    }
}

function migrateAddConversationClosedColumns(): void
{
    // Polite unmatch (2026-12-17): conversations gain closed_at/closed_by.
    // Literal SHOW COLUMNS probes only — this server's MariaDB rejects the
    // prepared form (see the usersColumnExists lesson in util history).
    try {
        $cols = db()->query("SHOW COLUMNS FROM conversations LIKE 'closed_at'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE conversations ADD COLUMN closed_at DATETIME DEFAULT NULL AFTER last_read_b");
        }
        $cols = db()->query("SHOW COLUMNS FROM conversations LIKE 'closed_by'")->fetchAll();
        if (!$cols) {
            db()->exec("ALTER TABLE conversations ADD COLUMN closed_by CHAR(36) DEFAULT NULL AFTER closed_at");
        }
    } catch (Throwable $e) {
        error_log('[api] migration (conversation closed columns) issue: ' . substr($e->getMessage(), 0, 120));
    }
}
