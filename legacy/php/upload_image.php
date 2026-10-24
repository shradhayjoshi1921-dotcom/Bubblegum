<?php
session_start();
require_once "db.php";

header("Content-Type: application/json");

if (!isset($_SESSION["user_id"])) {
    echo json_encode(["success" => false, "error" => "Not logged in"]);
    exit();
}

if (!isset($_FILES["image"])) {
    echo json_encode(["success" => false, "error" => "No file uploaded"]);
    exit();
}

$user_id = $_SESSION["user_id"];
$file = $_FILES["image"];

$allowed_types = ["image/jpeg", "image/png", "image/gif", "image/webp"];
$max_size = 2 * 1024 * 1024; // 2MB

if (!in_array($file["type"], $allowed_types)) {
    echo json_encode(["success" => false, "error" => "Invalid file type"]);
    exit();
}

if ($file["size"] > $max_size) {
    echo json_encode(["success" => false, "error" => "File too large"]);
    exit();
}

$extension = pathinfo($file["name"], PATHINFO_EXTENSION);
$new_name = uniqid("img_", true) . "." . $extension;
$upload_path = "uploads/" . $new_name;

if (!move_uploaded_file($file["tmp_name"], $upload_path)) {
    echo json_encode(["success" => false, "error" => "Upload failed"]);
    exit();
}

/* Save image message in database */
$stmt = $conn->prepare("INSERT INTO messages (sender_id, image, created_at) VALUES (?, ?, NOW())");
$stmt->bind_param("is", $user_id, $new_name);
$stmt->execute();

echo json_encode(["success" => true, "image" => $new_name]);
?>
