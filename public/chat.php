<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../app/bootstrap.php';

header_remove('X-Powered-By');

/*
|--------------------------------------------------------------------------
| AUTH
|--------------------------------------------------------------------------
*/
if (!isset($_SESSION['user_id']) || !is_numeric($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
}

/*
|--------------------------------------------------------------------------
| Presence helper
|--------------------------------------------------------------------------
| A user is considered online only when their explicit status is online
| AND their last heartbeat/activity is recent.
|--------------------------------------------------------------------------
*/
function isRecentlyOnline(?string $status, ?string $lastSeen, int $windowSeconds = 45): bool
{
    if (strtolower((string)$status) !== 'online' || empty($lastSeen)) {
        return false;
    }

    $timestamp = strtotime($lastSeen);

    if ($timestamp === false) {
        return false;
    }

    return $timestamp >= (time() - $windowSeconds);
}

function effectivePresenceStatus(?string $status, ?string $lastSeen): string
{
    $status = strtolower(trim((string)$status));

    if ($status === 'online' && !isRecentlyOnline($status, $lastSeen)) {
        return 'offline';
    }

    return $status !== '' ? $status : 'offline';
}

function jsonResponse(bool $success, string $message = '', array $data = [], int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message
        ], $data),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

if (empty($_SESSION['chat_csrf'])) {
    $_SESSION['chat_csrf'] = bin2hex(random_bytes(32));
}

$csrf = $_SESSION['chat_csrf'];

/*
|--------------------------------------------------------------------------
| CONTACTS + CONVERSATION AJAX
|--------------------------------------------------------------------------
*/

function requireChatCsrf(string $csrf): void
{
    $token = (string)($_POST['csrf_token'] ?? '');

    if (!hash_equals($csrf, $token)) {
        jsonResponse(false, 'Invalid security token.', [], 403);
    }
}

function getActiveUser(mysqli $conn, int $targetUserId): ?array
{
    $stmt = $conn->prepare("
        SELECT id, username, profile_pic, status
        FROM users
        WHERE id = ?
          AND is_active = 1
        LIMIT 1
    ");

    if (!$stmt) return null;

    $stmt->bind_param('i', $targetUserId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $row ?: null;
}

function hasAcceptedContact(mysqli $conn, int $userId, int $targetUserId): bool
{
    $stmt = $conn->prepare("
        SELECT id
        FROM contacts
        WHERE status = 'accepted'
          AND (
                (user_id = ? AND contact_user_id = ?)
             OR (user_id = ? AND contact_user_id = ?)
          )
        LIMIT 1
    ");

    if (!$stmt) return false;

    $stmt->bind_param(
        'iiii',
        $userId,
        $targetUserId,
        $targetUserId,
        $userId
    );

    $stmt->execute();
    $found = (bool)$stmt->get_result()->fetch_assoc();
    $stmt->close();

    return $found;
}

/* SEND REQUEST */
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'send_request') {

    requireChatCsrf($csrf);

    $targetUserId = (int)($_POST['user_id'] ?? 0);

    if ($targetUserId <= 0 || $targetUserId === $userId) {
        jsonResponse(false, 'Invalid user selected.', [], 400);
    }

    $target = getActiveUser($conn, $targetUserId);

    if (!$target) {
        jsonResponse(false, 'User not found.', [], 404);
    }

    if (hasAcceptedContact($conn, $userId, $targetUserId)) {
        jsonResponse(true, 'Contact already accepted.', ['status' => 'accepted']);
    }

    $stmt = $conn->prepare("
        SELECT id, status
        FROM contacts
        WHERE user_id = ?
          AND contact_user_id = ?
        LIMIT 1
    ");

    if (!$stmt) jsonResponse(false, 'Database error.', [], 500);

    $stmt->bind_param('ii', $userId, $targetUserId);
    $stmt->execute();
    $outgoing = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($outgoing) {
        $status = (string)$outgoing['status'];

        if ($status === 'pending') {
            jsonResponse(true, 'Request already sent.', ['status' => 'pending']);
        }

        if ($status === 'blocked') {
            jsonResponse(false, 'You cannot send a request to this user.', [], 403);
        }

        if ($status === 'declined') {
            $stmt = $conn->prepare("
                UPDATE contacts
                SET status = 'pending', updated_at = NOW()
                WHERE id = ?
            ");

            if (!$stmt) jsonResponse(false, 'Database error.', [], 500);

            $requestId = (int)$outgoing['id'];
            $stmt->bind_param('i', $requestId);
            $ok = $stmt->execute();
            $stmt->close();

            if (!$ok) jsonResponse(false, 'Could not send request.', [], 500);

            jsonResponse(true, 'Request sent.', ['status' => 'pending']);
        }
    }

    /* If the target already sent us a request, don't create a duplicate. */
    $stmt = $conn->prepare("
        SELECT id
        FROM contacts
        WHERE user_id = ?
          AND contact_user_id = ?
          AND status = 'pending'
        LIMIT 1
    ");

    if ($stmt) {
        $stmt->bind_param('ii', $targetUserId, $userId);
        $stmt->execute();
        $incoming = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($incoming) {
            jsonResponse(
                false,
                'This user has already sent you a request. Open Requests to accept it.',
                [],
                409
            );
        }
    }

    $stmt = $conn->prepare("
        INSERT INTO contacts
            (user_id, contact_user_id, status, created_at, updated_at)
        VALUES
            (?, ?, 'pending', NOW(), NOW())
    ");

    if (!$stmt) jsonResponse(false, 'Database error.', [], 500);

    $stmt->bind_param('ii', $userId, $targetUserId);

    if (!$stmt->execute()) {
        $stmt->close();
        jsonResponse(false, 'Could not send request.', [], 500);
    }

    $stmt->close();

    jsonResponse(true, 'Request sent.', ['status' => 'pending']);
}

/* GET INCOMING REQUESTS */
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'get_requests') {

    requireChatCsrf($csrf);

    $requests = [];

    $stmt = $conn->prepare("
        SELECT
            c.id AS request_id,
            c.created_at,
            u.id AS user_id,
            u.username,
            u.profile_pic,
            u.bio,
            u.status,
            u.last_seen
        FROM contacts c
        INNER JOIN users u ON u.id = c.user_id
        WHERE c.contact_user_id = ?
          AND c.status = 'pending'
          AND u.is_active = 1
        ORDER BY c.created_at DESC
    ");

    if (!$stmt) jsonResponse(false, 'Database error.', [], 500);

    $stmt->bind_param('i', $userId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $requests[] = $row;
    }

    $stmt->close();

    jsonResponse(true, 'Requests loaded.', [
        'requests' => $requests,
        'count' => count($requests)
    ]);
}

/* ACCEPT / DECLINE */
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'respond_request') {

    requireChatCsrf($csrf);

    $requestId = (int)($_POST['request_id'] ?? 0);
    $decision = strtolower(trim((string)($_POST['decision'] ?? '')));

    if ($requestId <= 0 || !in_array($decision, ['accept', 'decline'], true)) {
        jsonResponse(false, 'Invalid request action.', [], 400);
    }

    $stmt = $conn->prepare("
        SELECT id, user_id AS sender_id
        FROM contacts
        WHERE id = ?
          AND contact_user_id = ?
          AND status = 'pending'
        LIMIT 1
    ");

    if (!$stmt) jsonResponse(false, 'Database error.', [], 500);

    $stmt->bind_param('ii', $requestId, $userId);
    $stmt->execute();
    $request = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$request) {
        jsonResponse(false, 'Request no longer exists.', [], 404);
    }

    $senderId = (int)$request['sender_id'];

    try {
        $conn->begin_transaction();

        if ($decision === 'decline') {

            $stmt = $conn->prepare("
                UPDATE contacts
                SET status = 'declined', updated_at = NOW()
                WHERE id = ?
                  AND contact_user_id = ?
                  AND status = 'pending'
            ");

            if (!$stmt) throw new RuntimeException('Failed to decline request.');

            $stmt->bind_param('ii', $requestId, $userId);

            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('Failed to decline request.');
            }

            $stmt->close();
            $conn->commit();

            jsonResponse(true, 'Request declined.', ['status' => 'declined']);
        }

        $stmt = $conn->prepare("
            UPDATE contacts
            SET status = 'accepted', updated_at = NOW()
            WHERE id = ?
              AND contact_user_id = ?
              AND status = 'pending'
        ");

        if (!$stmt) throw new RuntimeException('Failed to accept request.');

        $stmt->bind_param('ii', $requestId, $userId);

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Failed to accept request.');
        }

        $stmt->close();

        /* Reverse accepted relationship. */
        $stmt = $conn->prepare("
            INSERT INTO contacts
                (user_id, contact_user_id, status, created_at, updated_at)
            VALUES
                (?, ?, 'accepted', NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                status = 'accepted',
                updated_at = NOW()
        ");

        if (!$stmt) throw new RuntimeException('Failed to create accepted contact.');

        $stmt->bind_param('ii', $userId, $senderId);

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Failed to create accepted contact.');
        }

        $stmt->close();

        /* Create/find private conversation only after acceptance. */
        $conversationIdCreated = 0;

        $stmt = $conn->prepare("
            SELECT c.id
            FROM conversations c
            INNER JOIN conversation_members cm1
                ON cm1.conversation_id = c.id
               AND cm1.user_id = ?
               AND cm1.left_at IS NULL
            INNER JOIN conversation_members cm2
                ON cm2.conversation_id = c.id
               AND cm2.user_id = ?
               AND cm2.left_at IS NULL
            WHERE c.type = 'private'
              AND (
                    SELECT COUNT(*)
                    FROM conversation_members cm3
                    WHERE cm3.conversation_id = c.id
                      AND cm3.left_at IS NULL
                  ) = 2
            LIMIT 1
        ");

        if (!$stmt) throw new RuntimeException('Failed to find conversation.');

        $stmt->bind_param('ii', $userId, $senderId);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($existing) {
            $conversationIdCreated = (int)$existing['id'];
        } else {

            $stmt = $conn->prepare("
                INSERT INTO conversations
                    (type, created_by, created_at, updated_at)
                VALUES
                    ('private', ?, NOW(), NOW())
            ");

            if (!$stmt) throw new RuntimeException('Failed to create conversation.');

            $stmt->bind_param('i', $userId);

            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('Failed to create conversation.');
            }

            $conversationIdCreated = (int)$conn->insert_id;
            $stmt->close();

            $stmt = $conn->prepare("
                INSERT INTO conversation_members
                    (conversation_id, user_id, role, joined_at)
                VALUES
                    (?, ?, 'member', NOW()),
                    (?, ?, 'member', NOW())
            ");

            if (!$stmt) throw new RuntimeException('Failed to create members.');

            $stmt->bind_param(
                'iiii',
                $conversationIdCreated,
                $userId,
                $conversationIdCreated,
                $senderId
            );

            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('Failed to create members.');
            }

            $stmt->close();
        }

        $conn->commit();

        jsonResponse(true, 'Request accepted.', [
            'status' => 'accepted',
            'conversation_id' => $conversationIdCreated
        ]);

    } catch (Throwable $e) {

        $conn->rollback();
        error_log('chat.php respond_request: ' . $e->getMessage());

        jsonResponse(false, 'Could not process the request.', [], 500);
    }
}

/* START CHAT — ACCEPTED CONTACTS ONLY */
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'start_conversation') {

    requireChatCsrf($csrf);

    $targetUserId = (int)($_POST['user_id'] ?? 0);

    if ($targetUserId <= 0 || $targetUserId === $userId) {
        jsonResponse(false, 'Invalid user selected.', [], 400);
    }

    $target = getActiveUser($conn, $targetUserId);

    if (!$target) {
        jsonResponse(false, 'User not found.', [], 404);
    }

    if (!hasAcceptedContact($conn, $userId, $targetUserId)) {
        jsonResponse(false, 'Accept the contact request before chatting.', [], 403);
    }

    try {
        $conn->begin_transaction();

        $existingId = 0;

        $stmt = $conn->prepare("
            SELECT c.id
            FROM conversations c
            INNER JOIN conversation_members cm1
                ON cm1.conversation_id = c.id
               AND cm1.user_id = ?
               AND cm1.left_at IS NULL
            INNER JOIN conversation_members cm2
                ON cm2.conversation_id = c.id
               AND cm2.user_id = ?
               AND cm2.left_at IS NULL
            WHERE c.type = 'private'
              AND (
                    SELECT COUNT(*)
                    FROM conversation_members cm3
                    WHERE cm3.conversation_id = c.id
                      AND cm3.left_at IS NULL
                  ) = 2
            LIMIT 1
        ");

        if (!$stmt) throw new RuntimeException('Failed to find conversation.');

        $stmt->bind_param('ii', $userId, $targetUserId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row) {
            $existingId = (int)$row['id'];
        }

        if ($existingId > 0) {
            $conn->commit();

            jsonResponse(true, 'Conversation opened.', [
                'conversation_id' => $existingId,
                'user' => $target
            ]);
        }

        $stmt = $conn->prepare("
            INSERT INTO conversations
                (type, created_by, created_at, updated_at)
            VALUES
                ('private', ?, NOW(), NOW())
        ");

        if (!$stmt) throw new RuntimeException('Failed to create conversation.');

        $stmt->bind_param('i', $userId);

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Failed to create conversation.');
        }

        $newConversationId = (int)$conn->insert_id;
        $stmt->close();

        $stmt = $conn->prepare("
            INSERT INTO conversation_members
                (conversation_id, user_id, role, joined_at)
            VALUES
                (?, ?, 'member', NOW()),
                (?, ?, 'member', NOW())
        ");

        if (!$stmt) throw new RuntimeException('Failed to add members.');

        $stmt->bind_param(
            'iiii',
            $newConversationId,
            $userId,
            $newConversationId,
            $targetUserId
        );

        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException('Failed to add members.');
        }

        $stmt->close();
        $conn->commit();

        jsonResponse(true, 'Conversation created.', [
            'conversation_id' => $newConversationId,
            'user' => $target
        ]);

    } catch (Throwable $e) {

        $conn->rollback();
        error_log('chat.php start_conversation: ' . $e->getMessage());

        jsonResponse(false, 'Could not open this conversation.', [], 500);
    }
}

/*
|--------------------------------------------------------------------------
| LOAD LOGGED-IN USER
|--------------------------------------------------------------------------
*/
$user = null;

$stmt = $conn->prepare("
    SELECT
        id,
        username,
        email,
        profile_pic,
        bio,
        status,
        last_seen,
        is_verified,
        is_active
    FROM users
    WHERE id = ?
    LIMIT 1
");

if ($stmt) {
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

if (!$user || (int)$user['is_active'] !== 1) {
    session_unset();
    session_destroy();
    header('Location: login.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| PRESENCE INITIALIZATION
|--------------------------------------------------------------------------
| The page load counts as activity, but heartbeats from presence.php are
| responsible for keeping the user online afterwards. Stale online rows
| are cleaned here as an additional safety net.
|--------------------------------------------------------------------------
*/
$cleanupPresence = $conn->prepare("
    UPDATE users
    SET status = 'offline'
    WHERE status = 'online'
      AND last_seen IS NOT NULL
      AND last_seen < DATE_SUB(NOW(), INTERVAL 45 SECOND)
      AND id != ?
");

if ($cleanupPresence) {
    $cleanupPresence->bind_param('i', $userId);
    $cleanupPresence->execute();
    $cleanupPresence->close();
}

$initialPresence = $conn->prepare("
    UPDATE users
    SET status = 'online',
        last_seen = NOW()
    WHERE id = ?
      AND is_active = 1
");

if ($initialPresence) {
    $initialPresence->bind_param('i', $userId);
    $initialPresence->execute();
    $initialPresence->close();
}

/*
|--------------------------------------------------------------------------
| CURRENT CONVERSATION
|--------------------------------------------------------------------------
*/
$conversationId = isset($_GET['conversation_id'])
    ? (int)$_GET['conversation_id']
    : 0;

$currentConversation = null;

if ($conversationId > 0) {
    $stmt = $conn->prepare("
        SELECT
            c.id,
            c.type,
            c.name,
            c.description,
            c.avatar,
            c.created_by,
            c.last_message_id,
            c.last_message_at,
            c.created_at,
            cm.role,
            cm.nickname,
            cm.is_muted,
            cm.is_archived
        FROM conversations c
        INNER JOIN conversation_members cm
            ON cm.conversation_id = c.id
        WHERE c.id = ?
          AND cm.user_id = ?
          AND cm.left_at IS NULL
        LIMIT 1
    ");

    if ($stmt) {
        $stmt->bind_param('ii', $conversationId, $userId);
        $stmt->execute();
        $currentConversation = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }
}

/*
|--------------------------------------------------------------------------
| CONVERSATION LIST
|--------------------------------------------------------------------------
*/
$conversations = [];

$stmt = $conn->prepare("
    SELECT
        c.id,
        c.type,
        c.name,
        c.description,
        c.avatar,
        c.last_message_at,
        cm.nickname,

        (
            SELECT u2.username
            FROM conversation_members cm2
            INNER JOIN users u2 ON u2.id = cm2.user_id
            WHERE cm2.conversation_id = c.id
              AND cm2.user_id != ?
              AND cm2.left_at IS NULL
            ORDER BY cm2.id ASC
            LIMIT 1
        ) AS other_username,

        (
            SELECT u2.profile_pic
            FROM conversation_members cm2
            INNER JOIN users u2 ON u2.id = cm2.user_id
            WHERE cm2.conversation_id = c.id
              AND cm2.user_id != ?
              AND cm2.left_at IS NULL
            ORDER BY cm2.id ASC
            LIMIT 1
        ) AS other_profile_pic,

        (
            SELECT u2.status
            FROM conversation_members cm2
            INNER JOIN users u2 ON u2.id = cm2.user_id
            WHERE cm2.conversation_id = c.id
              AND cm2.user_id != ?
              AND cm2.left_at IS NULL
            ORDER BY cm2.id ASC
            LIMIT 1
        ) AS other_status,

        (
            SELECT u2.last_seen
            FROM conversation_members cm2
            INNER JOIN users u2 ON u2.id = cm2.user_id
            WHERE cm2.conversation_id = c.id
              AND cm2.user_id != ?
              AND cm2.left_at IS NULL
            ORDER BY cm2.id ASC
            LIMIT 1
        ) AS other_last_seen,

        (
            SELECT m.message
            FROM messages m
            WHERE m.conversation_id = c.id
              AND m.is_deleted = 0
            ORDER BY m.id DESC
            LIMIT 1
        ) AS last_message

    FROM conversations c

    INNER JOIN conversation_members cm
        ON cm.conversation_id = c.id

    WHERE cm.user_id = ?
      AND cm.left_at IS NULL
      AND cm.is_archived = 0

    ORDER BY
        c.last_message_at DESC,
        c.updated_at DESC
");

if ($stmt) {
    $stmt->bind_param('iiiii', $userId, $userId, $userId, $userId, $userId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $conversations[] = $row;
    }

    $stmt->close();
}

/*
|--------------------------------------------------------------------------
| CHAT HEADER DATA
|--------------------------------------------------------------------------
*/
$chatTitle = 'Select a conversation';
$chatSubtitle = 'Search for someone to start chatting';
$chatAvatar = '';
$chatStatus = '';

if ($currentConversation) {

    if ($currentConversation['type'] === 'group') {

        $chatTitle = $currentConversation['name'] ?: 'Group conversation';
        $chatSubtitle = 'Group conversation';
        $chatAvatar = $currentConversation['avatar'] ?? '';

    } else {

        $stmt = $conn->prepare("
            SELECT
                u.username,
                u.profile_pic,
                u.status,
                u.last_seen
            FROM conversation_members cm
            INNER JOIN users u ON u.id = cm.user_id
            WHERE cm.conversation_id = ?
              AND cm.user_id != ?
              AND cm.left_at IS NULL
            LIMIT 1
        ");

        if ($stmt) {
            $stmt->bind_param('ii', $conversationId, $userId);
            $stmt->execute();

            $otherUser = $stmt->get_result()->fetch_assoc();

            $stmt->close();

            if ($otherUser) {
                $chatTitle = $otherUser['username'];
                $chatAvatar = $otherUser['profile_pic'] ?? '';
                $chatStatus = effectivePresenceStatus(
                    $otherUser['status'] ?? 'offline',
                    $otherUser['last_seen'] ?? null
                );

                $chatSubtitle =
                    $chatStatus === 'online'
                        ? 'Online'
                        : ucfirst($chatStatus);
            }
        }
    }
}


/*
|--------------------------------------------------------------------------
| INITIAL MESSAGE HISTORY
|--------------------------------------------------------------------------
| Load the current conversation directly from MySQL as a reliable first
| render. This means the chat history does not depend on the first AJAX
| response being shaped exactly as expected.
|--------------------------------------------------------------------------
*/
$initialMessages = [];

if ($currentConversation && $conversationId > 0) {

    $stmt = $conn->prepare("
        SELECT
            m.id,
            m.conversation_id,
            m.sender_id,
            m.reply_to_message_id,
            m.message_type,
            m.message,
            m.is_edited,
            m.edited_at,
            m.is_deleted,
            m.deleted_at,
            m.created_at,
            u.username,
            u.profile_pic,
            u.status
        FROM messages m
        INNER JOIN users u
            ON u.id = m.sender_id
        WHERE m.conversation_id = ?
        ORDER BY m.id ASC
        LIMIT 200
    ");

    if ($stmt) {
        $stmt->bind_param('i', $conversationId);
        $stmt->execute();

        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $row['id'] = (int)$row['id'];
            $row['conversation_id'] = (int)$row['conversation_id'];
            $row['sender_id'] = (int)$row['sender_id'];
            $row['reply_to_message_id'] =
                $row['reply_to_message_id'] !== null
                    ? (int)$row['reply_to_message_id']
                    : null;
            $row['is_edited'] = (int)$row['is_edited'];
            $row['is_deleted'] = (int)$row['is_deleted'];
            $initialMessages[] = $row;
        }

        $stmt->close();
    }
}

$userInitial = strtoupper(substr($user['username'] ?? 'U', 0, 1));
$chatInitial = strtoupper(substr($chatTitle, 0, 1));

?>
<!DOCTYPE html>
<html lang="en" class="light">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#edf8fc">
<title>Chat — Bubblegum</title>

<style>
*{margin:0;padding:0;box-sizing:border-box}
:root{
    --pink:#ff4f9a;
    --pink2:#ff79b8;
    --purple:#8b5cf6;
    --lav:#c4b5fd;
    --blue:#8fd3ff;
    --green:#32d583;
    --bg:#fff5fb;
    --bg2:#f6efff;
    --surface:rgba(255,255,255,.72);
    --surface-strong:rgba(255,255,255,.90);
    --solid:#fff;
    --text:#21182b;
    --muted:#887d92;
    --border:rgba(255,79,154,.12);
    --incoming:#fff;
    --bubble-shadow:0 14px 35px rgba(255,79,154,.13);
    --shadow:0 24px 70px rgba(117,61,126,.13);
}
body.dark{
    --bg:#160f1b;
    --bg2:#21152a;
    --surface:rgba(32,22,42,.72);
    --surface-strong:rgba(39,27,51,.92);
    --solid:#24182d;
    --text:#fff7fc;
    --muted:#b9aabd;
    --border:rgba(255,121,184,.13);
    --incoming:#30233a;
    --bubble-shadow:0 14px 35px rgba(0,0,0,.22);
    --shadow:0 24px 70px rgba(0,0,0,.34);
}
html,body{
    min-height:100%;
    font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
}
body{
    min-height:100vh;
    color:var(--text);
    overflow:hidden;
    background:
      radial-gradient(circle at 8% 8%,rgba(255,79,154,.22),transparent 20%),
      radial-gradient(circle at 92% 12%,rgba(139,92,246,.18),transparent 22%),
      radial-gradient(circle at 82% 88%,rgba(143,211,255,.17),transparent 21%),
      linear-gradient(135deg,var(--bg),var(--bg2));
}
body::before,body::after{
    content:"";
    position:fixed;
    border-radius:50%;
    pointer-events:none;
    z-index:-1;
    filter:blur(1px);
    animation:floatBubble 12s ease-in-out infinite;
}
body::before{
    width:170px;height:170px;left:-50px;top:18%;
    background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.9),rgba(255,121,184,.25) 45%,transparent 70%);
}
body::after{
    width:220px;height:220px;right:-70px;bottom:8%;
    background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.8),rgba(139,92,246,.20) 45%,transparent 70%);
    animation-delay:-5s;
}
button,input,textarea{font:inherit}
button{cursor:pointer}
.app{height:100vh;display:flex;padding:16px;gap:16px;position:relative}
.app::before{
    content:"";
    position:absolute;left:30%;top:-70px;width:190px;height:190px;
    border-radius:50%;
    background:radial-gradient(circle at 35% 30%,rgba(255,255,255,.95),rgba(255,79,154,.14) 45%,transparent 70%);
    pointer-events:none;
    animation:floatBubble 9s ease-in-out infinite reverse;
}
.sidebar,.chat{
    position:relative;
    background:var(--surface);
    backdrop-filter:blur(30px) saturate(140%);
    -webkit-backdrop-filter:blur(30px) saturate(140%);
    border:1px solid var(--border);
    box-shadow:var(--shadow);
}
.sidebar{width:370px;min-width:370px;height:calc(100vh - 32px);border-radius:36px;display:flex;flex-direction:column;overflow:hidden}
.chat{flex:1;height:calc(100vh - 32px);border-radius:36px;display:flex;flex-direction:column;overflow:hidden}
.sidebar::before,.chat::before{
    content:"";
    position:absolute;left:12%;right:12%;top:-45px;height:100px;
    border-radius:50%;
    background:linear-gradient(90deg,transparent,rgba(255,255,255,.38),transparent);
    transform:rotate(-3deg);
    pointer-events:none;
}
.sidebar-header{
    padding:18px 20px;
    display:flex;align-items:center;justify-content:space-between;
    border-bottom:1px solid var(--border);
}
.brand{display:flex;align-items:center;gap:12px}
.brand-logo{
    width:48px;height:48px;border-radius:18px;
    display:grid;place-items:center;color:#fff;font-size:22px;
    background:linear-gradient(135deg,var(--pink),var(--purple));
    box-shadow:0 10px 28px rgba(255,79,154,.25);
    position:relative;
    overflow:hidden;
}
.brand-logo::after{
    content:"";position:absolute;width:16px;height:8px;border-radius:50%;
    background:rgba(255,255,255,.55);left:9px;top:8px;transform:rotate(-22deg);
}
.brand-text h1{font-size:18px;font-weight:780;letter-spacing:-.4px}
.brand-text span{font-size:11px;color:var(--muted)}
.header-actions{display:flex;gap:7px}
.icon-btn,.composer-btn{
    border:1px solid transparent;color:var(--text);background:rgba(255,255,255,.28);
    transition:.25s ease;
}
.icon-btn{width:40px;height:40px;border-radius:16px;font-size:17px}
.icon-btn:hover,.composer-btn:hover{
    transform:translateY(-2px) scale(1.03);
    background:rgba(255,79,154,.11);color:var(--pink);
    border-color:rgba(255,79,154,.12);
}
.new-chat-btn{
    width:42px;height:42px;border:0;border-radius:17px;color:#fff;
    background:linear-gradient(135deg,var(--pink),var(--purple));
    box-shadow:0 10px 24px rgba(255,79,154,.25);
    font-size:21px;transition:.25s;position:relative;overflow:hidden;
}
.new-chat-btn::before{
    content:"";position:absolute;width:18px;height:7px;border-radius:50%;
    background:rgba(255,255,255,.55);left:8px;top:7px;transform:rotate(-25deg)
}
.new-chat-btn:hover{transform:translateY(-3px) rotate(2deg)}
.search-box{padding:14px 18px 10px}
.search-wrapper{position:relative}
.search-wrapper span{position:absolute;left:15px;top:50%;transform:translateY(-50%);color:var(--muted)}
.search-input{
    width:100%;outline:0;border:1px solid var(--border);border-radius:20px;
    padding:13px 16px 13px 42px;background:rgba(255,255,255,.40);color:var(--text);
    box-shadow:inset 0 1px 0 rgba(255,255,255,.55);
}
.search-input:focus{border-color:rgba(255,79,154,.35);box-shadow:0 0 0 4px rgba(255,79,154,.07)}
.conversations{flex:1;overflow-y:auto;padding:5px 10px 10px}
.conversations::-webkit-scrollbar,.messages::-webkit-scrollbar,.user-results::-webkit-scrollbar{width:5px}
.conversations::-webkit-scrollbar-thumb,.messages::-webkit-scrollbar-thumb,.user-results::-webkit-scrollbar-thumb{background:rgba(255,79,154,.18);border-radius:20px}
.conversation{
    display:flex;align-items:center;gap:12px;padding:12px;margin-bottom:6px;
    border-radius:22px;text-decoration:none;color:var(--text);transition:.22s ease;
    border:1px solid transparent;position:relative;
}
.conversation:hover{background:rgba(255,121,184,.07);transform:translateX(3px)}
.conversation.active{
    background:linear-gradient(135deg,rgba(255,121,184,.15),rgba(196,181,253,.15));
    border-color:rgba(255,79,154,.12);box-shadow:0 10px 25px rgba(255,79,154,.08)
}
.avatar{
    width:50px;height:50px;min-width:50px;border-radius:19px;
    background:linear-gradient(135deg,var(--pink),var(--purple));color:#fff;
    display:grid;place-items:center;font-weight:780;overflow:hidden;position:relative;
    box-shadow:0 8px 20px rgba(255,79,154,.15)
}
.avatar img{width:100%;height:100%;object-fit:cover}
.avatar::after{
    content:"";position:absolute;width:14px;height:6px;border-radius:50%;
    background:rgba(255,255,255,.38);left:8px;top:7px;transform:rotate(-24deg);pointer-events:none
}
.online-dot{
    width:11px;height:11px;border-radius:50%;background:var(--green);
    border:2px solid var(--solid);position:absolute;bottom:2px;right:2px;
    box-shadow:0 0 0 3px rgba(50,213,131,.10)
}
.conversation-info{flex:1;min-width:0}
.conversation-top{display:flex;justify-content:space-between;gap:8px}
.conversation-name{font-size:14px;font-weight:780;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.conversation-time{font-size:10px;color:var(--muted);white-space:nowrap}
.conversation-last{margin-top:5px;color:var(--muted);font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.user-footer{
    padding:13px 14px;border-top:1px solid var(--border);
    display:flex;align-items:center;gap:10px;background:rgba(255,255,255,.14)
}
.user-footer .avatar{width:43px;height:43px;min-width:43px;border-radius:16px}
.user-info{flex:1;min-width:0}
.user-name,.user-email{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.user-name{font-size:13px;font-weight:780}.user-email{font-size:10px;color:var(--muted)}
.logout-btn{
    width:40px;height:40px;border:0;border-radius:15px;background:rgba(239,68,68,.09);
    color:#ef4444;transition:.22s
}
.logout-btn:hover{background:#ef4444;color:#fff;transform:translateY(-2px)}
.chat-header{
    min-height:88px;padding:16px 22px;display:flex;align-items:center;gap:13px;
    border-bottom:1px solid var(--border);background:rgba(255,255,255,.12)
}
.chat-user{flex:1;min-width:0}.chat-user-name{font-size:17px;font-weight:780;letter-spacing:-.3px}
.chat-user-status{font-size:12px;color:var(--muted);margin-top:4px}.status-online{color:var(--green)}
.empty-state{
    flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:30px
}
.empty-icon{
    width:112px;height:112px;border-radius:38px;display:grid;place-items:center;font-size:48px;margin-bottom:18px;
    background:linear-gradient(135deg,rgba(255,121,184,.20),rgba(139,92,246,.16));
    box-shadow:0 20px 45px rgba(255,79,154,.12);
    animation:bob 4s ease-in-out infinite;
}
.empty-state h2{font-size:24px;margin-bottom:8px;font-weight:780}.empty-state p{max-width:400px;color:var(--muted);font-size:14px;line-height:1.6}
.messages{
    flex:1;overflow-y:auto;padding:30px;display:flex;flex-direction:column;gap:13px;
    background:
      radial-gradient(circle at 12% 18%,rgba(255,121,184,.08),transparent 18%),
      radial-gradient(circle at 88% 82%,rgba(139,92,246,.08),transparent 20%);
}
.message{max-width:min(70%,650px);display:flex;flex-direction:column;gap:5px;animation:messageIn .28s ease both}
.message.incoming{align-self:flex-start}.message.outgoing{align-self:flex-end;align-items:flex-end}
.message-bubble{
    padding:13px 17px;border-radius:23px;font-size:14px;line-height:1.55;
    word-wrap:break-word;white-space:pre-wrap;box-shadow:var(--bubble-shadow);position:relative;
}
.message-bubble::before{
    content:"";position:absolute;width:18px;height:7px;border-radius:50%;
    background:rgba(255,255,255,.55);top:6px;left:13px;transform:rotate(-18deg);opacity:.75
}
.incoming .message-bubble{background:var(--incoming);border-bottom-left-radius:7px}
.outgoing .message-bubble{
    background:linear-gradient(135deg,var(--pink),var(--pink2) 48%,#b66cff);
    color:#fff;border-bottom-right-radius:7px;box-shadow:0 12px 28px rgba(255,79,154,.22)
}
.message-meta{display:flex;align-items:center;gap:5px;font-size:10px;color:var(--muted);padding:0 5px}
.outgoing .message-meta{justify-content:flex-end}.read-status{color:#4f9cff}
.composer{
    padding:14px 17px;border-top:1px solid var(--border);display:flex;align-items:center;gap:9px;
    background:rgba(255,255,255,.14)
}
.composer-btn{
    width:44px;height:44px;border-radius:17px;background:rgba(255,255,255,.40);color:var(--muted);font-size:17px
}
.message-input{
    flex:1;min-width:0;max-height:120px;border:1px solid var(--border);outline:0;
    background:rgba(255,255,255,.55);color:var(--text);border-radius:22px;padding:12px 16px;resize:none;
    box-shadow:inset 0 1px 0 rgba(255,255,255,.7)
}
body.dark .message-input{background:rgba(255,255,255,.06)}
.message-input:focus{border-color:rgba(255,79,154,.35);box-shadow:0 0 0 4px rgba(255,79,154,.07)}
.send-btn{
    width:48px;height:48px;border:0;border-radius:19px;background:linear-gradient(135deg,var(--pink),var(--purple));
    color:#fff;font-size:18px;transition:.25s;box-shadow:0 10px 25px rgba(255,79,154,.25)
}
.send-btn:hover{transform:translateY(-3px) rotate(-2deg)}.send-btn:disabled{opacity:.55;cursor:not-allowed;transform:none}
.loading{text-align:center;color:var(--muted);padding:30px;font-size:13px}.back-btn{display:none}

/* fully bubbled user picker */
.modal-backdrop{
    position:fixed;inset:0;z-index:100;display:none;align-items:center;justify-content:center;padding:20px;
    background:rgba(39,17,47,.32);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px)
}
.modal-backdrop.open{display:flex;animation:fadeIn .2s ease}
.user-modal{
    width:min(570px,100%);max-height:min(730px,92vh);background:var(--surface-strong);color:var(--text);
    border:1px solid var(--border);border-radius:34px;box-shadow:0 35px 100px rgba(65,24,77,.22);
    overflow:hidden;animation:modalIn .25s ease;position:relative
}
.user-modal::before{
    content:"";position:absolute;width:140px;height:50px;border-radius:50%;
    background:rgba(255,255,255,.35);top:-18px;left:28px;transform:rotate(-8deg);pointer-events:none
}
.modal-head{padding:20px;display:flex;align-items:center;gap:12px;border-bottom:1px solid var(--border)}
.modal-head-text{flex:1}.modal-head h2{font-size:20px;font-weight:780}.modal-head p{font-size:12px;color:var(--muted);margin-top:4px}
.modal-close{
    width:40px;height:40px;border:0;border-radius:16px;background:rgba(255,255,255,.38);color:var(--text);font-size:20px;transition:.2s
}
.modal-close:hover{background:rgba(255,79,154,.11);color:var(--pink);transform:rotate(5deg)}
.modal-search{padding:15px 18px}
.user-search-input{
    width:100%;border:1px solid var(--border);outline:0;border-radius:22px;padding:14px 16px;
    background:rgba(255,255,255,.48);color:var(--text)
}
.user-search-input:focus{border-color:rgba(255,79,154,.35);box-shadow:0 0 0 4px rgba(255,79,154,.07)}
.user-results{max-height:450px;overflow-y:auto;padding:0 10px 14px}
.user-row{
    width:100%;border:1px solid transparent;background:transparent;color:var(--text);
    display:flex;align-items:center;gap:12px;text-align:left;padding:12px;border-radius:23px;transition:.2s
}
.user-row:hover{
    background:linear-gradient(135deg,rgba(255,121,184,.10),rgba(196,181,253,.10));
    border-color:rgba(255,79,154,.10);transform:translateX(3px)
}
.user-row .avatar{width:48px;height:48px;min-width:48px;border-radius:18px}
.user-main{flex:1;min-width:0}.user-username{font-weight:780;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.user-bio{font-size:11px;color:var(--muted);margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.user-status{font-size:11px;color:var(--muted);display:flex;align-items:center;gap:5px}
.user-status-dot{width:7px;height:7px;border-radius:50%;background:#aaa}.user-status-dot.online{background:var(--green)}
.user-arrow{font-size:22px;color:var(--muted)}.user-empty{padding:38px 20px;text-align:center;color:var(--muted);font-size:13px}.search-loading{padding:28px;text-align:center;color:var(--muted);font-size:13px}
.toast{
    position:fixed;right:22px;bottom:22px;z-index:200;padding:13px 17px;border-radius:19px;
    background:var(--solid);border:1px solid var(--border);box-shadow:0 18px 45px rgba(0,0,0,.16);font-size:13px;display:none
}
.toast.show{display:block;animation:toastIn .25s ease}
@keyframes fadeIn{from{opacity:0}to{opacity:1}}
@keyframes modalIn{from{opacity:0;transform:translateY(14px) scale(.97)}to{opacity:1;transform:none}}
@keyframes messageIn{from{opacity:0;transform:translateY(8px) scale(.985)}to{opacity:1;transform:none}}
@keyframes toastIn{from{opacity:0;transform:translateY(10px) scale(.98)}to{opacity:1;transform:none}}
@keyframes floatBubble{0%,100%{transform:translate3d(0,0,0) rotate(0deg)}50%{transform:translate3d(12px,-22px,0) rotate(4deg)}}
@keyframes bob{0%,100%{transform:translateY(0) rotate(0)}50%{transform:translateY(-8px) rotate(2deg)}}
@media(max-width:900px){
    .app{padding:0;gap:0}.sidebar{width:320px;min-width:320px;height:100vh;border-radius:0}.chat{height:100vh;border-radius:0}
}
@media(max-width:700px){
    .sidebar{width:100%;min-width:100%}.chat{display:none;width:100%}
    body.mobile-chat-open .sidebar{display:none}body.mobile-chat-open .chat{display:flex}
    .chat-header{min-height:72px;padding:12px 14px}.messages{padding:18px}.message{max-width:88%}
    .back-btn{display:inline-flex!important}.modal-backdrop{padding:10px}.user-modal{max-height:94vh;border-radius:28px}.user-results{max-height:55vh}
}
@media(prefers-reduced-motion:reduce){
    *,*::before,*::after{scroll-behavior:auto!important;animation-duration:.01ms!important;animation-iteration-count:1!important}
}

.request-btn{position:relative}
.request-badge{
    position:absolute;right:-2px;top:-3px;min-width:17px;height:17px;padding:0 4px;
    border-radius:999px;background:var(--pink);color:#fff;font-size:9px;font-weight:780;
    display:none;align-items:center;justify-content:center;border:2px solid var(--solid)
}
.request-badge.show{display:flex}
.request-actions{display:flex;gap:7px;align-items:center}
.request-action{
    border:0;border-radius:14px;padding:8px 10px;font-size:11px;font-weight:780;cursor:pointer;
    transition:.2s
}
.request-action.accept{background:linear-gradient(135deg,#ff5aa8,#b78cff);color:#fff}
.request-action.decline{background:rgba(120,120,140,.10);color:var(--text)}
.request-action:hover{transform:translateY(-1px)}

.attachment-preview{
    display:flex;
    align-items:center;
    gap:12px;
    margin:0 18px 8px;
    padding:10px 12px;
    border:1px solid var(--border);
    border-radius:20px;
    background:var(--surface);
    box-shadow:0 10px 30px rgba(30,20,60,.07);
    backdrop-filter:blur(18px);
    -webkit-backdrop-filter:blur(18px);
}
.attachment-preview[hidden]{display:none}
.attachment-preview-icon{
    width:46px;height:46px;flex:0 0 46px;
    border-radius:15px;
    display:flex;align-items:center;justify-content:center;
    overflow:hidden;
    background:linear-gradient(135deg,#ff4f9a,#8b5cf6);
    color:#fff;font-size:22px;font-weight:780;
}
.attachment-preview-icon img{
    width:100%;height:100%;object-fit:cover;display:block;
}
.attachment-preview-info{min-width:0;flex:1}
.attachment-preview-name{
    color:var(--text);font-size:13px;font-weight:780;
    white-space:nowrap;overflow:hidden;text-overflow:ellipsis;
}
.attachment-preview-size{color:var(--muted);font-size:11px;margin-top:3px}
.attachment-remove{
    width:34px;height:34px;border:0;border-radius:50%;
    background:rgba(255,79,154,.10);color:var(--pink);
    font-size:22px;line-height:1;cursor:pointer;
    display:flex;align-items:center;justify-content:center;
}
.attachment-remove:hover{background:rgba(255,79,154,.18);transform:scale(1.04)}


.message-attachment{
    max-width:320px;
    margin-bottom:7px;
}
.message-attachment > a{
    display:block;
    text-decoration:none;
}
.message-attachment img{
    display:block;
    width:100%;
    max-width:320px;
    max-height:280px;
    object-fit:cover;
    border-radius:18px;
    box-shadow:0 8px 24px rgba(40,20,70,.12);
}
.file-attachment-card{
    display:flex !important;
    align-items:center;
    gap:10px;
    min-width:220px;
    max-width:300px;
    padding:11px 13px;
    border-radius:17px;
    background:rgba(255,255,255,.72);
    border:1px solid rgba(255,255,255,.72);
    color:var(--text);
}
.dark .file-attachment-card{
    background:rgba(30,24,48,.72);
}
.file-attachment-icon{
    width:42px;height:42px;flex:0 0 42px;
    border-radius:14px;
    display:flex;align-items:center;justify-content:center;
    background:linear-gradient(135deg,#ff4f9a,#8b5cf6);
    font-size:20px;
}
.file-attachment-info{
    min-width:0;
    display:flex;
    flex-direction:column;
    gap:3px;
}
.file-attachment-info strong{
    max-width:205px;
    overflow:hidden;
    text-overflow:ellipsis;
    white-space:nowrap;
    font-size:12px;
}
.file-attachment-info small{
    opacity:.65;
    font-size:10px;
}
.attachment-caption{
    margin-top:6px;
    white-space:pre-wrap;
    overflow-wrap:anywhere;
}


/* =========================================================
   iOS / INSTAGRAM STYLE MEDIA VIEWER
========================================================= */

.media-viewer{
    position:fixed;
    inset:0;
    z-index:99999;
    display:none;
    align-items:center;
    justify-content:center;
    overflow:hidden;
    touch-action:none;
}
.media-viewer.open{
    display:flex;
    animation:mediaViewerFadeIn .22s ease both;
}
.media-viewer.closing{
    display:flex;
    animation:mediaViewerFadeOut .18s ease both;
}
.media-viewer-backdrop{
    position:absolute;
    inset:0;
    background:rgba(8,6,18,.78);
    backdrop-filter:blur(28px) saturate(125%);
    -webkit-backdrop-filter:blur(28px) saturate(125%);
}
.media-viewer-topbar{
    position:absolute;
    top:max(16px, env(safe-area-inset-top));
    left:16px;
    right:16px;
    z-index:100;
    display:flex;
    align-items:center;
    justify-content:space-between;
    pointer-events:none;
}
.media-viewer-topbar > * {
    pointer-events:auto;
}
.media-viewer-close,
.media-viewer-download{
    width:44px;
    height:44px;
    border:1px solid rgba(255,255,255,.18);
    border-radius:50%;
    background:rgba(255,255,255,.11);
    color:#fff;
    box-shadow:0 10px 35px rgba(0,0,0,.25);
    backdrop-filter:blur(20px);
    -webkit-backdrop-filter:blur(20px);
    display:flex;
    align-items:center;
    justify-content:center;
    font-size:25px;
    cursor:pointer;
    pointer-events:auto;
    transition:transform .18s ease, background .18s ease;
}
.media-viewer-download{
    font-size:24px;
    line-height:1;
    flex:0 0 44px;
}
.media-viewer-download span{
    display:block;
    line-height:1;
}
.media-viewer-close:hover,
.media-viewer-download:hover{
    transform:scale(1.06);
    background:rgba(255,255,255,.18);
}
.media-viewer-title{
    max-width:60%;
    color:#fff;
    font-size:13px;
    font-weight:700;
    white-space:nowrap;
    overflow:hidden;
    text-overflow:ellipsis;
    text-align:center;
}
.media-viewer-stage{
    position:relative;
    z-index:2;
    width:100%;
    height:100vh;
    display:flex;
    align-items:center;
    justify-content:center;
    overflow:hidden;
    touch-action:none;
}
.media-viewer-image,
.media-viewer-video{
    max-width:92vw;
    max-height:84vh;
    width:auto;
    height:auto;
    object-fit:contain;
    border-radius:18px;
    box-shadow:0 30px 90px rgba(0,0,0,.45);
    user-select:none;
    -webkit-user-drag:none;
    transform-origin:center center;
    will-change:transform;
}
.media-viewer-image{
    cursor:zoom-in;
}
.media-viewer-image.zoomed{
    cursor:grab;
}
.media-viewer-image.dragging{
    cursor:grabbing;
}
.media-viewer-caption{
    position:absolute;
    z-index:3;
    left:20px;
    right:20px;
    bottom:max(22px, env(safe-area-inset-bottom));
    color:#fff;
    text-align:center;
    font-size:12px;
    font-weight:600;
    text-shadow:0 2px 12px rgba(0,0,0,.7);
    pointer-events:none;
}
.media-viewer-loader{
    position:absolute;
    z-index:4;
    width:44px;
    height:44px;
    border-radius:50%;
    display:none;
    align-items:center;
    justify-content:center;
    background:rgba(255,255,255,.10);
    backdrop-filter:blur(15px);
}
.media-viewer-loader span{
    width:22px;
    height:22px;
    border-radius:50%;
    border:2px solid rgba(255,255,255,.35);
    border-top-color:#fff;
    animation:mediaViewerSpin .7s linear infinite;
}
.media-viewer.loading .media-viewer-loader{
    display:flex;
}
@keyframes mediaViewerFadeIn{
    from{opacity:0}
    to{opacity:1}
}
@keyframes mediaViewerFadeOut{
    from{opacity:1}
    to{opacity:0}
}
@keyframes mediaViewerSpin{
    to{transform:rotate(360deg)}
}
@media (max-width:600px){
    .media-viewer-image,
    .media-viewer-video{
        max-width:96vw;
        max-height:82vh;
        border-radius:12px;
    }
    .media-viewer-topbar{
        left:12px;
        right:12px;
    }
    .media-viewer-close,
    .media-viewer-download{
        width:42px;
        height:42px;
    }
}
@media (prefers-reduced-motion:reduce){
    .media-viewer.open,
    .media-viewer.closing{
        animation:none;
    }
}


/* =========================================================
   PREMIUM MESSAGE ACTIONS + DELETE MODAL
========================================================= */
.message { position: relative; }
.message-actions {
    position: absolute;
    top: -7px;
    right: 8px;
    z-index: 8;
    opacity: 0;
    transform: translateY(4px) scale(.96);
    pointer-events: none;
    transition: opacity .18s ease, transform .18s ease;
}
.message.outgoing:hover .message-actions,
.message-actions:focus-within {
    opacity: 1;
    transform: translateY(0) scale(1);
    pointer-events: auto;
}
.message-action-trigger {
    width: 30px;
    height: 30px;
    border: 1px solid rgba(255,255,255,.10);
    border-radius: 999px;
    background: rgba(18,18,22,.86);
    color: rgba(255,255,255,.78);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    cursor: pointer;
    box-shadow: 0 8px 24px rgba(0,0,0,.24);
}
.message-action-menu {
    position: absolute;
    top: 34px;
    right: 0;
    min-width: 180px;
    padding: 6px;
    border: 1px solid rgba(255,255,255,.10);
    border-radius: 14px;
    background: rgba(20,20,24,.96);
    box-shadow: 0 18px 50px rgba(0,0,0,.42);
    backdrop-filter: blur(22px);
    -webkit-backdrop-filter: blur(22px);
    opacity: 0;
    visibility: hidden;
    transform: translateY(-5px) scale(.98);
    transform-origin: top right;
    transition: .16s ease;
}
.message-action-menu.open {
    opacity: 1;
    visibility: visible;
    transform: translateY(0) scale(1);
}
.message-action-menu button {
    width: 100%;
    border: 0;
    background: transparent;
    color: #fff;
    padding: 11px 12px;
    border-radius: 10px;
    text-align: left;
    cursor: pointer;
    font: inherit;
}
.message-action-menu button:hover { background: rgba(255,255,255,.07); }
.message-action-delete { color: #ff7fae !important; }
.delete-modal {
    position: fixed; inset: 0; z-index: 10000;
    display: grid; place-items: center;
    opacity: 0; visibility: hidden; pointer-events: none;
    transition: opacity .18s ease, visibility .18s ease;
}
.delete-modal.open { opacity: 1; visibility: visible; pointer-events: auto; }
.delete-modal-backdrop { position: absolute; inset: 0; background: rgba(0,0,0,.68); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px); }
.delete-modal-card {
    position: relative; width: min(420px, calc(100% - 32px));
    padding: 26px; border-radius: 24px;
    border: 1px solid rgba(255,255,255,.12);
    background: rgba(22,22,27,.94); color: #fff;
    box-shadow: 0 30px 100px rgba(0,0,0,.5);
    transform: translateY(12px) scale(.97); transition: transform .2s ease;
}
.delete-modal.open .delete-modal-card { transform: translateY(0) scale(1); }
.delete-modal-icon {
    width: 48px; height: 48px; display: grid; place-items: center;
    border-radius: 16px; background: rgba(255,79,154,.12);
    color: #ff79b8; font-size: 22px; margin-bottom: 16px;
}
.delete-modal-card h2 { font-size: 21px; margin-bottom: 8px; }
.delete-modal-card p { color: rgba(255,255,255,.62); line-height: 1.55; font-size: 14px; }
.delete-modal-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 22px; }
.delete-modal-actions button {
    border: 0; border-radius: 12px; padding: 11px 15px;
    font: inherit; cursor: pointer;
}
.delete-cancel { background: rgba(255,255,255,.07); color: #fff; }
.delete-confirm { background: #ff4f9a; color: #fff; box-shadow: 0 8px 25px rgba(255,79,154,.24); }
.delete-confirm:disabled { opacity: .6; cursor: wait; }
@media (max-width: 700px) {
    .message-actions { opacity: 1; transform: none; pointer-events: auto; }
    .message-action-trigger { width: 28px; height: 28px; }
}
</style>
<link rel="stylesheet" href="assets/css/logicbloom.css">
</head>

<body class="lb-page lb-page-chat">

<div class="app">

<aside class="sidebar">

    <div class="sidebar-header">
        <div class="brand">
            <div class="brand-logo"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v12H9l-5 4z"/></svg></div>
            <div class="brand-text">
                <h1>Bubblegum</h1>
                <span>Private messaging</span>
            </div>
        </div>

        <div class="header-actions">

            <button type="button" class="icon-btn request-btn" id="openRequests" title="Contact requests"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Contact requests"><path d="M4 5h16v12H9l-5 4Z"/></svg><span class="request-badge" id="requestBadge">0</span></button>
            <button type="button" class="new-chat-btn" id="openUserSearch" title="Search users"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="New chat"><path d="M12 4v16M4 12h16"/></svg></button>
        </div>
    </div>

    <div class="search-box">
        <div class="search-wrapper">
            <span><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Search"><path d="M21 21l-5-5M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0"/></svg></span>
            <input
                type="text"
                id="conversationSearch"
                class="search-input"
                placeholder="Search conversations..."
                autocomplete="off"
            >
        </div>
    </div>

    <div class="conversations" id="conversationList">

        <?php if (empty($conversations)): ?>

            <div class="loading">No conversations yet.<br>Tap ＋ to find someone.</div>

        <?php else: ?>

            <?php foreach ($conversations as $conversation): ?>

                <?php
                $isGroup = $conversation['type'] === 'group';

                $name = $isGroup
                    ? ($conversation['name'] ?: 'Group')
                    : ($conversation['nickname']
                        ?: ($conversation['other_username'] ?: 'Unknown user'));

                $avatar = $isGroup
                    ? ($conversation['avatar'] ?? '')
                    : ($conversation['other_profile_pic'] ?? '');

                $status = effectivePresenceStatus(
                    $conversation['other_status'] ?? 'offline',
                    $conversation['other_last_seen'] ?? null
                );

                $lastMessage = $conversation['last_message'] ?: 'No messages yet';

                $active = $conversationId === (int)$conversation['id'];
                ?>

                <a
                    href="chat.php?conversation_id=<?= (int)$conversation['id'] ?>"
                    class="conversation <?= $active ? 'active' : '' ?>"
                    data-name="<?= e(strtolower($name)) ?>"
                >
                    <div class="avatar">

                        <?php if ($avatar): ?>
                            <img src="<?= e($avatar) ?>" alt="">
                        <?php else: ?>
                            <?= e(strtoupper(substr($name, 0, 1))) ?>
                        <?php endif; ?>

                        <?php if (!$isGroup && $status === 'online'): ?>
                            <span class="online-dot"></span>
                        <?php endif; ?>

                    </div>

                    <div class="conversation-info">
                        <div class="conversation-top">

                            <div class="conversation-name">
                                <?= e($name) ?>
                            </div>

                            <?php if ($conversation['last_message_at']): ?>
                                <div class="conversation-time">
                                    <?= e(date('H:i', strtotime($conversation['last_message_at']))) ?>
                                </div>
                            <?php endif; ?>

                        </div>

                        <div class="conversation-last">
                            <?= e($lastMessage) ?>
                        </div>
                    </div>
                </a>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

    <div class="user-footer">

        <div class="avatar">

            <?php if (!empty($user['profile_pic'])): ?>
                <img src="<?= e($user['profile_pic']) ?>" alt="">
            <?php else: ?>
                <?= e($userInitial) ?>
            <?php endif; ?>

            <span class="online-dot"></span>
        </div>

        <div class="user-info">
            <div class="user-name"><?= e($user['username']) ?></div>
            <div class="user-email"><?= e($user['email']) ?></div>
        </div>

        <button type="button" class="logout-btn" id="logoutBtn" title="Logout"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h4"/></svg></button>
    </div>

</aside>

<main class="chat">

<?php if (!$currentConversation): ?>

    <div class="empty-state">
        <div class="empty-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v12H9l-5 4z"/></svg></div>
        <h2>Start a new conversation</h2>
        <p>Tap the <strong><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="New chat"><path d="M12 4v16M4 12h16"/></svg></strong> button and search for a user to start chatting.</p>
        <button type="button" class="new-chat-btn" id="emptyNewChat" style="margin-top:18px;width:52px;height:52px"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="New chat"><path d="M12 4v16M4 12h16"/></svg></button>
    </div>

<?php else: ?>

    <header class="chat-header">

        <button type="button" class="icon-btn back-btn" id="backBtn"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Back to chat"><path d="M20 12H4m7-7-7 7 7 7"/></svg></button>

        <div class="avatar">

            <?php if ($chatAvatar): ?>
                <img src="<?= e($chatAvatar) ?>" alt="">
            <?php else: ?>
                <?= e($chatInitial) ?>
            <?php endif; ?>

            <?php if ($chatStatus === 'online'): ?>
                <span class="online-dot"></span>
            <?php endif; ?>

        </div>

        <div class="chat-user">
            <div class="chat-user-name"><?= e($chatTitle) ?></div>
            <div class="chat-user-status <?= $chatStatus === 'online' ? 'status-online' : '' ?>">
                <?= e($chatSubtitle) ?>
            </div>
        </div>

        <button type="button" class="icon-btn" title="Search messages" id="searchMessagesBtn"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Search"><path d="M21 21l-5-5M18 10a8 8 0 1 1-16 0 8 8 0 0 1 16 0"/></svg></button>

        <button type="button" class="icon-btn" title="More options" id="moreChatBtn">⋮</button>

    </header>

    <section
        class="messages"
        id="messages"
        data-conversation-id="<?= $conversationId ?>"
        data-user-id="<?= $userId ?>"
    >
        <div class="loading" id="messageLoading">Loading messages...</div>
    </section>

    <!-- ATTACHMENT PREVIEW -->
    <div class="attachment-preview" id="attachmentPreview" hidden>
        <div class="attachment-preview-icon" id="attachmentPreviewIcon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h4"/></svg></div>
        <div class="attachment-preview-info">
            <div class="attachment-preview-name" id="attachmentPreviewName"></div>
            <div class="attachment-preview-size" id="attachmentPreviewSize"></div>
        </div>
        <button type="button" class="attachment-remove" id="attachmentRemove" title="Remove attachment">×</button>
    </div>

    <form class="composer" id="messageForm" autocomplete="off">

        <button type="button" class="composer-btn" title="Emoji" id="emojiBtn"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h4"/></svg></button>

        <button type="button" class="composer-btn" title="Attach file" id="attachmentBtn"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h4"/></svg></button>

        <input type="file" id="fileInput" hidden accept="image/*,video/*,audio/*,.pdf,.doc,.docx,.xls,.xlsx,.csv,.zip,.rar,.7z">

        <textarea
            id="messageInput"
            class="message-input"
            rows="1"
            maxlength="5000"
            placeholder="Type a message..."
        ></textarea>

        <button type="submit" class="send-btn" title="Send message"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Send message"><path d="M3 3l18 9-18 9 4-9Zm4 9h14"/></svg></button>

    </form>

<?php endif; ?>

</main>
</div>

<!-- CONTACT REQUESTS MODAL -->
<div class="modal-backdrop" id="requestsModal" aria-hidden="true">
    <div class="user-modal" role="dialog" aria-modal="true" aria-labelledby="requestsModalTitle">
        <div class="modal-head">
            <div class="brand-logo" style="width:42px;height:42px;font-size:18px"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Contact requests"><path d="M4 5h16v12H9l-5 4Z"/></svg></div>
            <div class="modal-head-text">
                <h2 id="requestsModalTitle">Contact requests</h2>
                <p>Accept a request before private chat becomes available.</p>
            </div>
            <button type="button" class="modal-close" id="closeRequests">×</button>
        </div>
        <div class="user-results" id="requestResults">
            <div class="user-empty">Loading requests…</div>
        </div>
    </div>
</div>

<!-- USER SEARCH / SELECT MODAL -->
<div class="modal-backdrop" id="userModal" aria-hidden="true">

    <div class="user-modal" role="dialog" aria-modal="true" aria-labelledby="userModalTitle">

        <div class="modal-head">
            <div class="brand-logo" style="width:42px;height:42px;font-size:18px"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 4h16v16H4zM8 8h8M8 12h8M8 16h4"/></svg></div>

            <div class="modal-head-text">
                <h2 id="userModalTitle">Start a new chat</h2>
                <p>Search users, send requests, and chat after acceptance.</p>
            </div>

            <button type="button" class="modal-close" id="closeUserSearch">×</button>
        </div>

        <div class="modal-search">
            <input
                type="search"
                id="userSearchInput"
                class="user-search-input"
                placeholder="Search by username..."
                autocomplete="off"
            >
        </div>

        <div class="user-results" id="userResults">
            <div class="user-empty">Type at least 1 character to search.</div>
        </div>

    </div>
</div>

<div class="toast" id="toast"></div>

<script>
const csrfToken = <?= json_encode($csrf) ?>;

/*
|--------------------------------------------------------------------------
| Presence heartbeat
|--------------------------------------------------------------------------
| Keep the logged-in user online only while this page is actively alive.
| The server uses a 45-second freshness window.
|--------------------------------------------------------------------------
*/
let presenceTimer = null;
let presenceBusy = false;

async function sendPresenceHeartbeat() {
    if (presenceBusy || document.visibilityState === 'hidden') {
        return;
    }

    presenceBusy = true;

    try {
        const body = new URLSearchParams();
        body.set('csrf_token', csrfToken);

        const response = await fetch('api/presence/presence.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin',
            cache: 'no-store',
            body: body.toString()
        });

        if (!response.ok) {
            return;
        }

        const data = await response.json().catch(() => null);

        if (data && data.success === false && data.code === 'AUTH_REQUIRED') {
            window.location.href = 'login.php';
        }
    } catch (error) {
        // Presence failure must never interrupt the chat UI.
    } finally {
        presenceBusy = false;
    }
}

sendPresenceHeartbeat();
presenceTimer = window.setInterval(sendPresenceHeartbeat, 20000);

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        sendPresenceHeartbeat();
    }
});

const userModal = document.getElementById('userModal');
const openUserSearch = document.getElementById('openUserSearch');
const emptyNewChat = document.getElementById('emptyNewChat');
const closeUserSearch = document.getElementById('closeUserSearch');
const userSearchInput = document.getElementById('userSearchInput');
const userResults = document.getElementById('userResults');
const toast = document.getElementById('toast');

function showToast(message) {
    if (!toast) return;

    toast.textContent = message;
    toast.classList.add('show');

    clearTimeout(window.__toastTimer);

    window.__toastTimer = setTimeout(() => {
        toast.classList.remove('show');
    }, 2600);
}

function openUserModal() {
    if (!userModal) return;

    userModal.classList.add('open');
    userModal.setAttribute('aria-hidden', 'false');

    setTimeout(() => {
        userSearchInput?.focus();
    }, 80);

    if (userSearchInput) {
        userSearchInput.value = '';
    }

    if (userResults) {
        userResults.innerHTML =
            '<div class="user-empty">Type at least 1 character to search.</div>';
    }
}

function closeUserModal() {
    if (!userModal) return;

    userModal.classList.remove('open');
    userModal.setAttribute('aria-hidden', 'true');
}

openUserSearch?.addEventListener('click', openUserModal);
emptyNewChat?.addEventListener('click', openUserModal);
closeUserSearch?.addEventListener('click', closeUserModal);

userModal?.addEventListener('click', event => {
    if (event.target === userModal) {
        closeUserModal();
    }
});

document.addEventListener('keydown', event => {
    if (event.key === 'Escape') {
        closeUserModal();
        closeRequestsModal();
    }
});

/*
|--------------------------------------------------------------------------
| USER SEARCH
|--------------------------------------------------------------------------
*/
let searchTimer = null;
let searchController = null;

userSearchInput?.addEventListener('input', () => {

    const query = userSearchInput.value.trim();

    clearTimeout(searchTimer);

    if (searchController) {
        searchController.abort();
    }

    if (!query) {
        userResults.innerHTML =
            '<div class="user-empty">Type at least 1 character to search.</div>';
        return;
    }

    searchTimer = setTimeout(() => {
        searchUsers(query);
    }, 250);
});

async function searchUsers(query) {

    if (!userResults) return;

    userResults.innerHTML =
        '<div class="search-loading">Searching users…</div>';

    searchController = new AbortController();

    try {

        const response = await fetch(
            'api/contacts/get_users.php?search=' +
            encodeURIComponent(query) +
            '&limit=20',
            {
                method: 'GET',
                credentials: 'same-origin',
                signal: searchController.signal,
                headers: {
                    'Accept': 'application/json'
                }
            }
        );

        if (!response.ok) {
            throw new Error('User search failed.');
        }

        const data = await response.json();

        /*
         * Supports the expected:
         * { success:true, users:[...] }
         * and also a raw users array.
         */
        const users = Array.isArray(data)
            ? data
            : (
                Array.isArray(data.users)
                    ? data.users
                    : []
            );

        renderUsers(users);

    } catch (error) {

        if (error.name === 'AbortError') {
            return;
        }

        console.error(error);

        userResults.innerHTML =
            '<div class="user-empty">Unable to search users right now.</div>';
    }
}

function isFreshUserOnline(user) {
    if (String(user?.status || '').toLowerCase() !== 'online') {
        return false;
    }

    const lastSeen = Date.parse(String(user?.last_seen || '').replace(' ', 'T'));

    if (Number.isNaN(lastSeen)) {
        return false;
    }

    return (Date.now() - lastSeen) <= 45000;
}

function displayUserStatus(user) {
    const raw = String(user?.status || 'offline').toLowerCase();

    if (raw === 'online') {
        return isFreshUserOnline(user) ? 'online' : 'offline';
    }

    return raw || 'offline';
}

function renderUsers(users) {

    if (!userResults) return;

    userResults.innerHTML = '';

    if (!users.length) {
        userResults.innerHTML =
            '<div class="user-empty">No users found.</div>';
        return;
    }

    users.forEach(user => {

        const id = Number(user.id || 0);

        if (!id || id === <?= $userId ?>) {
            return;
        }

        const row = document.createElement('button');

        row.type = 'button';
        row.className = 'user-row';

        const avatar = document.createElement('div');
        avatar.className = 'avatar';

        if (user.profile_pic) {

            const img = document.createElement('img');
            img.src = user.profile_pic;
            img.alt = '';
            avatar.appendChild(img);

        } else {

            avatar.textContent =
                String(user.username || 'U')
                    .charAt(0)
                    .toUpperCase();
        }

        if (isFreshUserOnline(user)) {

            const dot = document.createElement('span');
            dot.className = 'online-dot';

            avatar.appendChild(dot);
        }

        const main = document.createElement('div');
        main.className = 'user-main';

        const username = document.createElement('div');
        username.className = 'user-username';
        username.textContent = user.username || 'Unknown user';

        const bio = document.createElement('div');
        bio.className = 'user-bio';
        bio.textContent = user.bio || 'Start a conversation';

        main.appendChild(username);
        main.appendChild(bio);

        const status = document.createElement('div');
        status.className = 'user-status';

        const statusDot = document.createElement('span');
        statusDot.className =
            'user-status-dot ' +
            (
                isFreshUserOnline(user)
                    ? 'online'
                    : ''
            );

        status.appendChild(statusDot);
        status.appendChild(
            document.createTextNode(
                displayUserStatus(user)
            )
        );

        const arrow = document.createElement('div');
        arrow.className = 'user-arrow';
        arrow.textContent = '›';

        row.appendChild(avatar);
        row.appendChild(main);
        row.appendChild(status);
        row.appendChild(arrow);

        const relation = String(user.contact_status || 'none').toLowerCase();

        const action = document.createElement('div');
        action.className = 'request-actions';

        const actionButton = document.createElement('button');
        actionButton.type = 'button';
        actionButton.className = 'request-action ' +
            (relation === 'accepted' ? 'accept' : 'decline');

        if (relation === 'accepted') {
            actionButton.textContent = 'Chat';
        } else if (relation === 'pending') {
            actionButton.textContent = 'Pending';
            actionButton.disabled = true;
        } else if (relation === 'blocked') {
            actionButton.textContent = 'Blocked';
            actionButton.disabled = true;
        } else {
            actionButton.textContent = 'Send request';
            actionButton.className = 'request-action accept';
        }

        actionButton.addEventListener('click', event => {
            event.preventDefault();
            event.stopPropagation();

            if (relation === 'accepted') {
                startConversation(id);
            } else if (relation === 'pending' || relation === 'blocked') {
                return;
            } else {
                sendContactRequest(id, actionButton);
            }
        });

        action.appendChild(actionButton);
        row.appendChild(action);

        row.addEventListener('click', () => {
            if (relation === 'accepted') {
                startConversation(id);
            } else if (relation !== 'pending' && relation !== 'blocked') {
                sendContactRequest(id, actionButton);
            }
        });

        userResults.appendChild(row);
    });

    if (!userResults.children.length) {
        userResults.innerHTML =
            '<div class="user-empty">No users found.</div>';
    }
}

/*
|--------------------------------------------------------------------------
| CONTACT REQUESTS
|--------------------------------------------------------------------------
*/
async function sendContactRequest(targetUserId, button) {

    if (button) {
        button.disabled = true;
        button.textContent = 'Sending…';
    }

    try {
        const body = new URLSearchParams();
        body.set('action', 'send_request');
        body.set('user_id', String(targetUserId));
        body.set('csrf_token', csrfToken);

        const response = await fetch('chat.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json'
            },
            body
        });

        const data = await response.json();

        if (!response.ok || data.success === false) {
            throw new Error(data.message || 'Could not send request.');
        }

        if (button) {
            button.textContent = data.status === 'accepted' ? 'Chat' : 'Pending';
            button.className = 'request-action decline';
        }

        showToast(data.message || 'Request sent.');
        loadRequestCount();

    } catch (error) {
        console.error(error);

        if (button) {
            button.disabled = false;
            button.textContent = 'Send request';
        }

        showToast(error.message || 'Could not send request.');
    }
}

const requestsModal = document.getElementById('requestsModal');
const openRequests = document.getElementById('openRequests');
const closeRequests = document.getElementById('closeRequests');
const requestResults = document.getElementById('requestResults');
const requestBadge = document.getElementById('requestBadge');

function openRequestsModal() {
    if (!requestsModal) return;
    requestsModal.classList.add('open');
    requestsModal.setAttribute('aria-hidden', 'false');
    loadRequests();
}

function closeRequestsModal() {
    if (!requestsModal) return;
    requestsModal.classList.remove('open');
    requestsModal.setAttribute('aria-hidden', 'true');
}

openRequests?.addEventListener('click', openRequestsModal);
closeRequests?.addEventListener('click', closeRequestsModal);

requestsModal?.addEventListener('click', event => {
    if (event.target === requestsModal) closeRequestsModal();
});

async function loadRequests() {

    if (!requestResults) return;

    requestResults.innerHTML =
        '<div class="search-loading">Loading requests…</div>';

    try {
        const body = new URLSearchParams();
        body.set('action', 'get_requests');
        body.set('csrf_token', csrfToken);

        const response = await fetch('chat.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json'
            },
            body
        });

        const data = await response.json();

        if (!response.ok || data.success === false) {
            throw new Error(data.message || 'Could not load requests.');
        }

        renderRequests(Array.isArray(data.requests) ? data.requests : []);

    } catch (error) {
        console.error(error);
        requestResults.innerHTML =
            '<div class="user-empty">Unable to load requests.</div>';
    }
}

function renderRequests(requests) {

    if (!requestResults) return;

    requestResults.innerHTML = '';

    if (!requests.length) {
        requestResults.innerHTML =
            '<div class="user-empty">No pending requests. You are all caught up</div>';
        return;
    }

    requests.forEach(request => {

        const row = document.createElement('div');
        row.className = 'user-row';

        const avatar = document.createElement('div');
        avatar.className = 'avatar';

        if (request.profile_pic) {
            const img = document.createElement('img');
            img.src = request.profile_pic;
            img.alt = '';
            avatar.appendChild(img);
        } else {
            avatar.textContent =
                String(request.username || 'U').charAt(0).toUpperCase();
        }

        const main = document.createElement('div');
        main.className = 'user-main';

        const username = document.createElement('div');
        username.className = 'user-username';
        username.textContent = request.username || 'Unknown user';

        const bio = document.createElement('div');
        bio.className = 'user-bio';
        bio.textContent = request.bio || 'Wants to connect with you';

        main.appendChild(username);
        main.appendChild(bio);

        const actions = document.createElement('div');
        actions.className = 'request-actions';

        const accept = document.createElement('button');
        accept.type = 'button';
        accept.className = 'request-action accept';
        accept.textContent = 'Accept';

        const decline = document.createElement('button');
        decline.type = 'button';
        decline.className = 'request-action decline';
        decline.textContent = 'Decline';

        accept.addEventListener('click', () =>
            respondRequest(Number(request.request_id), 'accept', accept, decline)
        );

        decline.addEventListener('click', () =>
            respondRequest(Number(request.request_id), 'decline', accept, decline)
        );

        actions.appendChild(accept);
        actions.appendChild(decline);

        row.appendChild(avatar);
        row.appendChild(main);
        row.appendChild(actions);

        requestResults.appendChild(row);
    });
}

async function respondRequest(requestId, decision, acceptButton, declineButton) {

    acceptButton.disabled = true;
    declineButton.disabled = true;

    try {
        const body = new URLSearchParams();
        body.set('action', 'respond_request');
        body.set('request_id', String(requestId));
        body.set('decision', decision);
        body.set('csrf_token', csrfToken);

        const response = await fetch('chat.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json'
            },
            body
        });

        const data = await response.json();

        if (!response.ok || data.success === false) {
            throw new Error(data.message || 'Could not process request.');
        }

        showToast(data.message || 'Request updated.');
        await loadRequests();
        await loadRequestCount();

        if (decision === 'accept' && Number(data.conversation_id || 0) > 0) {
            window.location.href =
                'chat.php?conversation_id=' +
                encodeURIComponent(Number(data.conversation_id));
        }

    } catch (error) {
        console.error(error);
        acceptButton.disabled = false;
        declineButton.disabled = false;
        showToast(error.message || 'Could not process request.');
    }
}

async function loadRequestCount() {

    if (!requestBadge) return;

    try {
        const body = new URLSearchParams();
        body.set('action', 'get_requests');
        body.set('csrf_token', csrfToken);

        const response = await fetch('chat.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json'
            },
            body
        });

        const data = await response.json();

        if (!response.ok || data.success === false) return;

        const count = Number(data.count || 0);

        requestBadge.textContent = count > 99 ? '99+' : String(count);
        requestBadge.classList.toggle('show', count > 0);

    } catch (error) {
        console.debug('request count failed', error);
    }
}

loadRequestCount();

/*
|--------------------------------------------------------------------------
| START / OPEN PRIVATE CHAT
|--------------------------------------------------------------------------
*/
async function startConversation(targetUserId) {

    const rows = userResults?.querySelectorAll('.user-row');

    rows?.forEach(row => {
        row.disabled = true;
        row.style.opacity = '.65';
    });

    try {

        const body = new URLSearchParams();

        body.set('action', 'start_conversation');
        body.set('user_id', String(targetUserId));
        body.set('csrf_token', csrfToken);

        const response = await fetch(
            'chat.php',
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type':
                        'application/x-www-form-urlencoded',
                    'Accept': 'application/json'
                },
                body
            }
        );

        const data = await response.json();

        if (!response.ok || data.success === false) {
            throw new Error(
                data.message || 'Could not open chat.'
            );
        }

        const id = Number(data.conversation_id || 0);

        if (!id) {
            throw new Error('Conversation ID was not returned.');
        }

        closeUserModal();

        window.location.href =
            'chat.php?conversation_id=' +
            encodeURIComponent(id);

    } catch (error) {

        console.error(error);

        showToast(
            error.message || 'Could not start conversation.'
        );

        rows?.forEach(row => {
            row.disabled = false;
            row.style.opacity = '';
        });
    }
}

/*
|--------------------------------------------------------------------------
| THEME
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| CONVERSATION SEARCH
|--------------------------------------------------------------------------
*/
const conversationSearch =
    document.getElementById('conversationSearch');

const conversationItems =
    document.querySelectorAll('.conversation');

conversationSearch?.addEventListener('input', () => {

    const query =
        conversationSearch.value.trim().toLowerCase();

    conversationItems.forEach(item => {

        const name = item.dataset.name || '';

        item.style.display =
            name.includes(query)
                ? 'flex'
                : 'none';
    });
});

/*
|--------------------------------------------------------------------------
| LOGOUT
|--------------------------------------------------------------------------
*/
document.getElementById('logoutBtn')?.addEventListener('click', () => {

    if (confirm('Are you sure you want to logout?')) {
        window.location.href = 'logout.php';
    }
});

/*
|--------------------------------------------------------------------------
| MOBILE
|--------------------------------------------------------------------------
*/
const hasConversation =
    <?= $currentConversation ? 'true' : 'false' ?>;

if (hasConversation && window.innerWidth <= 700) {
    document.body.classList.add('mobile-chat-open');
}

document.getElementById('backBtn')?.addEventListener('click', () => {
    window.location.href = 'chat.php';
});

/*
|--------------------------------------------------------------------------
| MESSAGE AREA
|--------------------------------------------------------------------------
*/
const initialMessages =
    <?= json_encode(
        $initialMessages,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_HEX_TAG |
        JSON_HEX_AMP |
        JSON_HEX_APOS |
        JSON_HEX_QUOT
    ) ?>;

const messages = document.getElementById('messages');

const conversationId =
    messages?.dataset.conversationId || null;

const currentUserId =
    messages?.dataset.userId || null;

const messageInput =
    document.getElementById('messageInput');

function escapeHtml(value) {

    return String(value)
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}

function formatTime(value) {

    if (!value) return '';

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return date.toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit'
    });
}

async function markConversationRead() {

    if (!conversationId) return;

    try {
        const body = new URLSearchParams();
        body.set('conversation_id', String(conversationId));

        await fetch('api/messages/mark_read.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'Accept': 'application/json'
            },
            body
        });
    } catch (error) {
        console.debug('mark_read failed', error);
    }
}

function appendMessage(msg) {

    if (!messages || !msg) return;

    const senderId = Number(
        msg.sender_id ??
        msg.user_id ??
        msg.sender?.id ??
        0
    );

    const wrapper = document.createElement('div');
    wrapper.className =
        'message ' +
        (
            senderId === Number(currentUserId)
                ? 'outgoing'
                : 'incoming'
        );

    const bubble = document.createElement('div');
    bubble.className = 'message-bubble';

    bubble.textContent =
        Number(msg.is_deleted || 0) === 1
            ? 'This message was deleted.'
            : (
                msg.message ??
                msg.text ??
                ''
            );

    const meta = document.createElement('div');
    meta.className = 'message-meta';

    let time = '';

    if (msg.created_at) {
        const date = new Date(msg.created_at);

        if (!Number.isNaN(date.getTime())) {
            time = date.toLocaleTimeString([], {
                hour: '2-digit',
                minute: '2-digit'
            });
        }
    }

    meta.innerHTML =
        `<span>${escapeHtml(time)}</span>` +
        (
            senderId === Number(currentUserId)
                ? '<span class="read-status">✓</span>'
                : ''
        );

    wrapper.appendChild(bubble);
    wrapper.appendChild(meta);

    messages.appendChild(wrapper);
    messages.scrollTop = messages.scrollHeight;
}

function extractMessageList(data) {

    if (Array.isArray(data)) {
        return data;
    }

    if (!data || typeof data !== 'object') {
        return [];
    }

    const candidates = [
        data.messages,
        data.data?.messages,
        data.result?.messages,
        data.data?.result?.messages,
        data.payload?.messages
    ];

    for (const candidate of candidates) {
        if (Array.isArray(candidate)) {
            return candidate;
        }
    }

    return [];
}

function attachmentUrl(attachment) {

    if (!attachment) return '';

    if (attachment.url) {
        return String(attachment.url);
    }

    const id =
        Number(
            attachment.id ||
            attachment.attachment_id ||
            0
        );

    return id > 0
        ? 'api/attachments/download_attachment.php?id=' +
          encodeURIComponent(id)
        : '';
}

function renderAttachment(attachment) {

    const url = attachmentUrl(attachment);

    if (!url) return null;

    const mime =
        String(attachment.mime_type || '')
            .toLowerCase();

    const name =
        String(
            attachment.original_name ||
            attachment.stored_name ||
            'Attachment'
        );

    const size =
        Number(attachment.file_size || 0);

    const wrap =
        document.createElement('div');

    wrap.className = 'message-attachment';

    if (mime.startsWith('image/')) {

        const img =
            document.createElement('img');

        img.src = url;
        img.alt = name;
        img.loading = 'lazy';
        img.className = 'chat-image-preview';
        img.dataset.viewerUrl = url;
        img.dataset.viewerName = name;

        img.addEventListener('click', event => {
            event.preventDefault();
            event.stopPropagation();
            openMediaViewer(
                url,
                name,
                'image'
            );
        });

        wrap.appendChild(img);

    } else {

        const link =
            document.createElement('a');

        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener';
        link.className = 'file-attachment-card';

        const icon =
            document.createElement('span');

        icon.className = 'file-attachment-icon';

        if (mime === 'application/pdf') {
            icon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
        } else if (mime.startsWith('video/')) {
            icon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
        } else if (mime.startsWith('audio/')) {
            icon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
        } else {
            icon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
        }

        const info =
            document.createElement('span');

        info.className = 'file-attachment-info';

        const title =
            document.createElement('strong');

        title.textContent = name;

        const meta =
            document.createElement('small');

        meta.textContent =
            formatFileSize(size);

        info.appendChild(title);
        info.appendChild(meta);

        link.appendChild(icon);
        link.appendChild(info);

        wrap.appendChild(link);
    }

    return wrap;
}


/* =========================================================
   iOS-STYLE MEDIA VIEWER
========================================================= */

const mediaViewer =
    document.getElementById('mediaViewer');

const mediaViewerBackdrop =
    document.getElementById('mediaViewerBackdrop');

const mediaViewerClose =
    document.getElementById('mediaViewerClose');

const mediaViewerDownload =
    document.getElementById('mediaViewerDownload');

const mediaViewerImage =
    document.getElementById('mediaViewerImage');

const mediaViewerVideo =
    document.getElementById('mediaViewerVideo');

const mediaViewerTitle =
    document.getElementById('mediaViewerTitle');

const mediaViewerCaption =
    document.getElementById('mediaViewerCaption');

const mediaViewerLoader =
    document.getElementById('mediaViewerLoader');

let viewerUrl = '';
let viewerName = '';

let viewerScale = 1;
let viewerX = 0;
let viewerY = 0;

let viewerDragging = false;
let viewerStartX = 0;
let viewerStartY = 0;
let viewerBaseX = 0;
let viewerBaseY = 0;

let viewerTouchDistance = 0;
let viewerTouchScale = 1;

function resetViewerTransform() {

    viewerScale = 1;
    viewerX = 0;
    viewerY = 0;

    if (mediaViewerImage) {
        mediaViewerImage.style.transform =
            'translate3d(0,0,0) scale(1)';

        mediaViewerImage.classList.remove(
            'zoomed',
            'dragging'
        );
    }
}

function applyViewerTransform() {

    if (!mediaViewerImage) return;

    mediaViewerImage.style.transform =
        'translate3d(' +
        viewerX +
        'px,' +
        viewerY +
        'px,0) scale(' +
        viewerScale +
        ')';

    mediaViewerImage.classList.toggle(
        'zoomed',
        viewerScale > 1.01
    );
}

function openMediaViewer(
    url,
    name = 'Preview',
    type = 'image',
    caption = ''
) {

    if (!mediaViewer || !url) return;

    viewerUrl = url;
    viewerName = name;

    mediaViewer.classList.remove('closing');
    mediaViewer.classList.add('open');
    mediaViewer.setAttribute(
        'aria-hidden',
        'false'
    );

    mediaViewerTitle.textContent =
        name || 'Preview';

    mediaViewerCaption.textContent =
        caption || '';

    resetViewerTransform();

    mediaViewerImage.hidden = true;
    mediaViewerVideo.hidden = true;

    if (type === 'video') {

        mediaViewerVideo.src = url;
        mediaViewerVideo.hidden = false;
        mediaViewerVideo.currentTime = 0;

        mediaViewerVideo.load();

    } else {

        mediaViewer.classList.add('loading');

        mediaViewerImage.onload = () => {
            mediaViewer.classList.remove(
                'loading'
            );
            mediaViewerImage.hidden = false;
        };

        mediaViewerImage.onerror = () => {
            mediaViewer.classList.remove(
                'loading'
            );
            closeMediaViewer();
            showToast(
                'Unable to preview this image.'
            );
        };

        mediaViewerImage.src = url;
    }

    document.body.style.overflow = 'hidden';
}

function closeMediaViewer() {

    if (!mediaViewer ||
        !mediaViewer.classList.contains('open')) {
        return;
    }

    mediaViewer.classList.remove('open');
    mediaViewer.classList.add('closing');

    setTimeout(() => {

        mediaViewer.classList.remove(
            'closing'
        );

        mediaViewer.setAttribute(
            'aria-hidden',
            'true'
        );

        mediaViewerImage.src = '';
        mediaViewerVideo.pause();
        mediaViewerVideo.removeAttribute(
            'src'
        );
        mediaViewerVideo.load();

        resetViewerTransform();

        document.body.style.overflow = '';

    }, 180);
}

mediaViewerClose?.addEventListener(
    'click',
    closeMediaViewer
);

mediaViewerBackdrop?.addEventListener(
    'click',
    closeMediaViewer
);

mediaViewerDownload?.addEventListener(
    'click',
    async event => {

        event.preventDefault();
        event.stopPropagation();

        if (!viewerUrl) return;

        const button = mediaViewerDownload;
        const oldHtml = button.innerHTML;

        try {
            button.disabled = true;
            button.innerHTML = '<span aria-hidden="true">…</span>';

            const response = await fetch(viewerUrl, {
                credentials: 'same-origin'
            });

            if (!response.ok) {
                throw new Error('Download failed');
            }

            const blob = await response.blob();
            const blobUrl = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = blobUrl;
            link.download = viewerName || 'download';
            document.body.appendChild(link);
            link.click();
            link.remove();

            setTimeout(() => URL.revokeObjectURL(blobUrl), 1000);
        } catch (error) {
            console.error('Media download failed:', error);

            // Fallback: open the protected attachment URL directly.
            window.open(
                viewerUrl,
                '_blank',
                'noopener,noreferrer'
            );
        } finally {
            button.disabled = false;
            button.innerHTML = oldHtml;
        }
    }
);

document.addEventListener(
    'keydown',
    event => {

        if (
            event.key === 'Escape' &&
            mediaViewer?.classList.contains('open')
        ) {
            closeMediaViewer();
        }
    }
);

/*
 * Desktop:
 * Single click = open.
 * Double click = toggle zoom.
 * Wheel = zoom.
 */
mediaViewerImage?.addEventListener(
    'dblclick',
    event => {

        event.preventDefault();

        if (viewerScale > 1) {

            viewerScale = 1;
            viewerX = 0;
            viewerY = 0;

        } else {

            viewerScale = 2;
        }

        applyViewerTransform();
    }
);

mediaViewerImage?.addEventListener(
    'wheel',
    event => {

        event.preventDefault();

        const direction =
            event.deltaY < 0
                ? 0.15
                : -0.15;

        viewerScale =
            Math.min(
                4,
                Math.max(
                    1,
                    viewerScale + direction
                )
            );

        if (viewerScale === 1) {
            viewerX = 0;
            viewerY = 0;
        }

        applyViewerTransform();
    },
    { passive: false }
);

/*
 * Pointer drag after zooming.
 */
mediaViewerImage?.addEventListener(
    'pointerdown',
    event => {

        if (viewerScale <= 1) return;

        viewerDragging = true;

        viewerStartX = event.clientX;
        viewerStartY = event.clientY;

        viewerBaseX = viewerX;
        viewerBaseY = viewerY;

        mediaViewerImage.classList.add(
            'dragging'
        );

        try {
            mediaViewerImage.setPointerCapture(
                event.pointerId
            );
        } catch (_) {}
    }
);

mediaViewerImage?.addEventListener(
    'pointermove',
    event => {

        if (!viewerDragging) return;

        viewerX =
            viewerBaseX +
            (event.clientX - viewerStartX);

        viewerY =
            viewerBaseY +
            (event.clientY - viewerStartY);

        applyViewerTransform();
    }
);

mediaViewerImage?.addEventListener(
    'pointerup',
    event => {

        viewerDragging = false;

        mediaViewerImage.classList.remove(
            'dragging'
        );

        try {
            mediaViewerImage.releasePointerCapture(
                event.pointerId
            );
        } catch (_) {}
    }
);

function distanceBetweenTouches(
    touchA,
    touchB
) {
    const dx =
        touchA.clientX -
        touchB.clientX;

    const dy =
        touchA.clientY -
        touchB.clientY;

    return Math.sqrt(
        dx * dx +
        dy * dy
    );
}

/*
 * Mobile pinch-to-zoom.
 */
mediaViewerImage?.addEventListener(
    'touchstart',
    event => {

        if (event.touches.length !== 2) {
            return;
        }

        event.preventDefault();

        viewerTouchDistance =
            distanceBetweenTouches(
                event.touches[0],
                event.touches[1]
            );

        viewerTouchScale =
            viewerScale;
    },
    { passive: false }
);

mediaViewerImage?.addEventListener(
    'touchmove',
    event => {

        if (event.touches.length !== 2) {
            return;
        }

        event.preventDefault();

        const distance =
            distanceBetweenTouches(
                event.touches[0],
                event.touches[1]
            );

        if (!viewerTouchDistance) return;

        viewerScale =
            Math.min(
                4,
                Math.max(
                    1,
                    viewerTouchScale *
                    (distance /
                        viewerTouchDistance)
                )
            );

        if (viewerScale === 1) {
            viewerX = 0;
            viewerY = 0;
        }

        applyViewerTransform();
    },
    { passive: false }
);

mediaViewerImage?.addEventListener(
    'touchend',
    () => {

        viewerTouchDistance = 0;

        if (viewerScale < 1.05) {
            viewerScale = 1;
            viewerX = 0;
            viewerY = 0;
            applyViewerTransform();
        }
    }
);


function renderMessages(data) {

    if (!messages) return;

    const messageList =
        extractMessageList(data);

    messages.innerHTML = '';

    if (!messageList.length) {

        const empty =
            document.createElement('div');

        empty.className = 'loading';
        empty.textContent =
            'No messages yet. Say hello 👋';

        messages.appendChild(empty);
        return;
    }

    messageList.forEach(msg => {

        const senderId =
            Number(
                msg.sender_id ??
                msg.user_id ??
                msg.sender?.id ??
                0
            );

        const outgoing =
            senderId === Number(currentUserId);

        const wrapper =
            document.createElement('div');

        wrapper.className =
            'message ' +
            (outgoing
                ? 'outgoing'
                : 'incoming');

        const bubble =
            document.createElement('div');

        bubble.className =
            'message-bubble';

        if (Number(msg.is_deleted) === 1) {

            bubble.textContent =
                'This message was deleted.';

        } else {

            const attachments =
                Array.isArray(msg.attachments)
                    ? msg.attachments
                    : [];

            attachments.forEach(attachment => {

                const attachmentNode =
                    renderAttachment(attachment);

                if (attachmentNode) {
                    bubble.appendChild(
                        attachmentNode
                    );
                }
            });

            const text =
                msg.message ??
                msg.text ??
                '';

            if (String(text).trim()) {

                const caption =
                    document.createElement('div');

                caption.className =
                    attachments.length
                        ? 'attachment-caption'
                        : '';

                caption.textContent = text;

                bubble.appendChild(caption);
            }
        }

        const meta =
            document.createElement('div');

        meta.className =
            'message-meta';

        meta.innerHTML =
            '<span>' +
            escapeHtml(
                formatTime(msg.created_at)
            ) +
            '</span>';

        if (outgoing) {

            const status =
                document.createElement('span');

            status.className =
                'read-status';

            status.textContent = '✓✓';

            meta.appendChild(status);
        }

        wrapper.appendChild(bubble);

        if (outgoing && Number(msg.is_deleted || 0) !== 1 && Number(msg.id || 0) > 0) {

            const actions = document.createElement('div');
            actions.className = 'message-actions';

            const actionButton = document.createElement('button');
            actionButton.type = 'button';
            actionButton.className = 'message-action-trigger';
            actionButton.setAttribute('aria-label', 'Message options');
            actionButton.textContent = '•••';

            const menu = document.createElement('div');
            menu.className = 'message-action-menu';

            const deleteButton = document.createElement('button');
            deleteButton.type = 'button';
            deleteButton.className = 'message-action-delete';
            deleteButton.textContent = 'Delete for everyone';

            deleteButton.addEventListener('click', event => {
                event.stopPropagation();
                menu.classList.remove('open');
                openDeleteMessageModal(Number(msg.id));
            });

            actionButton.addEventListener('click', event => {
                event.stopPropagation();
                document.querySelectorAll('.message-action-menu.open').forEach(item => {
                    if (item !== menu) item.classList.remove('open');
                });
                menu.classList.toggle('open');
            });

            menu.appendChild(deleteButton);
            actions.appendChild(actionButton);
            actions.appendChild(menu);
            wrapper.appendChild(actions);
        }

        wrapper.appendChild(meta);

        messages.appendChild(wrapper);
    });

    messages.scrollTop =
        messages.scrollHeight;
}
async function loadMessages() {

    if (!conversationId || !messages) return;

    try {

        const response = await fetch(
            'api/messages/get_messages.php?conversation_id=' +
            encodeURIComponent(conversationId) +
            '&_=' + Date.now(),
            {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json'
                }
            }
        );

        const rawText = await response.text();

        let data;

        try {
            data = JSON.parse(rawText);
        } catch (parseError) {

            console.error(
                'get_messages.php returned non-JSON:',
                rawText.substring(0, 500)
            );

            throw new Error(
                'get_messages.php did not return JSON.'
            );
        }

        if (!response.ok || data.success === false) {
            throw new Error(
                data.message ||
                'Failed to load messages.'
            );
        }

        const remoteMessages = extractMessageList(data);

        /*
         * If the endpoint returns messages, use them.
         * If it returns an empty/unknown payload, retain the history
         * already loaded directly from MySQL.
         */
        if (remoteMessages.length > 0) {
            renderMessages(remoteMessages);
        } else if (initialMessages.length > 0) {
            renderMessages(initialMessages);
        } else {
            renderMessages([]);
        }

        markConversationRead();

    } catch (error) {

        console.error('Message history error:', error);

        /*
         * The server-side history is our fallback, so the user still
         * sees existing messages even if the AJAX endpoint is broken.
         */
        if (initialMessages.length > 0) {
            renderMessages(initialMessages);
        } else {

            const loading =
                document.getElementById('messageLoading');

            if (loading) {
                loading.textContent =
                    'Unable to load messages.';
            }
        }
    }
}
/*
|--------------------------------------------------------------------------
| AUTO RESIZE + ENTER TO SEND
|--------------------------------------------------------------------------
*/
messageInput?.addEventListener('input', () => {

    messageInput.style.height = 'auto';

    messageInput.style.height =
        Math.min(messageInput.scrollHeight, 120) +
        'px';
});

messageInput?.addEventListener('keydown', event => {

    if (event.key === 'Enter' && !event.shiftKey) {

        event.preventDefault();

        document
            .getElementById('messageForm')
            ?.requestSubmit();
    }
});

/*
|--------------------------------------------------------------------------
| EMOJI
|--------------------------------------------------------------------------
*/
document.getElementById('emojiBtn')?.addEventListener('click', () => {

    const emojis = [
        '😊','😂','❤️','🔥','👍','😍','😭','😎','🥹','🎉'
    ];

    if (!messageInput) return;

    messageInput.value +=
        emojis[Math.floor(Math.random() * emojis.length)];

    messageInput.focus();
});

/*
|--------------------------------------------------------------------------
| ATTACHMENT UI
|--------------------------------------------------------------------------
*/
const attachmentBtn =
    document.getElementById('attachmentBtn');

const fileInput =
    document.getElementById('fileInput');

attachmentBtn?.addEventListener('click', () => {
    fileInput?.click();
});

const attachmentPreview =
    document.getElementById('attachmentPreview');

const attachmentPreviewIcon =
    document.getElementById('attachmentPreviewIcon');

const attachmentPreviewName =
    document.getElementById('attachmentPreviewName');

const attachmentPreviewSize =
    document.getElementById('attachmentPreviewSize');

const attachmentRemove =
    document.getElementById('attachmentRemove');

let attachmentObjectUrl = null;

function formatFileSize(bytes) {
    if (!Number.isFinite(bytes) || bytes < 0) return '';
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    if (bytes < 1024 * 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    return (bytes / (1024 * 1024 * 1024)).toFixed(1) + ' GB';
}

function clearAttachmentPreview() {
    if (attachmentObjectUrl) {
        URL.revokeObjectURL(attachmentObjectUrl);
        attachmentObjectUrl = null;
    }
    if (fileInput) fileInput.value = '';
    if (attachmentPreviewIcon) attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
    if (attachmentPreviewName) attachmentPreviewName.textContent = '';
    if (attachmentPreviewSize) attachmentPreviewSize.textContent = '';
    if (attachmentPreview) attachmentPreview.hidden = true;
}

function showAttachmentPreview(file) {
    if (!file || !attachmentPreview) return;

    if (attachmentObjectUrl) {
        URL.revokeObjectURL(attachmentObjectUrl);
        attachmentObjectUrl = null;
    }

    attachmentPreview.hidden = false;
    attachmentPreviewName.textContent = file.name || 'Attachment';
    attachmentPreviewSize.textContent =
        formatFileSize(file.size) +
        (file.type ? ' • ' + file.type : '');

    attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';

    if (file.type && file.type.startsWith('image/')) {
        attachmentObjectUrl = URL.createObjectURL(file);

        const img = document.createElement('img');
        img.src = attachmentObjectUrl;
        img.alt = '';

        attachmentPreviewIcon.innerHTML = '';
        attachmentPreviewIcon.appendChild(img);
    } else if (file.type === 'application/pdf') {
        attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
    } else if (file.type.startsWith('video/')) {
        attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
    } else if (file.type.startsWith('audio/')) {
        attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
    } else if (/\.(zip|rar|7z)$/i.test(file.name)) {
        attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
    } else if (/\.(doc|docx)$/i.test(file.name)) {
        attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
    } else if (/\.(xls|xlsx|csv)$/i.test(file.name)) {
        attachmentPreviewIcon.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 3h10l4 4v14H5zM14 3v5h5M8 12h8M8 16h6"/></svg>';
    }

    showToast('Attachment selected');
}

fileInput?.addEventListener('change', () => {
    const file = fileInput.files?.[0];

    if (!file) {
        clearAttachmentPreview();
        return;
    }

    showAttachmentPreview(file);
});

attachmentRemove?.addEventListener('click', clearAttachmentPreview);

/*
|--------------------------------------------------------------------------
| SEND MESSAGE
|--------------------------------------------------------------------------
*/
const messageForm =
    document.getElementById('messageForm');

messageForm?.addEventListener('submit', async event => {

    event.preventDefault();

    const text =
        messageInput?.value.trim() || '';

    const selectedFile =
        fileInput?.files?.[0] || null;

    if ((!text && !selectedFile) || !conversationId) {
        return;
    }

    const sendButton =
        messageForm.querySelector('.send-btn');

    sendButton.disabled = true;

    try {

        let response;

        if (selectedFile) {

            /*
             * Attachment + optional caption.
             * FormData is required because the browser must send
             * the actual file bytes.
             */
            const formData = new FormData();

            formData.append(
                'conversation_id',
                String(conversationId)
            );

            formData.append(
                'message',
                text
            );

            formData.append(
                'attachment',
                selectedFile
            );

            response = await fetch(
                'api/attachments/send_attachment.php',
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json'
                    },
                    body: formData
                }
            );

        } else {

            /*
             * Keep the existing lightweight endpoint for normal
             * text messages.
             */
            const body =
                new URLSearchParams();

            body.set(
                'conversation_id',
                conversationId
            );

            body.set(
                'message',
                text
            );

            response = await fetch(
                'api/messages/send_message.php',
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type':
                            'application/x-www-form-urlencoded',
                        'Accept': 'application/json'
                    },
                    body
                }
            );
        }

        const rawText =
            await response.text();

        let result;

        try {
            result = JSON.parse(rawText);
        } catch (parseError) {
            console.error(
                'Send endpoint returned non-JSON:',
                rawText.substring(0, 500)
            );

            throw new Error(
                'Server returned an invalid response.'
            );
        }

        if (
            !response.ok ||
            result.success === false
        ) {
            throw new Error(
                result.message ||
                result.error ||
                'Unable to send message.'
            );
        }

        messageInput.value = '';
        messageInput.style.height = 'auto';

        clearAttachmentPreview();

        await loadMessages();

    } catch (error) {

        console.error(error);

        showToast(
            error.message ||
            'Unable to send message.'
        );

    } finally {

        sendButton.disabled = false;
        messageInput.focus();
    }
});

/*
|--------------------------------------------------------------------------
| DELETE MESSAGE FOR EVERYONE
|--------------------------------------------------------------------------
*/
const deleteMessageModal = document.getElementById('deleteMessageModal');
const deleteMessageCancel = document.getElementById('deleteMessageCancel');
const deleteMessageConfirm = document.getElementById('deleteMessageConfirm');
let pendingDeleteMessageId = 0;

function openDeleteMessageModal(messageId) {
    if (!deleteMessageModal || !messageId) return;
    pendingDeleteMessageId = messageId;
    deleteMessageModal.classList.add('open');
    deleteMessageModal.setAttribute('aria-hidden', 'false');
}

function closeDeleteMessageModal() {
    if (!deleteMessageModal) return;
    deleteMessageModal.classList.remove('open');
    deleteMessageModal.setAttribute('aria-hidden', 'true');
    pendingDeleteMessageId = 0;
}

deleteMessageCancel?.addEventListener('click', closeDeleteMessageModal);
deleteMessageModal?.addEventListener('click', event => {
    if (event.target === deleteMessageModal || event.target.hasAttribute('data-delete-close')) {
        closeDeleteMessageModal();
    }
});

document.addEventListener('click', () => {
    document.querySelectorAll('.message-action-menu.open').forEach(menu => menu.classList.remove('open'));
});

deleteMessageConfirm?.addEventListener('click', async () => {
    if (!pendingDeleteMessageId) return;

    const messageId = pendingDeleteMessageId;
    deleteMessageConfirm.disabled = true;
    deleteMessageConfirm.textContent = 'Deleting…';

    try {
        const response = await fetch('api/messages/delete_message.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ message_id: messageId })
        });

        const data = await response.json();

        if (!response.ok || data.success === false) {
            throw new Error(data.message || 'Could not delete message.');
        }

        closeDeleteMessageModal();
        showToast('Message deleted for everyone.');
        await loadMessages();

    } catch (error) {
        console.error('Delete message failed:', error);
        showToast(error.message || 'Could not delete message.');
    } finally {
        deleteMessageConfirm.disabled = false;
        deleteMessageConfirm.textContent = 'Delete for everyone';
    }
});

/*
|--------------------------------------------------------------------------
| MESSAGE SEARCH
|--------------------------------------------------------------------------
*/
document.getElementById('searchMessagesBtn')?.addEventListener('click', () => {

    if (!messages) return;

    const query =
        prompt('Search messages in this conversation:');

    if (!query?.trim()) return;

    const wanted =
        query.trim().toLowerCase();

    const bubbles =
        messages.querySelectorAll('.message-bubble');

    let found = false;

    bubbles.forEach(bubble => {

        const matches =
            bubble.textContent
                .toLowerCase()
                .includes(wanted);

        bubble.style.outline =
            matches
                ? '2px solid rgba(255,79,154,.55)'
                : '';

        if (matches && !found) {
            bubble.scrollIntoView({
                behavior: 'smooth',
                block: 'center'
            });
            found = true;
        }
    });

    if (!found) {
        showToast('No matching messages found.');
    }
});

/*
|--------------------------------------------------------------------------
| MORE CHAT
|--------------------------------------------------------------------------
*/
document.getElementById('moreChatBtn')?.addEventListener('click', () => {
    showToast('More conversation tools are coming next.');
});

/*
|--------------------------------------------------------------------------
| INITIAL LOAD
|--------------------------------------------------------------------------
*/
if (conversationId) {

    loadMessages();

    /*
     * Keep compatibility with the current project.
     * WebSocket integration can replace this polling later.
     */
    setInterval(loadMessages, 3000);
}
</script>



<!-- MESSAGE DELETE CONFIRMATION -->
<div class="delete-modal" id="deleteMessageModal" aria-hidden="true">
    <div class="delete-modal-backdrop" data-delete-close></div>
    <div class="delete-modal-card" role="dialog" aria-modal="true" aria-labelledby="deleteMessageTitle">
        <div class="delete-modal-icon"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" role="img" aria-label="Delete message"><path d="M9 5h12v14H9l-7-7Zm4 4 5 6m0-6-5 6"/></svg></div>
        <h2 id="deleteMessageTitle">Delete message?</h2>
        <p>This message will be removed for everyone in this conversation.</p>
        <div class="delete-modal-actions">
            <button type="button" class="delete-cancel" id="deleteMessageCancel">Cancel</button>
            <button type="button" class="delete-confirm" id="deleteMessageConfirm">Delete for everyone</button>
        </div>
    </div>
</div>

<!-- =========================================================
     iOS-STYLE MEDIA VIEWER
========================================================== -->
<div class="media-viewer" id="mediaViewer" aria-hidden="true">
    <div class="media-viewer-backdrop" id="mediaViewerBackdrop"></div>

    <div class="media-viewer-topbar">
        <button type="button"
                class="media-viewer-close"
                id="mediaViewerClose"
                aria-label="Close preview">×</button>

        <div class="media-viewer-title" id="mediaViewerTitle">
            Preview
        </div>

        <button type="button"
                class="media-viewer-download"
                id="mediaViewerDownload"
                aria-label="Download media"
                title="Download">
            <span aria-hidden="true">⇩</span>
        </button>
    </div>

    <div class="media-viewer-stage" id="mediaViewerStage">
        <img id="mediaViewerImage"
             class="media-viewer-image"
             alt=""
             draggable="false"
             hidden>

        <video id="mediaViewerVideo"
               class="media-viewer-video"
               controls
               playsinline
               hidden></video>

        <div class="media-viewer-loader" id="mediaViewerLoader">
            <span></span>
        </div>
    </div>

    <div class="media-viewer-caption" id="mediaViewerCaption"></div>
</div>

<?php if (!empty($_SESSION['user_id'])) { require __DIR__ . '/../app/views/dock.php'; } ?>
</body>
</html>
