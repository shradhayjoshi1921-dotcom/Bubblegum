<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Presence Heartbeat
|--------------------------------------------------------------------------
|
| Lightweight endpoint hit periodically by the chat UI while a user has
| the application open. It keeps the user's last activity fresh so the
| presence helpers can distinguish an actually-online user from a stale
| "online" row.
|
| The client expects an "AUTH_REQUIRED" code when the session is gone so
| it can redirect back to the login page.
|
*/

session_start();

require_once __DIR__ . '/../../../app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function presenceResponse(bool $success, array $extra = [], int $statusCode = 200): never
{
    http_response_code($statusCode);

    echo json_encode(
        array_merge(
            ['success' => $success],
            $extra
        ),
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

$userId = (int)($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    presenceResponse(
        false,
        [
            'code' => 'AUTH_REQUIRED',
            'message' => 'Authentication required.'
        ],
        401
    );
}

/*
|--------------------------------------------------------------------------
| METHOD
|--------------------------------------------------------------------------
*/

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    presenceResponse(
        false,
        ['message' => 'Method not allowed.'],
        405
    );
}

/*
|--------------------------------------------------------------------------
| REFRESH PRESENCE
|--------------------------------------------------------------------------
|
| A heartbeat means the user is actively connected. Keep status "online"
| and push last_seen to the current time. The chat UI treats a user as
| online only while this timestamp stays within the recent-activity window.
|
*/

$stmt = $conn->prepare("
    UPDATE users
    SET status = 'online',
        last_seen = NOW()
    WHERE id = ?
    LIMIT 1
");

if (!$stmt) {
    presenceResponse(
        false,
        ['message' => 'Server error.'],
        500
    );
}

$stmt->bind_param('i', $userId);

if (!$stmt->execute()) {
    $stmt->close();

    presenceResponse(
        false,
        ['message' => 'Could not update presence.'],
        500
    );
}

$stmt->close();

presenceResponse(
    true,
    [
        'message' => 'Presence updated.',
        'user_id' => $userId,
        'status' => 'online',
        'last_seen' => date('Y-m-d H:i:s')
    ]
);
