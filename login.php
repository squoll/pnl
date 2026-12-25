<?php
// login.php - Защищенная страница входа (Dark Luxury Glassmorphism)
if (session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/i18n.php';

if (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header('Location: index.php');
    exit();
}

$error = '';
$info = '';
$csrf_token = '';

if (!empty($_GET['timeout'])) {
    $info = t('session_expired') ?: 'Сессия истекла из-за неактивности. Войдите снова.';
}

$security = new Security($conn);
$client_ip = $security->getClientIp();

if ($security->loginFromRememberCookie()) {
    header('Location: index.php');
    exit();
}

if ($security->detectSuspiciousActivity()) {
    http_response_code(403);
    exit(htmlspecialchars((string) t('access_denied'), ENT_QUOTES, 'UTF-8'));
}

if ($security->isIpBlocked($client_ip)) {
    $error = (string) t('ip_blocked_msg');
} else {
    $csrf_token = $security->generateCsrfToken();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!isset($_POST['csrf_token']) || !$security->verifyCsrfToken($_POST['csrf_token'])) {
            $security->logSecurityEvent('csrf_attack', $client_ip, null, (string) t('security_csrf'), 'high');
            $error = (string) t('invalid_csrf_token');
        } elseif (!empty($_POST['email'])) {
            $security->logSecurityEvent('bot_detected', $client_ip, null, (string) t('security_honeypot'), 'medium');
            sleep(3);
            $error = (string) t('invalid_credentials');
        } elseif (!$security->checkLoginAttempts($client_ip)) {
            $error = (string) t('too_many_attempts');
        } else {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($username === '' || $password === '') {
                $error = (string) t('login_input_prompt');
            } else {
                try {
                    $stmt = $conn->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
                    $stmt->execute([$username]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($user && password_verify($password, (string) ($user['password'] ?? ''))) {
                        $security->logLoginAttempt($client_ip, $username, true);
                        $security->logSecurityEvent('login_success', $client_ip, $username, 'Login success', 'low');

                        if (password_needs_rehash((string) $user['password'], PASSWORD_DEFAULT)) {
                            try {
                                $rehashStmt = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                                $rehashStmt->execute([password_hash($password, PASSWORD_DEFAULT), (int) $user['id']]);
                            } catch (PDOException $rehashEx) {
                                error_log('Password rehash error: ' . $rehashEx->getMessage());
                            }
                        }

                        try {
                            $loginUpd = $conn->prepare("UPDATE users SET last_login = NOW() WHERE id = ?");
                            $loginUpd->execute([(int) $user['id']]);
                        } catch (PDOException $updEx) {
                            // Необязательное поле
                        }

                        session_regenerate_id(true);

                        $_SESSION['admin_logged_in'] = true;
                        $_SESSION['user_id'] = (int) $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['login_time'] = time();
                        $_SESSION['last_activity'] = time();
                        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                        $_SESSION['session_id'] = session_id();
                        $_SESSION['session_ip'] = $client_ip;
                        $_SESSION['session_ua'] = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
                        $_SESSION['session_created'] = time();

                        $rememberMe = !empty($_POST['remember_me']);
                        $_SESSION['remember_me'] = $rememberMe;
                        if ($rememberMe) {
                            $security->createRememberToken((int) $user['id']);
                        } else {
                            $security->clearRememberToken();
                        }

                        header('Location: index.php');
                        exit();
                    } else {
                        $security->logLoginAttempt($client_ip, $username, false);
                        $error = (string) t('invalid_credentials');
                        sleep(2);
                    }
                } catch (PDOException $e) {
                    $security->logSecurityEvent('database_error', $client_ip, null, $e->getMessage(), 'high');
                    $error = (string) t('server_error_try_later');
                }
            }
        }
    }
}

$activeLang = (string) ($_SESSION['lang'] ?? 'ru');
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($activeLang, ENT_QUOTES, 'UTF-8') ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#060B11">
    <title><?= htmlspecialchars((string) t('login_page_title'), ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" type="image/png" href="favicon-96x96.png" sizes="96x96" />
    <link rel="icon" type="image/svg+xml" href="favicon.svg" />
    <link rel="shortcut icon" href="favicon.ico" />
    <link rel="apple-touch-icon" sizes="180x180" href="apple-touch-icon.png" />
    <meta name="apple-mobile-web-app-title" content="IPTV PANEL" />
    <link rel="manifest" href="site.webmanifest" />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.0-beta1/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
    <style>
        :root {
            --bg-base: #060B11;
            --bg-deep: #0A141E;
            --bg-card: rgba(16, 29, 43, 0.78);
            --bg-input: rgba(8, 16, 26, 0.84);
            --border-glass: rgba(255, 255, 255, 0.10);
            --border-highlight: rgba(148, 185, 200, 0.20);
            --accent-teal: #2DD4BF;
            --accent-teal-dark: #14B8A6;
            --accent-gold: #D4AF6A;
            --accent-gold-light: #E7C98A;
            --text-primary: #F8FAFC;
            --text-secondary: #94A3B8;
            --text-muted: #64748B;
        }
        *, *::before, *::after { box-sizing: border-box; }
        html, body {
            min-height: 100vh;
            min-height: 100dvh;
            margin: 0;
            padding: 0;
            color-scheme: dark;
            background: linear-gradient(155deg, var(--bg-base) 0%, var(--bg-deep) 55%, #07131C 100%);
            color: var(--text-primary);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .ambient-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            overflow: hidden;
            background:
                radial-gradient(ellipse 68% 52% at 15% 12%, rgba(20, 75, 83, 0.42) 0%, transparent 64%),
                radial-gradient(ellipse 54% 46% at 86% 18%, rgba(201, 169, 110, 0.16) 0%, transparent 60%),
                radial-gradient(ellipse 60% 50% at 75% 88%, rgba(13, 45, 54, 0.46) 0%, transparent 66%);
        }
        .ambient-backdrop svg {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .login-stage {
            position: relative;
            z-index: 1;
            min-height: 100vh;
            min-height: 100dvh;
            padding: 20px 16px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .login-container {
            position: relative;
            width: 100%;
            max-width: 440px;
            padding: 46px 34px 32px;
            border-radius: 22px;
            background: var(--bg-card);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: 1px solid var(--border-glass);
            box-shadow:
                inset 0 1px 0 var(--border-highlight),
                0 24px 64px rgba(0, 0, 0, 0.58);
            animation: fadeIn 0.45s ease;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-14px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .lang-switcher {
            position: absolute;
            top: 16px;
            right: 16px;
            display: flex;
            gap: 5px;
        }
        .lang-btn {
            text-decoration: none;
            color: var(--text-secondary);
            font-weight: 600;
            font-size: 12px;
            min-width: 36px;
            height: 32px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 0 9px;
            border-radius: 9999px;
            background: rgba(8, 16, 26, 0.65);
            border: 1px solid rgba(255, 255, 255, 0.10);
            transition: all 0.2s ease;
        }
        .lang-btn:hover {
            color: var(--text-primary);
            border-color: rgba(45, 212, 191, 0.45);
        }
        .lang-btn.active {
            color: var(--accent-teal);
            background: rgba(45, 212, 191, 0.16);
            border-color: rgba(94, 234, 212, 0.48);
        }
        .logo-container {
            text-align: center;
            margin-bottom: 26px;
        }
        .logo-emblem {
            width: 64px;
            height: 64px;
            border-radius: 18px;
            background: linear-gradient(145deg, rgba(212, 175, 106, 0.24), rgba(20, 184, 166, 0.16));
            border: 1px solid rgba(212, 175, 106, 0.45);
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 16px;
            box-shadow: 0 12px 28px rgba(0, 0, 0, 0.38), inset 0 1px 0 rgba(231, 201, 138, 0.36);
        }
        .logo-emblem i {
            font-size: 26px;
            color: var(--accent-gold-light);
        }
        .brand-eyebrow {
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--accent-gold);
            margin-bottom: 5px;
        }
        .logo-container h3 {
            margin: 0;
            font-size: 24px;
            font-weight: 700;
            color: var(--text-primary);
            letter-spacing: -0.02em;
        }
        .logo-container h3 span {
            color: var(--accent-gold-light);
        }
        .login-subtitle {
            margin: 7px 0 0;
            font-size: 13.5px;
            color: var(--text-secondary);
        }
        .form-label {
            font-size: 12.5px;
            font-weight: 500;
            margin-bottom: 7px;
            color: var(--text-secondary);
        }
        .form-label i {
            color: var(--accent-teal);
            margin-right: 5px;
        }
        .form-control {
            border-radius: 12px;
            padding: 12px 14px;
            min-height: 46px;
            background: var(--bg-input);
            border: 1px solid rgba(255, 255, 255, 0.12);
            color: var(--text-primary);
            font-size: 15px;
            transition: border-color 0.2s ease, box-shadow 0.2s ease, background 0.2s ease;
        }
        .form-control::placeholder {
            color: var(--text-muted);
        }
        .form-control:focus {
            background: rgba(8, 16, 26, 0.94);
            color: var(--text-primary);
            border-color: var(--accent-teal);
            box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        }
        .password-container {
            position: relative;
        }
        .password-container input.form-control {
            padding-right: 48px;
        }
        .password-toggle {
            position: absolute;
            right: 4px;
            top: 50%;
            transform: translateY(-50%);
            background: transparent;
            border: none;
            color: var(--text-secondary);
            cursor: pointer;
            width: 40px;
            height: 40px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 10px;
        }
        .password-toggle:hover {
            color: var(--accent-teal);
        }
        .forgot-password {
            text-align: right;
            margin-top: -4px;
            margin-bottom: 12px;
        }
        .forgot-password a {
            color: var(--accent-gold-light);
            text-decoration: none;
            font-size: 13px;
            font-weight: 500;
        }
        .forgot-password a:hover {
            color: var(--accent-teal);
            text-decoration: underline;
        }
        .btn-login {
            background: linear-gradient(135deg, var(--accent-teal-dark) 0%, var(--accent-teal) 100%);
            border: 1px solid rgba(94, 234, 212, 0.45);
            color: #042126;
            padding: 12px 18px;
            min-height: 48px;
            font-weight: 700;
            font-size: 15px;
            width: 100%;
            border-radius: 12px;
            box-shadow: 0 10px 24px rgba(20, 184, 166, 0.28);
            transition: transform 0.15s ease, box-shadow 0.2s ease, filter 0.2s ease;
            touch-action: manipulation;
        }
        .btn-login:hover {
            color: #042126;
            filter: brightness(1.06);
            transform: translateY(-1px);
            box-shadow: 0 14px 28px rgba(45, 212, 191, 0.36);
        }
        .btn-webauthn {
            background: linear-gradient(135deg, rgba(212, 175, 106, 0.20) 0%, rgba(45, 212, 191, 0.16) 100%);
            border: 1px solid rgba(212, 175, 106, 0.44);
            color: var(--accent-gold-light);
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.28);
        }
        .btn-webauthn:hover {
            color: var(--text-primary);
            border-color: rgba(231, 201, 138, 0.68);
            box-shadow: 0 10px 24px rgba(212, 175, 106, 0.22);
        }
        .alert {
            border-radius: 12px;
            font-size: 13.5px;
            padding: 11px 14px;
        }
        .alert-danger {
            background: rgba(248, 113, 113, 0.15);
            border: 1px solid rgba(248, 113, 113, 0.40);
            color: #FCA5A5;
        }
        .alert-info {
            background: rgba(45, 212, 191, 0.14);
            border: 1px solid rgba(45, 212, 191, 0.36);
            color: #99F6E4;
        }
        .alert .btn-close {
            filter: invert(1) grayscale(100%) brightness(180%);
        }
        .form-check {
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 40px;
            padding-left: 0;
        }
        .form-check .form-check-input {
            width: 19px;
            height: 19px;
            margin: 0;
            background-color: var(--bg-input);
            border: 1px solid rgba(255, 255, 255, 0.20);
            flex-shrink: 0;
        }
        .form-check .form-check-input:checked {
            background-color: var(--accent-teal-dark);
            border-color: var(--accent-teal);
        }
        .form-check-label {
            color: var(--text-secondary);
            font-size: 13.5px;
            cursor: pointer;
        }
        .login-footer {
            margin-top: 20px;
            padding-top: 15px;
            border-top: 1px solid rgba(255, 255, 255, 0.08);
            text-align: center;
            font-size: 12px;
            color: var(--text-muted);
        }
        @media (max-width: 576px) {
            .login-container {
                padding: 54px 22px 26px;
                border-radius: 18px;
            }
        }
    </style>
</head>
<body>
    <div class="ambient-backdrop" aria-hidden="true">
        <svg viewBox="0 0 1600 1000" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
            <defs>
                <linearGradient id="iptvLoginTeal" x1="0%" y1="0%" x2="100%" y2="100%">
                    <stop offset="0%" stop-color="#144B53" stop-opacity="0.38"/>
                    <stop offset="100%" stop-color="#060B11" stop-opacity="0"/>
                </linearGradient>
                <linearGradient id="iptvLoginGold" x1="0%" y1="0%" x2="100%" y2="0%">
                    <stop offset="0%" stop-color="#C9A96E" stop-opacity="0"/>
                    <stop offset="50%" stop-color="#E5C98E" stop-opacity="0.20"/>
                    <stop offset="100%" stop-color="#C9A96E" stop-opacity="0"/>
                </linearGradient>
            </defs>
            <path d="M-100,280 C260,120 620,400 1040,220 C1340,95 1510,200 1700,140 L1700,-50 L-100,-50 Z" fill="url(#iptvLoginTeal)"/>
            <path d="M-80,340 C310,200 660,440 1060,260 C1320,145 1490,235 1680,180" fill="none" stroke="url(#iptvLoginGold)" stroke-width="2.2"/>
            <path d="M-80,720 C360,580 760,790 1160,620 C1400,520 1530,585 1680,530" fill="none" stroke="url(#iptvLoginGold)" stroke-width="1.6"/>
        </svg>
    </div>

    <div class="login-stage">
        <div class="login-container">
            <div class="lang-switcher">
                <a href="?lang=ru" class="lang-btn <?= $activeLang === 'ru' ? 'active' : '' ?>">RU</a>
                <a href="?lang=en" class="lang-btn <?= $activeLang === 'en' ? 'active' : '' ?>">EN</a>
                <a href="?lang=lv" class="lang-btn <?= $activeLang === 'lv' ? 'active' : '' ?>">LV</a>
            </div>
            <div class="logo-container">
                <div class="logo-emblem">
                    <i class="fas fa-tv"></i>
                </div>
                <div class="brand-eyebrow">Control Center</div>
                <h3>IPTV <span>Dashboard</span></h3>
                <p class="login-subtitle"><?= htmlspecialchars((string) t('login_subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>

            <?php if ($info !== ''): ?>
                <div class="alert alert-info alert-dismissible fade show" role="alert">
                    <i class="fas fa-info-circle me-1"></i> <?= htmlspecialchars($info, ENT_QUOTES, 'UTF-8') ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="fas fa-exclamation-circle me-1"></i> <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <form method="post" id="loginForm">
                <input type="hidden" name="csrf_token" id="csrfTokenInput" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <input type="text" name="email" value="" style="position:absolute;left:-9999px;width:1px;height:1px;" tabindex="-1" autocomplete="off" aria-hidden="true">

                <div class="mb-3">
                    <label for="username" class="form-label">
                        <i class="fas fa-user"></i> <?= htmlspecialchars((string) t('username'), ENT_QUOTES, 'UTF-8') ?>
                    </label>
                    <input type="text" class="form-control" id="username" name="username"
                           placeholder="<?= htmlspecialchars((string) t('enter_username'), ENT_QUOTES, 'UTF-8') ?>"
                           required autofocus autocomplete="username">
                </div>

                <div class="mb-3 password-container">
                    <label for="password" class="form-label">
                        <i class="fas fa-lock"></i> <?= htmlspecialchars((string) t('password'), ENT_QUOTES, 'UTF-8') ?>
                    </label>
                    <div class="position-relative">
                        <input type="password" class="form-control" id="password" name="password"
                               placeholder="<?= htmlspecialchars((string) t('enter_password'), ENT_QUOTES, 'UTF-8') ?>"
                               required autocomplete="current-password">
                        <button type="button" class="password-toggle" id="togglePassword" aria-label="Show password">
                            <i class="fas fa-eye"></i>
                        </button>
                    </div>
                </div>

                <div class="forgot-password">
                    <a href="#" id="forgotPasswordLink"><?= htmlspecialchars((string) t('forgot_password'), ENT_QUOTES, 'UTF-8') ?></a>
                </div>

                <button type="submit" class="btn btn-login" id="loginButton">
                    <i class="fas fa-sign-in-alt me-1"></i> <?= htmlspecialchars((string) t('login_submit'), ENT_QUOTES, 'UTF-8') ?>
                </button>

                <button type="button" class="btn btn-login btn-webauthn mt-2" id="webauthnLoginBtn" style="display: none;">
                    <i class="fas fa-fingerprint me-1"></i> Face ID / Fingerprint
                </button>

                <div class="form-check mt-3">
                    <input class="form-check-input" type="checkbox" id="rememberMe" name="remember_me">
                    <label class="form-check-label" for="rememberMe">
                        <?= htmlspecialchars((string) t('remember_me'), ENT_QUOTES, 'UTF-8') ?>
                    </label>
                </div>
            </form>

            <div class="login-footer">
                Защищённое подключение &bull; IPTV Panel
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.0.0-beta1/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        const forgotMsg = <?= json_encode((string) t('forgot_password_msg'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const loginLoadingText = <?= json_encode((string) t('login_loading'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

        document.getElementById('togglePassword').addEventListener('click', function() {
            const passwordInput = document.getElementById('password');
            const icon = this.querySelector('i');
            if (passwordInput.type === 'password') {
                passwordInput.type = 'text';
                icon.className = 'fas fa-eye-slash';
            } else {
                passwordInput.type = 'password';
                icon.className = 'fas fa-eye';
            }
        });

        document.getElementById('forgotPasswordLink').addEventListener('click', function(e) {
            e.preventDefault();
            alert(forgotMsg);
        });

        document.getElementById('loginForm').addEventListener('submit', function() {
            const loginButton = document.getElementById('loginButton');
            const originalHtml = loginButton.innerHTML;
            const rememberMe = document.getElementById('rememberMe').checked;
            const username = document.getElementById('username').value;

            if (rememberMe && username) {
                localStorage.setItem('remembered_username', username);
            } else {
                localStorage.removeItem('remembered_username');
            }

            loginButton.textContent = loginLoadingText;
            loginButton.disabled = true;

            setTimeout(function() {
                loginButton.innerHTML = originalHtml;
                loginButton.disabled = false;
            }, 5000);
        });

        document.getElementById('username').addEventListener('blur', function() {
            if (this.value.trim()) {
                document.getElementById('password').focus();
            }
        });

        document.addEventListener('DOMContentLoaded', function() {
            const rememberedUsername = localStorage.getItem('remembered_username');
            if (rememberedUsername) {
                document.getElementById('username').value = rememberedUsername;
                document.getElementById('rememberMe').checked = true;
                document.getElementById('password').focus();
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.getElementById('username').value = '';
                document.getElementById('password').value = '';
                document.getElementById('username').focus();
            }
        });

        function base64urlToBuffer(base64url) {
            const padding = '='.repeat((4 - base64url.length % 4) % 4);
            const base64 = (base64url + padding).replace(/-/g, '+').replace(/_/g, '/');
            const rawData = window.atob(base64);
            const outputArray = new Uint8Array(rawData.length);
            for (let i = 0; i < rawData.length; ++i) {
                outputArray[i] = rawData.charCodeAt(i);
            }
            return outputArray.buffer;
        }

        function bufferToBase64url(buffer) {
            const bytes = new Uint8Array(buffer);
            let str = '';
            for (let i = 0; i < bytes.byteLength; i++) {
                str += String.fromCharCode(bytes[i]);
            }
            return window.btoa(str).replace(/\+/g, '-').replace(/\//g, '_').replace(/=/g, '');
        }

        if (window.PublicKeyCredential) {
            PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().then(function(available) {
                if (available) {
                    const btn = document.getElementById('webauthnLoginBtn');
                    btn.style.display = 'block';
                    const urlParams = new URLSearchParams(window.location.search);
                    const faceIdEnabled = localStorage.getItem('faceid_enabled');
                    if (urlParams.has('timeout') || faceIdEnabled === '1') {
                        setTimeout(function() { btn.click(); }, 500);
                    }
                }
            });
        }

        document.getElementById('webauthnLoginBtn').addEventListener('click', async function() {
            try {
                const response = await fetch('api/webauthn_login.php?action=getArgs');
                const getArgsStr = await response.text();

                let getArgs;
                try {
                    getArgs = JSON.parse(getArgsStr);
                } catch (e) {
                    alert('Face ID login unavailable. Register first.');
                    return;
                }

                if (!getArgs.publicKey) {
                    alert('Error getting Face ID arguments.');
                    return;
                }

                getArgs.publicKey.challenge = base64urlToBuffer(getArgs.publicKey.challenge);
                if (getArgs.publicKey.allowCredentials) {
                    for (let i = 0; i < getArgs.publicKey.allowCredentials.length; i++) {
                        getArgs.publicKey.allowCredentials[i].id = base64urlToBuffer(getArgs.publicKey.allowCredentials[i].id);
                    }
                }

                const cred = await navigator.credentials.get(getArgs);
                const csrfInput = document.getElementById('csrfTokenInput');
                const csrfVal = csrfInput ? csrfInput.value : '';

                const formData = new FormData();
                formData.append('csrf_token', csrfVal);
                const rememberCheckbox = document.getElementById('rememberMe');
                formData.append('remember_me', (rememberCheckbox && rememberCheckbox.checked) ? '1' : '0');
                formData.append('id', bufferToBase64url(cred.rawId));
                formData.append('clientDataJSON', bufferToBase64url(cred.response.clientDataJSON));
                formData.append('authenticatorData', bufferToBase64url(cred.response.authenticatorData));
                formData.append('signature', bufferToBase64url(cred.response.signature));
                if (cred.response.userHandle) {
                    formData.append('userHandle', bufferToBase64url(cred.response.userHandle));
                }

                const loginResp = await fetch('api/webauthn_login.php?action=process', {
                    method: 'POST',
                    headers: { 'X-CSRF-Token': csrfVal },
                    body: formData
                });
                const loginData = await loginResp.json();

                if (loginData.success) {
                    window.location.href = 'index.php';
                } else {
                    alert('Login failed: ' + (loginData.msg || 'Unknown error'));
                }
            } catch (err) {
                console.error(err);
                if (err && err.name !== 'NotAllowedError') {
                    alert('Face ID login failed.');
                }
            }
        });
    </script>
    <script src="js/pwa.js"></script>
</body>
</html>
