<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');

function jsonResponse(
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(false, 'POST method required.', [], 405);
}

$userId = (int)($_SESSION['user_id'] ?? 0);

if ($userId <= 0) {
    jsonResponse(false, 'Not authenticated.', [], 401);
}

$conversationId =
    (int)($_POST['conversation_id'] ?? 0);

$caption =
    trim((string)($_POST['message'] ?? ''));

if ($conversationId <= 0) {
    jsonResponse(false, 'Invalid conversation.', [], 400);
}

if (mb_strlen($caption) > 5000) {
    jsonResponse(false, 'Caption is too long.', [], 422);
}

if (
    !isset($_FILES['attachment']) ||
    !is_array($_FILES['attachment'])
) {
    jsonResponse(false, 'No attachment selected.', [], 400);
}

$file = $_FILES['attachment'];

if (
    !isset($file['error']) ||
    $file['error'] !== UPLOAD_ERR_OK
) {
    $errorMap = [
        UPLOAD_ERR_INI_SIZE =>
            'The file is larger than the server upload limit.',
        UPLOAD_ERR_FORM_SIZE =>
            'The file is too large.',
        UPLOAD_ERR_PARTIAL =>
            'The file upload was interrupted.',
        UPLOAD_ERR_NO_FILE =>
            'No file was selected.',
        UPLOAD_ERR_NO_TMP_DIR =>
            'Server upload directory is missing.',
        UPLOAD_ERR_CANT_WRITE =>
            'The server could not save the file.',
        UPLOAD_ERR_EXTENSION =>
            'The server blocked the upload.'
    ];

    $errorCode =
        (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);

    jsonResponse(
        false,
        $errorMap[$errorCode] ?? 'File upload failed.',
        [],
        422
    );
}

$maxSize = 10 * 1024 * 1024; // 10 MB

$fileSize =
    (int)($file['size'] ?? 0);

if ($fileSize <= 0) {
    jsonResponse(false, 'The selected file is empty.', [], 422);
}

if ($fileSize > $maxSize) {
    jsonResponse(false, 'Maximum attachment size is 10 MB.', [], 422);
}

$tmpName =
    (string)($file['tmp_name'] ?? '');

$originalName =
    basename((string)($file['name'] ?? 'attachment'));

if ($tmpName === '' || !is_uploaded_file($tmpName)) {
    jsonResponse(false, 'Invalid uploaded file.', [], 422);
}

$finfo = new finfo(FILEINFO_MIME_TYPE);

$mimeType =
    strtolower(
        (string)$finfo->file($tmpName)
    );

$allowedMimes = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'image/bmp' => 'bmp',

    'application/pdf' => 'pdf',

    'text/plain' => 'txt',
    'text/csv' => 'csv',

    'application/msword' => 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',

    'application/vnd.ms-excel' => 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',

    'application/zip' => 'zip',
    'application/x-rar-compressed' => 'rar',
    'application/vnd.rar' => 'rar',
    'application/x-7z-compressed' => '7z',

    'audio/mpeg' => 'mp3',
    'audio/wav' => 'wav',
    'audio/ogg' => 'ogg',
    'audio/webm' => 'webm',

    'video/mp4' => 'mp4',
    'video/webm' => 'webm',
    'video/quicktime' => 'mov'
];

if (!isset($allowedMimes[$mimeType])) {
    jsonResponse(
        false,
        'This file type is not supported.',
        ['mime_type' => $mimeType],
        415
    );
}

$extension =
    $allowedMimes[$mimeType];

if ($extension === 'jpg') {
    $extension = 'jpg';
}

$uploadDirectory =
    __DIR__ . DIRECTORY_SEPARATOR .
    'uploads' . DIRECTORY_SEPARATOR .
    'chat_attachments';

if (
    !is_dir($uploadDirectory) &&
    !mkdir($uploadDirectory, 0755, true) &&
    !is_dir($uploadDirectory)
) {
    jsonResponse(
        false,
        'Could not create attachment directory.',
        [],
        500
    );
}

$storedName =
    bin2hex(random_bytes(20)) .
    '.' .
    $extension;

$destination =
    $uploadDirectory .
    DIRECTORY_SEPARATOR .
    $storedName;

if (!move_uploaded_file($tmpName, $destination)) {
    jsonResponse(
        false,
        'Could not save attachment.',
        [],
        500
    );
}

$filePath =
    'uploads/chat_attachments/' .
    $storedName;

$messageType =
    str_starts_with($mimeType, 'image/')
        ? 'image'
        : 'file';

/*
|--------------------------------------------------------------------------
| Verify active conversation membership
|--------------------------------------------------------------------------
*/
$stmt = $conn->prepare("
    SELECT cm.id
    FROM conversation_members cm
    INNER JOIN conversations c
        ON c.id = cm.conversation_id
    WHERE cm.conversation_id = ?
      AND cm.user_id = ?
      AND cm.left_at IS NULL
    LIMIT 1
");

if (!$stmt) {
    @unlink($destination);
    jsonResponse(false, 'Database error.', [], 500);
}

$stmt->bind_param(
    'ii',
    $conversationId,
    $userId
);

$stmt->execute();

$membership =
    $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$membership) {
    @unlink($destination);
    jsonResponse(
        false,
        'You are not a member of this conversation.',
        [],
        403
    );
}

try {

    $conn->begin_transaction();

    /*
     * Store optional caption in messages.message.
     * For attachment-only messages this is NULL.
     */
    $messageValue =
        $caption !== ''
            ? $caption
            : null;

    $stmt = $conn->prepare("
        INSERT INTO messages
            (
                conversation_id,
                sender_id,
                reply_to_message_id,
                message_type,
                message,
                is_edited,
                is_deleted,
                created_at
            )
        VALUES
            (?, ?, NULL, ?, ?, 0, 0, NOW())
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare message insert.'
        );
    }

    $stmt->bind_param(
        'iiss',
        $conversationId,
        $userId,
        $messageType,
        $messageValue
    );

    if (!$stmt->execute()) {
        $stmt->close();

        throw new RuntimeException(
            'Could not create attachment message.'
        );
    }

    $messageId =
        (int)$conn->insert_id;

    $stmt->close();

    $stmt = $conn->prepare("
        INSERT INTO message_attachments
            (
                message_id,
                original_name,
                stored_name,
                file_path,
                mime_type,
                file_extension,
                file_size,
                created_at
            )
        VALUES
            (?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Could not prepare attachment insert.'
        );
    }

    $stmt->bind_param(
        'isssssi',
        $messageId,
        $originalName,
        $storedName,
        $filePath,
        $mimeType,
        $extension,
        $fileSize
    );

    if (!$stmt->execute()) {
        $stmt->close();

        throw new RuntimeException(
            'Could not save attachment metadata.'
        );
    }

    $attachmentId =
        (int)$conn->insert_id;

    $stmt->close();

    $stmt = $conn->prepare("
        UPDATE conversations
        SET
            last_message_id = ?,
            last_message_at = NOW(),
            updated_at = NOW()
        WHERE id = ?
    ");

    if (!$stmt) {
        throw new RuntimeException(
            'Could not update conversation.'
        );
    }

    $stmt->bind_param(
        'ii',
        $messageId,
        $conversationId
    );

    if (!$stmt->execute()) {
        $stmt->close();

        throw new RuntimeException(
            'Could not update conversation.'
        );
    }

    $stmt->close();

    $conn->commit();

    jsonResponse(
        true,
        'Attachment sent.',
        [
            'message_id' => $messageId,
            'message_data' => [
                'id' => $messageId,
                'conversation_id' => $conversationId,
                'sender_id' => $userId,
                'message_type' => $messageType,
                'message' => $messageValue,
                'is_deleted' => 0,
                'created_at' => date('Y-m-d H:i:s'),
                'attachments' => [
                    [
                        'id' => $attachmentId,
                        'original_name' => $originalName,
                        'stored_name' => $storedName,
                        'file_path' => $filePath,
                        'mime_type' => $mimeType,
                        'file_extension' => $extension,
                        'file_size' => $fileSize
                    ]
                ]
            ]
        ]
    );

} catch (Throwable $e) {

    $conn->rollback();

    @unlink($destination);

    error_log(
        'send_attachment.php: ' .
        $e->getMessage()
    );

    jsonResponse(
        false,
        'Could not send attachment.',
        [],
        500
    );
}
?>
