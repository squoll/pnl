<?php
/**
 * Мастер первоначальной установки CRM / PNL админ-панели.
 *
 * После успешной установки рекомендуется удалить этот файл с сервера.
 * Для повторной установки удалите `config/local.php` и `install.lock`.
 */

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');

$rootDir         = __DIR__;
$configDir       = $rootDir . '/config';
$localConfigPath = $configDir . '/local.php';
$lockFilePath    = $rootDir . '/install.lock';
$uploadsDir      = $rootDir . '/uploads';
$schemaPath      = $rootDir . '/database.sql';

/**
 * Безопасное экранирование HTML.
 */
function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Проверка, установлена ли уже панель.
 */
function isAlreadyInstalled(string $localConfigPath, string $lockFilePath): bool
{
    if (is_file($lockFilePath)) {
        return true;
    }
    if (is_file($localConfigPath)) {
        $cfg = @include $localConfigPath;
        if (is_array($cfg) && (!empty($cfg['installed']) || !empty($cfg['db']['dbname']))) {
            return true;
        }
    }
    return false;
}

/**
 * Разбиение SQL-файла на отдельные исполняемые инструкции с учетом кавычек и комментариев.
 *
 * @return string[]
 */
function splitSqlStatements(string $sql): array
{
    $statements = [];
    $buffer     = '';
    $length     = strlen($sql);
    $inSingle   = false;
    $inDouble   = false;
    $inBacktick = false;

    for ($i = 0; $i < $length; $i++) {
        $ch   = $sql[$i];
        $next = ($i + 1 < $length) ? $sql[$i + 1] : '';

        if (!$inSingle && !$inDouble && !$inBacktick) {
            // Однострочный комментарий -- ...
            if ($ch === '-' && $next === '-') {
                $newlinePos = strpos($sql, "\n", $i + 2);
                if ($newlinePos === false) {
                    break;
                }
                $i = $newlinePos;
                continue;
            }
            // Однострочный комментарий # ...
            if ($ch === '#') {
                $newlinePos = strpos($sql, "\n", $i + 1);
                if ($newlinePos === false) {
                    break;
                }
                $i = $newlinePos;
                continue;
            }
            // Блочный комментарий /* ... */
            if ($ch === '/' && $next === '*') {
                $endPos = strpos($sql, '*/', $i + 2);
                if ($endPos === false) {
                    break;
                }
                $i = $endPos + 1;
                continue;
            }
        }

        // Обработка кавычек и экранирования
        if ($ch === "'" && !$inDouble && !$inBacktick) {
            $buffer .= $ch;
            if ($inSingle && $next === "'") {
                $buffer .= $next;
                $i++;
                continue;
            }
            $inSingle = !$inSingle;
            continue;
        }

        if ($ch === '"' && !$inSingle && !$inBacktick) {
            $buffer .= $ch;
            if ($inDouble && $next === '"') {
                $buffer .= $next;
                $i++;
                continue;
            }
            $inDouble = !$inDouble;
            continue;
        }

        if ($ch === '`' && !$inSingle && !$inDouble) {
            $buffer .= $ch;
            $inBacktick = !$inBacktick;
            continue;
        }

        if (($inSingle || $inDouble) && $ch === '\\' && $next !== '') {
            $buffer .= $ch . $next;
            $i++;
            continue;
        }

        if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $trimmed = trim($buffer);
            if ($trimmed !== '') {
                $statements[] = $trimmed;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $trimmed = trim($buffer);
    if ($trimmed !== '') {
        $statements[] = $trimmed;
    }

    return $statements;
}

// Проверяем блокировку установки
$isInstalled = isAlreadyInstalled($localConfigPath, $lockFilePath);

if ($isInstalled) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(403);
    }
}

// Генерация CSRF-токена
if (empty($_SESSION['install_csrf'])) {
    try {
        $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
    } catch (Exception $e) {
        $_SESSION['install_csrf'] = hash('sha256', uniqid((string) mt_rand(), true));
    }
}
$csrfToken = $_SESSION['install_csrf'];

// Проверка системных требований
$minPhpVersion = '7.4.0';
$phpVersionOk  = version_compare(PHP_VERSION, $minPhpVersion, '>=');

$requiredExtensions = [
    'pdo'       => 'PDO (работа с базой данных)',
    'pdo_mysql' => 'PDO MySQL (драйвер MySQL/MariaDB)',
    'curl'      => 'cURL (интеграция с провайдерами и геокодинг)',
    'mbstring'  => 'mbstring (корректная работа с UTF-8 / кириллицей)',
    'json'      => 'JSON (AJAX API и обмен данными)',
];

$checks = [
    [
        'label'    => 'Версия PHP >= ' . $minPhpVersion . ' (текущая: ' . PHP_VERSION . ')',
        'ok'       => $phpVersionOk,
        'required' => true,
    ],
];

foreach ($requiredExtensions as $ext => $desc) {
    $checks[] = [
        'label'    => 'Расширение ' . $ext . ' — ' . $desc,
        'ok'       => extension_loaded($ext),
        'required' => true,
    ];
}

$configWritable = is_dir($configDir) ? is_writable($configDir) : is_writable($rootDir);
$uploadsWritable = is_dir($uploadsDir) ? is_writable($uploadsDir) : is_writable($rootDir);
$schemaReadable = is_file($schemaPath) && is_readable($schemaPath);

$checks[] = [
    'label'    => 'Права на запись в директорию config/ (для создания config/local.php)',
    'ok'       => $configWritable,
    'required' => true,
];
$checks[] = [
    'label'    => 'Права на запись в директорию uploads/ (для загрузки PDF-счетов и выписок)',
    'ok'       => $uploadsWritable,
    'required' => true,
];
$checks[] = [
    'label'    => 'Наличие и доступность файла схемы database.sql',
    'ok'       => $schemaReadable,
    'required' => true,
];

$allRequirementsMet = true;
foreach ($checks as $check) {
    if ($check['required'] && !$check['ok']) {
        $allRequirementsMet = false;
        break;
    }
}

// Значения полей по умолчанию (пароли никогда не подставляем обратно в HTML)
$form = [
    'db_host'            => 'localhost',
    'db_port'            => '3306',
    'db_name'            => 'pnl_crm',
    'db_user'            => 'root',
    'create_db'          => true,
    'admin_user'         => 'admin',
    'elbrus_url'         => 'https://streaming-elbrus.su',
    'elbrus_balance_url' => 'https://streaming-elbrus.su/lk/balance',
    'elbrus_api_url'     => '',
    'elbrus_email'       => '',
];

$errors          = [];
$installSuccess  = false;
$installSummary  = [];

if (!$isInstalled && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        $errors[] = 'Ошибка проверки безопасности (CSRF-токен). Обновите страницу и повторите попытку.';
    }

    if (!$allRequirementsMet) {
        $errors[] = 'Не выполнены обязательные системные требования сервера. Устраните проблемы из списка выше.';
    }

    $form['db_host']            = trim((string) ($_POST['db_host'] ?? 'localhost'));
    $form['db_port']            = trim((string) ($_POST['db_port'] ?? '3306'));
    $form['db_name']            = trim((string) ($_POST['db_name'] ?? ''));
    $form['db_user']            = trim((string) ($_POST['db_user'] ?? ''));
    $dbPass                     = (string) ($_POST['db_pass'] ?? '');
    $form['create_db']          = !empty($_POST['create_db']);

    $form['admin_user']         = trim((string) ($_POST['admin_user'] ?? ''));
    $adminPass                  = (string) ($_POST['admin_pass'] ?? '');
    $adminPassConfirm           = (string) ($_POST['admin_pass_confirm'] ?? '');

    $form['elbrus_url']         = trim((string) ($_POST['elbrus_url'] ?? 'https://streaming-elbrus.su'));
    $form['elbrus_balance_url'] = trim((string) ($_POST['elbrus_balance_url'] ?? 'https://streaming-elbrus.su/lk/balance'));
    $form['elbrus_api_url']     = trim((string) ($_POST['elbrus_api_url'] ?? ''));
    $elbrusApiKey               = trim((string) ($_POST['elbrus_api_key'] ?? ''));
    $form['elbrus_email']       = trim((string) ($_POST['elbrus_email'] ?? ''));
    $elbrusPassword             = (string) ($_POST['elbrus_password'] ?? '');

    // Валидация параметров БД
    if ($form['db_host'] === '') {
        $errors[] = 'Укажите хост базы данных.';
    }
    $dbPortInt = filter_var($form['db_port'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);
    if ($dbPortInt === false) {
        $errors[] = 'Укажите корректный порт базы данных (от 1 до 65535).';
    }
    if ($form['db_name'] === '' || !preg_match('/^[a-zA-Z0-9_$-]{1,64}$/', $form['db_name'])) {
        $errors[] = 'Имя базы данных может содержать только латинские буквы, цифры, дефис и подчеркивание (до 64 символов).';
    }
    if ($form['db_user'] === '') {
        $errors[] = 'Укажите имя пользователя базы данных.';
    }

    // Валидация администратора
    $adminUserLen = function_exists('mb_strlen') ? mb_strlen($form['admin_user']) : strlen($form['admin_user']);
    if ($adminUserLen < 3 || $adminUserLen > 100) {
        $errors[] = 'Логин администратора должен содержать от 3 до 100 символов.';
    }
    if (strlen($adminPass) < 8) {
        $errors[] = 'Пароль администратора должен содержать не менее 8 символов.';
    }
    if ($adminPass !== $adminPassConfirm) {
        $errors[] = 'Пароль администратора и подтверждение не совпадают.';
    }

    if (empty($errors)) {
        $pdo = null;
        try {
            $pdoOptions = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];

            if ($form['create_db']) {
                $serverDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $form['db_host'], $dbPortInt);
                $serverPdo = new PDO($serverDsn, $form['db_user'], $dbPass, $pdoOptions);
                $safeDbName = '`' . str_replace('`', '``', $form['db_name']) . '`';
                $serverPdo->exec(
                    "CREATE DATABASE IF NOT EXISTS {$safeDbName} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
                );
                $serverPdo = null;
            }

            $dbDsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $form['db_host'],
                $dbPortInt,
                $form['db_name']
            );
            $pdo = new PDO($dbDsn, $form['db_user'], $dbPass, $pdoOptions);

            // Импорт схемы из database.sql
            $schemaSql = file_get_contents($schemaPath);
            if ($schemaSql === false) {
                throw new RuntimeException('Не удалось прочитать файл database.sql.');
            }

            $statements = splitSqlStatements($schemaSql);
            $executedCount = 0;
            try {
                foreach ($statements as $statement) {
                    $pdo->exec($statement);
                    $executedCount++;
                }
            } finally {
                try {
                    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
                } catch (Throwable $ignore) {
                }
            }

            // Создание или обновление администратора с безопасным password_hash()
            $passwordHash = password_hash($adminPass, PASSWORD_DEFAULT);
            if ($passwordHash === false) {
                throw new RuntimeException('Не удалось сгенерировать хэш пароля администратора.');
            }

            $checkUserStmt = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
            $checkUserStmt->execute([$form['admin_user']]);
            $existingAdminId = $checkUserStmt->fetchColumn();

            if ($existingAdminId) {
                $updateUserStmt = $pdo->prepare('UPDATE users SET password = ? WHERE id = ?');
                $updateUserStmt->execute([$passwordHash, $existingAdminId]);
                $adminAction = 'Обновлен существующий администратор';
            } else {
                $insertUserStmt = $pdo->prepare('INSERT INTO users (username, password) VALUES (?, ?)');
                $insertUserStmt->execute([$form['admin_user'], $passwordHash]);
                $adminAction = 'Создан администратор';
            }

            // Убеждаемся, что папки config/ и uploads/ существуют
            if (!is_dir($configDir) && !mkdir($configDir, 0755, true)) {
                throw new RuntimeException('Не удалось создать директорию config/.');
            }
            if (!is_dir($uploadsDir) && !mkdir($uploadsDir, 0755, true)) {
                throw new RuntimeException('Не удалось создать директорию uploads/.');
            }

            // Формируем config/local.php с безопасным var_export()
            $installedAt = date('Y-m-d H:i:s');
            $configArray = [
                'db' => [
                    'host'     => $form['db_host'],
                    'port'     => (int) $dbPortInt,
                    'dbname'   => $form['db_name'],
                    'username' => $form['db_user'],
                    'password' => $dbPass,
                    'charset'  => 'utf8mb4',
                ],
                'elbrus' => [
                    'url'         => $form['elbrus_url'] !== '' ? $form['elbrus_url'] : 'https://streaming-elbrus.su',
                    'balance_url' => $form['elbrus_balance_url'] !== '' ? $form['elbrus_balance_url'] : 'https://streaming-elbrus.su/lk/balance',
                    'api_url'     => $form['elbrus_api_url'],
                    'api_key'     => $elbrusApiKey,
                    'email'       => $form['elbrus_email'],
                    'password'    => $elbrusPassword,
                ],
                'debug'        => false,
                'installed'    => true,
                'installed_at' => $installedAt,
            ];

            $configContent = "<?php\n"
                . "/**\n"
                . " * Локальная конфигурация приложения (создана автоматически через install.php).\n"
                . " * Файл добавлен в .gitignore и не должен попадать в Git.\n"
                . " */\n\n"
                . 'return ' . var_export($configArray, true) . ";\n";

            if (file_put_contents($localConfigPath, $configContent, LOCK_EX) === false) {
                throw new RuntimeException('Не удалось записать файл config/local.php. Проверьте права на запись.');
            }
            @chmod($localConfigPath, 0600);

            // Создаем дополнительный lock-файл (если корень доступен для записи)
            @file_put_contents($lockFilePath, "installed_at={$installedAt}\n", LOCK_EX);

            $installSuccess = true;
            $installSummary = [
                'База данных'         => $form['db_host'] . ':' . $dbPortInt . ' / ' . $form['db_name'],
                'Импортировано SQL'   => $executedCount . ' инструкций из database.sql',
                'Учетная запись'      => $adminAction . ' «' . $form['admin_user'] . '» (пароль защищён password_hash)',
                'Конфигурация'        => 'config/local.php успешно сохранён и установщик заблокирован',
            ];
        } catch (PDOException $e) {
            $errors[] = 'Ошибка подключения или импорта базы данных: ' . $e->getMessage();
        } catch (Throwable $e) {
            $errors[] = 'Ошибка установки: ' . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Установка CRM / PNL Панели</title>
    <style>
        :root {
            color-scheme: dark;
            --bg-base: #060B11;
            --bg-deep: #0A141E;
            --bg-glass-shell: rgba(10, 19, 29, 0.76);
            --bg-card: rgba(16, 29, 43, 0.72);
            --bg-card-hover: rgba(20, 36, 52, 0.86);
            --bg-input: rgba(8, 16, 26, 0.80);
            --border-glass: rgba(255, 255, 255, 0.10);
            --border-glass-top: rgba(148, 185, 200, 0.18);
            --shadow-card: 0 10px 28px rgba(0, 0, 0, 0.36);
            --accent-teal: #2DD4BF;
            --accent-teal-strong: #14B8A6;
            --accent-teal-glow: #5EEAD4;
            --accent-blue: #38BDF8;
            --accent-gold: #D4AF6A;
            --accent-gold-light: #E7C98A;
            --text-primary: #F8FAFC;
            --text-secondary: #94A3B8;
            --text-muted: #64748B;
            --success-bg: rgba(16, 185, 129, 0.14);
            --success-text: #34D399;
            --success-border: rgba(52, 211, 153, 0.36);
            --danger-bg: rgba(248, 113, 113, 0.13);
            --danger-text: #F87171;
            --danger-border: rgba(248, 113, 113, 0.38);
            --warn-bg: rgba(212, 175, 106, 0.13);
            --warn-text: #E7C98A;
            --warn-border: rgba(212, 175, 106, 0.38);
            --radius-shell: 22px;
            --radius-card: 16px;
            --radius-control: 11px;
            --radius-pill: 9999px;
        }
        * { box-sizing: border-box; }
        html {
            background: var(--bg-base);
        }
        body {
            margin: 0;
            padding: 36px 16px 48px;
            font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: radial-gradient(circle at 12% 10%, rgba(20, 75, 83, 0.42) 0%, transparent 46%),
                        radial-gradient(circle at 86% 18%, rgba(201, 169, 110, 0.16) 0%, transparent 42%),
                        radial-gradient(circle at 75% 88%, rgba(13, 45, 54, 0.55) 0%, transparent 52%),
                        linear-gradient(155deg, var(--bg-base) 0%, var(--bg-deep) 55%, #07131D 100%);
            color: var(--text-primary);
            min-height: 100vh;
            line-height: 1.55;
            position: relative;
            overflow-x: hidden;
            -webkit-font-smoothing: antialiased;
        }
        /* Fluid ambient ocean-teal & champagne-gold waves */
        .ambient-backdrop {
            position: fixed;
            inset: 0;
            pointer-events: none;
            z-index: 0;
            overflow: hidden;
        }
        .ambient-backdrop svg {
            width: 100%;
            height: 100%;
            object-fit: cover;
            opacity: 0.72;
        }
        .installer-shell {
            position: relative;
            z-index: 1;
            max-width: 820px;
            margin: 0 auto;
            background: var(--bg-glass-shell);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            border: 1px solid var(--border-glass);
            border-top-color: var(--border-glass-top);
            border-radius: var(--radius-shell);
            padding: 32px;
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.55), inset 0 1px 0 rgba(255, 255, 255, 0.06);
        }
        @media (max-width: 620px) {
            body { padding: 16px 10px 28px; }
            .installer-shell { padding: 20px 16px; border-radius: 18px; }
        }
        .installer-header {
            text-align: center;
            margin-bottom: 28px;
        }
        .brand-emblem {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 52px;
            height: 52px;
            border-radius: 15px;
            margin-bottom: 14px;
            background: linear-gradient(145deg, rgba(212, 175, 106, 0.22), rgba(45, 212, 191, 0.14));
            border: 1px solid rgba(231, 201, 138, 0.42);
            box-shadow: 0 8px 24px rgba(212, 175, 106, 0.18), inset 0 1px 0 rgba(255, 255, 255, 0.16);
            color: var(--accent-gold-light);
        }
        .installer-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 14px;
            border-radius: var(--radius-pill);
            background: rgba(45, 212, 191, 0.12);
            border: 1px solid rgba(94, 234, 212, 0.30);
            color: var(--accent-teal-glow);
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            margin-bottom: 12px;
        }
        .installer-header h1 {
            margin: 0 0 8px;
            font-size: 28px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--text-primary);
        }
        .installer-header h1 .gold-accent {
            background: linear-gradient(135deg, var(--accent-gold-light) 0%, var(--accent-gold) 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }
        .installer-header p {
            margin: 0;
            color: var(--text-secondary);
            font-size: 14px;
        }
        .card {
            background: var(--bg-card);
            border: 1px solid var(--border-glass);
            border-top-color: var(--border-glass-top);
            border-radius: var(--radius-card);
            padding: 22px 24px;
            box-shadow: var(--shadow-card);
            margin-bottom: 18px;
            transition: background 0.2s ease, border-color 0.2s ease;
        }
        .card:last-child {
            margin-bottom: 0;
        }
        .card:hover {
            background: var(--bg-card-hover);
        }
        .card-gold {
            border-color: rgba(212, 175, 106, 0.26);
            border-top-color: rgba(231, 201, 138, 0.36);
            background: linear-gradient(160deg, rgba(212, 175, 106, 0.07) 0%, rgba(16, 29, 43, 0.76) 55%);
        }
        .card-title {
            margin: 0 0 16px;
            font-size: 17px;
            font-weight: 600;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .step-num {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            background: linear-gradient(135deg, rgba(45, 212, 191, 0.26), rgba(56, 189, 248, 0.16));
            border: 1px solid rgba(94, 234, 212, 0.45);
            color: var(--accent-teal-glow);
            font-size: 13px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            flex-shrink: 0;
            box-shadow: 0 0 14px rgba(45, 212, 191, 0.22);
        }
        .step-num-gold {
            background: linear-gradient(135deg, rgba(212, 175, 106, 0.26), rgba(231, 201, 138, 0.12));
            border-color: rgba(231, 201, 138, 0.48);
            color: var(--accent-gold-light);
            box-shadow: 0 0 14px rgba(212, 175, 106, 0.18);
        }
        .alert {
            padding: 14px 16px;
            border-radius: var(--radius-control);
            margin-bottom: 18px;
            font-size: 14px;
            border: 1px solid transparent;
            backdrop-filter: blur(10px);
        }
        .alert strong {
            color: var(--text-primary);
        }
        .alert-danger {
            background: var(--danger-bg);
            color: #FECACA;
            border-color: var(--danger-border);
        }
        .alert-success {
            background: var(--success-bg);
            color: #A7F3D0;
            border-color: var(--success-border);
        }
        .alert-warning {
            background: var(--warn-bg);
            color: var(--warn-text);
            border-color: var(--warn-border);
        }
        .alert ul {
            margin: 8px 0 0;
            padding-left: 20px;
        }
        .checks-list {
            list-style: none;
            padding: 0;
            margin: 0;
            display: grid;
            gap: 8px;
        }
        .check-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 10px 14px;
            border-radius: var(--radius-control);
            background: rgba(8, 16, 26, 0.62);
            border: 1px solid rgba(255, 255, 255, 0.07);
            font-size: 13.5px;
            color: var(--text-primary);
        }
        .status-pill {
            padding: 3px 11px;
            border-radius: var(--radius-pill);
            font-size: 11.5px;
            font-weight: 600;
            letter-spacing: 0.03em;
            white-space: nowrap;
        }
        .status-ok {
            background: var(--success-bg);
            color: var(--success-text);
            border: 1px solid var(--success-border);
        }
        .status-fail {
            background: var(--danger-bg);
            color: var(--danger-text);
            border: 1px solid var(--danger-border);
        }
        .grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        @media (max-width: 620px) {
            .grid-2 { grid-template-columns: 1fr; }
        }
        .field {
            margin-bottom: 14px;
        }
        .field label {
            display: block;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--text-secondary);
            margin-bottom: 6px;
            letter-spacing: 0.01em;
        }
        .field input[type="text"],
        .field input[type="number"],
        .field input[type="password"],
        .field input[type="url"] {
            width: 100%;
            padding: 10px 13px;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: var(--radius-control);
            font-size: 14px;
            color: var(--text-primary);
            background: var(--bg-input);
            font-variant-numeric: tabular-nums;
            transition: border-color 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
        }
        .field input::placeholder {
            color: var(--text-muted);
        }
        .field input:hover {
            border-color: rgba(255, 255, 255, 0.20);
        }
        .field input:focus {
            outline: none;
            border-color: var(--accent-teal);
            background: rgba(8, 18, 30, 0.94);
            box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.20);
        }
        .field-hint {
            margin-top: 5px;
            font-size: 12px;
            color: var(--text-muted);
        }
        .checkbox-row {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 13.5px;
            color: var(--text-secondary);
            margin-top: 6px;
            cursor: pointer;
        }
        .checkbox-row input {
            width: 17px;
            height: 17px;
            accent-color: var(--accent-teal);
            cursor: pointer;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 13px 22px;
            border-radius: var(--radius-control);
            border: 1px solid transparent;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: transform 0.15s ease, box-shadow 0.2s ease, filter 0.2s ease;
        }
        .btn-primary {
            background: linear-gradient(135deg, var(--accent-teal-strong) 0%, var(--accent-teal) 55%, var(--accent-blue) 100%);
            border-color: rgba(94, 234, 212, 0.55);
            color: #04131A;
            width: 100%;
            box-shadow: 0 8px 24px rgba(45, 212, 191, 0.28), inset 0 1px 0 rgba(255, 255, 255, 0.35);
        }
        .btn-primary:hover {
            filter: brightness(1.06);
            transform: translateY(-1px);
            box-shadow: 0 12px 30px rgba(45, 212, 191, 0.38), inset 0 1px 0 rgba(255, 255, 255, 0.45);
        }
        .btn-primary:active {
            transform: translateY(0);
        }
        .btn-primary:disabled {
            background: rgba(100, 116, 139, 0.28);
            border-color: rgba(255, 255, 255, 0.10);
            color: var(--text-muted);
            box-shadow: none;
            transform: none;
            filter: none;
            cursor: not-allowed;
        }
        .summary-list {
            list-style: none;
            padding: 0;
            margin: 14px 0 0;
        }
        .summary-list li {
            padding: 10px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            font-size: 14px;
            display: flex;
            justify-content: space-between;
            gap: 12px;
            font-variant-numeric: tabular-nums;
        }
        .summary-list li strong {
            color: var(--text-secondary);
            font-weight: 500;
        }
        .summary-list li span {
            color: var(--text-primary);
            text-align: right;
        }
        .summary-list li:last-child { border-bottom: none; }
        .info-list {
            margin: 8px 0 0;
            padding-left: 20px;
            color: var(--text-secondary);
            font-size: 14px;
        }
        .info-list li {
            margin-bottom: 6px;
        }
        code {
            background: rgba(8, 16, 26, 0.85);
            border: 1px solid rgba(255, 255, 255, 0.10);
            padding: 2px 7px;
            border-radius: 6px;
            font-size: 12.5px;
            color: var(--accent-teal-glow);
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        .muted-note {
            font-size: 13px;
            color: var(--text-secondary);
            margin-top: 12px;
            margin-bottom: 0;
        }
        ::-webkit-scrollbar { width: 8px; height: 8px; }
        ::-webkit-scrollbar-track { background: var(--bg-base); }
        ::-webkit-scrollbar-thumb {
            background: rgba(148, 163, 184, 0.25);
            border-radius: 999px;
        }
        ::-webkit-scrollbar-thumb:hover { background: rgba(45, 212, 191, 0.45); }
    </style>
</head>
<body>
<div class="ambient-backdrop" aria-hidden="true">
    <svg viewBox="0 0 1440 900" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
        <defs>
            <linearGradient id="waveTeal" x1="0%" y1="0%" x2="100%" y2="100%">
                <stop offset="0%" stop-color="#144B53" stop-opacity="0.45"/>
                <stop offset="55%" stop-color="#0D2D36" stop-opacity="0.28"/>
                <stop offset="100%" stop-color="#060B11" stop-opacity="0"/>
            </linearGradient>
            <linearGradient id="waveGold" x1="100%" y1="0%" x2="0%" y2="100%">
                <stop offset="0%" stop-color="#E5C98E" stop-opacity="0.22"/>
                <stop offset="45%" stop-color="#C9A96E" stop-opacity="0.10"/>
                <stop offset="100%" stop-color="#0A141E" stop-opacity="0"/>
            </linearGradient>
        </defs>
        <path d="M-80,260 C240,120 480,380 820,230 C1120,98 1280,260 1520,170 L1520,0 L-80,0 Z" fill="url(#waveTeal)"/>
        <path d="M-60,640 C260,510 560,760 920,610 C1180,500 1340,630 1520,560 L1520,960 L-60,960 Z" fill="url(#waveTeal)"/>
        <path d="M-40,390 C320,280 620,490 980,350 C1220,256 1350,360 1520,300" fill="none" stroke="url(#waveGold)" stroke-width="2.5"/>
        <path d="M-40,740 C290,620 680,820 1060,670 C1260,590 1380,690 1520,640" fill="none" stroke="url(#waveGold)" stroke-width="2"/>
    </svg>
</div>

<div class="installer-shell">
    <div class="installer-header">
        <div class="brand-emblem" aria-hidden="true">
            <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 2L3 7l9 5 9-5-9-5z"/>
                <path d="M3 17l9 5 9-5"/>
                <path d="M3 12l9 5 9-5"/>
            </svg>
        </div>
        <div><span class="installer-badge">Мастер установки</span></div>
        <h1>CRM / PNL <span class="gold-accent">Панель управления</span></h1>
        <p>Первоначальная настройка базы данных, администратора и параметров интеграции</p>
    </div>

    <?php if ($installSuccess): ?>
        <div class="card">
            <div class="alert alert-success">
                <strong>Установка успешно завершена!</strong> Все таблицы базы данных созданы, администратор добавлен, а конфигурация сохранена в <code>config/local.php</code>.
            </div>

            <ul class="summary-list">
                <?php foreach ($installSummary as $k => $v): ?>
                    <li>
                        <strong><?= h($k) ?></strong>
                        <span><?= h($v) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>

            <div class="alert alert-warning" style="margin-top: 18px;">
                <strong>Важно для безопасности:</strong>
                установщик уже заблокирован файлами <code>config/local.php</code> и <code>install.lock</code>, однако на боевом сервере рекомендуется полностью удалить файл <code>install.php</code>.
            </div>

            <a href="index.php" class="btn btn-primary">Перейти к входу в админ-панель</a>
        </div>

    <?php elseif ($isInstalled): ?>
        <div class="card card-gold">
            <h2 class="card-title"><span class="step-num step-num-gold">✓</span> Установщик заблокирован</h2>
            <div class="alert alert-warning">
                Приложение уже установлено — обнаружен файл <code>config/local.php</code> или <code>install.lock</code>. Повторный запуск мастера установки заблокирован в целях безопасности.
            </div>
            <p style="margin: 0 0 6px; color: var(--text-primary); font-weight: 600;">Что можно сделать:</p>
            <ul class="info-list">
                <li>Для входа в систему перейдите на страницу авторизации.</li>
                <li>Для максимальной безопасности удалите <code>install.php</code> с сервера.</li>
                <li>Если вам действительно нужна повторная установка, удалите файлы <code>config/local.php</code> и <code>install.lock</code> (если он существует), а затем обновите эту страницу.</li>
            </ul>
            <div style="margin-top: 20px;">
                <a href="index.php" class="btn btn-primary">Перейти к входу в панель</a>
            </div>
        </div>

    <?php else: ?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <strong>Не удалось выполнить установку:</strong>
                <ul>
                    <?php foreach ($errors as $err): ?>
                        <li><?= h($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 class="card-title"><span class="step-num">0</span> Проверка требований сервера</h2>
            <ul class="checks-list">
                <?php foreach ($checks as $check): ?>
                    <li class="check-item">
                        <span><?= h($check['label']) ?></span>
                        <span class="status-pill <?= $check['ok'] ? 'status-ok' : 'status-fail' ?>">
                            <?= $check['ok'] ? 'OK' : 'Требуется' ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <form method="post" action="install.php" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= h($csrfToken) ?>">

            <div class="card">
                <h2 class="card-title"><span class="step-num">1</span> Настройки базы данных (MySQL / MariaDB)</h2>
                <div class="grid-2">
                    <div class="field">
                        <label for="db_host">Хост БД *</label>
                        <input type="text" id="db_host" name="db_host" value="<?= h($form['db_host']) ?>" required>
                    </div>
                    <div class="field">
                        <label for="db_port">Порт БД *</label>
                        <input type="number" id="db_port" name="db_port" value="<?= h($form['db_port']) ?>" min="1" max="65535" required>
                    </div>
                </div>
                <div class="field">
                    <label for="db_name">Имя базы данных *</label>
                    <input type="text" id="db_name" name="db_name" value="<?= h($form['db_name']) ?>" required>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="db_user">Пользователь БД *</label>
                        <input type="text" id="db_user" name="db_user" value="<?= h($form['db_user']) ?>" required>
                    </div>
                    <div class="field">
                        <label for="db_pass">Пароль БД</label>
                        <input type="password" id="db_pass" name="db_pass" autocomplete="new-password">
                    </div>
                </div>
                <label class="checkbox-row">
                    <input type="checkbox" name="create_db" value="1" <?= $form['create_db'] ? 'checked' : '' ?>>
                    <span>Создать базу данных автоматически, если она ещё не существует</span>
                </label>
            </div>

            <div class="card">
                <h2 class="card-title"><span class="step-num">2</span> Учетная запись администратора</h2>
                <div class="field">
                    <label for="admin_user">Логин администратора *</label>
                    <input type="text" id="admin_user" name="admin_user" value="<?= h($form['admin_user']) ?>" minlength="3" required>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="admin_pass">Пароль администратора *</label>
                        <input type="password" id="admin_pass" name="admin_pass" minlength="8" autocomplete="new-password" required>
                        <div class="field-hint">Минимум 8 символов. Хранится в виде bcrypt/argon2 хэша.</div>
                    </div>
                    <div class="field">
                        <label for="admin_pass_confirm">Повторите пароль *</label>
                        <input type="password" id="admin_pass_confirm" name="admin_pass_confirm" minlength="8" autocomplete="new-password" required>
                    </div>
                </div>
            </div>

            <div class="card card-gold">
                <h2 class="card-title"><span class="step-num step-num-gold">3</span> Провайдер Elbrus (опционально)</h2>
                <p class="muted-note" style="margin-top: 0; margin-bottom: 14px;">
                    Можно оставить пустым и заполнить позже в файле <code>config/local.php</code>. Все учетные данные сохраняются локально и не попадают в Git.
                </p>
                <div class="grid-2">
                    <div class="field">
                        <label for="elbrus_url">Базовый URL провайдера</label>
                        <input type="url" id="elbrus_url" name="elbrus_url" value="<?= h($form['elbrus_url']) ?>">
                    </div>
                    <div class="field">
                        <label for="elbrus_balance_url">URL страницы баланса</label>
                        <input type="url" id="elbrus_balance_url" name="elbrus_balance_url" value="<?= h($form['elbrus_balance_url']) ?>">
                    </div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="elbrus_api_url">API URL (если предоставлен провайдером)</label>
                        <input type="url" id="elbrus_api_url" name="elbrus_api_url" value="<?= h($form['elbrus_api_url']) ?>" placeholder="https://...">
                    </div>
                    <div class="field">
                        <label for="elbrus_api_key">API Key / Bearer Token</label>
                        <input type="password" id="elbrus_api_key" name="elbrus_api_key" autocomplete="new-password">
                    </div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="elbrus_email">Email / Логин кабинета</label>
                        <input type="text" id="elbrus_email" name="elbrus_email" value="<?= h($form['elbrus_email']) ?>" placeholder="user@example.com">
                    </div>
                    <div class="field">
                        <label for="elbrus_password">Пароль кабинета</label>
                        <input type="password" id="elbrus_password" name="elbrus_password" autocomplete="new-password">
                    </div>
                </div>
            </div>

            <div class="card">
                <button type="submit" class="btn btn-primary" <?= $allRequirementsMet ? '' : 'disabled' ?>>
                    Установить панель и создать базу данных
                </button>
                <p class="muted-note">
                    Будет импортирована полная схема из <code>database.sql</code>, создан администратор и записан защищенный файл <code>config/local.php</code>.
                </p>
            </div>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
