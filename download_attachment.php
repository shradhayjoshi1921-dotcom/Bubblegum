<?php

declare(strict_types=1);

session_start();

require_once __DIR__ . '/db.php';

$userId = (int)($_SESSION['user_id'] ?? 0);
$attachmentId = (int)($_GET['id'] ?? 0);
$forceDownload = isset($_GET['download']) && $_GET['download'] === '1';

if ($userId <= 0 || $attachmentId <= 0) {
    http_response_code(403);
    exit('Access denied.');
}

/*
|--------------------------------------------------------------------------
| GET ATTACHMENT
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        a.original_name,
        a.stored_name,
        a.file_path,
        a.mime_type,
        a.file_size
    FROM message_attachments a

    INNER JOIN messages m
        ON m.id = a.message_id

    INNER JOIN conversation_members cm
        ON cm.conversation_id = m.conversation_id
       AND cm.user_id = ?
       AND cm.left_at IS NULL

    WHERE a.id = ?

    LIMIT 1
");

if (!$stmt) {
    http_response_code(500);
    exit('Database error.');
}

$stmt->bind_param(
    'ii',
    $userId,
    $attachmentId
);

$stmt->execute();

$file = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$file) {
    http_response_code(404);
    exit('Attachment not found.');
}

/*
|--------------------------------------------------------------------------
| SECURE FILE PATH
|--------------------------------------------------------------------------
*/

$relative = ltrim(
    str_replace(
        ['/', '\\'],
        DIRECTORY_SEPARATOR,
        (string)$file['file_path']
    ),
    DIRECTORY_SEPARATOR
);

$fullPath = realpath(
    __DIR__ .
    DIRECTORY_SEPARATOR .
    $relative
);

$uploadRoot = realpath(
    __DIR__ .
    DIRECTORY_SEPARATOR .
    'uploads' .
    DIRECTORY_SEPARATOR .
    'chat_attachments'
);

if (
    !$fullPath ||
    !$uploadRoot ||
    !str_starts_with(
        $fullPath,
        $uploadRoot . DIRECTORY_SEPARATOR
    ) ||
    !is_file($fullPath)
) {
    http_response_code(404);
    exit('File not found.');
}

/*
|--------------------------------------------------------------------------
| FILE INFORMATION
|--------------------------------------------------------------------------
*/

$mime = (string)(
    $file['mime_type']
    ?? 'application/octet-stream'
);

$downloadName = basename(
    (string)$file['original_name']
);

$fileSize = filesize($fullPath);

if ($fileSize === false) {
    http_response_code(500);
    exit('Unable to read file.');
}

/*
|--------------------------------------------------------------------------
| HEADERS
|--------------------------------------------------------------------------
*/

header('Content-Type: ' . $mime);

header(
    'Content-Length: ' .
    (string)$fileSize
);

header('X-Content-Type-Options: nosniff');

header(
    'Cache-Control: private, max-age=3600'
);

/*
|--------------------------------------------------------------------------
| INLINE OR DOWNLOAD
|--------------------------------------------------------------------------
*/

$safeName = str_replace(
    ['"', "\r", "\n"],
    '',
    $downloadName
);

if ($forceDownload) {

    header(
        'Content-Disposition: attachment; filename="' .
        $safeName .
        '"'
    );

} else {

    header(
        'Content-Disposition: inline; filename="' .
        $safeName .
        '"'
    );
}

/*
|--------------------------------------------------------------------------
| OUTPUT FILE
|--------------------------------------------------------------------------
*/

readfile($fullPath);

exit;