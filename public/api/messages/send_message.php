<?php
declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../app/bootstrap.php';

/*
|--------------------------------------------------------------------------
| JSON RESPONSE
|--------------------------------------------------------------------------
*/

function response(
    bool $success,
    string $message = '',
    array $data = []
): never {

    echo json_encode(
        [
            'success' => $success,
            'message' => $message,
            'data'    => $data
        ],
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES
    );

    exit;
}


/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['user_id'])) {
    response(false, 'Unauthorized.');
}

$currentUserId = (int) $_SESSION['user_id'];


/*
|--------------------------------------------------------------------------
| REQUEST METHOD
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    response(false, 'Invalid request method.');
}


/*
|--------------------------------------------------------------------------
| INPUT
|--------------------------------------------------------------------------
*/

$conversationId = filter_input(
    INPUT_POST,
    'conversation_id',
    FILTER_VALIDATE_INT
);

$message = $_POST['message'] ?? '';

$message = trim($message);


/*
|--------------------------------------------------------------------------
| VALIDATE CONVERSATION
|--------------------------------------------------------------------------
*/

if (
    !$conversationId ||
    $conversationId <= 0
) {
    response(false, 'Invalid conversation ID.');
}

$conversationId = (int) $conversationId;


/*
|--------------------------------------------------------------------------
| VALIDATE MESSAGE
|--------------------------------------------------------------------------
*/

if ($message === '') {
    response(false, 'Message cannot be empty.');
}


/*
|--------------------------------------------------------------------------
| MESSAGE LENGTH
|--------------------------------------------------------------------------
|
| The frontend currently allows 5000 characters.
| Keep the server-side limit as the real security boundary.
|
*/

if (mb_strlen($message, 'UTF-8') > 5000) {
    response(
        false,
        'Message cannot exceed 5000 characters.'
    );
}


/*
|--------------------------------------------------------------------------
| VERIFY USER
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        id,
        username,
        is_active
    FROM users
    WHERE id = ?
    LIMIT 1
");

if (!$stmt) {
    response(false, 'Unable to verify account.');
}

$stmt->bind_param(
    'i',
    $currentUserId
);

$stmt->execute();

$result = $stmt->get_result();

$user = $result->fetch_assoc();

$stmt->close();


if (
    !$user ||
    (int) $user['is_active'] !== 1
) {
    response(
        false,
        'Your account is unavailable.'
    );
}


/*
|--------------------------------------------------------------------------
| VERIFY CONVERSATION MEMBERSHIP
|--------------------------------------------------------------------------
|
| This is the most important security check.
|
| The current user must:
|
| 1. Be a member
| 2. Still be inside the conversation
|
*/

$stmt = $conn->prepare("
    SELECT
        cm.id,
        cm.role,
        cm.left_at

    FROM conversation_members cm

    INNER JOIN conversations c
        ON c.id = cm.conversation_id

    WHERE cm.conversation_id = ?
      AND cm.user_id = ?
      AND cm.left_at IS NULL

    LIMIT 1
");

if (!$stmt) {
    response(
        false,
        'Unable to verify conversation access.'
    );
}

$stmt->bind_param(
    'ii',
    $conversationId,
    $currentUserId
);

$stmt->execute();

$result = $stmt->get_result();

$membership = $result->fetch_assoc();

$stmt->close();


if (!$membership) {

    response(
        false,
        'You are not a member of this conversation.'
    );
}


/*
|--------------------------------------------------------------------------
| INSERT MESSAGE
|--------------------------------------------------------------------------
|
| For now this endpoint handles text messages.
|
| Images/files will be handled through the attachment system
| using message_attachments.
|
*/

$messageType = 'text';


$stmt = $conn->prepare("
    INSERT INTO messages (
        conversation_id,
        sender_id,
        reply_to_message_id,
        message_type,
        message,
        is_edited,
        is_deleted,
        created_at
    )
    VALUES (
        ?,
        ?,
        NULL,
        ?,
        ?,
        0,
        0,
        NOW()
    )
");

if (!$stmt) {
    response(
        false,
        'Unable to prepare message.'
    );
}

$stmt->bind_param(
    'iiss',
    $conversationId,
    $currentUserId,
    $messageType,
    $message
);


/*
|--------------------------------------------------------------------------
| TRANSACTION
|--------------------------------------------------------------------------
|
| Message insertion and conversation metadata update
| should succeed together.
|
*/

$conn->begin_transaction();


try {

    /*
     * Insert message
     */

    if (!$stmt->execute()) {

        throw new RuntimeException(
            'Message insertion failed.'
        );
    }

    $messageId =
        (int) $conn->insert_id;

    $stmt->close();


    /*
     * Update conversation
     */

    $update = $conn->prepare("
        UPDATE conversations
        SET
            last_message_id = ?,
            last_message_at = NOW(),
            updated_at = NOW()
        WHERE id = ?
    ");

    if (!$update) {

        throw new RuntimeException(
            'Conversation update failed.'
        );
    }

    $update->bind_param(
        'ii',
        $messageId,
        $conversationId
    );

    if (!$update->execute()) {

        $update->close();

        throw new RuntimeException(
            'Conversation update failed.'
        );
    }

    $update->close();


    /*
     * Commit everything
     */

    $conn->commit();


} catch (Throwable $e) {

    /*
     * Roll back both operations.
     */

    $conn->rollback();

    if ($stmt) {
        $stmt->close();
    }

    error_log(
        'Bubblegum send_message error: ' .
        $e->getMessage()
    );

    response(
        false,
        'Unable to send message.'
    );
}


/*
|--------------------------------------------------------------------------
| RETURN CREATED MESSAGE
|--------------------------------------------------------------------------
|
| Returning the created message lets the frontend eventually
| append it instantly instead of reloading the entire chat.
|
*/

response(
    true,
    'Message sent successfully.',
    [
        'message' => [
            'id' =>
                $messageId,

            'conversation_id' =>
                $conversationId,

            'sender_id' =>
                $currentUserId,

            'sender' => [
                'id' =>
                    $currentUserId,

                'username' =>
                    $user['username']
            ],

            'reply_to_message_id' =>
                null,

            'message_type' =>
                'text',

            'message' =>
                $message,

            'is_edited' =>
                false,

            'is_deleted' =>
                false,

            'created_at' =>
                date('Y-m-d H:i:s')
        ]
    ]
);