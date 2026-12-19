<?php
/**
 * Подключение к базе данных и вспомогательные функции безопасности.
 *
 * Учетные данные БД и провайдеров хранятся строго в `config/local.php` (в `.gitignore`).
 * Если `config/local.php` отсутствует, пользователь автоматически перенаправляется на `install.php`.
 */

$localConfigFile = __DIR__ . '/local.php';

if (!is_file($localConfigFile)) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Конфигурация не найдена: создайте config/local.php или откройте install.php.\n");
        exit(1);
    }

    $isApiRequest = (
        (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false)
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
    );

    if ($isApiRequest) {
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success' => false,
            'error'   => 'Приложение не настроено. Запустите install.php для первоначальной установки.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $scriptDir  = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $baseUrl    = preg_replace('#/(pages|api|config|includes)$#', '', rtrim($scriptDir, '/'));
    $installUrl = ($baseUrl === '' ? '' : $baseUrl) . '/install.php';

    if (!headers_sent()) {
        header('Location: ' . $installUrl);
        exit;
    }

    echo '<meta http-equiv="refresh" content="0;url=' . htmlspecialchars($installUrl, ENT_QUOTES, 'UTF-8') . '">';
    echo 'Приложение не настроено. <a href="' . htmlspecialchars($installUrl, ENT_QUOTES, 'UTF-8') . '">Перейти к установке</a>.';
    exit;
}

$appConfig = require $localConfigFile;
if (!is_array($appConfig) || empty($appConfig['db']) || !is_array($appConfig['db'])) {
    http_response_code(500);
    die('Ошибка конфигурации: некорректный файл config/local.php. Проверьте настройки или запустите install.php.');
}

$show_detailed_errors = !empty($appConfig['debug']);

if (!function_exists('iptv_get_config')) {
    /**
     * Возвращает загруженную конфигурацию или указанную секцию ('db', 'elbrus', ...).
     */
    function iptv_get_config(?string $section = null)
    {
        global $appConfig;
        if ($section === null) {
            return $appConfig;
        }
        return $appConfig[$section] ?? [];
    }
}

$dbCfg    = $appConfig['db'];
$host     = (string) ($dbCfg['host'] ?? 'localhost');
$port     = (int) ($dbCfg['port'] ?? 3306);
$dbname   = (string) ($dbCfg['name'] ?? $dbCfg['dbname'] ?? '');
$username = (string) ($dbCfg['user'] ?? $dbCfg['username'] ?? '');
$password = (string) ($dbCfg['pass'] ?? $dbCfg['password'] ?? '');
$charset  = (string) ($dbCfg['charset'] ?? 'utf8mb4');

$cleanHost = $host;
if (strpos($host, ':') !== false) {
    [$parsedHost, $parsedPort] = explode(':', $host, 2);
    if (is_numeric($parsedPort)) {
        $cleanHost = $parsedHost;
        $port      = (int) $parsedPort;
    }
}

try {
    $dsn  = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $cleanHost, $port, $dbname, $charset);
    $conn = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // Псевдоним $pdo для совместимости со скриптами
    $pdo = $conn;

    // Устанавливаем таймаут для запросов
    $conn->exec('SET SESSION wait_timeout = 600');
} catch (PDOException $e) {
    error_log('[' . date('Y-m-d H:i:s') . '] DB Connection Error: ' . $e->getMessage());

    $error_message = $show_detailed_errors
        ? 'Ошибка подключения к базе данных: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8')
        : 'Ошибка подключения к базе данных. Проверьте параметры в config/local.php или обратитесь к администратору.';

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $error_message . "\n");
        exit(1);
    }

    $isApiRequest = (
        (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false)
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
    );

    http_response_code(500);
    if ($isApiRequest) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'error' => $error_message], JSON_UNESCAPED_UNICODE);
        exit;
    }

    die("<!DOCTYPE html>
<html lang=\"ru\">
<head>
    <meta charset=\"UTF-8\">
    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\">
    <title>Ошибка подключения к БД</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px; font-family: Inter, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; background: radial-gradient(circle at 20% 20%, rgba(20,75,83,0.45), transparent 50%), linear-gradient(155deg, #060B11 0%, #0A141E 100%); color: #F8FAFC; }
        .err-card { max-width: 480px; width: 100%; background: rgba(16, 29, 43, 0.78); backdrop-filter: blur(18px); border: 1px solid rgba(255,255,255,0.12); border-radius: 18px; padding: 32px; text-align: center; box-shadow: 0 20px 50px rgba(0,0,0,0.5); }
        h1 { margin: 0 0 12px; font-size: 22px; color: #E7C98A; }
        .err-msg { color: #FECACA; background: rgba(248,113,113,0.12); border: 1px solid rgba(248,113,113,0.35); border-radius: 11px; padding: 14px; margin: 16px 0 22px; font-size: 14px; line-height: 1.5; }
        .btn { display: inline-block; padding: 11px 22px; background: linear-gradient(135deg, #14B8A6, #2DD4BF); color: #04131A; font-weight: 600; text-decoration: none; border-radius: 11px; }
    </style>
</head>
<body>
    <div class=\"err-card\">
        <h1>Ошибка подключения</h1>
        <div class=\"err-msg\">{$error_message}</div>
        <a href=\"login.php\" class=\"btn\">Вернуться на страницу входа</a>
    </div>
</body>
</html>");
}

if (!function_exists('safeQuery')) {
    function safeQuery($sql, $params = [])
    {
        global $conn;
        try {
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            error_log('SQL Error: ' . $e->getMessage());
            throw new Exception('Ошибка выполнения запроса');
        }
    }
}

if (!function_exists('logSecurityAction')) {
    function logSecurityAction($user_id, $action, $details = '')
    {
        global $conn;
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        try {
            $stmt = $conn->prepare(
                "INSERT INTO security_logs (event_type, ip_address, username, description, created_at, severity)
                 VALUES (?, ?, ?, ?, NOW(), 'low')"
            );
            $stmt->execute([$action, $ip, 'user_' . $user_id, $details]);
        } catch (PDOException $e) {
            error_log('Security log error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('logAction')) {
    function logAction($action, $details = '')
    {
        logSecurityAction(0, $action, $details);
    }
}

if (!function_exists('isUserLocked')) {
    function isUserLocked($user_id)
    {
        global $conn;
        $stmt = $conn->prepare('SELECT locked_until FROM users WHERE id = ?');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();

        if ($user && $user['locked_until']) {
            $locked_until = strtotime($user['locked_until']);
            if (time() < $locked_until) {
                return true;
            }
            $conn->prepare('UPDATE users SET locked_until = NULL, login_attempts = 0 WHERE id = ?')
                 ->execute([$user_id]);
            return false;
        }
        return false;
    }
}

if (!function_exists('incrementFailedAttempts')) {
    function incrementFailedAttempts($user_id)
    {
        global $conn;
        $stmt = $conn->prepare('UPDATE users SET login_attempts = login_attempts + 1 WHERE id = ?');
        $stmt->execute([$user_id]);

        $stmt = $conn->prepare('SELECT login_attempts FROM users WHERE id = ?');
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();

        if ($user && (int) $user['login_attempts'] >= 5) {
            $lock_until = date('Y-m-d H:i:s', time() + 900);
            $conn->prepare('UPDATE users SET locked_until = ? WHERE id = ?')
                 ->execute([$lock_until, $user_id]);
        }
    }
}

if (!function_exists('resetFailedAttempts')) {
    function resetFailedAttempts($user_id)
    {
        global $conn;
        $conn->prepare('UPDATE users SET login_attempts = 0, locked_until = NULL, last_login = NOW() WHERE id = ?')
             ->execute([$user_id]);
    }
}
