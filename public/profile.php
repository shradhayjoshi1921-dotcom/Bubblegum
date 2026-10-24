<?php

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../app/bootstrap.php';


/*
|--------------------------------------------------------------------------
| AUTHENTICATION
|--------------------------------------------------------------------------
*/

if (
    !isset($_SESSION['user_id']) ||
    !is_numeric($_SESSION['user_id'])
) {
    header('Location: login.php');
    exit;
}

$userId = (int) $_SESSION['user_id'];


/*
|--------------------------------------------------------------------------
| HELPERS
|--------------------------------------------------------------------------
*/

function e(?string $value): string
{
    return htmlspecialchars(
        $value ?? '',
        ENT_QUOTES,
        'UTF-8'
    );
}

function redirectWithMessage(
    string $type,
    string $message
): never {

    $_SESSION['profile_message'] = [
        'type' => $type,
        'message' => $message
    ];

    header('Location: profile.php');
    exit;
}


/*
|--------------------------------------------------------------------------
| CSRF TOKEN
|--------------------------------------------------------------------------
*/

if (empty($_SESSION['profile_csrf'])) {
    $_SESSION['profile_csrf'] =
        bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['profile_csrf'];


/*
|--------------------------------------------------------------------------
| LOAD USER
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        id,
        username,
        email,
        profile_pic,
        bio,
        status,
        last_seen,
        is_verified,
        is_active,
        created_at,
        updated_at
    FROM users
    WHERE id = ?
    LIMIT 1
");

if (!$stmt) {
    die('Failed to prepare profile query.');
}

$stmt->bind_param(
    'i',
    $userId
);

$stmt->execute();

$result = $stmt->get_result();

$user = $result->fetch_assoc();

$stmt->close();


if (
    !$user ||
    (int) $user['is_active'] !== 1
) {

    session_unset();
    session_destroy();

    header('Location: login.php');
    exit;
}


/*
|--------------------------------------------------------------------------
| LOAD USER SETTINGS
|--------------------------------------------------------------------------
*/

$stmt = $conn->prepare("
    SELECT
        theme,
        notifications_enabled,
        sound_enabled,
        read_receipts_enabled,
        typing_indicator_enabled
    FROM user_settings
    WHERE user_id = ?
    LIMIT 1
");

$settings = null;

if ($stmt) {

    $stmt->bind_param(
        'i',
        $userId
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $settings = $result->fetch_assoc();

    $stmt->close();
}


/*
|--------------------------------------------------------------------------
| CREATE SETTINGS IF MISSING
|--------------------------------------------------------------------------
*/

if (!$settings) {

    $stmt = $conn->prepare("
        INSERT INTO user_settings (
            user_id
        )
        VALUES (?)
    ");

    if ($stmt) {

        $stmt->bind_param(
            'i',
            $userId
        );

        $stmt->execute();

        $stmt->close();
    }

    $settings = [
        'theme' => 'system',
        'notifications_enabled' => 1,
        'sound_enabled' => 1,
        'read_receipts_enabled' => 1,
        'typing_indicator_enabled' => 1
    ];
}


/*
|--------------------------------------------------------------------------
| PROCESS POST
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /*
    |--------------------------------------------------------------------------
    | CSRF
    |--------------------------------------------------------------------------
    */

    $postedToken =
        isset($_POST['csrf_token'])
            ? (string) $_POST['csrf_token']
            : '';

    if (
        !$postedToken ||
        !hash_equals(
            $csrfToken,
            $postedToken
        )
    ) {
        redirectWithMessage(
            'error',
            'Invalid security token. Please try again.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | ACTION
    |--------------------------------------------------------------------------
    */

    $action =
        isset($_POST['action'])
            ? trim((string) $_POST['action'])
            : '';


    /*
    |--------------------------------------------------------------------------
    | UPDATE PROFILE
    |--------------------------------------------------------------------------
    */

    if ($action === 'update_profile') {

        $username =
            trim((string) ($_POST['username'] ?? ''));

        $bio =
            trim((string) ($_POST['bio'] ?? ''));


        /*
        |----------------------------------------------------------------------
        | Username validation
        |----------------------------------------------------------------------
        */

        if ($username === '') {

            redirectWithMessage(
                'error',
                'Username is required.'
            );
        }

        if (
            mb_strlen($username) < 3 ||
            mb_strlen($username) > 50
        ) {

            redirectWithMessage(
                'error',
                'Username must be between 3 and 50 characters.'
            );
        }


        /*
        |----------------------------------------------------------------------
        | Username characters
        |----------------------------------------------------------------------
        */

        if (
            !preg_match(
                '/^[a-zA-Z0-9_.-]+$/',
                $username
            )
        ) {

            redirectWithMessage(
                'error',
                'Username can contain letters, numbers, dots, underscores and hyphens only.'
            );
        }


        /*
        |----------------------------------------------------------------------
        | Bio validation
        |----------------------------------------------------------------------
        */

        if (mb_strlen($bio) > 255) {

            redirectWithMessage(
                'error',
                'Bio cannot exceed 255 characters.'
            );
        }


        /*
        |----------------------------------------------------------------------
        | Check username availability
        |----------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            SELECT id
            FROM users
            WHERE username = ?
              AND id != ?
            LIMIT 1
        ");

        if (!$stmt) {

            redirectWithMessage(
                'error',
                'Unable to check username.'
            );
        }

        $stmt->bind_param(
            'si',
            $username,
            $userId
        );

        $stmt->execute();

        $result = $stmt->get_result();

        $existingUser =
            $result->fetch_assoc();

        $stmt->close();


        if ($existingUser) {

            redirectWithMessage(
                'error',
                'That username is already taken.'
            );
        }


        /*
        |----------------------------------------------------------------------
        | Update
        |----------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            UPDATE users
            SET
                username = ?,
                bio = ?
            WHERE id = ?
            LIMIT 1
        ");

        if (!$stmt) {

            redirectWithMessage(
                'error',
                'Unable to update profile.'
            );
        }

        $stmt->bind_param(
            'ssi',
            $username,
            $bio,
            $userId
        );

        if (!$stmt->execute()) {

            $stmt->close();

            redirectWithMessage(
                'error',
                'Profile update failed.'
            );
        }

        $stmt->close();


        /*
        |----------------------------------------------------------------------
        | Update session username
        |----------------------------------------------------------------------
        */

        $_SESSION['username'] = $username;


        redirectWithMessage(
            'success',
            'Profile updated successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | UPDATE SETTINGS
    |--------------------------------------------------------------------------
    */

    if ($action === 'update_settings') {

        $theme =
            strtolower(
                trim(
                    (string) (
                        $_POST['theme']
                        ?? 'system'
                    )
                )
            );


        if (
            !in_array(
                $theme,
                ['light', 'dark', 'system'],
                true
            )
        ) {

            redirectWithMessage(
                'error',
                'Invalid theme selected.'
            );
        }


        $notificationsEnabled =
            isset($_POST['notifications_enabled'])
                ? 1
                : 0;

        $soundEnabled =
            isset($_POST['sound_enabled'])
                ? 1
                : 0;

        $readReceiptsEnabled =
            isset($_POST['read_receipts_enabled'])
                ? 1
                : 0;

        $typingIndicatorEnabled =
            isset($_POST['typing_indicator_enabled'])
                ? 1
                : 0;


        /*
        |----------------------------------------------------------------------
        | Upsert settings
        |----------------------------------------------------------------------
        */

        $stmt = $conn->prepare("
            INSERT INTO user_settings (
                user_id,
                theme,
                notifications_enabled,
                sound_enabled,
                read_receipts_enabled,
                typing_indicator_enabled
            )
            VALUES (?, ?, ?, ?, ?, ?)

            ON DUPLICATE KEY UPDATE
                theme = VALUES(theme),
                notifications_enabled =
                    VALUES(notifications_enabled),
                sound_enabled =
                    VALUES(sound_enabled),
                read_receipts_enabled =
                    VALUES(read_receipts_enabled),
                typing_indicator_enabled =
                    VALUES(typing_indicator_enabled)
        ");

        if (!$stmt) {

            redirectWithMessage(
                'error',
                'Unable to update settings.'
            );
        }

        $stmt->bind_param(
            'isiiii',
            $userId,
            $theme,
            $notificationsEnabled,
            $soundEnabled,
            $readReceiptsEnabled,
            $typingIndicatorEnabled
        );


        if (!$stmt->execute()) {

            $stmt->close();

            redirectWithMessage(
                'error',
                'Settings update failed.'
            );
        }

        $stmt->close();


        redirectWithMessage(
            'success',
            'Settings saved successfully.'
        );
    }


    /*
    |--------------------------------------------------------------------------
    | UNKNOWN ACTION
    |--------------------------------------------------------------------------
    */

    redirectWithMessage(
        'error',
        'Invalid profile action.'
    );
}


/*
|--------------------------------------------------------------------------
| FLASH MESSAGE
|--------------------------------------------------------------------------
*/

$flash = $_SESSION['profile_message'] ?? null;

unset(
    $_SESSION['profile_message']
);


/*
|--------------------------------------------------------------------------
| PROFILE DISPLAY DATA
|--------------------------------------------------------------------------
*/

$username = (string) $user['username'];

$email = (string) $user['email'];

$bio = (string) ($user['bio'] ?? '');

$profilePic =
    (string) ($user['profile_pic'] ?? '');

$status =
    (string) ($user['status'] ?? 'offline');

$isVerified =
    (int) $user['is_verified'] === 1;

$initial =
    strtoupper(
        substr(
            $username,
            0,
            1
        )
    );


$joinedDate =
    !empty($user['created_at'])
        ? date(
            'd M Y',
            strtotime($user['created_at'])
        )
        : '';


$currentTheme =
    (string) (
        $settings['theme']
        ?? 'system'
    );

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta
    name="viewport"
    content="width=device-width, initial-scale=1.0"
>

<meta
    name="theme-color"
    content="#ff4f9a"
>

<title>
    My Profile — Bubblegum Chat
</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

:root {

    --pink: #ff4f9a;
    --pink-dark: #e83e87;
    --purple: #8b5cf6;

    --bg: #f7f7fb;

    --surface:
        rgba(255,255,255,.78);

    --surface-solid:
        #ffffff;

    --border:
        rgba(20,20,40,.08);

    --text:
        #171722;

    --muted:
        #777784;

    --danger:
        #ef4444;

    --success:
        #16a34a;

    --shadow:
        0 25px 80px
        rgba(30,20,60,.12);
}

body.dark {

    --bg: #101016;

    --surface:
        rgba(25,25,34,.82);

    --surface-solid:
        #191920;

    --border:
        rgba(255,255,255,.08);

    --text:
        #f5f5f7;

    --muted:
        #9b9ba8;

    --shadow:
        0 25px 80px
        rgba(0,0,0,.40);
}

body {

    min-height: 100vh;

    font-family:
        Inter,
        -apple-system,
        BlinkMacSystemFont,
        "Segoe UI",
        sans-serif;

    color: var(--text);

    background:

        radial-gradient(
            circle at 10% 10%,
            rgba(255,79,154,.15),
            transparent 30%
        ),

        radial-gradient(
            circle at 90% 90%,
            rgba(139,92,246,.15),
            transparent 30%
        ),

        var(--bg);
}


/*
|--------------------------------------------------------------------------
| TOP BAR
|--------------------------------------------------------------------------
*/

.topbar {

    width: 100%;

    padding:
        18px 28px;

    display: flex;

    align-items: center;

    justify-content: space-between;
}

.brand {

    display: flex;

    align-items: center;

    gap: 12px;

    text-decoration: none;

    color: var(--text);

    font-weight: 800;

    font-size: 20px;
}

.brand-logo {

    width: 42px;
    height: 42px;

    border-radius: 14px;

    display: flex;

    align-items: center;

    justify-content: center;

    background:
        linear-gradient(
            135deg,
            var(--pink),
            var(--purple)
        );

    color: white;

    box-shadow:
        0 10px 30px
        rgba(255,79,154,.25);
}

.top-actions {

    display: flex;

    gap: 10px;
}

.icon-btn {

    width: 42px;
    height: 42px;

    border: 1px solid var(--border);

    border-radius: 13px;

    background: var(--surface);

    color: var(--text);

    cursor: pointer;

    transition:
        transform .2s ease,
        background .2s ease;
}

.icon-btn:hover {

    transform: translateY(-2px);

    background:
        rgba(255,79,154,.12);
}


/*
|--------------------------------------------------------------------------
| PAGE
|--------------------------------------------------------------------------
*/

.page {

    width: min(
        1050px,
        calc(100% - 32px)
    );

    margin: 15px auto 50px;
}


/*
|--------------------------------------------------------------------------
| PROFILE HERO
|--------------------------------------------------------------------------
*/

.profile-card {

    position: relative;

    overflow: hidden;

    background:
        var(--surface);

    backdrop-filter:
        blur(25px);

    -webkit-backdrop-filter:
        blur(25px);

    border:
        1px solid var(--border);

    border-radius: 30px;

    box-shadow:
        var(--shadow);
}

.profile-cover {

    height: 190px;

    background:
        linear-gradient(
            135deg,
            #ff4f9a,
            #ff77b5 45%,
            #8b5cf6
        );

    position: relative;

    overflow: hidden;
}

.profile-cover::before,
.profile-cover::after {

    content: "";

    position: absolute;

    border-radius: 50%;

    background:
        rgba(255,255,255,.14);
}

.profile-cover::before {

    width: 240px;
    height: 240px;

    right: 8%;

    top: -120px;
}

.profile-cover::after {

    width: 170px;
    height: 170px;

    left: 12%;

    bottom: -100px;
}

.profile-main {

    padding:
        0 38px 34px;

    position: relative;
}

.avatar {

    width: 125px;
    height: 125px;

    border-radius: 50%;

    border:
        6px solid var(--surface-solid);

    background:
        linear-gradient(
            135deg,
            var(--pink),
            var(--purple)
        );

    display: flex;

    align-items: center;

    justify-content: center;

    color: white;

    font-size: 42px;

    font-weight: 800;

    overflow: hidden;

    margin-top: -62px;

    position: relative;

    box-shadow:
        0 15px 35px
        rgba(0,0,0,.16);
}

.avatar img {

    width: 100%;
    height: 100%;

    object-fit: cover;
}

.online-dot {

    width: 18px;
    height: 18px;

    border-radius: 50%;

    background: #22c55e;

    border:
        3px solid var(--surface-solid);

    position: absolute;

    right: 4px;
    bottom: 8px;
}

.profile-heading {

    margin-top: 18px;

    display: flex;

    align-items: flex-start;

    justify-content: space-between;

    gap: 20px;
}

.profile-name {

    font-size: 30px;

    font-weight: 850;

    display: flex;

    align-items: center;

    gap: 9px;
}

.verified {

    color: #3b82f6;

    font-size: 20px;
}

.profile-email {

    color: var(--muted);

    margin-top: 5px;
}

.profile-bio {

    margin-top: 18px;

    max-width: 700px;

    color: var(--muted);

    line-height: 1.65;
}

.profile-meta {

    margin-top: 18px;

    display: flex;

    flex-wrap: wrap;

    gap: 10px;
}

.badge {

    padding:
        8px 13px;

    border-radius: 999px;

    background:
        rgba(255,79,154,.10);

    border:
        1px solid
        rgba(255,79,154,.16);

    font-size: 13px;

    color: var(--text);
}

.badge.online {

    color: #16a34a;

    background:
        rgba(34,197,94,.10);
}


/*
|--------------------------------------------------------------------------
| GRID
|--------------------------------------------------------------------------
*/

.grid {

    margin-top: 22px;

    display: grid;

    grid-template-columns:
        minmax(0, 1fr)
        minmax(0, 1fr);

    gap: 22px;
}

.card {

    background:
        var(--surface);

    backdrop-filter:
        blur(25px);

    -webkit-backdrop-filter:
        blur(25px);

    border:
        1px solid var(--border);

    border-radius: 24px;

    box-shadow:
        var(--shadow);

    padding: 28px;
}

.card h2 {

    font-size: 19px;

    margin-bottom: 6px;
}

.card-subtitle {

    color: var(--muted);

    font-size: 13px;

    margin-bottom: 22px;
}


/*
|--------------------------------------------------------------------------
| FORM
|--------------------------------------------------------------------------
*/

.field {

    margin-bottom: 18px;
}

.field label {

    display: block;

    font-size: 13px;

    font-weight: 700;

    margin-bottom: 8px;
}

.input,
.textarea,
.select {

    width: 100%;

    border:
        1px solid var(--border);

    background:
        rgba(127,127,127,.07);

    color: var(--text);

    border-radius: 14px;

    padding:
        13px 15px;

    outline: none;

    font:
        inherit;

    transition:
        border-color .2s ease,
        box-shadow .2s ease;
}

.input:focus,
.textarea:focus,
.select:focus {

    border-color:
        rgba(255,79,154,.55);

    box-shadow:
        0 0 0 4px
        rgba(255,79,154,.10);
}

.textarea {

    min-height: 105px;

    resize: vertical;
}

.button {

    border: 0;

    border-radius: 14px;

    padding:
        12px 18px;

    font-weight: 750;

    cursor: pointer;

    color: white;

    background:
        linear-gradient(
            135deg,
            var(--pink),
            var(--purple)
        );

    box-shadow:
        0 10px 25px
        rgba(255,79,154,.22);

    transition:
        transform .2s ease,
        box-shadow .2s ease;
}

.button:hover {

    transform: translateY(-2px);

    box-shadow:
        0 14px 30px
        rgba(255,79,154,.30);
}


/*
|--------------------------------------------------------------------------
| SETTINGS
|--------------------------------------------------------------------------
*/

.setting {

    display: flex;

    align-items: center;

    justify-content: space-between;

    gap: 15px;

    padding:
        15px 0;

    border-bottom:
        1px solid var(--border);
}

.setting:last-child {

    border-bottom: 0;
}

.setting-title {

    font-weight: 700;

    font-size: 14px;
}

.setting-description {

    color: var(--muted);

    font-size: 12px;

    margin-top: 3px;
}

.switch {

    position: relative;

    width: 48px;
    height: 28px;

    flex: 0 0 auto;
}

.switch input {

    opacity: 0;

    width: 0;
    height: 0;
}

.slider {

    position: absolute;

    inset: 0;

    cursor: pointer;

    border-radius: 999px;

    background:
        #c9c9d2;

    transition:
        .2s;
}

.slider::before {

    content: "";

    position: absolute;

    width: 22px;
    height: 22px;

    left: 3px;
    top: 3px;

    border-radius: 50%;

    background: white;

    transition:
        .2s;

    box-shadow:
        0 2px 6px
        rgba(0,0,0,.18);
}

.switch input:checked + .slider {

    background:
        var(--pink);
}

.switch input:checked + .slider::before {

    transform:
        translateX(20px);
}


/*
|--------------------------------------------------------------------------
| FLASH
|--------------------------------------------------------------------------
*/

.flash {

    margin-bottom: 18px;

    padding:
        13px 16px;

    border-radius: 14px;

    font-size: 14px;

    font-weight: 650;
}

.flash.success {

    color: var(--success);

    background:
        rgba(22,163,74,.10);

    border:
        1px solid
        rgba(22,163,74,.18);
}

.flash.error {

    color: var(--danger);

    background:
        rgba(239,68,68,.10);

    border:
        1px solid
        rgba(239,68,68,.18);
}


/*
|--------------------------------------------------------------------------
| RESPONSIVE
|--------------------------------------------------------------------------
*/

@media (max-width: 800px) {

    .grid {

        grid-template-columns: 1fr;
    }

    .profile-main {

        padding:
            0 24px 28px;
    }

    .profile-heading {

        flex-direction: column;
    }

    .profile-name {

        font-size: 25px;
    }
}

@media (max-width: 550px) {

    .topbar {

        padding:
            14px 16px;
    }

    .page {

        width:
            calc(100% - 20px);

        margin-top: 5px;
    }

    .profile-cover {

        height: 145px;
    }

    .avatar {

        width: 105px;
        height: 105px;

        margin-top: -52px;

        font-size: 34px;
    }

    .card {

        padding: 21px;
    }

    .profile-main {

        padding:
            0 18px 24px;
    }
}


/*
|--------------------------------------------------------------------------
| REDUCED MOTION
|--------------------------------------------------------------------------
*/

@media (prefers-reduced-motion: reduce) {

    *,
    *::before,
    *::after {

        scroll-behavior: auto !important;

        transition: none !important;
    }
}

</style>

</head>

<body>

<!-- =========================================================
     TOP BAR
========================================================= -->

<header class="topbar">

    <a
        href="chat.php"
        class="brand"
    >

        <span class="brand-logo">
            💬
        </span>

        <span>
            Bubblegum
        </span>

    </a>


    <div class="top-actions">

        <button
            type="button"
            class="icon-btn"
            id="themeBtn"
            title="Toggle theme"
        >
            ◐
        </button>

        <button
            type="button"
            class="icon-btn"
            onclick="window.location.href='chat.php'"
            title="Back to chat"
        >
            ←
        </button>

    </div>

</header>


<!-- =========================================================
     PAGE
========================================================= -->

<main class="page">


    <?php if ($flash): ?>

        <div
            class="flash
                <?= e(
                    $flash['type'] === 'success'
                        ? 'success'
                        : 'error'
                )
                ?>"
        >

            <?= e($flash['message']) ?>

        </div>

    <?php endif; ?>


    <!-- =====================================================
         PROFILE CARD
    ====================================================== -->

    <section class="profile-card">

        <div class="profile-cover"></div>


        <div class="profile-main">

            <div class="avatar">

                <?php if ($profilePic !== ''): ?>

                    <img
                        src="<?= e($profilePic) ?>"
                        alt="Profile picture"
                    >

                <?php else: ?>

                    <?= e($initial) ?>

                <?php endif; ?>


                <?php if ($status === 'online'): ?>

                    <span class="online-dot"></span>

                <?php endif; ?>

            </div>


            <div class="profile-heading">

                <div>

                    <h1 class="profile-name">

                        <?= e($username) ?>

                        <?php if ($isVerified): ?>

                            <span
                                class="verified"
                                title="Verified"
                            >
                                ✓
                            </span>

                        <?php endif; ?>

                    </h1>


                    <div class="profile-email">

                        <?= e($email) ?>

                    </div>

                </div>

            </div>


            <?php if ($bio !== ''): ?>

                <p class="profile-bio">

                    <?= e($bio) ?>

                </p>

            <?php else: ?>

                <p class="profile-bio">

                    No bio yet. Tell people a little
                    about yourself.

                </p>

            <?php endif; ?>


            <div class="profile-meta">

                <span
                    class="badge
                        <?= $status === 'online'
                            ? 'online'
                            : ''
                        ?>"
                >

                    ● <?= e(ucfirst($status)) ?>

                </span>


                <?php if ($joinedDate !== ''): ?>

                    <span class="badge">

                        Joined <?= e($joinedDate) ?>

                    </span>

                <?php endif; ?>

            </div>

        </div>

    </section>


    <!-- =====================================================
         SETTINGS GRID
    ====================================================== -->

    <div class="grid">


        <!-- PROFILE -->
        <section class="card">

            <h2>
                Edit profile
            </h2>

            <p class="card-subtitle">
                Update the information people see.
            </p>


            <form
                method="POST"
                autocomplete="off"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="update_profile"
                >


                <div class="field">

                    <label for="username">
                        Username
                    </label>

                    <input
                        class="input"
                        type="text"
                        id="username"
                        name="username"
                        value="<?= e($username) ?>"
                        maxlength="50"
                        required
                    >

                </div>


                <div class="field">

                    <label for="email">
                        Email
                    </label>

                    <input
                        class="input"
                        type="email"
                        id="email"
                        value="<?= e($email) ?>"
                        disabled
                    >

                </div>


                <div class="field">

                    <label for="bio">
                        Bio
                    </label>

                    <textarea
                        class="textarea"
                        id="bio"
                        name="bio"
                        maxlength="255"
                        placeholder="Tell people about yourself..."
                    ><?= e($bio) ?></textarea>

                </div>


                <button
                    type="submit"
                    class="button"
                >
                    Save profile
                </button>

            </form>

        </section>


        <!-- SETTINGS -->
        <section class="card">

            <h2>
                Preferences
            </h2>

            <p class="card-subtitle">
                Customize your Bubblegum experience.
            </p>


            <form
                method="POST"
                id="settingsForm"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="update_settings"
                >


                <div class="field">

                    <label for="theme">
                        Theme
                    </label>

                    <select
                        class="select"
                        name="theme"
                        id="theme"
                    >

                        <option
                            value="system"
                            <?= $currentTheme === 'system'
                                ? 'selected'
                                : ''
                            ?>
                        >
                            System
                        </option>

                        <option
                            value="light"
                            <?= $currentTheme === 'light'
                                ? 'selected'
                                : ''
                            ?>
                        >
                            Light
                        </option>

                        <option
                            value="dark"
                            <?= $currentTheme === 'dark'
                                ? 'selected'
                                : ''
                            ?>
                        >
                            Dark
                        </option>

                    </select>

                </div>


                <div class="setting">

                    <div>

                        <div class="setting-title">
                            Notifications
                        </div>

                        <div class="setting-description">
                            Receive chat notifications.
                        </div>

                    </div>

                    <label class="switch">

                        <input
                            type="checkbox"
                            name="notifications_enabled"
                            <?= (int)
                                $settings[
                                    'notifications_enabled'
                                ] === 1
                                    ? 'checked'
                                    : ''
                            ?>
                        >

                        <span class="slider"></span>

                    </label>

                </div>


                <div class="setting">

                    <div>

                        <div class="setting-title">
                            Message sounds
                        </div>

                        <div class="setting-description">
                            Play sounds for new messages.
                        </div>

                    </div>

                    <label class="switch">

                        <input
                            type="checkbox"
                            name="sound_enabled"
                            <?= (int)
                                $settings[
                                    'sound_enabled'
                                ] === 1
                                    ? 'checked'
                                    : ''
                            ?>
                        >

                        <span class="slider"></span>

                    </label>

                </div>


                <div class="setting">

                    <div>

                        <div class="setting-title">
                            Read receipts
                        </div>

                        <div class="setting-description">
                            Show message seen status.
                        </div>

                    </div>

                    <label class="switch">

                        <input
                            type="checkbox"
                            name="read_receipts_enabled"
                            <?= (int)
                                $settings[
                                    'read_receipts_enabled'
                                ] === 1
                                    ? 'checked'
                                    : ''
                            ?>
                        >

                        <span class="slider"></span>

                    </label>

                </div>


                <div class="setting">

                    <div>

                        <div class="setting-title">
                            Typing indicator
                        </div>

                        <div class="setting-description">
                            Let others know when you type.
                        </div>

                    </div>

                    <label class="switch">

                        <input
                            type="checkbox"
                            name="typing_indicator_enabled"
                            <?= (int)
                                $settings[
                                    'typing_indicator_enabled'
                                ] === 1
                                    ? 'checked'
                                    : ''
                            ?>
                        >

                        <span class="slider"></span>

                    </label>

                </div>


                <br>


                <button
                    type="submit"
                    class="button"
                >
                    Save preferences
                </button>

            </form>

        </section>

    </div>

</main>


<script>

/*
|--------------------------------------------------------------------------
| THEME
|--------------------------------------------------------------------------
*/

const themeButton =
    document.getElementById('themeBtn');

const savedTheme =
    localStorage.getItem(
        'bubblegum_theme'
    );


function applyTheme(theme) {

    if (theme === 'dark') {

        document.body.classList.add('dark');

        return;
    }

    if (theme === 'light') {

        document.body.classList.remove('dark');

        return;
    }

    const prefersDark =
        window.matchMedia(
            '(prefers-color-scheme: dark)'
        ).matches;

    document.body.classList.toggle(
        'dark',
        prefersDark
    );
}


applyTheme(
    savedTheme || <?= json_encode($currentTheme) ?>
);


if (themeButton) {

    themeButton.addEventListener(
        'click',
        () => {

            const isDark =
                document.body.classList.contains('dark');

            const nextTheme =
                isDark
                    ? 'light'
                    : 'dark';

            document.body.classList.toggle(
                'dark',
                !isDark
            );

            localStorage.setItem(
                'bubblegum_theme',
                nextTheme
            );
        }
    );
}


/*
|--------------------------------------------------------------------------
| SYSTEM THEME CHANGES
|--------------------------------------------------------------------------
*/

const mediaQuery =
    window.matchMedia(
        '(prefers-color-scheme: dark)'
    );

mediaQuery.addEventListener(
    'change',
    () => {

        const saved =
            localStorage.getItem(
                'bubblegum_theme'
            );

        if (!saved) {

            applyTheme('system');
        }
    }
);

</script>

</body>
</html>