<?php
$is_direct_access = !isset($page);
$asset_prefix = $is_direct_access ? '../' : '';

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (!isset($conn)) {
    require_once BASE_PATH . '/config/db.php';
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Проверка авторизации
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: ' . ($is_direct_access ? '../index.php' : 'index.php'));
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

/**
 * Безопасная проверка и авто-миграция новых колонок таблицы tv_clients.
 */
function ensureTvClientsColumns(PDO $conn): array
{
    $desired = [
        'subscription_price'  => "ALTER TABLE tv_clients ADD COLUMN subscription_price DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        'engineer_visit_fee'  => "ALTER TABLE tv_clients ADD COLUMN engineer_visit_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        'engineer_visit_note' => "ALTER TABLE tv_clients ADD COLUMN engineer_visit_note VARCHAR(255) DEFAULT NULL",
        'latitude'            => "ALTER TABLE tv_clients ADD COLUMN latitude DECIMAL(10,7) DEFAULT NULL",
        'longitude'           => "ALTER TABLE tv_clients ADD COLUMN longitude DECIMAL(10,7) DEFAULT NULL",
    ];
    $available = array_fill_keys(array_keys($desired), false);

    try {
        $colsStmt = $conn->query("SHOW COLUMNS FROM tv_clients");
        $existing = [];
        foreach ($colsStmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $existing[$col['Field']] = true;
        }
        foreach ($desired as $name => $alterSql) {
            if (isset($existing[$name])) {
                $available[$name] = true;
                continue;
            }
            try {
                $conn->exec($alterSql);
                $available[$name] = true;
            } catch (PDOException $e) {
                $available[$name] = false;
            }
        }
    } catch (PDOException $e) {
        // Таблица может ещё не существовать на неинициализированной БД
    }

    return $available;
}

function parseTvCoord($raw, float $min, float $max): ?float
{
    if ($raw === null || trim((string) $raw) === '') {
        return null;
    }
    if (!is_numeric($raw)) {
        return null;
    }
    $val = (float) $raw;
    if ($val < $min || $val > $max) {
        return null;
    }
    return round($val, 7);
}

function formatRemainingSubscription(string $subscriptionDate, int $months): array
{
    if ($subscriptionDate === '' || $months <= 0) {
        return ['text' => '—', 'class' => 'sub-badge--neutral'];
    }
    try {
        $endDate = new DateTime($subscriptionDate);
        $endDate->modify('+' . $months . ' months');
        $today = new DateTime('today');
        $endDay = new DateTime($endDate->format('Y-m-d'));

        if ($endDay < $today) {
            $diff = $endDay->diff($today);
            $daysAgo = (int) $diff->days;
            return [
                'text' => "Истекла {$daysAgo} дн. назад (" . $endDay->format('d.m.Y') . ")",
                'class' => 'sub-badge--expired',
            ];
        }

        $diff = $today->diff($endDay);
        $totalMonths = ($diff->y * 12) + $diff->m;
        $days = $diff->d;
        $totalDays = (int) $diff->days;

        if ($totalDays === 0) {
            return ['text' => 'Истекает сегодня', 'class' => 'sub-badge--warning'];
        }

        $parts = [];
        if ($totalMonths > 0) {
            $parts[] = $totalMonths . ' мес.';
        }
        $parts[] = $days . ' дн.';
        $label = implode(' ', $parts) . ' (до ' . $endDay->format('d.m.Y') . ')';

        if ($totalDays <= 31) {
            return ['text' => $label, 'class' => 'sub-badge--warning'];
        }
        return ['text' => $label, 'class' => 'sub-badge--ok'];
    } catch (Exception $e) {
        return ['text' => 'Неверная дата', 'class' => 'sub-badge--neutral'];
    }
}

$tvCols = ensureTvClientsColumns($conn);
$success_message = null;
$error_message = null;

// Получение списка провайдеров
$providers = [];
try {
    $result_providers = $conn->query("SELECT id, operator FROM tv_providers ORDER BY operator ASC");
    $providers = $result_providers->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error_message = "Ошибка при загрузке провайдеров: " . $e->getMessage();
}

// Обработка POST-запросов
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $postedCsrf)) {
        $error_message = "Ошибка безопасности (неверный CSRF-токен). Обновите страницу и повторите попытку.";
    } elseif (isset($_POST['add_client'])) {
        $first_name = trim((string) ($_POST['first_name'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $provider_id = (int) ($_POST['provider_id'] ?? 0);
        $subscription_date = trim((string) ($_POST['subscription_date'] ?? ''));
        $months = (int) ($_POST['months'] ?? 0);
        $subscription_price = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['subscription_price'] ?? '0')), 2));
        $engineer_visit_fee = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['engineer_visit_fee'] ?? '0')), 2));
        $engineer_visit_note = trim((string) ($_POST['engineer_visit_note'] ?? ''));
        $login = trim((string) ($_POST['login'] ?? ''));
        $password = trim((string) ($_POST['password'] ?? ''));
        $device_count = max(1, (int) ($_POST['device_count'] ?? 1));
        $viewing_program = trim((string) ($_POST['viewing_program'] ?? ''));
        $latitude = parseTvCoord($_POST['latitude'] ?? null, -90.0, 90.0);
        $longitude = parseTvCoord($_POST['longitude'] ?? null, -180.0, 180.0);
        if ($latitude === null || $longitude === null) {
            $latitude = null;
            $longitude = null;
        }

        if ($first_name === '' || $phone === '' || $address === '' || $provider_id <= 0 || $subscription_date === '' || $months <= 0 || $login === '' || $password === '') {
            $error_message = "Заполните все обязательные поля клиента (имя, телефон, адрес, провайдер, дата, месяцы, логин, пароль).";
        } else {
            try {
                $fields = ['first_name', 'phone', 'address', 'provider_id', 'subscription_date', 'months', 'login', 'password', 'device_count', 'viewing_program'];
                $values = [$first_name, $phone, $address, $provider_id, $subscription_date, $months, $login, $password, $device_count, $viewing_program];

                if ($tvCols['subscription_price']) {
                    $fields[] = 'subscription_price';
                    $values[] = $subscription_price;
                }
                if ($tvCols['engineer_visit_fee']) {
                    $fields[] = 'engineer_visit_fee';
                    $values[] = $engineer_visit_fee;
                }
                if ($tvCols['engineer_visit_note']) {
                    $fields[] = 'engineer_visit_note';
                    $values[] = $engineer_visit_note !== '' ? $engineer_visit_note : null;
                }
                if ($tvCols['latitude'] && $tvCols['longitude']) {
                    $fields[] = 'latitude';
                    $fields[] = 'longitude';
                    $values[] = $latitude;
                    $values[] = $longitude;
                }

                $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                $stmt = $conn->prepare("INSERT INTO tv_clients (" . implode(', ', $fields) . ") VALUES ($placeholders)");
                $stmt->execute($values);
                $success_message = "Клиент успешно добавлен!";
            } catch (PDOException $e) {
                $error_message = "Ошибка при добавлении клиента: " . $e->getMessage();
            }
        }
    } elseif (isset($_POST['edit_client_full'])) {
        $client_id = (int) ($_POST['client_id'] ?? 0);
        $first_name = trim((string) ($_POST['first_name'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $provider_id = (int) ($_POST['provider_id'] ?? 0);
        $subscription_date = trim((string) ($_POST['subscription_date'] ?? ''));
        $months = (int) ($_POST['months'] ?? 0);
        $subscription_price = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['subscription_price'] ?? '0')), 2));
        $engineer_visit_fee = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['engineer_visit_fee'] ?? '0')), 2));
        $engineer_visit_note = trim((string) ($_POST['engineer_visit_note'] ?? ''));
        $login = trim((string) ($_POST['login'] ?? ''));
        $password = trim((string) ($_POST['password'] ?? ''));
        $device_count = max(1, (int) ($_POST['device_count'] ?? 1));
        $viewing_program = trim((string) ($_POST['viewing_program'] ?? ''));
        $latitude = parseTvCoord($_POST['latitude'] ?? null, -90.0, 90.0);
        $longitude = parseTvCoord($_POST['longitude'] ?? null, -180.0, 180.0);
        if ($latitude === null || $longitude === null) {
            $latitude = null;
            $longitude = null;
        }

        if ($client_id <= 0 || $first_name === '' || $phone === '' || $address === '' || $provider_id <= 0 || $subscription_date === '' || $months <= 0) {
            $error_message = "Заполните все обязательные поля для обновления клиента.";
        } else {
            try {
                $sets = [
                    'first_name = ?',
                    'phone = ?',
                    'address = ?',
                    'provider_id = ?',
                    'subscription_date = ?',
                    'months = ?',
                    'login = ?',
                    'password = ?',
                    'device_count = ?',
                    'viewing_program = ?',
                ];
                $values = [
                    $first_name,
                    $phone,
                    $address,
                    $provider_id,
                    $subscription_date,
                    $months,
                    $login,
                    $password,
                    $device_count,
                    $viewing_program,
                ];

                if ($tvCols['subscription_price']) {
                    $sets[] = 'subscription_price = ?';
                    $values[] = $subscription_price;
                }
                if ($tvCols['engineer_visit_fee']) {
                    $sets[] = 'engineer_visit_fee = ?';
                    $values[] = $engineer_visit_fee;
                }
                if ($tvCols['engineer_visit_note']) {
                    $sets[] = 'engineer_visit_note = ?';
                    $values[] = $engineer_visit_note !== '' ? $engineer_visit_note : null;
                }
                if ($tvCols['latitude'] && $tvCols['longitude']) {
                    $sets[] = 'latitude = ?';
                    $sets[] = 'longitude = ?';
                    $values[] = $latitude;
                    $values[] = $longitude;
                }

                $values[] = $client_id;
                $stmt = $conn->prepare("UPDATE tv_clients SET " . implode(', ', $sets) . " WHERE id = ?");
                $stmt->execute($values);
                $success_message = "Данные клиента успешно обновлены!";
            } catch (PDOException $e) {
                $error_message = "Ошибка при обновлении клиента: " . $e->getMessage();
            }
        }
    } elseif (isset($_POST['update_client'])) {
        // Обратная совместимость с быстрым обновлением подписки / выезда
        $client_id = (int) ($_POST['client_id'] ?? 0);
        $new_subscription_date = trim((string) ($_POST['new_subscription_date'] ?? ''));
        $new_months = (int) ($_POST['new_months'] ?? 0);

        if ($client_id > 0 && $new_subscription_date !== '' && $new_months > 0) {
            try {
                $sets = ['subscription_date = ?', 'months = ?'];
                $values = [$new_subscription_date, $new_months];

                if ($tvCols['subscription_price'] && isset($_POST['new_subscription_price'])) {
                    $sets[] = 'subscription_price = ?';
                    $values[] = max(0.0, round((float) str_replace(',', '.', (string) $_POST['new_subscription_price']), 2));
                }
                if ($tvCols['engineer_visit_fee'] && isset($_POST['new_engineer_visit_fee'])) {
                    $sets[] = 'engineer_visit_fee = ?';
                    $values[] = max(0.0, round((float) str_replace(',', '.', (string) $_POST['new_engineer_visit_fee']), 2));
                }

                $values[] = $client_id;
                $stmt = $conn->prepare("UPDATE tv_clients SET " . implode(', ', $sets) . " WHERE id = ?");
                $stmt->execute($values);
                $success_message = "Информация о клиенте успешно обновлена!";
            } catch (PDOException $e) {
                $error_message = "Ошибка при обновлении информации: " . $e->getMessage();
            }
        }
    } elseif (isset($_POST['delete_client'])) {
        $client_id = (int) ($_POST['client_id'] ?? 0);
        if ($client_id > 0) {
            try {
                $stmt = $conn->prepare("DELETE FROM tv_clients WHERE id = ?");
                $stmt->execute([$client_id]);
                $success_message = "Клиент успешно удален!";
            } catch (PDOException $e) {
                $error_message = "Ошибка при удалении клиента: " . $e->getMessage();
            }
        }
    }
}

// Сводные метрики по ВСЕМ TV-клиентам (отдельно подписки и отдельно платные выезды инженера)
$summary = [
    'total_clients' => 0,
    'mapped_clients' => 0,
    'subscription_revenue' => 0.0,
    'engineer_visit_total' => 0.0,
    'engineer_visit_count' => 0,
];
try {
    $subExpr = $tvCols['subscription_price'] ? 'COALESCE(SUM(subscription_price), 0)' : '0';
    $feeExpr = $tvCols['engineer_visit_fee'] ? 'COALESCE(SUM(engineer_visit_fee), 0)' : '0';
    $feeCntExpr = $tvCols['engineer_visit_fee'] ? 'SUM(CASE WHEN engineer_visit_fee > 0 THEN 1 ELSE 0 END)' : '0';
    $mapCntExpr = ($tvCols['latitude'] && $tvCols['longitude'])
        ? 'SUM(CASE WHEN latitude IS NOT NULL AND longitude IS NOT NULL THEN 1 ELSE 0 END)'
        : '0';

    $sumStmt = $conn->query("
        SELECT
            COUNT(*) AS total_clients,
            COALESCE($mapCntExpr, 0) AS mapped_clients,
            $subExpr AS subscription_revenue,
            $feeExpr AS engineer_visit_total,
            COALESCE($feeCntExpr, 0) AS engineer_visit_count
        FROM tv_clients
    ");
    $row = $sumStmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $summary['total_clients'] = (int) $row['total_clients'];
        $summary['mapped_clients'] = (int) $row['mapped_clients'];
        $summary['subscription_revenue'] = (float) $row['subscription_revenue'];
        $summary['engineer_visit_total'] = (float) $row['engineer_visit_total'];
        $summary['engineer_visit_count'] = (int) $row['engineer_visit_count'];
    }
} catch (PDOException $e) {
    // Безопасный fallback с нулями
}

// Поиск и фильтрация клиентов
$search_query = trim((string) ($_GET['search'] ?? ''));
$only_visits = isset($_GET['only_visits']) && $_GET['only_visits'] === '1';

$clients = [];
try {
    $where = [];
    $params = [];

    if ($search_query !== '') {
        $like = '%' . $search_query . '%';
        if ($tvCols['engineer_visit_note']) {
            $where[] = "(c.first_name LIKE ? OR c.phone LIKE ? OR c.address LIKE ? OR c.login LIKE ? OR c.engineer_visit_note LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like);
        } else {
            $where[] = "(c.first_name LIKE ? OR c.phone LIKE ? OR c.address LIKE ? OR c.login LIKE ?)";
            array_push($params, $like, $like, $like, $like);
        }
    }

    if ($only_visits && $tvCols['engineer_visit_fee']) {
        $where[] = "c.engineer_visit_fee > 0";
    }

    $sql = "SELECT c.*, p.operator FROM tv_clients c LEFT JOIN tv_providers p ON c.provider_id = p.id";
    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }
    $sql .= " ORDER BY c.id DESC";

    $stmt_clients = $conn->prepare($sql);
    $stmt_clients->execute($params);
    $clients = $stmt_clients->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error_message = "Ошибка при получении списка клиентов: " . $e->getMessage();
}

// Подготовка данных для обзорной карты (только сохранённые координаты из БД)
$mapClientsPayload = [];
foreach ($clients as $c) {
    $mapClientsPayload[] = [
        'id' => (int) $c['id'],
        'name' => (string) ($c['first_name'] ?? ''),
        'phone' => (string) ($c['phone'] ?? ''),
        'address' => (string) ($c['address'] ?? ''),
        'provider' => (string) ($c['operator'] ?? ''),
        'engineer_visit_fee' => (float) ($c['engineer_visit_fee'] ?? 0),
        'latitude' => isset($c['latitude']) && $c['latitude'] !== null ? (float) $c['latitude'] : null,
        'longitude' => isset($c['longitude']) && $c['longitude'] !== null ? (float) $c['longitude'] : null,
    ];
}

$form_action = $is_direct_access ? '' : 'admin.php?page=tv_clients';
?>
<?php if ($is_direct_access): ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Управление TV-клиентами</title>
    <link rel="stylesheet" href="../css/admin.css">
</head>
<body style="padding: 20px;">
<?php endif; ?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">

<style>
    .tv-clients-page {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        color: #1f2937;
    }
    .tv-clients-page * {
        box-sizing: border-box;
    }
    .tv-page-header {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        margin-bottom: 18px;
    }
    .tv-page-header h1 {
        margin: 0;
        font-size: 24px;
        color: #111827;
    }
    .tv-metrics-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 16px;
        margin-bottom: 22px;
    }
    .tv-metric-card {
        background: #ffffff;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 16px 18px;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
        border-left: 4px solid #0073aa;
    }
    .tv-metric-card--sub {
        border-left-color: #2563eb;
    }
    .tv-metric-card--engineer {
        border-left-color: #059669;
        background: linear-gradient(135deg, #ffffff 0%, #ecfdf5 100%);
    }
    .tv-metric-card--total {
        border-left-color: #7c3aed;
    }
    .tv-metric-label {
        font-size: 13px;
        font-weight: 600;
        color: #4b5563;
        margin-bottom: 6px;
    }
    .tv-metric-value {
        font-size: 26px;
        font-weight: 700;
        color: #111827;
        line-height: 1.2;
    }
    .tv-metric-card--engineer .tv-metric-value {
        color: #047857;
    }
    .tv-metric-sub {
        font-size: 12px;
        color: #6b7280;
        margin-top: 6px;
    }
    .tv-alert {
        margin: 12px 0;
        padding: 12px 16px;
        border-radius: 8px;
        font-weight: 500;
    }
    .tv-alert--success {
        background: #dcfce7;
        color: #166534;
        border: 1px solid #bbf7d0;
    }
    .tv-alert--error {
        background: #fee2e2;
        color: #991b1b;
        border: 1px solid #fecaca;
    }
    .tv-card {
        background: #fff;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 16px 18px;
        margin-bottom: 20px;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
    }
    .tv-card-header {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
        margin-bottom: 12px;
    }
    .tv-card-header h2 {
        margin: 0;
        font-size: 18px;
        color: #111827;
    }
    .tv-search-bar {
        display: flex;
        flex-wrap: wrap;
        gap: 10px;
        align-items: center;
        margin-bottom: 18px;
    }
    .tv-search-bar input[type="text"] {
        flex: 1;
        min-width: 220px;
        padding: 9px 12px;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        font-size: 14px;
    }
    .tv-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 9px 14px;
        border: none;
        border-radius: 6px;
        font-size: 14px;
        font-weight: 500;
        cursor: pointer;
        text-decoration: none;
        transition: background-color 0.2s, opacity 0.2s;
    }
    .tv-btn--primary { background: #0073aa; color: #fff; }
    .tv-btn--primary:hover { background: #005c8a; }
    .tv-btn--success { background: #059669; color: #fff; }
    .tv-btn--success:hover { background: #047857; }
    .tv-btn--warning { background: #d97706; color: #fff; }
    .tv-btn--warning:hover { background: #b45309; }
    .tv-btn--danger { background: #dc2626; color: #fff; }
    .tv-btn--danger:hover { background: #b91c1c; }
    .tv-btn--ghost { background: #f3f4f6; color: #374151; border: 1px solid #d1d5db; }
    .tv-btn--ghost:hover { background: #e5e7eb; }
    .tv-btn--sm { padding: 5px 10px; font-size: 12px; }
    .accordiontv {
        background: #0073aa;
        color: #fff;
        cursor: pointer;
        padding: 12px 16px;
        border: none;
        text-align: left;
        font-size: 15px;
        font-weight: 600;
        width: 100%;
        border-radius: 8px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        transition: background-color 0.2s;
    }
    .accordiontv:hover { background: #005c8a; }
    .tv-panel {
        display: none;
        background: #fff;
        margin-top: 10px;
        padding: 18px;
        border: 1px solid #e5e7eb;
        border-radius: 8px;
    }
    .tv-panel.open { display: block; }
    .tv-form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
        gap: 14px;
    }
    .tv-form-group {
        margin-bottom: 12px;
        position: relative;
    }
    .tv-form-group--full {
        grid-column: 1 / -1;
    }
    .tv-form-group label {
        display: block;
        margin-bottom: 5px;
        font-size: 13px;
        font-weight: 600;
        color: #374151;
    }
    .tv-form-group input,
    .tv-form-group select {
        width: 100%;
        padding: 9px 11px;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        font-size: 14px;
        background: #fff;
    }
    .tv-engineer-box {
        grid-column: 1 / -1;
        background: #ecfdf5;
        border: 1px solid #a7f3d0;
        border-radius: 8px;
        padding: 14px;
    }
    .tv-engineer-box-title {
        font-size: 14px;
        font-weight: 700;
        color: #065f46;
        margin-bottom: 10px;
    }
    .geo-input-row {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        align-items: stretch;
    }
    .geo-input-wrap {
        flex: 1;
        min-width: 240px;
        position: relative;
    }
    .geo-country-select {
        width: 160px !important;
        flex-shrink: 0;
    }
    .geo-dropdown {
        display: none;
        position: absolute;
        top: calc(100% + 4px);
        left: 0;
        right: 0;
        background: #fff;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        box-shadow: 0 10px 25px rgba(15, 23, 42, 0.14);
        z-index: 1200;
        max-height: 280px;
        overflow-y: auto;
    }
    .geo-suggestion-item {
        display: block;
        width: 100%;
        text-align: left;
        background: #fff;
        border: none;
        border-bottom: 1px solid #f1f5f9;
        padding: 9px 12px;
        cursor: pointer;
    }
    .geo-suggestion-item:last-child { border-bottom: none; }
    .geo-suggestion-item:hover,
    .geo-suggestion-item.active {
        background: #eff6ff;
    }
    .geo-suggestion-main {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 2px;
    }
    .geo-suggestion-badge {
        display: inline-block;
        padding: 2px 6px;
        font-size: 11px;
        font-weight: 600;
        border-radius: 4px;
        background: #dbeafe;
        color: #1d4ed8;
        flex-shrink: 0;
    }
    .geo-suggestion-short {
        font-size: 13px;
        font-weight: 600;
        color: #111827;
    }
    .geo-suggestion-full {
        font-size: 12px;
        color: #6b7280;
    }
    .geo-suggestion-empty {
        padding: 10px 12px;
        font-size: 13px;
        color: #6b7280;
    }
    .geo-status {
        margin-top: 6px;
        font-size: 12px;
        padding: 6px 10px;
        border-radius: 6px;
    }
    .geo-status--idle { background: #f3f4f6; color: #4b5563; }
    .geo-status--loading { background: #eff6ff; color: #1d4ed8; }
    .geo-status--verified { background: #dcfce7; color: #166534; font-weight: 600; }
    .geo-status--warn { background: #fef3c7; color: #92400e; }
    .geo-status--error { background: #fee2e2; color: #991b1b; }
    .geo-map-box {
        width: 100%;
        height: 270px;
        margin-top: 8px;
        border-radius: 8px;
        border: 1px solid #d1d5db;
        z-index: 1;
    }
    .geo-overview-map {
        width: 100%;
        height: 360px;
        border-radius: 8px;
        border: 1px solid #d1d5db;
        z-index: 1;
    }
    .geo-popup-title { font-weight: 700; font-size: 14px; margin-bottom: 4px; color: #111827; }
    .geo-popup-row { font-size: 12px; margin-bottom: 2px; color: #374151; }
    .geo-popup-fee { color: #047857; font-weight: 600; }
    .tv-table-wrap {
        overflow-x: auto;
        background: #fff;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
    }
    .tv-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
    }
    .tv-table th,
    .tv-table td {
        padding: 10px 11px;
        border-bottom: 1px solid #e5e7eb;
        text-align: left;
        vertical-align: top;
    }
    .tv-table th {
        background: #f8fafc;
        color: #334155;
        font-weight: 700;
        white-space: nowrap;
    }
    .tv-table tr:hover td {
        background: #f9fafb;
    }
    .sub-badge {
        display: inline-block;
        padding: 3px 7px;
        border-radius: 5px;
        font-size: 12px;
        font-weight: 600;
    }
    .sub-badge--ok { background: #dcfce7; color: #166534; }
    .sub-badge--warning { background: #fef3c7; color: #92400e; }
    .sub-badge--expired { background: #fee2e2; color: #991b1b; }
    .sub-badge--neutral { background: #f3f4f6; color: #4b5563; }
    .fee-badge {
        display: inline-block;
        padding: 3px 8px;
        border-radius: 6px;
        font-weight: 700;
        background: #d1fae5;
        color: #065f46;
        white-space: nowrap;
    }
    .fee-note {
        font-size: 11px;
        color: #4b5563;
        margin-top: 3px;
        max-width: 180px;
    }
    .tv-pass-mask {
        font-family: monospace;
        letter-spacing: 1px;
    }
    .tv-actions-col {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }
    /* Модальное окно редактирования */
    .tv-modal-backdrop {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.55);
        z-index: 2000;
        overflow-y: auto;
        padding: 24px 12px;
    }
    .tv-modal-backdrop.open {
        display: flex;
        align-items: flex-start;
        justify-content: center;
    }
    .tv-modal {
        background: #fff;
        width: 100%;
        max-width: 820px;
        border-radius: 12px;
        padding: 20px 22px;
        box-shadow: 0 20px 50px rgba(15, 23, 42, 0.25);
    }
    .tv-modal-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        border-bottom: 1px solid #e5e7eb;
        padding-bottom: 12px;
        margin-bottom: 16px;
    }
    .tv-modal-header h3 {
        margin: 0;
        font-size: 18px;
    }
    .tv-modal-close {
        background: transparent;
        border: none;
        font-size: 24px;
        line-height: 1;
        cursor: pointer;
        color: #6b7280;
    }
    .tv-modal-close:hover { color: #111827; }
    @media (max-width: 768px) {
        .geo-country-select { width: 100% !important; }
    }
</style>

<div class="tv-clients-page">
    <div class="tv-page-header">
        <h1>Управление TV-клиентами</h1>
    </div>

    <?php if ($success_message !== null): ?>
        <div class="tv-alert tv-alert--success"><?= htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($error_message !== null): ?>
        <div class="tv-alert tv-alert--error"><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- Сводные метрики: подписки отдельно от платных выездов инженера -->
    <div class="tv-metrics-grid">
        <div class="tv-metric-card">
            <div class="tv-metric-label">Всего TV-клиентов</div>
            <div class="tv-metric-value"><?= $summary['total_clients'] ?></div>
            <div class="tv-metric-sub">На карте с точными координатами: <?= $summary['mapped_clients'] ?> из <?= $summary['total_clients'] ?></div>
        </div>
        <div class="tv-metric-card tv-metric-card--sub">
            <div class="tv-metric-label">Выручка от подписок</div>
            <div class="tv-metric-value"><?= number_format($summary['subscription_revenue'], 2, '.', ' ') ?> €</div>
            <div class="tv-metric-sub">Отдельно от исправлений и выездов</div>
        </div>
        <div class="tv-metric-card tv-metric-card--engineer">
            <div class="tv-metric-label">Заработано на исправлениях / платных выездах инженера</div>
            <div class="tv-metric-value"><?= number_format($summary['engineer_visit_total'], 2, '.', ' ') ?> €</div>
            <div class="tv-metric-sub">Платных выездов: <?= $summary['engineer_visit_count'] ?> (учитывается отдельно от подписок)</div>
        </div>
        <div class="tv-metric-card tv-metric-card--total">
            <div class="tv-metric-label">Общий доход TV (подписки + выезды)</div>
            <div class="tv-metric-value"><?= number_format($summary['subscription_revenue'] + $summary['engineer_visit_total'], 2, '.', ' ') ?> €</div>
            <div class="tv-metric-sub">Суммарно по двум направлениям</div>
        </div>
    </div>

    <!-- Поиск и фильтр -->
    <form method="GET" action="<?= $is_direct_access ? '' : 'admin.php' ?>" class="tv-search-bar">
        <?php if (!$is_direct_access): ?>
            <input type="hidden" name="page" value="tv_clients">
        <?php endif; ?>
        <input type="text" name="search" value="<?= htmlspecialchars($search_query, ENT_QUOTES, 'UTF-8') ?>" placeholder="Поиск по имени, телефону, адресу, логину или примечанию">
        <label style="display:inline-flex;align-items:center;gap:6px;font-size:13px;cursor:pointer;white-space:nowrap;">
            <input type="checkbox" name="only_visits" value="1" <?= $only_visits ? 'checked' : '' ?>>
            Только с платным выездом
        </label>
        <button type="submit" class="tv-btn tv-btn--primary">Поиск</button>
        <a href="<?= $is_direct_access ? 'tv_clients.php' : 'admin.php?page=tv_clients' ?>" class="tv-btn tv-btn--ghost">Сбросить</a>
    </form>

    <!-- Аккордеон добавления нового TV-клиента -->
    <div style="margin-bottom: 20px;">
        <button type="button" class="accordiontv" id="toggleAddTvClient">
            <span>+ Добавить нового TV-клиента</span>
            <span id="toggleAddTvClientIcon">▼</span>
        </button>
        <div class="tv-panel" id="addTvClientPanel">
            <form method="POST" action="<?= htmlspecialchars($form_action, ENT_QUOTES, 'UTF-8') ?>" id="addTvClientForm">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <div class="tv-form-grid">
                    <div class="tv-form-group">
                        <label for="add_first_name">Имя клиента *</label>
                        <input type="text" id="add_first_name" name="first_name" required>
                    </div>
                    <div class="tv-form-group">
                        <label for="add_phone">Телефон *</label>
                        <input type="text" id="add_phone" name="phone" required>
                    </div>
                    <div class="tv-form-group">
                        <label for="add_provider_id">Провайдер *</label>
                        <select id="add_provider_id" name="provider_id" required>
                            <option value="">Выберите провайдера</option>
                            <?php foreach ($providers as $provider): ?>
                                <option value="<?= (int) $provider['id'] ?>"><?= htmlspecialchars((string) $provider['operator'], ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Адрес с автодополнением и интерактивной картой -->
                    <div class="tv-form-group tv-form-group--full">
                        <label for="add_address">Адрес * (выберите подсказку из списка или кликните по карте для точных координат)</label>
                        <div class="geo-input-row">
                            <div class="geo-input-wrap">
                                <input type="text" id="add_address" name="address" placeholder="Например: Brīvības iela 10, Rīga" required>
                                <div class="geo-dropdown" id="add_address_dropdown"></div>
                            </div>
                            <select id="add_address_country" class="geo-country-select" title="Регион поиска">
                                <option value="lv" selected>Латвия (LV)</option>
                                <option value="eu">Европа</option>
                                <option value="ru">Россия (RU)</option>
                                <option value="">Все страны</option>
                            </select>
                            <button type="button" id="add_address_search_btn" class="tv-btn tv-btn--primary">Найти на карте</button>
                            <button type="button" id="add_address_clear_btn" class="tv-btn tv-btn--ghost" title="Сбросить точку">Сброс</button>
                        </div>
                        <input type="hidden" id="add_latitude" name="latitude" value="">
                        <input type="hidden" id="add_longitude" name="longitude" value="">
                        <div id="add_address_status" class="geo-status geo-status--idle"></div>
                        <div id="add_address_map" class="geo-map-box"></div>
                    </div>

                    <div class="tv-form-group">
                        <label for="add_subscription_date">Подписка куплена *</label>
                        <input type="date" id="add_subscription_date" name="subscription_date" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="tv-form-group">
                        <label for="add_months">Месяцев *</label>
                        <input type="number" id="add_months" name="months" min="1" value="1" required>
                    </div>
                    <div class="tv-form-group">
                        <label for="add_subscription_price">Стоимость подписки (€)</label>
                        <input type="number" id="add_subscription_price" name="subscription_price" step="0.01" min="0" value="0.00" placeholder="0.00">
                    </div>

                    <!-- Отдельный блок: Платный выезд инженера / исправление -->
                    <div class="tv-engineer-box">
                        <div class="tv-engineer-box-title">Платный выезд инженера / исправление (учитывается отдельно от подписки)</div>
                        <div class="tv-form-grid">
                            <div class="tv-form-group" style="margin-bottom:0;">
                                <label for="add_engineer_visit_fee">Сумма за выезд / исправление (€)</label>
                                <input type="number" id="add_engineer_visit_fee" name="engineer_visit_fee" step="0.01" min="0" value="0.00" placeholder="0.00">
                            </div>
                            <div class="tv-form-group" style="margin-bottom:0;">
                                <label for="add_engineer_visit_note">Примечание к выезду / работам</label>
                                <input type="text" id="add_engineer_visit_note" name="engineer_visit_note" placeholder="Например: настройка приставки, замена кабеля">
                            </div>
                        </div>
                    </div>

                    <div class="tv-form-group">
                        <label for="add_login">Логин *</label>
                        <input type="text" id="add_login" name="login" required>
                    </div>
                    <div class="tv-form-group">
                        <label for="add_password">Пароль *</label>
                        <input type="text" id="add_password" name="password" required>
                    </div>
                    <div class="tv-form-group">
                        <label for="add_device_count">Количество устройств *</label>
                        <input type="number" id="add_device_count" name="device_count" min="1" value="1" required>
                    </div>
                    <div class="tv-form-group">
                        <label for="add_viewing_program">Программа для просмотра</label>
                        <input type="text" id="add_viewing_program" name="viewing_program" placeholder="Например: TiviMate, OttPlayer">
                    </div>
                </div>

                <div style="margin-top: 14px;">
                    <button type="submit" name="add_client" class="tv-btn tv-btn--success" style="width:100%;padding:12px;">Добавить TV-клиента</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Обзорная карта TV-клиентов по сохранённым координатам -->
    <div class="tv-card">
        <div class="tv-card-header">
            <h2>Карта TV-клиентов</h2>
            <span style="font-size:13px;color:#6b7280;">
                Отображаются сохранённые координаты из базы данных (на карте: <strong><?= $summary['mapped_clients'] ?></strong> из <strong><?= $summary['total_clients'] ?></strong>)
            </span>
        </div>
        <div id="tvOverviewMap" class="geo-overview-map"></div>
    </div>

    <!-- Список клиентов -->
    <div class="tv-card">
        <div class="tv-card-header">
            <h2>Список TV-клиентов (<?= count($clients) ?>)</h2>
        </div>

        <?php if (!empty($clients)): ?>
            <div class="tv-table-wrap">
                <table class="tv-table">
                    <thead>
                        <tr>
                            <th>Имя</th>
                            <th>Телефон</th>
                            <th>Адрес и карта</th>
                            <th>Провайдер</th>
                            <th>Подписка</th>
                            <th>Стоимость подписки</th>
                            <th>Платный выезд инженера</th>
                            <th>Доступ / Устройства</th>
                            <th>Действия</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($clients as $client): ?>
                            <?php
                                $rem = formatRemainingSubscription((string) ($client['subscription_date'] ?? ''), (int) ($client['months'] ?? 0));
                                $hasCoords = isset($client['latitude'], $client['longitude']) && $client['latitude'] !== null && $client['longitude'] !== null;
                                $subPrice = (float) ($client['subscription_price'] ?? 0);
                                $visitFee = (float) ($client['engineer_visit_fee'] ?? 0);
                                $visitNote = trim((string) ($client['engineer_visit_note'] ?? ''));
                                $clientJson = htmlspecialchars(json_encode([
                                    'id' => (int) $client['id'],
                                    'first_name' => (string) ($client['first_name'] ?? ''),
                                    'phone' => (string) ($client['phone'] ?? ''),
                                    'address' => (string) ($client['address'] ?? ''),
                                    'provider_id' => (int) ($client['provider_id'] ?? 0),
                                    'subscription_date' => (string) ($client['subscription_date'] ?? ''),
                                    'months' => (int) ($client['months'] ?? 1),
                                    'subscription_price' => number_format($subPrice, 2, '.', ''),
                                    'engineer_visit_fee' => number_format($visitFee, 2, '.', ''),
                                    'engineer_visit_note' => $visitNote,
                                    'login' => (string) ($client['login'] ?? ''),
                                    'password' => (string) ($client['password'] ?? ''),
                                    'device_count' => (int) ($client['device_count'] ?? 1),
                                    'viewing_program' => (string) ($client['viewing_program'] ?? ''),
                                    'latitude' => $hasCoords ? (string) $client['latitude'] : '',
                                    'longitude' => $hasCoords ? (string) $client['longitude'] : '',
                                ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td style="white-space:nowrap;"><?= htmlspecialchars((string) ($client['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <div><?= htmlspecialchars((string) ($client['address'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                    <div style="margin-top:5px;">
                                        <?php if ($hasCoords): ?>
                                            <button type="button" class="tv-btn tv-btn--ghost tv-btn--sm" onclick="focusTvClientOnMap(<?= (int) $client['id'] ?>)">📍 На карте</button>
                                        <?php else: ?>
                                            <button type="button" class="tv-btn tv-btn--warning tv-btn--sm" data-client="<?= $clientJson ?>" onclick="openEditTvClientFromButton(this, true)">⚠ Указать на карте</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td><?= htmlspecialchars((string) ($client['operator'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <div>с <?= htmlspecialchars((string) ($client['subscription_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?> (<?= (int) ($client['months'] ?? 0) ?> мес.)</div>
                                    <div style="margin-top:4px;">
                                        <span class="sub-badge <?= $rem['class'] ?>"><?= htmlspecialchars($rem['text'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                </td>
                                <td style="white-space:nowrap;font-weight:600;">
                                    <?= $subPrice > 0 ? number_format($subPrice, 2, '.', ' ') . ' €' : '—' ?>
                                </td>
                                <td>
                                    <?php if ($visitFee > 0): ?>
                                        <span class="fee-badge"><?= number_format($visitFee, 2, '.', ' ') ?> €</span>
                                        <?php if ($visitNote !== ''): ?>
                                            <div class="fee-note"><?= htmlspecialchars($visitNote, ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="color:#9ca3af;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><strong>Логин:</strong> <?= htmlspecialchars((string) ($client['login'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                    <div>
                                        <strong>Пароль:</strong>
                                        <span class="tv-pass-mask" data-pass="<?= htmlspecialchars((string) ($client['password'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" data-revealed="0">••••••</span>
                                        <button type="button" class="tv-btn tv-btn--ghost tv-btn--sm" style="padding:2px 6px;font-size:11px;" onclick="toggleTvPassword(this)">Показать</button>
                                    </div>
                                    <div style="font-size:12px;color:#4b5563;margin-top:3px;">
                                        Устр.: <?= (int) ($client['device_count'] ?? 1) ?> · <?= htmlspecialchars((string) ($client['viewing_program'] ?? '—'), ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="tv-actions-col">
                                        <button type="button" class="tv-btn tv-btn--primary tv-btn--sm" data-client="<?= $clientJson ?>" onclick="openEditTvClientFromButton(this, false)">Редактировать</button>
                                        <form method="POST" action="<?= htmlspecialchars($form_action, ENT_QUOTES, 'UTF-8') ?>" style="display:inline;" onsubmit="return confirm('Удалить этого TV-клиента?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="client_id" value="<?= (int) $client['id'] ?>">
                                            <button type="submit" name="delete_client" class="tv-btn tv-btn--danger tv-btn--sm">Удалить</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p style="color:#6b7280;">Клиенты не найдены.</p>
        <?php endif; ?>
    </div>
</div>

<!-- Модальное окно полного редактирования TV-клиента (подписка, платный выезд инженера, адрес и карта) -->
<div class="tv-modal-backdrop" id="editTvModal" aria-hidden="true">
    <div class="tv-modal" role="dialog" aria-modal="true" aria-labelledby="editTvModalTitle">
        <div class="tv-modal-header">
            <h3 id="editTvModalTitle">Редактирование TV-клиента</h3>
            <button type="button" class="tv-modal-close" id="closeEditTvModal" aria-label="Закрыть">&times;</button>
        </div>
        <form method="POST" action="<?= htmlspecialchars($form_action, ENT_QUOTES, 'UTF-8') ?>" id="editTvClientForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="client_id" id="edit_client_id" value="">

            <div class="tv-form-grid">
                <div class="tv-form-group">
                    <label for="edit_first_name">Имя клиента *</label>
                    <input type="text" id="edit_first_name" name="first_name" required>
                </div>
                <div class="tv-form-group">
                    <label for="edit_phone">Телефон *</label>
                    <input type="text" id="edit_phone" name="phone" required>
                </div>
                <div class="tv-form-group">
                    <label for="edit_provider_id">Провайдер *</label>
                    <select id="edit_provider_id" name="provider_id" required>
                        <option value="">Выберите провайдера</option>
                        <?php foreach ($providers as $provider): ?>
                            <option value="<?= (int) $provider['id'] ?>"><?= htmlspecialchars((string) $provider['operator'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="tv-form-group tv-form-group--full">
                    <label for="edit_address">Адрес * (выберите подсказку или перетащите маркер на карте)</label>
                    <div class="geo-input-row">
                        <div class="geo-input-wrap">
                            <input type="text" id="edit_address" name="address" required>
                            <div class="geo-dropdown" id="edit_address_dropdown"></div>
                        </div>
                        <select id="edit_address_country" class="geo-country-select" title="Регион поиска">
                            <option value="lv" selected>Латвия (LV)</option>
                            <option value="eu">Европа</option>
                            <option value="ru">Россия (RU)</option>
                            <option value="">Все страны</option>
                        </select>
                        <button type="button" id="edit_address_search_btn" class="tv-btn tv-btn--primary">Найти на карте</button>
                        <button type="button" id="edit_address_clear_btn" class="tv-btn tv-btn--ghost">Сброс</button>
                    </div>
                    <input type="hidden" id="edit_latitude" name="latitude" value="">
                    <input type="hidden" id="edit_longitude" name="longitude" value="">
                    <div id="edit_address_status" class="geo-status geo-status--idle"></div>
                    <div id="edit_address_map" class="geo-map-box"></div>
                </div>

                <div class="tv-form-group">
                    <label for="edit_subscription_date">Дата покупки подписки *</label>
                    <input type="date" id="edit_subscription_date" name="subscription_date" required>
                </div>
                <div class="tv-form-group">
                    <label for="edit_months">Месяцев *</label>
                    <input type="number" id="edit_months" name="months" min="1" required>
                </div>
                <div class="tv-form-group">
                    <label for="edit_subscription_price">Стоимость подписки (€)</label>
                    <input type="number" id="edit_subscription_price" name="subscription_price" step="0.01" min="0" value="0.00">
                </div>

                <div class="tv-engineer-box">
                    <div class="tv-engineer-box-title">Платный выезд инженера / исправление</div>
                    <div class="tv-form-grid">
                        <div class="tv-form-group" style="margin-bottom:0;">
                            <label for="edit_engineer_visit_fee">Сумма за выезд / исправление (€)</label>
                            <input type="number" id="edit_engineer_visit_fee" name="engineer_visit_fee" step="0.01" min="0" value="0.00">
                        </div>
                        <div class="tv-form-group" style="margin-bottom:0;">
                            <label for="edit_engineer_visit_note">Примечание к выезду / работам</label>
                            <input type="text" id="edit_engineer_visit_note" name="engineer_visit_note">
                        </div>
                    </div>
                </div>

                <div class="tv-form-group">
                    <label for="edit_login">Логин *</label>
                    <input type="text" id="edit_login" name="login" required>
                </div>
                <div class="tv-form-group">
                    <label for="edit_password">Пароль *</label>
                    <input type="text" id="edit_password" name="password" required>
                </div>
                <div class="tv-form-group">
                    <label for="edit_device_count">Количество устройств *</label>
                    <input type="number" id="edit_device_count" name="device_count" min="1" required>
                </div>
                <div class="tv-form-group">
                    <label for="edit_viewing_program">Программа для просмотра</label>
                    <input type="text" id="edit_viewing_program" name="viewing_program">
                </div>
            </div>

            <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:16px;">
                <button type="button" class="tv-btn tv-btn--ghost" id="cancelEditTvModal">Отмена</button>
                <button type="submit" name="edit_client_full" class="tv-btn tv-btn--success">Сохранить изменения</button>
            </div>
        </form>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="<?= htmlspecialchars($asset_prefix, ENT_QUOTES, 'UTF-8') ?>js/address-map.js"></script>
<script>
(function () {
    const geocodeEndpoint = <?= json_encode($asset_prefix . 'ajax/geocode.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const overviewClients = <?= json_encode($mapClientsPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    let addPicker = null;
    let editPicker = null;
    let overviewMap = null;

    document.addEventListener('DOMContentLoaded', function () {
        // Обзорная карта всех TV-клиентов по сохранённым координатам
        overviewMap = new window.ClientOverviewMap({
            mapEl: '#tvOverviewMap',
            clients: overviewClients,
        });

        // Аккордеон добавления клиента с ленивой инициализацией и invalidateSize() карты
        const toggleBtn = document.getElementById('toggleAddTvClient');
        const addPanel = document.getElementById('addTvClientPanel');
        const toggleIcon = document.getElementById('toggleAddTvClientIcon');

        toggleBtn.addEventListener('click', function () {
            const isOpen = addPanel.classList.toggle('open');
            toggleIcon.textContent = isOpen ? '▲' : '▼';
            if (isOpen) {
                if (!addPicker) {
                    addPicker = new window.AddressMapPicker({
                        geocodeUrl: geocodeEndpoint,
                        addressInput: '#add_address',
                        latInput: '#add_latitude',
                        lngInput: '#add_longitude',
                        countrySelect: '#add_address_country',
                        searchBtn: '#add_address_search_btn',
                        clearBtn: '#add_address_clear_btn',
                        dropdown: '#add_address_dropdown',
                        statusEl: '#add_address_status',
                        mapEl: '#add_address_map',
                    });
                }
                addPicker.invalidate();
            }
        });

        // Закрытие модального окна редактирования
        const editModal = document.getElementById('editTvModal');
        const closeModal = function () {
            editModal.classList.remove('open');
            editModal.setAttribute('aria-hidden', 'true');
        };
        document.getElementById('closeEditTvModal').addEventListener('click', closeModal);
        document.getElementById('cancelEditTvModal').addEventListener('click', closeModal);
        editModal.addEventListener('click', function (e) {
            if (e.target === editModal) closeModal();
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && editModal.classList.contains('open')) closeModal();
        });
    });

    window.focusTvClientOnMap = function (clientId) {
        if (overviewMap) {
            overviewMap.focusClient(clientId);
        }
    };

    window.toggleTvPassword = function (btn) {
        const span = btn.previousElementSibling;
        if (!span) return;
        const revealed = span.getAttribute('data-revealed') === '1';
        if (revealed) {
            span.textContent = '••••••';
            span.setAttribute('data-revealed', '0');
            btn.textContent = 'Показать';
        } else {
            span.textContent = span.getAttribute('data-pass') || '';
            span.setAttribute('data-revealed', '1');
            btn.textContent = 'Скрыть';
        }
    };

    window.openEditTvClientFromButton = function (btn, autoSearchAddress) {
        const raw = btn.getAttribute('data-client');
        if (!raw) return;
        let client;
        try {
            client = JSON.parse(raw);
        } catch (e) {
            return;
        }

        document.getElementById('edit_client_id').value = client.id || '';
        document.getElementById('edit_first_name').value = client.first_name || '';
        document.getElementById('edit_phone').value = client.phone || '';
        document.getElementById('edit_provider_id').value = client.provider_id || '';
        document.getElementById('edit_subscription_date').value = client.subscription_date || '';
        document.getElementById('edit_months').value = client.months || 1;
        document.getElementById('edit_subscription_price').value = client.subscription_price || '0.00';
        document.getElementById('edit_engineer_visit_fee').value = client.engineer_visit_fee || '0.00';
        document.getElementById('edit_engineer_visit_note').value = client.engineer_visit_note || '';
        document.getElementById('edit_login').value = client.login || '';
        document.getElementById('edit_password').value = client.password || '';
        document.getElementById('edit_device_count').value = client.device_count || 1;
        document.getElementById('edit_viewing_program').value = client.viewing_program || '';

        const editModal = document.getElementById('editTvModal');
        editModal.classList.add('open');
        editModal.setAttribute('aria-hidden', 'false');

        if (!editPicker) {
            editPicker = new window.AddressMapPicker({
                geocodeUrl: geocodeEndpoint,
                addressInput: '#edit_address',
                latInput: '#edit_latitude',
                lngInput: '#edit_longitude',
                countrySelect: '#edit_address_country',
                searchBtn: '#edit_address_search_btn',
                clearBtn: '#edit_address_clear_btn',
                dropdown: '#edit_address_dropdown',
                statusEl: '#edit_address_status',
                mapEl: '#edit_address_map',
            });
        }

        editPicker.setLocation(client.latitude, client.longitude, client.address || '');

        if (autoSearchAddress && (!client.latitude || !client.longitude) && client.address && client.address.trim().length >= 3) {
            setTimeout(function () {
                editPicker.searchAddress(client.address.trim(), false);
            }, 250);
        }
    };
})();
</script>

<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
