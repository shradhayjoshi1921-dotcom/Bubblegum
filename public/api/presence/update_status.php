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
| READ STATUS
|--------------------------------------------------------------------------
*/

$status = $_POST['status'] ?? '';

$status = strtolower(
    trim(
        (string) $status
    )
);


/*
|--------------------------------------------------------------------------
| ALLOWED STATUS VALUES
|--------------------------------------------------------------------------
|
| These exactly match the users.status ENUM.
|
*/

$allowedStatuses = [
    'online',
    'offline',
    'away',
    'busy',
    'invisible'
];


if (!in_array(
    $status,
    $allowedStatuses,
    true
)) {

    jsonResponse(
        false,
        'Invalid status.',
        [
            'allowed_statuses' =>
                $allowedStatuses
        ],
        400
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
        is_active
    FROM users
    WHERE id = ?
    LIMIT 1
");

if (!$stmt) {

    jsonResponse(
        false,
        'Failed to verify user.',
        [],
        500
    );
}

$stmt->bind_param(
    'i',
    $userId
);

$stmt->execute();

$result =
    $stmt->get_result();

$user =
    $result->fetch_assoc();

$stmt->close();


if (
    !$user ||
    (int) $user['is_active'] !== 1
) {

    jsonResponse(
        false,
        'User account is inactive.',
        [],
        403
    );
}


/*
|--------------------------------------------------------------------------
| UPDATE STATUS
|--------------------------------------------------------------------------
|
| last_seen is updated whenever the status changes.
|
*/

$stmt = $conn->prepare("
    UPDATE users

    SET
        status = ?,
        last_seen = NOW()

    WHERE id = ?
");

if (!$stmt) {

    jsonResponse(
        false,
        'Failed to prepare status update.',
        [],
        500
    );
}

$stmt->bind_param(
    'si',
    $status,
    $userId
);


if (!$stmt->execute()) {

    $stmt->close();

    jsonResponse(
        false,
        'Failed to update status.',
        [],
        500
    );
}

$stmt->close();


/*
|--------------------------------------------------------------------------
| SUCCESS
|--------------------------------------------------------------------------
*/

jsonResponse(
    true,
    'Status updated successfully.',
    [
        'user_id' => $userId,
        'status' => $status,
        'last_seen' => date(
            'Y-m-d H:i:s'
        )
    ]
);