<?php
/**
 * Member capability gates — ONE definition of what an account may do,
 * and the ONLY source of the copy that describes it (Phase 2.2, D3).
 *
 * Decision D3 (approved 2026-12-17): interests ARE allowed for
 * unverified members; messaging and publishing are verified-only. An
 * admin can restore the interest gate from the panel
 * (interest_require_verified) — the gate function reads that setting,
 * so enforcement and copy move together.
 *
 * Every enforcement point (profileInterest, messaging's
 * requireVerifiedEmail rule, and the wizard's Publish action — the
 * button state and publish()'s refusal, both client-side from
 * canPublish) and every surface that TALKS about the gates (site-wide
 * verify banner, verify-pending page, the wizard's Publish button)
 * derives from memberGates() below. Profile-content STORAGE is
 * deliberately NOT an enforcement point (Round-3, 2026-12-18):
 * profileUpdate saves every valid field for unverified members too —
 * verification gates the publish action and messaging, never the
 * member's own stored words. Copy
 * is generated here, never hand-written per page, so it cannot drift
 * from behaviour again (the pre-Phase-2 site said both "interests need
 * verification" and "interests are open" in different places).
 *
 * Pure function of (emailVerified, interestRequireVerified) so the
 * offline probe (tests/member-gates-probe.php) can exercise the exact
 * shipped logic without a database — the member_predicates.php pattern.
 */

declare(strict_types=1);

function memberGates(bool $emailVerified, bool $interestRequireVerified): array
{
    $canSendInterest = $emailVerified || !$interestRequireVerified;
    $canMessage = $emailVerified;
    $canPublish = $emailVerified;

    // ── Generated copy ────────────────────────────────────────────────
    // What an unverified member can still do RIGHT NOW.
    $canNow = 'finish your profile, browse members and be found by other families'
        . ($canSendInterest ? ', and send interests' : '');
    // What verification unlocks.
    $unlocks = [];
    if (!$canSendInterest) $unlocks[] = 'sending interests';
    $unlocks[] = 'messaging a match';
    $unlocks[] = 'publishing your profile';
    $unlockText = implode(', ', $unlocks);

    return [
        'emailVerified' => $emailVerified,
        'canSendInterest' => $canSendInterest,
        'canMessage' => $canMessage,
        'canPublish' => $canPublish,
        // The reason sits ON the disabled Publish button (Phase 2.2) —
        // never a note discovered after a silent click.
        'publishBlockReason' => $canPublish ? '' : 'Verify your email to publish',
        'interestBlockReason' => $canSendInterest ? '' : 'Verify your email to express interest.',
        'messageBlockReason' => $canMessage ? '' : 'Verify your email to message a match.',
        'copy' => [
            // Site-wide banner (wizard + dashboard).
            'banner' => $emailVerified
                ? ''
                : 'Verify your email to unlock ' . $unlockText . '. Check your inbox for the verification link — it may be in spam.',
            // Verify-pending page: what is open now / what verify unlocks.
            'canNow' => $canNow,
            'afterVerify' => $emailVerified ? '' : 'Verification unlocks ' . $unlockText . '.',
        ],
    ];
}

/**
 * Gates for the signed-in viewer, reading the panel setting. Falls back
 * to the D3 default (interests open) when the settings layer is not
 * loaded (offline probes).
 */
function memberGatesForViewer(?array $viewer): array
{
    $verified = viewerIsEmailVerified($viewer);
    $interestGate = function_exists('siteSettingBool')
        ? siteSettingBool('interest_require_verified', false)
        : false;
    return memberGates($verified, $interestGate);
}
