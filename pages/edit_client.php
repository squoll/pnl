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
<body class="ec-standalone-body">
<?php endif; ?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">

<style>
    .ec-standalone-body {
        margin: 0;
        padding: 24px;
        min-height: 100vh;
        background:
            radial-gradient(ellipse 80% 55% at 15% 10%, rgba(20, 75, 83, 0.36), transparent 60%),
            radial-gradient(ellipse 60% 45% at 88% 12%, rgba(201, 169, 110, 0.16), transparent 55%),
            linear-gradient(160deg, var(--bg-base, #060B11) 0%, var(--bg-deep, #0A141E) 100%);
        color: var(--text-primary, #F8FAFC);
    }
    .edit-client-page {
        font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Arial, sans-serif;
        color: var(--text-primary, #F8FAFC);
    }
    .edit-client-page * { box-sizing: border-box; }
    .edit-client-header {
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        margin-bottom: 20px;
    }
    .edit-client-header h1 {
        margin: 0;
        font-size: 26px;
        font-weight: 700;
        letter-spacing: -0.02em;
        color: var(--text-primary, #F8FAFC);
    }
    .ec-title-gold {
        background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
        -webkit-background-clip: text;
        background-clip: text;
        color: transparent;
    }
    .edit-client-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.18);
        border-radius: 16px;
        padding: 22px 24px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .edit-client-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
        gap: 14px;
    }
    .edit-client-card .form-group { margin-bottom: 12px; position: relative; }
    .edit-client-card .form-group--full { grid-column: 1 / -1; }
    .edit-client-card label {
        display: block;
        margin-bottom: 6px;
        font-size: 12.5px;
        font-weight: 600;
        color: var(--text-secondary, #94A3B8);
    }
    .edit-client-card input,
    .edit-client-card select {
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
    .edit-client-card input::placeholder { color: var(--text-muted, #64748B); }
    .edit-client-card input:focus,
    .edit-client-card select:focus {
        border-color: #2DD4BF;
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
    }
    .edit-client-card select option { background: #0A141E; color: #F8FAFC; }
    .ec-btn {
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
    .ec-btn--primary,
    .ec-btn--success {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        color: #042F2E;
        box-shadow: 0 4px 16px rgba(45, 212, 191, 0.24);
    }
    .ec-btn--primary:hover,
    .ec-btn--success:hover {
        filter: brightness(1.08);
        box-shadow: 0 6px 22px rgba(45, 212, 191, 0.36);
    }
    .ec-btn--ghost {
        background: rgba(255, 255, 255, 0.06);
        color: var(--text-primary, #F8FAFC);
        border-color: rgba(255, 255, 255, 0.12);
    }
    .ec-btn--ghost:hover {
        background: rgba(255, 255, 255, 0.12);
        border-color: rgba(45, 212, 191, 0.35);
    }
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
    .geo-map-box { width: 100%; height: 290px; margin-top: 10px; border-radius: 12px; border: 1px solid rgba(255, 255, 255, 0.12); background: #0A141E; overflow: hidden; z-index: 1; }
    .geo-map-dark .leaflet-tile-pane { filter: brightness(0.84) contrast(1.06) saturate(0.86); }
    .geo-map-dark .leaflet-control-zoom a { background: rgba(10, 19, 29, 0.90) !important; color: #F8FAFC !important; border-color: rgba(255, 255, 255, 0.14) !important; }
    .geo-map-dark .leaflet-control-zoom a:hover { background: rgba(20, 36, 52, 0.96) !important; color: #2DD4BF !important; }
    .geo-map-dark .leaflet-control-attribution { background: rgba(6, 11, 17, 0.78) !important; color: #94A3B8 !important; }
    .geo-map-dark .leaflet-control-attribution a { color: #2DD4BF !important; }
    .geo-map-dark .leaflet-popup-content-wrapper,
    .geo-map-dark .leaflet-popup-tip { background: rgba(10, 19, 29, 0.95) !important; color: #F8FAFC !important; border: 1px solid rgba(255, 255, 255, 0.14); }
    .success-message, .error-message { padding: 13px 16px; margin: 12px 0 18px; border-radius: 12px; font-weight: 500; }
    .success-message { background: rgba(52, 211, 153, 0.14); color: #6EE7B7; border: 1px solid rgba(52, 211, 153, 0.34); }
    .success-message a { color: #2DD4BF; text-decoration: underline; margin-left: 10px; }
    .error-message { background: rgba(248, 113, 113, 0.14); color: #FCA5A5; border: 1px solid rgba(248, 113, 113, 0.34); }
    @media (max-width: 768px) {
        .geo-country-select { width: 100% !important; }
    }
</style>

<div class="edit-client-page">
    <div class="edit-client-header">
        <h1>Редактировать <span class="ec-title-gold">клиента</span></h1>
        <a href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>" class="ec-btn ec-btn--ghost">← К списку клиентов</a>
    </div>

    <?php if ($success_message !== null): ?>
        <div class="success-message">
            <?= htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8') ?>
            <a href="<?= htmlspecialchars($back_url, ENT_QUOTES, 'UTF-8') ?>">Вернуться к списку</a>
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
