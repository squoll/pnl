<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/config/db.php';

if (!empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true) {
    header('Location: admin.php');
    exit();
}

$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        $error = 'Пожалуйста, заполните все поля';
    } else {
        try {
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
                        error_log('Password rehash error in login.php: ' . $rehashEx->getMessage());
                    }
                }

                session_regenerate_id(true);
                $_SESSION['admin_logged_in'] = true;
                $_SESSION['user_id'] = (int) $user['id'];
                $_SESSION['username'] = $user['username'];
                header('Location: admin.php');
                exit();
            }

            $error = 'Неверный логин или пароль';
        } catch (PDOException $e) {
            error_log('Login error: ' . $e->getMessage());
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
    <title>Вход в панель администратора</title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <div class="auth-form">
        <h2>Вход в систему</h2>
        <?php if ($error !== null): ?>
            <div class="error"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
        <div class="login-logo">
            <img src="images/log.png" alt="Логотип сайта" class="login-logo-img">
        </div>
        <form class="login-form" method="post" action="">
            <input type="text" name="username" placeholder="Логин" required
                   value="<?php echo isset($_POST['username']) ? htmlspecialchars((string) $_POST['username'], ENT_QUOTES, 'UTF-8') : ''; ?>">
            <input type="password" name="password" placeholder="Пароль" required>
            <button type="submit">Войти</button>
        </form>
    </div>
</body>
</html>
