<?php
/**
 * API и библиотека журнала выездов инженера (tv_engineer_visits).
 * Может подключаться через require_once или вызываться напрямую как AJAX endpoint.
 */

if (!function_exists('ensureEngineerVisitsTable')) {
    function ensureEngineerVisitsTable(PDO $conn): bool
    {
        static $checked = false;
        if ($checked) {
            return true;
        }

        try {
            $conn->exec("
                CREATE TABLE IF NOT EXISTS `tv_engineer_visits` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `client_id` INT NOT NULL,
                    `visit_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `work_done` TEXT NOT NULL,
                    `cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                    `payment_id` INT DEFAULT NULL,
                    `created_by` VARCHAR(100) DEFAULT NULL,
                    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_visit_client_date` (`client_id`, `visit_date`),
                    INDEX `idx_visit_date` (`visit_date`),
                    CONSTRAINT `fk_engineer_visit_client` FOREIGN KEY (`client_id`) REFERENCES `tv_clients`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // Одноразовый backfill из tv_clients.engineer_visit_fee, если журнал пуст
            $cnt = (int) $conn->query("SELECT COUNT(*) FROM tv_engineer_visits")->fetchColumn();
            if ($cnt === 0) {
                $cols = [];
                foreach ($conn->query("SHOW COLUMNS FROM tv_clients")->fetchAll(PDO::FETCH_ASSOC) as $col) {
                    $cols[$col['Field']] = true;
                }
                if (isset($cols['engineer_visit_fee'])) {
                    $noteSelect = isset($cols['engineer_visit_note']) ? 'engineer_visit_note' : "'' AS engineer_visit_note";
                    $dateSelect = isset($cols['created_at']) ? 'COALESCE(created_at, CONCAT(subscription_date, " 12:00:00"), NOW())' : 'NOW()';
                    $rows = $conn->query("SELECT id, engineer_visit_fee, $noteSelect, $dateSelect AS vdate FROM tv_clients WHERE engineer_visit_fee > 0")->fetchAll(PDO::FETCH_ASSOC);
                    if (!empty($rows)) {
                        $ins = $conn->prepare("INSERT INTO tv_engineer_visits (client_id, visit_date, work_done, cost, created_by) VALUES (?, ?, ?, ?, 'migration')");
                        foreach ($rows as $r) {
                            $note = trim((string) ($r['engineer_visit_note'] ?? ''));
                            if ($note === '') {
                                $note = 'Платный выезд инженера';
                            }
                            $vDate = (string) ($r['vdate'] ?? date('Y-m-d H:i:s'));
                            $ins->execute([(int) $r['id'], $vDate, $note, round((float) $r['engineer_visit_fee'], 2)]);
                        }
                    }
                }
            }

            $checked = true;
            return true;
        } catch (PDOException $e) {
            error_log('ensureEngineerVisitsTable error: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('ensureEngineerPaymentTypeColumn')) {
    function ensureEngineerPaymentTypeColumn(PDO $conn): bool
    {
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
            $cols = $conn->query("SHOW COLUMNS FROM tv_payments LIKE 'payment_type'")->fetchAll(PDO::FETCH_ASSOC);
            if (count($cols) === 0) {
                $conn->exec("ALTER TABLE tv_payments ADD COLUMN payment_type ENUM('subscription','renewal','engineer_visit') NOT NULL DEFAULT 'subscription'");
            }
            return true;
        } catch (PDOException $e) {
            error_log('ensureEngineerPaymentTypeColumn error: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('syncClientEngineerTotals')) {
    function syncClientEngineerTotals(PDO $conn, int $clientId): array
    {
        $visitCount = 0;
        $totalCost = 0.0;
        $latestWork = null;

        try {
            $stmt = $conn->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(cost), 0) AS total_cost FROM tv_engineer_visits WHERE client_id = ?");
            $stmt->execute([$clientId]);
            $agg = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($agg) {
                $visitCount = (int) $agg['cnt'];
                $totalCost = round((float) $agg['total_cost'], 2);
            }

            $stmtLatest = $conn->prepare("SELECT work_done FROM tv_engineer_visits WHERE client_id = ? ORDER BY visit_date DESC, id DESC LIMIT 1");
            $stmtLatest->execute([$clientId]);
            $latestRow = $stmtLatest->fetch(PDO::FETCH_ASSOC);
            if ($latestRow && isset($latestRow['work_done'])) {
                $latestWork = function_exists('mb_substr')
                    ? mb_substr(trim((string) $latestRow['work_done']), 0, 250, 'UTF-8')
                    : substr(trim((string) $latestRow['work_done']), 0, 250);
            }

            // Синхронизируем tv_clients.engineer_visit_fee и engineer_visit_note
            $cols = [];
            foreach ($conn->query("SHOW COLUMNS FROM tv_clients")->fetchAll(PDO::FETCH_ASSOC) as $col) {
                $cols[$col['Field']] = true;
            }
            if (isset($cols['engineer_visit_fee']) && isset($cols['engineer_visit_note'])) {
                $upd = $conn->prepare("UPDATE tv_clients SET engineer_visit_fee = ?, engineer_visit_note = ? WHERE id = ?");
                $upd->execute([$totalCost, $latestWork, $clientId]);
            } elseif (isset($cols['engineer_visit_fee'])) {
                $upd = $conn->prepare("UPDATE tv_clients SET engineer_visit_fee = ? WHERE id = ?");
                $upd->execute([$totalCost, $clientId]);
            }
        } catch (PDOException $e) {
            error_log('syncClientEngineerTotals error: ' . $e->getMessage());
        }

        return [
            'visit_count' => $visitCount,
            'total_cost' => $totalCost,
            'latest_work' => $latestWork,
        ];
    }
}

if (!function_exists('getClientEngineerVisits')) {
    function getClientEngineerVisits(PDO $conn, int $clientId): array
    {
        ensureEngineerVisitsTable($conn);
        try {
            $stmt = $conn->prepare("
                SELECT id, client_id, visit_date, work_done, cost, payment_id, created_by, created_at
                FROM tv_engineer_visits
                WHERE client_id = ?
                ORDER BY visit_date DESC, id DESC
            ");
            $stmt->execute([$clientId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            error_log('getClientEngineerVisits error: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('normalizeEngineerVisitDate')) {
    function normalizeEngineerVisitDate(?string $raw): string
    {
        $raw = trim((string) ($raw ?? ''));
        if ($raw === '') {
            return date('Y-m-d H:i:s');
        }
        $normalized = str_replace('T', ' ', $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}$/', $normalized)) {
            $normalized .= ':00';
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $normalized)) {
            $normalized .= ' ' . date('H:i:s');
        }
        $ts = strtotime($normalized);
        return $ts !== false ? date('Y-m-d H:i:s', $ts) : date('Y-m-d H:i:s');
    }
}

if (!function_exists('addEngineerVisitRecord')) {
    function addEngineerVisitRecord(PDO $conn, int $clientId, string $visitDateRaw, string $workDone, float $cost, ?string $createdBy): array
    {
        ensureEngineerVisitsTable($conn);
        $hasPaymentType = ensureEngineerPaymentTypeColumn($conn);

        $visitDate = normalizeEngineerVisitDate($visitDateRaw);
        $cost = max(0.0, round($cost, 2));
        $year = (int) date('Y', strtotime($visitDate) ?: time());

        // Проверяем, что клиент существует
        $stmtClient = $conn->prepare("SELECT id, first_name, provider_id FROM tv_clients WHERE id = ?");
        $stmtClient->execute([$clientId]);
        $clientRow = $stmtClient->fetch(PDO::FETCH_ASSOC);
        if (!$clientRow) {
            throw new RuntimeException('Client not found');
        }

        // 1. Записываем платёж в tv_payments (payment_type='engineer_visit')
        $paymentId = null;
        try {
            if ($hasPaymentType) {
                $stmtPay = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, payment_type, created_at) VALUES (?, ?, ?, 0.00, ?, 'engineer_visit', ?)");
                $stmtPay->execute([$clientId, $year, $cost, $cost, $visitDate]);
            } else {
                $stmtPay = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, created_at) VALUES (?, ?, ?, 0.00, ?, ?)");
                $stmtPay->execute([$clientId, $year, $cost, $cost, $visitDate]);
            }
            $paymentId = (int) $conn->lastInsertId();
        } catch (PDOException $ePay) {
            error_log('addEngineerVisitRecord tv_payments error: ' . $ePay->getMessage());
        }

        // 2. Записываем сам выезд в tv_engineer_visits
        $stmtIns = $conn->prepare("
            INSERT INTO tv_engineer_visits (client_id, visit_date, work_done, cost, payment_id, created_by)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmtIns->execute([$clientId, $visitDate, $workDone, $cost, $paymentId, $createdBy]);
        $visitId = (int) $conn->lastInsertId();

        // 3. Логируем событие в tv_events
        try {
            $conn->exec("CREATE TABLE IF NOT EXISTS tv_events (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(32) NOT NULL, client_id INT, provider_id INT, amount DECIMAL(10,2), months INT, metadata TEXT, user VARCHAR(64), created_at DATETIME NOT NULL, INDEX(client_id), INDEX(type), INDEX(created_at))");
            $stmtEv = $conn->prepare("INSERT INTO tv_events (type, client_id, provider_id, amount, months, metadata, user, created_at) VALUES (?, ?, ?, ?, NULL, ?, ?, ?)");
            $stmtEv->execute([
                'engineer_visit',
                $clientId,
                !empty($clientRow['provider_id']) ? (int) $clientRow['provider_id'] : null,
                $cost,
                json_encode(['visit_id' => $visitId, 'visit_date' => $visitDate, 'work_done' => $workDone], JSON_UNESCAPED_UNICODE),
                $createdBy,
                date('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $eEv) {
            error_log('addEngineerVisitRecord tv_events error: ' . $eEv->getMessage());
        }

        // 4. Синхронизируем итог на tv_clients
        $totals = syncClientEngineerTotals($conn, $clientId);

        return [
            'visit_id' => $visitId,
            'payment_id' => $paymentId,
            'visit_date' => $visitDate,
            'totals' => $totals,
        ];
    }
}

if (!function_exists('deleteEngineerVisitRecord')) {
    function deleteEngineerVisitRecord(PDO $conn, int $visitId, ?string $deletedBy): array
    {
        ensureEngineerVisitsTable($conn);

        $stmt = $conn->prepare("SELECT id, client_id, payment_id, cost, work_done FROM tv_engineer_visits WHERE id = ?");
        $stmt->execute([$visitId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$visit) {
            throw new RuntimeException('Visit not found');
        }

        $clientId = (int) $visit['client_id'];
        $paymentId = !empty($visit['payment_id']) ? (int) $visit['payment_id'] : null;

        $del = $conn->prepare("DELETE FROM tv_engineer_visits WHERE id = ?");
        $del->execute([$visitId]);

        if ($paymentId !== null && $paymentId > 0) {
            try {
                $delPay = $conn->prepare("DELETE FROM tv_payments WHERE id = ?");
                $delPay->execute([$paymentId]);
            } catch (PDOException $ePay) {
                error_log('deleteEngineerVisitRecord tv_payments error: ' . $ePay->getMessage());
            }
        }

        try {
            $stmtEv = $conn->prepare("INSERT INTO tv_events (type, client_id, provider_id, amount, months, metadata, user, created_at) VALUES (?, ?, NULL, ?, NULL, ?, ?, ?)");
            $stmtEv->execute([
                'engineer_visit_deleted',
                $clientId,
                -1 * (float) $visit['cost'],
                json_encode(['visit_id' => $visitId, 'work_done' => $visit['work_done']], JSON_UNESCAPED_UNICODE),
                $deletedBy,
                date('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $eEv) {
            error_log('deleteEngineerVisitRecord tv_events error: ' . $eEv->getMessage());
        }

        $totals = syncClientEngineerTotals($conn, $clientId);

        return [
            'client_id' => $clientId,
            'totals' => $totals,
        ];
    }
}

// Прямой HTTP AJAX endpoint
$isDirectVisitEndpoint = isset($_SERVER['SCRIPT_FILENAME']) && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME']);
if ($isDirectVisitEndpoint) {
    require_once __DIR__ . '/../includes/auth.php';

    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    if (!isLoggedIn()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Not authorized'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // Fail-closed CSRF проверка
    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ($_GET['csrf_token'] ?? ''));
    if (!isset($security) || !$security->verifyCsrfToken((string) $csrfToken)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    ensureEngineerVisitsTable($conn);

    $action = trim((string) ($_POST['action'] ?? ($_GET['action'] ?? 'list')));

    if ($action === 'list') {
        $clientId = (int) ($_GET['client_id'] ?? ($_POST['client_id'] ?? 0));
        if ($clientId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid client_id'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        try {
            $stmtC = $conn->prepare("SELECT id, first_name, phone, address FROM tv_clients WHERE id = ?");
            $stmtC->execute([$clientId]);
            $client = $stmtC->fetch(PDO::FETCH_ASSOC);
            if (!$client) {
                http_response_code(404);
                echo json_encode(['success' => false, 'error' => 'Client not found'], JSON_UNESCAPED_UNICODE);
                exit();
            }

            $visits = getClientEngineerVisits($conn, $clientId);
            $totalCost = 0.0;
            foreach ($visits as $v) {
                $totalCost += (float) ($v['cost'] ?? 0);
            }

            echo json_encode([
                'success' => true,
                'client' => $client,
                'visit_count' => count($visits),
                'total_cost' => round($totalCost, 2),
                'visits' => $visits,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (PDOException $e) {
            error_log('api/engineer_visits list error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'POST required'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $currentUser = isset($_SESSION['username']) ? (string) $_SESSION['username'] : null;

    if ($action === 'add') {
        $clientId = (int) ($_POST['client_id'] ?? 0);
        $visitDate = trim((string) ($_POST['visit_date'] ?? ''));
        $workDone = trim((string) ($_POST['work_done'] ?? ''));
        $costRaw = str_replace(',', '.', trim((string) ($_POST['cost'] ?? '0')));
        $cost = is_numeric($costRaw) ? (float) $costRaw : -1.0;

        if ($clientId <= 0 || $workDone === '' || $cost < 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Укажите клиента, выполненные работы и корректную стоимость (>= 0)'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        try {
            $res = addEngineerVisitRecord($conn, $clientId, $visitDate, $workDone, $cost, $currentUser);
            $visits = getClientEngineerVisits($conn, $clientId);

            echo json_encode([
                'success' => true,
                'visit_id' => $res['visit_id'],
                'visit_count' => $res['totals']['visit_count'],
                'total_cost' => $res['totals']['total_cost'],
                'visits' => $visits,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (RuntimeException $re) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => $re->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            error_log('api/engineer_visits add error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    if ($action === 'delete') {
        $visitId = (int) ($_POST['visit_id'] ?? ($_POST['id'] ?? 0));
        if ($visitId <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'Invalid visit_id'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        try {
            $res = deleteEngineerVisitRecord($conn, $visitId, $currentUser);
            $visits = getClientEngineerVisits($conn, $res['client_id']);

            echo json_encode([
                'success' => true,
                'client_id' => $res['client_id'],
                'visit_count' => $res['totals']['visit_count'],
                'total_cost' => $res['totals']['total_cost'],
                'visits' => $visits,
            ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (RuntimeException $re) {
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => $re->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            error_log('api/engineer_visits delete error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Database error'], JSON_UNESCAPED_UNICODE);
        }
        exit();
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Unknown action'], JSON_UNESCAPED_UNICODE);
    exit();
}
