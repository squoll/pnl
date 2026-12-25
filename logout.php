<?php
// logout.php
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
    session_start();
}

// Логируем выход и удаляем токен "Запомнить меня"
if (isset($_SESSION['user_id']) || !empty($_COOKIE['iptv_remember'])) {
    require_once __DIR__ . '/config/db.php';
    require_once __DIR__ . '/includes/security.php';

    try {
        $sec = new Security($conn);
        if (isset($_SESSION['user_id'])) {
            $sec->logSecurityEvent(
                'logout',
                $sec->getClientIp(),
                $_SESSION['username'] ?? ('User#' . (int) $_SESSION['user_id']),
                'Пользователь вышел из системы',
                'low'
            );
        }
        $sec->clearRememberToken();
    } catch (Throwable $e) {
        error_log('Error logging logout: ' . $e->getMessage());
    }
}

// Полностью уничтожаем сессию
$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'] ?? '/',
        'domain'   => $params['domain'] ?? '',
        'secure'   => (bool) ($params['secure'] ?? false),
        'httponly' => (bool) ($params['httponly'] ?? true),
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

// Редирект на страницу входа
header('Location: login.php');
exit();
