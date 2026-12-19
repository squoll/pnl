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

// Обработка формы загрузки счета
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['upload_invoice'])) {
    $client_id = filter_var($_POST['client_id'] ?? null, FILTER_VALIDATE_INT);
    $invoice_date = trim((string) ($_POST['invoice_date'] ?? ''));
    $due_date = trim((string) ($_POST['due_date'] ?? ''));
    $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
    $description = trim((string) ($_POST['description'] ?? ''));
    $db_file_path = '';
    $saved_full_path = null;

    if ($client_id === false || $client_id <= 0 || $invoice_date === '' || $amount === false || $amount < 0) {
        $error_message = 'Пожалуйста, корректно заполните все обязательные поля.';
    } elseif (!isset($_FILES['invoice_file']) || !is_array($_FILES['invoice_file'])) {
        $error_message = 'Файл не был передан.';
    } elseif ($_FILES['invoice_file']['error'] !== UPLOAD_ERR_OK) {
        $uploadErrCode = (int) $_FILES['invoice_file']['error'];
        error_log("Invoice upload error code: $uploadErrCode");
        $error_message = 'Ошибка загрузки файла (код ' . $uploadErrCode . ').';
    } else {
        $file_tmp = (string) $_FILES['invoice_file']['tmp_name'];
        $original_name = basename((string) ($_FILES['invoice_file']['name'] ?? ''));
        $file_size = (int) ($_FILES['invoice_file']['size'] ?? 0);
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
                    $safeStem = 'invoice';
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
                    error_log('Ошибка move_uploaded_file в pages/invoices.php');
                }
            }
        }
    }

    // Если ошибок нет, добавляем счет в базу данных
    if (empty($error_message)) {
        $tax = round($amount * 0.10, 2); // 10% налога
        $total = round($amount - $tax, 2);
        $due_date_value = ($due_date !== '') ? $due_date : null;

        try {
            $stmt = $conn->prepare("INSERT INTO invoices (client_id, invoice_date, due_date, amount, tax, total, file_path, description) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$client_id, $invoice_date, $due_date_value, $amount, $tax, $total, $db_file_path, $description]);
            $success_message = 'Счет успешно загружен!';
        } catch (PDOException $e) {
            if ($saved_full_path !== null && is_file($saved_full_path)) {
                @unlink($saved_full_path);
            }
            error_log('Ошибка при добавлении счета: ' . $e->getMessage());
            $error_message = 'Ошибка при добавлении счета в базу данных.';
        }
    }
}

// Обработка удаления счета
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_invoice'])) {
    $invoice_id = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);

    if ($invoice_id === false || $invoice_id <= 0) {
        $error_message = 'Некорректный ID счета.';
    } else {
        try {
            $stmt = $conn->prepare("SELECT file_path FROM invoices WHERE id = ?");
            $stmt->execute([$invoice_id]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($invoice && !empty($invoice['file_path'])) {
                $uploadsRoot = realpath(BASE_PATH . '/uploads');
                $rawPath = ltrim((string) $invoice['file_path'], './\\');
                $candidate = BASE_PATH . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rawPath);
                $realCandidate = realpath($candidate);

                if ($uploadsRoot !== false && $realCandidate !== false && strpos($realCandidate, $uploadsRoot . DIRECTORY_SEPARATOR) === 0 && is_file($realCandidate)) {
                    if (!unlink($realCandidate)) {
                        $error_message = 'Ошибка при удалении файла счета.';
                        error_log("Ошибка при удалении файла: $realCandidate");
                    }
                }
            }

            $stmt = $conn->prepare("DELETE FROM invoices WHERE id = ?");
            $stmt->execute([$invoice_id]);
            $success_message = 'Счет успешно удален!';
        } catch (PDOException $e) {
            error_log('Ошибка при удалении счета: ' . $e->getMessage());
            $error_message = 'Ошибка при удалении счета.';
        }
    }
}

// Получаем список клиентов
$clients = [];
try {
    $stmt = $conn->query("SELECT * FROM clients");
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Ошибка при получении клиентов: ' . $e->getMessage());
    $error_message = 'Ошибка при получении списка клиентов.';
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

if ($is_direct_access):
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Счета</title>
    <link rel="stylesheet" href="../css/admin.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php endif; ?>
    <style>
        .invoices-page h1, .invoices-page h2 {
            color: #333;
        }
        .invoices-page table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }
        .invoices-page th, .invoices-page td {
            border: 1px solid #ddd;
            padding: 10px;
            text-align: left;
        }
        .invoices-page th {
            background-color: #007bff;
            color: white;
        }
        .invoices-page tr:hover {
            background-color: #f1f1f1;
        }
        .invoices-page .success-message, .invoices-page .error-message {
            padding: 10px;
            margin: 10px 0;
            border-radius: 5px;
        }
        .invoices-page .success-message {
            background-color: #d4edda;
            color: #155724;
        }
        .invoices-page .error-message {
            background-color: #f8d7da;
            color: #721c24;
        }
        .invoices-page .form-group {
            margin-bottom: 15px;
        }
        .invoices-page .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
        }
        .invoices-page .form-group input, .invoices-page .form-group select {
            width: 100%;
            padding: 10px;
            margin-top: 5px;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
        }
        .invoices-page .form-group button {
            background-color: #007bff;
            color: white;
            border: none;
            padding: 10px;
            border-radius: 4px;
            cursor: pointer;
            transition: background-color 0.3s;
            width: 100%;
        }
        .invoices-page .form-group button:hover {
            background-color: #0056b3;
        }
    </style>

    <div class="invoices-page">
    <h1>Счета</h1>

    <?php if (isset($success_message)): ?>
        <div class="success-message"><?php echo htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if (isset($error_message)): ?>
        <div class="error-message"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <h2>Загрузить новый счет</h2>
    <form method="post" action="" enctype="multipart/form-data">
        <div class="form-group">
            <label for="client_id">Выберите клиента:</label>
            <select name="client_id" id="client_id" required>
                <option value="">Выберите клиента</option>
                <?php foreach ($clients as $client): ?>
                    <option value="<?php echo (int) $client['id']; ?>"><?php echo htmlspecialchars(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="invoice_date">Дата выставления:</label>
            <input type="date" name="invoice_date" id="invoice_date" required>
        </div>
        <div class="form-group">
            <label for="due_date">Дата оплаты:</label>
            <input type="date" name="due_date" id="due_date">
        </div>
        <div class="form-group">
            <label for="amount">Сумма (в евро):</label>
            <input type="number" name="amount" id="amount" placeholder="Сумма" step="0.01" min="0" required>
        </div>
        <div class="form-group">
            <label for="description">Назначение счета:</label>
            <input type="text" name="description" id="description" placeholder="Назначение счета" required>
        </div>
        <div class="form-group">
            <label for="invoice_file">Файл счета (только PDF, до 10 МБ):</label>
            <input type="file" name="invoice_file" id="invoice_file" accept=".pdf,application/pdf" required>
        </div>
        <div class="form-group">
            <button type="submit" name="upload_invoice">Загрузить счет</button>
        </div>
    </form>

    <h2>Список счетов</h2>
    <table>
        <thead>
            <tr>
                <th>Клиент</th>
                <th>Дата выставления</th>
                <th>Сумма (в евро)</th>
                <th>Налог (10%)</th>
                <th>Итого (в евро)</th>
                <th>Назначение</th>
                <th>Файл</th>
                <th>Действия</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($invoices)): ?>
                <?php foreach ($invoices as $invoice): ?>
                    <tr id="invoice-<?php echo (int) $invoice['id']; ?>">
                        <td class="client-name"><?php
                            $stmt = $conn->prepare("SELECT first_name, last_name FROM clients WHERE id = ?");
                            $stmt->execute([$invoice['client_id']]);
                            $client = $stmt->fetch(PDO::FETCH_ASSOC);
                            echo htmlspecialchars($client ? trim(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? '')) : 'Неизвестный клиент', ENT_QUOTES, 'UTF-8');
                        ?></td>
                        <td class="invoice-date">
                            <?php
                            $rawDate = $invoice['invoice_date'] ?? ($invoice['issue_date'] ?? '');
                            if (!empty($rawDate)) {
                                try {
                                    $invoiceDate = new DateTime($rawDate);
                                    echo htmlspecialchars($invoiceDate->format('d.m.Y'), ENT_QUOTES, 'UTF-8');
                                } catch (Exception $e) {
                                    echo htmlspecialchars((string) $rawDate, ENT_QUOTES, 'UTF-8');
                                }
                            } else {
                                echo '—';
                            }
                            ?>
                        </td>
                        <td class="amount"><?php echo number_format((float) ($invoice['amount'] ?? 0), 2, '.', '') . ' €'; ?></td>
                        <td class="tax"><?php echo number_format((float) ($invoice['tax'] ?? 0), 2, '.', '') . ' €'; ?></td>
                        <td class="total"><?php echo number_format((float) ($invoice['total'] ?? 0), 2, '.', '') . ' €'; ?></td>
                        <td class="description"><?php echo htmlspecialchars((string) ($invoice['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td>
                            <?php if (!empty($invoice['file_path'])): ?>
                                <?php
                                $cleanPath = ltrim((string) $invoice['file_path'], './');
                                $downloadHref = ($is_direct_access ? '../' : '') . $cleanPath;
                                ?>
                                <a href="<?php echo htmlspecialchars($downloadHref, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener noreferrer">Скачать</a>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                        <td>
                            <form method="post" style="display:inline;">
                                <input type="hidden" name="invoice_id" value="<?php echo (int) $invoice['id']; ?>">
                                <button type="submit" name="delete_invoice" onclick="return confirm('Вы уверены, что хотите удалить этот счет?');">Удалить</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="8">Нет счетов для отображения.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
