<?php
/**
 * Signature MVP probe (2026-12-14): Photo Control Centre entitlement,
 * Family Introduction transitions, biodata share sanitising, watermark.
 *
 * Standalone, no database: stubs db() before lib/db.php (its db() is
 * function_exists-guarded), then exercises the pure helpers the routes use.
 * Run: php php-api/tests/signature-mvp-probe.php  (exit 1 on any failure)
 */
declare(strict_types=1);

function db()
{
    return new class {
        public function prepare(string $sql)
        {
            return new class {
                public function execute(array $p = []): bool { return true; }
                public function fetchAll($mode = null): array { return []; }
                public function fetch() { return false; }
            };
        }
        public function query(string $sql)
        {
            return $this->prepare($sql);
        }
        public function exec(string $sql): bool { return true; }
    };
}
function je(string $msg, int $status = 400): void { throw new RuntimeException($msg); }
function json($data = null, int $status = 200): void { throw new RuntimeException('JSON_CAPTURED'); }

require __DIR__ . '/../lib/db.php';
require __DIR__ . '/../lib/photos.php';
require __DIR__ . '/../lib/family_intro.php';
require __DIR__ . '/../routes/biodata.php';

$failures = 0;
function check(string $name, bool $cond): void
{
    global $failures;
    echo ($cond ? 'PASS' : 'FAIL') . " {$name}\n";
    if (!$cond) $failures++;
}

// ── Photo entitlement ────────────────────────────────────────────────────────
// args: tier, isOwner, signedIn, mutual, reveal, profilePrivate, blocked, blockUnverified
$d = photoAccessDecision('private', false, true, false, true, false, false, false);
check('reveal overrides private tier', $d['allowed'] && $d['via'] === 'reveal');
$d = photoAccessDecision('private', false, true, false, false, false, false, false);
check('private tier without reveal denied', !$d['allowed']);
// Syed's rule (2026-12-15): a match unlocks the CLEAR private-tier photo;
// everyone else gets the blur derivative only (photoBlurServe), so the
// clear-photo decision stays denied for non-matches, signed out included.
$d = photoAccessDecision('private', false, true, true, false, false, false, false);
check('private tier mutual allowed', $d['allowed'] && $d['via'] === 'mutual');
$d = photoAccessDecision('private', false, false, false, false, false, false, false);
check('private tier anonymous denied (blur only)', !$d['allowed']);
$d = photoAccessDecision('private', false, true, true, false, false, true, false);
check('block beats private-tier mutual', !$d['allowed']);
$d = photoAccessDecision('private', false, true, true, false, true, false, false);
check('paused profile beats private-tier mutual', !$d['allowed']);
$d = photoAccessDecision('members', false, true, false, true, true, false, false);
check('paused profile beats reveal', !$d['allowed']);
$d = photoAccessDecision('members', false, true, false, true, false, true, false);
check('block beats reveal', !$d['allowed']);
$d = photoAccessDecision('members', false, true, false, true, false, false, true);
check('reveal overrides block-unverified', $d['allowed'] && $d['via'] === 'reveal');
$d = photoAccessDecision('members', false, false, false, false, false, false, false);
check('members tier anonymous gets sign-in', !$d['allowed'] && $d['signIn']);
$d = photoAccessDecision('public', false, false, false, false, false, false, false);
check('public tier anonymous allowed', $d['allowed'] && $d['via'] === 'public');
$d = photoAccessDecision('match', false, true, true, false, false, false, false);
check('legacy match tier mutual allowed', $d['allowed'] && $d['via'] === 'mutual');
$d = photoAccessDecision('match', false, true, false, false, false, false, false);
check('legacy match tier non-mutual denied', !$d['allowed']);
$d = photoAccessDecision('private', true, true, false, false, true, false, false);
check('owner always allowed', $d['allowed'] && $d['via'] === 'owner');

// ── Family Introduction transitions ──────────────────────────────────────────
$base = ['stage' => 'interest', 'pending_stage' => null, 'pending_by' => null,
         'status' => 'active', 'declined_by' => null];
$r = familyIntroTransition($base, 'a', 'advance');
check('first advance proposes wali approval',
    $r['ok'] && $r['event'] === 'proposed' && $r['state']['pending_stage'] === 'wali_approval'
    && $r['state']['stage'] === 'interest');
$r2 = familyIntroTransition($r['state'], 'a', 'advance');
check('proposer cannot confirm own proposal', !$r2['ok']);
$r3 = familyIntroTransition($r['state'], 'b', 'advance');
check('other side confirms into wali approval',
    $r3['ok'] && $r3['event'] === 'confirmed' && $r3['state']['stage'] === 'wali_approval'
    && $r3['state']['pending_stage'] === null);
$r4 = familyIntroTransition($r3['state'], 'b', 'decline');
check('either side can decline', $r4['ok'] && $r4['state']['status'] === 'declined'
    && $r4['state']['declined_by'] === 'b');
check('declined cannot advance', !familyIntroTransition($r4['state'], 'a', 'advance')['ok']);
check('non-decliner cannot reopen', !familyIntroTransition($r4['state'], 'a', 'reopen')['ok']);
$r5 = familyIntroTransition($r4['state'], 'b', 'reopen');
check('decliner can reopen at same stage',
    $r5['ok'] && $r5['state']['status'] === 'active' && $r5['state']['stage'] === 'wali_approval');

// Walk to decision and complete: both taps needed at the final stage too.
$state = ['stage' => 'decision', 'pending_stage' => null, 'pending_by' => null,
          'status' => 'active', 'declined_by' => null];
$r = familyIntroTransition($state, 'a', 'advance');
check('decision advance proposes completion',
    $r['ok'] && $r['event'] === 'proposed' && $r['state']['pending_stage'] === 'decision');
$r = familyIntroTransition($r['state'], 'b', 'advance');
check('decision confirmed completes',
    $r['ok'] && $r['event'] === 'completed' && $r['state']['status'] === 'completed');
check('completed is terminal', !familyIntroTransition($r['state'], 'a', 'decline')['ok']);
check('unknown action rejected', !familyIntroTransition($base, 'a', 'teleport')['ok']);
check('canonical pair ordering', familyPair('b', 'a') === ['a', 'b']);

// ── Biodata share sanitising ─────────────────────────────────────────────────
$clean = biodataShareSanitize([
    'name' => ' Fatima ', 'phone' => '+92 300', 'email' => 'a@b.c',
    'address' => 'Karachi', 'contactPerson' => 'Father', 'age' => '26',
    'bad' => ['nested'], '' => 'x',
], false);
check('contact stripped by default',
    $clean === ['name' => 'Fatima', 'age' => '26']);
$clean = biodataShareSanitize(['name' => 'Fatima', 'phone' => '+92 300'], true);
check('contact kept only on opt-in', ($clean['phone'] ?? null) === '+92 300');

// ── Watermark derivative ─────────────────────────────────────────────────────
if (extension_loaded('gd')) {
    $tmp = tempnam(sys_get_temp_dir(), 'wm') . '.jpg';
    $img = imagecreatetruecolor(400, 500);
    imagefilledrectangle($img, 0, 0, 400, 500, imagecolorallocate($img, 200, 180, 160));
    imagejpeg($img, $tmp, 90);
    imagedestroy($img);
    $bytes = watermarkedPhotoBytes($tmp, 'Private photo shared on ShiaRishta for Test - please do not forward');
    check('watermark produces JPEG bytes',
        is_string($bytes) && strlen($bytes) > 100 && str_starts_with($bytes, "\xFF\xD8"));
    check('watermark rejects non-image', watermarkedPhotoBytes(__FILE__, 'x') === null);
    @unlink($tmp);
} else {
    echo "SKIP watermark (no GD)\n";
}

echo $failures === 0 ? "ALL PASS\n" : "{$failures} FAILURE(S)\n";
exit($failures === 0 ? 0 : 1);
