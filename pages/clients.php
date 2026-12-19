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
<body style="padding: 20px;">
<?php endif; ?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">

<style>
    .clients-container {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        color: #1f2937;
    }
    .clients-container * { box-sizing: border-box; }
    .clients-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-bottom: 18px;
    }
    .clients-header h1 { margin: 0; font-size: 24px; color: #111827; }
    .clients-card {
        background: #fff;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 18px 20px;
        margin-bottom: 20px;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
    }
    .clients-card h2 { margin: 0 0 14px 0; font-size: 18px; color: #111827; }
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
        margin-bottom: 5px;
        font-size: 13px;
        font-weight: 600;
        color: #374151;
    }
    .clients-form input,
    .clients-form select {
        width: 100%;
        padding: 9px 11px;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        font-size: 14px;
        background: #fff;
    }
    .cl-btn {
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
    }
    .cl-btn--primary { background: #0073aa; color: #fff; }
    .cl-btn--primary:hover { background: #005c8a; }
    .cl-btn--ghost { background: #f3f4f6; color: #374151; border: 1px solid #d1d5db; }
    .cl-btn--ghost:hover { background: #e5e7eb; }
    .cl-btn--warning { background: #d97706; color: #fff; }
    .cl-btn--sm { padding: 5px 10px; font-size: 12px; }
    .geo-input-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: stretch; }
    .geo-input-wrap { flex: 1; min-width: 240px; position: relative; }
    .geo-country-select { width: 160px !important; flex-shrink: 0; }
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
    .geo-suggestion-item:hover, .geo-suggestion-item.active { background: #eff6ff; }
    .geo-suggestion-main { display: flex; align-items: center; gap: 8px; margin-bottom: 2px; }
    .geo-suggestion-badge { padding: 2px 6px; font-size: 11px; font-weight: 600; border-radius: 4px; background: #dbeafe; color: #1d4ed8; }
    .geo-suggestion-short { font-size: 13px; font-weight: 600; color: #111827; }
    .geo-suggestion-full { font-size: 12px; color: #6b7280; }
    .geo-suggestion-empty { padding: 10px 12px; font-size: 13px; color: #6b7280; }
    .geo-status { margin-top: 6px; font-size: 12px; padding: 6px 10px; border-radius: 6px; }
    .geo-status--idle { background: #f3f4f6; color: #4b5563; }
    .geo-status--loading { background: #eff6ff; color: #1d4ed8; }
    .geo-status--verified { background: #dcfce7; color: #166534; font-weight: 600; }
    .geo-status--warn { background: #fef3c7; color: #92400e; }
    .geo-status--error { background: #fee2e2; color: #991b1b; }
    .geo-map-box { width: 100%; height: 260px; margin-top: 8px; border-radius: 8px; border: 1px solid #d1d5db; z-index: 1; }
    .geo-overview-map { width: 100%; height: 340px; border-radius: 8px; border: 1px solid #d1d5db; z-index: 1; }
    .geo-popup-title { font-weight: 700; font-size: 14px; margin-bottom: 4px; }
    .geo-popup-row { font-size: 12px; margin-bottom: 2px; }
    .geo-popup-actions { margin-top: 6px; }
    .clients-table-wrap { overflow-x: auto; }
    .clients-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .clients-table th, .clients-table td { padding: 10px; text-align: left; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
    .clients-table th { background-color: #f8fafc; color: #334155; font-weight: 700; }
    .clients-table tr:hover td { background-color: #f9fafb; }
    .success-message, .error-message { padding: 12px 16px; margin: 12px 0; border-radius: 8px; font-weight: 500; }
    .success-message { background-color: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
    .error-message { background-color: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
</style>

<div class="clients-container">
    <div class="clients-header">
        <h1>Клиенты</h1>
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
            <span style="font-size:13px;color:#6b7280;">На карте с точными координатами: <strong><?= $mappedCount ?></strong> из <strong><?= count($clients) ?></strong></span>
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
