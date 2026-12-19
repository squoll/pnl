<?php
require_once __DIR__ . '/config/check_auth.php';

$vendorAutoload = __DIR__ . '/vendor/autoload.php';
$fpdfPath = __DIR__ . '/fpdf/fpdf.php';

if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

if (!class_exists('FPDF')) {
    if (is_file($fpdfPath)) {
        require_once $fpdfPath;
    } else {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        exit('PDF library is not available (missing vendor/autoload.php and fpdf/fpdf.php).');
    }
}

// Создаем новый PDF документ
$pdf = new FPDF();
$pdf->AddPage();

// Устанавливаем шрифт
$pdf->SetFont('Arial', 'B', 16);

// Добавляем текст
$pdf->Cell(40, 10, 'Привет, мир! Это пример PDF-документа.');

// Закрываем и выводим PDF документ
$pdf->Output('example.pdf', 'I'); // 'I' для отображения в браузере
