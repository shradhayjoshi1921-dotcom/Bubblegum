<?php
declare(strict_types=1);

/*
 * Bubblegum Chat — Login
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

if (empty($_SESSION['login_csrf'])) {
    $_SESSION['login_csrf'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['login_csrf'];

$errors = [];
$oldLogin = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = (string)($_POST['csrf_token'] ?? '');
    $oldLogin = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if (
        $submittedToken === '' ||
        !hash_equals((string)$_SESSION['login_csrf'], $submittedToken)
    ) {
        $errors[] = 'Your session expired. Please refresh the page and try again.';
    }

    if ($oldLogin === '') {
        $errors[] = 'Enter your username or email.';
    } elseif (strlen($oldLogin) > 150) {
        $errors[] = 'Username or email is too long.';
    }

    if ($password === '') {
        $errors[] = 'Enter your password.';
    }

    if (!$errors) {
        $user = null;

        $stmt = $conn->prepare(
            'SELECT id, username, email, password, is_active, is_verified
             FROM users
             WHERE username = ? OR email = ?
             LIMIT 1'
        );

        if ($stmt) {
            $stmt->bind_param('ss', $oldLogin, $oldLogin);
            $stmt->execute();

            $result = $stmt->get_result();
            $user = $result->fetch_assoc() ?: null;

            $stmt->close();
        }

        $validPassword = $user !== null &&
            password_verify($password, (string)$user['password']);

        if (!$validPassword) {
            $activity = $conn->prepare(
                'INSERT INTO login_activity
                    (user_id, email_attempted, event_type, ip_address, user_agent)
                 VALUES
                    (?, ?, "login_failed", ?, ?)'
            );

            if ($activity) {
                $attemptUserId = $user ? (int)$user['id'] : null;
                $ip = clientIp();
                $ua = userAgent();

                $activity->bind_param(
                    'isss',
                    $attemptUserId,
                    $oldLogin,
                    $ip,
                    $ua
                );

                $activity->execute();
                $activity->close();
            }

            $errors[] = 'Incorrect username/email or password.';
        } elseif ((int)$user['is_active'] !== 1) {
            $activity = $conn->prepare(
                'INSERT INTO login_activity
                    (user_id, email_attempted, event_type, ip_address, user_agent)
                 VALUES
                    (?, ?, "login_failed", ?, ?)'
            );

            if ($activity) {
                $blockedUserId = (int)$user['id'];
                $ip = clientIp();
                $ua = userAgent();

                $activity->bind_param(
                    'isss',
                    $blockedUserId,
                    $oldLogin,
                    $ip,
                    $ua
                );

                $activity->execute();
                $activity->close();
            }

            $errors[] = 'This account is currently inactive.';
        } else {
            /*
             * Upgrade old password hashes automatically when PHP recommends it.
             */
            if (password_needs_rehash(
                (string)$user['password'],
                PASSWORD_DEFAULT
            )) {
                $newHash = password_hash(
                    $password,
                    PASSWORD_DEFAULT
                );

                if ($newHash !== false) {
                    $rehash = $conn->prepare(
                        'UPDATE users SET password = ? WHERE id = ?'
                    );

                    if ($rehash) {
                        $userIdForHash = (int)$user['id'];
                        $rehash->bind_param(
                            'si',
                            $newHash,
                            $userIdForHash
                        );
                        $rehash->execute();
                        $rehash->close();
                    }
                }
            }

            /*
             * Regenerate the PHP session before storing authenticated state.
             */
            session_regenerate_id(true);

            $userId = (int)$user['id'];
            $username = (string)$user['username'];
            $email = (string)$user['email'];

            $_SESSION['user_id'] = $userId;
            $_SESSION['username'] = $username;
            $_SESSION['email'] = $email;
            $_SESSION['login_at'] = time();

            $ip = clientIp();
            $ua = userAgent();
            $device = deviceName();

            /*
             * Store a hash of the current PHP session identifier.
             * The database never receives the raw session ID.
             */
            $sessionTokenHash = hash(
                'sha256',
                session_id()
            );

            $expiresAt = date(
                'Y-m-d H:i:s',
                time() + (60 * 60 * 24 * 30)
            );

            $conn->begin_transaction();

            try {
                /*
                 * Keep the user's active session information in the database.
                 */
                $sessionInsert = $conn->prepare(
                    'INSERT INTO user_sessions
                        (user_id, session_token_hash, ip_address, user_agent,
                         device_name, last_activity, expires_at)
                     VALUES
                        (?, ?, ?, ?, ?, NOW(), ?)'
                );

                if (!$sessionInsert) {
                    throw new RuntimeException(
                        'Could not prepare session record.'
                    );
                }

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

                /*
                 * Mark the user online after successful authentication.
                 */
                $statusUpdate = $conn->prepare(
                    'UPDATE users
                     SET status = "online", last_seen = NOW()
                     WHERE id = ?'
                );

                if (!$statusUpdate) {
                    throw new RuntimeException(
                        'Could not prepare user status update.'
                    );
                }

                $statusUpdate->bind_param('i', $userId);
                $statusUpdate->execute();
                $statusUpdate->close();

                /*
                 * Record successful authentication.
                 */
                $activity = $conn->prepare(
                    'INSERT INTO login_activity
                        (user_id, email_attempted, event_type, ip_address, user_agent)
                     VALUES
                        (?, ?, "login_success", ?, ?)'
                );

                if (!$activity) {
                    throw new RuntimeException(
                        'Could not prepare login activity.'
                    );
                }

                $activity->bind_param(
                    'isss',
                    $userId,
                    $email,
                    $ip,
                    $ua
                );

                $activity->execute();
                $activity->close();

                $conn->commit();

                unset($_SESSION['login_csrf']);

                header('Location: chat.php');
                exit;
            } catch (Throwable $exception) {
                $conn->rollback();

                /*
                 * The PHP session is still authenticated, but the database
                 * state did not complete. Clear authentication to fail safely.
                 */
                unset(
                    $_SESSION['user_id'],
                    $_SESSION['username'],
                    $_SESSION['email'],
                    $_SESSION['login_at']
                );

                error_log(
                    'Bubblegum login error: ' .
                    $exception->getMessage()
                );

                $errors[] = 'We could not complete your login. Please try again.';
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
<meta name="description" content="Log in to Bubblegum Chat.">
<title>Log in — Bubblegum Chat</title>

<style>
:root{
    color-scheme:dark;
    --bg:#050505;
    --surface:rgba(16,16,19,.78);
    --surface-2:#17171b;
    --text:#f7f7fa;
    --muted:#9b9ba5;
    --muted-2:#6f6f78;
    --border:rgba(255,255,255,.10);
    --border-strong:rgba(255,255,255,.17);
    --pink:#ff4da6;
    --pink-2:#ff79bd;
    --pink-soft:rgba(255,77,166,.11);
    --shadow:0 30px 90px rgba(0,0,0,.46);
    --ease:cubic-bezier(.22,1,.36,1);
}

html.light{
    color-scheme:light;
    --bg:#f5f5f3;
    --surface:rgba(255,255,255,.80);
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
    display:grid;
    place-items:center;
    padding:30px;
    overflow-x:hidden;
    font-family:Inter,ui-sans-serif,system-ui,-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;
    color:var(--text);
    background:
        radial-gradient(circle at 16% 18%,var(--pink-soft),transparent 27rem),
        radial-gradient(circle at 86% 82%,rgba(255,255,255,.035),transparent 25rem),
        var(--bg);
}

button,input{font:inherit}

a{
    color:inherit;
    text-decoration:none;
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
    width:430px;
    height:430px;
    border-radius:50%;
    background:var(--pink);
    filter:blur(100px);
    opacity:.11;
}

.ambient::before{
    left:-200px;
    top:4%;
}

.ambient::after{
    right:-210px;
    bottom:0;
    opacity:.055;
}

.shell{
    width:min(100%,1080px);
    display:grid;
    grid-template-columns:minmax(0,1.05fr) minmax(370px,500px);
    align-items:stretch;
    gap:18px;
    position:relative;
    z-index:1;
}

.visual{
    min-height:650px;
    border:1px solid var(--border);
    border-radius:30px;
    padding:36px;
    position:relative;
    overflow:hidden;
    display:flex;
    flex-direction:column;
    justify-content:space-between;
    background:
        linear-gradient(145deg,rgba(255,255,255,.055),transparent 42%),
        rgba(12,12,15,.48);
    box-shadow:var(--shadow);
    backdrop-filter:blur(24px);
    -webkit-backdrop-filter:blur(24px);
}

html.light .visual{
    background:
        linear-gradient(145deg,rgba(255,255,255,.8),transparent 50%),
        rgba(255,255,255,.58);
}

.visual::before{
    content:"";
    position:absolute;
    inset:0;
    background:
        linear-gradient(110deg,transparent 15%,rgba(255,255,255,.045) 42%,transparent 62%);
    transform:translateX(-100%);
    animation:sweep 7s var(--ease) infinite;
    pointer-events:none;
}

@keyframes sweep{
    0%,45%{transform:translateX(-100%)}
    70%,100%{transform:translateX(100%)}
}

.brand{
    display:flex;
    align-items:center;
    gap:11px;
    font-weight:800;
    letter-spacing:-.03em;
}

.brand-dot{
    width:33px;
    height:33px;
    border-radius:11px;
    display:grid;
    place-items:center;
    color:#fff;
    font-weight:900;
    background:linear-gradient(145deg,var(--pink),var(--pink-2));
    box-shadow:0 12px 30px rgba(255,77,166,.2);
}

.visual-content{
    position:relative;
    z-index:1;
    max-width:490px;
}

.tag{
    display:inline-flex;
    align-items:center;
    gap:8px;
    color:var(--muted);
    font-size:11px;
    font-weight:750;
    letter-spacing:.14em;
    text-transform:uppercase;
}

.dot{
    width:7px;
    height:7px;
    border-radius:50%;
    background:var(--pink);
    box-shadow:0 0 0 5px var(--pink-soft),0 0 16px var(--pink);
}

.visual h2{
    margin:18px 0 16px;
    max-width:520px;
    font-size:clamp(42px,5vw,72px);
    line-height:.94;
    letter-spacing:-.065em;
}

.visual h2 span{
    background:linear-gradient(110deg,var(--text) 25%,var(--pink-2) 75%);
    -webkit-background-clip:text;
    background-clip:text;
    color:transparent;
}

.visual p{
    max-width:440px;
    margin:0;
    color:var(--muted);
    line-height:1.7;
    font-size:15px;
}

.mock{
    width:min(100%,360px);
    margin:34px auto 0;
    padding:13px;
    border:1px solid var(--border);
    border-radius:24px;
    background:rgba(255,255,255,.035);
    box-shadow:0 28px 70px rgba(0,0,0,.22);
    transform:rotate(-2deg);
    transition:transform .5s var(--ease);
}

.visual:hover .mock{
    transform:rotate(0) translateY(-5px);
}

.mock-top{
    height:34px;
    display:flex;
    align-items:center;
    gap:8px;
    padding:0 10px;
    border-bottom:1px solid var(--border);
    color:var(--muted);
    font-size:11px;
}

.mock-dot{
    width:7px;
    height:7px;
    border-radius:50%;
    background:#43df8b;
    box-shadow:0 0 10px rgba(67,223,139,.5);
}

.chat{
    min-height:175px;
    padding:16px 10px 8px;
    display:flex;
    flex-direction:column;
    justify-content:flex-end;
    gap:9px;
}

.bubble{
    width:max-content;
    max-width:80%;
    padding:9px 12px;
    border-radius:15px;
    font-size:11px;
    line-height:1.4;
    background:var(--surface-2);
    color:var(--text);
}

.bubble.out{
    align-self:flex-end;
    background:linear-gradient(135deg,var(--pink),var(--pink-2));
    color:#fff;
}

.mock-input{
    height:35px;
    border:1px solid var(--border);
    border-radius:11px;
    color:var(--muted-2);
    display:flex;
    align-items:center;
    padding:0 11px;
    font-size:10px;
}

.visual-foot{
    position:relative;
    z-index:1;
    display:flex;
    gap:9px;
    flex-wrap:wrap;
    color:var(--muted-2);
    font-size:11px;
}

.visual-foot span{
    padding:8px 10px;
    border:1px solid var(--border);
    border-radius:999px;
    background:rgba(255,255,255,.025);
}

.card{
    padding:34px;
    border:1px solid var(--border);
    border-radius:30px;
    background:
        linear-gradient(145deg,rgba(255,255,255,.055),transparent 45%),
        var(--surface);
    box-shadow:var(--shadow);
    backdrop-filter:blur(28px) saturate(135%);
    -webkit-backdrop-filter:blur(28px) saturate(135%);
    animation:cardIn .8s var(--ease) both;
    position:relative;
    overflow:hidden;
}

.card::after{
    content:"";
    position:absolute;
    width:190px;
    height:190px;
    right:-100px;
    top:-100px;
    border-radius:50%;
    background:var(--pink);
    filter:blur(80px);
    opacity:.08;
    pointer-events:none;
}

@keyframes cardIn{
    from{opacity:0;transform:translateY(20px) scale(.985)}
    to{opacity:1;transform:none}
}

.card-top{
    display:flex;
    justify-content:space-between;
    align-items:center;
    margin-bottom:30px;
    position:relative;
    z-index:1;
}

.mobile-brand{
    display:none;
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
    transition:transform .3s var(--ease),background .25s,border-color .25s;
}

.theme:hover{
    transform:translateY(-2px) rotate(8deg);
    background:rgba(255,255,255,.07);
    border-color:var(--border-strong);
}

.heading{
    position:relative;
    z-index:1;
}

.eyebrow{
    display:inline-flex;
    align-items:center;
    gap:8px;
    color:var(--muted);
    font-size:11px;
    font-weight:750;
    letter-spacing:.14em;
    text-transform:uppercase;
}

.heading h1{
    margin:14px 0 13px;
    font-size:clamp(38px,5vw,52px);
    line-height:.98;
    letter-spacing:-.06em;
}

.heading h1 span{
    background:linear-gradient(110deg,var(--text) 25%,var(--pink-2) 78%);
    -webkit-background-clip:text;
    background-clip:text;
    color:transparent;
}

.heading p{
    margin:0;
    color:var(--muted);
    line-height:1.65;
    font-size:14px;
}

.errors{
    position:relative;
    z-index:1;
    margin:21px 0 0;
    padding:13px 15px;
    border:1px solid rgba(255,90,110,.22);
    border-radius:15px;
    background:rgba(255,70,90,.07);
    color:#ffb7c0;
    font-size:12px;
    line-height:1.55;
}

html.light .errors{
    color:#b4233c;
}

.errors div+div{margin-top:5px}

.form{
    position:relative;
    z-index:1;
    margin-top:26px;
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
    transition:border-color .25s,box-shadow .25s,background .25s,transform .25s var(--ease);
}

html.light input{
    background:rgba(0,0,0,.025);
}

input::placeholder{color:var(--muted-2)}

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

.options{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    margin:2px 1px 18px;
}

.remember{
    display:flex;
    align-items:center;
    gap:8px;
    color:var(--muted);
    font-size:12px;
    cursor:pointer;
}

.remember input{
    width:15px;
    height:15px;
    padding:0;
    margin:0;
    accent-color:var(--pink);
    transform:none;
    box-shadow:none;
}

.forgot{
    color:var(--muted);
    font-size:12px;
}

.forgot:hover{
    color:var(--pink-2);
}

.submit{
    width:100%;
    height:55px;
    border:0;
    border-radius:17px;
    color:#fff;
    background:linear-gradient(110deg,var(--pink),var(--pink-2));
    box-shadow:0 16px 36px rgba(255,77,166,.18),inset 0 1px 0 rgba(255,255,255,.28);
    font-weight:800;
    cursor:pointer;
    position:relative;
    overflow:hidden;
    transition:transform .3s var(--ease),box-shadow .3s var(--ease),opacity .2s;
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
    box-shadow:0 22px 45px rgba(255,77,166,.24),inset 0 1px 0 rgba(255,255,255,.32);
}

.submit:hover::before{
    transform:translateX(280%) rotate(18deg);
}

.submit:active{transform:translateY(-1px)}

.bottom{
    position:relative;
    z-index:1;
    margin-top:21px;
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

.bottom a:hover{color:var(--pink-2)}

.security{
    position:relative;
    z-index:1;
    display:flex;
    justify-content:center;
    flex-wrap:wrap;
    gap:12px;
    margin-top:24px;
    color:var(--muted-2);
    font-size:10px;
}

.security span{
    display:inline-flex;
    align-items:center;
    gap:5px;
}

.footer-note{
    position:fixed;
    bottom:13px;
    left:50%;
    transform:translateX(-50%);
    color:var(--muted-2);
    font-size:10px;
    z-index:3;
}

@media(max-width:850px){
    body{padding:18px}

    .shell{
        grid-template-columns:1fr;
        max-width:560px;
    }

    .visual{
        display:none;
    }

    .mobile-brand{
        display:flex;
        align-items:center;
        gap:10px;
        font-weight:800;
    }

    .footer-note{
        position:static;
        transform:none;
        text-align:center;
        padding:0 0 10px;
    }
}

@media(max-width:520px){
    body{padding:10px}

    .card{
        padding:24px 19px;
        border-radius:24px;
    }

    .heading h1{font-size:39px}

    .card-top{margin-bottom:25px}

    .options{
        align-items:flex-start;
        flex-direction:column;
        margin-bottom:17px;
    }

    .forgot{align-self:flex-end}

    .security{gap:9px}
}

@media(prefers-reduced-motion:reduce){
    *,
    *::before,
    *::after{
        animation-duration:.01ms!important;
        animation-iteration-count:1!important;
        transition-duration:.01ms!important;
    }
}
</style>
</head>

<body>
<div class="ambient" aria-hidden="true"></div>

<main class="shell">

    <section class="visual" aria-hidden="true">
        <a class="brand" href="index.php">
            <span class="brand-dot">B</span>
            <span>Bubblegum</span>
        </a>

        <div class="visual-content">
            <div class="tag">
                <span class="dot"></span>
                Welcome back
            </div>

            <h2>
                Your chats are<br>
                <span>waiting.</span>
            </h2>

            <p>
                Pick up your conversations exactly where you left them.
                Simple interface, real-time communication, and a little
                Bubblegum personality.
            </p>

            <div class="mock">
                <div class="mock-top">
                    <span class="mock-dot"></span>
                    <span>Bubblegum Chat</span>
                    <span style="margin-left:auto">online</span>
                </div>

                <div class="chat">
                    <div class="bubble">Hey 👋 Welcome back!</div>
                    <div class="bubble out">Good to be back.</div>
                    <div class="bubble">Ready to chat?</div>
                </div>

                <div class="mock-input">
                    Type a message…
                </div>
            </div>
        </div>

        <div class="visual-foot">
            <span>🔒 Secure sessions</span>
            <span>⚡ Real-time</span>
            <span>♡ Private conversations</span>
        </div>
    </section>

    <section class="card" aria-labelledby="login-title">

        <div class="card-top">
            <a class="mobile-brand" href="index.php">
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
                <span class="dot"></span>
                Sign in to Bubblegum
            </div>

            <h1 id="login-title">
                Welcome<br>
                <span>back.</span>
            </h1>

            <p>
                Log in to continue your conversations and pick up
                exactly where you left off.
            </p>
        </div>

        <?php if ($errors): ?>
            <div class="errors" role="alert">
                <?php foreach ($errors as $error): ?>
                    <div>• <?= e((string)$error) ?></div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <form class="form" method="post" action="login.php" id="loginForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">

            <div class="field">
                <label for="login">Username or email</label>
                <div class="input-wrap">
                    <input
                        id="login"
                        name="login"
                        type="text"
                        value="<?= e($oldLogin) ?>"
                        placeholder="Username or you@example.com"
                        maxlength="150"
                        autocomplete="username"
                        autocapitalize="none"
                        spellcheck="false"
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
                        placeholder="Enter your password"
                        maxlength="72"
                        autocomplete="current-password"
                        required
                    >

                    <button
                        class="toggle-password"
                        id="passwordToggle"
                        type="button"
                        aria-label="Show password"
                    >◉</button>
                </div>
            </div>

            <div class="options">
                <span class="remember">🔒 Secure session</span>

                <span class="forgot" title="Password recovery can be added next">
                    Forgot password?
                </span>
            </div>

            <button class="submit" type="submit" id="submitButton">
                <span id="submitText">Log in to Bubblegum&nbsp; →</span>
            </button>
        </form>

        <div class="bottom">
            Don't have an account?
            <a href="register.php">Create one</a>
        </div>

        <div class="security">
            <span>🔒 Protected session</span>
            <span>⚡ Real-time chat</span>
        </div>

    </section>
</main>

<div class="footer-note">
    Bubblegum Chat · <?= date('Y') ?>
</div>

<script>
(() => {
    'use strict';

    const root = document.documentElement;
    const themeToggle = document.getElementById('themeToggle');
    const form = document.getElementById('loginForm');
    const password = document.getElementById('password');
    const passwordToggle = document.getElementById('passwordToggle');
    const submitButton = document.getElementById('submitButton');
    const submitText = document.getElementById('submitText');

    function applyTheme(theme) {
        root.classList.toggle('light', theme === 'light');
        localStorage.setItem('bubblegum-theme', theme);

        themeToggle.textContent = theme === 'light' ? '☾' : '◐';
        themeToggle.setAttribute(
            'aria-label',
            theme === 'light'
                ? 'Switch to dark mode'
                : 'Switch to light mode'
        );
    }

    const savedTheme = localStorage.getItem('bubblegum-theme');

    if (savedTheme === 'light' || savedTheme === 'dark') {
        applyTheme(savedTheme);
    } else {
        applyTheme(
            window.matchMedia('(prefers-color-scheme: light)').matches
                ? 'light'
                : 'dark'
        );
    }

    themeToggle.addEventListener('click', () => {
        applyTheme(root.classList.contains('light') ? 'dark' : 'light');
    });

    passwordToggle.addEventListener('click', () => {
        const showing = password.type === 'text';

        password.type = showing ? 'password' : 'text';
        passwordToggle.textContent = showing ? '◉' : '◎';

        passwordToggle.setAttribute(
            'aria-label',
            showing ? 'Show password' : 'Hide password'
        );
    });

    form.addEventListener('submit', event => {
        if (!form.checkValidity()) {
            return;
        }

        submitButton.disabled = true;
        submitButton.style.opacity = '.75';
        submitText.textContent = 'Signing you in…';
    });

    document.getElementById('login')?.focus();
})();
</script>
</body>
</html>
