<?php
session_start();
require_once __DIR__ . '/../app/bootstrap.php';

if (!isset($_SESSION["user_id"])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION["user_id"];
$username = $_SESSION["username"];

$stmt = $conn->prepare("SELECT profile_pic, status, last_seen FROM users WHERE id = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();
$user = $result->fetch_assoc();

$profile_pic = $user["profile_pic"] ?? "default.png";
$status = $user["status"];
$last_seen = $user["last_seen"];
?>

<!DOCTYPE html>
<html lang="en" class="light">
<head>
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
    <title>Home - Bubblegum Chat</title>
    <link rel="stylesheet" href="assets/css/style.css">
<link rel="stylesheet" href="assets/css/logicbloom.css">
</head>
<body class="lb-page lb-page-home">

<div class="home-container">

    <div class="home-card">

        <h2>Welcome back, <?php echo htmlspecialchars($username); ?></h2>

        <img src="uploads/<?php echo $profile_pic; ?>" class="profile-img" alt="Your profile picture">

        <p class="status-text">
            Status:
            <?php if ($status === "online"): ?>
                <span class="online-dot"></span> Online
            <?php else: ?>
                <span class="offline-dot"></span> Offline <br>
                <small>Last seen: <?php echo $last_seen; ?></small>
            <?php endif; ?>
        </p>

        <div class="home-buttons">
            <a href="chat.php" class="btn-primary">Go to Chat</a>
            <a href="profile.php" class="btn-secondary">Edit Profile</a>
            <a href="logout.php" class="btn-danger">Logout</a>
        </div>

    </div>

</div>

<?php if (!empty($_SESSION['user_id'])) { require __DIR__ . '/../app/views/dock.php'; } ?>
</body>
</html>
