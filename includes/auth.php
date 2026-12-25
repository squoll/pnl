<?php
// includes/auth.php - Защищенная аутентификация и управление сессией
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

// Время жизни сессии (30 минут)
$session_timeout = 1800;

// Подключаем конфигурацию базы данных (если еще не подключена)
if (!isset($conn)) {
    require_once __DIR__ . '/../config/db.php';
}

if (!function_exists('auth_is_subpath')) {
    function auth_is_subpath(): bool
    {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
        return (bool) preg_match('#/(pages|api)/#', $script);
    }
}

if (!function_exists('auth_is_api_request')) {
    function auth_is_api_request(): bool
    {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
        $isApiDir = strpos($script, '/api/') !== false;
        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
            && strtolower((string) $_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
        $acceptsJson = strpos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
        return $isApiDir || $isAjax || $acceptsJson;
    }
}

if (!function_exists('auth_login_url')) {
    function auth_login_url(string $query = ''): string
    {
        return (auth_is_subpath() ? '../login.php' : 'login.php') . $query;
    }
}

if (!function_exists('auth_send_unauthenticated')) {
    function auth_send_unauthenticated(string $query = '', string $message = 'Unauthorized'): void
    {
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
        $isBackupDownload = strpos($script, '/api/download_backup.php') !== false;

        if (auth_is_api_request() && !$isBackupDownload) {
            if (!headers_sent()) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode(['success' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
            exit();
        }

        header('Location: ' . auth_login_url($query));
        exit();
    }
}

// Объявление функций ДО их использования
function isLoggedIn()
{
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}

function requireAuth()
{
    if (!isLoggedIn()) {
        auth_send_unauthenticated('', 'Unauthorized');
    }
}

function logout()
{
    if (isset($_SESSION['user_id'])) {
        try {
            if (class_exists('Security')) {
                global $security;
                if ($security) {
                    $security->logSecurityEvent(
                        'logout',
                        $security->getClientIp(),
                        $_SESSION['username'] ?? null,
                        'Пользователь вышел из системы',
                        'low'
                    );
                }
            }
        } catch (Exception $e) {
            error_log('Error logging logout: ' . $e->getMessage());
        }
    }

    // Удаляем токен "Запомнить меня"
    try {
        global $security;
        if (isset($security) && method_exists($security, 'clearRememberToken')) {
            $security->clearRememberToken();
        }
    } catch (Throwable $e) {
        error_log('Error clearing remember token: ' . $e->getMessage());
    }

    // Очищаем сессию
    $_SESSION = [];

    // Удаляем куки сессии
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

    // Уничтожаем сессию
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }

    // Редирект или 401 JSON для API
    auth_send_unauthenticated('', 'Session terminated');
}

// Подключаем систему безопасности
require_once __DIR__ . '/security.php';
$security = new Security($conn);

// Проверяем таймаут сессии (для обычных сессий без "Запомнить меня")
if (empty($_SESSION['remember_me']) && isset($_SESSION['last_activity']) && (time() - (int) $_SESSION['last_activity']) > $session_timeout) {
    $wasLoggedIn = isLoggedIn();
    $_SESSION = [];
    session_unset();

    // Если есть валидный cookie "Запомнить меня" — бесшовно восстанавливаем сессию
    if (!$security->loginFromRememberCookie()) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        if ($wasLoggedIn) {
            auth_send_unauthenticated('?timeout=1', 'Session expired');
        }
    }
}

// Если сессия отсутствует (например, закрыли браузер или истек файл сессии) — пробуем восстановить по "Запомнить меня"
if (!isLoggedIn()) {
    $security->loginFromRememberCookie();
}

// Проверка безопасности сессии
if (isLoggedIn()) {
    if (!$security->secureSession()) {
        // При смене IP (например, Wi-Fi <-> мобильная сеть) пробуем восстановить по валидному токену "Запомнить меня"
        if (!$security->loginFromRememberCookie()) {
            logout();
            exit();
        }
    }
    if (empty($_SESSION['csrf_token'])) {
        $security->generateCsrfToken();
    }
}

// Обновляем время активности
if (session_status() === PHP_SESSION_ACTIVE) {
    $_SESSION['last_activity'] = time();
}

// Получение информации о текущем пользователе
function getCurrentUser()
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }

    global $conn;

    try {
        $stmt = $conn->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$_SESSION['user_id']]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log('Error getting user: ' . $e->getMessage());
        return null;
    }
}

// Проверка прав пользователя
function hasPermission($permission)
{
    $user = getCurrentUser();
    return $user !== null && $user !== false;
}

// Проверка необходимости смены пароля (90 дней)
function passwordChangeRequired()
{
    $user = getCurrentUser();

    if (!$user || empty($user['password_changed_at'])) {
        return false;
    }

    $changedAt = strtotime((string) $user['password_changed_at']);
    if ($changedAt === false) {
        return false;
    }

    $password_age = time() - $changedAt;
    $max_age = 90 * 24 * 60 * 60;

    return $password_age > $max_age;
}
