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
            --bg: #f1f5f9;
            --card: #ffffff;
            --text: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --success-bg: #ecfdf5;
            --success-text: #065f46;
            --success-border: #a7f3d0;
            --danger-bg: #fef2f2;
            --danger-text: #991b1b;
            --danger-border: #fecaca;
            --warn-bg: #fffbeb;
            --warn-text: #92400e;
            --warn-border: #fde68a;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 32px 16px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
            background: linear-gradient(135deg, #eef2ff 0%, #f8fafc 55%, #ecfeff 100%);
            color: var(--text);
            min-height: 100vh;
            line-height: 1.5;
        }
        .installer-wrap {
            max-width: 760px;
            margin: 0 auto;
        }
        .installer-header {
            text-align: center;
            margin-bottom: 24px;
        }
        .installer-badge {
            display: inline-block;
            padding: 4px 12px;
            border-radius: 999px;
            background: #dbeafe;
            color: #1e40af;
            font-size: 12px;
            font-weight: 600;
            letter-spacing: 0.03em;
            text-transform: uppercase;
            margin-bottom: 10px;
        }
        .installer-header h1 {
            margin: 0 0 8px;
            font-size: 28px;
            font-weight: 700;
            color: var(--text);
        }
        .installer-header p {
            margin: 0;
            color: var(--muted);
            font-size: 15px;
        }
        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 24px;
            box-shadow: 0 10px 25px -10px rgba(15, 23, 42, 0.08);
            margin-bottom: 20px;
        }
        .card-title {
            margin: 0 0 14px;
            font-size: 18px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .step-num {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 26px;
            height: 26px;
            border-radius: 50%;
            background: var(--primary);
            color: #fff;
            font-size: 13px;
            font-weight: 700;
            flex-shrink: 0;
        }
        .alert {
            padding: 14px 16px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 14px;
            border: 1px solid transparent;
        }
        .alert-danger {
            background: var(--danger-bg);
            color: var(--danger-text);
            border-color: var(--danger-border);
        }
        .alert-success {
            background: var(--success-bg);
            color: var(--success-text);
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
            padding: 10px 12px;
            border-radius: 8px;
            background: #f8fafc;
            border: 1px solid var(--border);
            font-size: 14px;
        }
        .status-pill {
            padding: 2px 10px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 600;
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
            font-size: 13px;
            font-weight: 600;
            color: #334155;
            margin-bottom: 6px;
        }
        .field input[type="text"],
        .field input[type="number"],
        .field input[type="password"],
        .field input[type="url"] {
            width: 100%;
            padding: 10px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            color: var(--text);
            background: #fff;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .field input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.15);
        }
        .field-hint {
            margin-top: 4px;
            font-size: 12px;
            color: var(--muted);
        }
        .checkbox-row {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
            color: #334155;
            margin-top: 4px;
        }
        .checkbox-row input {
            width: 16px;
            height: 16px;
            accent-color: var(--primary);
        }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 12px 22px;
            border-radius: 10px;
            border: none;
            font-size: 15px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: background 0.15s, transform 0.1s;
        }
        .btn-primary {
            background: var(--primary);
            color: #fff;
            width: 100%;
        }
        .btn-primary:hover { background: var(--primary-hover); }
        .btn-primary:disabled {
            background: #94a3b8;
            cursor: not-allowed;
        }
        .summary-list {
            list-style: none;
            padding: 0;
            margin: 14px 0 0;
        }
        .summary-list li {
            padding: 8px 0;
            border-bottom: 1px solid var(--border);
            font-size: 14px;
            display: flex;
            justify-content: space-between;
            gap: 12px;
        }
        .summary-list li:last-child { border-bottom: none; }
        code {
            background: #f1f5f9;
            padding: 2px 6px;
            border-radius: 5px;
            font-size: 13px;
            color: #0f172a;
        }
        .muted-note {
            font-size: 13px;
            color: var(--muted);
            margin-top: 12px;
        }
    </style>
</head>
<body>
<div class="installer-wrap">
    <div class="installer-header">
        <span class="installer-badge">Мастер установки</span>
        <h1>CRM / PNL Панель управления</h1>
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
        <div class="card">
            <h2 class="card-title">Установщик заблокирован</h2>
            <div class="alert alert-warning">
                Приложение уже установлено — обнаружен файл <code>config/local.php</code> или <code>install.lock</code>. Повторный запуск мастера установки заблокирован в целях безопасности.
            </div>
            <p><strong>Что можно сделать:</strong></p>
            <ul>
                <li>Для входа в систему перейдите на страницу авторизации.</li>
                <li>Для максимальной безопасности удалите <code>install.php</code> с сервера.</li>
                <li>Если вам действительно нужна повторная установка, удалите файлы <code>config/local.php</code> и <code>install.lock</code> (если он существует), а затем обновите эту страницу.</li>
            </ul>
            <div style="margin-top: 18px;">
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

            <div class="card">
                <h2 class="card-title"><span class="step-num">3</span> Провайдер Elbrus (опционально)</h2>
                <p class="muted-note" style="margin-top: 0;">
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
