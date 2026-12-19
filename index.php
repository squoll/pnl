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
    <title><?php echo $users_exist ? 'Вход в систему' : 'Регистрация администратора'; ?></title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>
    <div class="container">
        <div class="site-logo">
            <img src="images/log.png" alt="Логотип сайта" class="site-logo-img">
        </div>
        <form class="login-form" method="post" action="">
            <h1 class="text-center">
                <?php echo $users_exist ? 'Панель управления' : 'Регистрация администратора'; ?>
            </h1>
            <?php if ($error !== null): ?>
                <div class="error-message"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>
            <div class="form-group">
                <input type="text" name="username"
                       placeholder="<?php echo $users_exist ? 'Логин' : 'Создайте логин'; ?>"
                       required
                       value="<?php echo isset($_POST['username']) ? htmlspecialchars((string) $_POST['username'], ENT_QUOTES, 'UTF-8') : ''; ?>">
            </div>
            <div class="form-group">
                <input type="password" name="password"
                       placeholder="<?php echo $users_exist ? 'Пароль' : 'Создайте пароль'; ?>"
                       required>
            </div>
            <div class="form-group">
                <button type="submit">
                    <?php echo $users_exist ? 'Войти' : 'Зарегистрироваться'; ?>
                </button>
            </div>
        </form>
    </div>
</body>
</html>
