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
$clientsMap = [];
try {
    $stmt = $conn->query("SELECT * FROM clients");
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($clients as $c) {
        $clientsMap[(int) $c['id']] = trim((string) ($c['first_name'] ?? '') . ' ' . (string) ($c['last_name'] ?? ''));
    }
} catch (PDOException $e) {
    error_log('Ошибка при получении клиентов: ' . $e->getMessage());
    $error_message = 'Ошибка при получении списка клиентов.';
}

// Получаем счета
$invoices = [];
$invoicesSum = 0.0;
try {
    $stmt = $conn->query("SELECT * FROM invoices ORDER BY id DESC");
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($invoices as $inv) {
        $invoicesSum += (float) ($inv['amount'] ?? 0);
    }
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Счета — StanDigital PNL</title>
    <link rel="stylesheet" href="../css/style.css">
    <link rel="stylesheet" href="../css/admin.css">
</head>
<body class="pnl-dark-theme" style="background: #060B11; color: #F8FAFC; padding: 24px; margin: 0; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;">
<?php endif; ?>
    <style>
        .invoices-page {
            color: var(--text-primary, #F8FAFC);
        }
        .invoices-page .bento-page-header {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 24px;
        }
        .invoices-page .bento-page-title {
            margin: 0;
            font-size: 26px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--text-primary, #F8FAFC);
        }
        .invoices-page .bento-page-title span {
            color: var(--accent-gold-light, #E7C98A);
        }
        .invoices-page .bento-page-subtitle {
            margin: 6px 0 0;
            font-size: 13.5px;
            color: var(--text-secondary, #94A3B8);
        }
        .invoices-page .bento-header-pills {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }
        .invoices-page .bento-stat-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            border-radius: 9999px;
            background: var(--bg-card, rgba(16, 29, 43, 0.72));
            border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
            font-size: 13px;
            color: var(--text-secondary, #94A3B8);
            font-variant-numeric: tabular-nums;
        }
        .invoices-page .bento-stat-pill strong {
            color: var(--accent-teal, #2DD4BF);
            font-weight: 700;
        }
        .invoices-page .bento-stat-pill.gold strong {
            color: var(--accent-gold-light, #E7C98A);
        }
        .invoices-page .bento-glass-card {
            background: var(--bg-card, rgba(16, 29, 43, 0.72));
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
            border-radius: 16px;
            padding: 22px 24px;
            margin-bottom: 22px;
            box-shadow: inset 0 1px 0 var(--border-highlight, rgba(148, 185, 200, 0.18)), 0 10px 28px rgba(0, 0, 0, 0.36);
        }
        .invoices-page .bento-card-title {
            margin: 0 0 18px;
            font-size: 16px;
            font-weight: 600;
            color: var(--text-primary, #F8FAFC);
            display: flex;
            align-items: center;
            gap: 9px;
        }
        .invoices-page .bento-card-title::before {
            content: '';
            width: 8px;
            height: 8px;
            border-radius: 9999px;
            background: var(--accent-teal, #2DD4BF);
            box-shadow: 0 0 10px rgba(45, 212, 191, 0.75);
        }
        .invoices-page .success-message,
        .invoices-page .error-message {
            padding: 12px 16px;
            margin: 0 0 18px;
            border-radius: 12px;
            font-size: 13.5px;
            font-weight: 500;
        }
        .invoices-page .success-message {
            background: rgba(52, 211, 153, 0.14);
            border: 1px solid rgba(52, 211, 153, 0.36);
            color: #6EE7B7;
        }
        .invoices-page .error-message {
            background: rgba(248, 113, 113, 0.14);
            border: 1px solid rgba(248, 113, 113, 0.38);
            color: #FCA5A5;
        }
        .invoices-page .pnl-form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
            gap: 16px;
        }
        .invoices-page .form-group {
            margin-bottom: 0;
        }
        .invoices-page .form-group.full-span {
            grid-column: 1 / -1;
        }
        .invoices-page .form-group label {
            display: block;
            margin-bottom: 7px;
            font-size: 12.5px;
            font-weight: 500;
            color: var(--text-secondary, #94A3B8);
        }
        .invoices-page .form-group input,
        .invoices-page .form-group select {
            width: 100%;
            margin: 0;
            padding: 11px 13px;
            border-radius: 11px;
            border: 1px solid rgba(255, 255, 255, 0.12);
            background: var(--bg-input, rgba(8, 16, 26, 0.80));
            color: var(--text-primary, #F8FAFC);
            font-size: 14px;
            outline: none;
            box-shadow: none;
            color-scheme: dark;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }
        .invoices-page .form-group input:focus,
        .invoices-page .form-group select:focus {
            border-color: var(--accent-teal, #2DD4BF);
            box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.16);
        }
        .invoices-page .form-group input[type="file"]::file-selector-button {
            margin-right: 12px;
            padding: 6px 12px;
            border-radius: 8px;
            border: 1px solid rgba(45, 212, 191, 0.35);
            background: rgba(45, 212, 191, 0.14);
            color: var(--accent-teal, #2DD4BF);
            font-weight: 600;
            font-size: 12.5px;
            cursor: pointer;
        }
        .invoices-page .form-actions {
            margin-top: 18px;
            display: flex;
            justify-content: flex-end;
        }
        .invoices-page .btn-teal-primary {
            width: auto;
            min-width: 190px;
            margin: 0;
            padding: 11px 22px;
            border-radius: 11px;
            border: 1px solid rgba(94, 234, 212, 0.45);
            background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
            color: #042126 !important;
            font-size: 14px;
            font-weight: 700;
            cursor: pointer;
            box-shadow: 0 8px 22px rgba(20, 184, 166, 0.25);
            transition: transform 0.15s ease, box-shadow 0.2s ease, filter 0.2s ease;
        }
        .invoices-page .btn-teal-primary:hover {
            filter: brightness(1.06);
            box-shadow: 0 10px 26px rgba(45, 212, 191, 0.36);
            transform: translateY(-1px);
        }
        .invoices-page .table-scroll {
            overflow-x: auto;
            border-radius: 12px;
            border: 1px solid rgba(255, 255, 255, 0.08);
        }
        .invoices-page table {
            width: 100%;
            border-collapse: collapse;
            margin: 0;
            font-variant-numeric: tabular-nums;
        }
        .invoices-page th,
        .invoices-page td {
            border: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            padding: 13px 14px;
            text-align: left;
            font-size: 13.5px;
            color: var(--text-primary, #F8FAFC);
        }
        .invoices-page thead th {
            background: rgba(8, 16, 25, 0.78);
            color: var(--text-secondary, #94A3B8);
            font-size: 11.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            white-space: nowrap;
        }
        .invoices-page tbody tr:last-child td {
            border-bottom: none;
        }
        .invoices-page tbody tr:hover {
            background: rgba(45, 212, 191, 0.06);
        }
        .invoices-page .num-cell {
            font-weight: 600;
            white-space: nowrap;
        }
        .invoices-page .num-cell.accent-gold {
            color: var(--accent-gold-light, #E7C98A);
        }
        .invoices-page .num-cell.accent-teal {
            color: var(--accent-teal, #2DD4BF);
        }
        .invoices-page .pill-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 9999px;
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--accent-teal, #2DD4BF);
            background: rgba(45, 212, 191, 0.12);
            border: 1px solid rgba(45, 212, 191, 0.30);
            transition: background 0.2s ease, border-color 0.2s ease;
        }
        .invoices-page .pill-link:hover {
            background: rgba(45, 212, 191, 0.22);
            border-color: rgba(94, 234, 212, 0.55);
        }
        .invoices-page .btn-danger-pill {
            width: auto;
            margin: 0;
            padding: 6px 12px;
            border-radius: 9999px;
            border: 1px solid rgba(248, 113, 113, 0.35);
            background: rgba(248, 113, 113, 0.12);
            color: #FCA5A5 !important;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s ease, border-color 0.2s ease;
        }
        .invoices-page .btn-danger-pill:hover {
            background: rgba(248, 113, 113, 0.24);
            border-color: rgba(248, 113, 113, 0.58);
        }
        .invoices-page .empty-state {
            text-align: center;
            padding: 28px 16px;
            color: var(--text-muted, #64748B);
        }
    </style>

    <div class="invoices-page">
        <div class="bento-page-header">
            <div>
                <h1 class="bento-page-title">Реестр <span>счетов</span></h1>
                <p class="bento-page-subtitle">Загрузка PDF-счетов, расчет налога 10% и контроль поступлений</p>
            </div>
            <div class="bento-header-pills">
                <span class="bento-stat-pill">Счетов: <strong><?php echo count($invoices); ?></strong></span>
                <span class="bento-stat-pill gold">Сумма: <strong><?php echo number_format($invoicesSum, 2, '.', ' '); ?> &euro;</strong></span>
            </div>
        </div>

        <?php if (isset($success_message)): ?>
            <div class="success-message"><?php echo htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if (isset($error_message)): ?>
            <div class="error-message"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <section class="bento-glass-card">
            <h2 class="bento-card-title">Загрузить новый счет</h2>
            <form method="post" action="" enctype="multipart/form-data">
                <div class="pnl-form-grid">
                    <div class="form-group">
                        <label for="client_id">Клиент</label>
                        <select name="client_id" id="client_id" required>
                            <option value="">Выберите клиента</option>
                            <?php foreach ($clients as $client): ?>
                                <option value="<?php echo (int) $client['id']; ?>"><?php echo htmlspecialchars(trim(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="invoice_date">Дата выставления</label>
                        <input type="date" name="invoice_date" id="invoice_date" required>
                    </div>
                    <div class="form-group">
                        <label for="due_date">Дата оплаты</label>
                        <input type="date" name="due_date" id="due_date">
                    </div>
                    <div class="form-group">
                        <label for="amount">Сумма (в евро)</label>
                        <input type="number" name="amount" id="amount" placeholder="0.00" step="0.01" min="0" required>
                    </div>
                    <div class="form-group">
                        <label for="description">Назначение счета</label>
                        <input type="text" name="description" id="description" placeholder="Например: Поддержка и хостинг" required>
                    </div>
                    <div class="form-group">
                        <label for="invoice_file">Файл счета (PDF, до 10 МБ)</label>
                        <input type="file" name="invoice_file" id="invoice_file" accept=".pdf,application/pdf" required>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" name="upload_invoice" class="btn-teal-primary">Загрузить счет</button>
                </div>
            </form>
        </section>

        <section class="bento-glass-card">
            <h2 class="bento-card-title">Список счетов</h2>
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Клиент</th>
                            <th>Дата выставления</th>
                            <th>Сумма</th>
                            <th>Налог (10%)</th>
                            <th>Итого</th>
                            <th>Назначение</th>
                            <th>Файл</th>
                            <th>Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($invoices)): ?>
                            <?php foreach ($invoices as $invoice): ?>
                                <tr id="invoice-<?php echo (int) $invoice['id']; ?>">
                                    <td class="client-name">
                                        <?php
                                        $cid = (int) ($invoice['client_id'] ?? 0);
                                        echo htmlspecialchars($clientsMap[$cid] ?? 'Неизвестный клиент', ENT_QUOTES, 'UTF-8');
                                        ?>
                                    </td>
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
                                    <td class="amount num-cell"><?php echo number_format((float) ($invoice['amount'] ?? 0), 2, '.', ' ') . ' €'; ?></td>
                                    <td class="tax num-cell accent-gold"><?php echo number_format((float) ($invoice['tax'] ?? 0), 2, '.', ' ') . ' €'; ?></td>
                                    <td class="total num-cell accent-teal"><?php echo number_format((float) ($invoice['total'] ?? 0), 2, '.', ' ') . ' €'; ?></td>
                                    <td class="description"><?php echo htmlspecialchars((string) ($invoice['description'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <?php if (!empty($invoice['file_path'])): ?>
                                            <?php
                                            $cleanPath = ltrim((string) $invoice['file_path'], './');
                                            $downloadHref = ($is_direct_access ? '../' : '') . $cleanPath;
                                            ?>
                                            <a href="<?php echo htmlspecialchars($downloadHref, ENT_QUOTES, 'UTF-8'); ?>" class="pill-link" target="_blank" rel="noopener noreferrer">PDF</a>
                                        <?php else: ?>
                                            <span style="color: var(--text-muted, #64748B);">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <form method="post" style="display:inline;">
                                            <input type="hidden" name="invoice_id" value="<?php echo (int) $invoice['id']; ?>">
                                            <button type="submit" name="delete_invoice" class="btn-danger-pill" onclick="return confirm('Вы уверены, что хотите удалить этот счет?');">Удалить</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="8" class="empty-state">Нет счетов для отображения.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
