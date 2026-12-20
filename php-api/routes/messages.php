<?php
// Messaging — exact parity with server/routes/messages.js.
// GATE: messaging unlocks only on mutual interest (the nikah-first rule).
// Contact details are stripped server-side before any message is stored.

declare(strict_types=1);

function routeMessages(string $method, array $segments): void
{
    $id = $segments[0] ?? null;

    if ($method === 'GET' && $id === null) { messagesList(); return; }
    if ($method === 'GET' && $id !== null && ($segments[1] ?? null) === null) { messageThread($id); return; }
    if ($method === 'POST' && $id === null) { startConversation(); return; }
    if ($method === 'POST' && $id !== null && ($segments[1] ?? null) === null) { sendMessage($id); return; }
    // POST /api/messages/:id/image — send an image (multipart field 'photo').
    if ($method === 'POST' && $id !== null && ($segments[1] ?? null) === 'image') { sendMessageImage($id); return; }
    // GET /api/messages/:id/image/:msgId — serve one image, participants only.
    if ($method === 'GET' && $id !== null && ($segments[1] ?? null) === 'image' && isset($segments[2])) { messageImageServe($id, (string)$segments[2]); return; }
    // POST /api/messages/:id/disappearing { seconds: 0|86400|604800 }
    if ($method === 'POST' && $id !== null && ($segments[1] ?? null) === 'disappearing') { setDisappearing($id); return; }
    // POST /api/messages/:id/unmatch { note? } — politely end the match.
    if ($method === 'POST' && $id !== null && ($segments[1] ?? null) === 'unmatch') { unmatchConversation($id); return; }

    json(['error' => 'Messages endpoint not found'], 404);
}

// True when a block exists in EITHER direction between the two members.
function pairBlocked(string $a, string $b): bool
{
    $stmt = db()->prepare('SELECT 1 FROM blocks WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?) LIMIT 1');
    $stmt->execute([$a, $b, $b, $a]);
    return (bool)$stmt->fetch();
}

function messagesList(): void
{
    $user = requireAuthUser();
    // Blocked pairs disappear from the list entirely (both directions) and the
    // other member's name comes from their profile (NULLS LAST is Postgres-only:
    // MySQL sorts NULLs first ASC / last DESC already, so IS NULL swap not needed
    // for DESC — but explicit ordering keeps parity: non-null last_at first).
    // The attachment subquery is wrapped in a fallback: on a database that has
    // not run the 2026-11-10 migration yet the column does not exist, and the
    // whole list must not 500 for it — the preview simply falls back to text.
    $sqlWithAttachment =
        'SELECT c.id, c.user_a, c.user_b, c.created_at,
                (SELECT m.body FROM messages m WHERE m.conversation_id = c.id ORDER BY m.created_at DESC LIMIT 1) AS last_message,
                (SELECT m.attachment_type FROM messages m WHERE m.conversation_id = c.id ORDER BY m.created_at DESC LIMIT 1) AS last_attachment_type,
                (SELECT m.created_at FROM messages m WHERE m.conversation_id = c.id ORDER BY m.created_at DESC LIMIT 1) AS last_at,
                CASE WHEN c.user_a = ? THEN c.user_b ELSE c.user_a END AS other_id,
                (SELECT p.display_name FROM profiles p WHERE p.user_id = CASE WHEN c.user_a = ? THEN c.user_b ELSE c.user_a END) AS other_name,
                (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id AND m.sender_id <> ?
                    AND ((CASE WHEN c.user_a = ? THEN c.last_read_a ELSE c.last_read_b END) IS NULL
                         OR m.created_at > (CASE WHEN c.user_a = ? THEN c.last_read_a ELSE c.last_read_b END))) AS unread_count
           FROM conversations c
          WHERE (c.user_a = ? OR c.user_b = ?)
            AND NOT EXISTS (
              SELECT 1 FROM blocks b
               WHERE (b.blocker_id = c.user_a AND b.blocked_id = c.user_b)
                  OR (b.blocker_id = c.user_b AND b.blocked_id = c.user_a)
            )
          ORDER BY c.created_at DESC';
    try {
        $stmt = db()->prepare($sqlWithAttachment);
        $stmt->execute([$user['uid'], $user['uid'], $user['uid'], $user['uid'], $user['uid'], $user['uid'], $user['uid']]);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        // Double-quoted search: \n must be a real newline to match the SQL.
        // The search starts at the newline (not the comma) so the comma
        // after last_message survives — removing it would leave two SELECT
        // items with no separator and the fallback would 500 too.
        $stmt = db()->prepare(str_replace(
            "\n                (SELECT m.attachment_type FROM messages m WHERE m.conversation_id = c.id ORDER BY m.created_at DESC LIMIT 1) AS last_attachment_type,",
            '',
            $sqlWithAttachment
        ));
        $stmt->execute([$user['uid'], $user['uid'], $user['uid'], $user['uid'], $user['uid'], $user['uid'], $user['uid']]);
        $rows = $stmt->fetchAll();
    }

    // Re-sort in PHP for exact NULLS LAST semantics on the last message time.
    usort($rows, function ($x, $y) {
        $tx = $x['last_at'] ?? null;
        $ty = $y['last_at'] ?? null;
        if ($tx === null && $ty === null) return strcmp($y['created_at'], $x['created_at']);
        if ($tx === null) return 1;   // NULLS LAST
        if ($ty === null) return -1;
        $cmp = strcmp($ty, $tx);
        return $cmp !== 0 ? $cmp : strcmp($y['created_at'], $x['created_at']);
    });

    $list = [];
    foreach ($rows as $row) {
        $unreadCount = (int)($row['unread_count'] ?? 0);
        $list[] = [
            'id' => $row['id'],
            'participantId' => $row['other_id'],
            'participantName' => $row['other_name'] ?: 'Member',
            // An image message has no readable text — the list shows a
            // neutral label, never the (empty) decrypted body.
            'lastMessage' => ($row['last_attachment_type'] ?? null) === 'image' ? 'Sent a photo' : decAtRest($row['last_message']),
            'timestamp' => isoUtcTs($row['last_at'] ?: $row['created_at']),
            'unread' => $unreadCount > 0,
            // Both casings: the Messages list reads unreadCount, the
            // dashboard badge total reads unread_count. Same value.
            'unread_count' => $unreadCount,
            'unreadCount' => $unreadCount,
        ];
    }

    // Closed (politely unmatched) threads are flagged so the list can badge
    // them "Ended". Separate guarded query: a database that has not run the
    // closed-columns migration yet must not 500 the whole list over it.
    if ($list) {
        try {
            $ids = array_column($list, 'id');
            $in = implode(',', array_fill(0, count($ids), '?'));
            $cstmt = db()->prepare("SELECT id FROM conversations WHERE closed_at IS NOT NULL AND id IN ($in)");
            $cstmt->execute($ids);
            $closedIds = array_flip(array_column($cstmt->fetchAll(), 'id'));
            foreach ($list as $i => $entry) {
                $list[$i]['closed'] = isset($closedIds[$entry['id']]);
            }
        } catch (Throwable) { /* columns may not exist yet */ }
    }

    // Matches-only presence per conversation (2026-12-17) for the list and
    // the chat header. presenceFor re-checks mutual interest per pair, so
    // an unmatched pair gets null even though the thread still exists.
    if ($list) {
        try {
            $otherIds = array_values(array_unique(array_filter(array_column($list, 'participantId'))));
            if ($otherIds) {
                $in2 = implode(',', array_fill(0, count($otherIds), '?'));
                $astmt = db()->prepare("SELECT u.id, u.last_active_at AS la, p.is_seeded AS seeded FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id IN ($in2)");
                $astmt->execute($otherIds);
                $activity = [];
                foreach ($astmt->fetchAll() as $r) $activity[$r['id']] = $r;
                foreach ($list as $i => $entry) {
                    $a = $activity[$entry['participantId']] ?? null;
                    $list[$i]['presence'] = $a ? presenceFor($user, (string)$entry['participantId'], $a['la'] ?? null, !empty($a['seeded'])) : null;
                }
            }
        } catch (Throwable) { /* presence is decorative */ }
    }

    json($list);
}
function messageThread(string $id): void
{
    // Phase 3.1 read-path call (critic §1.3 flagged this GET as ungated):
    // deliberately NOT verify-gated. It delivers nothing to anyone — it
    // returns the caller's OWN thread history (participant-checked below),
    // and its writes are bookkeeping (read receipts, expiry purge), not
    // message delivery. History stays readable for a matched member whose
    // verification lapses/never completed; every path that PUTS content
    // in front of the other member (send, image, unmatch note,
    // disappearing timer) is gated.
    $user = requireAuthUser();
    $stmt = db()->prepare('SELECT * FROM conversations WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $thread = $stmt->fetch();

    if (!$thread) {
        je('Conversation not found.', 404);
    }
    if ($thread['user_a'] !== (string)$user['uid'] && $thread['user_b'] !== (string)$user['uid']) {
        je('Not your conversation.', 403);
    }

    // A block must cut history, not just sends.
    $other = $thread['user_a'] === (string)$user['uid'] ? $thread['user_b'] : $thread['user_a'];
    if (pairBlocked((string)$user['uid'], $other)) {
        je('This conversation is unavailable.', 403);
    }

    // Opening the thread marks the other member's messages read up to now.
    // Polling while the thread stays open re-marks, so the list badge clears
    // the moment the member is looking at the messages. (Second-precision
    // timestamps mean a message landing in the exact mark second can miss
    // the badge once; it still appears in the open thread, and the next
    // poll corrects the badge.)
    try {
        $readCol = $thread['user_a'] === (string)$user['uid'] ? 'last_read_a' : 'last_read_b';
        db()->prepare("UPDATE conversations SET {$readCol} = NOW() WHERE id = ?")->execute([$id]);
    } catch (Throwable) { /* columns may not exist yet */ }

    // Lazy purge: disappearing messages are deleted when the thread loads.
    // (No cron on shared hosting, so expiry is enforced on read.) Expired
    // image attachments are unlinked too, or their files would outlive the
    // message they belonged to.
    try {
        $expStmt = db()->prepare('SELECT attachment_path FROM messages WHERE conversation_id = ? AND expires_at IS NOT NULL AND expires_at <= NOW() AND attachment_path IS NOT NULL');
        $expStmt->execute([$id]);
        $expiredPaths = array_column($expStmt->fetchAll(), 'attachment_path');
        db()->prepare('DELETE FROM messages WHERE conversation_id = ? AND expires_at IS NOT NULL AND expires_at <= NOW()')
            ->execute([$id]);
        foreach ($expiredPaths as $p) {
            if (is_string($p) && $p !== '') @unlink($p);
        }
    } catch (Throwable) { /* columns may not exist yet */ }

    // The attachment columns are wrapped in a fallback: on a database that
    // has not run the 2026-11-10 migration yet the SELECT would throw and
    // the whole thread would 500.
    try {
        $msgStmt = db()->prepare('SELECT id, sender_id, body, created_at, attachment_path, attachment_type FROM messages WHERE conversation_id = ? ORDER BY created_at ASC LIMIT 500');
        $msgStmt->execute([$id]);
        $rows = $msgStmt->fetchAll();
    } catch (Throwable $e) {
        $msgStmt = db()->prepare('SELECT id, sender_id, body, created_at FROM messages WHERE conversation_id = ? ORDER BY created_at ASC LIMIT 500');
        $msgStmt->execute([$id]);
        $rows = $msgStmt->fetchAll();
    }

    $out = [];
    foreach ($rows as $row) {
        $isImage = ($row['attachment_type'] ?? null) === 'image';
        $out[] = [
            'id' => $row['id'],
            'senderId' => $row['sender_id'] === (string)$user['uid'] ? 'me' : 'them',
            'text' => decAtRest($row['body']),
            'timestamp' => isoUtcTs($row['created_at']),
            'type' => $isImage ? 'image' : 'text',
            // A gated endpoint, not the file path — membership is re-checked
            // on every request, so a blocked member's link stops working.
            'image' => $isImage ? '/api/messages/' . $id . '/image/' . $row['id'] : null,
        ];
    }

    // Matches-only presence for the chat header (2026-12-17): presenceFor
    // re-checks mutual interest, so an unmatched (closed) thread gets null.
    $presence = null;
    try {
        $pstmt = db()->prepare('SELECT u.last_active_at AS la, p.is_seeded AS seeded FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? LIMIT 1');
        $pstmt->execute([$other]);
        $prow = $pstmt->fetch();
        if ($prow) $presence = presenceFor($user, $other, $prow['la'] ?? null, !empty($prow['seeded']));
    } catch (Throwable) { /* presence is decorative — never fail the thread over it */ }

    json([
        'messages' => $out,
        'disappearing_after' => (int)($thread['disappearing_after'] ?? 0),
        'closed' => !empty($thread['closed_at'] ?? null),
        'closed_by_me' => (($thread['closed_by'] ?? null) === (string)$user['uid']),
        'closed_at' => isoUtcTs($thread['closed_at'] ?? null),
        'presence' => $presence,
    ]);
}

function startConversation(): void
{
    $user = requireAuthUser();
    // Moderation-blocked members cannot open conversations (2026-11-11).
    requireNotBlocked($user);
    // P0: messaging requires a verified email — unverified accounts get no
    // member access to the conversation loop.
    requireVerifiedEmail((string)$user['uid']);
    $payload = requestJson();
    $other = (string)($payload['userId'] ?? $payload['profileId'] ?? '');

    if ($other === '') {
        je('Recipient is required.', 400);
    }
    if ($other === (string)$user['uid']) {
        je('You cannot start a conversation with yourself.', 400);
    }

    $target = db()->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
    $target->execute([$other]);
    if (!$target->fetch()) {
        je('Member not found.', 404);
    }

    if (pairBlocked((string)$user['uid'], $other)) {
        je('Messaging is unavailable with this member.', 403);
    }

    // GATE: only two-way interest opens a conversation. Uses the same helper the
    // photo endpoint and sendMessage use, so "matched" cannot drift into three
    // subtly different definitions.
    if (!mutualInterest((string)$user['uid'], $other)) {
        json([
            'error' => 'Messaging unlocks when you both express interest. Send interest and wait for theirs.',
            'mutualInterest' => false,
        ], 403);
    }

    // Canonical ordering keeps (user_a, user_b) unique — INSERT IGNORE handles
    // the race where the other member starts the same conversation.
    $a = (string)$user['uid'] < $other ? (string)$user['uid'] : $other;
    $b = (string)$user['uid'] < $other ? $other : (string)$user['uid'];
    $stmt = db()->prepare('INSERT IGNORE INTO conversations (id, user_a, user_b) VALUES (?, ?, ?)');
    $stmt->execute([uuid(), $a, $b]);

    $fetch = db()->prepare('SELECT id FROM conversations WHERE user_a = ? AND user_b = ? LIMIT 1');
    $fetch->execute([$a, $b]);
    $row = $fetch->fetch();

    // A fresh mutual interest revives a politely-ended thread: unmatch is
    // not a block, so if both members choose each other again the same
    // conversation reopens with its history intact.
    try {
        db()->prepare('UPDATE conversations SET closed_at = NULL, closed_by = NULL WHERE id = ? AND closed_at IS NOT NULL')
            ->execute([$row['id']]);
    } catch (Throwable) { /* columns may not exist yet */ }

    json(['id' => $row['id']], 201);
}

function sendMessage(string $id): void
{
    $user = requireAuthUser();
    // Moderation-blocked members cannot send messages (2026-11-11).
    requireNotBlocked($user);
    // P0: messaging requires a verified email.
    requireVerifiedEmail((string)$user['uid']);
    $payload = requestJson();

    // Contact sharing between matches (2026-12-18): the removal notice has
    // always said sharing is barred only "before mutual consent", but the
    // body used to be cleaned BEFORE the match was ever checked, so matched
    // pairs were stripped too — Syed hit it live in his own match's thread
    // (her contact details were removed mid-conversation). The conversation
    // and the match are now resolved BEFORE cleaning, and a mutual pair may
    // share contact details while the admin setting allows it
    // (contact_sharing_matches_enabled, default ON — Admin → Settings →
    // Matches & interests). The error order is unchanged: empty → not
    // found → not yours → ended → not matched.
    $conv = db()->prepare('SELECT * FROM conversations WHERE id = ? LIMIT 1');
    $conv->execute([$id]);
    $row = $conv->fetch();
    $other = '';
    $isMutual = false;
    if ($row && ($row['user_a'] === (string)$user['uid'] || $row['user_b'] === (string)$user['uid'])) {
        $other = $row['user_a'] === (string)$user['uid'] ? $row['user_b'] : $row['user_a'];
        $isMutual = mutualInterest((string)$user['uid'], $other);
    }
    $allowContact = $isMutual && siteSettingBool('contact_sharing_matches_enabled', true);
    $body = cleanMessage($payload['text'] ?? $payload['body'] ?? '', $allowContact);
    if ($body === '') {
        je('Message cannot be empty.', 400);
    }

    if (!$row) {
        je('Conversation not found.', 404);
    }
    if ($row['user_a'] !== (string)$user['uid'] && $row['user_b'] !== (string)$user['uid']) {
        je('Not your conversation.', 403);
    }

    if (!empty($row['closed_at'] ?? null)) {
        je('This conversation has ended.', 403);
    }

    // Messaging requires a match. Profiles are readable by anyone, so this is
    // now the only thing standing between a stranger and someone's inbox — which
    // makes it the check that matters most, not an extra hurdle on top of one.
    if (!$isMutual) {
        je('You can only message someone you have both matched with.', 403);
    }
    if (pairBlocked((string)$user['uid'], $other)) {
        je('Messaging is unavailable with this member.', 403);
    }

    // Spam limit (2026-11-10, external-audit fixes): per-user, 20/min.
    // cip() is the shared proxy IP, so the IP bucket would limit everyone.
    perUserRateCheck((string)$user['uid'], 'messages', 'sender_id', 60, 20, 'You are sending messages quickly — please slow down and try again in a minute.');

    $msgId = uuid();
    // Encrypted at rest (AES-256-GCM). Decrypted only for the two participants.
    // Disappearing timer: stamp expiry from the conversation's setting.
    $disappearing = (int)($row['disappearing_after'] ?? 0);
    $expiresAt = $disappearing > 0 ? date('Y-m-d H:i:s', time() + $disappearing) : null;
    try {
        $stmt = db()->prepare('INSERT INTO messages (id, conversation_id, sender_id, body, expires_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$msgId, $id, $user['uid'], encAtRest($body), $expiresAt]);
    } catch (Throwable) {
        // Column may not exist yet on an unmigrated database.
        $stmt = db()->prepare('INSERT INTO messages (id, conversation_id, sender_id, body) VALUES (?, ?, ?, ?)');
        $stmt->execute([$msgId, $id, $user['uid'], encAtRest($body)]);
    }

    // Notify the recipient so the notification bell deep-links to the chat.
    try {
        $nm = db()->prepare('SELECT display_name FROM profiles WHERE user_id = ? LIMIT 1');
        $nm->execute([(string)$user['uid']]);
        $senderName = $nm->fetch()['display_name'] ?? 'Someone';
        // Content-free notification (Syed's order, 2026-12-20): neither
        // the in-app row nor its email mirror may carry the message text
        // — only the fact of the message, the sender's name and the
        // conversation id. (This previously embedded the first 80 chars
        // of the message as the notification body, which the email
        // mirror then sent verbatim.)
        notifyUser($other, 'message', 'New message from ' . $senderName, $senderName . ' sent you a message.', $id, $senderName);
    } catch (Throwable $e) { /* notification is best-effort */ }

    touchLastActive((string)$user['uid']);

    $fetch = db()->prepare('SELECT id, body, created_at FROM messages WHERE id = ? LIMIT 1');
    $fetch->execute([$msgId]);
    $saved = $fetch->fetch();

    json([
        'id' => $saved['id'],
        'senderId' => 'me',
        'text' => decAtRest($saved['body']),
        'timestamp' => isoUtcTs($saved['created_at']),
    ], 201);
}

// POST /api/messages/:id/image — send an image in a chat (multipart field
// 'photo'). The SAME gates as a text message (verified email + mutual
// interest, server-side) and the SAME photo validation pipeline as the
// profile photo: byte-sniff, 5 MB cap, decode + completeness check, EXIF
// strip. The file lives under the shared photo root (never the web root)
// and is served only through the membership-checked endpoint below.
function sendMessageImage(string $id): void
{
    $user = requireAuthUser();
    // Moderation-blocked members cannot send messages (2026-11-11).
    requireNotBlocked($user);
    // P0: messaging requires a verified email.
    requireVerifiedEmail((string)$user['uid']);

    $conv = db()->prepare('SELECT * FROM conversations WHERE id = ? LIMIT 1');
    $conv->execute([$id]);
    $row = $conv->fetch();
    if (!$row) {
        je('Conversation not found.', 404);
    }
    if ($row['user_a'] !== (string)$user['uid'] && $row['user_b'] !== (string)$user['uid']) {
        je('Not your conversation.', 403);
    }

    $other = $row['user_a'] === (string)$user['uid'] ? $row['user_b'] : $row['user_a'];

    if (!empty($row['closed_at'] ?? null)) {
        je('This conversation has ended.', 403);
    }
    if (!mutualInterest((string)$user['uid'], $other)) {
        je('You can only message someone you have both matched with.', 403);
    }
    if (pairBlocked((string)$user['uid'], $other)) {
        je('Messaging is unavailable with this member.', 403);
    }

    // Same spam limit as text (20/min per user).
    perUserRateCheck((string)$user['uid'], 'messages', 'sender_id', 60, 20, 'You are sending messages quickly — please slow down and try again in a minute.');

    // The profile-photo pipeline, reused verbatim: oversize guard, sniff,
    // decode, 40MP cap, completeness, EXIF strip.
    $bytes = photoReadUpload();
    $mime = sniffImageMime($bytes);
    if ($mime === null) {
        je('Photo must be a JPEG, PNG, or WebP image.', 400);
    }
    // Confirm it really decodes, and get the real dimensions — a polyglot
    // (valid image header + embedded payload) passes a sniff but fails here.
    // getimagesizefromstring is the decoder photoUpload uses; there is no
    // imageSizeFromBytes helper anywhere in the codebase.
    $info = @getimagesizefromstring($bytes);
    if ($info === false || (int)$info[0] < 1 || (int)$info[1] < 1) {
        je('That file is not a readable image.', 400);
    }
    if ((int)$info[0] * (int)$info[1] > 40_000_000) {
        je('Photo resolution is too large.', 400);
    }
    if (!imageIsComplete($bytes, $mime)) {
        je('That photo file looks damaged. Try a different photo.', 400);
    }
    if ($mime === 'image/jpeg') {
        $bytes = stripJpegExif($bytes);
    }
    $ext = $mime === 'image/jpeg' ? 'jpg' : ($mime === 'image/png' ? 'png' : 'webp');
    $dir = rtrim(photoBaseDir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'messages'
        . DIRECTORY_SEPARATOR . $id;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        je('Could not save the photo. Try again.', 500);
    }
    $stored = $dir . DIRECTORY_SEPARATOR . uuid() . '.' . $ext;
    if (@file_put_contents($stored, $bytes) === false) {
        je('Could not save the photo. Try again.', 500);
    }

    $msgId = uuid();
    $disappearing = (int)($row['disappearing_after'] ?? 0);
    $expiresAt = $disappearing > 0 ? date('Y-m-d H:i:s', time() + $disappearing) : null;
    try {
        $stmt = db()->prepare('INSERT INTO messages (id, conversation_id, sender_id, body, attachment_path, attachment_type, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$msgId, $id, $user['uid'], encAtRest(''), $stored, 'image', $expiresAt]);
    } catch (Throwable $e) {
        // The attachment columns do not exist yet — do not store an image
        // message the thread could never render; fail cleanly instead.
        @unlink($stored);
        error_log('[api] image message insert failed: ' . substr($e->getMessage(), 0, 120));
        je('Image messages are not available yet. Try again shortly.', 503);
    }

    try {
        $nm = db()->prepare('SELECT display_name FROM profiles WHERE user_id = ? LIMIT 1');
        $nm->execute([(string)$user['uid']]);
        $senderName = $nm->fetch()['display_name'] ?? 'Someone';
        notifyUser($other, 'message', 'New message from ' . $senderName, 'Sent a photo', $id, $senderName);
    } catch (Throwable $e) { /* notification is best-effort */ }

    touchLastActive((string)$user['uid']);

    $fetch = db()->prepare('SELECT id, created_at FROM messages WHERE id = ? LIMIT 1');
    $fetch->execute([$msgId]);
    $saved = $fetch->fetch();

    json([
        'id' => $saved['id'],
        'senderId' => 'me',
        'text' => '',
        'type' => 'image',
        'image' => '/api/messages/' . $id . '/image/' . $msgId,
        'timestamp' => isoUtcTs($saved['created_at']),
    ], 201);
}

// GET /api/messages/:id/image/:msgId — serve one image, participants only.
// Membership + block are re-checked on every request, and the path is
// re-validated against the photo root, so a shared link dies the moment
// the conversation is blocked or the message expires.
function messageImageServe(string $id, string $msgId): void
{
    $user = requireAuthUser();
    $conv = db()->prepare('SELECT * FROM conversations WHERE id = ? LIMIT 1');
    $conv->execute([$id]);
    $row = $conv->fetch();
    if (!$row) {
        je('Not found.', 404);
    }
    if ($row['user_a'] !== (string)$user['uid'] && $row['user_b'] !== (string)$user['uid']) {
        je('Not found.', 404);
    }
    $other = $row['user_a'] === (string)$user['uid'] ? $row['user_b'] : $row['user_a'];
    if (pairBlocked((string)$user['uid'], $other)) {
        je('Not found.', 404);
    }

    try {
        $mStmt = db()->prepare('SELECT attachment_path, attachment_type FROM messages WHERE id = ? AND conversation_id = ? LIMIT 1');
        $mStmt->execute([$msgId, $id]);
        $msg = $mStmt->fetch();
    } catch (Throwable $e) {
        je('Not found.', 404);
    }
    if (!$msg || ($msg['attachment_type'] ?? null) !== 'image' || (string)($msg['attachment_path'] ?? '') === '') {
        je('Not found.', 404);
    }

    $base = realpath(photoBaseDir()) ?: photoBaseDir();
    $real = realpath((string)$msg['attachment_path']) ?: '';
    if ($real === '' || strncmp($real, $base, strlen($base)) !== 0) {
        je('Image unavailable.', 404);
    }
    $mime = class_exists('finfo')
        ? ((new finfo(FILEINFO_MIME_TYPE))->file($real) ?: 'application/octet-stream')
        : (sniffImageMime((string)@file_get_contents($real)) ?: 'application/octet-stream');
    $size = filesize($real);

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $size);
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline');
    readfile($real);
    exit;
}

// POST /api/messages/:id/disappearing { seconds: 0|86400|604800 } — either
// participant can set the disappearing timer. Applies to messages sent after
// the change; already-sent messages keep their original expiry.
function setDisappearing(string $id): void
{
    $user = requireAuthUser();
    // Phase 3.1 (critic §1.3): this is a WRITE path inside a conversation —
    // it mutates thread state — so it carries the same verified-email gate
    // as every send path (D3: messaging is verified-only). It was the one
    // ungated write left in this file.
    requireVerifiedEmail((string)$user['uid']);
    $stmt = db()->prepare('SELECT * FROM conversations WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $thread = $stmt->fetch();
    if (!$thread) {
        je('Conversation not found.', 404);
    }
    if ($thread['user_a'] !== (string)$user['uid'] && $thread['user_b'] !== (string)$user['uid']) {
        je('Not your conversation.', 403);
    }
    $body = requestJson();
    $seconds = (int)($body['seconds'] ?? -1);
    if (!in_array($seconds, [0, 86400, 604800], true)) {
        je('Choose off, 24 hours or 7 days.', 400);
    }
    try {
        db()->prepare('UPDATE conversations SET disappearing_after = ? WHERE id = ?')
            ->execute([$seconds, $id]);
    } catch (Throwable) {
        je('Disappearing messages are not available yet. Try again shortly.', 503);
    }
    json(['ok' => true, 'disappearing_after' => $seconds]);
}


// POST /api/messages/:id/unmatch { note?: string } — the polite exit
// (2026-12-17, Syed's request). Dissolves the match (BOTH interest rows),
// delivers one optional final message from the caller, and closes the
// thread for both sides. Deliberately NOT a block: no safety record is
// created, history stays readable, and if both members ever express
// interest again the same thread reopens (see startConversation).
function unmatchConversation(string $id): void
{
    $user = requireAuthUser();
    requireNotBlocked($user);
    $payload = requestJson();
    $note = cleanMessage($payload['note'] ?? '');
    if (mb_strlen($note) > 500) $note = mb_substr($note, 0, 500);
    // Phase 3.1 (critic §1.3): the polite note is a MESSAGE DELIVERY — it
    // lands in the other member's thread — so delivering one carries the
    // same verified-email gate as every send path (startConversation,
    // sendMessage, sendMessageImage). Before this, an unverified matched
    // account could deliver a message through the unmatch note, bypassing
    // the verify gate entirely. Unmatching WITHOUT a note stays open:
    // leaving a match is an exit, not a send, and trapping an unverified
    // member inside a match they cannot leave would be its own bug. The
    // note itself was already length-capped (500) and passed through
    // cleanMessage() above — the missing piece was only the gate.
    if ($note !== '') {
        requireVerifiedEmail((string)$user['uid']);
    }

    $conv = db()->prepare('SELECT * FROM conversations WHERE id = ? LIMIT 1');
    $conv->execute([$id]);
    $row = $conv->fetch();
    if (!$row) {
        je('Conversation not found.', 404);
    }
    $me = (string)$user['uid'];
    if ($row['user_a'] !== $me && $row['user_b'] !== $me) {
        je('Not your conversation.', 403);
    }
    $other = $row['user_a'] === $me ? $row['user_b'] : $row['user_a'];

    if (!empty($row['closed_at'] ?? null)) {
        json(['ok' => true, 'closed' => true]);
    }

    // The polite note goes in as an ordinary final message from the
    // caller, honouring the thread's disappearing-messages setting.
    if ($note !== '') {
        $disappearing = (int)($row['disappearing_after'] ?? 0);
        $expiresAt = $disappearing > 0 ? date('Y-m-d H:i:s', time() + $disappearing) : null;
        $ins = db()->prepare('INSERT INTO messages (id, conversation_id, sender_id, body, expires_at) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([uuid(), $id, $me, encAtRest($note), $expiresAt]);
    }

    db()->prepare('DELETE FROM interests WHERE (from_user_id = ? AND to_user_id = ?) OR (from_user_id = ? AND to_user_id = ?)')
        ->execute([$me, $other, $other, $me]);

    try {
        db()->prepare('UPDATE conversations SET closed_at = NOW(), closed_by = ? WHERE id = ?')
            ->execute([$me, $id]);
    } catch (Throwable) { /* pre-migration: the interest removal already ended the match */ }

    json(['ok' => true, 'closed' => true]);
}
