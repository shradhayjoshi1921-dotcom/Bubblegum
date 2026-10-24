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

function jsonResponse(
    bool $success,
    string $message = '',
    array $data = [],
    int $statusCode = 200
): never {

    http_response_code($statusCode);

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


/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

if (
    !isset($_SESSION['user_id']) ||
    !is_numeric($_SESSION['user_id'])
) {

    jsonResponse(
        false,
        'You must be logged in.',
        [],
        401
    );
}

$userId = (int) $_SESSION['user_id'];


/*
|--------------------------------------------------------------------------
| REQUEST METHOD
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    jsonResponse(
        false,
        'Only POST requests are allowed.',
        [],
        405
    );
}


/*
|--------------------------------------------------------------------------
| READ INPUT
|--------------------------------------------------------------------------
*/

$input = json_decode(
    file_get_contents('php://input'),
    true
);

if (!is_array($input)) {
    $input = $_POST;
}


/*
|--------------------------------------------------------------------------
| MESSAGE ID
|--------------------------------------------------------------------------
*/

$messageId = isset($input['message_id'])
    ? (int) $input['message_id']
    : 0;


if ($messageId <= 0) {

    jsonResponse(
        false,
        'Invalid message ID.',
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| FIND MESSAGE
|--------------------------------------------------------------------------
|
| We require the current user to be the sender.
|
| This prevents one user from deleting another
| user's messages.
|
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        m.id,
        m.conversation_id,
        m.sender_id,
        m.is_deleted

    FROM messages m

    INNER JOIN conversation_members cm
        ON cm.conversation_id = m.conversation_id

    WHERE m.id = ?
      AND cm.user_id = ?
      AND cm.left_at IS NULL

    LIMIT 1
");

if (!$stmt) {

    jsonResponse(
        false,
        'Failed to prepare message query.',
        [],
        500
    );
}

$stmt->bind_param(
    'ii',
    $messageId,
    $userId
);

$stmt->execute();

$result = $stmt->get_result();

$message = $result->fetch_assoc();

$stmt->close();


/*
|--------------------------------------------------------------------------
| MESSAGE NOT FOUND
|--------------------------------------------------------------------------
*/

if (!$message) {

    jsonResponse(
        false,
        'Message not found or you are not a member of this conversation.',
        [],
        404
    );
}


/*
|--------------------------------------------------------------------------
| OWNERSHIP CHECK
|--------------------------------------------------------------------------
*/

if ((int) $message['sender_id'] !== $userId) {

    jsonResponse(
        false,
        'You can only delete your own messages.',
        [],
        403
    );
}


/*
|--------------------------------------------------------------------------
| ALREADY DELETED
|--------------------------------------------------------------------------
*/

if ((int) $message['is_deleted'] === 1) {

    jsonResponse(
        true,
        'Message is already deleted.',
        [
            'message' => [
                'id' => $messageId,
                'is_deleted' => true
            ]
        ]
    );
}


/*
|--------------------------------------------------------------------------
| SOFT DELETE
|--------------------------------------------------------------------------
*/

$conn->begin_transaction();

try {

    /*
    |----------------------------------------------------------------------
    | Mark message deleted
    |----------------------------------------------------------------------
    */

    $stmt = $conn->prepare("
        UPDATE messages

        SET
            is_deleted = 1,
            deleted_at = NOW(),
            message = NULL

        WHERE id = ?
          AND sender_id = ?
          AND is_deleted = 0

        LIMIT 1
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Failed to prepare delete query.'
        );
    }

    $stmt->bind_param(
        'ii',
        $messageId,
        $userId
    );

    if (!$stmt->execute()) {

        $stmt->close();

        throw new RuntimeException(
            'Failed to delete message.'
        );
    }

    $affectedRows = $stmt->affected_rows;

    $stmt->close();


    /*
    |----------------------------------------------------------------------
    | Update conversation timestamp
    |----------------------------------------------------------------------
    |
    | We intentionally DON'T change last_message_id here.
    | The conversation still points to the same latest message,
    | which is now represented as deleted.
    |
    */

    $stmt = $conn->prepare("
        UPDATE conversations
        SET updated_at = NOW()
        WHERE id = ?
        LIMIT 1
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Failed to prepare conversation update.'
        );
    }

    $conversationId =
        (int) $message['conversation_id'];

    $stmt->bind_param(
        'i',
        $conversationId
    );

    if (!$stmt->execute()) {

        $stmt->close();

        throw new RuntimeException(
            'Failed to update conversation.'
        );
    }

    $stmt->close();


    /*
    |----------------------------------------------------------------------
    | COMMIT
    |----------------------------------------------------------------------
    */

    $conn->commit();


    /*
    |----------------------------------------------------------------------
    | SUCCESS
    |----------------------------------------------------------------------
    */

    if ($affectedRows === 0) {

        jsonResponse(
            false,
            'Message could not be deleted.',
            [],
            409
        );
    }


    jsonResponse(
        true,
        'Message deleted successfully.',
        [
            'message' => [
                'id' => $messageId,
                'conversation_id' =>
                    $conversationId,
                'is_deleted' => true,
                'deleted_at' =>
                    date('Y-m-d H:i:s')
            ]
        ]
    );

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | ROLLBACK
    |--------------------------------------------------------------------------
    */

    $conn->rollback();


    /*
    |--------------------------------------------------------------------------
    | SERVER LOG
    |--------------------------------------------------------------------------
    */

    error_log(
        'delete_message.php: ' .
        $e->getMessage()
    );


    jsonResponse(
        false,
        'Failed to delete message.',
        [],
        500
    );
}