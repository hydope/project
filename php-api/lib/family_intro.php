<?php
// Family Introduction stages (2026-12-14 signature MVP).
//
// A mutual pair moves through interest -> wali approval -> family call ->
// istikhara/meeting -> decision. Advancing always needs BOTH sides: the
// first tap records a proposal (pending_stage/pending_by), the other
// side's tap confirms it. Either side may decline respectfully at any
// point; only the person who declined can reopen. No chat content is ever
// read here — stages are explicit member actions only.

declare(strict_types=1);

const FAMILY_STAGES = ['interest', 'wali_approval', 'family_call', 'istikhara_meeting', 'decision'];

const FAMILY_STAGE_LABELS = [
    'interest' => 'Mutual interest',
    'wali_approval' => 'Wali / family approval',
    'family_call' => 'Family call',
    'istikhara_meeting' => 'Istikhara & meeting',
    'decision' => 'Decision',
];

function familyStageLabel(string $stage): string
{
    return FAMILY_STAGE_LABELS[$stage] ?? $stage;
}

function familyNextStage(string $stage): ?string
{
    $i = array_search($stage, FAMILY_STAGES, true);
    if ($i === false || $i >= count(FAMILY_STAGES) - 1) return null;
    return FAMILY_STAGES[$i + 1];
}

/** Canonical pair ordering, same rule as conversations (user_a < user_b). */
function familyPair(string $a, string $b): array
{
    return $a < $b ? [$a, $b] : [$b, $a];
}

/**
 * Pure transition. $state: stage, pending_stage, pending_by, status,
 * declined_by. $action: advance|decline|reopen. Returns
 * ['ok'=>bool, 'error'=>?string, 'state'=>array, 'event'=>?string]
 * where event is proposed|confirmed|completed|declined|reopened.
 */
function familyIntroTransition(array $state, string $actorId, string $action): array
{
    $stage = in_array($state['stage'] ?? '', FAMILY_STAGES, true) ? (string)$state['stage'] : 'interest';
    $status = (string)($state['status'] ?? 'active');
    $pendingStage = $state['pending_stage'] ?? null;
    $pendingBy = $state['pending_by'] ?? null;
    $declinedBy = $state['declined_by'] ?? null;
    $next = [
        'stage' => $stage,
        'pending_stage' => $pendingStage,
        'pending_by' => $pendingBy,
        'status' => $status,
        'declined_by' => $declinedBy,
    ];
    $fail = static fn(string $msg): array => ['ok' => false, 'error' => $msg, 'state' => $next, 'event' => null];

    if ($action === 'decline') {
        if ($status === 'declined') return $fail('This introduction is already closed.');
        if ($status === 'completed') return $fail('This introduction is already complete.');
        $next['status'] = 'declined';
        $next['pending_stage'] = null;
        $next['pending_by'] = null;
        $next['declined_by'] = $actorId;
        return ['ok' => true, 'error' => null, 'state' => $next, 'event' => 'declined'];
    }

    if ($action === 'reopen') {
        if ($status !== 'declined') return $fail('Only a closed introduction can be reopened.');
        if ((string)$declinedBy !== $actorId) {
            return $fail('Only the person who closed this introduction can reopen it.');
        }
        $next['status'] = 'active';
        $next['declined_by'] = null;
        $next['pending_stage'] = null;
        $next['pending_by'] = null;
        return ['ok' => true, 'error' => null, 'state' => $next, 'event' => 'reopened'];
    }

    if ($action !== 'advance') return $fail('Unknown action.');
    if ($status === 'declined') return $fail('This introduction is closed.');
    if ($status === 'completed') return $fail('This introduction is already complete.');

    // At the decision stage, advancing means "we have decided to proceed";
    // it still needs both sides, via a pending proposal for 'decision'
    // itself (there is no stage after it).
    $target = familyNextStage($stage) ?? 'decision';

    if ($pendingStage !== null && $pendingBy !== null) {
        if ((string)$pendingBy === $actorId) {
            return $fail('You have already suggested the next step — it is with the other side now.');
        }
        // The other side proposed; this tap confirms.
        $next['stage'] = (string)$pendingStage;
        $next['pending_stage'] = null;
        $next['pending_by'] = null;
        if ($stage === 'decision' && (string)$pendingStage === 'decision') {
            $next['status'] = 'completed';
            return ['ok' => true, 'error' => null, 'state' => $next, 'event' => 'completed'];
        }
        return ['ok' => true, 'error' => null, 'state' => $next, 'event' => 'confirmed'];
    }

    $next['pending_stage'] = $target;
    $next['pending_by'] = $actorId;
    return ['ok' => true, 'error' => null, 'state' => $next, 'event' => 'proposed'];
}

/** Member-facing payload for one pair, from the viewer's side. */
function familyIntroPayload(?array $row, string $viewerId): array
{
    $stage = $row && in_array($row['stage'] ?? '', FAMILY_STAGES, true) ? (string)$row['stage'] : 'interest';
    $status = $row ? (string)($row['status'] ?? 'active') : 'active';
    $pendingStage = $row['pending_stage'] ?? null;
    $pendingBy = $row['pending_by'] ?? null;
    return [
        'stage' => $stage,
        'stageLabel' => familyStageLabel($stage),
        'stages' => array_map(
            static fn(string $s): array => ['key' => $s, 'label' => familyStageLabel($s)],
            FAMILY_STAGES
        ),
        'nextStage' => $status === 'active' ? (familyNextStage($stage) ?? 'decision') : null,
        'nextStageLabel' => $status === 'active'
            ? ($stage === 'decision' ? 'Decided to proceed' : familyStageLabel(familyNextStage($stage) ?? 'decision'))
            : null,
        'status' => $status,
        'pendingStage' => $pendingStage,
        'pendingStageLabel' => $pendingStage ? familyStageLabel((string)$pendingStage) : null,
        'pendingByMe' => $pendingBy !== null && (string)$pendingBy === $viewerId,
        'waitingOnMe' => $pendingBy !== null && (string)$pendingBy !== $viewerId && $status === 'active',
        'declinedByMe' => $status === 'declined' && (string)($row['declined_by'] ?? '') === $viewerId,
        'updatedAt' => $row['updated_at'] ?? null,
    ];
}

/**
 * Load the pair's introduction row, or null when none exists yet (the
 * implicit stage is 'interest') or the table is not migrated yet.
 */
function familyIntroRow(string $a, string $b): ?array
{
    [$ua, $ub] = familyPair($a, $b);
    try {
        $stmt = db()->prepare('SELECT * FROM family_introductions WHERE user_a = ? AND user_b = ? LIMIT 1');
        $stmt->execute([$ua, $ub]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Wali-facing stage list for one member: stage + the other member's first
 * name/city only — no messages, no contact details. Empty pre-migration.
 */
function familyIntrosForWali(string $userId): array
{
    try {
        $stmt = db()->prepare(
            'SELECT f.stage, f.pending_stage, f.status, f.updated_at,
                    CASE WHEN f.user_a = ? THEN f.user_b ELSE f.user_a END AS other_id
               FROM family_introductions f
              WHERE f.user_a = ? OR f.user_b = ?
              ORDER BY f.updated_at DESC LIMIT 10'
        );
        $stmt->execute([$userId, $userId, $userId]);
        $rows = $stmt->fetchAll();
    } catch (Throwable) {
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        $name = 'Member';
        $city = null;
        try {
            $p = db()->prepare('SELECT display_name, city FROM profiles WHERE user_id = ? LIMIT 1');
            $p->execute([(string)$row['other_id']]);
            $prof = $p->fetch();
            if (is_array($prof)) {
                $name = trim((string)($prof['display_name'] ?? '')) ?: 'Member';
                $city = $prof['city'] ?? null;
            }
        } catch (Throwable) {
            // Name is decoration; the stage is the point.
        }
        $out[] = [
            'otherName' => $name,
            'otherCity' => $city,
            'stage' => (string)$row['stage'],
            'stageLabel' => familyStageLabel((string)$row['stage']),
            'pendingStageLabel' => !empty($row['pending_stage'])
                ? familyStageLabel((string)$row['pending_stage']) : null,
            'status' => (string)$row['status'],
            'updatedAt' => $row['updated_at'] ?? null,
        ];
    }
    return $out;
}
