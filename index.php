<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/db.php';

// Если уже авторизован, перенаправляем в админ-панель
if (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header('Location: admin.php');
    exit();
}

// Проверяем наличие пользователей
$users_exist = false;
try {
    $stmt = $conn->query("SELECT COUNT(*) FROM users");
    $count = (int) $stmt->fetchColumn();
    $users_exist = ($count > 0);
} catch (PDOException $e) {
    if ($e->getCode() === '42S02') {
        try {
            $sql = "CREATE TABLE IF NOT EXISTS users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                username VARCHAR(255) NOT NULL UNIQUE,
                password VARCHAR(255) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
            $conn->exec($sql);
            $users_exist = false;
        } catch (PDOException $createEx) {
            error_log('Users table creation error: ' . $createEx->getMessage());
            http_response_code(500);
            die('Ошибка базы данных. Попробуйте позже.');
        }
    } else {
        error_log('Users check error: ' . $e->getMessage());
        http_response_code(500);
        die('Ошибка базы данных. Попробуйте позже.');
    }
}

$error = null;

// Обработка форм
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Пожалуйста, заполните все поля';
    } else {
        try {
            if (!$users_exist) {
                // Регистрация первого администратора с хэшированием пароля
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("INSERT INTO users (username, password) VALUES (?, ?)");
                if ($stmt->execute([$username, $passwordHash])) {
                    session_regenerate_id(true);
                    $_SESSION['admin_logged_in'] = true;
                    $_SESSION['user_id'] = (int) $conn->lastInsertId();
                    $_SESSION['username'] = $username;
                    header('Location: admin.php');
                    exit();
                } else {
                    $error = 'Ошибка при регистрации';
                }
            } else {
                // Вход существующего пользователя: password_verify + плавная миграция legacy plaintext
                $stmt = $conn->prepare("SELECT id, username, password FROM users WHERE username = ? LIMIT 1");
                $stmt->execute([$username]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                $authenticated = false;
                $needsRehash = false;

                if ($user) {
                    $storedPassword = (string) ($user['password'] ?? '');
                    if (password_verify($password, $storedPassword)) {
                        $authenticated = true;
                        if (password_needs_rehash($storedPassword, PASSWORD_DEFAULT)) {
                            $needsRehash = true;
                        }
                    } elseif ($storedPassword !== '' && hash_equals($storedPassword, $password)) {
                        // Legacy plaintext fallback: принимаем один раз и перехэшируем
                        $authenticated = true;
                        $needsRehash = true;
                    }
                }

                if ($authenticated) {
                    if ($needsRehash) {
                        try {
                            $newHash = password_hash($password, PASSWORD_DEFAULT);
                            $upd = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
                            $upd->execute([$newHash, $user['id']]);
                        } catch (PDOException $rehashEx) {
                            error_log('Password rehash error: ' . $rehashEx->getMessage());
                        }
                    }

                    session_regenerate_id(true);
                    $_SESSION['admin_logged_in'] = true;
                    $_SESSION['user_id'] = (int) $user['id'];
                    $_SESSION['username'] = $user['username'];
                    header('Location: admin.php');
                    exit();
                } else {
                    $error = 'Неверный логин или пароль';
                }
            }
        } catch (PDOException $e) {
            error_log('Auth error in index.php: ' . $e->getMessage());
            $error = 'Ошибка базы данных. Попробуйте позже.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $users_exist ? 'Вход в систему' : 'Регистрация администратора'; ?> — StanDigital PNL</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="css/style.css">
    <style>
        :root {
            --bg-base: #060B11;
            --bg-deep: #0A141E;
            --bg-card: rgba(16, 29, 43, 0.76);
            --bg-input: rgba(8, 16, 26, 0.82);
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
            min-height: 100%;
            margin: 0;
            padding: 0;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: linear-gradient(155deg, var(--bg-base) 0%, var(--bg-deep) 55%, #07131C 100%);
            color: var(--text-primary);
            color-scheme: dark;
        }
        .auth-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            pointer-events: none;
            overflow: hidden;
            background:
                radial-gradient(ellipse 65% 50% at 15% 15%, rgba(20, 75, 83, 0.40) 0%, transparent 65%),
                radial-gradient(ellipse 50% 45% at 85% 20%, rgba(201, 169, 110, 0.16) 0%, transparent 62%),
                radial-gradient(ellipse 55% 50% at 75% 85%, rgba(13, 45, 54, 0.45) 0%, transparent 68%);
        }
        .auth-backdrop svg {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .auth-stage {
            position: relative;
            z-index: 1;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
        }
        .auth-glass-card {
            width: 100%;
            max-width: 420px;
            padding: 36px 32px 32px;
            border-radius: 22px;
            background: var(--bg-card);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: 1px solid var(--border-glass);
            box-shadow:
                inset 0 1px 0 var(--border-highlight),
                0 24px 64px rgba(0, 0, 0, 0.55);
        }
        .auth-brand {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            margin-bottom: 26px;
        }
        .auth-emblem {
            width: 54px;
            height: 54px;
            border-radius: 16px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 14px;
            background: linear-gradient(145deg, rgba(212, 175, 106, 0.22), rgba(20, 184, 166, 0.16));
            border: 1px solid rgba(212, 175, 106, 0.42);
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.35), inset 0 1px 0 rgba(231, 201, 138, 0.35);
        }
        .auth-eyebrow {
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: var(--accent-gold);
            margin-bottom: 6px;
        }
        .auth-title {
            margin: 0;
            font-size: 24px;
            font-weight: 700;
            color: var(--text-primary);
            letter-spacing: -0.02em;
        }
        .auth-title span {
            color: var(--accent-gold-light);
        }
        .auth-subtitle {
            margin: 8px 0 0;
            font-size: 13.5px;
            color: var(--text-secondary);
        }
        .auth-glass-card .login-form {
            margin: 0;
            padding: 0;
            background: transparent;
            box-shadow: none;
            border: none;
        }
        .auth-glass-card .form-group {
            margin-bottom: 16px;
        }
        .auth-glass-card .form-group label {
            display: block;
            margin-bottom: 7px;
            font-size: 12.5px;
            font-weight: 500;
            color: var(--text-secondary);
        }
        .auth-glass-card input[type="text"],
        .auth-glass-card input[type="password"] {
            width: 100%;
            margin: 0;
            padding: 12px 14px;
            border-radius: 12px;
            border: 1px solid rgba(255, 255, 255, 0.12);
            background: var(--bg-input);
            color: var(--text-primary);
            font-size: 14.5px;
            outline: none;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }
        .auth-glass-card input::placeholder {
            color: var(--text-muted);
        }
        .auth-glass-card input:focus {
            border-color: var(--accent-teal);
            box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        }
        .auth-glass-card button[type="submit"] {
            width: 100%;
            margin-top: 8px;
            padding: 13px 18px;
            border-radius: 12px;
            border: 1px solid rgba(94, 234, 212, 0.45);
            background: linear-gradient(135deg, var(--accent-teal-dark) 0%, var(--accent-teal) 100%);
            color: #042126 !important;
            font-size: 14.5px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 8px 24px rgba(20, 184, 166, 0.28);
            transition: transform 0.15s ease, box-shadow 0.2s ease, filter 0.2s ease;
        }
        .auth-glass-card button[type="submit"]:hover {
            filter: brightness(1.06);
            box-shadow: 0 12px 28px rgba(45, 212, 191, 0.36);
            transform: translateY(-1px);
        }
        .auth-glass-card .error-message {
            margin: 0 0 18px;
            padding: 11px 14px;
            border-radius: 11px;
            background: rgba(248, 113, 113, 0.14);
            border: 1px solid rgba(248, 113, 113, 0.38);
            color: #FCA5A5;
            font-size: 13.5px;
            text-align: center;
        }
        .auth-footer {
            margin-top: 22px;
            padding-top: 16px;
            border-top: 1px solid rgba(255, 255, 255, 0.07);
            text-align: center;
            font-size: 12px;
            color: var(--text-muted);
        }
    </style>
</head>
<body class="pnl-dark-theme">
    <div class="auth-backdrop" aria-hidden="true">
        <svg viewBox="0 0 1600 1000" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
            <defs>
                <linearGradient id="idxWaveTeal" x1="0%" y1="0%" x2="100%" y2="100%">
                    <stop offset="0%" stop-color="#144B53" stop-opacity="0.38"/>
                    <stop offset="100%" stop-color="#060B11" stop-opacity="0"/>
                </linearGradient>
                <linearGradient id="idxWaveGold" x1="0%" y1="0%" x2="100%" y2="0%">
                    <stop offset="0%" stop-color="#C9A96E" stop-opacity="0"/>
                    <stop offset="50%" stop-color="#E5C98E" stop-opacity="0.20"/>
                    <stop offset="100%" stop-color="#C9A96E" stop-opacity="0"/>
                </linearGradient>
            </defs>
            <path d="M-100,280 C260,120 620,400 1040,220 C1340,95 1510,200 1700,140 L1700,-50 L-100,-50 Z" fill="url(#idxWaveTeal)"/>
            <path d="M-80,340 C310,200 660,440 1060,260 C1320,145 1490,235 1680,180" fill="none" stroke="url(#idxWaveGold)" stroke-width="2.2"/>
            <path d="M-80,720 C360,580 760,790 1160,620 C1400,520 1530,585 1680,530" fill="none" stroke="url(#idxWaveGold)" stroke-width="1.6"/>
        </svg>
    </div>

    <div class="auth-stage">
        <div class="auth-glass-card">
            <div class="auth-brand">
                <div class="auth-emblem" aria-hidden="true">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M12 2.5L20.5 7.5V16.5L12 21.5L3.5 16.5V7.5L12 2.5Z" stroke="#E7C98A" stroke-width="1.7"/>
                        <path d="M12 6.5L16.8 12L12 17.5L7.2 12L12 6.5Z" fill="#2DD4BF"/>
                    </svg>
                </div>
                <div class="auth-eyebrow">StanDigital PNL Hub</div>
                <h1 class="auth-title">
                    <?php if ($users_exist): ?>
                        Панель <span>управления</span>
                    <?php else: ?>
                        Создание <span>администратора</span>
                    <?php endif; ?>
                </h1>
                <p class="auth-subtitle">
                    <?php echo $users_exist ? 'Войдите для доступа к финансовой аналитике' : 'Задайте учетные данные первого администратора'; ?>
                </p>
            </div>

            <form class="login-form" method="post" action="">
                <?php if ($error !== null): ?>
                    <div class="error-message"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="username"><?php echo $users_exist ? 'Логин' : 'Логин администратора'; ?></label>
                    <input type="text" id="username" name="username"
                           placeholder="<?php echo $users_exist ? 'Введите логин' : 'Создайте логин'; ?>"
                           required autocomplete="username"
                           value="<?php echo isset($_POST['username']) ? htmlspecialchars((string) $_POST['username'], ENT_QUOTES, 'UTF-8') : ''; ?>">
                </div>
                <div class="form-group">
                    <label for="password">Пароль</label>
                    <input type="password" id="password" name="password"
                           placeholder="<?php echo $users_exist ? 'Введите пароль' : 'Создайте пароль'; ?>"
                           required autocomplete="<?php echo $users_exist ? 'current-password' : 'new-password'; ?>">
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <button type="submit">
                        <?php echo $users_exist ? 'Войти в панель' : 'Зарегистрироваться'; ?>
                    </button>
                </div>
            </form>

            <div class="auth-footer">
                Защищённое подключение &bull; StanDigital
            </div>
        </div>
    </div>
</body>
</html>
