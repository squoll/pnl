<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/i18n.php';
requireAuth();

header('Content-Type: application/json; charset=utf-8');

$template_file = __DIR__ . '/../config/sms_template.txt';
$default_template = (string) t('sms_default_template');

$loaded = is_file($template_file) ? @file_get_contents($template_file) : false;
$template = ($loaded !== false) ? $loaded : $default_template;

if (isset($_GET['name'])) {
    $template = str_replace('{NAME}', (string) $_GET['name'], $template);
}
if (isset($_GET['phone'])) {
    $template = str_replace('{PHONE}', (string) $_GET['phone'], $template);
}
if (isset($_GET['days'])) {
    $template = str_replace('{DAYS}', (string) $_GET['days'], $template);
}

echo json_encode([
    'success'  => true,
    'template' => $template,
], JSON_UNESCAPED_UNICODE);
