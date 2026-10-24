<?php
require_once "config.php";

if (!isset($_GET["file"])) {
    die("No file specified.");
}

$filename = basename($_GET["file"]); // Prevent path traversal
$file_path = UPLOAD_DIR . $filename;

if (!file_exists($file_path)) {
    die("File not found.");
}

/* Allowed file types */
$allowed_extensions = ["jpg", "jpeg", "png", "gif", "webp"];

$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

if (!in_array($extension, $allowed_extensions)) {
    die("Invalid file type.");
}

/* Set headers */
header("Content-Description: File Transfer");
header("Content-Type: application/octet-stream");
header("Content-Disposition: attachment; filename=\"" . $filename . "\"");
header("Content-Length: " . filesize($file_path));

readfile($file_path);
exit;
?>
