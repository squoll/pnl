<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/config/db.php';

// Проверка авторизации
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

function ensureRootEditClientColumns(PDO $conn): array
{
    $desired = [
        'hosting'        => "ALTER TABLE clients ADD COLUMN hosting VARCHAR(255) DEFAULT NULL",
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

function parseRootClientCoord($raw, float $min, float $max): ?float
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

$clientCols = ensureRootEditClientColumns($conn);
$error_message = null;

// Получаем ID клиента
$client_id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($client_id <= 0) {
    header('Location: admin.php?page=clients');
    exit();
}

$client = null;
try {
    $stmt = $conn->prepare("SELECT * FROM clients WHERE id = ?");
    $stmt->execute([$client_id]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (PDOException $e) {
    $error_message = "Ошибка при получении клиента: " . $e->getMessage();
}

if (!$client && $error_message === null) {
    http_response_code(404);
    exit("Клиент не найден.");
}

// Обработка формы редактирования клиента
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $client) {
    $postedCsrf = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $postedCsrf)) {
        $error_message = "Ошибка безопасности (неверный CSRF-токен). Обновите страницу и повторите попытку.";
    } else {
        $first_name = trim((string) ($_POST['first_name'] ?? ''));
        $last_name = trim((string) ($_POST['last_name'] ?? ''));
        $company = trim((string) ($_POST['company'] ?? ''));
        $hosting = trim((string) ($_POST['hosting'] ?? ''));
        $company_number = trim((string) ($_POST['company_number'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        $latitude = parseRootClientCoord($_POST['latitude'] ?? null, -90.0, 90.0);
        $longitude = parseRootClientCoord($_POST['longitude'] ?? null, -180.0, 180.0);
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

                if ($clientCols['hosting']) {
                    $sets[] = 'hosting = ?';
                    $values[] = $hosting;
                }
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
                header("Location: admin.php?page=clients");
                exit();
            } catch (PDOException $e) {
                $error_message = "Ошибка при обновлении клиента: " . $e->getMessage();
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Редактировать клиента</title>
    <link rel="stylesheet" href="css/admin.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <style>
        .root-edit-wrap { max-width: 820px; margin: 24px auto; background: #fff; padding: 22px; border-radius: 10px; box-shadow: 0 2px 10px rgba(0,0,0,0.08); }
        .root-edit-wrap * { box-sizing: border-box; }
        .root-edit-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px; }
        .form-group { margin-bottom: 12px; position: relative; }
        .form-group--full { grid-column: 1 / -1; }
        .form-group label { display: block; margin-bottom: 5px; font-size: 13px; font-weight: 600; color: #374151; }
        .form-group input, .form-group select { width: 100%; padding: 9px 11px; border: 1px solid #d1d5db; border-radius: 6px; font-size: 14px; }
        .geo-input-row { display: flex; flex-wrap: wrap; gap: 8px; }
        .geo-input-wrap { flex: 1; min-width: 240px; position: relative; }
        .geo-country-select { width: 160px !important; flex-shrink: 0; }
        .geo-dropdown { display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; box-shadow: 0 10px 25px rgba(15, 23, 42, 0.14); z-index: 1200; max-height: 260px; overflow-y: auto; }
        .geo-suggestion-item { display: block; width: 100%; text-align: left; background: #fff; border: none; border-bottom: 1px solid #f1f5f9; padding: 9px 12px; cursor: pointer; }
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
        .geo-map-box { width: 100%; height: 280px; margin-top: 8px; border-radius: 8px; border: 1px solid #d1d5db; }
        .error-message { padding: 12px 16px; margin: 12px 0; border-radius: 8px; background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>
    <div class="root-edit-wrap">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:16px;">
            <h1 style="margin:0;font-size:22px;">Редактировать клиента</h1>
            <a href="admin.php?page=clients" class="admin-btn">← Назад</a>
        </div>

        <?php if ($error_message !== null): ?>
            <div class="error-message"><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($client): ?>
            <form method="post" action="edit_client.php?id=<?= (int) $client_id ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <div class="root-edit-grid">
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
                        <label for="hosting">Хостинг</label>
                        <input type="text" id="hosting" name="hosting" value="<?= htmlspecialchars((string) ($client['hosting'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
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
                        <label for="root_edit_address">Адрес</label>
                        <div class="geo-input-row">
                            <div class="geo-input-wrap">
                                <input type="text" id="root_edit_address" name="address" value="<?= htmlspecialchars((string) ($client['address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <div class="geo-dropdown" id="root_edit_dropdown"></div>
                            </div>
                            <select id="root_edit_country" class="geo-country-select">
                                <option value="lv" selected>Латвия (LV)</option>
                                <option value="eu">Европа</option>
                                <option value="ru">Россия (RU)</option>
                                <option value="">Все страны</option>
                            </select>
                            <button type="button" id="root_edit_search_btn" class="admin-btn">Найти на карте</button>
                            <button type="button" id="root_edit_clear_btn" class="admin-btn" style="background:#6b7280;">Сброс</button>
                        </div>
                        <input type="hidden" id="root_edit_latitude" name="latitude" value="<?= isset($client['latitude']) && $client['latitude'] !== null ? htmlspecialchars((string) $client['latitude'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        <input type="hidden" id="root_edit_longitude" name="longitude" value="<?= isset($client['longitude']) && $client['longitude'] !== null ? htmlspecialchars((string) $client['longitude'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        <div id="root_edit_status" class="geo-status geo-status--idle"></div>
                        <div id="root_edit_map" class="geo-map-box"></div>
                    </div>
                </div>
                <button type="submit" class="admin-btn" style="width:100%;padding:11px;margin-top:10px;">Сохранить изменения</button>
            </form>
        <?php endif; ?>
    </div>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
    <script src="js/address-map.js"></script>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        new window.AddressMapPicker({
            geocodeUrl: 'ajax/geocode.php',
            addressInput: '#root_edit_address',
            latInput: '#root_edit_latitude',
            lngInput: '#root_edit_longitude',
            countrySelect: '#root_edit_country',
            searchBtn: '#root_edit_search_btn',
            clearBtn: '#root_edit_clear_btn',
            dropdown: '#root_edit_dropdown',
            statusEl: '#root_edit_status',
            mapEl: '#root_edit_map',
        });
    });
    </script>
</body>
</html>
