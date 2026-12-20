<?php
// get_client.php - получение данных клиента по ID (включая историю выездов инженера)
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

include_once '../includes/auth.php';
require_once '../includes/i18n.php';
require_once '../api/geocode.php';
require_once '../api/engineer_visits.php';

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => t('api_error_not_authorized')], JSON_UNESCAPED_UNICODE);
    exit();
}

if (!isset($_GET['id'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api_error_no_id')], JSON_UNESCAPED_UNICODE);
    exit();
}

$client_id = (int) $_GET['id'];
if ($client_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => t('api_error_no_id')], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $stmt = $conn->prepare("
        SELECT c.*, p.operator
        FROM tv_clients c
        LEFT JOIN tv_providers p ON c.provider_id = p.id
        WHERE c.id = ?
    ");
    $stmt->execute([$client_id]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$client) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => t('api_error_client_not_found')], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // Нормализация координат (никогда не возвращаем (0, 0) или строку "null")
    [$lat, $lng] = iptvSanitizeLatLngPair($client['latitude'] ?? null, $client['longitude'] ?? null);
    $client['latitude'] = $lat;
    $client['longitude'] = $lng;

    // История выездов инженера из tv_engineer_visits
    $visits = getClientEngineerVisits($conn, $client_id);
    $visitsTotal = 0.0;
    foreach ($visits as $v) {
        $visitsTotal += (float) ($v['cost'] ?? 0);
    }
    $client['engineer_visits'] = $visits;
    $client['engineer_visits_count'] = count($visits);
    $client['engineer_visits_total'] = round($visitsTotal, 2);

    // Совместимость с существующими полями
    $effectiveFee = count($visits) > 0 ? $visitsTotal : (float) ($client['engineer_visit_fee'] ?? 0);
    $client['engineer_visit_fee'] = number_format($effectiveFee, 2, '.', '');
    $client['engineer_visit_note'] = (string) ($client['engineer_visit_note'] ?? '');

    // Расчёт срока действия подписки
    if (!empty($client['subscription_date'])) {
        try {
            $subscription_date = new DateTime((string) $client['subscription_date']);
            $expiration_date = clone $subscription_date;
            $months = max(0, (int) ($client['months'] ?? 0));
            $expiration_date->modify("+{$months} months");

            $now = new DateTime('today');
            $expDay = new DateTime($expiration_date->format('Y-m-d'));
            $days_left = (int) $now->diff($expDay)->days;
            if ($now > $expDay) {
                $days_left = -$days_left;
            }

            $client['expiration_date'] = $expiration_date->format('Y-m-d');
            $client['days_left'] = $days_left;
        } catch (Exception $dtErr) {
            $client['expiration_date'] = null;
            $client['days_left'] = null;
        }
    }

    echo json_encode(['success' => true, 'client' => $client], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (PDOException $e) {
    error_log('get_client DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => t('error_client_load')], JSON_UNESCAPED_UNICODE);
}
