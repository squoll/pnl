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

// Получаем ID клиента из параметров запроса
$client_id = filter_var($_GET['client_id'] ?? null, FILTER_VALIDATE_INT);
$client_info = null;
$invoices = [];
$invoicesSum = 0.0;

// Обработка удаления счета клиента
if ($client_id !== false && $client_id > 0 && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_invoice'])) {
    $invoice_id = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);
    if ($invoice_id === false || $invoice_id <= 0) {
        $error_message = 'Некорректный ID счета.';
    } else {
        try {
            $stmt = $conn->prepare("SELECT file_path FROM invoices WHERE id = ? AND client_id = ?");
            $stmt->execute([$invoice_id, $client_id]);
            $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($invoiceRow && !empty($invoiceRow['file_path'])) {
                $uploadsRoot = realpath(BASE_PATH . '/uploads');
                $rawPath = ltrim((string) $invoiceRow['file_path'], './\\');
                $candidate = BASE_PATH . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $rawPath);
                $realCandidate = realpath($candidate);

                if ($uploadsRoot !== false && $realCandidate !== false && strpos($realCandidate, $uploadsRoot . DIRECTORY_SEPARATOR) === 0 && is_file($realCandidate)) {
                    if (!unlink($realCandidate)) {
                        error_log("Ошибка при удалении файла: $realCandidate");
                    }
                }
            }

            $delStmt = $conn->prepare("DELETE FROM invoices WHERE id = ? AND client_id = ?");
            $delStmt->execute([$invoice_id, $client_id]);
            $success_message = 'Счет успешно удален!';
        } catch (PDOException $e) {
            error_log('Ошибка при удалении счета клиента: ' . $e->getMessage());
            $error_message = 'Ошибка при удалении счета.';
        }
    }
}

if ($client_id !== false && $client_id > 0) {
    try {
        $cStmt = $conn->prepare("SELECT id, first_name, last_name, company FROM clients WHERE id = ? LIMIT 1");
        $cStmt->execute([$client_id]);
        $client_info = $cStmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare("SELECT * FROM invoices WHERE client_id = ? ORDER BY id DESC");
        $stmt->execute([$client_id]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($invoices as $inv) {
            $invoicesSum += (float) ($inv['amount'] ?? 0);
        }
    } catch (PDOException $e) {
        error_log('Ошибка при получении счетов клиента: ' . $e->getMessage());
        $error_message = 'Ошибка при получении счетов клиента.';
    }
} else {
    $error_message = 'ID клиента не указан или указан некорректно.';
}

$clientFullName = $client_info
    ? trim((string) ($client_info['first_name'] ?? '') . ' ' . (string) ($client_info['last_name'] ?? ''))
    : '';

if ($is_direct_access):
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Счета клиента — StanDigital PNL</title>
    <link rel="stylesheet" href="../css/style.css">
    <link rel="stylesheet" href="../css/admin.css">
</head>
<body class="pnl-dark-theme" style="background: #060B11; color: #F8FAFC; padding: 24px; margin: 0; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;">
<?php endif; ?>
    <style>
        .client-invoices-page {
            color: var(--text-primary, #F8FAFC);
        }
        .client-invoices-page .bento-page-header {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 24px;
        }
        .client-invoices-page .bento-page-title {
            margin: 0;
            font-size: 26px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--text-primary, #F8FAFC);
        }
        .client-invoices-page .bento-page-title span {
            color: var(--accent-gold-light, #E7C98A);
        }
        .client-invoices-page .bento-page-subtitle {
            margin: 6px 0 0;
            font-size: 13.5px;
            color: var(--text-secondary, #94A3B8);
        }
        .client-invoices-page .bento-header-pills {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }
        .client-invoices-page .bento-stat-pill {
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
            text-decoration: none;
        }
        .client-invoices-page .bento-stat-pill strong {
            color: var(--accent-teal, #2DD4BF);
            font-weight: 700;
        }
        .client-invoices-page .bento-stat-pill.gold strong {
            color: var(--accent-gold-light, #E7C98A);
        }
        .client-invoices-page .bento-stat-pill.back-btn:hover {
            border-color: rgba(45, 212, 191, 0.45);
            color: var(--text-primary, #F8FAFC);
        }
        .client-invoices-page .bento-glass-card {
            background: var(--bg-card, rgba(16, 29, 43, 0.72));
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
            border-radius: 16px;
            padding: 22px 24px;
            box-shadow: inset 0 1px 0 var(--border-highlight, rgba(148, 185, 200, 0.18)), 0 10px 28px rgba(0, 0, 0, 0.36);
        }
        .client-invoices-page .bento-card-title {
            margin: 0 0 18px;
            font-size: 16px;
            font-weight: 600;
            color: var(--text-primary, #F8FAFC);
            display: flex;
            align-items: center;
            gap: 9px;
        }
        .client-invoices-page .bento-card-title::before {
            content: '';
            width: 8px;
            height: 8px;
            border-radius: 9999px;
            background: var(--accent-teal, #2DD4BF);
            box-shadow: 0 0 10px rgba(45, 212, 191, 0.75);
        }
        .client-invoices-page .success-message,
        .client-invoices-page .error-message {
            padding: 12px 16px;
            margin: 0 0 18px;
            border-radius: 12px;
            font-size: 13.5px;
            font-weight: 500;
        }
        .client-invoices-page .success-message {
            background: rgba(52, 211, 153, 0.14);
            border: 1px solid rgba(52, 211, 153, 0.36);
            color: #6EE7B7;
        }
        .client-invoices-page .error-message {
            background: rgba(248, 113, 113, 0.14);
            border: 1px solid rgba(248, 113, 113, 0.38);
            color: #FCA5A5;
        }
        .client-invoices-page .table-scroll {
            overflow-x: auto;
            border-radius: 12px;
            border: 1px solid rgba(255, 255, 255, 0.08);
        }
        .client-invoices-page table {
            width: 100%;
            border-collapse: collapse;
            margin: 0;
            font-variant-numeric: tabular-nums;
        }
        .client-invoices-page th,
        .client-invoices-page td {
            border: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            padding: 13px 14px;
            text-align: left;
            font-size: 13.5px;
            color: var(--text-primary, #F8FAFC);
        }
        .client-invoices-page thead th {
            background: rgba(8, 16, 25, 0.78);
            color: var(--text-secondary, #94A3B8);
            font-size: 11.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            white-space: nowrap;
        }
        .client-invoices-page tbody tr:last-child td {
            border-bottom: none;
        }
        .client-invoices-page tbody tr:hover {
            background: rgba(45, 212, 191, 0.06);
        }
        .client-invoices-page .num-cell {
            font-weight: 700;
            color: var(--accent-teal, #2DD4BF);
            white-space: nowrap;
        }
        .client-invoices-page .pill-link {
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
        .client-invoices-page .pill-link:hover {
            background: rgba(45, 212, 191, 0.22);
            border-color: rgba(94, 234, 212, 0.55);
        }
        .client-invoices-page .btn-danger-pill {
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
        .client-invoices-page .btn-danger-pill:hover {
            background: rgba(248, 113, 113, 0.24);
            border-color: rgba(248, 113, 113, 0.58);
        }
        .client-invoices-page .empty-state {
            text-align: center;
            padding: 28px 16px;
            color: var(--text-muted, #64748B);
        }
    </style>

    <div class="client-invoices-page">
        <div class="bento-page-header">
            <div>
                <h1 class="bento-page-title">
                    Счета клиента<?php if ($clientFullName !== ''): ?> — <span><?php echo htmlspecialchars($clientFullName, ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                </h1>
                <p class="bento-page-subtitle">
                    <?php echo !empty($client_info['company']) ? htmlspecialchars((string) $client_info['company'], ENT_QUOTES, 'UTF-8') : 'История выставленных счетов и PDF-документов'; ?>
                </p>
            </div>
            <div class="bento-header-pills">
                <span class="bento-stat-pill">Счетов: <strong><?php echo count($invoices); ?></strong></span>
                <span class="bento-stat-pill gold">Итого: <strong><?php echo number_format($invoicesSum, 2, '.', ' '); ?> &euro;</strong></span>
                <a href="<?php echo $is_direct_access ? '../admin.php?page=clients' : '?page=clients'; ?>" class="bento-stat-pill back-btn">&larr; К клиентам</a>
            </div>
        </div>

        <?php if (isset($success_message)): ?>
            <div class="success-message"><?php echo htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if (isset($error_message)): ?>
            <div class="error-message"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <section class="bento-glass-card">
            <h2 class="bento-card-title">Список счетов</h2>
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Дата выставления</th>
                            <th>Дата оплаты</th>
                            <th>Сумма</th>
                            <th>Пояснение</th>
                            <th>Файл</th>
                            <th>Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($invoices)): ?>
                            <?php foreach ($invoices as $invoice): ?>
                                <tr>
                                    <td>
                                        <?php
                                        $rawInvoiceDate = $invoice['invoice_date'] ?? ($invoice['issue_date'] ?? '');
                                        if (!empty($rawInvoiceDate)) {
                                            try {
                                                $invoiceDate = new DateTime($rawInvoiceDate);
                                                echo htmlspecialchars($invoiceDate->format('d.m.Y'), ENT_QUOTES, 'UTF-8');
                                            } catch (Exception $e) {
                                                echo htmlspecialchars((string) $rawInvoiceDate, ENT_QUOTES, 'UTF-8');
                                            }
                                        } else {
                                            echo '—';
                                        }
                                        ?>
                                    </td>
                                    <td>
                                        <?php
                                        $rawDueDate = $invoice['due_date'] ?? ($invoice['paid_date'] ?? '');
                                        if (!empty($rawDueDate)) {
                                            try {
                                                $dueDate = new DateTime($rawDueDate);
                                                echo htmlspecialchars($dueDate->format('d.m.Y'), ENT_QUOTES, 'UTF-8');
                                            } catch (Exception $e) {
                                                echo htmlspecialchars((string) $rawDueDate, ENT_QUOTES, 'UTF-8');
                                            }
                                        } else {
                                            echo '—';
                                        }
                                        ?>
                                    </td>
                                    <td class="num-cell"><?php echo number_format((float) ($invoice['amount'] ?? 0), 2, '.', ' ') . ' €'; ?></td>
                                    <td><?php echo htmlspecialchars((string) ($invoice['description'] ?? ($invoice['invoice_number'] ?? '—')), ENT_QUOTES, 'UTF-8'); ?></td>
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
                                <td colspan="6" class="empty-state">Нет счетов для отображения.</td>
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
