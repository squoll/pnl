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

$hosting_id = filter_var($data['hosting_id'] ?? null, FILTER_VALIDATE_INT);

if ($hosting_id === false || $hosting_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid hosting ID'], JSON_UNESCAPED_UNICODE);
    exit();
}

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($vendorAutoload)) {
    http_response_code(503);
    echo json_encode([
        'success' => false,
        'error' => 'PDF generator dependencies (vendor/autoload.php) are not installed.',
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

require_once $vendorAutoload;
require_once __DIR__ . '/../lib/InvoiceGenerator.php';

try {
    // Получаем данные о хостинге и клиенте
    $stmt = $conn->prepare("
        SELECT h.*, c.first_name, c.last_name, c.company, c.email, c.phone
        FROM hosting h
        JOIN clients c ON h.client_id = c.id
        WHERE h.id = ?
    ");
    $stmt->execute([$hosting_id]);
    $hosting_data = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$hosting_data) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Hosting not found'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // Генерируем номер счета
    $invoice_number = 'INV-' . date('Y') . sprintf('%04d', random_int(1, 9999));

    // Подготавливаем данные для счета
    $invoice_data = [
        'invoice_number' => $invoice_number,
        'client_name' => trim(($hosting_data['first_name'] ?? '') . ' ' . ($hosting_data['last_name'] ?? '')),
        'company' => (string) ($hosting_data['company'] ?? ''),
        'email' => (string) ($hosting_data['email'] ?? ''),
        'phone' => (string) ($hosting_data['phone'] ?? ''),
        'service_name' => 'Хостинг ' . (string) ($hosting_data['website_url'] ?? ''),
        'amount' => $hosting_data['price'],
        'issue_date' => date('Y-m-d'),
    ];

    // Убеждаемся, что директория существует
    $invoicesDir = dirname(__DIR__) . '/uploads/invoices';
    if (!is_dir($invoicesDir) && !mkdir($invoicesDir, 0755, true) && !is_dir($invoicesDir)) {
        throw new RuntimeException('Failed to create uploads/invoices directory');
    }

    // Генерируем PDF
    $generator = new InvoiceGenerator($invoice_data);
    $file_name = $invoice_number . '.pdf';
    $file_path = $invoicesDir . '/' . $file_name;
    $generator->generateInvoice()->save($file_path);

    // Сохраняем счет в базе
    $stmt = $conn->prepare("
        INSERT INTO invoices (client_id, invoice_number, amount, file_path, issue_date, status)
        VALUES (?, ?, ?, ?, CURRENT_DATE, 'pending')
    ");
    $stmt->execute([
        (int) $hosting_data['client_id'],
        $invoice_number,
        $hosting_data['price'],
        'uploads/invoices/' . $file_name,
    ]);

    echo json_encode([
        'success' => true,
        'client_id' => (int) $hosting_data['client_id'],
        'invoice_number' => $invoice_number,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('create_hosting_invoice error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to create hosting invoice'], JSON_UNESCAPED_UNICODE);
}
