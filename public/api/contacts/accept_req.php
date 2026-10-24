<?php
declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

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
    !is_numeric($_SESSION['user_id']) ||
    (int) $_SESSION['user_id'] <= 0
) {
    jsonResponse(
        false,
        'Authentication required.',
        [],
        401
    );
}

$currentUserId = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| METHOD
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(
        false,
        'Method not allowed.',
        [],
        405
    );
}

/*
|--------------------------------------------------------------------------
| REQUEST ID
|--------------------------------------------------------------------------
|
| Example:
|
| POST request_id=17
|
*/

$requestId = filter_input(
    INPUT_POST,
    'request_id',
    FILTER_VALIDATE_INT
);

if (
    $requestId === false ||
    $requestId === null ||
    $requestId <= 0
) {
    jsonResponse(
        false,
        'Invalid request.',
        [],
        400
    );
}

/*
|--------------------------------------------------------------------------
| START TRANSACTION
|--------------------------------------------------------------------------
|
| Everything below must succeed together.
|
*/

$conn->begin_transaction();

try {

    /*
    |--------------------------------------------------------------------------
    | GET AND LOCK REQUEST
    |--------------------------------------------------------------------------
    |
    | FOR UPDATE prevents two simultaneous requests from accepting
    | the same connection request at the same time.
    |
    */

    $stmt = $conn->prepare(
        "SELECT
            id,
            sender_id,
            receiver_id,
            status
         FROM contact_requests
         WHERE id = ?
         LIMIT 1
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to prepare request lookup.'
        );
    }

    $stmt->bind_param(
        'i',
        $requestId
    );

    if (!$stmt->execute()) {
        $stmt->close();

        throw new Exception(
            'Unable to retrieve request.'
        );
    }

    $result = $stmt->get_result();

    $request = $result->fetch_assoc();

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | REQUEST DOES NOT EXIST
    |--------------------------------------------------------------------------
    */

    if (!$request) {

        throw new UserException(
            'Friend request not found.',
            404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | SECURITY CHECK
    |--------------------------------------------------------------------------
    |
    | The logged-in user MUST be the receiver.
    |
    */

    if (
        (int) $request['receiver_id'] !==
        $currentUserId
    ) {

        throw new UserException(
            'You are not allowed to accept this request.',
            403
        );
    }

    /*
    |--------------------------------------------------------------------------
    | REQUEST STATUS
    |--------------------------------------------------------------------------
    */

    if ($request['status'] !== 'pending') {

        throw new UserException(
            'This request is no longer pending.',
            409
        );
    }

    $senderId =
        (int) $request['sender_id'];

    $receiverId =
        (int) $request['receiver_id'];

    /*
    |--------------------------------------------------------------------------
    | PREVENT SELF CONNECTION
    |--------------------------------------------------------------------------
    */

    if ($senderId === $receiverId) {

        throw new UserException(
            'Invalid connection request.',
            400
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CHECK BOTH USERS
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare(
        "SELECT id
         FROM users
         WHERE id IN (?, ?)
           AND is_active = 1
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to verify users.'
        );
    }

    $stmt->bind_param(
        'ii',
        $senderId,
        $receiverId
    );

    if (!$stmt->execute()) {

        $stmt->close();

        throw new Exception(
            'Unable to verify users.'
        );
    }

    $result = $stmt->get_result();

    if ($result->num_rows !== 2) {

        $stmt->close();

        throw new UserException(
            'One of the accounts is no longer available.',
            404
        );
    }

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | CHECK EXISTING CONTACT
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare(
        "SELECT id
         FROM contacts
         WHERE
            (
                user_id = ?
                AND contact_user_id = ?
            )
            OR
            (
                user_id = ?
                AND contact_user_id = ?
            )
         LIMIT 1
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to check connection.'
        );
    }

    $stmt->bind_param(
        'iiii',
        $senderId,
        $receiverId,
        $receiverId,
        $senderId
    );

    if (!$stmt->execute()) {

        $stmt->close();

        throw new Exception(
            'Unable to check connection.'
        );
    }

    $result = $stmt->get_result();

    $alreadyConnected =
        $result->num_rows > 0;

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | CREATE CONTACT RELATIONSHIP
    |--------------------------------------------------------------------------
    |
    | We store the relationship in both directions.
    |
    | A → B
    | B → A
    |
    */

    if (!$alreadyConnected) {

        $stmt = $conn->prepare(
            "INSERT INTO contacts
            (
                user_id,
                contact_user_id
            )
            VALUES
            (?, ?), (?, ?)"
        );

        if (!$stmt) {
            throw new Exception(
                'Unable to create contact.'
            );
        }

        $stmt->bind_param(
            'iiii',
            $senderId,
            $receiverId,
            $receiverId,
            $senderId
        );

        if (!$stmt->execute()) {

            $stmt->close();

            throw new Exception(
                'Unable to create contact.'
            );
        }

        $stmt->close();
    }

    /*
    |--------------------------------------------------------------------------
    | FIND EXISTING PRIVATE CONVERSATION
    |--------------------------------------------------------------------------
    |
    | We don't want to create multiple private chats
    | between the same two users.
    |
    */

    $stmt = $conn->prepare(
        "SELECT
            c.id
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
         LIMIT 1
         FOR UPDATE"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to check conversation.'
        );
    }

    $stmt->bind_param(
        'ii',
        $senderId,
        $receiverId
    );

    if (!$stmt->execute()) {

        $stmt->close();

        throw new Exception(
            'Unable to check conversation.'
        );
    }

    $result = $stmt->get_result();

    $existingConversation =
        $result->fetch_assoc();

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | CREATE CONVERSATION
    |--------------------------------------------------------------------------
    */

    if ($existingConversation) {

        $conversationId =
            (int) $existingConversation['id'];

    } else {

        /*
        |--------------------------------------------------------------------------
        | CREATE PRIVATE CONVERSATION
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare(
            "INSERT INTO conversations
            (
                type,
                name,
                description,
                avatar,
                created_by,
                last_message_id,
                last_message_at,
                created_at,
                updated_at
            )
            VALUES
            (
                'private',
                NULL,
                NULL,
                NULL,
                ?,
                NULL,
                NULL,
                NOW(),
                NOW()
            )"
        );

        if (!$stmt) {
            throw new Exception(
                'Unable to create conversation.'
            );
        }

        $stmt->bind_param(
            'i',
            $receiverId
        );

        if (!$stmt->execute()) {

            $stmt->close();

            throw new Exception(
                'Unable to create conversation.'
            );
        }

        $conversationId =
            (int) $conn->insert_id;

        $stmt->close();

        /*
        |--------------------------------------------------------------------------
        | ADD SENDER TO CONVERSATION
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare(
            "INSERT INTO conversation_members
            (
                conversation_id,
                user_id,
                role,
                nickname,
                is_muted,
                is_archived,
                joined_at,
                left_at
            )
            VALUES
            (
                ?,
                ?,
                'member',
                NULL,
                0,
                0,
                NOW(),
                NULL
            )"
        );

        if (!$stmt) {
            throw new Exception(
                'Unable to add conversation member.'
            );
        }

        $stmt->bind_param(
            'ii',
            $conversationId,
            $senderId
        );

        if (!$stmt->execute()) {

            $stmt->close();

            throw new Exception(
                'Unable to add conversation member.'
            );
        }

        $stmt->close();

        /*
        |--------------------------------------------------------------------------
        | ADD RECEIVER TO CONVERSATION
        |--------------------------------------------------------------------------
        */

        $stmt = $conn->prepare(
            "INSERT INTO conversation_members
            (
                conversation_id,
                user_id,
                role,
                nickname,
                is_muted,
                is_archived,
                joined_at,
                left_at
            )
            VALUES
            (
                ?,
                ?,
                'member',
                NULL,
                0,
                0,
                NOW(),
                NULL
            )"
        );

        if (!$stmt) {
            throw new Exception(
                'Unable to add conversation member.'
            );
        }

        $stmt->bind_param(
            'ii',
            $conversationId,
            $receiverId
        );

        if (!$stmt->execute()) {

            $stmt->close();

            throw new Exception(
                'Unable to add conversation member.'
            );
        }

        $stmt->close();
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE REQUEST
    |--------------------------------------------------------------------------
    */

    $stmt = $conn->prepare(
        "UPDATE contact_requests
         SET
            status = 'accepted',
            updated_at = NOW()
         WHERE
            id = ?
            AND receiver_id = ?
            AND status = 'pending'"
    );

    if (!$stmt) {
        throw new Exception(
            'Unable to update request.'
        );
    }

    $stmt->bind_param(
        'ii',
        $requestId,
        $currentUserId
    );

    if (!$stmt->execute()) {

        $stmt->close();

        throw new Exception(
            'Unable to accept request.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | MAKE SURE REQUEST WAS ACTUALLY UPDATED
    |--------------------------------------------------------------------------
    */

    if ($stmt->affected_rows !== 1) {

        $stmt->close();

        throw new UserException(
            'This request is no longer available.',
            409
        );
    }

    $stmt->close();

    /*
    |--------------------------------------------------------------------------
    | COMMIT EVERYTHING
    |--------------------------------------------------------------------------
    */

    $conn->commit();

    /*
    |--------------------------------------------------------------------------
    | SUCCESS
    |--------------------------------------------------------------------------
    */

    jsonResponse(
        true,
        'Friend request accepted.',
        [
            'request_id' => $requestId,

            'relationship' => 'connected',

            'conversation_id' =>
                $conversationId,

            'user_id' =>
                $senderId
        ]
    );

} catch (UserException $e) {

    /*
    |--------------------------------------------------------------------------
    | EXPECTED USER ERROR
    |--------------------------------------------------------------------------
    */

    $conn->rollback();

    jsonResponse(
        false,
        $e->getMessage(),
        [],
        $e->getCode() ?: 400
    );

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | UNEXPECTED SERVER ERROR
    |--------------------------------------------------------------------------
    */

    $conn->rollback();

    error_log(
        'accept_req.php error: ' .
        $e->getMessage()
    );

    jsonResponse(
        false,
        'Unable to accept request. Please try again.',
        [],
        500
    );
}