<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

function jsonResponse(
    bool $success,
    string $message,
    array $data = [],
    int $status = 200
): never {
    http_response_code($status);

    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message
            ],
            $data
        ),
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

$userId =
    (int)($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    jsonResponse(false, 'Not authenticated.', [], 401);
}

$conversationId =
    (int)($_GET['conversation_id'] ?? 0);

if ($conversationId <= 0) {
    jsonResponse(false, 'Invalid conversation.', [], 400);
}

$limit =
    (int)($_GET['limit'] ?? 50);

$limit =
    max(1, min($limit, 100));

$beforeId =
    (int)($_GET['before_id'] ?? 0);

/*
|--------------------------------------------------------------------------
| Membership
|--------------------------------------------------------------------------
*/
$stmt = $conn->prepare("
    SELECT cm.id
    FROM conversation_members cm
    WHERE cm.conversation_id = ?
      AND cm.user_id = ?
      AND cm.left_at IS NULL
    LIMIT 1
");

if (!$stmt) {
    jsonResponse(false, 'Database error.', [], 500);
}

$stmt->bind_param(
    'ii',
    $conversationId,
    $userId
);

$stmt->execute();

$membership =
    $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$membership) {
    jsonResponse(
        false,
        'You are not a member of this conversation.',
        [],
        403
    );
}

/*
|--------------------------------------------------------------------------
| Messages
|--------------------------------------------------------------------------
*/
if ($beforeId > 0) {

    $sql = "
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
          AND m.id < ?
        ORDER BY m.id DESC
        LIMIT ?
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        jsonResponse(false, 'Database error.', [], 500);
    }

    $stmt->bind_param(
        'iii',
        $conversationId,
        $beforeId,
        $limit
    );

} else {

    $sql = "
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
        ORDER BY m.id DESC
        LIMIT ?
    ";

    $stmt = $conn->prepare($sql);

    if (!$stmt) {
        jsonResponse(false, 'Database error.', [], 500);
    }

    $stmt->bind_param(
        'ii',
        $conversationId,
        $limit
    );
}

$stmt->execute();

$result =
    $stmt->get_result();

$messages = [];

while ($row = $result->fetch_assoc()) {

    $messageId =
        (int)$row['id'];

    $row['id'] =
        $messageId;

    $row['conversation_id'] =
        (int)$row['conversation_id'];

    $row['sender_id'] =
        (int)$row['sender_id'];

    $row['reply_to_message_id'] =
        $row['reply_to_message_id'] !== null
            ? (int)$row['reply_to_message_id']
            : null;

    $row['is_edited'] =
        (int)$row['is_edited'];

    $row['is_deleted'] =
        (int)$row['is_deleted'];

    if ($row['is_deleted'] === 1) {
        $row['message'] =
            null;
    }

    $row['attachments'] = [];

    $attachmentStmt = $conn->prepare("
        SELECT
            id,
            original_name,
            stored_name,
            file_path,
            mime_type,
            file_extension,
            file_size,
            created_at
        FROM message_attachments
        WHERE message_id = ?
        ORDER BY id ASC
    ");

    if ($attachmentStmt) {

        $attachmentStmt->bind_param(
            'i',
            $messageId
        );

        $attachmentStmt->execute();

        $attachmentResult =
            $attachmentStmt->get_result();

        while (
            $attachment =
                $attachmentResult->fetch_assoc()
        ) {
            $attachment['id'] =
                (int)$attachment['id'];

            $attachment['file_size'] =
                $attachment['file_size'] !== null
                    ? (int)$attachment['file_size']
                    : null;

            $row['attachments'][] =
                $attachment;
        }

        $attachmentStmt->close();
    }

    $row['sender'] = [
        'id' => (int)$row['sender_id'],
        'username' => $row['username'],
        'profile_pic' => $row['profile_pic'],
        'status' => $row['status']
    ];

    unset(
        $row['username'],
        $row['profile_pic'],
        $row['status']
    );

    $messages[] =
        $row;
}

$stmt->close();

/* Database query is DESC; UI wants chronological order. */
$messages =
    array_reverse($messages);

$firstId =
    !empty($messages)
        ? (int)$messages[0]['id']
        : null;

$lastId =
    !empty($messages)
        ? (int)$messages[count($messages) - 1]['id']
        : null;

jsonResponse(
    true,
    'Messages loaded.',
    [
        'messages' => $messages,
        'has_more' => count($messages) >= $limit,
        'first_id' => $firstId,
        'last_id' => $lastId
    ]
);
?>
