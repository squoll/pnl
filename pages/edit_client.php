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

function ensureEditClientColumns(PDO $conn): array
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
        // Игнорируем ошибку
    }

    return $available;
}

function parseEditClientCoord($raw, float $min, float $max): ?float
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

$clientCols = ensureEditClientColumns($conn);
$success_message = null;
$error_message = null;

// Получаем ID клиента для редактирования
$client_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($client_id <= 0) {
    if (!headers_sent()) {
        header('Location: ' . ($is_direct_access ? '../admin.php?page=clients' : 'admin.php?page=clients'));
        exit();
    }
}

$client = null;
if ($client_id > 0) {
    try {
        $stmt = $conn->prepare("SELECT * FROM clients WHERE id = ?");
        $stmt->execute([$client_id]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (PDOException $e) {
        $error_message = "Ошибка при получении клиента: " . $e->getMessage();
    }
}

// Обработка формы редактирования
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_client']) && $client_id > 0) {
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
        $latitude = parseEditClientCoord($_POST['latitude'] ?? null, -90.0, 90.0);
        $longitude = parseEditClientCoord($_POST['longitude'] ?? null, -180.0, 180.0);
        if ($latitude === null || $longitude === null) {
            $latitude = null;
            $longitude = null;
        }

        if ($first_name === '' || $last_name === '') {
            $error_message = "Имя и фамилия обязательны для заполнения.";
        } else {
            try {
                $sets = ['first_name = ?', 'last_name = ?', 'company = ?', 'phone = ?', 'email = ?'];
                $values = [$first_name, $last_name, $company, $phone, $email];

                if ($clientCols['company_number']) {
                    $sets[] = 'company_number = ?';
                    $values[] = $company_number;
                }
                if ($clientCols['address']) {
                    $sets[] = 'address = ?';
                    $values[] = $address;
                }
                if ($clientCols['latitude'] && $clientCols['longitude']) {
                    $sets[] = 'latitude = ?';
                    $sets[] = 'longitude = ?';
                    $values[] = $latitude;
                    $values[] = $longitude;
                }

                $values[] = $client_id;
                $stmt = $conn->prepare("UPDATE clients SET " . implode(', ', $sets) . " WHERE id = ?");
                $stmt->execute($values);
                $success_message = "Клиент успешно обновлен!";

                // Перезагружаем обновлённые данные клиента
                $stmt = $conn->prepare("SELECT * FROM clients WHERE id = ?");
                $stmt->execute([$client_id]);
                $client = $stmt->fetch(PDO::FETCH_ASSOC) ?: $client;

                if (!headers_sent()) {
                    header('Location: ' . ($is_direct_access ? '../admin.php?page=clients' : 'admin.php?page=clients'));
                    exit();
                }
            } catch (PDOException $e) {
                $error_message = "Ошибка при обновлении клиента: " . $e->getMessage();
            }
        }
    }
}

$back_url = $is_direct_access ? '../admin.php?page=clients' : 'admin.php?page=clients';
$form_action = $is_direct_access
    ? ('edit_client.php?id=' . $client_id)
    : ('admin.php?page=edit_client&id=' . $client_id);
?>
<?php if ($is_direct_access): ?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Редактировать клиента</title>
    <link rel="stylesheet" href="../css/admin.css">
</head>
<body style="padding: 20px;">
<?php endif; ?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">

<style>
    .edit-client-page {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
        color: #1f2937;
    }
    .edit-client-page * { box-sizing: border-box; }
    .edit-client-header {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        margin-bottom: 18px;
    }
    .edit-client-header h1 { margin: 0; font-size: 24px; color: #111827; }
    .edit-client-card {
        background: #fff;
        border: 1px solid #e5e7eb;
        border-radius: 10px;
        padding: 20px;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.05);
    }
    .edit-client-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 14px;
    }
    .edit-client-card .form-group { margin-bottom: 12px; position: relative; }
    .edit-client-card .form-group--full { grid-column: 1 / -1; }
    .edit-client-card label { display: block; margin-bottom: 5px; font-size: 13px; font-weight: 600; color: #374151; }
    .edit-client-card input,
    .edit-client-card select {
        width: 100%;
        padding: 9px 11px;
        border: 1px solid #d1d5db;
        border-radius: 6px;
        font-size: 14px;
    }
    .ec-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 9px 15px;
        border: none;
        border-radius: 6px;
        font-size: 14px;
        font-weight: 500;
        cursor: pointer;
        text-decoration: none;
    }
    .ec-btn--primary { background: #0073aa; color: #fff; }
    .ec-btn--primary:hover { background: #005c8a; }
    .ec-btn--success { background: #059669; color: #fff; }
    .ec-btn--success:hover { background: #047857; }
    .ec-btn--ghost { background: #f3f4f6; color: #374151; border: 1px solid #d1d5db; }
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
    .geo-map-box { width: 100%; height: 290px; margin-top: 8px; border-radius: 8px; border: 1px solid #d1d5db; z-index: 1; }
    .success-message, .error-message { padding: 12px 16px; margin: 12px 0; border-radius: 8px; font-weight: 500; }
    .success-message { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
    .error-message { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
</style>

<div class="edit-client-page">
    <div class="edit-client-header">
        <h1>Редактировать клиента</h1>
        <a href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>" class="ec-btn ec-btn--ghost">← К списку клиентов</a>
    </div>

    <?php if ($success_message !== null): ?>
        <div class="success-message">
            <?= htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8') ?>
            <a href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>" style="margin-left:10px;color:#166534;text-decoration:underline;">Вернуться к списку</a>
        </div>
    <?php endif; ?>

    <?php if ($error_message !== null): ?>
        <div class="error-message"><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($client): ?>
        <div class="edit-client-card">
            <form method="post" action="<?= htmlspecialchars($form_action, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <div class="edit-client-grid">
                    <div class="form-group">
                        <label for="first_name">Имя *</label>
                        <input type="text" id="first_name" name="first_name" value="<?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="last_name">Фамилия *</label>
                        <input type="text" id="last_name" name="last_name" value="<?= htmlspecialchars((string) ($client['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>
                    <div class="form-group">
                        <label for="company">Компания</label>
                        <input type="text" id="company" name="company" value="<?= htmlspecialchars((string) ($client['company'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-group">
                        <label for="company_number">Номер компании</label>
                        <input type="text" id="company_number" name="company_number" value="<?= htmlspecialchars((string) ($client['company_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-group">
                        <label for="phone">Телефон</label>
                        <input type="text" id="phone" name="phone" value="<?= htmlspecialchars((string) ($client['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>
                    <div class="form-group">
                        <label for="email">Email</label>
                        <input type="email" id="email" name="email" value="<?= htmlspecialchars((string) ($client['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    </div>

                    <div class="form-group form-group--full">
                        <label for="edit_client_address">Адрес компании (выберите подсказку или перетащите маркер на карте)</label>
                        <div class="geo-input-row">
                            <div class="geo-input-wrap">
                                <input type="text" id="edit_client_address" name="address" value="<?= htmlspecialchars((string) ($client['address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Введите адрес">
                                <div class="geo-dropdown" id="edit_client_address_dropdown"></div>
                            </div>
                            <select id="edit_client_address_country" class="geo-country-select" title="Регион поиска">
                                <option value="lv" selected>Латвия (LV)</option>
                                <option value="eu">Европа</option>
                                <option value="ru">Россия (RU)</option>
                                <option value="">Все страны</option>
                            </select>
                            <button type="button" id="edit_client_address_search_btn" class="ec-btn ec-btn--primary">Найти на карте</button>
                            <button type="button" id="edit_client_address_clear_btn" class="ec-btn ec-btn--ghost">Сброс</button>
                        </div>
                        <input type="hidden" id="edit_client_latitude" name="latitude" value="<?= isset($client['latitude']) && $client['latitude'] !== null ? htmlspecialchars((string) $client['latitude'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        <input type="hidden" id="edit_client_longitude" name="longitude" value="<?= isset($client['longitude']) && $client['longitude'] !== null ? htmlspecialchars((string) $client['longitude'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        <div id="edit_client_address_status" class="geo-status geo-status--idle"></div>
                        <div id="edit_client_address_map" class="geo-map-box"></div>
                    </div>
                </div>

                <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:14px;">
                    <a href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>" class="ec-btn ec-btn--ghost">Отмена</a>
                    <button type="submit" name="update_client" class="ec-btn ec-btn--success">Обновить клиента</button>
                </div>
            </form>
        </div>

        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
        <script src="<?= htmlspecialchars($asset_prefix, ENT_QUOTES, 'UTF-8') ?>js/address-map.js"></script>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            new window.AddressMapPicker({
                geocodeUrl: <?= json_encode($asset_prefix . 'ajax/geocode.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
                addressInput: '#edit_client_address',
                latInput: '#edit_client_latitude',
                lngInput: '#edit_client_longitude',
                countrySelect: '#edit_client_address_country',
                searchBtn: '#edit_client_address_search_btn',
                clearBtn: '#edit_client_address_clear_btn',
                dropdown: '#edit_client_address_dropdown',
                statusEl: '#edit_client_address_status',
                mapEl: '#edit_client_address_map',
            });
        });
        </script>
    <?php else: ?>
        <div class="error-message">Клиент не найден.</div>
    <?php endif; ?>
</div>

<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
