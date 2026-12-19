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
        body.root-edit-body {
            margin: 0;
            padding: 28px 16px;
            min-height: 100vh;
            background:
                radial-gradient(ellipse 80% 55% at 15% 10%, rgba(20, 75, 83, 0.36), transparent 60%),
                radial-gradient(ellipse 60% 45% at 88% 12%, rgba(201, 169, 110, 0.16), transparent 55%),
                linear-gradient(160deg, var(--bg-base, #060B11) 0%, var(--bg-deep, #0A141E) 100%);
            color: var(--text-primary, #F8FAFC);
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Arial, sans-serif;
        }
        .root-edit-wrap {
            max-width: 860px;
            margin: 0 auto;
            background: var(--bg-card, rgba(16, 29, 43, 0.78));
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
            border-top: 1px solid rgba(148, 185, 200, 0.20);
            padding: 24px 26px;
            border-radius: 18px;
            box-shadow: 0 18px 48px rgba(0, 0, 0, 0.48);
        }
        .root-edit-wrap * { box-sizing: border-box; }
        .root-edit-title-gold {
            background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }
        .root-edit-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 14px; }
        .form-group { margin-bottom: 12px; position: relative; }
        .form-group--full { grid-column: 1 / -1; }
        .form-group label { display: block; margin-bottom: 6px; font-size: 12.5px; font-weight: 600; color: var(--text-secondary, #94A3B8); }
        .form-group input, .form-group select {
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
        .form-group input:focus, .form-group select:focus {
            border-color: #2DD4BF;
            box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        }
        .form-group select option { background: #0A141E; color: #F8FAFC; }
        .re-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 9px 16px;
            border: 1px solid transparent;
            border-radius: 11px;
            font-size: 13.5px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.2s ease;
        }
        .re-btn--primary {
            background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
            color: #042F2E;
            box-shadow: 0 4px 16px rgba(45, 212, 191, 0.24);
        }
        .re-btn--primary:hover { filter: brightness(1.08); }
        .re-btn--ghost {
            background: rgba(255, 255, 255, 0.06);
            color: var(--text-primary, #F8FAFC);
            border-color: rgba(255, 255, 255, 0.12);
        }
        .re-btn--ghost:hover { background: rgba(255, 255, 255, 0.12); border-color: rgba(45, 212, 191, 0.35); }
        .geo-input-row { display: flex; flex-wrap: wrap; gap: 8px; }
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
            border: 1px solid rgba(255, 255, 255, 0.14);
            border-radius: 12px;
            box-shadow: 0 18px 40px rgba(0, 0, 0, 0.58);
            z-index: 1200;
            max-height: 260px;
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
        .geo-map-box { width: 100%; height: 280px; margin-top: 10px; border-radius: 12px; border: 1px solid rgba(255, 255, 255, 0.12); background: #0A141E; overflow: hidden; }
        .geo-map-dark .leaflet-tile-pane { filter: brightness(0.84) contrast(1.06) saturate(0.86); }
        .geo-map-dark .leaflet-control-zoom a { background: rgba(10, 19, 29, 0.90) !important; color: #F8FAFC !important; border-color: rgba(255, 255, 255, 0.14) !important; }
        .geo-map-dark .leaflet-control-zoom a:hover { background: rgba(20, 36, 52, 0.96) !important; color: #2DD4BF !important; }
        .geo-map-dark .leaflet-control-attribution { background: rgba(6, 11, 17, 0.78) !important; color: #94A3B8 !important; }
        .geo-map-dark .leaflet-control-attribution a { color: #2DD4BF !important; }
        .geo-map-dark .leaflet-popup-content-wrapper,
        .geo-map-dark .leaflet-popup-tip { background: rgba(10, 19, 29, 0.95) !important; color: #F8FAFC !important; border: 1px solid rgba(255, 255, 255, 0.14); }
        .error-message { padding: 13px 16px; margin: 12px 0 18px; border-radius: 12px; background: rgba(248, 113, 113, 0.14); color: #FCA5A5; border: 1px solid rgba(248, 113, 113, 0.34); }
        @media (max-width: 768px) {
            .geo-country-select { width: 100% !important; }
        }
    </style>
</head>
<body class="root-edit-body">
    <div class="root-edit-wrap">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px;">
            <h1 style="margin:0;font-size:24px;color:#F8FAFC;">Редактировать <span class="root-edit-title-gold">клиента</span></h1>
            <a href="admin.php?page=clients" class="re-btn re-btn--ghost">← Назад</a>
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
                            <button type="button" id="root_edit_search_btn" class="re-btn re-btn--primary">Найти на карте</button>
                            <button type="button" id="root_edit_clear_btn" class="re-btn re-btn--ghost">Сброс</button>
                        </div>
                        <input type="hidden" id="root_edit_latitude" name="latitude" value="<?= isset($client['latitude']) && $client['latitude'] !== null ? htmlspecialchars((string) $client['latitude'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        <input type="hidden" id="root_edit_longitude" name="longitude" value="<?= isset($client['longitude']) && $client['longitude'] !== null ? htmlspecialchars((string) $client['longitude'], ENT_QUOTES, 'UTF-8') : '' ?>">
                        <div id="root_edit_status" class="geo-status geo-status--idle"></div>
                        <div id="root_edit_map" class="geo-map-box"></div>
                    </div>
                </div>
                <button type="submit" class="re-btn re-btn--primary" style="width:100%;padding:12px;margin-top:10px;">Сохранить изменения</button>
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
