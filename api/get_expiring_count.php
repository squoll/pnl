<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['count' => 0, 'error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS count
        FROM tv_clients
        WHERE DATE_ADD(subscription_date, INTERVAL months MONTH) BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 1 MONTH)
    ");
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode(['count' => (int) ($result['count'] ?? 0)], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    error_log('get_expiring_count error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['count' => 0, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
}
