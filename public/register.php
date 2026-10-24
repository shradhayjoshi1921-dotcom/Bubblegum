<?php
declare(strict_types=1);

/*
 * Bubblegum Chat — Register
 * Compatible with the Bubblegum Chat v2 database.
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../app/bootstrap.php';

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function clientIp(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function userAgent(): string
{
    return substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500);
}

function deviceName(): string
{
    $ua = strtolower(userAgent());

    if (str_contains($ua, 'iphone')) return 'iPhone';
    if (str_contains($ua, 'ipad')) return 'iPad';
    if (str_contains($ua, 'android')) return 'Android';
    if (str_contains($ua, 'windows')) return 'Windows';
    if (str_contains($ua, 'mac os')) return 'Mac';
    if (str_contains($ua, 'linux')) return 'Linux';

    return 'Unknown device';
}

if (!empty($_SESSION['user_id'])) {
    header('Location: chat.php');
    exit;
}

if (empty($_SESSION['register_csrf'])) {
    $_SESSION['register_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['register_csrf'];
$errors = [];

$oldUsername = '';
$oldEmail = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');

    if (
        $submittedToken === '' ||
        !hash_equals((string)$_SESSION['register_csrf'], $submittedToken)
    ) {
        $errors[] = 'Your session expired. Please refresh the page and try again.';
    }

    $oldUsername = trim((string)($_POST['username'] ?? ''));
    $oldEmail = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');

    if ($oldUsername === '') {
        $errors[] = 'Username is required.';
    } elseif (!preg_match('/^[A-Za-z0-9_]{3,50}$/', $oldUsername)) {
        $errors[] = 'Username must be 3–50 characters and use only letters, numbers, and underscores.';
    }

    if ($oldEmail === '') {
        $errors[] = 'Email address is required.';
    } elseif (!filter_var($oldEmail, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    } elseif (strlen($oldEmail) > 150) {
        $errors[] = 'Email address is too long.';
    }

    if ($password === '') {
        $errors[] = 'Password is required.';
    } elseif (strlen($password) < 8) {
        $errors[] = 'Password must contain at least 8 characters.';
    } elseif (strlen($password) > 72) {
        $errors[] = 'Password is too long.';
    }

    if ($confirmPassword === '') {
        $errors[] = 'Please confirm your password.';
    } elseif (!hash_equals($password, $confirmPassword)) {
        $errors[] = 'Passwords do not match.';
    }

    if (!$errors) {
        $check = $conn->prepare(
            'SELECT id, username, email
             FROM users
             WHERE username = ? OR email = ?
             LIMIT 2'
        );

        if (!$check) {
            $errors[] = 'Unable to validate the account right now.';
        } else {
            $check->bind_param('ss', $oldUsername, $oldEmail);
            $check->execute();
            $result = $check->get_result();

            while ($existing = $result->fetch_assoc()) {
                if (strcasecmp((string)$existing['username'], $oldUsername) === 0) {
                    $errors[] = 'That username is already taken.';
                }

                if (strcasecmp((string)$existing['email'], $oldEmail) === 0) {
                    $errors[] = 'An account with that email already exists.';
                }
            }

            $check->close();
        }
    }

    if (!$errors) {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        if ($passwordHash === false) {
            $errors[] = 'Unable to secure your password. Please try again.';
        } else {
            $conn->begin_transaction();

            try {
                $insertUser = $conn->prepare(
                    'INSERT INTO users
                        (username, email, password, status, last_seen, is_verified, is_active, is_admin)
                     VALUES
                        (?, ?, ?, "online", NOW(), 0, 1, 0)'
                );

                if (!$insertUser) {
                    throw new RuntimeException('Could not prepare user creation.');
                }

                $insertUser->bind_param(
                    'sss',
                    $oldUsername,
                    $oldEmail,
                    $passwordHash
                );
                $insertUser->execute();

                $userId = (int)$conn->insert_id;
                $insertUser->close();

                $settings = $conn->prepare(
                    'INSERT INTO user_settings
                        (user_id, theme, notifications_enabled, sound_enabled,
                         read_receipts_enabled, typing_indicator_enabled)
                     VALUES
                        (?, "system", 1, 1, 1, 1)'
                );

                if (!$settings) {
                    throw new RuntimeException('Could not prepare user settings.');
                }

                $settings->bind_param('i', $userId);
                $settings->execute();
                $settings->close();

                $activity = $conn->prepare(
                    'INSERT INTO login_activity
                        (user_id, email_attempted, event_type, ip_address, user_agent)
                     VALUES
                        (?, ?, "login_success", ?, ?)'
                );

                if (!$activity) {
                    throw new RuntimeException('Could not prepare login activity.');
                }

                $ip = clientIp();
                $ua = userAgent();

                $activity->bind_param(
                    'isss',
                    $userId,
                    $oldEmail,
                    $ip,
                    $ua
                );
                $activity->execute();
                $activity->close();

                session_regenerate_id(true);

                $_SESSION['user_id'] = $userId;
                $_SESSION['username'] = $oldUsername;
                $_SESSION['email'] = $oldEmail;
                $_SESSION['registered_at'] = time();

                $sessionTokenHash = hash(
                    'sha256',
                    session_id()
                );

                $expiresAt = date(
                    'Y-m-d H:i:s',
                    time() + (60 * 60 * 24 * 30)
                );

                $sessionInsert = $conn->prepare(
                    'INSERT INTO user_sessions
                        (user_id, session_token_hash, ip_address, user_agent,
                         device_name, last_activity, expires_at)
                     VALUES
                        (?, ?, ?, ?, ?, NOW(), ?)'
                );

                if (!$sessionInsert) {
                    throw new RuntimeException('Could not prepare application session.');
                }

                $device = deviceName();

                $sessionInsert->bind_param(
                    'isssss',
                    $userId,
                    $sessionTokenHash,
                    $ip,
                    $ua,
                    $device,
                    $expiresAt
                );
                $sessionInsert->execute();
                $sessionInsert->close();

                $conn->commit();

                unset($_SESSION['register_csrf']);

                header('Location: chat.php');
                exit;
            } catch (Throwable $exception) {
                $conn->rollback();

                error_log(
                    'Bubblegum registration error: ' .
                    $exception->getMessage()
                );

                $errors[] = 'We could not create your account. Please try again.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#050505">
<meta name="description" content="Create your Bubblegum Chat account.">
<title>Create account — Bubblegum Chat</title>

<style>
:root{
    color-scheme:dark;
    --bg:#050505;
    --bg-soft:#0a0a0c;
    --surface:rgba(16,16,19,.78);
    --surface-solid:#111114;
    --surface-2:#17171b;
    --text:#f7f7fa;
    --muted:#9b9ba5;
    --muted-2:#6f6f78;
    --border:rgba(255,255,255,.10);
    --border-strong:rgba(255,255,255,.16);
    --pink:#ff4da6;
    --pink-2:#ff79bd;
    --pink-soft:rgba(255,77,166,.11);
    --shadow:0 30px 90px rgba(0,0,0,.46);
    --ease:cubic-bezier(.22,1,.36,1);
}

html.light{
    color-scheme:light;
    --bg:#f5f5f3;
    --bg-soft:#ffffff;
    --surface:rgba(255,255,255,.78);
    --surface-solid:#ffffff;
    --surface-2:#f0f0f2;
    --text:#111114;
    --muted:#686871;
    --muted-2:#8b8b93;
    --border:rgba(0,0,0,.09);
    --border-strong:rgba(0,0,0,.15);
    --pink:#e83d91;
    --pink-2:#f15aa4;
    --pink-soft:rgba(232,61,145,.09);
    --shadow:0 30px 80px rgba(0,0,0,.12);
}

*{box-sizing:border-box}

html{
    min-height:100%;
    background:var(--bg);
    transition:background .45s var(--ease),color .45s var(--ease);
}

body{
    min-height:100vh;
    margin:0;
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
    color:var(--text);
    background:
        radial-gradient(circle at 18% 15%,var(--pink-soft),transparent 28rem),
        radial-gradient(circle at 84% 84%,rgba(255,255,255,.035),transparent 25rem),
        var(--bg);
    overflow-x:hidden;
}

button,input{font:inherit}

a{
    color:inherit;
    text-decoration:none;
}

button{
    border:0;
}

.page{
    min-height:100vh;
    display:grid;
    grid-template-columns:minmax(0,1fr) minmax(380px,560px) minmax(0,1fr);
    align-items:center;
    gap:30px;
    padding:30px;
    position:relative;
}

.ambient{
    position:fixed;
    inset:0;
    pointer-events:none;
    overflow:hidden;
}

.ambient::before,
.ambient::after{
    content:"";
    position:absolute;
    width:420px;
    height:420px;
    border-radius:50%;
    filter:blur(90px);
    opacity:.13;
    background:var(--pink);
}

.ambient::before{
    left:-180px;
    top:8%;
}

.ambient::after{
    right:-180px;
    bottom:4%;
    opacity:.07;
}

.side{
    display:flex;
    align-items:center;
    justify-content:center;
    position:relative;
    z-index:1;
}

.side-card{
    max-width:250px;
    opacity:.82;
}

.side-card .mark{
    width:42px;
    height:42px;
    display:grid;
    place-items:center;
    border-radius:14px;
    margin-bottom:20px;
    background:linear-gradient(145deg,var(--pink),var(--pink-2));
    color:#fff;
    font-weight:900;
    box-shadow:0 16px 40px rgba(255,77,166,.18);
}

.side-card h2{
    margin:0 0 10px;
    font-size:22px;
    letter-spacing:-.03em;
}

.side-card p{
    margin:0;
    color:var(--muted);
    line-height:1.65;
    font-size:14px;
}

.panel{
    width:100%;
    position:relative;
    z-index:2;
    padding:34px;
    border:1px solid var(--border);
    border-radius:30px;
    background:
        linear-gradient(145deg,rgba(255,255,255,.055),transparent 45%),
        var(--surface);
    box-shadow:var(--shadow);
    backdrop-filter:blur(28px) saturate(135%);
    -webkit-backdrop-filter:blur(28px) saturate(135%);
    overflow:hidden;
    animation:panelIn .8s var(--ease) both;
}

.panel::before{
    content:"";
    position:absolute;
    inset:1px;
    border-radius:29px;
    pointer-events:none;
    background:
        linear-gradient(115deg,rgba(255,255,255,.10),transparent 22%,transparent 72%,rgba(255,77,166,.035));
    opacity:.75;
}

.panel::after{
    content:"";
    position:absolute;
    width:180px;
    height:180px;
    right:-90px;
    top:-90px;
    border-radius:50%;
    background:var(--pink);
    filter:blur(80px);
    opacity:.08;
    pointer-events:none;
}

@keyframes panelIn{
    from{opacity:0;transform:translateY(22px) scale(.985)}
    to{opacity:1;transform:none}
}

.top{
    position:relative;
    z-index:1;
    display:flex;
    align-items:center;
    justify-content:space-between;
    margin-bottom:32px;
}

.brand{
    display:flex;
    align-items:center;
    gap:11px;
    font-weight:800;
    letter-spacing:-.03em;
}

.brand-dot{
    width:31px;
    height:31px;
    border-radius:10px;
    display:grid;
    place-items:center;
    color:#fff;
    font-size:13px;
    background:linear-gradient(145deg,var(--pink),var(--pink-2));
    box-shadow:0 10px 28px rgba(255,77,166,.20);
}

.theme{
    width:39px;
    height:39px;
    border:1px solid var(--border);
    border-radius:50%;
    color:var(--text);
    background:rgba(255,255,255,.035);
    cursor:pointer;
    display:grid;
    place-items:center;
    transition:transform .3s var(--ease),border-color .3s,background .3s;
}

.theme:hover{
    transform:translateY(-2px) rotate(8deg);
    border-color:var(--border-strong);
    background:rgba(255,255,255,.075);
}

.heading{
    position:relative;
    z-index:1;
    margin-bottom:25px;
}

.eyebrow{
    display:inline-flex;
    align-items:center;
    gap:8px;
    margin-bottom:13px;
    color:var(--muted);
    font-size:12px;
    font-weight:700;
    letter-spacing:.13em;
    text-transform:uppercase;
}

.live{
    width:7px;
    height:7px;
    border-radius:50%;
    background:var(--pink);
    box-shadow:0 0 0 5px var(--pink-soft),0 0 18px var(--pink);
}

h1{
    margin:0;
    font-size:clamp(35px,5vw,52px);
    line-height:.98;
    letter-spacing:-.055em;
}

h1 span{
    background:linear-gradient(110deg,var(--text) 20%,var(--pink-2) 70%,var(--pink));
    -webkit-background-clip:text;
    background-clip:text;
    color:transparent;
}

.subtitle{
    margin:16px 0 0;
    max-width:440px;
    color:var(--muted);
    font-size:15px;
    line-height:1.65;
}

.errors{
    position:relative;
    z-index:1;
    margin:0 0 20px;
    padding:13px 15px;
    border:1px solid rgba(255,90,110,.22);
    border-radius:15px;
    background:rgba(255,70,90,.07);
    color:#ffb7c0;
    font-size:13px;
    line-height:1.55;
}

html.light .errors{
    color:#b4233c;
}

.errors div + div{
    margin-top:5px;
}

.form{
    position:relative;
    z-index:1;
}

.field{
    margin-bottom:16px;
}

label{
    display:block;
    margin:0 0 8px 3px;
    color:var(--muted);
    font-size:12px;
    font-weight:700;
}

.input-wrap{
    position:relative;
}

input{
    width:100%;
    height:54px;
    padding:0 48px 0 16px;
    border:1px solid var(--border);
    border-radius:16px;
    outline:none;
    color:var(--text);
    background:rgba(255,255,255,.035);
    transition:
        border-color .25s,
        box-shadow .25s,
        background .25s,
        transform .25s var(--ease);
}

html.light input{
    background:rgba(0,0,0,.025);
}

input::placeholder{
    color:var(--muted-2);
}

input:focus{
    border-color:rgba(255,77,166,.48);
    background:rgba(255,255,255,.055);
    box-shadow:0 0 0 4px var(--pink-soft),0 10px 30px rgba(0,0,0,.08);
    transform:translateY(-1px);
}

.toggle-password{
    position:absolute;
    right:7px;
    top:7px;
    width:40px;
    height:40px;
    border-radius:12px;
    cursor:pointer;
    color:var(--muted);
    background:transparent;
    transition:background .2s,color .2s;
}

.toggle-password:hover{
    color:var(--text);
    background:rgba(255,255,255,.06);
}

.password-note{
    margin:7px 2px 0;
    color:var(--muted-2);
    font-size:11px;
}

.submit{
    width:100%;
    height:55px;
    margin-top:5px;
    border-radius:17px;
    color:#fff;
    background:linear-gradient(110deg,var(--pink),var(--pink-2));
    box-shadow:
        0 16px 36px rgba(255,77,166,.18),
        inset 0 1px 0 rgba(255,255,255,.28);
    font-weight:800;
    cursor:pointer;
    position:relative;
    overflow:hidden;
    transition:
        transform .3s var(--ease),
        box-shadow .3s var(--ease);
}

.submit::before{
    content:"";
    position:absolute;
    inset:-80% 35%;
    transform:rotate(18deg);
    background:linear-gradient(90deg,transparent,rgba(255,255,255,.34),transparent);
    transition:transform .8s var(--ease);
}

.submit:hover{
    transform:translateY(-3px);
    box-shadow:
        0 22px 45px rgba(255,77,166,.24),
        inset 0 1px 0 rgba(255,255,255,.32);
}

.submit:hover::before{
    transform:translateX(280%) rotate(18deg);
}

.submit:active{
    transform:translateY(-1px);
}

.bottom{
    position:relative;
    z-index:1;
    margin-top:22px;
    text-align:center;
    color:var(--muted);
    font-size:13px;
}

.bottom a{
    color:var(--text);
    font-weight:750;
    border-bottom:1px solid rgba(255,77,166,.55);
    padding-bottom:2px;
}

.bottom a:hover{
    color:var(--pink-2);
}

.security{
    position:relative;
    z-index:1;
    display:flex;
    justify-content:center;
    gap:16px;
    flex-wrap:wrap;
    margin-top:25px;
    color:var(--muted-2);
    font-size:11px;
}

.security span{
    display:inline-flex;
    align-items:center;
    gap:6px;
}

.footer-note{
    position:fixed;
    left:50%;
    bottom:17px;
    transform:translateX(-50%);
    color:var(--muted-2);
    font-size:10px;
    letter-spacing:.03em;
    z-index:3;
}

@media(max-width:950px){
    .page{
        grid-template-columns:1fr;
        max-width:620px;
        margin:auto;
        padding:22px;
    }

    .side{
        display:none;
    }

    .footer-note{
        position:static;
        transform:none;
        text-align:center;
        padding:0 0 20px;
    }
}

@media(max-width:560px){
    .page{
        padding:12px;
        align-items:start;
        padding-top:18px;
    }

    .panel{
        padding:24px 19px;
        border-radius:24px;
    }

    .panel::before{
        border-radius:23px;
    }

    .top{
        margin-bottom:26px;
    }

    h1{
        font-size:39px;
    }

    .subtitle{
        font-size:14px;
    }

    .security{
        gap:10px;
    }
}

@media(prefers-reduced-motion:reduce){
    *,
    *::before,
    *::after{
        scroll-behavior:auto!important;
        animation-duration:.01ms!important;
        animation-iteration-count:1!important;
        transition-duration:.01ms!important;
    }
}
</style>
</head>

<body>
<div class="ambient" aria-hidden="true"></div>

<main class="page">
    <aside class="side" aria-hidden="true">
        <div class="side-card">
            <div class="mark">B</div>
            <h2>Your conversations, your space.</h2>
            <p>
                Bubblegum keeps the interface simple while giving your
                conversations a little personality.
            </p>
        </div>
    </aside>

    <section class="panel" aria-labelledby="register-title">
        <div class="top">
            <a class="brand" href="index.php" aria-label="Bubblegum home">
                <span class="brand-dot">B</span>
                <span>Bubblegum</span>
            </a>

            <button
                class="theme"
                id="themeToggle"
                type="button"
                aria-label="Toggle theme"
                title="Toggle theme"
            >◐</button>
        </div>

        <div class="heading">
            <div class="eyebrow">
                <span class="live"></span>
                Create your account
            </div>

            <h1 id="register-title">
                Start chatting.<br>
                <span>Keep it personal.</span>
            </h1>

            <p class="subtitle">
                Create your Bubblegum account and step into private,
                real-time conversations.
            </p>
        </div>

        <?php if ($errors): ?>
            <div class="errors" role="alert">
                <?php foreach ($errors as $error): ?>
                    <div>• <?= e((string)$error) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form class="form" method="post" action="register.php" id="registerForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label for="username">Username</label>
                <div class="input-wrap">
                    <input
                        id="username"
                        name="username"
                        type="text"
                        value="<?= e($oldUsername) ?>"
                        placeholder="e.g. shradhay"
                        maxlength="50"
                        autocomplete="username"
                        autocapitalize="none"
                        spellcheck="false"
                        required
                    >
                </div>
            </div>

            <div class="field">
                <label for="email">Email address</label>
                <div class="input-wrap">
                    <input
                        id="email"
                        name="email"
                        type="email"
                        value="<?= e($oldEmail) ?>"
                        placeholder="you@example.com"
                        maxlength="150"
                        autocomplete="email"
                        required
                    >
                </div>
            </div>

            <div class="field">
                <label for="password">Password</label>
                <div class="input-wrap">
                    <input
                        id="password"
                        name="password"
                        type="password"
                        placeholder="At least 8 characters"
                        minlength="8"
                        maxlength="72"
                        autocomplete="new-password"
                        required
                    >
                    <button
                        class="toggle-password"
                        type="button"
                        data-target="password"
                        aria-label="Show password"
                    >◉</button>
                </div>
            </div>

            <div class="field">
                <label for="confirm_password">Confirm password</label>
                <div class="input-wrap">
                    <input
                        id="confirm_password"
                        name="confirm_password"
                        type="password"
                        placeholder="Enter your password again"
                        minlength="8"
                        maxlength="72"
                        autocomplete="new-password"
                        required
                    >
                    <button
                        class="toggle-password"
                        type="button"
                        data-target="confirm_password"
                        aria-label="Show password"
                    >◉</button>
                </div>

                <div class="password-note">
                    Use a unique password with at least 8 characters.
                </div>
            </div>

            <button class="submit" type="submit" id="submitButton">
                <span id="submitText">Create Bubblegum account&nbsp; →</span>
            </button>
        </form>

        <div class="bottom">
            Already have an account?
            <a href="login.php">Log in</a>
        </div>

        <div class="security">
            <span>🔒 Secure sessions</span>
            <span>⚡ Real-time chat</span>
            <span>♡ Built for conversations</span>
        </div>
    </section>

    <aside class="side" aria-hidden="true">
        <div class="side-card">
            <div class="mark">♡</div>
            <h2>Simple by design.</h2>
            <p>
                Your account is created with secure password hashing,
                session tracking, and sensible default settings.
            </p>
        </div>
    </aside>
</main>

<div class="footer-note">
    Bubblegum Chat · <?= date('Y') ?>
</div>

<script>
(() => {
    'use strict';

    const root = document.documentElement;
    const themeToggle = document.getElementById('themeToggle');
    const form = document.getElementById('registerForm');
    const submitButton = document.getElementById('submitButton');
    const submitText = document.getElementById('submitText');

    function applyTheme(theme) {
        root.classList.toggle('light', theme === 'light');
        localStorage.setItem('bubblegum-theme', theme);
        themeToggle.textContent = theme === 'light' ? '☾' : '◐';
        themeToggle.setAttribute(
            'aria-label',
            theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode'
        );
    }

    const savedTheme = localStorage.getItem('bubblegum-theme');

    if (savedTheme === 'light' || savedTheme === 'dark') {
        applyTheme(savedTheme);
    } else {
        const prefersLight = window.matchMedia(
            '(prefers-color-scheme: light)'
        ).matches;

        applyTheme(prefersLight ? 'light' : 'dark');
    }

    themeToggle.addEventListener('click', () => {
        applyTheme(root.classList.contains('light') ? 'dark' : 'light');
    });

    document.querySelectorAll('.toggle-password').forEach(button => {
        button.addEventListener('click', () => {
            const target = document.getElementById(
                button.dataset.target
            );

            if (!target) return;

            const showing = target.type === 'text';
            target.type = showing ? 'password' : 'text';

            button.textContent = showing ? '◉' : '◎';
            button.setAttribute(
                'aria-label',
                showing ? 'Show password' : 'Hide password'
            );
        });
    });

    form.addEventListener('submit', event => {
        const password = document.getElementById('password');
        const confirm = document.getElementById('confirm_password');

        if (password.value !== confirm.value) {
            event.preventDefault();
            confirm.focus();
            return;
        }

        submitButton.disabled = true;
        submitButton.style.opacity = '.75';
        submitText.textContent = 'Creating your account…';
    });
})();
</script>
</body>
</html>
