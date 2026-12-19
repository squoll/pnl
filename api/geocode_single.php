<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/geocode.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authorized'], JSON_UNESCAPED_UNICODE);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
    exit();
}

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '', true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid JSON input'], JSON_UNESCAPED_UNICODE);
    exit();
}

// Fail-closed CSRF проверка
$csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($input['csrf_token'] ?? '');
if (!isset($security) || !$security->verifyCsrfToken((string) $csrfToken)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
    exit();
}

$client_id = isset($input['client_id']) ? (int) $input['client_id'] : 0;
$address = trim((string) ($input['address'] ?? ''));

if ($address === '' || $client_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid input'], JSON_UNESCAPED_UNICODE);
    exit();
}

$lang = isset($_SESSION['lang']) && is_string($_SESSION['lang']) ? $_SESSION['lang'] : 'ru';

try {
    $match = iptvGeocodeBestMatch($address, '', $lang);
    if ($match === null) {
        echo json_encode(['success' => false, 'error' => 'Address not found'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    [$lat, $lng] = iptvSanitizeLatLngPair($match['lat'] ?? null, $match['lng'] ?? null);
    if ($lat === null || $lng === null) {
        echo json_encode(['success' => false, 'error' => 'Invalid geocoded coordinates'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $stmt = $conn->prepare("UPDATE tv_clients SET latitude = ?, longitude = ? WHERE id = ?");
    $stmt->execute([$lat, $lng, $client_id]);

    echo json_encode([
        'success' => true,
        'lat' => $lat,
        'lon' => $lng,
        'lng' => $lng,
        'display_name' => (string) ($match['display_name'] ?? ''),
        'short_name' => (string) ($match['short_name'] ?? ''),
    ], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    error_log('Geocode DB error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    error_log('Geocode error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Service error'], JSON_UNESCAPED_UNICODE);
}
