<?php
/**
 * Подключение к базе данных и загрузка локальной конфигурации.
 *
 * Учетные данные хранятся исключительно в `config/local.php` (игнорируется Git).
 * Если `config/local.php` отсутствует, браузер перенаправляется на мастер установки `install.php`.
 */

$localConfigFile = __DIR__ . '/local.php';

if (!is_file($localConfigFile)) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Конфигурация не найдена: создайте config/local.php или запустите install.php.\n");
        exit(1);
    }

    $isAjax = (
        (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/ajax/') !== false)
        || (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
    );

    if ($isAjax) {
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

    // Вычисляем корректный относительный путь до install.php независимо от текущей подпапки
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $baseUrl = preg_replace('#/(pages|ajax|config|lib)$#', '', rtrim($scriptDir, '/'));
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
    die('Ошибка конфигурации: некорректный файл config/local.php. Переустановите приложение через install.php.');
}

$debugMode = !empty($appConfig['debug']);
ini_set('display_errors', $debugMode ? '1' : '0');
ini_set('display_startup_errors', $debugMode ? '1' : '0');
error_reporting(E_ALL);

if (!function_exists('pnl_get_config')) {
    /**
     * Возвращает загруженную конфигурацию или конкретную секцию (например, 'db', 'elbrus').
     */
    function pnl_get_config(?string $section = null)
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
$dbname   = (string) ($dbCfg['dbname'] ?? '');
$username = (string) ($dbCfg['username'] ?? '');
$password = (string) ($dbCfg['password'] ?? '');
$charset  = (string) ($dbCfg['charset'] ?? 'utf8mb4');

if ($dbname === '' || $username === '') {
    http_response_code(500);
    die('Ошибка конфигурации: не заполнены параметры подключения к базе данных в config/local.php.');
}

try {
    $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbname, $charset);
    $conn = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    // Псевдоним $pdo для совместимости со скриптами, использующими переменную $pdo
    $pdo = $conn;
} catch (PDOException $e) {
    error_log('Database connection error: ' . $e->getMessage());
    http_response_code(500);
    if ($debugMode) {
        die('Ошибка подключения к базе данных: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
    }
    die('Ошибка подключения к базе данных. Проверьте параметры в config/local.php.');
}
