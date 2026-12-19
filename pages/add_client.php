<?php
include_once '../includes/auth.php';
require_once '../includes/i18n.php';
require_once '../api/geocode.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit();
}

$csrf_token = $security->generateCsrfToken();

function addClientTr(string $key, string $fallback): string
{
    $val = t($key);
    return ($val !== $key) ? $val : $fallback;
}

/**
 * Безопасная авто-миграция новых колонок tv_clients и tv_payments.
 */
function ensureAddClientSchema(PDO $conn): array
{
    $caps = [
        'notes'               => false,
        'latitude'            => false,
        'longitude'           => false,
        'engineer_visit_fee'  => false,
        'engineer_visit_note' => false,
        'payment_type'        => false,
    ];

    $clientCols = [
        'notes'               => "ALTER TABLE tv_clients ADD COLUMN notes TEXT",
        'latitude'            => "ALTER TABLE tv_clients ADD COLUMN latitude DECIMAL(10,8) DEFAULT NULL",
        'longitude'           => "ALTER TABLE tv_clients ADD COLUMN longitude DECIMAL(11,8) DEFAULT NULL",
        'engineer_visit_fee'  => "ALTER TABLE tv_clients ADD COLUMN engineer_visit_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        'engineer_visit_note' => "ALTER TABLE tv_clients ADD COLUMN engineer_visit_note VARCHAR(255) DEFAULT NULL",
    ];

    try {
        $existing = [];
        foreach ($conn->query("SHOW COLUMNS FROM tv_clients")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $existing[$col['Field']] = true;
        }
        foreach ($clientCols as $name => $sql) {
            if (isset($existing[$name])) {
                $caps[$name] = true;
                continue;
            }
            try {
                $conn->exec($sql);
                $caps[$name] = true;
            } catch (PDOException $e) {
                $caps[$name] = false;
            }
        }
    } catch (PDOException $e) {
        error_log('add_client schema check error: ' . $e->getMessage());
    }

    try {
        $conn->exec("CREATE TABLE IF NOT EXISTS tv_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_id INT NOT NULL,
            year INT NOT NULL,
            paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            provider_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            earned DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            payment_type ENUM('subscription','renewal','engineer_visit') NOT NULL DEFAULT 'subscription',
            created_at DATETIME NOT NULL,
            INDEX(client_id),
            INDEX(year)
        )");
        $pCols = [];
        foreach ($conn->query("SHOW COLUMNS FROM tv_payments")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $pCols[$col['Field']] = true;
        }
        if (isset($pCols['payment_type'])) {
            $caps['payment_type'] = true;
        } else {
            try {
                $conn->exec("ALTER TABLE tv_payments ADD COLUMN payment_type ENUM('subscription','renewal','engineer_visit') NOT NULL DEFAULT 'subscription'");
                $caps['payment_type'] = true;
            } catch (PDOException $e) {
                $caps['payment_type'] = false;
            }
        }
    } catch (PDOException $e) {
        error_log('add_client tv_payments schema check error: ' . $e->getMessage());
    }

    return $caps;
}

$schemaCaps = ensureAddClientSchema($conn);

// Получаем список провайдеров
$providers = [];
try {
    $providers = $conn->query("SELECT id, operator FROM tv_providers ORDER BY operator")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('add_client load providers error: ' . $e->getMessage());
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$security->verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        $error = t('invalid_csrf_token');
    } else {
        $first_name = trim((string) ($_POST['first_name'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $address = trim((string) ($_POST['address'] ?? ''));
        [$latitude, $longitude] = iptvSanitizeLatLngPair($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
        $provider_id = (int) ($_POST['provider_id'] ?? 0);
        $subscription_date = trim((string) ($_POST['subscription_date'] ?? date('Y-m-d')));
        $months = max(1, (int) ($_POST['months'] ?? 12));
        $login = trim((string) ($_POST['login'] ?? ''));
        $password = trim((string) ($_POST['password'] ?? ''));
        $device_count = max(1, (int) ($_POST['device_count'] ?? 1));
        $viewing_program = trim((string) ($_POST['viewing_program'] ?? ''));
        $paid = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['paid'] ?? '0')), 2));
        $provider_cost = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['provider_cost'] ?? '0')), 2));
        $earned = round($paid - $provider_cost, 2);
        $engineer_visit_fee = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['engineer_visit_fee'] ?? '0')), 2));
        $engineer_visit_note = trim((string) ($_POST['engineer_visit_note'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));

        if ($first_name === '' || $phone === '') {
            $error = t('name_phone_required');
        } else {
            // Серверный fallback-геокодер: если адрес введён, а пользователь не выбрал подсказку/точку на карте
            if ($address !== '' && ($latitude === null || $longitude === null)) {
                $lang = isset($_SESSION['lang']) && is_string($_SESSION['lang']) ? $_SESSION['lang'] : 'ru';
                $fallbackMatch = iptvGeocodeBestMatch($address, '', $lang);
                if ($fallbackMatch !== null) {
                    [$latitude, $longitude] = iptvSanitizeLatLngPair($fallbackMatch['lat'] ?? null, $fallbackMatch['lng'] ?? null);
                }
            }

            try {
                $fields = ['first_name', 'phone', 'address', 'provider_id', 'subscription_date', 'months', 'login', 'password', 'device_count', 'viewing_program', 'paid', 'provider_cost', 'earned'];
                $values = [$first_name, $phone, $address, $provider_id ?: null, $subscription_date, $months, $login, $password, $device_count, $viewing_program, $paid, $provider_cost, $earned];

                if ($schemaCaps['latitude'] && $schemaCaps['longitude']) {
                    $fields[] = 'latitude';
                    $fields[] = 'longitude';
                    $values[] = $latitude;
                    $values[] = $longitude;
                }
                if ($schemaCaps['notes']) {
                    $fields[] = 'notes';
                    $values[] = $notes;
                }
                if ($schemaCaps['engineer_visit_fee']) {
                    $fields[] = 'engineer_visit_fee';
                    $values[] = $engineer_visit_fee;
                }
                if ($schemaCaps['engineer_visit_note']) {
                    $fields[] = 'engineer_visit_note';
                    $values[] = $engineer_visit_note !== '' ? $engineer_visit_note : null;
                }

                $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                $stmt = $conn->prepare("INSERT INTO tv_clients (" . implode(', ', $fields) . ") VALUES ($placeholders)");
                $stmt->execute($values);
                $clientId = (int) $conn->lastInsertId();

                $subYear = (int) date('Y', strtotime($subscription_date) ?: time());
                $subCreatedAt = $subscription_date . ' 00:00:00';

                // Запись оплаты подписки в tv_payments
                try {
                    if ($paid > 0 || $provider_cost > 0 || $earned != 0) {
                        if ($schemaCaps['payment_type']) {
                            $stmtPay = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, payment_type, created_at) VALUES (?, ?, ?, ?, ?, 'subscription', ?)");
                            $stmtPay->execute([$clientId, $subYear, $paid, $provider_cost, $earned, $subCreatedAt]);
                        } else {
                            $stmtPay = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, created_at) VALUES (?, ?, ?, ?, ?, ?)");
                            $stmtPay->execute([$clientId, $subYear, $paid, $provider_cost, $earned, $subCreatedAt]);
                        }
                    }

                    // Отдельная запись для платного выезда инженера / исправления
                    if ($engineer_visit_fee > 0) {
                        if ($schemaCaps['payment_type']) {
                            $stmtEng = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, payment_type, created_at) VALUES (?, ?, ?, 0.00, ?, 'engineer_visit', ?)");
                            $stmtEng->execute([$clientId, $subYear, $engineer_visit_fee, $engineer_visit_fee, date('Y-m-d H:i:s')]);
                        } else {
                            $stmtEng = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, created_at) VALUES (?, ?, ?, 0.00, ?, ?)");
                            $stmtEng->execute([$clientId, $subYear, $engineer_visit_fee, $engineer_visit_fee, date('Y-m-d H:i:s')]);
                        }
                    }
                } catch (PDOException $ePay) {
                    error_log('add_client payment insert error: ' . $ePay->getMessage());
                }

                // Лог событий
                try {
                    $conn->exec("CREATE TABLE IF NOT EXISTS tv_events (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(32) NOT NULL, client_id INT, provider_id INT, amount DECIMAL(10,2), months INT, metadata TEXT, user VARCHAR(64), created_at DATETIME NOT NULL, INDEX(client_id), INDEX(type), INDEX(created_at))");
                    $stmtEv = $conn->prepare("INSERT INTO tv_events (type, client_id, provider_id, amount, months, metadata, user, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $user = isset($_SESSION['username']) ? (string) $_SESSION['username'] : null;
                    $nowStr = date('Y-m-d H:i:s');
                    $stmtEv->execute(['client_created', $clientId, $provider_id ?: null, null, $months, json_encode(['phone' => $phone, 'address' => $address], JSON_UNESCAPED_UNICODE), $user, $nowStr]);
                    if ($paid > 0 || $provider_cost > 0 || $earned != 0) {
                        $stmtEv->execute(['payment_recorded', $clientId, $provider_id ?: null, $earned, null, json_encode(['paid' => $paid, 'provider_cost' => $provider_cost, 'payment_type' => 'subscription'], JSON_UNESCAPED_UNICODE), $user, $nowStr]);
                    }
                    if ($engineer_visit_fee > 0) {
                        $stmtEv->execute(['engineer_visit', $clientId, $provider_id ?: null, $engineer_visit_fee, null, json_encode(['engineer_visit_fee' => $engineer_visit_fee, 'note' => $engineer_visit_note], JSON_UNESCAPED_UNICODE), $user, $nowStr]);
                    }
                } catch (PDOException $eEv) {
                    error_log('add_client event log error: ' . $eEv->getMessage());
                }

                $success = t('client_added_success');

                if (isset($_POST['clear_after_success'])) {
                    $_POST = [];
                }
            } catch (PDOException $e) {
                error_log('add_client DB error: ' . $e->getMessage());
                $error = t('error_add_client');
            }
        }
    }
}
?>
<?php include '../includes/header.php'; ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
<style>
    .add-client-page {
        color: var(--text-primary, #F8FAFC);
    }
    .add-hero-box {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.20);
        border-radius: 16px;
        padding: 20px 24px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .add-hero-box h1 {
        color: var(--text-primary, #F8FAFC);
        font-weight: 700;
        margin-bottom: 4px;
    }
    .add-title-gold {
        background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
        -webkit-background-clip: text;
        background-clip: text;
        color: transparent;
    }
    .add-hero-box p {
        color: var(--text-secondary, #94A3B8);
    }
    .form-container {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.18);
        border-radius: 16px;
        padding: 24px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        color: var(--text-primary, #F8FAFC);
    }
    .form-section {
        background: rgba(10, 19, 29, 0.56);
        border: 1px solid rgba(255, 255, 255, 0.08);
        border-left: 3px solid #2DD4BF;
        padding: 20px;
        border-radius: 14px;
        margin-bottom: 20px;
    }
    .form-section--gold {
        background: linear-gradient(135deg, rgba(212, 175, 106, 0.12) 0%, rgba(16, 29, 43, 0.70) 100%);
        border: 1px solid rgba(212, 175, 106, 0.32);
        border-left: 3px solid #D4AF6A;
    }
    .form-section h4 {
        color: #5EEAD4;
        font-size: 16px;
        font-weight: 700;
        margin-bottom: 16px;
        padding-bottom: 10px;
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    }
    .form-section--gold h4 {
        color: #E7C98A;
        border-bottom-color: rgba(212, 175, 106, 0.22);
    }
    .add-client-page .form-label {
        color: var(--text-secondary, #94A3B8);
        font-size: 13px;
        font-weight: 600;
    }
    .add-client-page .form-control,
    .add-client-page .form-select {
        background-color: var(--bg-input, rgba(8, 16, 26, 0.80));
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 11px;
        color: var(--text-primary, #F8FAFC);
        color-scheme: dark;
    }
    .add-client-page .form-control:focus,
    .add-client-page .form-select:focus {
        background-color: rgba(8, 16, 26, 0.92);
        border-color: #2DD4BF;
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        color: #F8FAFC;
    }
    .add-client-page .form-select option {
        background: #0A141E;
        color: #F8FAFC;
    }
    .required::after {
        content: " *";
        color: #F87171;
    }
    .auto-calc {
        background-color: rgba(45, 212, 191, 0.14) !important;
        border: 1px solid rgba(45, 212, 191, 0.40) !important;
        color: #5EEAD4 !important;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .summary-box {
        background: var(--bg-card, rgba(16, 29, 43, 0.78));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        color: var(--text-primary, #F8FAFC);
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-top: 1px solid rgba(148, 185, 200, 0.22);
        border-radius: 16px;
        padding: 20px;
        margin-bottom: 20px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .summary-box h4 {
        color: var(--text-primary, #F8FAFC);
        font-size: 17px;
        font-weight: 700;
    }
    .summary-value {
        font-size: 21px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .summary-engineer-row {
        background: linear-gradient(135deg, rgba(212, 175, 106, 0.16) 0%, rgba(16, 29, 43, 0.55) 100%);
        border: 1px solid rgba(212, 175, 106, 0.34);
        border-radius: 12px;
        padding: 10px 12px;
        color: #E7C98A;
    }
    .side-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-radius: 16px;
        overflow: hidden;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.34);
        margin-bottom: 18px;
    }
    .side-glass-card .card-header {
        background: rgba(8, 16, 26, 0.65);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        color: var(--text-primary, #F8FAFC);
        padding: 13px 16px;
    }
    .side-glass-card .card-body {
        color: var(--text-secondary, #94A3B8);
        padding: 16px;
    }
    /* Геокодер и тёмная карта Leaflet */
    .geo-input-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: stretch; }
    .geo-input-wrap { flex: 1; min-width: 220px; position: relative; }
    .geo-country-select { width: 155px !important; flex-shrink: 0; }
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
        box-shadow: 0 18px 40px rgba(0, 0, 0, 0.60);
        z-index: 1200;
        max-height: 270px;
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
    .geo-suggestion-main { display: flex; align-items: center; gap: 8px; margin-bottom: 2px; }
    .geo-suggestion-badge {
        padding: 2px 7px;
        font-size: 11px;
        font-weight: 600;
        border-radius: 9999px;
        background: rgba(45, 212, 191, 0.18);
        color: #5EEAD4;
        border: 1px solid rgba(45, 212, 191, 0.30);
    }
    .geo-suggestion-short { font-size: 13px; font-weight: 600; color: #F8FAFC; }
    .geo-suggestion-full { font-size: 12px; color: #94A3B8; }
    .geo-suggestion-empty { padding: 10px 13px; font-size: 13px; color: #94A3B8; }
    .geo-status { margin-top: 8px; font-size: 12.5px; padding: 7px 12px; border-radius: 10px; border: 1px solid transparent; }
    .geo-status--idle { background: rgba(255, 255, 255, 0.05); color: #94A3B8; border-color: rgba(255, 255, 255, 0.08); }
    .geo-status--loading { background: rgba(45, 212, 191, 0.12); color: #5EEAD4; border-color: rgba(45, 212, 191, 0.28); }
    .geo-status--verified { background: rgba(52, 211, 153, 0.14); color: #6EE7B7; border-color: rgba(52, 211, 153, 0.32); font-weight: 600; }
    .geo-status--warn { background: rgba(234, 179, 8, 0.14); color: #FDE047; border-color: rgba(234, 179, 8, 0.32); }
    .geo-status--error { background: rgba(248, 113, 113, 0.14); color: #FCA5A5; border-color: rgba(248, 113, 113, 0.32); }
    .geo-map-box {
        width: 100%;
        height: 270px;
        margin-top: 10px;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.12);
        background: #0A141E;
        overflow: hidden;
        z-index: 1;
    }
    .geo-map-dark .leaflet-tile-pane { filter: brightness(0.84) contrast(1.06) saturate(0.86); }
    .geo-map-dark .leaflet-control-zoom a { background: rgba(10, 19, 29, 0.90) !important; color: #F8FAFC !important; border-color: rgba(255, 255, 255, 0.14) !important; }
    .geo-map-dark .leaflet-control-zoom a:hover { background: rgba(20, 36, 52, 0.96) !important; color: #2DD4BF !important; }
    .geo-map-dark .leaflet-control-attribution { background: rgba(6, 11, 17, 0.78) !important; color: #94A3B8 !important; }
    .geo-map-dark .leaflet-control-attribution a { color: #2DD4BF !important; }
    .btn-teal {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        color: #042F2E;
        border: none;
        border-radius: 11px;
        font-weight: 600;
        box-shadow: 0 4px 16px rgba(45, 212, 191, 0.24);
    }
    .btn-teal:hover { filter: brightness(1.08); color: #042F2E; }
    .btn-glass {
        background: rgba(255, 255, 255, 0.06);
        color: #F8FAFC;
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 11px;
    }
    .btn-glass:hover { background: rgba(255, 255, 255, 0.12); border-color: rgba(45, 212, 191, 0.40); color: #F8FAFC; }
    @media (max-width: 768px) {
        .form-container { padding: 16px; }
        .form-section { padding: 15px; }
        .geo-country-select { width: 100% !important; }
    }
</style>

<div class="p-4 add-client-page">
    <div class="add-hero-box mb-4">
        <h1 class="fs-3"><?= htmlspecialchars(t('add_new_client_title'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="mb-0"><?= htmlspecialchars(t('add_new_client_subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
    </div>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="form-container">
                <?php if ($success !== ''): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert" style="background:rgba(52,211,153,0.14);border:1px solid rgba(52,211,153,0.34);color:#6EE7B7;border-radius:12px;">
                        <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <?php if ($error !== ''): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert" style="background:rgba(248,113,113,0.14);border:1px solid rgba(248,113,113,0.34);color:#FCA5A5;border-radius:12px;">
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>

                <form method="POST" id="clientForm">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">

                    <!-- Основная информация и адрес с картой -->
                    <div class="form-section">
                        <h4><i class="uil uil-user-circle"></i> <?= htmlspecialchars(t('section_main_info'), ENT_QUOTES, 'UTF-8') ?></h4>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="first_name" class="form-label required"><?= htmlspecialchars(t('client_name'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="text" id="first_name" name="first_name" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label for="phone" class="form-label required"><?= htmlspecialchars(t('phone'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="text" id="phone" name="phone" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>
                            <div class="col-12">
                                <label for="address" class="form-label">
                                    <?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?>
                                    <span style="font-weight:400;color:#64748B;">— <?= htmlspecialchars(addClientTr('map_pick_address_hint', 'выберите подсказку или кликните точку на карте'), ENT_QUOTES, 'UTF-8') ?></span>
                                </label>
                                <div class="geo-input-row">
                                    <div class="geo-input-wrap">
                                        <input type="text" id="address" name="address" class="form-control"
                                               value="<?= htmlspecialchars((string) ($_POST['address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="off" placeholder="Например: Brīvības iela 30, Rīga">
                                        <div id="address-suggestions" class="geo-dropdown"></div>
                                    </div>
                                    <select id="address-country" class="form-select geo-country-select" title="Регион поиска">
                                        <option value="lv" selected>Латвия (LV)</option>
                                        <option value="eu">Европа</option>
                                        <option value="ru">Россия (RU)</option>
                                        <option value="">Все страны</option>
                                    </select>
                                    <button type="button" id="address-search-btn" class="btn btn-teal">Найти</button>
                                    <button type="button" id="address-clear-btn" class="btn btn-glass">Сброс</button>
                                </div>
                                <input type="hidden" id="latitude" name="latitude" value="<?= htmlspecialchars((string) ($_POST['latitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" id="longitude" name="longitude" value="<?= htmlspecialchars((string) ($_POST['longitude'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                <div id="address-status" class="geo-status geo-status--idle"></div>
                                <div id="address-map" class="geo-map-box"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Информация о подписке -->
                    <div class="form-section">
                        <h4><i class="uil uil-calendar-alt"></i> <?= htmlspecialchars(t('section_subscription_info'), ENT_QUOTES, 'UTF-8') ?></h4>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="provider_id" class="form-label"><?= htmlspecialchars(t('provider'), ENT_QUOTES, 'UTF-8') ?></label>
                                <select id="provider_id" name="provider_id" class="form-select">
                                    <option value=""><?= htmlspecialchars(t('select_provider'), ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php foreach ($providers as $provider): ?>
                                        <option value="<?= (int) $provider['id'] ?>"
                                            <?= (int) ($_POST['provider_id'] ?? 0) === (int) $provider['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars((string) $provider['operator'], ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label for="subscription_date" class="form-label"><?= htmlspecialchars(t('subscription_start_date'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="date" id="subscription_date" name="subscription_date" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['subscription_date'] ?? date('Y-m-d')), ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label for="months" class="form-label"><?= htmlspecialchars(t('months_count'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" id="months" name="months" class="form-control" min="1"
                                       value="<?= htmlspecialchars((string) ($_POST['months'] ?? 12), ENT_QUOTES, 'UTF-8') ?>" required>
                            </div>
                        </div>
                    </div>

                    <!-- Данные для входа -->
                    <div class="form-section">
                        <h4><i class="uil uil-key-skeleton"></i> <?= htmlspecialchars(t('section_login_info'), ENT_QUOTES, 'UTF-8') ?></h4>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label for="login" class="form-label"><?= htmlspecialchars(t('login_label'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="text" id="login" name="login" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['login'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-6">
                                <label for="password" class="form-label"><?= htmlspecialchars(t('password_label'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="text" id="password" name="password" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['password'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>
                    </div>

                    <!-- Техническая информация -->
                    <div class="form-section">
                        <h4><i class="uil uil-desktop"></i> <?= htmlspecialchars(t('section_technical_info'), ENT_QUOTES, 'UTF-8') ?></h4>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="device_count" class="form-label"><?= htmlspecialchars(t('device_count'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" id="device_count" name="device_count" class="form-control" min="1"
                                       value="<?= htmlspecialchars((string) ($_POST['device_count'] ?? 1), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-8">
                                <label for="viewing_program" class="form-label"><?= htmlspecialchars(t('viewing_program_label'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="text" id="viewing_program" name="viewing_program" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['viewing_program'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-12">
                                <label for="notes" class="form-label"><?= htmlspecialchars(t('notes'), ENT_QUOTES, 'UTF-8') ?></label>
                                <textarea id="notes" name="notes" class="form-control" rows="3" placeholder="<?= htmlspecialchars(t('notes_placeholder'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($_POST['notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                            </div>
                        </div>
                    </div>

                    <!-- Финансовая информация (Подписка) -->
                    <div class="form-section">
                        <h4><i class="uil uil-euro"></i> <?= htmlspecialchars(t('section_financial_info'), ENT_QUOTES, 'UTF-8') ?></h4>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="paid" class="form-label"><?= htmlspecialchars(t('paid_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" step="0.01" id="paid" name="paid" class="form-control" min="0"
                                       value="<?= htmlspecialchars((string) ($_POST['paid'] ?? '0'), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="provider_cost" class="form-label"><?= htmlspecialchars(t('provider_cost_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" step="0.01" id="provider_cost" name="provider_cost" class="form-control" min="0"
                                       value="<?= htmlspecialchars((string) ($_POST['provider_cost'] ?? '0'), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                            <div class="col-md-4">
                                <label for="earned" class="form-label"><?= htmlspecialchars(t('my_earned_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" step="0.01" id="earned" name="earned" class="form-control auto-calc"
                                       value="<?= htmlspecialchars((string) ($_POST['earned'] ?? '0'), ENT_QUOTES, 'UTF-8') ?>" readonly>
                            </div>
                        </div>
                    </div>

                    <!-- Платный выезд инженера / исправление (отдельный учёт) -->
                    <div class="form-section form-section--gold">
                        <h4><i class="uil uil-wrench"></i> <?= htmlspecialchars(addClientTr('engineer_visit_fee', 'Платный выезд инженера / исправление (€)'), ENT_QUOTES, 'UTF-8') ?></h4>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label for="engineer_visit_fee" class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(addClientTr('engineer_visit_fee_short', 'Выезд инженера (€)'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" step="0.01" min="0" id="engineer_visit_fee" name="engineer_visit_fee" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['engineer_visit_fee'] ?? '0'), ENT_QUOTES, 'UTF-8') ?>" placeholder="0.00">
                            </div>
                            <div class="col-md-8">
                                <label for="engineer_visit_note" class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(addClientTr('engineer_visit_note', 'Комментарий к выезду / исправлению'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="text" id="engineer_visit_note" name="engineer_visit_note" class="form-control"
                                       value="<?= htmlspecialchars((string) ($_POST['engineer_visit_note'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                       placeholder="<?= htmlspecialchars(addClientTr('engineer_visit_note_placeholder', 'Например: настройка приставки, замена кабеля, ремонт Wi-Fi'), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>
                        <div class="mt-3">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="clear_after_success" id="clear_after_success" checked style="accent-color:#2DD4BF;">
                                <label class="form-check-label" for="clear_after_success" style="color:#CBD5E1;">
                                    <?= htmlspecialchars(t('clear_form_after_success'), ENT_QUOTES, 'UTF-8') ?>
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="d-grid gap-2 d-md-flex justify-content-md-end mt-4">
                        <a href="tv_clients.php" class="btn btn-glass me-md-2"><?= htmlspecialchars(t('cancel'), ENT_QUOTES, 'UTF-8') ?></a>
                        <button type="submit" class="btn btn-teal px-4">
                            <i class="uil uil-user-plus"></i> <?= htmlspecialchars(t('add_client_btn'), ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-lg-4">
            <!-- Финансовая сводка -->
            <div class="summary-box">
                <h4 class="mb-3"><i class="uil uil-chart-pie" style="color:#2DD4BF;"></i> <?= htmlspecialchars(t('financial_summary'), ENT_QUOTES, 'UTF-8') ?></h4>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span style="color:#94A3B8;"><?= htmlspecialchars(t('client_pays'), ENT_QUOTES, 'UTF-8') ?>:</span>
                    <span class="summary-value" id="summary-paid">€0.00</span>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span style="color:#94A3B8;"><?= htmlspecialchars(t('provider_cost_label'), ENT_QUOTES, 'UTF-8') ?>:</span>
                    <span class="summary-value" id="summary-cost">€0.00</span>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <span style="color:#94A3B8;"><?= htmlspecialchars(t('your_earned'), ENT_QUOTES, 'UTF-8') ?>:</span>
                    <span class="summary-value" id="summary-earned" style="color:#2DD4BF;">€0.00</span>
                </div>
                <div class="d-flex justify-content-between align-items-center mb-3 pt-2" style="border-top:1px solid rgba(255,255,255,0.08);">
                    <span style="color:#94A3B8;"><?= htmlspecialchars(t('margin'), ENT_QUOTES, 'UTF-8') ?>:</span>
                    <span class="summary-value" id="summary-margin">0%</span>
                </div>
                <div class="summary-engineer-row d-flex justify-content-between align-items-center mb-2">
                    <span style="font-weight:600;"><?= htmlspecialchars(addClientTr('engineer_visit_fee_short', 'Выезд инженера'), ENT_QUOTES, 'UTF-8') ?>:</span>
                    <span class="summary-value" id="summary-engineer" style="color:#E7C98A;">€0.00</span>
                </div>
                <div class="d-flex justify-content-between align-items-center pt-2" style="border-top:1px solid rgba(255,255,255,0.08);">
                    <span style="color:#CBD5E1;font-weight:600;">Итого заработок:</span>
                    <span class="summary-value" id="summary-grand-total" style="color:#34D399;">€0.00</span>
                </div>
            </div>

            <!-- Подсказки -->
            <div class="side-glass-card">
                <div class="card-header">
                    <h5 class="mb-0" style="font-size:15px;"><i class="uil uil-lightbulb" style="color:#E7C98A;"></i> <?= htmlspecialchars(t('hints_title'), ENT_QUOTES, 'UTF-8') ?></h5>
                </div>
                <div class="card-body">
                    <ul class="mb-0 ps-3" style="font-size:13px;line-height:1.6;">
                        <li><?= htmlspecialchars(t('hint_required_fields'), ENT_QUOTES, 'UTF-8') ?></li>
                        <li><?= htmlspecialchars(t('hint_auto_earnings'), ENT_QUOTES, 'UTF-8') ?></li>
                        <li><?= htmlspecialchars(t('hint_default_date'), ENT_QUOTES, 'UTF-8') ?></li>
                        <li><?= htmlspecialchars(t('hint_default_months'), ENT_QUOTES, 'UTF-8') ?></li>
                    </ul>
                </div>
            </div>

            <!-- Быстрый переход -->
            <div class="side-glass-card">
                <div class="card-header">
                    <h5 class="mb-0" style="font-size:15px;"><i class="uil uil-fast-mail" style="color:#2DD4BF;"></i> <?= htmlspecialchars(t('quick_actions'), ENT_QUOTES, 'UTF-8') ?></h5>
                </div>
                <div class="card-body">
                    <div class="d-grid gap-2">
                        <a href="tv_clients.php" class="btn btn-glass"><i class="uil uil-users-alt"></i> <?= htmlspecialchars(t('all_clients'), ENT_QUOTES, 'UTF-8') ?></a>
                        <a href="tv_providers.php" class="btn btn-glass"><i class="uil uil-tv-retro"></i> <?= htmlspecialchars(t('providers'), ENT_QUOTES, 'UTF-8') ?></a>
                        <a href="map.php" class="btn btn-glass"><i class="uil uil-map-marker"></i> <?= htmlspecialchars(t('map'), ENT_QUOTES, 'UTF-8') ?></a>
                        <a href="../index.php" class="btn btn-glass"><i class="uil uil-estate"></i> <?= htmlspecialchars(t('go_home'), ENT_QUOTES, 'UTF-8') ?></a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="../js/address-map.js"></script>
<script>
    const csrfToken = <?= json_encode($csrf_token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function calculateEarnings() {
        const paid = parseFloat(document.getElementById('paid').value) || 0;
        const cost = parseFloat(document.getElementById('provider_cost').value) || 0;
        const engineerFee = Math.max(0, parseFloat(document.getElementById('engineer_visit_fee').value) || 0);
        const earned = paid - cost;

        document.getElementById('earned').value = earned.toFixed(2);
        document.getElementById('summary-paid').textContent = '€' + paid.toFixed(2);
        document.getElementById('summary-cost').textContent = '€' + cost.toFixed(2);
        document.getElementById('summary-earned').textContent = '€' + earned.toFixed(2);
        document.getElementById('summary-engineer').textContent = '€' + engineerFee.toFixed(2);
        document.getElementById('summary-grand-total').textContent = '€' + (earned + engineerFee).toFixed(2);

        const margin = paid > 0 ? ((earned / paid) * 100).toFixed(1) : 0;
        const marginEl = document.getElementById('summary-margin');
        marginEl.textContent = margin + '%';
        if (margin > 30) {
            marginEl.style.color = '#34D399';
        } else if (margin > 10) {
            marginEl.style.color = '#E7C98A';
        } else if (margin > 0) {
            marginEl.style.color = '#2DD4BF';
        } else {
            marginEl.style.color = '#F87171';
        }
    }

    document.getElementById('paid').addEventListener('input', calculateEarnings);
    document.getElementById('provider_cost').addEventListener('input', calculateEarnings);
    document.getElementById('engineer_visit_fee').addEventListener('input', calculateEarnings);

    document.addEventListener('DOMContentLoaded', function () {
        calculateEarnings();
        new window.IptvAddressMapPicker({
            geocodeUrl: '../api/geocode.php',
            csrfToken: csrfToken,
            addressInput: '#address',
            latInput: '#latitude',
            lngInput: '#longitude',
            countrySelect: '#address-country',
            searchBtn: '#address-search-btn',
            clearBtn: '#address-clear-btn',
            dropdown: '#address-suggestions',
            statusEl: '#address-status',
            mapEl: '#address-map',
        });
    });
</script>
<?php include '../includes/footer.php'; ?>
