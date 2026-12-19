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
 * Безопасная проверка и авто-миграция колонок таблицы clients.
 */
function ensureClientsColumns(PDO $conn): array
{
    $desired = [
        'company_number' => "ALTER TABLE clients ADD COLUMN company_number VARCHAR(50) DEFAULT NULL",
        'address'        => "ALTER TABLE clients ADD COLUMN address VARCHAR(255) DEFAULT NULL",
        'latitude'       => "ALTER TABLE clients ADD COLUMN latitude DECIMAL(10,7) DEFAULT NULL",
        'longitude'      => "ALTER TABLE clients ADD COLUMN longitude DECIMAL(10,7) DEFAULT NULL",
    ];
    $available = array_fill_keys(array_keys($desired), false);

    try {
        $colsStmt = $conn->query("SHOW COLUMNS FROM clients");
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
        // Игнорируем, если таблица ещё не создана
    }

    return $available;
}

function parseClientCoord($raw, float $min, float $max): ?float
{
    if ($raw === null || trim((string) $raw) === '' || !is_numeric($raw)) {
        return null;
    }
    $val = (float) $raw;
    if ($val < $min || $val > $max) {
        return null;
    }
    return round($val, 7);
}

$clientCols = ensureClientsColumns($conn);
$success_message = null;
$error_message = null;

// Обработка формы добавления клиента
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_client'])) {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $postedCsrf)) {
        $error_message = "Ошибка безопасности (неверный CSRF-токен). Обновите страницу и повторите попытку.";
    } else {
        $first_name = trim((string) ($_POST['first_name'] ?? ''));
        $last_name = trim((string) ($_POST['last_name'] ?? ''));
        $company = trim((string) ($_POST['company'] ?? ''));
        $company_number = trim((string) ($_POST['company_number'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $latitude = parseClientCoord($_POST['latitude'] ?? null, -90.0, 90.0);
        $longitude = parseClientCoord($_POST['longitude'] ?? null, -180.0, 180.0);
        if ($latitude === null || $longitude === null) {
            $latitude = null;
            $longitude = null;
        }

        if ($first_name === '' || $last_name === '') {
            $error_message = "Имя и фамилия обязательны для заполнения.";
        } else {
            try {
                $fields = ['first_name', 'last_name', 'company', 'phone', 'email'];
                $values = [$first_name, $last_name, $company, $phone, $email];

                if ($clientCols['company_number']) {
                    $fields[] = 'company_number';
                    $values[] = $company_number;
                }
                if ($clientCols['address']) {
                    $fields[] = 'address';
                    $values[] = $address;
                }
                if ($clientCols['latitude'] && $clientCols['longitude']) {
                    $fields[] = 'latitude';
                    $fields[] = 'longitude';
                    $values[] = $latitude;
                    $values[] = $longitude;
                }

                $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                $stmt = $conn->prepare("INSERT INTO clients (" . implode(', ', $fields) . ") VALUES ($placeholders)");
                $stmt->execute($values);
                $success_message = "Клиент успешно добавлен!";
            } catch (PDOException $e) {
                $error_message = "Ошибка при добавлении клиента: " . $e->getMessage();
            }
        }
    }
}

// Получаем список клиентов
$clients = [];
try {
    $stmt = $conn->query("SELECT * FROM clients ORDER BY id DESC");
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $error_message = "Ошибка при получении клиентов: " . $e->getMessage();
}

$mappedCount = 0;
$mapClientsPayload = [];
foreach ($clients as $c) {
    $hasCoords = isset($c['latitude'], $c['longitude']) && $c['latitude'] !== null && $c['longitude'] !== null;
    if ($hasCoords) {
        $mappedCount++;
    }
    $mapClientsPayload[] = [
        'id' => (int) $c['id'],
        'name' => trim(((string) ($c['first_name'] ?? '')) . ' ' . ((string) ($c['last_name'] ?? ''))),
        'company' => (string) ($c['company'] ?? ''),
        'phone' => (string) ($c['phone'] ?? ''),
        'address' => (string) ($c['address'] ?? ''),
        'latitude' => $hasCoords ? (float) $c['latitude'] : null,
        'longitude' => $hasCoords ? (float) $c['longitude'] : null,
        'editUrl' => ($is_direct_access ? '../admin.php?page=edit_client&id=' : 'admin.php?page=edit_client&id=') . (int) $c['id'],
    ];
}

$form_action = $is_direct_access ? '' : 'admin.php?page=clients';
?>
<?php if ($is_direct_access): ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Клиенты</title>
    <link rel="stylesheet" href="../css/admin.css">
</head>
<body class="cl-standalone-body">
<?php endif; ?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">

<style>
    .cl-standalone-body {
        margin: 0;
        padding: 24px;
        min-height: 100vh;
        background:
            radial-gradient(ellipse 80% 55% at 15% 10%, rgba(20, 75, 83, 0.36), transparent 60%),
            radial-gradient(ellipse 60% 45% at 88% 12%, rgba(201, 169, 110, 0.16), transparent 55%),
            linear-gradient(160deg, var(--bg-base, #060B11) 0%, var(--bg-deep, #0A141E) 100%);
        color: var(--text-primary, #F8FAFC);
    }
    .clients-container {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Arial, sans-serif;
        color: var(--text-primary, #F8FAFC);
    }
    .clients-container * { box-sizing: border-box; }
    .clients-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 22px;
    }
    .clients-header h1 {
        margin: 0;
        font-size: 26px;
        font-weight: 700;
        letter-spacing: -0.02em;
        color: var(--text-primary, #F8FAFC);
    }
    .cl-title-gold {
        background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
        -webkit-background-clip: text;
        background-clip: text;
        color: transparent;
    }
    .clients-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.18);
        border-radius: 16px;
        padding: 20px 22px;
        margin-bottom: 20px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .clients-card h2 {
        margin: 0 0 16px 0;
        font-size: 18px;
        font-weight: 600;
        color: var(--text-primary, #F8FAFC);
    }
    .cl-muted-text { font-size: 13px; color: var(--text-secondary, #94A3B8); }
    .cl-muted-text strong { color: var(--text-primary, #F8FAFC); }
    .clients-form-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
        gap: 14px;
    }
    .clients-form .form-group {
        margin-bottom: 12px;
        position: relative;
    }
    .clients-form .form-group--full { grid-column: 1 / -1; }
    .clients-form label {
        display: block;
        margin-bottom: 6px;
        font-size: 12.5px;
        font-weight: 600;
        color: var(--text-secondary, #94A3B8);
    }
    .clients-form input,
    .clients-form select {
        width: 100%;
        padding: 10px 12px;
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 11px;
        font-size: 14px;
        background: var(--bg-input, rgba(8, 16, 26, 0.80));
        color: var(--text-primary, #F8FAFC);
        color-scheme: dark;
        outline: none;
        transition: border-color 0.2s, box-shadow 0.2s;
    }
    .clients-form input::placeholder { color: var(--text-muted, #64748B); }
    .clients-form input:focus,
    .clients-form select:focus {
        border-color: #2DD4BF;
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
    }
    .clients-form select option { background: #0A141E; color: #F8FAFC; }
    .cl-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 9px 15px;
        border: 1px solid transparent;
        border-radius: 11px;
        font-size: 13.5px;
        font-weight: 600;
        cursor: pointer;
        text-decoration: none;
        transition: all 0.2s ease;
    }
    .cl-btn--primary {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        color: #042F2E;
        box-shadow: 0 4px 16px rgba(45, 212, 191, 0.24);
    }
    .cl-btn--primary:hover {
        filter: brightness(1.08);
        box-shadow: 0 6px 22px rgba(45, 212, 191, 0.36);
    }
    .cl-btn--ghost {
        background: rgba(255, 255, 255, 0.06);
        color: var(--text-primary, #F8FAFC);
        border-color: rgba(255, 255, 255, 0.12);
    }
    .cl-btn--ghost:hover {
        background: rgba(255, 255, 255, 0.12);
        border-color: rgba(45, 212, 191, 0.35);
    }
    .cl-btn--warning {
        background: rgba(212, 175, 106, 0.18);
        color: #E7C98A;
        border-color: rgba(212, 175, 106, 0.38);
    }
    .cl-btn--warning:hover { background: rgba(212, 175, 106, 0.28); }
    .cl-btn--sm { padding: 5px 10px; font-size: 12px; border-radius: 9px; }
    .geo-input-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: stretch; }
    .geo-input-wrap { flex: 1; min-width: 240px; position: relative; }
    .geo-country-select { width: 160px !important; flex-shrink: 0; }
    .geo-dropdown {
        display: none;
        position: absolute;
        top: calc(100% + 6px);
        left: 0;
        right: 0;
        background: rgba(10, 19, 29, 0.96);
        backdrop-filter: blur(18px);
        -webkit-backdrop-filter: blur(18px);
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 12px;
        box-shadow: 0 18px 40px rgba(0, 0, 0, 0.58);
        z-index: 1200;
        max-height: 280px;
        overflow-y: auto;
    }
    .geo-suggestion-item {
        display: block;
        width: 100%;
        text-align: left;
        background: transparent;
        border: none;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        padding: 10px 13px;
        cursor: pointer;
    }
    .geo-suggestion-item:last-child { border-bottom: none; }
    .geo-suggestion-item:hover, .geo-suggestion-item.active { background: rgba(45, 212, 191, 0.14); }
    .geo-suggestion-main { display: flex; align-items: center; gap: 8px; margin-bottom: 3px; }
    .geo-suggestion-badge {
        padding: 2px 7px;
        font-size: 11px;
        font-weight: 600;
        border-radius: 9999px;
        background: rgba(45, 212, 191, 0.18);
        color: #5EEAD4;
        border: 1px solid rgba(45, 212, 191, 0.30);
    }
    .geo-suggestion-short { font-size: 13px; font-weight: 600; color: var(--text-primary, #F8FAFC); }
    .geo-suggestion-full { font-size: 12px; color: var(--text-secondary, #94A3B8); }
    .geo-suggestion-empty { padding: 11px 13px; font-size: 13px; color: var(--text-secondary, #94A3B8); }
    .geo-status { margin-top: 8px; font-size: 12.5px; padding: 7px 12px; border-radius: 10px; border: 1px solid transparent; }
    .geo-status--idle { background: rgba(255, 255, 255, 0.05); color: #94A3B8; border-color: rgba(255, 255, 255, 0.08); }
    .geo-status--loading { background: rgba(45, 212, 191, 0.12); color: #5EEAD4; border-color: rgba(45, 212, 191, 0.28); }
    .geo-status--verified { background: rgba(52, 211, 153, 0.14); color: #6EE7B7; border-color: rgba(52, 211, 153, 0.32); font-weight: 600; }
    .geo-status--warn { background: rgba(234, 179, 8, 0.14); color: #FDE047; border-color: rgba(234, 179, 8, 0.32); }
    .geo-status--error { background: rgba(248, 113, 113, 0.14); color: #FCA5A5; border-color: rgba(248, 113, 113, 0.32); }
    .geo-map-box { width: 100%; height: 260px; margin-top: 10px; border-radius: 12px; border: 1px solid rgba(255, 255, 255, 0.12); background: #0A141E; overflow: hidden; z-index: 1; }
    .geo-overview-map { width: 100%; height: 340px; border-radius: 12px; border: 1px solid rgba(255, 255, 255, 0.12); background: #0A141E; overflow: hidden; z-index: 1; }
    .geo-map-dark .leaflet-tile-pane { filter: brightness(0.84) contrast(1.06) saturate(0.86); }
    .geo-map-dark .leaflet-control-zoom a {
        background: rgba(10, 19, 29, 0.90) !important;
        color: #F8FAFC !important;
        border-color: rgba(255, 255, 255, 0.14) !important;
    }
    .geo-map-dark .leaflet-control-zoom a:hover { background: rgba(20, 36, 52, 0.96) !important; color: #2DD4BF !important; }
    .geo-map-dark .leaflet-control-attribution { background: rgba(6, 11, 17, 0.78) !important; color: #94A3B8 !important; }
    .geo-map-dark .leaflet-control-attribution a { color: #2DD4BF !important; }
    .geo-map-dark .leaflet-popup-content-wrapper,
    .geo-map-dark .leaflet-popup-tip {
        background: rgba(10, 19, 29, 0.95) !important;
        color: #F8FAFC !important;
        border: 1px solid rgba(255, 255, 255, 0.14);
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.55);
    }
    .geo-map-dark .leaflet-popup-close-button { color: #94A3B8 !important; }
    .geo-map-dark .leaflet-popup-close-button:hover { color: #2DD4BF !important; }
    .geo-popup-title { font-weight: 700; font-size: 14px; margin-bottom: 4px; color: #F8FAFC; }
    .geo-popup-row { font-size: 12px; margin-bottom: 3px; color: #CBD5E1; }
    .geo-popup-row strong { color: #94A3B8; }
    .geo-popup-actions { margin-top: 8px; }
    .geo-popup-actions a { color: #2DD4BF; font-weight: 600; text-decoration: none; }
    .geo-popup-actions a:hover { text-decoration: underline; }
    .clients-table-wrap {
        overflow-x: auto;
        background: rgba(8, 16, 26, 0.45);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 12px;
    }
    .clients-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .clients-table th, .clients-table td {
        padding: 12px;
        text-align: left;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        vertical-align: top;
        color: var(--text-primary, #F8FAFC);
    }
    .clients-table th {
        background: rgba(8, 16, 26, 0.72);
        color: var(--text-secondary, #94A3B8);
        font-size: 11.5px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    .clients-table tr:last-child td { border-bottom: none; }
    .clients-table tbody tr:hover td { background: rgba(45, 212, 191, 0.05); }
    .success-message, .error-message {
        padding: 13px 16px;
        margin: 12px 0 18px;
        border-radius: 12px;
        font-weight: 500;
    }
    .success-message { background: rgba(52, 211, 153, 0.14); color: #6EE7B7; border: 1px solid rgba(52, 211, 153, 0.34); }
    .error-message { background: rgba(248, 113, 113, 0.14); color: #FCA5A5; border: 1px solid rgba(248, 113, 113, 0.34); }
    @media (max-width: 768px) {
        .geo-country-select { width: 100% !important; }
    }
</style>

<div class="clients-container">
    <div class="clients-header">
        <h1>База <span class="cl-title-gold">клиентов</span></h1>
    </div>

    <?php if ($success_message !== null): ?>
        <div class="success-message"><?= htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($error_message !== null): ?>
        <div class="error-message"><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="clients-card clients-form">
        <h2>Добавить нового клиента</h2>
        <form method="post" action="<?= htmlspecialchars($form_action, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <div class="clients-form-grid">
                <div class="form-group">
                    <label for="first_name">Имя *</label>
                    <input type="text" id="first_name" name="first_name" placeholder="Имя" required>
                </div>
                <div class="form-group">
                    <label for="last_name">Фамилия *</label>
                    <input type="text" id="last_name" name="last_name" placeholder="Фамилия" required>
                </div>
                <div class="form-group">
                    <label for="company">Компания</label>
                    <input type="text" id="company" name="company" placeholder="Компания">
                </div>
                <div class="form-group">
                    <label for="company_number">Номер компании</label>
                    <input type="text" id="company_number" name="company_number" placeholder="Регистрационный номер">
                </div>
                <div class="form-group">
                    <label for="phone">Телефон</label>
                    <input type="text" id="phone" name="phone" placeholder="Телефон">
                </div>
                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" placeholder="Email">
                </div>

                <div class="form-group form-group--full">
                    <label for="client_address">Адрес компании (выберите подсказку или укажите точку на карте)</label>
                    <div class="geo-input-row">
                        <div class="geo-input-wrap">
                            <input type="text" id="client_address" name="address" placeholder="Например: Brīvības iela 10, Rīga">
                            <div class="geo-dropdown" id="client_address_dropdown"></div>
                        </div>
                        <select id="client_address_country" class="geo-country-select" title="Регион поиска">
                            <option value="lv" selected>Латвия (LV)</option>
                            <option value="eu">Европа</option>
                            <option value="ru">Россия (RU)</option>
                            <option value="">Все страны</option>
                        </select>
                        <button type="button" id="client_address_search_btn" class="cl-btn cl-btn--primary">Найти на карте</button>
                        <button type="button" id="client_address_clear_btn" class="cl-btn cl-btn--ghost">Сброс</button>
                    </div>
                    <input type="hidden" id="client_latitude" name="latitude" value="">
                    <input type="hidden" id="client_longitude" name="longitude" value="">
                    <div id="client_address_status" class="geo-status geo-status--idle"></div>
                    <div id="client_address_map" class="geo-map-box"></div>
                </div>
            </div>

            <div class="form-group" style="margin-top: 10px; margin-bottom: 0;">
                <button type="submit" name="add_client" class="cl-btn cl-btn--primary" style="width:100%;padding:11px;">Добавить клиента</button>
            </div>
        </form>
    </div>

    <div class="clients-card">
        <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px;">
            <h2 style="margin:0;">Карта клиентов</h2>
            <span class="cl-muted-text">На карте с точными координатами: <strong><?= $mappedCount ?></strong> из <strong><?= count($clients) ?></strong></span>
        </div>
        <div id="clientsOverviewMap" class="geo-overview-map"></div>
    </div>

    <div class="clients-card">
        <h2>Список клиентов (<?= count($clients) ?>)</h2>
        <div class="clients-table-wrap">
            <table class="clients-table">
                <thead>
                    <tr>
                        <th>Имя</th>
                        <th>Фамилия</th>
                        <th>Компания</th>
                        <th>Номер компании</th>
                        <th>Телефон</th>
                        <th>Email</th>
                        <th>Адрес</th>
                        <th>Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($clients)): ?>
                        <?php foreach ($clients as $client): ?>
                            <?php
                                $hasCoords = isset($client['latitude'], $client['longitude']) && $client['latitude'] !== null && $client['longitude'] !== null;
                                $editHref = ($is_direct_access ? '../admin.php?page=edit_client&id=' : 'admin.php?page=edit_client&id=') . (int) $client['id'];
                                $invHref = ($is_direct_access ? '../admin.php?page=client_invoices&client_id=' : 'admin.php?page=client_invoices&client_id=') . (int) $client['id'];
                            ?>
                            <tr>
                                <td><?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($client['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($client['company'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($client['company_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($client['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td><?= htmlspecialchars((string) ($client['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td>
                                    <div><?= htmlspecialchars((string) ($client['address'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php if ($hasCoords): ?>
                                        <div style="margin-top:4px;">
                                            <button type="button" class="cl-btn cl-btn--ghost cl-btn--sm" onclick="focusGeneralClientOnMap(<?= (int) $client['id'] ?>)">📍 На карте</button>
                                        </div>
                                    <?php elseif (!empty($client['address'])): ?>
                                        <div style="margin-top:4px;">
                                            <a href="<?= htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') ?>" class="cl-btn cl-btn--warning cl-btn--sm">⚠ Указать на карте</a>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;">
                                    <a href="<?= htmlspecialchars($editHref, ENT_QUOTES, 'UTF-8') ?>" class="cl-btn cl-btn--primary cl-btn--sm">Редактировать</a>
                                    <a href="<?= htmlspecialchars($invHref, ENT_QUOTES, 'UTF-8') ?>" class="cl-btn cl-btn--ghost cl-btn--sm">Счета</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8">Нет клиентов для отображения.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="<?= htmlspecialchars($asset_prefix, ENT_QUOTES, 'UTF-8') ?>js/address-map.js"></script>
<script>
(function () {
    const geocodeEndpoint = <?= json_encode($asset_prefix . 'ajax/geocode.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    const overviewClients = <?= json_encode($mapClientsPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let overviewMap = null;

    document.addEventListener('DOMContentLoaded', function () {
        new window.AddressMapPicker({
            geocodeUrl: geocodeEndpoint,
            addressInput: '#client_address',
            latInput: '#client_latitude',
            lngInput: '#client_longitude',
            countrySelect: '#client_address_country',
            searchBtn: '#client_address_search_btn',
            clearBtn: '#client_address_clear_btn',
            dropdown: '#client_address_dropdown',
            statusEl: '#client_address_status',
            mapEl: '#client_address_map',
        });

        overviewMap = new window.ClientOverviewMap({
            mapEl: '#clientsOverviewMap',
            clients: overviewClients,
        });
    });

    window.focusGeneralClientOnMap = function (clientId) {
        if (overviewMap) {
            overviewMap.focusClient(clientId);
        }
    };
})();
</script>

<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
