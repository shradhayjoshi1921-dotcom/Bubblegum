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

$currentUserId = (int) $_SESSION['user_id'];


/*
|--------------------------------------------------------------------------
| REQUEST METHOD
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {

    jsonResponse(
        false,
        'Only GET requests are allowed.',
        [],
        405
    );
}


/*
|--------------------------------------------------------------------------
| VERIFY CURRENT USER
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
        'Failed to verify account.',
        [],
        500
    );
}

$stmt->bind_param(
    'i',
    $currentUserId
);

$stmt->execute();

$result = $stmt->get_result();

$currentUser = $result->fetch_assoc();

$stmt->close();


if (
    !$currentUser ||
    (int) $currentUser['is_active'] !== 1
) {

    jsonResponse(
        false,
        'Your account is inactive.',
        [],
        403
    );
}


/*
|--------------------------------------------------------------------------
| SEARCH
|--------------------------------------------------------------------------
|
| Example:
|
| get_users.php?search=shr
|
*/

$search = isset($_GET['search'])
    ? trim((string) $_GET['search'])
    : '';


/*
|--------------------------------------------------------------------------
| PAGINATION
|--------------------------------------------------------------------------
*/

$page = isset($_GET['page'])
    ? (int) $_GET['page']
    : 1;

$limit = isset($_GET['limit'])
    ? (int) $_GET['limit']
    : 20;


/*
|--------------------------------------------------------------------------
| SANITIZE PAGINATION
|--------------------------------------------------------------------------
*/

if ($page < 1) {
    $page = 1;
}

if ($limit < 1) {
    $limit = 20;
}

if ($limit > 50) {
    $limit = 50;
}

$offset = ($page - 1) * $limit;


/*
|--------------------------------------------------------------------------
| SEARCH LENGTH LIMIT
|--------------------------------------------------------------------------
*/

if (mb_strlen($search) > 50) {

    jsonResponse(
        false,
        'Search query is too long.',
        [],
        400
    );
}


/*
|--------------------------------------------------------------------------
| BUILD SEARCH
|--------------------------------------------------------------------------
*/

$searchPattern = '%' . $search . '%';


/*
|--------------------------------------------------------------------------
| GET TOTAL USER COUNT
|--------------------------------------------------------------------------
*/

if ($search !== '') {

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM users u

        WHERE u.id != ?
          AND u.is_active = 1

          AND (
              u.username LIKE ?
              OR u.bio LIKE ?
          )
    ");

    if (!$stmt) {

        jsonResponse(
            false,
            'Failed to prepare user count.',
            [],
            500
        );
    }

    $stmt->bind_param(
        'iss',
        $currentUserId,
        $searchPattern,
        $searchPattern
    );

} else {

    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM users u

        WHERE u.id != ?
          AND u.is_active = 1
    ");

    if (!$stmt) {

        jsonResponse(
            false,
            'Failed to prepare user count.',
            [],
            500
        );
    }

    $stmt->bind_param(
        'i',
        $currentUserId
    );
}


$stmt->execute();

$countResult = $stmt->get_result();

$countRow = $countResult->fetch_assoc();

$totalUsers = (int) ($countRow['total'] ?? 0);

$stmt->close();


/*
|--------------------------------------------------------------------------
| GET USERS
|--------------------------------------------------------------------------
|
| We deliberately DO NOT return:
|
| - email
| - password
| - session information
| - IP address
| - user agent
|
|--------------------------------------------------------------------------
*/

if ($search !== '') {

    $stmt = $conn->prepare("
        SELECT
            u.id,
            u.username,
            u.profile_pic,
            u.bio,
            u.status,
            u.last_seen,
            u.is_verified,

            CASE
                WHEN c.status = 'accepted'
                THEN 'accepted'

                WHEN c.status = 'pending'
                THEN 'pending'

                WHEN c.status = 'declined'
                THEN 'declined'

                WHEN c.status = 'blocked'
                THEN 'blocked'

                ELSE 'none'
            END AS contact_status

        FROM users u

        LEFT JOIN contacts c
            ON c.user_id = ?
           AND c.contact_user_id = u.id

        WHERE u.id != ?
          AND u.is_active = 1

          AND (
              u.username LIKE ?
              OR u.bio LIKE ?
          )

        ORDER BY
            CASE
                WHEN u.status = 'online'
                THEN 0
                WHEN u.status = 'away'
                THEN 1
                WHEN u.status = 'busy'
                THEN 2
                WHEN u.status = 'offline'
                THEN 3
                ELSE 4
            END,

            u.username ASC

        LIMIT ?
        OFFSET ?
    ");

    if (!$stmt) {

        jsonResponse(
            false,
            'Failed to prepare user query.',
            [],
            500
        );
    }

    $stmt->bind_param(
        'iissii',
        $currentUserId,
        $currentUserId,
        $searchPattern,
        $searchPattern,
        $limit,
        $offset
    );

} else {

    $stmt = $conn->prepare("
        SELECT
            u.id,
            u.username,
            u.profile_pic,
            u.bio,
            u.status,
            u.last_seen,
            u.is_verified,

            CASE
                WHEN c.status = 'accepted'
                THEN 'accepted'

                WHEN c.status = 'pending'
                THEN 'pending'

                WHEN c.status = 'declined'
                THEN 'declined'

                WHEN c.status = 'blocked'
                THEN 'blocked'

                ELSE 'none'
            END AS contact_status

        FROM users u

        LEFT JOIN contacts c
            ON c.user_id = ?
           AND c.contact_user_id = u.id

        WHERE u.id != ?
          AND u.is_active = 1

        ORDER BY
            CASE
                WHEN u.status = 'online'
                THEN 0
                WHEN u.status = 'away'
                THEN 1
                WHEN u.status = 'busy'
                THEN 2
                WHEN u.status = 'offline'
                THEN 3
                ELSE 4
            END,

            u.username ASC

        LIMIT ?
        OFFSET ?
    ");

    if (!$stmt) {

        jsonResponse(
            false,
            'Failed to prepare user query.',
            [],
            500
        );
    }

    $stmt->bind_param(
        'iiii',
        $currentUserId,
        $currentUserId,
        $limit,
        $offset
    );
}


$stmt->execute();

$result = $stmt->get_result();


/*
|--------------------------------------------------------------------------
| BUILD USERS ARRAY
|--------------------------------------------------------------------------
*/

$users = [];

while ($row = $result->fetch_assoc()) {

    $users[] = [
        'id' => (int) $row['id'],

        'username' =>
            (string) $row['username'],

        'profile_pic' =>
            $row['profile_pic'] !== null
                ? (string) $row['profile_pic']
                : null,

        'bio' =>
            $row['bio'] !== null
                ? (string) $row['bio']
                : null,

        'status' =>
            (string) $row['status'],

        'last_seen' =>
            $row['last_seen'] !== null
                ? (string) $row['last_seen']
                : null,

        'is_verified' =>
            (bool) $row['is_verified'],

        'contact_status' =>
            (string) $row['contact_status']
    ];
}

$stmt->close();


/*
|--------------------------------------------------------------------------
| PAGINATION INFORMATION
|--------------------------------------------------------------------------
*/

$totalPages = $limit > 0
    ? (int) ceil($totalUsers / $limit)
    : 0;


/*
|--------------------------------------------------------------------------
| RESPONSE
|--------------------------------------------------------------------------
*/

jsonResponse(
    true,
    'Users retrieved successfully.',
    [
        'users' => $users,

        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total_users' => $totalUsers,
            'total_pages' => $totalPages,
            'has_next_page' =>
                $page < $totalPages
        ]
    ]
);