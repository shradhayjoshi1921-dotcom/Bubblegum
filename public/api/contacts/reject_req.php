<?php
declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../app/bootstrap.php';

/*
|--------------------------------------------------------------------------
| Helper
|--------------------------------------------------------------------------
*/

function response(bool $success, string $message, array $extra = []): never
{
    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message
            ],
            $extra
        ),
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
| Request validation
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    response(false, 'Invalid request method.');
}

$requestId = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT);

if (!$requestId || $requestId <= 0) {
    response(false, 'Invalid request ID.');
}

/*
|--------------------------------------------------------------------------
| Find pending request
|--------------------------------------------------------------------------
|
| The logged-in user MUST be the receiver.
| This prevents someone from rejecting another user's request.
|
*/

$stmt = $conn->prepare("
    SELECT
        id,
        sender_id,
        receiver_id,
        status
    FROM contact_requests
    WHERE id = ?
      AND receiver_id = ?
      AND status = 'pending'
    LIMIT 1
");

if (!$stmt) {
    response(false, 'Failed to prepare request lookup.');
}

$stmt->bind_param(
    'ii',
    $requestId,
    $currentUserId
);

$stmt->execute();

$result = $stmt->get_result();
$request = $result->fetch_assoc();

$stmt->close();

if (!$request) {
    response(false, 'Request not found or already processed.');
}

/*
|--------------------------------------------------------------------------
| Reject request
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    UPDATE contact_requests
    SET
        status = 'rejected',
        updated_at = NOW()
    WHERE id = ?
      AND receiver_id = ?
      AND status = 'pending'
");

if (!$stmt) {
    response(false, 'Failed to prepare rejection.');
}

$stmt->bind_param(
    'ii',
    $requestId,
    $currentUserId
);

$stmt->execute();

if ($stmt->affected_rows !== 1) {
    $stmt->close();

    response(false, 'Request could not be rejected.');
}

$stmt->close();

/*
|--------------------------------------------------------------------------
| Success
|--------------------------------------------------------------------------
*/

response(
    true,
    'Friend request rejected successfully.',
    [
        'request_id' => $requestId,
        'sender_id'  => (int) $request['sender_id']
    ]
);