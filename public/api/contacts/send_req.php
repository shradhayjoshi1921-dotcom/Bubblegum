<?php
declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../../app/bootstrap.php';

/*
|--------------------------------------------------------------------------
| JSON RESPONSE
|--------------------------------------------------------------------------
*/

function response(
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

/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

if (
    !isset($_SESSION['user_id']) ||
    !is_numeric($_SESSION['user_id'])
) {
    response(
        false,
        'You must be logged in.',
        [],
        401
    );
}

$senderId = (int) $_SESSION['user_id'];

/*
|--------------------------------------------------------------------------
| REQUEST METHOD
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    response(
        false,
        'Method not allowed.',
        [],
        405
    );
}

/*
|--------------------------------------------------------------------------
| GET RECEIVER
|--------------------------------------------------------------------------
|
| Expected:
|
| POST receiver_id=25
|
*/

$receiverId = filter_input(
    INPUT_POST,
    'receiver_id',
    FILTER_VALIDATE_INT
);

if (
    $receiverId === false ||
    $receiverId === null ||
    $receiverId <= 0
) {

    response(
        false,
        'Invalid user.',
        [],
        400
    );
}

/*
|--------------------------------------------------------------------------
| CAN'T SEND REQUEST TO YOURSELF
|--------------------------------------------------------------------------
*/

if ($senderId === $receiverId) {

    response(
        false,
        'You cannot send a request to yourself.',
        [],
        400
    );
}

/*
|--------------------------------------------------------------------------
| CHECK RECEIVER
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare(
    "SELECT id
     FROM users
     WHERE id = ?
       AND is_active = 1
     LIMIT 1"
);

if (!$stmt) {

    error_log(
        'send_req.php user prepare: ' .
        $conn->error
    );

    response(
        false,
        'Server error.',
        [],
        500
    );
}

$stmt->bind_param(
    'i',
    $receiverId
);

$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows === 0) {

    $stmt->close();

    response(
        false,
        'User does not exist.',
        [],
        404
    );
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| CHECK EXISTING CONTACT
|--------------------------------------------------------------------------
|
| NOTE:
| This assumes contacts has:
|
| user_id
| contact_user_id
|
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
     LIMIT 1"
);

if (!$stmt) {

    error_log(
        'send_req.php contact prepare: ' .
        $conn->error
    );

    response(
        false,
        'Server error.',
        [],
        500
    );
}

$stmt->bind_param(
    'iiii',
    $senderId,
    $receiverId,
    $receiverId,
    $senderId
);

$stmt->execute();

$result = $stmt->get_result();

if ($result->num_rows > 0) {

    $stmt->close();

    response(
        false,
        'You are already connected with this user.',
        [
            'relationship' => 'connected'
        ],
        409
    );
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| CHECK PENDING REQUEST
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare(
    "SELECT
        id,
        sender_id,
        receiver_id,
        status
     FROM contact_requests
     WHERE
        (
            sender_id = ?
            AND receiver_id = ?
        )
        OR
        (
            sender_id = ?
            AND receiver_id = ?
        )
     LIMIT 1"
);

if (!$stmt) {

    error_log(
        'send_req.php request prepare: ' .
        $conn->error
    );

    response(
        false,
        'Server error.',
        [],
        500
    );
}

$stmt->bind_param(
    'iiii',
    $senderId,
    $receiverId,
    $receiverId,
    $senderId
);

$stmt->execute();

$result = $stmt->get_result();

$existingRequest = $result->fetch_assoc();

$stmt->close();

/*
|--------------------------------------------------------------------------
| EXISTING REQUEST LOGIC
|--------------------------------------------------------------------------
*/

if ($existingRequest) {

    $status = $existingRequest['status'];

    /*
    |----------------------------------------------------------
    | A → B already pending
    |----------------------------------------------------------
    */

    if (
        $existingRequest['sender_id'] == $senderId &&
        $status === 'pending'
    ) {

        response(
            false,
            'Request already sent.',
            [
                'relationship' => 'pending',
                'request_id' =>
                    (int) $existingRequest['id']
            ],
            409
        );
    }

    /*
    |----------------------------------------------------------
    | B already sent A a request
    |----------------------------------------------------------
    */

    if (
        $existingRequest['sender_id'] == $receiverId &&
        $status === 'pending'
    ) {

        response(
            false,
            'This user has already sent you a request.',
            [
                'relationship' => 'incoming_pending',
                'request_id' =>
                    (int) $existingRequest['id']
            ],
            409
        );
    }

    /*
    |----------------------------------------------------------
    | Old rejected/cancelled request
    |----------------------------------------------------------
    */

    if (
        $status === 'rejected' ||
        $status === 'cancelled'
    ) {

        $requestId =
            (int) $existingRequest['id'];

        $stmt = $conn->prepare(
            "UPDATE contact_requests
             SET
                sender_id = ?,
                receiver_id = ?,
                status = 'pending',
                updated_at = NOW()
             WHERE id = ?"
        );

        if (!$stmt) {

            response(
                false,
                'Unable to send request.',
                [],
                500
            );
        }

        $stmt->bind_param(
            'iii',
            $senderId,
            $receiverId,
            $requestId
        );

        if (!$stmt->execute()) {

            $stmt->close();

            response(
                false,
                'Unable to send request.',
                [],
                500
            );
        }

        $stmt->close();

        response(
            true,
            'Friend request sent.',
            [
                'relationship' => 'pending',
                'request_id' => $requestId
            ]
        );
    }
}

/*
|--------------------------------------------------------------------------
| CREATE NEW REQUEST
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare(
    "INSERT INTO contact_requests
    (
        sender_id,
        receiver_id,
        status,
        created_at,
        updated_at
    )
    VALUES
    (
        ?,
        ?,
        'pending',
        NOW(),
        NOW()
    )"
);

if (!$stmt) {

    error_log(
        'send_req.php insert prepare: ' .
        $conn->error
    );

    response(
        false,
        'Unable to send request.',
        [],
        500
    );
}

$stmt->bind_param(
    'ii',
    $senderId,
    $receiverId
);

if (!$stmt->execute()) {

    /*
    |----------------------------------------------------------
    | Duplicate request race-condition protection
    |----------------------------------------------------------
    */

    if ($conn->errno === 1062) {

        $stmt->close();

        response(
            false,
            'Request already exists.',
            [
                'relationship' => 'pending'
            ],
            409
        );
    }

    error_log(
        'send_req.php insert error: ' .
        $stmt->error
    );

    $stmt->close();

    response(
        false,
        'Unable to send request.',
        [],
        500
    );
}

$requestId = (int) $conn->insert_id;

$stmt->close();

/*
|--------------------------------------------------------------------------
| SUCCESS
|--------------------------------------------------------------------------
*/

response(
    true,
    'Friend request sent successfully.',
    [
        'request_id' => $requestId,
        'relationship' => 'pending'
    ]
);