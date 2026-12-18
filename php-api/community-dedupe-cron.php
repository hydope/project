<?php
/**
 * One-off community duplicate sweep (2026-12-17, fix-plan Phase 0.2).
 *
 * The community seeder's pool cycling left exact duplicate posts in
 * the live community — same normalized title + body, different dates,
 * likes and rooms. This sweep finds them and, in apply mode, removes
 * every copy beyond the earliest:
 *   - the earliest post is kept, with its own replies;
 *   - replies on a duplicate are MOVED to the kept post (no reply is
 *     deleted);
 *   - the duplicate's like count is added to the kept post;
 *   - only then is the duplicate post row deleted.
 * No member account is touched. Hidden posts (is_hidden = 1) are out
 * of scope — they are not publicly visible.
 *
 * Trigger (same SEEDER_CRON_KEY pattern as the other crons):
 *   curl -H "X-Seeder-Cron-Key: <key>" \
 *     "https://shiarishta.com/api/community-dedupe-cron.php?mode=dry"
 *   mode=dry (default) only counts. mode=apply performs the sweep.
 * Safe to delete this file and its workflow after the run.
 */

header('Content-Type: application/json');

$envFile = __DIR__ . '/.env';
if (file_exists($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        $l = trim($l);
        if ($l === '' || $l[0] === '#') continue;
        if (strpos($l, '=') !== false) {
            [$k, $v] = explode('=', $l, 2);
            putenv(trim($k) . '=' . trim($v));
        }
    }
}

$provided = $_SERVER['HTTP_X_SEEDER_CRON_KEY'] ?? '';
$expected = getenv('SEEDER_CRON_KEY') ?: '';

if ($expected === '' || !hash_equals($expected, $provided)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

require_once __DIR__ . '/lib/db.php';

$mode = ($_GET['mode'] ?? 'dry') === 'apply' ? 'apply' : 'dry';

try {
    $pdo = db();

    $norm = static function (string $s): string {
        return strtolower(trim((string)preg_replace('/\s+/u', ' ', $s)));
    };

    $totalBefore = (int)$pdo->query('SELECT COUNT(*) FROM posts WHERE is_hidden = 0')->fetchColumn();
    $repliesBefore = (int)$pdo->query('SELECT COUNT(*) FROM replies WHERE is_hidden = 0')->fetchColumn();
    $perRoomBefore = $pdo->query(
        'SELECT community_id, COUNT(*) AS n FROM posts WHERE is_hidden = 0 GROUP BY community_id ORDER BY community_id'
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    $rows = $pdo->query(
        'SELECT id, community_id, title, body, likes, created_at FROM posts WHERE is_hidden = 0 ORDER BY created_at ASC, id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $groups = [];
    foreach ($rows as $r) {
        $key = hash('sha256', $norm((string)$r['title']) . "\n" . $norm((string)$r['body']));
        $groups[$key][] = $r;
    }

    $dupGroups = [];
    $duplicates = 0;
    $repliesToMove = 0;
    foreach ($groups as $g) {
        if (count($g) < 2) continue;
        $kept = $g[0];
        $extra = array_slice($g, 1);
        $ids = array_map(static fn($r) => (string)$r['id'], $extra);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM replies WHERE post_id IN ($in)");
        $stmt->execute($ids);
        $mv = (int)$stmt->fetchColumn();
        $repliesToMove += $mv;
        $duplicates += count($extra);
        $dupGroups[] = [
            'title' => (string)$kept['title'],
            'keptId' => (string)$kept['id'],
            'keptRoom' => (string)$kept['community_id'],
            'keptAt' => (string)$kept['created_at'],
            'copies' => count($g),
            'removeIds' => $ids,
            'repliesToMove' => $mv,
        ];
    }

    $removed = 0;
    $moved = 0;
    if ($mode === 'apply' && $dupGroups !== []) {
        $pdo->beginTransaction();
        foreach ($dupGroups as $g) {
            foreach ($g['removeIds'] as $dupId) {
                $likesStmt = $pdo->prepare('SELECT likes FROM posts WHERE id = ?');
                $likesStmt->execute([$dupId]);
                $likes = (int)($likesStmt->fetchColumn() ?: 0);
                $mv = $pdo->prepare('UPDATE replies SET post_id = ? WHERE post_id = ?');
                $mv->execute([$g['keptId'], $dupId]);
                $moved += $mv->rowCount();
                if ($likes > 0) {
                    $pdo->prepare('UPDATE posts SET likes = likes + ? WHERE id = ?')->execute([$likes, $g['keptId']]);
                }
                $del = $pdo->prepare('DELETE FROM posts WHERE id = ?');
                $del->execute([$dupId]);
                $removed += $del->rowCount();
            }
        }
        $pdo->commit();
    }

    $totalAfter = (int)$pdo->query('SELECT COUNT(*) FROM posts WHERE is_hidden = 0')->fetchColumn();
    $repliesAfter = (int)$pdo->query('SELECT COUNT(*) FROM replies WHERE is_hidden = 0')->fetchColumn();
    $perRoomAfter = $pdo->query(
        'SELECT community_id, COUNT(*) AS n FROM posts WHERE is_hidden = 0 GROUP BY community_id ORDER BY community_id'
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    echo json_encode([
        'ok' => true,
        'mode' => $mode,
        'totalVisiblePostsBefore' => $totalBefore,
        'totalVisiblePostsAfter' => $totalAfter,
        'visibleRepliesBefore' => $repliesBefore,
        'visibleRepliesAfter' => $repliesAfter,
        'duplicateGroups' => count($dupGroups),
        'duplicatePostsFound' => $duplicates,
        'repliesToMove' => $repliesToMove,
        'postsRemoved' => $removed,
        'repliesMoved' => $moved,
        'perRoomBefore' => $perRoomBefore,
        'perRoomAfter' => $perRoomAfter,
        'groups' => $dupGroups,
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => get_class($e)]);
    error_log('[community-dedupe] ' . $e->getMessage());
}
