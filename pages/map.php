<?php
// map.php - Карта клиентов
include_once '../includes/auth.php';
require_once '../includes/i18n.php';
require_once '../api/geocode.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit();
}

$csrf_token = $security->generateCsrfToken();

function mapTr(string $key, string $fallback): string
{
    $val = t($key);
    return ($val !== $key) ? $val : $fallback;
}

// Обработка POST AJAX запросов (строго POST + fail-closed CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    $postedCsrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!$security->verifyCsrfToken((string) $postedCsrf)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $ajaxAction = (string) $_POST['ajax'];

    if ($ajaxAction === 'geocode') {
        $address = trim((string) ($_POST['address'] ?? ''));
        $client_id = (int) ($_POST['client_id'] ?? 0);
        if ($address === '' || $client_id <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Address and client_id are required'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $lang = isset($_SESSION['lang']) && is_string($_SESSION['lang']) ? $_SESSION['lang'] : 'ru';
        $match = iptvGeocodeBestMatch($address, '', $lang);
        if ($match === null) {
            echo json_encode(['success' => false, 'error' => 'Address not found'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        [$lat, $lng] = iptvSanitizeLatLngPair($match['lat'] ?? null, $match['lng'] ?? null);
        if ($lat === null || $lng === null) {
            echo json_encode(['success' => false, 'error' => 'Invalid coordinates'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        try {
            // Защита от перезаписи уже валидных координат, если не передан force=1
            $force = isset($_POST['force']) && $_POST['force'] === '1';
            if ($force) {
                $stmt = $conn->prepare("UPDATE tv_clients SET latitude = ?, longitude = ? WHERE id = ?");
                $stmt->execute([$lat, $lng, $client_id]);
            } else {
                $stmt = $conn->prepare("UPDATE tv_clients SET latitude = ?, longitude = ? WHERE id = ? AND (latitude IS NULL OR longitude IS NULL OR (latitude = 0 AND longitude = 0))");
                $stmt->execute([$lat, $lng, $client_id]);
            }

            echo json_encode([
                'success' => true,
                'lat' => $lat,
                'lon' => $lng,
                'lng' => $lng,
                'display_name' => (string) ($match['display_name'] ?? ''),
                'short_name' => (string) ($match['short_name'] ?? ''),
            ], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            error_log('map.php geocode save error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    if ($ajaxAction === 'update_address') {
        $client_id = (int) ($_POST['client_id'] ?? 0);
        $address = trim((string) ($_POST['address'] ?? ''));
        [$latitude, $longitude] = iptvSanitizeLatLngPair($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);

        if ($client_id <= 0 || $address === '' || $latitude === null || $longitude === null) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Missing or invalid fields'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        try {
            $stmt = $conn->prepare("UPDATE tv_clients SET address = ?, latitude = ?, longitude = ? WHERE id = ?");
            $stmt->execute([$address, $latitude, $longitude, $client_id]);
            echo json_encode(['success' => true, 'lat' => $latitude, 'lng' => $longitude], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            error_log('map.php update_address error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown action'], JSON_UNESCAPED_UNICODE);
    exit();
}

// Получаем ВСЕХ клиентов с адресами, включая latitude и longitude (исправляет перезапись валидных координат!)
$clients_with_data = [];
try {
    $query_with_coords = "
        SELECT c.*, p.operator
        FROM tv_clients c
        LEFT JOIN tv_providers p ON c.provider_id = p.id
        WHERE c.address IS NOT NULL AND c.address != ''
        ORDER BY c.first_name
    ";
    $clients_with_data = $conn->query($query_with_coords)->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('map.php load clients error: ' . $e->getMessage());
}

$selected_client_id = isset($_GET['client_id']) ? (int) $_GET['client_id'] : null;
$selected_client = null;

$clients_for_map = [];
$failed_clients = [];
$all_clients_payload = [];

foreach ($clients_with_data as $client) {
    [$lat, $lng] = iptvSanitizeLatLngPair($client['latitude'] ?? null, $client['longitude'] ?? null);
    $hasValidCoords = ($lat !== null && $lng !== null);

    $all_clients_payload[] = [
        'id' => (int) $client['id'],
        'first_name' => (string) ($client['first_name'] ?? ''),
        'phone' => (string) ($client['phone'] ?? ''),
        'address' => (string) ($client['address'] ?? ''),
        'subscription_date' => (string) ($client['subscription_date'] ?? ''),
        'months' => (int) ($client['months'] ?? 0),
        'latitude' => $lat,
        'longitude' => $lng,
        'provider' => (string) ($client['operator'] ?? t('none')),
        'paid' => (float) ($client['paid'] ?? 0),
        'engineer_visit_fee' => (float) ($client['engineer_visit_fee'] ?? 0),
        'engineer_visit_note' => (string) ($client['engineer_visit_note'] ?? ''),
    ];

    if ($hasValidCoords) {
        $client_data = [
            'id' => (int) $client['id'],
            'name' => (string) ($client['first_name'] ?? ''),
            'phone' => (string) ($client['phone'] ?? ''),
            'address' => (string) ($client['address'] ?? ''),
            'subscription_date' => (string) ($client['subscription_date'] ?? ''),
            'months' => (int) ($client['months'] ?? 0),
            'lat' => $lat,
            'lon' => $lng,
            'provider' => (string) ($client['operator'] ?? t('none')),
            'paid' => (float) ($client['paid'] ?? 0),
            'engineer_visit_fee' => (float) ($client['engineer_visit_fee'] ?? 0),
            'engineer_visit_note' => (string) ($client['engineer_visit_note'] ?? ''),
        ];
        $clients_for_map[] = $client_data;

        if ($selected_client_id && (int) $client['id'] === $selected_client_id) {
            $selected_client = $client_data;
        }
    } else {
        $failed_clients[] = [
            'id' => (int) $client['id'],
            'name' => (string) ($client['first_name'] ?? ''),
            'phone' => (string) ($client['phone'] ?? ''),
            'address' => (string) ($client['address'] ?? ''),
        ];
    }
}

$clients_with_address = count($clients_with_data);
$clients_geocoded = count($clients_for_map);
$failed_count = count($failed_clients);
$geocoding_percentage = $clients_with_address > 0 ? (int) round(($clients_geocoded / $clients_with_address) * 100) : 0;

include '../includes/header.php';
?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="" />
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster/dist/MarkerCluster.css" />
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster/dist/MarkerCluster.Default.css" />

<style>
    .map-page { color: var(--text-primary, #F8FAFC); }
    .map-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        color: var(--text-primary, #F8FAFC);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.18);
        border-radius: 16px;
        padding: 18px 20px;
        margin-bottom: 18px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .map-glass-card-header {
        background: rgba(8, 16, 26, 0.65);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        padding: 13px 18px;
        border-radius: 16px 16px 0 0;
        color: #F8FAFC;
    }
    .map-title-gold {
        background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
        -webkit-background-clip: text;
        background-clip: text;
        color: transparent;
    }
    .map-container {
        height: 620px;
        border-radius: 16px;
        overflow: hidden;
        border: 1px solid rgba(255, 255, 255, 0.12);
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.44);
        background: #0A141E;
        position: relative;
    }
    #map { height: 100%; width: 100%; }
    .stats-value {
        font-size: 2rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: #2DD4BF;
        line-height: 1.15;
    }
    .stats-value--gold { color: #E7C98A; }
    .geocode-progress {
        height: 12px;
        background: rgba(8, 16, 26, 0.85);
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-radius: 9999px;
        overflow: hidden;
    }
    .geocode-progress .progress-bar {
        background: linear-gradient(90deg, #14B8A6 0%, #2DD4BF 100%);
        color: #042F2E;
        font-size: 10px;
        font-weight: 700;
    }
    .legend-item {
        display: flex;
        align-items: center;
        margin-bottom: 10px;
        font-size: 13.5px;
        color: #CBD5E1;
    }
    .legend-color {
        width: 16px;
        height: 16px;
        border-radius: 50%;
        margin-right: 10px;
        border: 2px solid #0A141E;
        box-shadow: 0 0 8px rgba(0, 0, 0, 0.45);
        flex-shrink: 0;
    }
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
    .btn-gold-glass {
        background: rgba(212, 175, 106, 0.16);
        color: #E7C98A;
        border: 1px solid rgba(212, 175, 106, 0.36);
        border-radius: 11px;
        font-weight: 600;
    }
    .btn-gold-glass:hover { background: rgba(212, 175, 106, 0.26); color: #F5DFB0; }
    /* Тёмная стилизация Leaflet */
    .geo-map-dark .leaflet-tile-pane { filter: brightness(0.84) contrast(1.06) saturate(0.86); }
    .geo-map-dark .leaflet-control-zoom a,
    .geo-map-dark .leaflet-bar a {
        background: rgba(10, 19, 29, 0.92) !important;
        color: #F8FAFC !important;
        border-color: rgba(255, 255, 255, 0.14) !important;
    }
    .geo-map-dark .leaflet-control-zoom a:hover,
    .geo-map-dark .leaflet-bar a:hover {
        background: rgba(20, 36, 52, 0.96) !important;
        color: #2DD4BF !important;
    }
    .geo-map-dark .leaflet-control-attribution {
        background: rgba(6, 11, 17, 0.78) !important;
        color: #94A3B8 !important;
    }
    .geo-map-dark .leaflet-control-attribution a { color: #2DD4BF !important; }
    .geo-map-dark .leaflet-popup-content-wrapper,
    .geo-map-dark .leaflet-popup-tip {
        background: rgba(10, 19, 29, 0.96) !important;
        color: #F8FAFC !important;
        border: 1px solid rgba(255, 255, 255, 0.14) !important;
        border-radius: 14px !important;
        box-shadow: 0 14px 36px rgba(0, 0, 0, 0.60) !important;
    }
    .geo-map-dark .leaflet-popup-close-button { color: #94A3B8 !important; font-size: 18px !important; }
    .geo-map-dark .leaflet-popup-close-button:hover { color: #2DD4BF !important; }
    .marker-popup { min-width: 245px; }
    .marker-popup h6 {
        color: #F8FAFC;
        font-weight: 700;
        border-bottom: 1px solid rgba(255, 255, 255, 0.10);
        padding-bottom: 6px;
        margin-bottom: 10px;
    }
    .marker-popup p { margin-bottom: 5px; font-size: 0.87rem; color: #CBD5E1; }
    .marker-popup strong { color: #94A3B8; }
    .marker-cluster, .marker-cluster div,
    .marker-cluster-small, .marker-cluster-medium, .marker-cluster-large {
        background: transparent !important;
        border: none !important;
        box-shadow: none !important;
    }
    /* Таблица нераспознанных адресов */
    .map-failed-table { color: #F8FAFC !important; margin-bottom: 0; }
    .map-failed-table th {
        background: rgba(8, 16, 26, 0.72) !important;
        color: #94A3B8 !important;
        border-color: rgba(255, 255, 255, 0.08) !important;
        font-size: 11.5px;
        text-transform: uppercase;
    }
    .map-failed-table td {
        border-color: rgba(255, 255, 255, 0.06) !important;
        color: #F8FAFC !important;
        background: transparent !important;
        vertical-align: middle;
    }
    .map-page .form-control {
        background: rgba(8, 16, 26, 0.82);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 10px;
        color: #F8FAFC;
    }
    .map-page .form-control:focus {
        border-color: #2DD4BF;
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        color: #F8FAFC;
        background: rgba(8, 16, 26, 0.95);
    }
    .geo-dropdown {
        display: none;
        position: absolute;
        top: calc(100% + 5px);
        left: 0;
        right: 0;
        background: rgba(10, 19, 29, 0.96);
        backdrop-filter: blur(18px);
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 12px;
        box-shadow: 0 18px 40px rgba(0, 0, 0, 0.60);
        z-index: 1500;
        max-height: 240px;
        overflow-y: auto;
    }
    .geo-suggestion-item {
        display: block;
        width: 100%;
        text-align: left;
        background: transparent;
        border: none;
        border-bottom: 1px solid rgba(255, 255, 255, 0.06);
        padding: 9px 12px;
        cursor: pointer;
    }
    .geo-suggestion-item:hover { background: rgba(45, 212, 191, 0.14); }
    .geo-suggestion-main { display: flex; align-items: center; gap: 8px; margin-bottom: 2px; }
    .geo-suggestion-badge {
        padding: 2px 7px;
        font-size: 11px;
        font-weight: 600;
        border-radius: 9999px;
        background: rgba(45, 212, 191, 0.18);
        color: #5EEAD4;
    }
    .geo-suggestion-short { font-size: 13px; font-weight: 600; color: #F8FAFC; }
    .geo-suggestion-full { font-size: 12px; color: #94A3B8; }
    .geo-suggestion-empty { padding: 10px 12px; font-size: 13px; color: #94A3B8; }
    @media (max-width: 768px) {
        .map-container { height: 55vh; min-height: 340px; }
    }
</style>

<div class="p-4 map-page">
    <div class="map-glass-card mb-4">
        <h1 class="fs-3 mb-1"><?= htmlspecialchars(t('map_title'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="mb-0" style="color:#94A3B8;"><?= htmlspecialchars(t('map_subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
    </div>

    <div class="row g-3">
        <div class="col-md-4 order-2 order-md-1">
            <!-- Статистика -->
            <div class="map-glass-card">
                <h5 class="mb-3"><i class="uil uil-map-marker" style="color:#2DD4BF;"></i> <?= htmlspecialchars(t('map_stats'), ENT_QUOTES, 'UTF-8') ?></h5>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <div class="stats-value stats-value--gold"><?= $clients_with_address ?></div>
                        <small style="color:#94A3B8;"><?= htmlspecialchars(t('map_clients_with_address'), ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                    <div class="col-6">
                        <div class="stats-value" id="stat-geocoded-count"><?= $clients_geocoded ?></div>
                        <small style="color:#94A3B8;"><?= htmlspecialchars(t('map_clients_geocoded'), ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                </div>
                <div class="progress geocode-progress">
                    <div class="progress-bar" id="stat-geocode-bar" role="progressbar" style="width: <?= $geocoding_percentage ?>%">
                        <?= $geocoding_percentage ?>%
                    </div>
                </div>
            </div>

            <!-- Легенда -->
            <div class="map-glass-card">
                <h5 class="mb-3"><i class="uil uil-palette" style="color:#E7C98A;"></i> <?= htmlspecialchars(t('map_legend'), ENT_QUOTES, 'UTF-8') ?></h5>
                <div class="legend-item">
                    <div class="legend-color" style="background-color: #2DD4BF;"></div>
                    <span><?= htmlspecialchars(t('map_active_clients'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="legend-item">
                    <div class="legend-color" style="background-color: #34D399;"></div>
                    <span><?= htmlspecialchars(t('map_new_clients'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="legend-item">
                    <div class="legend-color" style="background-color: #F87171;"></div>
                    <span><?= htmlspecialchars(t('map_expiring_soon'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="legend-item">
                    <div class="legend-color" style="background-color: #64748B;"></div>
                    <span><?= htmlspecialchars(t('map_expired'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="legend-item mb-0">
                    <div class="legend-color" style="background-color: #D4AF6A;"></div>
                    <span><?= htmlspecialchars(t('map_cluster'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            </div>

            <!-- Управление -->
            <div class="map-glass-card p-0">
                <div class="map-glass-card-header">
                    <h5 class="mb-0" style="font-size:15px;"><i class="uil uil-cog" style="color:#2DD4BF;"></i> <?= htmlspecialchars(t('map_controls'), ENT_QUOTES, 'UTF-8') ?></h5>
                </div>
                <div class="p-3 d-grid gap-2">
                    <button type="button" id="geocode-all" class="btn btn-teal w-100">
                        <i class="uil uil-location-point"></i> <?= htmlspecialchars(t('map_geocode_all'), ENT_QUOTES, 'UTF-8') ?> (<span id="geocode-all-count"><?= $failed_count ?></span>)
                    </button>
                    <button type="button" id="center-map" class="btn btn-glass w-100">
                        <i class="uil uil-crosshair"></i> <?= htmlspecialchars(t('map_center'), ENT_QUOTES, 'UTF-8') ?>
                    </button>
                    <button type="button" id="show-all" class="btn btn-gold-glass w-100">
                        <i class="uil uil-expand-arrows"></i> <?= htmlspecialchars(t('map_show_all'), ENT_QUOTES, 'UTF-8') ?>
                    </button>
                </div>
            </div>

            <!-- Информация -->
            <div class="map-glass-card p-0">
                <div class="map-glass-card-header">
                    <h5 class="mb-0" style="font-size:15px;"><i class="uil uil-info-circle" style="color:#E7C98A;"></i> <?= htmlspecialchars(t('map_info_title'), ENT_QUOTES, 'UTF-8') ?></h5>
                </div>
                <div class="p-3" style="color:#94A3B8;font-size:13px;">
                    <p class="mb-1">• <?= htmlspecialchars(t('map_info_click'), ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="mb-1">• <?= htmlspecialchars(t('map_info_scroll'), ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="mb-1">• <?= htmlspecialchars(t('map_info_drag'), ENT_QUOTES, 'UTF-8') ?></p>
                    <p class="mb-0">• <?= htmlspecialchars(t('map_info_source'), ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        </div>

        <div class="col-md-8 order-1 order-md-2">
            <div id="map-action-notice" class="d-none mb-3" style="padding:12px 16px;border-radius:12px;font-size:13.5px;font-weight:500;"></div>
            <div class="map-container geo-map-dark">
                <div id="geocoding-progress" class="d-none" style="position:absolute;top:12px;left:54px;right:12px;z-index:1000;background:rgba(10,19,29,0.92);border:1px solid rgba(45,212,191,0.34);border-radius:12px;padding:12px 14px;color:#5EEAD4;">
                    <div class="d-flex justify-content-between align-items-center">
                        <span><?= htmlspecialchars(t('map_js_geocoding'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span id="progress-text">0/0</span>
                    </div>
                    <div class="progress geocode-progress mt-2">
                        <div id="progress-bar" class="progress-bar progress-bar-striped progress-bar-animated" style="width: 0%"></div>
                    </div>
                </div>
                <div id="map"></div>
            </div>
        </div>
    </div>

    <!-- Клиенты без координат -->
    <?php if ($failed_count > 0): ?>
    <div class="row mt-4">
        <div class="col-12">
            <div class="map-glass-card p-0">
                <div class="map-glass-card-header" style="border-bottom-color:rgba(248,113,113,0.25);">
                    <h5 class="mb-0" style="color:#FCA5A5;">
                        <i class="uil uil-exclamation-triangle"></i>
                        <?= htmlspecialchars(t('failed_geocoding_title'), ENT_QUOTES, 'UTF-8') ?> (<?= $failed_count ?>)
                    </h5>
                </div>
                <div class="p-3">
                    <p style="color:#94A3B8;font-size:13.5px;"><?= htmlspecialchars(t('failed_geocoding_subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
                    <div class="table-responsive table-responsive-cards">
                        <table class="table map-failed-table mobile-card-table">
                            <thead>
                                <tr>
                                    <th><?= htmlspecialchars(t('name'), ENT_QUOTES, 'UTF-8') ?></th>
                                    <th><?= htmlspecialchars(t('phone'), ENT_QUOTES, 'UTF-8') ?></th>
                                    <th><?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?></th>
                                    <th><?= htmlspecialchars(t('actions'), ENT_QUOTES, 'UTF-8') ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($failed_clients as $fc): ?>
                                <tr id="failed-row-<?= (int) $fc['id'] ?>">
                                    <td class="td-name"><strong><?= htmlspecialchars($fc['name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td data-label="<?= htmlspecialchars(t('phone'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($fc['phone'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="td-block" data-label="<?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?>">
                                        <div style="position: relative;">
                                            <input type="text"
                                                   class="form-control failed-address-input"
                                                   data-client-id="<?= (int) $fc['id'] ?>"
                                                   value="<?= htmlspecialchars($fc['address'], ENT_QUOTES, 'UTF-8') ?>"
                                                   autocomplete="off"
                                                   placeholder="Введите адрес и выберите подсказку...">
                                            <input type="hidden" class="failed-lat" data-client-id="<?= (int) $fc['id'] ?>">
                                            <input type="hidden" class="failed-lon" data-client-id="<?= (int) $fc['id'] ?>">
                                            <div class="geo-dropdown failed-suggestions-<?= (int) $fc['id'] ?>"></div>
                                        </div>
                                    </td>
                                    <td class="td-actions">
                                        <button type="button" class="btn btn-sm btn-teal update-failed-btn" data-client-id="<?= (int) $fc['id'] ?>">
                                            <i class="uil uil-check"></i> <?= htmlspecialchars(t('update_coordinates'), ENT_QUOTES, 'UTF-8') ?>
                                        </button>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="https://unpkg.com/leaflet.markercluster/dist/leaflet.markercluster.js"></script>
<script src="../js/address-map.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const mapCsrfToken = <?= json_encode($csrf_token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '""' ?>;
    const clients = <?= json_encode($clients_for_map, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]' ?>;
    const allClients = <?= json_encode($all_clients_payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '[]' ?>;
    const selectedClient = <?= json_encode($selected_client, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: 'null' ?>;
    const totalWithAddress = <?= (int) $clients_with_address ?>;

    // Надёжный локальный fallback на случай, если ../js/address-map.js закеширован или не загрузился
    const isValidCoord = (typeof window.iptvIsValidCoord === 'function')
        ? window.iptvIsValidCoord
        : function (lat, lng) {
            if (lat === null || lng === null || lat === undefined || lng === undefined) return false;
            const sLat = String(lat).trim();
            const sLng = String(lng).trim();
            if (sLat === '' || sLng === '' || sLat.toLowerCase() === 'null' || sLng.toLowerCase() === 'null') return false;
            const nLat = Number(sLat);
            const nLng = Number(sLng);
            if (!Number.isFinite(nLat) || !Number.isFinite(nLng)) return false;
            if (Math.abs(nLat) < 0.000001 && Math.abs(nLng) < 0.000001) return false;
            return nLat >= -90 && nLat <= 90 && nLng >= -180 && nLng <= 180;
        };

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function showMapNotice(type, message) {
        const box = document.getElementById('map-action-notice');
        if (!box) return;
        const styles = {
            info: 'background:rgba(45,212,191,0.14);border:1px solid rgba(45,212,191,0.34);color:#5EEAD4;',
            success: 'background:rgba(52,211,153,0.14);border:1px solid rgba(52,211,153,0.34);color:#6EE7B7;',
            warn: 'background:rgba(234,179,8,0.14);border:1px solid rgba(234,179,8,0.34);color:#FDE047;',
            error: 'background:rgba(248,113,113,0.16);border:1px solid rgba(248,113,113,0.36);color:#FCA5A5;',
        };
        box.setAttribute('style', 'padding:12px 16px;border-radius:12px;font-size:13.5px;font-weight:500;' + (styles[type] || styles.info));
        box.textContent = message;
        box.classList.remove('d-none');
    }

    let map = null;
    let markers = null;

    if (typeof window.L === 'undefined') {
        showMapNotice('error', 'Не удалось загрузить библиотеку карты Leaflet. Проверьте подключение к интернету.');
    } else {
        map = L.map('map').setView([56.9496, 24.1052], 10);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
            maxZoom: 19,
        }).addTo(map);

        if (typeof L.markerClusterGroup === 'function') {
            markers = L.markerClusterGroup({
                showCoverageOnHover: false,
                zoomToBoundsOnClick: true,
                spiderfyOnMaxZoom: true,
                removeOutsideVisibleBounds: false,
                animate: true,
                animateAddingMarkers: false,
                disableClusteringAtZoom: 17,
                maxClusterRadius: 80,
                iconCreateFunction: function (cluster) {
                    const count = cluster.getChildCount();
                    return L.divIcon({
                        html: '<div style="background:linear-gradient(135deg,#D4AF6A,#E7C98A);color:#060B11;border-radius:50%;width:40px;height:40px;display:flex;align-items:center;justify-content:center;font-weight:700;border:3px solid #0A141E;box-shadow:0 4px 14px rgba(0,0,0,0.5);">' + count + '</div>',
                        className: 'cluster-marker',
                        iconSize: L.point(40, 40),
                    });
                },
            });
        } else {
            markers = L.featureGroup();
        }
    }

    function getDaysLeft(subscriptionDate, months) {
        if (!subscriptionDate) return 0;
        const endDate = new Date(subscriptionDate);
        endDate.setMonth(endDate.getMonth() + (parseInt(months, 10) || 0));
        const now = new Date();
        return Math.ceil((endDate - now) / (1000 * 60 * 60 * 24));
    }

    function getMarkerColor(client) {
        const daysLeft = getDaysLeft(client.subscription_date, client.months);
        if (daysLeft < 0) return '#64748B';
        if (daysLeft <= 30) return '#F87171';
        const startDate = new Date(client.subscription_date);
        const daysSinceStart = Math.ceil((new Date() - startDate) / (1000 * 60 * 60 * 24));
        if (daysSinceStart <= 30) return '#34D399';
        return '#2DD4BF';
    }

    function getMarkerIcon(color) {
        return L.divIcon({
            html: `<div style="background-color:${color};width:22px;height:22px;border-radius:50%;border:3px solid #0A141E;box-shadow:0 0 12px rgba(0,0,0,0.55);"></div>`,
            className: 'custom-marker',
            iconSize: [22, 22],
            iconAnchor: [11, 11],
        });
    }

    function formatDate(dateString) {
        if (!dateString) return '—';
        const d = new Date(dateString);
        return isNaN(d.getTime()) ? escapeHtml(dateString) : d.toLocaleDateString('ru-RU');
    }

    function buildClientPopup(client, geocodedName) {
        const daysLeft = getDaysLeft(client.subscription_date, client.months);
        const displayName = client.name || client.first_name || '';
        const fee = parseFloat(client.engineer_visit_fee || 0);
        const badgeStyle = daysLeft > 30
            ? 'background:rgba(52,211,153,0.18);color:#6EE7B7;border:1px solid rgba(52,211,153,0.34);'
            : (daysLeft > 0
                ? 'background:rgba(234,179,8,0.18);color:#FDE047;border:1px solid rgba(234,179,8,0.34);'
                : 'background:rgba(248,113,113,0.18);color:#FCA5A5;border:1px solid rgba(248,113,113,0.34);');

        return `
            <div class="marker-popup">
                <h6>${escapeHtml(displayName)}</h6>
                <p><strong><?= htmlspecialchars(t('map_popup_phone'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.phone)}</p>
                <p><strong><?= htmlspecialchars(t('map_popup_address'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.address)}</p>
                ${geocodedName ? `<p><strong><?= htmlspecialchars(t('map_popup_geocoded'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(geocodedName)}</p>` : ''}
                <p><strong><?= htmlspecialchars(t('map_popup_sub_start'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${formatDate(client.subscription_date)} (${parseInt(client.months, 10) || 0} <?= htmlspecialchars(t('months_suffix'), ENT_QUOTES, 'UTF-8') ?>)</p>
                <p><strong><?= htmlspecialchars(t('map_popup_days_left'), ENT_QUOTES, 'UTF-8') ?>:</strong>
                    <span class="badge rounded-pill" style="${badgeStyle}">
                        ${daysLeft > 0 ? daysLeft + ' <?= htmlspecialchars(t('days'), ENT_QUOTES, 'UTF-8') ?>' : '<?= htmlspecialchars(t('map_marker_expired'), ENT_QUOTES, 'UTF-8') ?>'}
                    </span>
                </p>
                <p><strong><?= htmlspecialchars(t('map_popup_paid'), ENT_QUOTES, 'UTF-8') ?>:</strong> €${parseFloat(client.paid || 0).toFixed(2)}</p>
                ${fee > 0 ? `<p style="color:#E7C98A;"><strong><?= htmlspecialchars(mapTr('engineer_visit_fee_short', 'Выезд инженера'), ENT_QUOTES, 'UTF-8') ?>:</strong> €${fee.toFixed(2)}${client.engineer_visit_note ? ' (' + escapeHtml(client.engineer_visit_note) + ')' : ''}</p>` : ''}
                <p><strong><?= htmlspecialchars(t('map_popup_provider'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.provider)}</p>
                <hr style="border-color:rgba(255,255,255,0.10);margin:8px 0;">
                <a href="tv_clients.php?search=${encodeURIComponent(displayName)}" class="btn btn-sm btn-teal w-100">
                    <i class="uil uil-user"></i> <?= htmlspecialchars(t('map_popup_go_to_client'), ENT_QUOTES, 'UTF-8') ?>
                </a>
            </div>
        `;
    }

    if (map && markers) {
        let selectedMarker = null;
        clients.forEach((client) => {
            if (!isValidCoord(client.lat, client.lon)) return;
            const marker = L.marker([parseFloat(client.lat), parseFloat(client.lon)], {
                icon: getMarkerIcon(getMarkerColor(client)),
                title: client.name,
            }).bindPopup(buildClientPopup(client, null));
            markers.addLayer(marker);
            if (selectedClient && client.id === selectedClient.id) {
                selectedMarker = marker;
            }
        });

        map.addLayer(markers);
        L.control.scale().addTo(map);

        if (selectedClient && selectedMarker) {
            setTimeout(() => {
                map.setView([parseFloat(selectedClient.lat), parseFloat(selectedClient.lon)], 16);
                selectedMarker.openPopup();
            }, 400);
        } else {
            const savedCenter = localStorage.getItem('mapCenter');
            const savedZoom = localStorage.getItem('mapZoom');
            if (savedCenter && savedZoom) {
                try {
                    const center = JSON.parse(savedCenter);
                    if (Array.isArray(center) && center.length === 2) {
                        map.setView(center, parseInt(savedZoom, 10) || 10);
                    }
                } catch (e) {}
            } else if (markers.getLayers().length > 0) {
                map.fitBounds(markers.getBounds(), { padding: [36, 36], maxZoom: 14 });
            }
        }

        map.on('moveend', function () {
            const c = map.getCenter();
            localStorage.setItem('mapCenter', JSON.stringify([c.lat, c.lng]));
            localStorage.setItem('mapZoom', map.getZoom());
        });
    }

    function updateStatsUi() {
        const geocodedNow = allClients.filter(c => isValidCoord(c.latitude, c.longitude)).length;
        const missingNow = Math.max(0, allClients.length - geocodedNow);
        const pct = totalWithAddress > 0 ? Math.round((geocodedNow / totalWithAddress) * 100) : 0;

        const cntEl = document.getElementById('stat-geocoded-count');
        const barEl = document.getElementById('stat-geocode-bar');
        const btnCntEl = document.getElementById('geocode-all-count');
        if (cntEl) cntEl.textContent = String(geocodedNow);
        if (barEl) {
            barEl.style.width = pct + '%';
            barEl.textContent = pct + '%';
        }
        if (btnCntEl) btnCntEl.textContent = String(missingNow);
    }

    async function geocodeMissingClient(clientId, address) {
        try {
            const formData = new FormData();
            formData.append('ajax', 'geocode');
            formData.append('csrf_token', mapCsrfToken);
            formData.append('client_id', String(clientId));
            formData.append('address', String(address || ''));

            const response = await fetch('map.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-Token': mapCsrfToken,
                },
                body: formData,
            });

            const rawText = await response.text();
            let data = null;
            try {
                data = JSON.parse(rawText);
            } catch (parseErr) {
                return { success: false, status: response.status, error: `HTTP ${response.status}: некорректный ответ сервера` };
            }

            if (!response.ok) {
                return {
                    success: false,
                    status: response.status,
                    error: `HTTP ${response.status}: ${(data && data.error) ? data.error : 'Ошибка запроса'}`,
                };
            }

            if (data && data.success && isValidCoord(data.lat, data.lon)) {
                return {
                    success: true,
                    status: response.status,
                    lat: parseFloat(data.lat),
                    lon: parseFloat(data.lon),
                    display_name: data.short_name || data.display_name || '',
                };
            }
            return { success: false, status: response.status, error: (data && data.error) ? data.error : 'Адрес не найден' };
        } catch (error) {
            return { success: false, status: 0, error: 'Ошибка сети: ' + (error.message || 'нет соединения') };
        }
    }

    // Геокодирование ТОЛЬКО клиентов без валидных координат (существующие метки не перезаписываются)
    const geocodeAllBtn = document.getElementById('geocode-all');
    if (geocodeAllBtn) {
        geocodeAllBtn.addEventListener('click', async function () {
            const clientsToGeocode = allClients.filter(c => !isValidCoord(c.latitude, c.longitude));
            const total = clientsToGeocode.length;

            if (total === 0) {
                showMapNotice('info', 'У всех клиентов с адресами уже есть сохранённые координаты.');
                return;
            }

            const btn = this;
            const originalHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span> ' + <?= json_encode(t('map_js_processing'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            const progressPanel = document.getElementById('geocoding-progress');
            const progressBar = document.getElementById('progress-bar');
            const progressText = document.getElementById('progress-text');
            if (progressPanel) progressPanel.classList.remove('d-none');

            let completed = 0;
            let successful = 0;
            let failed = 0;
            let lastError = '';

            if (progressText) progressText.textContent = `Геокодировано 0/${total}`;
            if (progressBar) progressBar.style.width = '0%';
            showMapNotice('info', `Запущено геокодирование: 0/${total}...`);

            for (const client of clientsToGeocode) {
                const result = await geocodeMissingClient(client.id, client.address);
                completed++;

                if (result.success) {
                    successful++;
                    client.latitude = result.lat;
                    client.longitude = result.lon;
                    if (map && markers) {
                        const marker = L.marker([result.lat, result.lon], {
                            icon: getMarkerIcon(getMarkerColor(client)),
                            title: client.first_name,
                        }).bindPopup(buildClientPopup(client, result.display_name));
                        markers.addLayer(marker);
                    }
                    const failedRow = document.getElementById(`failed-row-${client.id}`);
                    if (failedRow) failedRow.remove();
                    updateStatsUi();
                } else {
                    failed++;
                    lastError = result.error || 'Не найден';
                    // Если сервер вернул 401 или 403 (сессия/CSRF), прерываем цикл сразу с понятным сообщением
                    if (result.status === 401 || result.status === 403) {
                        showMapNotice('error', `${lastError}. Обновите страницу и повторите попытку.`);
                        break;
                    }
                }

                const pct = Math.round((completed / total) * 100);
                if (progressBar) progressBar.style.width = `${pct}%`;
                if (progressText) progressText.textContent = `Геокодировано ${completed}/${total} (✓ ${successful}, ✗ ${failed})`;

                if (completed < total) {
                    await new Promise(resolve => setTimeout(resolve, 1050));
                }
            }

            if (map && markers && markers.getLayers().length > 0) {
                try {
                    map.fitBounds(markers.getBounds(), { padding: [36, 36], maxZoom: 15 });
                } catch (e) {}
            }

            setTimeout(() => {
                if (progressPanel) progressPanel.classList.add('d-none');
            }, 3500);

            btn.disabled = false;
            btn.innerHTML = originalHtml;
            updateStatsUi();

            if (successful > 0 && failed === 0) {
                showMapNotice('success', `Геокодирование завершено: успешно определено ${successful} из ${completed}.`);
            } else if (successful > 0 && failed > 0) {
                showMapNotice('warn', `Геокодирование завершено: успешно ${successful}, не найдено/ошибок ${failed} (последняя: ${lastError}).`);
            } else if (failed > 0 && !lastError.startsWith('HTTP 401') && !lastError.startsWith('HTTP 403')) {
                showMapNotice('error', `Не удалось геокодировать адреса (${failed} из ${completed}). Причина: ${lastError}`);
            }
        });
    }

    const centerBtn = document.getElementById('center-map');
    if (centerBtn) {
        centerBtn.addEventListener('click', function () {
            if (map && markers && markers.getLayers().length > 0) {
                map.fitBounds(markers.getBounds(), { padding: [36, 36] });
            } else if (map) {
                map.setView([56.9496, 24.1052], 10);
            }
        });
    }

    const showAllBtn = document.getElementById('show-all');
    if (showAllBtn) {
        showAllBtn.addEventListener('click', function () {
            if (map && markers && markers.getLayers().length > 0) {
                map.fitBounds(markers.getBounds(), { padding: [36, 36] });
            }
        });
    }

    // Серверный автокомплит для таблицы нераспознанных адресов
    if (typeof window.IptvAddressAutocomplete === 'function') {
        document.querySelectorAll('.failed-address-input').forEach(input => {
            const clientId = input.dataset.clientId;
            new window.IptvAddressAutocomplete({
                geocodeUrl: '../api/geocode.php',
                csrfToken: mapCsrfToken,
                input: input,
                latInput: document.querySelector(`.failed-lat[data-client-id="${clientId}"]`),
                lngInput: document.querySelector(`.failed-lon[data-client-id="${clientId}"]`),
                dropdown: document.querySelector(`.failed-suggestions-${clientId}`),
                country: '',
            });
        });
    }

    // Сохранение уточнённого адреса с CSRF
    document.querySelectorAll('.update-failed-btn').forEach(btn => {
        btn.addEventListener('click', async function () {
            const clientId = this.dataset.clientId;
            const addressInput = document.querySelector(`.failed-address-input[data-client-id="${clientId}"]`);
            const latInput = document.querySelector(`.failed-lat[data-client-id="${clientId}"]`);
            const lonInput = document.querySelector(`.failed-lon[data-client-id="${clientId}"]`);

            if (!isValidCoord(latInput.value, lonInput.value)) {
                showMapNotice('warn', <?= json_encode(t('map_select_address_first'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
                return;
            }

            this.disabled = true;
            const originalHtml = this.innerHTML;
            this.innerHTML = '<span class="spinner-border spinner-border-sm"></span>';

            try {
                const formData = new FormData();
                formData.append('ajax', 'update_address');
                formData.append('csrf_token', mapCsrfToken);
                formData.append('client_id', clientId);
                formData.append('address', addressInput.value);
                formData.append('latitude', latInput.value);
                formData.append('longitude', lonInput.value);

                const response = await fetch('map.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-Token': mapCsrfToken },
                    body: formData,
                });
                const data = await response.json();
                if (response.ok && data.success) {
                    const row = document.getElementById(`failed-row-${clientId}`);
                    if (row) row.remove();
                    location.reload();
                } else {
                    showMapNotice('error', `HTTP ${response.status}: ${(data && data.error) ? data.error : 'Ошибка сохранения'}`);
                    this.disabled = false;
                    this.innerHTML = originalHtml;
                }
            } catch (err) {
                showMapNotice('error', 'Ошибка сети при сохранении адреса');
                this.disabled = false;
                this.innerHTML = originalHtml;
            }
        });
    });
});
</script>
<?php include '../includes/footer.php'; ?>
