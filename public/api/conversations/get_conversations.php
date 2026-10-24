<?php
declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../app/bootstrap.php';

/*
|--------------------------------------------------------------------------
| JSON Response Helper
|--------------------------------------------------------------------------
*/

function response(bool $success, string $message = '', array $data = []): never
{
    echo json_encode(
        [
            'success' => $success,
            'message' => $message,
            'data'    => $data
        ],
        JSON_UNESCAPED_UNICODE
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| Authentication
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['user_id'])) {
    response(false, 'Unauthorized.');
}

$currentUserId = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| Fetch Conversations
|--------------------------------------------------------------------------
|
| Only conversations where the current user is an active member.
|
*/

$sql = "
    SELECT
        c.id,
        c.type,
        c.name,
        c.description,
        c.avatar,
        c.created_by,
        c.last_message_id,
        c.last_message_at,

        cm.role,
        cm.nickname,
        cm.is_muted,
        cm.is_archived,
        cm.joined_at,

        m.sender_id AS last_sender_id,
        m.message_type AS last_message_type,
        m.message AS last_message,
        m.created_at AS last_message_created_at

    FROM conversation_members cm

    INNER JOIN conversations c
        ON c.id = cm.conversation_id

    LEFT JOIN messages m
        ON m.id = c.last_message_id

    WHERE cm.user_id = ?
      AND cm.left_at IS NULL
      AND cm.is_archived = 0

    ORDER BY
        c.last_message_at IS NULL ASC,
        c.last_message_at DESC,
        c.id DESC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    response(false, 'Failed to prepare conversation query.');
}

$stmt->bind_param('i', $currentUserId);

if (!$stmt->execute()) {
    $stmt->close();

    response(false, 'Failed to load conversations.');
}

$result = $stmt->get_result();

$conversations = [];

/*
|--------------------------------------------------------------------------
| Process Conversations
|--------------------------------------------------------------------------
*/

while ($row = $result->fetch_assoc()) {

    $conversation = [
        'id'                    => (int) $row['id'],
        'type'                  => $row['type'],
        'name'                  => $row['name'],
        'description'           => $row['description'],
        'avatar'                => $row['avatar'],

        'role'                  => $row['role'],
        'nickname'              => $row['nickname'],

        'is_muted'              => (bool) $row['is_muted'],
        'is_archived'           => (bool) $row['is_archived'],

        'joined_at'             => $row['joined_at'],

        'last_message' => [
            'id'         => $row['last_message_id']
                ? (int) $row['last_message_id']
                : null,

            'sender_id'  => $row['last_sender_id']
                ? (int) $row['last_sender_id']
                : null,

            'type'       => $row['last_message_type'],

            'message'    => $row['last_message'],

            'created_at' => $row['last_message_created_at']
        ],

        'last_message_at' => $row['last_message_at']
    ];

    $conversations[] = $conversation;
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| Success
|--------------------------------------------------------------------------
*/

response(
    true,
    'Conversations loaded successfully.',
    [
        'count'         => count($conversations),
        'conversations' => $conversations
    ]
);