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
|
| This endpoint only retrieves requests.
|
*/

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {

    jsonResponse(
        false,
        'Method not allowed.',
        [],
        405
    );
}

/*
|--------------------------------------------------------------------------
| PAGINATION
|--------------------------------------------------------------------------
*/

$page = filter_var(
    $_GET['page'] ?? 1,
    FILTER_VALIDATE_INT
);

if ($page === false || $page < 1) {
    $page = 1;
}

$limit = filter_var(
    $_GET['limit'] ?? 20,
    FILTER_VALIDATE_INT
);

if ($limit === false || $limit < 1) {
    $limit = 20;
}

/*
|--------------------------------------------------------------------------
| SECURITY LIMIT
|--------------------------------------------------------------------------
|
| Never allow a client to request thousands of records.
|
*/

$limit = min($limit, 50);

$offset = ($page - 1) * $limit;

/*
|--------------------------------------------------------------------------
| FETCH INCOMING REQUESTS
|--------------------------------------------------------------------------
|
| receiver_id is ALWAYS taken from the session.
|
| We only return:
|
| - request ID
| - sender ID
| - username
| - profile picture
| - bio
| - status
| - verified state
| - request time
|
| We NEVER return:
|
| - password
| - email
| - IP
| - session information
| - internal account data
|
*/

$sql = "
    SELECT
        cr.id AS request_id,

        cr.sender_id,

        cr.receiver_id,

        cr.status,

        cr.created_at,

        u.username,

        u.profile_pic,

        u.bio,

        u.status AS user_status,

        u.last_seen,

        u.is_verified

    FROM contact_requests cr

    INNER JOIN users u
        ON u.id = cr.sender_id

    WHERE
        cr.receiver_id = ?
        AND cr.status = 'pending'
        AND u.is_active = 1

    ORDER BY
        cr.created_at DESC

    LIMIT ? OFFSET ?
";

/*
|--------------------------------------------------------------------------
| PREPARE
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare($sql);

if (!$stmt) {

    error_log(
        'get_req.php prepare error: ' .
        $conn->error
    );

    jsonResponse(
        false,
        'Unable to load requests.',
        [],
        500
    );
}

/*
|--------------------------------------------------------------------------
| BIND
|--------------------------------------------------------------------------
*/

$stmt->bind_param(
    'iii',
    $currentUserId,
    $limit,
    $offset
);

/*
|--------------------------------------------------------------------------
| EXECUTE
|--------------------------------------------------------------------------
*/

if (!$stmt->execute()) {

    error_log(
        'get_req.php execute error: ' .
        $stmt->error
    );

    $stmt->close();

    jsonResponse(
        false,
        'Unable to load requests.',
        [],
        500
    );
}

/*
|--------------------------------------------------------------------------
| RESULT
|--------------------------------------------------------------------------
*/

$result = $stmt->get_result();

$requests = [];

/*
|--------------------------------------------------------------------------
| BUILD SAFE RESPONSE
|--------------------------------------------------------------------------
*/

while ($row = $result->fetch_assoc()) {

    /*
    |--------------------------------------------------------------------------
    | LAST SEEN PRIVACY
    |--------------------------------------------------------------------------
    */

    $lastSeen = null;

    if (
        $row['user_status'] !== 'online' &&
        !empty($row['last_seen'])
    ) {
        $lastSeen = $row['last_seen'];
    }

    /*
    |--------------------------------------------------------------------------
    | REQUEST OBJECT
    |--------------------------------------------------------------------------
    */

    $requests[] = [

        'request_id' =>
            (int) $row['request_id'],

        'sender' => [

            'id' =>
                (int) $row['sender_id'],

            'username' =>
                $row['username'],

            'profile_pic' =>
                $row['profile_pic'],

            'bio' =>
                $row['bio'],

            'status' =>
                $row['user_status'],

            'last_seen' =>
                $lastSeen,

            'is_verified' =>
                (bool) $row['is_verified']
        ],

        'status' =>
            $row['status'],

        'created_at' =>
            $row['created_at']
    ];
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| RESPONSE
|--------------------------------------------------------------------------
*/

jsonResponse(
    true,
    'Requests loaded successfully.',
    [
        'requests' => $requests,

        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'count' => count($requests),
            'has_more' =>
                count($requests) === $limit
        ]
    ]
);