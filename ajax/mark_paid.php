<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

// Проверка авторизации администратора (аналогично config/check_auth.php, но с JSON 401 для AJAX)
if (empty($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit();
}

require_once __DIR__ . '/../config/db.php';

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput !== false ? $rawInput : '', true);
if (!is_array($data)) {
    $data = $_POST;
}

$invoice_id = filter_var($data['invoice_id'] ?? null, FILTER_VALIDATE_INT);

if ($invoice_id === false || $invoice_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid invoice ID'], JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $stmt = $conn->prepare("UPDATE invoices SET status = 'paid', paid_date = CURRENT_DATE WHERE id = ?");
    $stmt->execute([$invoice_id]);
    echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    error_log('mark_paid error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
}
