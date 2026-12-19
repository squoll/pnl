<?php
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once BASE_PATH . '/config/db.php';

$is_direct_access = !isset($page);

// Проверка авторизации
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: ' . ($is_direct_access ? '../index.php' : 'index.php'));
    exit();
}

$maxUploadBytes = 10 * 1024 * 1024; // 10 MB

// Обработка формы загрузки выписки из банка
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_statement'])) {
    $invoice_id = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);
    $amount_received = filter_var($_POST['amount_received'] ?? null, FILTER_VALIDATE_FLOAT);
    $db_file_path = '';
    $saved_full_path = null;

    if ($invoice_id === false || $invoice_id <= 0 || $amount_received === false || $amount_received < 0) {
        $error_message = 'Пожалуйста, корректно заполните все обязательные поля.';
    } elseif (!isset($_FILES['bank_statement']) || !is_array($_FILES['bank_statement'])) {
        $error_message = 'Файл не был передан.';
    } elseif ($_FILES['bank_statement']['error'] !== UPLOAD_ERR_OK) {
        $uploadErrCode = (int) $_FILES['bank_statement']['error'];
        error_log("Bank statement upload error code: $uploadErrCode");
        $error_message = 'Ошибка загрузки файла (код ' . $uploadErrCode . ').';
    } else {
        $file_tmp = (string) $_FILES['bank_statement']['tmp_name'];
        $original_name = basename((string) ($_FILES['bank_statement']['name'] ?? ''));
        $file_size = (int) ($_FILES['bank_statement']['size'] ?? 0);
        $actual_size = is_file($file_tmp) ? (int) filesize($file_tmp) : 0;
        $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));

        if (!is_uploaded_file($file_tmp)) {
            $error_message = 'Некорректная загрузка файла.';
        } elseif ($file_size <= 0 || $actual_size <= 0 || $file_size > $maxUploadBytes || $actual_size > $maxUploadBytes) {
            $error_message = 'Размер файла должен быть от 1 байта до 10 МБ.';
        } elseif ($extension !== 'pdf') {
            $error_message = 'Разрешена загрузка только PDF-файлов (.pdf).';
        } else {
            // Проверка сигнатуры %PDF-
            $fh = @fopen($file_tmp, 'rb');
            $magicBytes = ($fh !== false) ? fread($fh, 5) : false;
            if ($fh !== false) {
                fclose($fh);
            }

            if ($magicBytes !== '%PDF-') {
                $error_message = 'Загруженный файл не является корректным PDF-документом.';
            } elseif (function_exists('finfo_open')) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mimeType = ($finfo !== false) ? finfo_file($finfo, $file_tmp) : false;
                if ($finfo !== false) {
                    finfo_close($finfo);
                }
                if ($mimeType !== 'application/pdf' && $mimeType !== 'application/x-pdf') {
                    $error_message = 'Недопустимый тип файла. Разрешен только application/pdf.';
                }
            }
        }

        if (empty($error_message)) {
            $upload_dir = BASE_PATH . '/uploads/';
            if (!is_dir($upload_dir)) {
                error_log("Директория $upload_dir не существует.");
                $error_message = 'Директория для загрузки не найдена.';
            } elseif (!is_writable($upload_dir)) {
                error_log("Директория $upload_dir недоступна для записи.");
                $error_message = 'Нет прав на запись в директорию загрузки.';
            } else {
                $rawStem = pathinfo($original_name, PATHINFO_FILENAME);
                $safeStem = preg_replace('/[^a-zA-Z0-9_\-]/', '_', (string) $rawStem);
                $safeStem = trim((string) $safeStem, '_-');
                if ($safeStem === '') {
                    $safeStem = 'statement';
                }
                $safeStem = substr($safeStem, 0, 60);
                try {
                    $randomSuffix = bin2hex(random_bytes(8));
                } catch (Exception $e) {
                    $randomSuffix = str_replace('.', '', uniqid('', true));
                }
                $safe_file_name = $safeStem . '_' . date('Ymd_His') . '_' . $randomSuffix . '.pdf';
                $saved_full_path = $upload_dir . $safe_file_name;
                $db_file_path = 'uploads/' . $safe_file_name;

                if (!move_uploaded_file($file_tmp, $saved_full_path)) {
                    $saved_full_path = null;
                    $error_message = 'Ошибка при сохранении загруженного файла.';
                    error_log('Ошибка move_uploaded_file в pages/bank.php');
                }
            }
        }
    }

    // Если ошибок нет, добавляем выписку в базу данных
    if (empty($error_message)) {
        try {
            $stmt = $conn->prepare("INSERT INTO bank_statements (invoice_id, amount_received, file_path) VALUES (?, ?, ?)");
            $stmt->execute([$invoice_id, $amount_received, $db_file_path]);
            $success_message = 'Выписка успешно загружена!';
        } catch (PDOException $e) {
            if ($saved_full_path !== null && is_file($saved_full_path)) {
                @unlink($saved_full_path);
            }
            error_log('Ошибка при добавлении выписки: ' . $e->getMessage());
            $error_message = 'Ошибка при добавлении выписки в базу данных.';
        }
    }
}

// Обработка удаления выписки
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_statement'])) {
    $statement_id = filter_var($_POST['statement_id'] ?? null, FILTER_VALIDATE_INT);

    if ($statement_id === false || $statement_id <= 0) {
        $error_message = 'Некорректный ID выписки.';
    } else {
        try {
            $stmt = $conn->prepare("SELECT file_path FROM bank_statements WHERE id = ?");
            $stmt->execute([$statement_id]);
            $statement = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($statement && !empty($statement['file_path'])) {
                $uploadsRoot = realpath(BASE_PATH . '/uploads');
                $rawPath = ltrim((string) $statement['file_path'], './\\');
                $candidate = BASE_PATH . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rawPath);
                $realCandidate = realpath($candidate);

                if ($uploadsRoot !== false && $realCandidate !== false && strpos($realCandidate, $uploadsRoot . DIRECTORY_SEPARATOR) === 0 && is_file($realCandidate)) {
                    if (!unlink($realCandidate)) {
                        $error_message = 'Ошибка при удалении файла выписки.';
                        error_log("Ошибка при удалении файла: $realCandidate");
                    }
                }
            }

            $stmt = $conn->prepare("DELETE FROM bank_statements WHERE id = ?");
            $stmt->execute([$statement_id]);
            $success_message = 'Выписка успешно удалена!';
        } catch (PDOException $e) {
            error_log('Ошибка при удалении выписки: ' . $e->getMessage());
            $error_message = 'Ошибка при удалении выписки.';
        }
    }
}

// Получаем счета
$invoices = [];
try {
    $stmt = $conn->query("SELECT * FROM invoices");
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Ошибка при получении счетов: ' . $e->getMessage());
    $error_message = 'Ошибка при получении списка счетов.';
}

// Получаем выписки из банка
$bank_statements = [];
try {
    $stmt = $conn->query("SELECT * FROM bank_statements");
    $bank_statements = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Ошибка при получении выписок: ' . $e->getMessage());
    $error_message = 'Ошибка при получении списка выписок.';
}

if ($is_direct_access):
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Выписки из банка</title>
    <link rel="stylesheet" href="../css/admin.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php endif; ?>
    <style>
        .bank-page h1, .bank-page h2 {
            color: #333;
        }
        .bank-page table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }
        .bank-page th, .bank-page td {
            border: 1px solid #ddd;
            padding: 10px;
            text-align: left;
        }
        .bank-page th {
            background-color: #007bff;
            color: white;
        }
        .bank-page tr:hover {
            background-color: #f1f1f1;
        }
        .bank-page .success-message, .bank-page .error-message {
            padding: 10px;
            margin: 10px 0;
            border-radius: 5px;
        }
        .bank-page .success-message {
            background-color: #d4edda;
            color: #155724;
        }
        .bank-page .error-message {
            background-color: #f8d7da;
            color: #721c24;
        }
        .bank-page .form-group {
            margin-bottom: 15px;
        }
        .bank-page .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
        }
        .bank-page .form-group input, .bank-page .form-group select {
            width: 100%;
            padding: 10px;
            margin-top: 5px;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
        }
        .bank-page .form-group button {
            background-color: #007bff;
            color: white;
            border: none;
            padding: 10px;
            border-radius: 4px;
            cursor: pointer;
            transition: background-color 0.3s;
            width: 100%;
        }
        .bank-page .form-group button:hover {
            background-color: #0056b3;
        }
    </style>

    <div class="bank-page">
    <h1>Выписки из банка</h1>

    <?php if (isset($success_message)): ?>
        <div class="success-message"><?php echo htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if (isset($error_message)): ?>
        <div class="error-message"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <h2>Загрузить выписку из банка</h2>
    <form method="post" action="" enctype="multipart/form-data">
        <div class="form-group">
            <label for="invoice_id">Выберите счет:</label>
            <select name="invoice_id" id="invoice_id" required>
                <option value="">Выберите счет</option>
                <?php foreach ($invoices as $invoice): ?>
                    <option value="<?php echo (int) $invoice['id']; ?>">
                        <?php echo htmlspecialchars((string) ($invoice['description'] ?? ($invoice['invoice_number'] ?? ('Счет #' . $invoice['id']))), ENT_QUOTES, 'UTF-8'); ?>
                        - <?php echo htmlspecialchars((string) ($invoice['invoice_date'] ?? ($invoice['issue_date'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="amount_received">Сумма получена (в евро):</label>
            <input type="number" name="amount_received" id="amount_received" placeholder="Сумма" step="0.01" min="0" required>
        </div>
        <div class="form-group">
            <label for="bank_statement">Файл выписки (только PDF, до 10 МБ):</label>
            <input type="file" name="bank_statement" id="bank_statement" accept=".pdf,application/pdf" required>
        </div>
        <div class="form-group">
            <button type="submit" name="upload_statement">Загрузить выписку</button>
        </div>
    </form>

    <h2>Список выписок из банка</h2>
    <table>
        <thead>
            <tr>
                <th>Клиент</th>
                <th>Счет</th>
                <th>Сумма получена</th>
                <th>Файл</th>
                <th>Действия</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($bank_statements)): ?>
                <?php foreach ($bank_statements as $statement): ?>
                    <tr>
                        <td>
                            <?php
                            $stmt = $conn->prepare("SELECT c.first_name, c.last_name, i.description FROM invoices i JOIN clients c ON i.client_id = c.id WHERE i.id = ?");
                            $stmt->execute([$statement['invoice_id']]);
                            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
                            echo htmlspecialchars($invoice ? trim(($invoice['first_name'] ?? '') . ' ' . ($invoice['last_name'] ?? '')) : 'Неизвестный клиент', ENT_QUOTES, 'UTF-8');
                            ?>
                        </td>
                        <td><?php echo htmlspecialchars((string) ($invoice['description'] ?? '—'), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo number_format((float) ($statement['amount_received'] ?? 0), 2, '.', '') . ' €'; ?></td>
                        <td>
                            <?php if (!empty($statement['file_path'])): ?>
                                <?php
                                $cleanPath = ltrim((string) $statement['file_path'], './');
                                $downloadHref = ($is_direct_access ? '../' : '') . $cleanPath;
                                ?>
                                <a href="<?php echo htmlspecialchars($downloadHref, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Скачать</a>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                        <td>
                            <form method="post" style="display:inline;">
                                <input type="hidden" name="statement_id" value="<?php echo (int) $statement['id']; ?>">
                                <button type="submit" name="delete_statement" onclick="return confirm('Вы уверены, что хотите удалить эту выписку?');">Удалить</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="5">Нет выписок для отображения.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
