<?php
// api/download_backup.php - Экспорт актуальной резервной копии базы данных (POST + CSRF)
require_once __DIR__ . '/../includes/auth.php';
requireAuth();
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/i18n.php';

// Разрешаем только POST (токен в GET URL запрещен, чтобы не попадать в логи и историю браузера)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    header('Content-Type: text/plain; charset=utf-8');
    exit('Method Not Allowed. Use POST with CSRF token.');
}

$token = (string) ($_POST['csrf_token'] ?? '');
if (!$security->verifyCsrfToken($token)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    $security->logSecurityEvent('csrf_attack', $security->getClientIp(), $_SESSION['username'] ?? null, 'Invalid CSRF token on backup download', 'high');
    exit(t('invalid_csrf_token') ?? 'Invalid CSRF token');
}

@set_time_limit(300);
@ini_set('memory_limit', '256M');

try {
    $filename = 'iptv_backup_' . date('Y-m-d_H-i-s') . '.sql';

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: private, no-cache, no-store, must-revalidate');
    header('Pragma: no-cache');
    header('Expires: 0');

    if (ob_get_level()) {
        ob_end_clean();
    }

    echo "-- ========================================================\n";
    echo "-- IPTV Dashboard Database Backup\n";
    echo "-- Generated: " . date('Y-m-d H:i:s') . "\n";
    echo "-- User: " . preg_replace('/[\r\n]/', '', (string) ($_SESSION['username'] ?? 'admin')) . "\n";
    echo "-- PHP Version: " . PHP_VERSION . "\n";
    echo "-- ========================================================\n\n";

    echo "SET NAMES utf8mb4;\n";
    echo "SET FOREIGN_KEY_CHECKS = 0;\n";
    echo "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n";
    echo "SET AUTOCOMMIT = 0;\n";
    echo "START TRANSACTION;\n\n";

    $tables = [];
    $stmt = $conn->query("SHOW FULL TABLES WHERE Table_Type = 'BASE TABLE'");
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        $tables[] = $row[0];
    }

    foreach ($tables as $table) {
        $escapedTable = str_replace('`', '``', (string) $table);

        echo "-- --------------------------------------------------------\n";
        echo "-- Table structure for table `{$escapedTable}`\n";
        echo "-- --------------------------------------------------------\n";
        echo "DROP TABLE IF EXISTS `{$escapedTable}`;\n";

        $createRow = $conn->query("SHOW CREATE TABLE `{$escapedTable}`")->fetch(PDO::FETCH_NUM);
        if ($createRow && isset($createRow[1])) {
            echo $createRow[1] . ";\n\n";
        }

        echo "-- Dumping data for table `{$escapedTable}`\n";
        $dataStmt = $conn->query("SELECT * FROM `{$escapedTable}`");
        $rowCount = 0;

        while ($row = $dataStmt->fetch(PDO::FETCH_ASSOC)) {
            $keys = array_map(function ($col) {
                return '`' . str_replace('`', '``', (string) $col) . '`';
            }, array_keys($row));

            $values = array_map(function ($val) use ($conn) {
                if ($val === null) {
                    return 'NULL';
                }
                return $conn->quote((string) $val);
            }, array_values($row));

            echo "INSERT INTO `{$escapedTable}` (" . implode(', ', $keys) . ") VALUES (" . implode(', ', $values) . ");\n";
            $rowCount++;
        }

        echo "-- Total rows in `{$escapedTable}`: {$rowCount}\n\n";
    }

    echo "COMMIT;\n";
    echo "SET FOREIGN_KEY_CHECKS = 1;\n";
    echo "-- Backup completed successfully at " . date('Y-m-d H:i:s') . "\n";

    $security->logSecurityEvent(
        'backup_downloaded',
        $security->getClientIp(),
        $_SESSION['username'] ?? 'admin',
        'Full database backup downloaded: ' . $filename,
        'low'
    );

    exit();
} catch (Throwable $e) {
    error_log('Database backup error: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "-- ERROR: Database backup failed. Check server error logs.\n";
    echo "ROLLBACK;\n";
    echo "SET FOREIGN_KEY_CHECKS = 1;\n";
    exit();
}
