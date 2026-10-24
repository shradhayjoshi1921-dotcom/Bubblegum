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
        JSON_UNESCAPED_UNICODE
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

$conversationId = filter_input(
    INPUT_POST,
    'conversation_id',
    FILTER_VALIDATE_INT
);

if (!$conversationId || $conversationId <= 0) {

    jsonResponse(
        false,
        'Invalid conversation ID.',
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| VERIFY CONVERSATION MEMBERSHIP
|--------------------------------------------------------------------------
|
| The logged-in user must actually belong to this conversation.
|
*/

$stmt = $conn->prepare("
    SELECT 1

    FROM conversation_members

    WHERE conversation_id = ?
      AND user_id = ?
      AND left_at IS NULL

    LIMIT 1
");

if (!$stmt) {

    jsonResponse(
        false,
        'Failed to verify conversation.',
        [],
        500
    );
}

$stmt->bind_param(
    'ii',
    $conversationId,
    $userId
);

$stmt->execute();

$result = $stmt->get_result();

$isMember = $result->num_rows > 0;

$stmt->close();


if (!$isMember) {

    jsonResponse(
        false,
        'You are not a member of this conversation.',
        [],
        403
    );
}


/*
|--------------------------------------------------------------------------
| OPTIONAL MESSAGE ID
|--------------------------------------------------------------------------
|
| If message_id is supplied:
|   mark only that message as seen.
|
| If omitted:
|   mark all messages received by the current user
|   in this conversation as seen.
|
*/

$messageId = filter_input(
    INPUT_POST,
    'message_id',
    FILTER_VALIDATE_INT
);


/*
|--------------------------------------------------------------------------
| DATABASE TRANSACTION
|--------------------------------------------------------------------------
*/

$conn->begin_transaction();

try {

    /*
    |--------------------------------------------------------------------------
    | SINGLE MESSAGE
    |--------------------------------------------------------------------------
    */

    if ($messageId && $messageId > 0) {

        /*
        | Make sure the message belongs to this conversation
        | and was NOT sent by the current user.
        */

        $stmt = $conn->prepare("
            SELECT id

            FROM messages

            WHERE id = ?
              AND conversation_id = ?
              AND sender_id != ?

            LIMIT 1
        ");

        if (!$stmt) {
            throw new RuntimeException(
                'Failed to verify message.'
            );
        }

        $stmt->bind_param(
            'iii',
            $messageId,
            $conversationId,
            $userId
        );

        $stmt->execute();

        $result = $stmt->get_result();

        $validMessage =
            $result->num_rows > 0;

        $stmt->close();


        if (!$validMessage) {

            throw new RuntimeException(
                'Message does not belong to this conversation.'
            );
        }


        /*
        |--------------------------------------------------------------------------
        | INSERT / UPDATE READ RECEIPT
        |--------------------------------------------------------------------------
        |
        | The UNIQUE KEY on:
        |
        | (message_id, user_id)
        |
        | allows us to safely create the receipt once.
        |
        */

        $stmt = $conn->prepare("
            INSERT INTO message_reads
            (
                message_id,
                user_id,
                delivered_at,
                seen_at
            )

            VALUES
            (
                ?,
                ?,
                NOW(),
                NOW()
            )

            ON DUPLICATE KEY UPDATE
                delivered_at =
                    COALESCE(
                        delivered_at,
                        NOW()
                    ),

                seen_at = NOW()
        ");

        if (!$stmt) {
            throw new RuntimeException(
                'Failed to prepare read receipt.'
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
                'Failed to mark message as read.'
            );
        }

        $stmt->close();


        $conn->commit();


        jsonResponse(
            true,
            'Message marked as seen.',
            [
                'conversation_id' => $conversationId,
                'message_id' => $messageId,
                'seen_at' => date('Y-m-d H:i:s')
            ]
        );
    }


    /*
    |--------------------------------------------------------------------------
    | MARK ALL UNREAD MESSAGES IN CONVERSATION
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare("
        INSERT INTO message_reads
        (
            message_id,
            user_id,
            delivered_at,
            seen_at
        )

        SELECT
            m.id,
            ?,
            NOW(),
            NOW()

        FROM messages m

        WHERE m.conversation_id = ?
          AND m.sender_id != ?
          AND m.is_deleted = 0

        ON DUPLICATE KEY UPDATE

            delivered_at =
                COALESCE(
                    delivered_at,
                    NOW()
                ),

            seen_at = NOW()
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Failed to prepare bulk read update.'
        );
    }

    $stmt->bind_param(
        'iii',
        $userId,
        $conversationId,
        $userId
    );

    if (!$stmt->execute()) {

        $stmt->close();

        throw new RuntimeException(
            'Failed to mark messages as read.'
        );
    }

    $affectedRows =
        $stmt->affected_rows;

    $stmt->close();


    /*
    |--------------------------------------------------------------------------
    | COMMIT
    |--------------------------------------------------------------------------
    */

    $conn->commit();


    jsonResponse(
        true,
        'Messages marked as seen.',
        [
            'conversation_id' => $conversationId,
            'marked_count' => $affectedRows,
            'seen_at' => date('Y-m-d H:i:s')
        ]
    );


} catch (Throwable $e) {

    $conn->rollback();

    jsonResponse(
        false,
        $e->getMessage(),
        [],
        500
    );
}