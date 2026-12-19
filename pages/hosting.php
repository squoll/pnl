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

if (!function_exists('pnl_hosting_plural')) {
    function pnl_hosting_plural(int $number, string $one, string $few, string $many): string
    {
        $n = abs($number) % 100;
        $n1 = $n % 10;
        if ($n > 10 && $n < 20) {
            return $many;
        }
        if ($n1 > 1 && $n1 < 5) {
            return $few;
        }
        if ($n1 === 1) {
            return $one;
        }
        return $many;
    }
}

if (!function_exists('pnl_format_hosting_remaining')) {
    function pnl_format_hosting_remaining(?string $hostingEnd): string
    {
        if (empty($hostingEnd)) {
            return '<span class="status-pill neutral">—</span>';
        }
        try {
            $endDate = new DateTime($hostingEnd);
            $endDate->setTime(0, 0, 0);
            $today = new DateTime('today');
        } catch (Exception $e) {
            return '<span class="status-pill neutral">' . htmlspecialchars((string) $hostingEnd, ENT_QUOTES, 'UTF-8') . '</span>';
        }

        $interval = $today->diff($endDate);

        if ($interval->days === 0) {
            return '<span class="status-pill warning">Истекает сегодня</span>';
        }

        $parts = [];
        if ($interval->y > 0) {
            $parts[] = $interval->y . ' ' . pnl_hosting_plural($interval->y, 'год', 'года', 'лет');
        }
        if ($interval->m > 0) {
            $parts[] = $interval->m . ' ' . pnl_hosting_plural($interval->m, 'месяц', 'месяца', 'месяцев');
        }
        if ($interval->d > 0 || empty($parts)) {
            $parts[] = $interval->d . ' ' . pnl_hosting_plural($interval->d, 'день', 'дня', 'дней');
        }
        $durationText = implode(' ', $parts);

        if ($interval->invert === 1) {
            return '<span class="status-pill danger">Истёк (' . htmlspecialchars($durationText, ENT_QUOTES, 'UTF-8') . ' назад)</span>';
        }

        if ($interval->days <= 30) {
            return '<span class="status-pill warning">' . htmlspecialchars($durationText, ENT_QUOTES, 'UTF-8') . '</span>';
        }

        return '<span class="status-pill active">' . htmlspecialchars($durationText, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}

// Обработка формы добавления хостинга
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_hosting'])) {
    $client_id = filter_var($_POST['client_id'] ?? null, FILTER_VALIDATE_INT);
    $website_url = trim((string) ($_POST['website_url'] ?? ''));
    $hosting_start = trim((string) ($_POST['hosting_start'] ?? ''));
    $hosting_end = trim((string) ($_POST['hosting_end'] ?? ''));
    $price = 14.52; // Фиксированная цена

    if ($client_id === false || $client_id <= 0 || $website_url === '' || $hosting_start === '' || $hosting_end === '') {
        $error_message = 'Все поля обязательны для заполнения.';
    } else {
        try {
            $stmt = $conn->prepare("INSERT INTO hosting (client_id, website_url, hosting_start, hosting_end, price) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$client_id, $website_url, $hosting_start, $hosting_end, $price]);
            $success_message = 'Хостинг успешно добавлен!';
        } catch (PDOException $e) {
            error_log('Ошибка при добавлении хостинга: ' . $e->getMessage());
            $error_message = 'Ошибка при добавлении хостинга.';
        }
    }
}

// Получаем список клиентов
$clients = [];
try {
    $stmt = $conn->query("SELECT * FROM clients");
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Ошибка при получении клиентов в hosting.php: ' . $e->getMessage());
    $error_message = 'Ошибка при получении клиентов.';
}

// Получаем хостинги с информацией о клиентах
$hostings = [];
try {
    $stmt = $conn->query("
        SELECT h.*, c.first_name, c.last_name
        FROM hosting h
        JOIN clients c ON h.client_id = c.id
        ORDER BY h.hosting_end ASC
    ");
    $hostings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Ошибка при получении хостингов: ' . $e->getMessage());
    $error_message = 'Ошибка при получении хостингов.';
}

if ($is_direct_access):
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Хостинг — StanDigital PNL</title>
    <link rel="stylesheet" href="../css/style.css">
    <link rel="stylesheet" href="../css/admin.css">
</head>
<body class="pnl-dark-theme" style="background: #060B11; color: #F8FAFC; padding: 24px; margin: 0; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;">
<?php endif; ?>
    <style>
        .hosting-page {
            color: var(--text-primary, #F8FAFC);
        }
        .hosting-page .bento-page-header {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 24px;
        }
        .hosting-page .bento-page-title {
            margin: 0;
            font-size: 26px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--text-primary, #F8FAFC);
        }
        .hosting-page .bento-page-title span {
            color: var(--accent-gold-light, #E7C98A);
        }
        .hosting-page .bento-page-subtitle {
            margin: 6px 0 0;
            font-size: 13.5px;
            color: var(--text-secondary, #94A3B8);
        }
        .hosting-page .bento-stat-pill {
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
        .hosting-page .bento-stat-pill strong {
            color: var(--accent-teal, #2DD4BF);
            font-weight: 700;
        }
        .hosting-page .bento-glass-card {
            background: var(--bg-card, rgba(16, 29, 43, 0.72));
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
            border-radius: 16px;
            padding: 22px 24px;
            margin-bottom: 22px;
            box-shadow: inset 0 1px 0 var(--border-highlight, rgba(148, 185, 200, 0.18)), 0 10px 28px rgba(0, 0, 0, 0.36);
        }
        .hosting-page .bento-card-title {
            margin: 0 0 18px;
            font-size: 16px;
            font-weight: 600;
            color: var(--text-primary, #F8FAFC);
            display: flex;
            align-items: center;
            gap: 9px;
        }
        .hosting-page .bento-card-title::before {
            content: '';
            width: 8px;
            height: 8px;
            border-radius: 9999px;
            background: var(--accent-teal, #2DD4BF);
            box-shadow: 0 0 10px rgba(45, 212, 191, 0.75);
        }
        .hosting-page .success-message,
        .hosting-page .error-message {
            padding: 12px 16px;
            margin: 0 0 18px;
            border-radius: 12px;
            font-size: 13.5px;
            font-weight: 500;
        }
        .hosting-page .success-message {
            background: rgba(52, 211, 153, 0.14);
            border: 1px solid rgba(52, 211, 153, 0.36);
            color: #6EE7B7;
        }
        .hosting-page .error-message {
            background: rgba(248, 113, 113, 0.14);
            border: 1px solid rgba(248, 113, 113, 0.38);
            color: #FCA5A5;
        }
        .hosting-page .pnl-form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
        }
        .hosting-page .form-group {
            margin-bottom: 0;
        }
        .hosting-page .form-group label {
            display: block;
            margin-bottom: 7px;
            font-size: 12.5px;
            font-weight: 500;
            color: var(--text-secondary, #94A3B8);
        }
        .hosting-page .form-group input,
        .hosting-page .form-group select {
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
        .hosting-page .form-group input:focus,
        .hosting-page .form-group select:focus {
            border-color: var(--accent-teal, #2DD4BF);
            box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.16);
        }
        .hosting-page .form-actions {
            margin-top: 18px;
            display: flex;
            justify-content: flex-end;
        }
        .hosting-page .btn-teal-primary {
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
        .hosting-page .btn-teal-primary:hover {
            filter: brightness(1.06);
            box-shadow: 0 10px 26px rgba(45, 212, 191, 0.36);
            transform: translateY(-1px);
        }
        .hosting-page .table-scroll {
            overflow-x: auto;
            border-radius: 12px;
            border: 1px solid rgba(255, 255, 255, 0.08);
        }
        .hosting-page table {
            width: 100%;
            border-collapse: collapse;
            margin: 0;
            font-variant-numeric: tabular-nums;
        }
        .hosting-page th,
        .hosting-page td {
            border: none;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            padding: 13px 14px;
            text-align: left;
            font-size: 13.5px;
            color: var(--text-primary, #F8FAFC);
        }
        .hosting-page thead th {
            background: rgba(8, 16, 25, 0.78);
            color: var(--text-secondary, #94A3B8);
            font-size: 11.5px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            white-space: nowrap;
        }
        .hosting-page tbody tr:last-child td {
            border-bottom: none;
        }
        .hosting-page tbody tr:hover {
            background: rgba(45, 212, 191, 0.06);
        }
        .hosting-page .url-cell {
            color: var(--accent-gold-light, #E7C98A);
            font-weight: 500;
        }
        .hosting-page .status-pill {
            display: inline-flex;
            align-items: center;
            padding: 4px 11px;
            border-radius: 9999px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }
        .hosting-page .status-pill.active {
            background: rgba(52, 211, 153, 0.14);
            border: 1px solid rgba(52, 211, 153, 0.34);
            color: #6EE7B7;
        }
        .hosting-page .status-pill.warning {
            background: rgba(234, 179, 8, 0.16);
            border: 1px solid rgba(234, 179, 8, 0.40);
            color: #FDE047;
        }
        .hosting-page .status-pill.danger {
            background: rgba(248, 113, 113, 0.16);
            border: 1px solid rgba(248, 113, 113, 0.42);
            color: #FCA5A5;
        }
        .hosting-page .status-pill.neutral {
            background: rgba(148, 163, 184, 0.12);
            border: 1px solid rgba(148, 163, 184, 0.25);
            color: var(--text-secondary, #94A3B8);
        }
        .hosting-page .pill-link {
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
            white-space: nowrap;
        }
        .hosting-page .pill-link:hover {
            background: rgba(45, 212, 191, 0.22);
            border-color: rgba(94, 234, 212, 0.55);
        }
        .hosting-page .empty-state {
            text-align: center;
            padding: 28px 16px;
            color: var(--text-muted, #64748B);
        }
    </style>

    <div class="hosting-page">
        <div class="bento-page-header">
            <div>
                <h1 class="bento-page-title">Управление <span>хостингом</span></h1>
                <p class="bento-page-subtitle">Сроки продления клиентских сайтов и выгрузка счетов</p>
            </div>
            <div>
                <span class="bento-stat-pill">Сайтов на хостинге: <strong><?php echo count($hostings); ?></strong></span>
            </div>
        </div>

        <?php if (isset($success_message)): ?>
            <div class="success-message"><?php echo htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if (isset($error_message)): ?>
            <div class="error-message"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <section class="bento-glass-card">
            <h2 class="bento-card-title">Добавить новый хостинг</h2>
            <form method="post" action="">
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
                        <label for="website_url">URL сайта</label>
                        <input type="text" name="website_url" id="website_url" placeholder="example.lv" required>
                    </div>
                    <div class="form-group">
                        <label for="hosting_start">Дата начала</label>
                        <input type="date" name="hosting_start" id="hosting_start" required>
                    </div>
                    <div class="form-group">
                        <label for="hosting_end">Дата окончания</label>
                        <input type="date" name="hosting_end" id="hosting_end" required>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" name="add_hosting" class="btn-teal-primary">Добавить хостинг</button>
                </div>
            </form>
        </section>

        <section class="bento-glass-card">
            <h2 class="bento-card-title">Список хостингов</h2>
            <div class="table-scroll">
                <table>
                    <thead>
                        <tr>
                            <th>Клиент</th>
                            <th>URL сайта</th>
                            <th>Дата начала</th>
                            <th>Дата окончания</th>
                            <th>Осталось</th>
                            <th>Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($hostings)): ?>
                            <?php foreach ($hostings as $hosting): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars(trim(($hosting['first_name'] ?? '') . ' ' . ($hosting['last_name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td class="url-cell"><?php echo htmlspecialchars((string) ($hosting['website_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars((string) ($hosting['hosting_start'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars((string) ($hosting['hosting_end'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo pnl_format_hosting_remaining($hosting['hosting_end'] ?? null); ?></td>
                                    <td>
                                        <a href="<?php echo ($is_direct_access ? '../' : ''); ?>download_invoice.php?id=<?php echo (int) $hosting['id']; ?>" class="pill-link">Скачать счет</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="empty-state">Нет хостингов для отображения.</td>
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
