<?php
// tv_clients.php - управление клиентами
include_once '../includes/auth.php';
require_once '../includes/i18n.php';
require_once '../api/geocode.php';
require_once '../api/engineer_visits.php';

if (!isLoggedIn()) {
    header('Location: ../login.php');
    exit();
}

$csrf_token = $security->generateCsrfToken();

function tvClientsTr(string $key, string $fallback): string
{
    $val = t($key);
    return ($val !== $key) ? $val : $fallback;
}

/**
 * Безопасная проверка и авто-миграция новых колонок tv_clients и tv_payments.
 */
function ensureTvClientsSchema(PDO $conn): array
{
    $caps = [
        'notes'               => false,
        'latitude'            => false,
        'longitude'           => false,
        'engineer_visit_fee'  => false,
        'engineer_visit_note' => false,
        'payment_type'        => false,
    ];

    $clientCols = [
        'notes'               => "ALTER TABLE tv_clients ADD COLUMN notes TEXT",
        'latitude'            => "ALTER TABLE tv_clients ADD COLUMN latitude DECIMAL(10,8) DEFAULT NULL",
        'longitude'           => "ALTER TABLE tv_clients ADD COLUMN longitude DECIMAL(11,8) DEFAULT NULL",
        'engineer_visit_fee'  => "ALTER TABLE tv_clients ADD COLUMN engineer_visit_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        'engineer_visit_note' => "ALTER TABLE tv_clients ADD COLUMN engineer_visit_note VARCHAR(255) DEFAULT NULL",
    ];

    try {
        $existing = [];
        foreach ($conn->query("SHOW COLUMNS FROM tv_clients")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $existing[$col['Field']] = true;
        }
        foreach ($clientCols as $name => $sql) {
            if (isset($existing[$name])) {
                $caps[$name] = true;
                continue;
            }
            try {
                $conn->exec($sql);
                $caps[$name] = true;
            } catch (PDOException $e) {
                $caps[$name] = false;
            }
        }
    } catch (PDOException $e) {
        error_log('tv_clients schema check error: ' . $e->getMessage());
    }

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
        $pCols = [];
        foreach ($conn->query("SHOW COLUMNS FROM tv_payments")->fetchAll(PDO::FETCH_ASSOC) as $col) {
            $pCols[$col['Field']] = true;
        }
        if (isset($pCols['payment_type'])) {
            $caps['payment_type'] = true;
        } else {
            try {
                $conn->exec("ALTER TABLE tv_payments ADD COLUMN payment_type ENUM('subscription','renewal','engineer_visit') NOT NULL DEFAULT 'subscription'");
                $caps['payment_type'] = true;
            } catch (PDOException $e) {
                $caps['payment_type'] = false;
            }
        }
    } catch (PDOException $e) {
        error_log('tv_clients tv_payments check error: ' . $e->getMessage());
    }

    return $caps;
}

function recordTvPayment(PDO $conn, bool $hasPaymentType, int $clientId, int $year, float $paid, float $cost, float $earned, string $type, string $createdAt): void
{
    try {
        if ($hasPaymentType) {
            $stmt = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, payment_type, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$clientId, $year, $paid, $cost, $earned, $type, $createdAt]);
        } else {
            $stmt = $conn->prepare("INSERT INTO tv_payments (client_id, year, paid, provider_cost, earned, created_at) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$clientId, $year, $paid, $cost, $earned, $createdAt]);
        }
    } catch (PDOException $e) {
        error_log('recordTvPayment error: ' . $e->getMessage());
    }
}

$schemaCaps = ensureTvClientsSchema($conn);
$hasVisitsTable = ensureEngineerVisitsTable($conn);

$error = null;
$success = null;

// Получаем провайдеров для выпадающего списка
$providers = [];
try {
    $providers = $conn->query("SELECT id, operator FROM tv_providers ORDER BY operator")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('tv_clients load providers error: ' . $e->getMessage());
    $error = t('error_loading_providers');
}

// Обработка POST-запросов (ДО выборки списка, чтобы таблица и метрики сразу были актуальны)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$security->verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        $error = t('invalid_csrf_token');
    } else {
        $lang = isset($_SESSION['lang']) && is_string($_SESSION['lang']) ? $_SESSION['lang'] : 'ru';
        $currentUser = isset($_SESSION['username']) ? (string) $_SESSION['username'] : null;

        // 1. Добавление клиента
        if (isset($_POST['add_client'])) {
            $first_name = trim((string) ($_POST['first_name'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $address = trim((string) ($_POST['address'] ?? ''));
            [$latitude, $longitude] = iptvSanitizeLatLngPair($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
            $provider_id = (int) ($_POST['provider_id'] ?? 0);
            $subscription_date = trim((string) ($_POST['subscription_date'] ?? date('Y-m-d')));
            $months = max(1, (int) ($_POST['months'] ?? 12));
            $login = trim((string) ($_POST['login'] ?? ''));
            $password = trim((string) ($_POST['password'] ?? ''));
            $device_count = max(1, (int) ($_POST['device_count'] ?? 1));
            $viewing_program = trim((string) ($_POST['viewing_program'] ?? ''));
            $paid = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['paid'] ?? '0')), 2));
            $provider_cost = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['provider_cost'] ?? '0')), 2));
            $earned = round($paid - $provider_cost, 2);
            $engineer_visit_fee = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['engineer_visit_fee'] ?? '0')), 2));
            $engineer_visit_note = trim((string) ($_POST['engineer_visit_note'] ?? ''));
            $notes = trim((string) ($_POST['notes'] ?? ''));

            if ($first_name === '' || $phone === '') {
                $error = t('name_phone_required');
            } else {
                // Серверный fallback-геокодер если адрес указан без выбора подсказки
                if ($address !== '' && ($latitude === null || $longitude === null)) {
                    $fallbackMatch = iptvGeocodeBestMatch($address, '', $lang);
                    if ($fallbackMatch !== null) {
                        [$latitude, $longitude] = iptvSanitizeLatLngPair($fallbackMatch['lat'] ?? null, $fallbackMatch['lng'] ?? null);
                    }
                }

                try {
                    $fields = ['first_name', 'phone', 'address', 'provider_id', 'subscription_date', 'months', 'login', 'password', 'device_count', 'viewing_program', 'paid', 'provider_cost', 'earned'];
                    $values = [$first_name, $phone, $address, $provider_id ?: null, $subscription_date, $months, $login, $password, $device_count, $viewing_program, $paid, $provider_cost, $earned];

                    if ($schemaCaps['latitude'] && $schemaCaps['longitude']) {
                        $fields[] = 'latitude';
                        $fields[] = 'longitude';
                        $values[] = $latitude;
                        $values[] = $longitude;
                    }
                    if ($schemaCaps['notes']) {
                        $fields[] = 'notes';
                        $values[] = $notes;
                    }
                    if ($schemaCaps['engineer_visit_fee']) {
                        $fields[] = 'engineer_visit_fee';
                        $values[] = $engineer_visit_fee;
                    }
                    if ($schemaCaps['engineer_visit_note']) {
                        $fields[] = 'engineer_visit_note';
                        $values[] = $engineer_visit_note !== '' ? $engineer_visit_note : null;
                    }

                    $placeholders = implode(', ', array_fill(0, count($fields), '?'));
                    $stmt = $conn->prepare("INSERT INTO tv_clients (" . implode(', ', $fields) . ") VALUES ($placeholders)");
                    $stmt->execute($values);
                    $clientId = (int) $conn->lastInsertId();

                    $subYear = (int) date('Y', strtotime($subscription_date) ?: time());
                    if ($paid > 0 || $provider_cost > 0 || $earned != 0) {
                        recordTvPayment($conn, $schemaCaps['payment_type'], $clientId, $subYear, $paid, $provider_cost, $earned, 'subscription', $subscription_date . ' 00:00:00');
                    }
                    if ($engineer_visit_fee > 0) {
                        if ($hasVisitsTable) {
                            try {
                                addEngineerVisitRecord($conn, $clientId, date('Y-m-d H:i:s'), $engineer_visit_note !== '' ? $engineer_visit_note : 'Платный выезд инженера', $engineer_visit_fee, $currentUser);
                            } catch (Exception $eV) {
                                error_log('tv_clients inline add visit error: ' . $eV->getMessage());
                            }
                        } else {
                            recordTvPayment($conn, $schemaCaps['payment_type'], $clientId, $subYear, $engineer_visit_fee, 0.00, $engineer_visit_fee, 'engineer_visit', date('Y-m-d H:i:s'));
                        }
                    }

                    try {
                        $conn->exec("CREATE TABLE IF NOT EXISTS tv_events (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(32) NOT NULL, client_id INT, provider_id INT, amount DECIMAL(10,2), months INT, metadata TEXT, user VARCHAR(64), created_at DATETIME NOT NULL, INDEX(client_id), INDEX(type), INDEX(created_at))");
                        $stmtEv = $conn->prepare("INSERT INTO tv_events (type, client_id, provider_id, amount, months, metadata, user, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                        $nowStr = date('Y-m-d H:i:s');
                        $stmtEv->execute(['client_created', $clientId, $provider_id ?: null, null, $months, json_encode(['phone' => $phone, 'address' => $address], JSON_UNESCAPED_UNICODE), $currentUser, $nowStr]);
                        if ($paid > 0 || $provider_cost > 0 || $earned != 0) {
                            $stmtEv->execute(['payment_recorded', $clientId, $provider_id ?: null, $earned, null, json_encode(['paid' => $paid, 'provider_cost' => $provider_cost], JSON_UNESCAPED_UNICODE), $currentUser, $nowStr]);
                        }
                        if ($engineer_visit_fee > 0) {
                            $stmtEv->execute(['engineer_visit', $clientId, $provider_id ?: null, $engineer_visit_fee, null, json_encode(['engineer_visit_fee' => $engineer_visit_fee, 'note' => $engineer_visit_note], JSON_UNESCAPED_UNICODE), $currentUser, $nowStr]);
                        }
                    } catch (PDOException $eEv) {
                        error_log('tv_clients event error: ' . $eEv->getMessage());
                    }

                    $success = t('client_added_success');
                } catch (PDOException $e) {
                    error_log('tv_clients add error: ' . $e->getMessage());
                    $error = t('error_add_client');
                }
            }
        }

        // 2. Обновление клиента
        if (isset($_POST['update_client'])) {
            $client_id = (int) ($_POST['client_id'] ?? 0);
            $first_name = trim((string) ($_POST['first_name'] ?? ''));
            $phone = trim((string) ($_POST['phone'] ?? ''));
            $address = trim((string) ($_POST['address'] ?? ''));
            [$latitude, $longitude] = iptvSanitizeLatLngPair($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
            $provider_id = (int) ($_POST['provider_id'] ?? 0);
            $subscription_date = trim((string) ($_POST['subscription_date'] ?? date('Y-m-d')));
            $months = max(1, (int) ($_POST['months'] ?? 12));
            $login = trim((string) ($_POST['login'] ?? ''));
            $password = trim((string) ($_POST['password'] ?? ''));
            $device_count = max(1, (int) ($_POST['device_count'] ?? 1));
            $viewing_program = trim((string) ($_POST['viewing_program'] ?? ''));
            $paid = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['paid'] ?? '0')), 2));
            $provider_cost = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['provider_cost'] ?? '0')), 2));
            $earned = round($paid - $provider_cost, 2);
            $engineer_visit_fee = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['engineer_visit_fee'] ?? '0')), 2));
            $engineer_visit_note = trim((string) ($_POST['engineer_visit_note'] ?? ''));
            $notes = trim((string) ($_POST['notes'] ?? ''));

            if ($client_id <= 0 || $first_name === '' || $phone === '') {
                $error = t('name_phone_required');
            } else {
                try {
                    $selCols = 'address, paid, provider_cost, earned' . ($schemaCaps['engineer_visit_fee'] ? ', engineer_visit_fee' : '');
                    $stmtOld = $conn->prepare("SELECT $selCols FROM tv_clients WHERE id = ?");
                    $stmtOld->execute([$client_id]);
                    $old_client = $stmtOld->fetch(PDO::FETCH_ASSOC);

                    // Серверный fallback-геокодер если адрес указан, а координаты пустые
                    if ($address !== '' && ($latitude === null || $longitude === null)) {
                        $fallbackMatch = iptvGeocodeBestMatch($address, '', $lang);
                        if ($fallbackMatch !== null) {
                            [$latitude, $longitude] = iptvSanitizeLatLngPair($fallbackMatch['lat'] ?? null, $fallbackMatch['lng'] ?? null);
                        }
                    }

                    $sets = [
                        'first_name = ?', 'phone = ?', 'address = ?', 'provider_id = ?',
                        'subscription_date = ?', 'months = ?', 'login = ?', 'password = ?',
                        'device_count = ?', 'viewing_program = ?', 'paid = ?', 'provider_cost = ?', 'earned = ?'
                    ];
                    $values = [
                        $first_name, $phone, $address, $provider_id ?: null,
                        $subscription_date, $months, $login, $password,
                        $device_count, $viewing_program, $paid, $provider_cost, $earned
                    ];

                    if ($schemaCaps['latitude'] && $schemaCaps['longitude']) {
                        $sets[] = 'latitude = ?';
                        $sets[] = 'longitude = ?';
                        $values[] = $latitude;
                        $values[] = $longitude;
                    }
                    if ($schemaCaps['notes']) {
                        $sets[] = 'notes = ?';
                        $values[] = $notes;
                    }
                    if ($schemaCaps['engineer_visit_fee']) {
                        $sets[] = 'engineer_visit_fee = ?';
                        $values[] = $engineer_visit_fee;
                    }
                    if ($schemaCaps['engineer_visit_note']) {
                        $sets[] = 'engineer_visit_note = ?';
                        $values[] = $engineer_visit_note !== '' ? $engineer_visit_note : null;
                    }

                    $values[] = $client_id;
                    $stmt = $conn->prepare("UPDATE tv_clients SET " . implode(', ', $sets) . " WHERE id = ?");
                    $stmt->execute($values);

                    if ($old_client) {
                        $oldPaid = (float) ($old_client['paid'] ?? 0);
                        $oldCost = (float) ($old_client['provider_cost'] ?? 0);
                        $oldEarned = (float) ($old_client['earned'] ?? 0);

                        if ($oldPaid != $paid || $oldCost != $provider_cost) {
                            $diffPaid = round($paid - $oldPaid, 2);
                            $diffCost = round($provider_cost - $oldCost, 2);
                            $diffEarned = round($earned - $oldEarned, 2);
                            if ($diffPaid != 0.0 || $diffCost != 0.0) {
                                recordTvPayment($conn, $schemaCaps['payment_type'], $client_id, (int) date('Y'), $diffPaid, $diffCost, $diffEarned, 'subscription', date('Y-m-d H:i:s'));
                                try {
                                    $stmtEv = $conn->prepare("INSERT INTO tv_events (type, client_id, provider_id, amount, months, metadata, user, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                                    $stmtEv->execute(['payment_updated', $client_id, $provider_id ?: null, $diffEarned, null, json_encode(['paid' => $diffPaid, 'provider_cost' => $diffCost], JSON_UNESCAPED_UNICODE), $currentUser, date('Y-m-d H:i:s')]);
                                } catch (PDOException $eEv) {
                                }
                            }
                        }

                        if ($schemaCaps['engineer_visit_fee']) {
                            $oldFee = (float) ($old_client['engineer_visit_fee'] ?? 0);
                            $feeDiff = round($engineer_visit_fee - $oldFee, 2);
                            if ($feeDiff != 0.0) {
                                recordTvPayment($conn, $schemaCaps['payment_type'], $client_id, (int) date('Y'), $feeDiff, 0.00, $feeDiff, 'engineer_visit', date('Y-m-d H:i:s'));
                                try {
                                    $stmtEv = $conn->prepare("INSERT INTO tv_events (type, client_id, provider_id, amount, months, metadata, user, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                                    $stmtEv->execute(['engineer_visit', $client_id, $provider_id ?: null, $feeDiff, null, json_encode(['old_fee' => $oldFee, 'new_fee' => $engineer_visit_fee, 'note' => $engineer_visit_note], JSON_UNESCAPED_UNICODE), $currentUser, date('Y-m-d H:i:s')]);
                                } catch (PDOException $eEv) {
                                }
                            }
                        }
                    }

                    $success = t('client_updated_success');
                } catch (PDOException $e) {
                    error_log('tv_clients update error: ' . $e->getMessage());
                    $error = t('error_update_client');
                }
            }
        }

        // 3. Продление подписки
        if (isset($_POST['extend_subscription'])) {
            $client_id = (int) ($_POST['client_id'] ?? 0);
            $months_to_add = max(1, (int) ($_POST['months_to_add'] ?? 1));
            $renewal_paid = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['renewal_paid'] ?? '0')), 2));
            $renewal_provider_cost = max(0.0, round((float) str_replace(',', '.', (string) ($_POST['renewal_provider_cost'] ?? '0')), 2));
            $renewal_earned = round($renewal_paid - $renewal_provider_cost, 2);

            if ($client_id > 0) {
                try {
                    $stmt = $conn->prepare("SELECT months, paid, provider_cost, earned FROM tv_clients WHERE id = ?");
                    $stmt->execute([$client_id]);
                    $clientRow = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($clientRow) {
                        $new_months = (int) $clientRow['months'] + $months_to_add;
                        $new_paid = round((float) $clientRow['paid'] + $renewal_paid, 2);
                        $new_cost = round((float) $clientRow['provider_cost'] + $renewal_provider_cost, 2);
                        $new_earned = round((float) $clientRow['earned'] + $renewal_earned, 2);

                        $stmt = $conn->prepare("UPDATE tv_clients SET months = ?, paid = ?, provider_cost = ?, earned = ? WHERE id = ?");
                        $stmt->execute([$new_months, $new_paid, $new_cost, $new_earned, $client_id]);

                        recordTvPayment($conn, $schemaCaps['payment_type'], $client_id, (int) date('Y'), $renewal_paid, $renewal_provider_cost, $renewal_earned, 'renewal', date('Y-m-d H:i:s'));

                        try {
                            $stmtEv = $conn->prepare("INSERT INTO tv_events (type, client_id, provider_id, amount, months, metadata, user, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                            $nowStr = date('Y-m-d H:i:s');
                            $stmtEv->execute(['subscription_extended', $client_id, null, null, $months_to_add, json_encode(['paid' => $renewal_paid, 'provider_cost' => $renewal_provider_cost], JSON_UNESCAPED_UNICODE), $currentUser, $nowStr]);
                            if ($renewal_paid > 0 || $renewal_provider_cost > 0) {
                                $stmtEv->execute(['payment_recorded', $client_id, null, $renewal_earned, null, json_encode(['paid' => $renewal_paid, 'provider_cost' => $renewal_provider_cost, 'payment_type' => 'renewal'], JSON_UNESCAPED_UNICODE), $currentUser, $nowStr]);
                            }
                        } catch (PDOException $eEv) {
                        }

                        $success = t('subscription_extended_success');
                    }
                } catch (PDOException $e) {
                    error_log('tv_clients extend error: ' . $e->getMessage());
                    $error = t('error_extend_subscription');
                }
            }
        }

        // 4. Удаление клиента
        if (isset($_POST['delete_client'])) {
            $client_id = (int) ($_POST['client_id'] ?? 0);
            if ($client_id > 0) {
                try {
                    $stmt = $conn->prepare("DELETE FROM tv_clients WHERE id = ?");
                    $stmt->execute([$client_id]);
                    $success = t('delete_success');
                } catch (PDOException $e) {
                    error_log('tv_clients delete error: ' . $e->getMessage());
                    $error = t('error_delete_client');
                }
            }
        }
    }
}

// Сводные KPI по ВСЕМ клиентам (отдельно подписки и отдельно платные выезды инженера)
$summary = [
    'total_clients'        => 0,
    'mapped_clients'       => 0,
    'subscription_paid'    => 0.0,
    'subscription_earned'  => 0.0,
    'engineer_visit_total' => 0.0,
    'engineer_visit_count' => 0,
];
try {
    $feeExpr = $schemaCaps['engineer_visit_fee'] ? 'COALESCE(SUM(engineer_visit_fee), 0)' : '0';
    $feeCntExpr = $schemaCaps['engineer_visit_fee'] ? 'COALESCE(SUM(CASE WHEN engineer_visit_fee > 0 THEN 1 ELSE 0 END), 0)' : '0';
    $mapExpr = ($schemaCaps['latitude'] && $schemaCaps['longitude'])
        ? 'COALESCE(SUM(CASE WHEN latitude IS NOT NULL AND longitude IS NOT NULL AND NOT (latitude = 0 AND longitude = 0) THEN 1 ELSE 0 END), 0)'
        : '0';

    $row = $conn->query("
        SELECT
            COUNT(*) AS total_clients,
            $mapExpr AS mapped_clients,
            COALESCE(SUM(paid), 0) AS subscription_paid,
            COALESCE(SUM(earned), 0) AS subscription_earned,
            $feeExpr AS engineer_visit_total,
            $feeCntExpr AS engineer_visit_count
        FROM tv_clients
    ")->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $summary['total_clients'] = (int) $row['total_clients'];
        $summary['mapped_clients'] = (int) $row['mapped_clients'];
        $summary['subscription_paid'] = (float) $row['subscription_paid'];
        $summary['subscription_earned'] = (float) $row['subscription_earned'];
        $summary['engineer_visit_total'] = (float) $row['engineer_visit_total'];
        $summary['engineer_visit_count'] = (int) $row['engineer_visit_count'];
    }
    if ($hasVisitsTable) {
        $vRow = $conn->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(cost), 0) AS total_cost FROM tv_engineer_visits")->fetch(PDO::FETCH_ASSOC);
        if ($vRow && ((int) $vRow['cnt'] > 0 || $summary['engineer_visit_total'] == 0.0)) {
            $summary['engineer_visit_count'] = (int) $vRow['cnt'];
            $summary['engineer_visit_total'] = (float) $vRow['total_cost'];
        }
    }
} catch (PDOException $e) {
    error_log('tv_clients summary error: ' . $e->getMessage());
}

// Статистика выездов по каждому клиенту (кол-во выездов и общая сумма)
$visitsByClient = [];
if ($hasVisitsTable) {
    try {
        foreach ($conn->query("SELECT client_id, COUNT(*) AS cnt, COALESCE(SUM(cost), 0) AS total_cost FROM tv_engineer_visits GROUP BY client_id")->fetchAll(PDO::FETCH_ASSOC) as $vr) {
            $visitsByClient[(int) $vr['client_id']] = [
                'count' => (int) $vr['cnt'],
                'total' => (float) $vr['total_cost'],
            ];
        }
    } catch (PDOException $e) {
        error_log('tv_clients visitsByClient error: ' . $e->getMessage());
    }
}

// Поиск, фильтр и сортировка
$clients = [];
$search = trim((string) ($_GET['search'] ?? ''));
$only_visits = isset($_GET['only_visits']) && $_GET['only_visits'] === '1';
$sort_by = (string) ($_GET['sort'] ?? 'subscription_date');
$sort_order = strtoupper((string) ($_GET['order'] ?? 'DESC'));

$allowed_sort = ['subscription_date', 'months', 'first_name', 'status'];
if ($schemaCaps['engineer_visit_fee']) {
    $allowed_sort[] = 'engineer_visit_fee';
}
if (!in_array($sort_by, $allowed_sort, true)) {
    $sort_by = 'subscription_date';
}
if (!in_array($sort_order, ['ASC', 'DESC'], true)) {
    $sort_order = 'DESC';
}

try {
    $sql = "SELECT c.*, p.operator FROM tv_clients c LEFT JOIN tv_providers p ON c.provider_id = p.id";
    $where = [];
    $params = [];

    if ($search !== '') {
        $digits = preg_replace('/\D+/', '', $search);
        $conds = [
            "LOWER(c.first_name) LIKE LOWER(?)",
            "LOWER(c.address) LIKE LOWER(?)",
            "LOWER(c.login) LIKE LOWER(?)",
        ];
        array_push($params, "%$search%", "%$search%", "%$search%");
        if ($schemaCaps['notes']) {
            $conds[] = "LOWER(c.notes) LIKE LOWER(?)";
            $params[] = "%$search%";
        }
        if ($schemaCaps['engineer_visit_note']) {
            $conds[] = "LOWER(c.engineer_visit_note) LIKE LOWER(?)";
            $params[] = "%$search%";
        }
        if ($digits !== '') {
            $conds[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(c.phone,' ',''),'-',''),'+',''),'(',')'),')','') LIKE ?";
            $params[] = "%$digits%";
        }
        $where[] = '(' . implode(' OR ', $conds) . ')';
    }

    if ($only_visits && $schemaCaps['engineer_visit_fee']) {
        $where[] = "c.engineer_visit_fee > 0";
    }

    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }

    if ($sort_by === 'status') {
        $sql .= " ORDER BY DATE_ADD(c.subscription_date, INTERVAL c.months MONTH) " . $sort_order;
    } else {
        $sql .= " ORDER BY c." . $sort_by . " " . $sort_order;
    }

    if (!empty($params)) {
        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
    } else {
        $stmt = $conn->query($sql);
    }
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('tv_clients list error: ' . $e->getMessage());
    $error = t('error_loading_clients');
}

// Экспорт CSV (включая платный выезд инженера и примечание)
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="clients_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    $escapeCsv = static function ($val): string {
        if ($val === null) {
            return '';
        }
        $str = (string) $val;
        if (preg_match('/^[=+\-@\t\r]/', $str)) {
            return "'" . $str;
        }
        return $str;
    };

    fputcsv($out, [
        t('name'), t('phone'), t('address'), t('provider'), t('subscription_date'), t('months'),
        t('login_label'), t('password_label'), t('devices'), t('viewing_program_label'),
        t('paid_eur_short'), t('provider_cost_eur_short'), t('my_earned_eur_short'),
        tvClientsTr('engineer_visit_fee_short', 'Выезд инженера (€)'),
        tvClientsTr('engineer_visit_note', 'Комментарий к выезду'),
    ]);
    foreach ($clients as $c) {
        fputcsv($out, [
            $escapeCsv($c['first_name'] ?? ''),
            $escapeCsv($c['phone'] ?? ''),
            $escapeCsv($c['address'] ?? ''),
            $escapeCsv($c['operator'] ?? ''),
            $escapeCsv($c['subscription_date'] ?? ''),
            (int) ($c['months'] ?? 0),
            $escapeCsv($c['login'] ?? ''),
            $escapeCsv($c['password'] ?? ''),
            (int) ($c['device_count'] ?? 1),
            $escapeCsv($c['viewing_program'] ?? ''),
            number_format((float) ($c['paid'] ?? 0), 2, '.', ''),
            number_format((float) ($c['provider_cost'] ?? 0), 2, '.', ''),
            number_format((float) ($c['earned'] ?? 0), 2, '.', ''),
            number_format((float) ($c['engineer_visit_fee'] ?? 0), 2, '.', ''),
            $escapeCsv($c['engineer_visit_note'] ?? ''),
        ]);
    }
    fclose($out);
    exit();
}

$filterQuerySuffix = ($search !== '' ? '&search=' . urlencode($search) : '') . ($only_visits ? '&only_visits=1' : '');
?>

<?php include '../includes/header.php'; ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
<style>
    .tvc-page { color: var(--text-primary, #F8FAFC); }
    .tvc-hero {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.20);
        border-radius: 16px;
        padding: 18px 22px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .tvc-title-gold {
        background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
        -webkit-background-clip: text;
        background-clip: text;
        color: transparent;
    }
    .tvc-kpi-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 16px;
        margin-bottom: 20px;
    }
    .tvc-kpi-card {
        position: relative;
        overflow: hidden;
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.20);
        border-radius: 16px;
        padding: 18px 20px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        transition: transform 0.2s ease, background-color 0.2s ease;
    }
    .tvc-kpi-card:hover { transform: translateY(-2px); background: rgba(20, 36, 52, 0.86); }
    .tvc-kpi-card::before {
        content: "";
        position: absolute;
        top: 0; left: 0; right: 0;
        height: 3px;
        background: linear-gradient(90deg, #3B82F6, rgba(45, 212, 191, 0.4));
    }
    .tvc-kpi-card--teal::before { background: linear-gradient(90deg, #2DD4BF, #14B8A6); }
    .tvc-kpi-card--teal { border-color: rgba(45, 212, 191, 0.24); }
    .tvc-kpi-card--gold {
        background: linear-gradient(135deg, rgba(212, 175, 106, 0.17) 0%, rgba(16, 29, 43, 0.84) 100%);
        border-color: rgba(212, 175, 106, 0.38);
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.42), 0 0 24px rgba(212, 175, 106, 0.12);
    }
    .tvc-kpi-card--gold::before { background: linear-gradient(90deg, #D4AF6A, #E7C98A); }
    .tvc-kpi-label {
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: var(--text-secondary, #94A3B8);
        margin-bottom: 8px;
    }
    .tvc-kpi-card--gold .tvc-kpi-label { color: #E7C98A; }
    .tvc-kpi-value {
        font-size: 26px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: #F8FAFC;
        line-height: 1.2;
    }
    .tvc-kpi-card--teal .tvc-kpi-value { color: #2DD4BF; }
    .tvc-kpi-card--gold .tvc-kpi-value { color: #E7C98A; text-shadow: 0 0 18px rgba(212, 175, 106, 0.24); }
    .tvc-kpi-sub { font-size: 12px; color: #64748B; margin-top: 6px; }
    .tvc-kpi-card--gold .tvc-kpi-sub { color: rgba(231, 201, 138, 0.80); }
    .tvc-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.18);
        border-radius: 16px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        margin-bottom: 20px;
    }
    .tvc-glass-card .card-header {
        background: rgba(8, 16, 26, 0.62);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px 16px 0 0;
        color: #F8FAFC;
        padding: 14px 18px;
    }
    .tvc-glass-card .card-body { padding: 18px; }
    .accordiontv {
        background: linear-gradient(90deg, rgba(45, 212, 191, 0.22) 0%, rgba(56, 189, 248, 0.14) 100%);
        color: #F8FAFC;
        cursor: pointer;
        padding: 13px 18px;
        border: 1px solid rgba(94, 234, 212, 0.38);
        text-align: left;
        font-weight: 600;
        width: 100%;
        border-radius: 14px;
        margin-bottom: 12px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        box-shadow: 0 6px 20px rgba(45, 212, 191, 0.12);
        transition: all 0.2s ease;
    }
    .accordiontv:hover {
        background: linear-gradient(90deg, rgba(45, 212, 191, 0.30) 0%, rgba(56, 189, 248, 0.20) 100%);
        border-color: rgba(94, 234, 212, 0.60);
    }
    .tvc-panel {
        padding: 20px;
        display: none;
        background: var(--bg-card, rgba(16, 29, 43, 0.78));
        backdrop-filter: blur(18px);
        border: 1px solid rgba(255, 255, 255, 0.10);
        border-radius: 16px;
        margin-bottom: 20px;
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.42);
    }
    .tvc-panel.open { display: block; }
    .tvc-page .form-control,
    .tvc-page .form-select,
    .tvc-modal .form-control,
    .tvc-modal .form-select {
        background-color: var(--bg-input, rgba(8, 16, 26, 0.80));
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 11px;
        color: #F8FAFC;
        color-scheme: dark;
    }
    .tvc-page .form-control:focus,
    .tvc-page .form-select:focus,
    .tvc-modal .form-control:focus,
    .tvc-modal .form-select:focus {
        background-color: rgba(8, 16, 26, 0.94);
        border-color: #2DD4BF;
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        color: #F8FAFC;
    }
    .tvc-page .form-select option,
    .tvc-modal .form-select option { background: #0A141E; color: #F8FAFC; }
    .tvc-page label, .tvc-modal label { color: #94A3B8; font-size: 13px; font-weight: 600; }
    .tvc-engineer-subbox {
        background: linear-gradient(135deg, rgba(212, 175, 106, 0.12) 0%, rgba(16, 29, 43, 0.65) 100%);
        border: 1px solid rgba(212, 175, 106, 0.34);
        border-radius: 14px;
        padding: 15px;
    }
    .tvc-engineer-subbox-title { color: #E7C98A; font-weight: 700; font-size: 14px; margin-bottom: 10px; }
    .tvc-visit-pill {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 8px 14px;
        border-radius: 9999px;
        font-size: 13px;
        font-weight: 600;
        color: #E7C98A;
        background: rgba(212, 175, 106, 0.12);
        border: 1px solid rgba(212, 175, 106, 0.30);
        cursor: pointer;
        white-space: nowrap;
    }
    .tvc-visit-pill input { accent-color: #D4AF6A; margin: 0; }
    .tvc-table { color: #F8FAFC !important; margin-bottom: 0; }
    .tvc-table th {
        background: rgba(8, 16, 26, 0.72) !important;
        color: #94A3B8 !important;
        border-color: rgba(255, 255, 255, 0.08) !important;
        font-size: 11.5px;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        white-space: nowrap;
    }
    .tvc-table th a { color: #CBD5E1 !important; }
    .tvc-table th a:hover { color: #2DD4BF !important; }
    .tvc-table td {
        border-color: rgba(255, 255, 255, 0.06) !important;
        color: #F8FAFC !important;
        background: transparent !important;
        vertical-align: middle;
    }
    .tvc-table tbody tr:hover td { background: rgba(45, 212, 191, 0.05) !important; }
    .tvc-fee-badge {
        display: inline-block;
        padding: 4px 10px;
        border-radius: 9999px;
        font-weight: 700;
        font-size: 12px;
        font-variant-numeric: tabular-nums;
        background: rgba(212, 175, 106, 0.18);
        color: #E7C98A;
        border: 1px solid rgba(212, 175, 106, 0.38);
        white-space: nowrap;
    }
    .tvc-fee-note { font-size: 11.5px; color: #94A3B8; margin-top: 3px; max-width: 170px; }
    .tvc-status-pill {
        display: inline-block;
        padding: 4px 10px;
        border-radius: 9999px;
        font-size: 11.5px;
        font-weight: 600;
        border: 1px solid transparent;
    }
    .tvc-status-pill--ok { background: rgba(52, 211, 153, 0.15); color: #6EE7B7; border-color: rgba(52, 211, 153, 0.30); }
    .tvc-status-pill--warn { background: rgba(234, 179, 8, 0.16); color: #FDE047; border-color: rgba(234, 179, 8, 0.34); }
    .tvc-status-pill--exp { background: rgba(248, 113, 113, 0.16); color: #FCA5A5; border-color: rgba(248, 113, 113, 0.34); }
    .tvc-coord-dot { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 5px; }
    .tvc-coord-dot--ok { background: #34D399; box-shadow: 0 0 8px rgba(52, 211, 153, 0.7); }
    .tvc-coord-dot--miss { background: #EAB308; }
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
        border-radius: 10px;
    }
    .btn-glass:hover { background: rgba(255, 255, 255, 0.12); border-color: rgba(45, 212, 191, 0.40); color: #F8FAFC; }
    .tvc-modal .modal-content {
        background: rgba(12, 23, 35, 0.96);
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-top: 1px solid rgba(148, 185, 200, 0.22);
        border-radius: 18px;
        color: #F8FAFC;
        box-shadow: 0 24px 64px rgba(0, 0, 0, 0.65);
    }
    .tvc-modal .modal-header,
    .tvc-modal .modal-footer {
        border-color: rgba(255, 255, 255, 0.08);
    }
    /* Геокодер и тёмная карта */
    .geo-input-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: stretch; }
    .geo-input-wrap { flex: 1; min-width: 210px; position: relative; }
    .geo-country-select { width: 150px !important; flex-shrink: 0; }
    .geo-dropdown {
        display: none;
        position: absolute;
        top: calc(100% + 6px);
        left: 0;
        right: 0;
        background: rgba(10, 19, 29, 0.96);
        backdrop-filter: blur(18px);
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 12px;
        box-shadow: 0 18px 40px rgba(0, 0, 0, 0.60);
        z-index: 1600;
        max-height: 260px;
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
    .geo-suggestion-item:last-child { border-bottom: none; }
    .geo-suggestion-item:hover, .geo-suggestion-item.active { background: rgba(45, 212, 191, 0.14); }
    .geo-suggestion-main { display: flex; align-items: center; gap: 8px; margin-bottom: 2px; }
    .geo-suggestion-badge {
        padding: 2px 7px;
        font-size: 11px;
        font-weight: 600;
        border-radius: 9999px;
        background: rgba(45, 212, 191, 0.18);
        color: #5EEAD4;
        border: 1px solid rgba(45, 212, 191, 0.30);
    }
    .geo-suggestion-short { font-size: 13px; font-weight: 600; color: #F8FAFC; }
    .geo-suggestion-full { font-size: 12px; color: #94A3B8; }
    .geo-suggestion-empty { padding: 10px 12px; font-size: 13px; color: #94A3B8; }
    .geo-status { margin-top: 8px; font-size: 12.5px; padding: 7px 12px; border-radius: 10px; border: 1px solid transparent; }
    .geo-status--idle { background: rgba(255, 255, 255, 0.05); color: #94A3B8; border-color: rgba(255, 255, 255, 0.08); }
    .geo-status--loading { background: rgba(45, 212, 191, 0.12); color: #5EEAD4; border-color: rgba(45, 212, 191, 0.28); }
    .geo-status--verified { background: rgba(52, 211, 153, 0.14); color: #6EE7B7; border-color: rgba(52, 211, 153, 0.32); font-weight: 600; }
    .geo-status--warn { background: rgba(234, 179, 8, 0.14); color: #FDE047; border-color: rgba(234, 179, 8, 0.32); }
    .geo-status--error { background: rgba(248, 113, 113, 0.14); color: #FCA5A5; border-color: rgba(248, 113, 113, 0.32); }
    .geo-map-box {
        width: 100%;
        height: 250px;
        margin-top: 10px;
        border-radius: 12px;
        border: 1px solid rgba(255, 255, 255, 0.12);
        background: #0A141E;
        overflow: hidden;
        z-index: 1;
    }
    .geo-map-dark .leaflet-tile-pane { filter: brightness(0.84) contrast(1.06) saturate(0.86); }
    .geo-map-dark .leaflet-control-zoom a { background: rgba(10, 19, 29, 0.90) !important; color: #F8FAFC !important; border-color: rgba(255, 255, 255, 0.14) !important; }
    .geo-map-dark .leaflet-control-zoom a:hover { background: rgba(20, 36, 52, 0.96) !important; color: #2DD4BF !important; }
    .geo-map-dark .leaflet-control-attribution { background: rgba(6, 11, 17, 0.78) !important; color: #94A3B8 !important; }
    .geo-map-dark .leaflet-control-attribution a { color: #2DD4BF !important; }
    @media (max-width: 768px) {
        .geo-country-select { width: 100% !important; }
        .tvc-panel { padding: 14px; }
    }
</style>

<div class="p-4 tvc-page">
    <div class="tvc-hero mb-4 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h1 class="fs-3 mb-1"><?= htmlspecialchars(t('clients_manage'), ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="mb-0" style="color:#94A3B8;"><?= htmlspecialchars(t('clients_total'), ENT_QUOTES, 'UTF-8') ?>: <strong style="color:#F8FAFC;"><?= count($clients) ?></strong></p>
        </div>
        <div class="d-flex align-items-center flex-wrap gap-2">
            <a href="engineer_visits.php" class="btn btn-glass btn-sm px-3" style="color:#E7C98A;border-color:rgba(212,175,106,0.36);">
                <i class="uil-wrench me-1"></i> <?= htmlspecialchars(tvClientsTr('engineer_visits_open_log', 'Журнал выездов'), ENT_QUOTES, 'UTF-8') ?>
            </a>
            <a href="add_client.php" class="btn btn-teal btn-sm px-3">
                <i class="uil-user-plus me-1"></i> <?= htmlspecialchars(t('add_client'), ENT_QUOTES, 'UTF-8') ?>
            </a>
            <a href="?export=csv<?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-glass btn-sm px-3" title="Export CSV">
                <i class="uil-file-download-alt me-1"></i> CSV
            </a>
        </div>
    </div>

    <!-- Сводные KPI: подписки отдельно от платных выездов инженера -->
    <div class="tvc-kpi-grid">
        <div class="tvc-kpi-card">
            <div class="tvc-kpi-label"><?= htmlspecialchars(t('clients_total'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="tvc-kpi-value"><?= $summary['total_clients'] ?></div>
            <div class="tvc-kpi-sub"><?= htmlspecialchars(tvClientsTr('map_coordinates_saved', 'С координатами'), ENT_QUOTES, 'UTF-8') ?>: <?= $summary['mapped_clients'] ?> / <?= $summary['total_clients'] ?></div>
        </div>
        <div class="tvc-kpi-card tvc-kpi-card--teal">
            <div class="tvc-kpi-label"><?= htmlspecialchars(tvClientsTr('subscription_revenue', 'Доход от подписок'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="tvc-kpi-value">€<?= number_format($summary['subscription_earned'], 2, '.', ' ') ?></div>
            <div class="tvc-kpi-sub"><?= htmlspecialchars(t('paid_eur_short'), ENT_QUOTES, 'UTF-8') ?>: €<?= number_format($summary['subscription_paid'], 2, '.', ' ') ?></div>
        </div>
        <a href="engineer_visits.php" class="tvc-kpi-card tvc-kpi-card--gold text-decoration-none">
            <div class="tvc-kpi-label"><?= htmlspecialchars(tvClientsTr('engineer_visits_earned_title', 'Заработано на исправлениях / выездах инженера'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="tvc-kpi-value" id="kpi-engineer-total">€<?= number_format($summary['engineer_visit_total'], 2, '.', ' ') ?></div>
            <div class="tvc-kpi-sub"><?= htmlspecialchars(tvClientsTr('engineer_visits_count', 'Выездов'), ENT_QUOTES, 'UTF-8') ?>: <span id="kpi-engineer-count"><?= $summary['engineer_visit_count'] ?></span> · <?= htmlspecialchars(tvClientsTr('engineer_visits_open_log', 'Открыть журнал'), ENT_QUOTES, 'UTF-8') ?> →</div>
        </a>
        <div class="tvc-kpi-card">
            <div class="tvc-kpi-label">Итого прибыль (подписки + выезды)</div>
            <div class="tvc-kpi-value" style="color:#34D399;">€<?= number_format($summary['subscription_earned'] + $summary['engineer_visit_total'], 2, '.', ' ') ?></div>
            <div class="tvc-kpi-sub">Суммарно по двум направлениям</div>
        </div>
    </div>

    <?php if ($error !== null): ?>
        <div class="alert alert-danger alert-dismissible fade show" style="background:rgba(248,113,113,0.14);border:1px solid rgba(248,113,113,0.34);color:#FCA5A5;border-radius:12px;">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($success !== null): ?>
        <div class="alert alert-success alert-dismissible fade show" style="background:rgba(52,211,153,0.14);border:1px solid rgba(52,211,153,0.34);color:#6EE7B7;border-radius:12px;">
            <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Поиск и фильтр -->
    <div class="tvc-glass-card">
        <div class="card-body">
            <form method="GET" class="row g-3 align-items-center">
                <div class="col-md-6">
                    <input type="search" name="search" class="form-control" placeholder="<?= htmlspecialchars(t('quick_search_placeholder'), ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="col-md-auto">
                    <label class="tvc-visit-pill mb-0">
                        <input type="checkbox" name="only_visits" value="1" <?= $only_visits ? 'checked' : '' ?>>
                        <span><?= htmlspecialchars(tvClientsTr('engineer_visits_filter_only', 'Только с платным выездом'), ENT_QUOTES, 'UTF-8') ?></span>
                    </label>
                </div>
                <div class="col-md-auto ms-md-auto d-flex gap-2">
                    <button type="submit" class="btn btn-teal px-4"><?= htmlspecialchars(t('apply_filters'), ENT_QUOTES, 'UTF-8') ?></button>
                    <?php if ($search !== '' || $only_visits): ?>
                        <a href="tv_clients.php" class="btn btn-glass"><?= htmlspecialchars(t('reset_filters'), ENT_QUOTES, 'UTF-8') ?></a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Встроенное добавление клиента (с картой, координатами и платным выездом инженера) -->
    <button type="button" class="accordiontv" id="toggleInlineAddBtn">
        <span><i class="uil-user-plus me-2"></i><?= htmlspecialchars(t('add_new_client'), ENT_QUOTES, 'UTF-8') ?></span>
        <span id="toggleInlineAddIcon">▼</span>
    </button>
    <div class="tvc-panel" id="inlineAddPanel">
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label"><?= htmlspecialchars(t('name_required'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="first_name" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label"><?= htmlspecialchars(t('phone_required'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="phone" class="form-control" required>
                </div>

                <div class="col-12">
                    <label class="form-label"><?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars(tvClientsTr('map_pick_address_hint', 'выберите подсказку или кликните точку на карте'), ENT_QUOTES, 'UTF-8') ?></label>
                    <div class="geo-input-row">
                        <div class="geo-input-wrap">
                            <input type="text" id="inline_add_address" name="address" class="form-control" placeholder="Например: Brīvības iela 30, Rīga" autocomplete="off">
                            <div id="inline_add_suggestions" class="geo-dropdown"></div>
                        </div>
                        <select id="inline_add_country" class="form-select geo-country-select">
                            <option value="lv" selected>Латвия (LV)</option>
                            <option value="eu">Европа</option>
                            <option value="ru">Россия (RU)</option>
                            <option value="">Все страны</option>
                        </select>
                        <button type="button" id="inline_add_search_btn" class="btn btn-teal">Найти</button>
                        <button type="button" id="inline_add_clear_btn" class="btn btn-glass">Сброс</button>
                    </div>
                    <input type="hidden" id="inline_add_lat" name="latitude" value="">
                    <input type="hidden" id="inline_add_lng" name="longitude" value="">
                    <div id="inline_add_status" class="geo-status geo-status--idle"></div>
                    <div id="inline_add_map" class="geo-map-box"></div>
                </div>

                <div class="col-md-6">
                    <label class="form-label"><?= htmlspecialchars(t('provider'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="provider_id" class="form-select">
                        <option value=""><?= htmlspecialchars(t('select_provider'), ENT_QUOTES, 'UTF-8') ?></option>
                        <?php foreach ($providers as $provider): ?>
                            <option value="<?= (int) $provider['id'] ?>"><?= htmlspecialchars((string) $provider['operator'], ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label"><?= htmlspecialchars(t('subscription_date'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="date" name="subscription_date" class="form-control" value="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label"><?= htmlspecialchars(t('months'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="number" name="months" class="form-control" value="12" min="1">
                </div>
                <div class="col-md-6">
                    <label class="form-label"><?= htmlspecialchars(t('login_label'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="login" class="form-control">
                </div>
                <div class="col-md-6">
                    <label class="form-label"><?= htmlspecialchars(t('password_label'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="password" class="form-control">
                </div>
                <div class="col-md-4">
                    <label class="form-label"><?= htmlspecialchars(t('devices'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="number" name="device_count" class="form-control" value="1" min="1">
                </div>
                <div class="col-md-8">
                    <label class="form-label"><?= htmlspecialchars(t('viewing_program_label'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" name="viewing_program" class="form-control">
                </div>
                <div class="col-md-4">
                    <label class="form-label"><?= htmlspecialchars(t('paid_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="number" step="0.01" min="0" name="paid" class="form-control" value="0">
                </div>
                <div class="col-md-4">
                    <label class="form-label"><?= htmlspecialchars(t('provider_cost_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="number" step="0.01" min="0" name="provider_cost" class="form-control" value="0">
                </div>
                <div class="col-md-4">
                    <label class="form-label"><?= htmlspecialchars(t('my_earned_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="number" step="0.01" name="earned" class="form-control" value="0" readonly>
                </div>

                <!-- Платный выезд инженера -->
                <div class="col-12">
                    <div class="tvc-engineer-subbox">
                        <div class="tvc-engineer-subbox-title"><i class="uil uil-wrench me-1"></i><?= htmlspecialchars(tvClientsTr('engineer_visit_fee', 'Платный выезд инженера / исправление (€)'), ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="row g-3">
                            <div class="col-md-4">
                                <label class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(tvClientsTr('engineer_visit_fee_short', 'Выезд инженера (€)'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="number" step="0.01" min="0" name="engineer_visit_fee" class="form-control" value="0.00">
                            </div>
                            <div class="col-md-8">
                                <label class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(tvClientsTr('engineer_visit_note', 'Комментарий к выезду / исправлению'), ENT_QUOTES, 'UTF-8') ?></label>
                                <input type="text" name="engineer_visit_note" class="form-control" placeholder="<?= htmlspecialchars(tvClientsTr('engineer_visit_note_placeholder', 'Например: настройка приставки, замена кабеля'), ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-12">
                    <label class="form-label"><?= htmlspecialchars(t('notes'), ENT_QUOTES, 'UTF-8') ?></label>
                    <textarea name="notes" class="form-control" rows="2" placeholder="<?= htmlspecialchars(t('notes_placeholder'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
                </div>
                <div class="col-12">
                    <button type="submit" name="add_client" class="btn btn-teal w-100 py-2"><?= htmlspecialchars(t('add_client_btn'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </div>
        </form>
    </div>

    <!-- Список клиентов -->
    <div class="tvc-glass-card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><?= htmlspecialchars(t('clients_list'), ENT_QUOTES, 'UTF-8') ?> (<?= count($clients) ?>)</h5>
        </div>
        <div class="card-body">
            <?php if (empty($clients)): ?>
                <p class="text-center mb-0" style="color:#94A3B8;"><?= htmlspecialchars(t('clients_not_found'), ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <!-- Мобильная панель сортировки -->
                <div class="mobile-sort-bar d-md-none mb-3">
                    <span class="mobile-sort-label"><?= htmlspecialchars(t('sort_by'), ENT_QUOTES, 'UTF-8') ?>:</span>
                    <a href="?sort=first_name&order=<?= ($sort_by === 'first_name' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="mobile-sort-pill <?= $sort_by === 'first_name' ? 'active' : '' ?>">
                        <?= htmlspecialchars(t('name'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'first_name' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                    </a>
                    <a href="?sort=subscription_date&order=<?= ($sort_by === 'subscription_date' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="mobile-sort-pill <?= $sort_by === 'subscription_date' ? 'active' : '' ?>">
                        <?= htmlspecialchars(t('subscription_date'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'subscription_date' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                    </a>
                    <a href="?sort=status&order=<?= ($sort_by === 'status' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="mobile-sort-pill <?= $sort_by === 'status' ? 'active' : '' ?>">
                        <?= htmlspecialchars(t('status'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'status' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                    </a>
                </div>

                <div class="table-responsive table-responsive-cards">
                    <table class="table tvc-table mobile-card-table">
                        <thead>
                            <tr>
                                <th>
                                    <a href="?sort=first_name&order=<?= ($sort_by === 'first_name' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="text-decoration-none">
                                        <?= htmlspecialchars(t('name'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'first_name' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                                    </a>
                                </th>
                                <th><?= htmlspecialchars(t('phone'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th class="d-none d-md-table-cell"><?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th class="d-none d-md-table-cell"><?= htmlspecialchars(t('provider'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th>
                                    <a href="?sort=subscription_date&order=<?= ($sort_by === 'subscription_date' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="text-decoration-none">
                                        <?= htmlspecialchars(t('subscription_date'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'subscription_date' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="?sort=months&order=<?= ($sort_by === 'months' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="text-decoration-none">
                                        <?= htmlspecialchars(t('months'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'months' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                                    </a>
                                </th>
                                <th>
                                    <a href="?sort=status&order=<?= ($sort_by === 'status' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="text-decoration-none">
                                        <?= htmlspecialchars(t('status'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'status' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                                    </a>
                                </th>
                                <th>
                                    <?php if ($schemaCaps['engineer_visit_fee']): ?>
                                        <a href="?sort=engineer_visit_fee&order=<?= ($sort_by === 'engineer_visit_fee' && $sort_order === 'ASC') ? 'DESC' : 'ASC' ?><?= htmlspecialchars($filterQuerySuffix, ENT_QUOTES, 'UTF-8') ?>" class="text-decoration-none">
                                            <?= htmlspecialchars(tvClientsTr('engineer_visit_fee_short', 'Выезд инженера'), ENT_QUOTES, 'UTF-8') ?> <?= $sort_by === 'engineer_visit_fee' ? ($sort_order === 'ASC' ? '▲' : '▼') : '' ?>
                                        </a>
                                    <?php else: ?>
                                        <?= htmlspecialchars(tvClientsTr('engineer_visit_fee_short', 'Выезд инженера'), ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>
                                </th>
                                <th><?= htmlspecialchars(t('actions'), ENT_QUOTES, 'UTF-8') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($clients as $client): ?>
                                <?php
                                    $is_past = false;
                                    $days_left = 0;
                                    $overdue_months = 0;
                                    $overdue_days = 0;
                                    if (!empty($client['subscription_date'])) {
                                        try {
                                            $end_date = new DateTime((string) $client['subscription_date']);
                                            $end_date->modify('+' . max(0, (int) ($client['months'] ?? 0)) . ' months');
                                            $now = new DateTime('today');
                                            $endDay = new DateTime($end_date->format('Y-m-d'));
                                            $days_left = (int) $now->diff($endDay)->days;
                                            $is_past = $now > $endDay;
                                            if ($is_past) {
                                                $interval = $endDay->diff($now);
                                                $overdue_months = $interval->y * 12 + $interval->m;
                                                $overdue_days = $interval->d;
                                            }
                                        } catch (Exception $dtE) {
                                        }
                                    }
                                    [$cLat, $cLng] = iptvSanitizeLatLngPair($client['latitude'] ?? null, $client['longitude'] ?? null);
                                    $hasCoords = ($cLat !== null && $cLng !== null);
                                    $cidInt = (int) $client['id'];
                                    $visitCountRow = isset($visitsByClient[$cidInt]) ? $visitsByClient[$cidInt]['count'] : 0;
                                    $visitFee = isset($visitsByClient[$cidInt]) ? $visitsByClient[$cidInt]['total'] : (float) ($client['engineer_visit_fee'] ?? 0);
                                    $visitNote = trim((string) ($client['engineer_visit_note'] ?? ''));
                                ?>
                                <tr>
                                    <td class="td-name">
                                        <strong><?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                                    </td>
                                    <td data-label="<?= htmlspecialchars(t('phone'), ENT_QUOTES, 'UTF-8') ?>">
                                        <a href="tel:<?= htmlspecialchars(preg_replace('/\s+/', '', (string) ($client['phone'] ?? '')), ENT_QUOTES, 'UTF-8') ?>" style="color:#5EEAD4;text-decoration:none;"><?= htmlspecialchars((string) ($client['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></a>
                                    </td>
                                    <?php if (!empty($client['address'])): ?>
                                        <td class="td-address" data-label="<?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?>">
                                            <span class="tvc-coord-dot <?= $hasCoords ? 'tvc-coord-dot--ok' : 'tvc-coord-dot--miss' ?>" title="<?= htmlspecialchars($hasCoords ? tvClientsTr('map_coordinates_saved', 'Координаты сохранены') : tvClientsTr('map_coordinates_missing', 'Нет координат'), ENT_QUOTES, 'UTF-8') ?>"></span>
                                            <?= htmlspecialchars((string) $client['address'], ENT_QUOTES, 'UTF-8') ?>
                                        </td>
                                    <?php else: ?>
                                        <td class="d-none d-md-table-cell" data-label="<?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?>" style="color:#64748B;">—</td>
                                    <?php endif; ?>
                                    <td data-label="<?= htmlspecialchars(t('provider'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($client['operator'] ?? t('none')), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td data-label="<?= htmlspecialchars(t('subscription_date'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($client['subscription_date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td data-label="<?= htmlspecialchars(t('months'), ENT_QUOTES, 'UTF-8') ?>"><?= (int) ($client['months'] ?? 0) ?></td>
                                    <td data-label="<?= htmlspecialchars(t('status'), ENT_QUOTES, 'UTF-8') ?>">
                                        <?php if ($is_past): ?>
                                            <span class="tvc-status-pill tvc-status-pill--exp">
                                                <?= htmlspecialchars(t('expired'), ENT_QUOTES, 'UTF-8') ?>
                                                <?php if ($overdue_months > 0): ?>
                                                    -<?= $overdue_months ?> <?= htmlspecialchars(t('months_suffix'), ENT_QUOTES, 'UTF-8') ?> <?= $overdue_days ?> <?= htmlspecialchars(t('days'), ENT_QUOTES, 'UTF-8') ?>
                                                <?php else: ?>
                                                    -<?= $overdue_days ?> <?= htmlspecialchars(t('days'), ENT_QUOTES, 'UTF-8') ?>
                                                <?php endif; ?>
                                            </span>
                                        <?php elseif ($days_left <= 30): ?>
                                            <span class="tvc-status-pill tvc-status-pill--warn"><?= $days_left ?> <?= htmlspecialchars(t('days'), ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php else: ?>
                                            <span class="tvc-status-pill tvc-status-pill--ok"><?= htmlspecialchars(t('active'), ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="<?= htmlspecialchars(tvClientsTr('engineer_visit_fee_short', 'Выезд инженера'), ENT_QUOTES, 'UTF-8') ?>" id="client-visit-cell-<?= $cidInt ?>">
                                        <?php if ($visitCountRow > 0 || $visitFee > 0): ?>
                                            <button type="button" class="tvc-fee-badge" style="cursor:pointer;" onclick="openEngineerVisits(<?= $cidInt ?>)">
                                                <?= $visitCountRow > 0 ? ($visitCountRow . '× · ') : '' ?>€<?= number_format($visitFee, 2, '.', ' ') ?>
                                            </button>
                                            <?php if ($visitNote !== ''): ?>
                                                <div class="tvc-fee-note"><?= htmlspecialchars($visitNote, ENT_QUOTES, 'UTF-8') ?></div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span style="color:#64748B;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap td-actions" data-label="<?= htmlspecialchars(t('actions'), ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="btn-group" role="group">
                                            <button type="button" class="btn btn-sm btn-glass" style="color:#E7C98A;border-color:rgba(212,175,106,0.36);" onclick="openEngineerVisits(<?= $cidInt ?>)" title="<?= htmlspecialchars(tvClientsTr('engineer_visit_add', 'Выезды инженера'), ENT_QUOTES, 'UTF-8') ?>"><i class="uil uil-wrench"></i></button>
                                            <button type="button" class="btn btn-sm btn-glass" style="color:#E7C98A;" onclick="editClient(<?= $cidInt ?>)" title="<?= htmlspecialchars(t('edit'), ENT_QUOTES, 'UTF-8') ?>"><i class="uil uil-edit"></i></button>
                                            <button type="button" class="btn btn-sm btn-glass" style="color:#5EEAD4;" onclick="extendSubscription(<?= (int) $client['id'] ?>)" title="<?= htmlspecialchars(t('extend'), ENT_QUOTES, 'UTF-8') ?>"><i class="uil uil-clock"></i></button>
                                            <button type="button" class="btn btn-sm btn-glass" style="color:#93C5FD;" onclick="viewClient(<?= (int) $client['id'] ?>)" title="<?= htmlspecialchars(t('view'), ENT_QUOTES, 'UTF-8') ?>"><i class="uil uil-eye"></i></button>
                                            <?php if (!empty($client['address'])): ?>
                                                <a class="btn btn-sm btn-glass" style="color:<?= $hasCoords ? '#34D399' : '#FDE047' ?>;" href="map.php?client_id=<?= (int) $client['id'] ?>" title="<?= htmlspecialchars(t('open_map'), ENT_QUOTES, 'UTF-8') ?>"><i class="uil uil-map"></i></a>
                                            <?php endif; ?>
                                            <?php if (($is_past || $days_left <= 30) && !empty($client['phone'])): ?>
                                                <button type="button" class="btn btn-sm btn-glass" style="color:#34D399;" data-phone="<?= htmlspecialchars((string) $client['phone'], ENT_QUOTES, 'UTF-8') ?>" data-name="<?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" onclick="sendRenewalSMS(this.dataset.phone, this.dataset.name)" title="<?= htmlspecialchars(t('send_sms'), ENT_QUOTES, 'UTF-8') ?>">
                                                    <i class="uil uil-envelope"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-glass ms-1" style="color:#FCA5A5;border-color:rgba(248,113,113,0.34);" data-id="<?= (int) $client['id'] ?>" data-name="<?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" onclick="deleteClient(this.dataset.id, this.dataset.name)" title="<?= htmlspecialchars(t('delete'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="uil uil-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Модальное окно редактирования (с интерактивной картой и платным выездом инженера) -->
<div class="modal fade tvc-modal" id="editModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= htmlspecialchars(t('edit_client'), ENT_QUOTES, 'UTF-8') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('close'), ENT_QUOTES, 'UTF-8') ?>"></button>
            </div>
            <div class="modal-body">
                <form id="editForm" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="client_id" id="edit_client_id">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label"><?= htmlspecialchars(t('name_required'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="text" name="first_name" id="edit_first_name" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?= htmlspecialchars(t('phone_required'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="text" name="phone" id="edit_phone" class="form-control" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label"><?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars(tvClientsTr('map_pick_address_hint', 'выберите подсказку или перетащите маркер'), ENT_QUOTES, 'UTF-8') ?></label>
                            <div class="geo-input-row">
                                <div class="geo-input-wrap">
                                    <input type="text" name="address" id="edit_address" class="form-control" autocomplete="off" placeholder="Введите адрес...">
                                    <div id="edit_address_suggestions" class="geo-dropdown"></div>
                                </div>
                                <select id="edit_address_country" class="form-select geo-country-select">
                                    <option value="lv" selected>Латвия (LV)</option>
                                    <option value="eu">Европа</option>
                                    <option value="ru">Россия (RU)</option>
                                    <option value="">Все страны</option>
                                </select>
                                <button type="button" id="edit_address_search_btn" class="btn btn-teal">Найти</button>
                                <button type="button" id="edit_address_clear_btn" class="btn btn-glass">Сброс</button>
                            </div>
                            <input type="hidden" name="latitude" id="edit_latitude">
                            <input type="hidden" name="longitude" id="edit_longitude">
                            <div id="edit_address_status" class="geo-status geo-status--idle"></div>
                            <div id="edit_address_map" class="geo-map-box"></div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?= htmlspecialchars(t('provider'), ENT_QUOTES, 'UTF-8') ?></label>
                            <select name="provider_id" id="edit_provider_id" class="form-select">
                                <option value=""><?= htmlspecialchars(t('select_provider'), ENT_QUOTES, 'UTF-8') ?></option>
                                <?php foreach ($providers as $provider): ?>
                                    <option value="<?= (int) $provider['id'] ?>"><?= htmlspecialchars((string) $provider['operator'], ENT_QUOTES, 'UTF-8') ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?= htmlspecialchars(t('subscription_date'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="date" name="subscription_date" id="edit_subscription_date" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label"><?= htmlspecialchars(t('months'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" name="months" id="edit_months" class="form-control" min="1">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?= htmlspecialchars(t('login_label'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="text" name="login" id="edit_login" class="form-control">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?= htmlspecialchars(t('password_label'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="text" name="password" id="edit_password" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?= htmlspecialchars(t('devices'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" name="device_count" id="edit_device_count" class="form-control" min="1">
                        </div>
                        <div class="col-md-8">
                            <label class="form-label"><?= htmlspecialchars(t('viewing_program_label'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="text" name="viewing_program" id="edit_viewing_program" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?= htmlspecialchars(t('paid_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" step="0.01" min="0" name="paid" id="edit_paid" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?= htmlspecialchars(t('provider_cost_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" step="0.01" min="0" name="provider_cost" id="edit_provider_cost" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?= htmlspecialchars(t('my_earned_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" step="0.01" name="earned" id="edit_earned" class="form-control" readonly>
                        </div>

                        <div class="col-12">
                            <div class="tvc-engineer-subbox">
                                <div class="tvc-engineer-subbox-title"><i class="uil uil-wrench me-1"></i><?= htmlspecialchars(tvClientsTr('engineer_visit_fee', 'Платный выезд инженера / исправление (€)'), ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="row g-3">
                                    <div class="col-md-4">
                                        <label class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(tvClientsTr('engineer_visit_fee_short', 'Выезд инженера (€)'), ENT_QUOTES, 'UTF-8') ?></label>
                                        <input type="number" step="0.01" min="0" name="engineer_visit_fee" id="edit_engineer_visit_fee" class="form-control" value="0.00">
                                    </div>
                                    <div class="col-md-8">
                                        <label class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(tvClientsTr('engineer_visit_note', 'Комментарий к выезду'), ENT_QUOTES, 'UTF-8') ?></label>
                                        <input type="text" name="engineer_visit_note" id="edit_engineer_visit_note" class="form-control">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <label class="form-label"><?= htmlspecialchars(t('notes'), ENT_QUOTES, 'UTF-8') ?></label>
                            <textarea name="notes" id="edit_notes" class="form-control" rows="2" placeholder="<?= htmlspecialchars(t('notes_placeholder'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-glass" data-bs-dismiss="modal"><?= htmlspecialchars(t('cancel'), ENT_QUOTES, 'UTF-8') ?></button>
                <button type="submit" form="editForm" name="update_client" class="btn btn-teal px-4"><?= htmlspecialchars(t('save'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
        </div>
    </div>
</div>

<!-- Модальное окно для продления -->
<div class="modal fade tvc-modal" id="extendModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= htmlspecialchars(t('extend_subscription_title'), ENT_QUOTES, 'UTF-8') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('close'), ENT_QUOTES, 'UTF-8') ?>"></button>
            </div>
            <div class="modal-body">
                <form id="extendForm" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="client_id" id="extend_client_id">
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label"><?= htmlspecialchars(t('current_expiration'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="text" id="extend_current_expiration" class="form-control" readonly>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><?= htmlspecialchars(t('new_expiration'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="text" id="extend_new_expiration" class="form-control" readonly style="font-weight:700;color:#34D399;">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= htmlspecialchars(t('months_to_extend'), ENT_QUOTES, 'UTF-8') ?></label>
                        <input type="number" id="extend_months_to_add" name="months_to_add" class="form-control" value="1" min="1" max="36">
                    </div>
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label"><?= htmlspecialchars(t('paid_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" step="0.01" min="0" name="renewal_paid" id="extend_paid" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?= htmlspecialchars(t('provider_cost_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" step="0.01" min="0" name="renewal_provider_cost" id="extend_provider_cost" class="form-control">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label"><?= htmlspecialchars(t('my_earned_eur'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" step="0.01" id="extend_earned" class="form-control" readonly>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-glass" data-bs-dismiss="modal"><?= htmlspecialchars(t('cancel'), ENT_QUOTES, 'UTF-8') ?></button>
                <button type="submit" form="extendForm" name="extend_subscription" class="btn btn-teal"><?= htmlspecialchars(t('extend_btn'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
        </div>
    </div>
</div>

<!-- Модальное окно для просмотра -->
<div class="modal fade tvc-modal" id="viewModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= htmlspecialchars(t('client_info'), ENT_QUOTES, 'UTF-8') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('close'), ENT_QUOTES, 'UTF-8') ?>"></button>
            </div>
            <div class="modal-body" id="clientInfo"></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-glass" data-bs-dismiss="modal"><?= htmlspecialchars(t('close'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
        </div>
    </div>
</div>

<!-- Модальное окно журнала выездов инженера по клиенту -->
<div class="modal fade tvc-modal" id="engineerVisitsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="color:#E7C98A;">
                    <i class="uil uil-wrench me-1"></i>
                    <?= htmlspecialchars(tvClientsTr('engineer_visits_nav', 'Выезды инженера'), ENT_QUOTES, 'UTF-8') ?> — <span id="ev_modal_client_name"></span>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('close'), ENT_QUOTES, 'UTF-8') ?>"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex flex-wrap gap-2 mb-3">
                    <span class="tvc-status-pill tvc-status-pill--ok">
                        <?= htmlspecialchars(tvClientsTr('engineer_visits_client_count', 'Выездов'), ENT_QUOTES, 'UTF-8') ?>: <strong id="ev_modal_count">0</strong>
                    </span>
                    <span class="tvc-fee-badge">
                        <?= htmlspecialchars(tvClientsTr('engineer_visits_earned_title', 'Заработано на исправлениях'), ENT_QUOTES, 'UTF-8') ?>: <strong id="ev_modal_total">€0.00</strong>
                    </span>
                </div>

                <div id="ev_modal_alert" class="d-none mb-3" style="padding:10px 14px;border-radius:10px;font-size:13px;"></div>

                <!-- Быстрая форма записи нового выезда -->
                <div class="tvc-engineer-subbox mb-4">
                    <div class="tvc-engineer-subbox-title"><i class="uil uil-plus-circle me-1"></i><?= htmlspecialchars(tvClientsTr('engineer_visit_add', 'Записать выезд инженера'), ENT_QUOTES, 'UTF-8') ?></div>
                    <form id="engineerVisitAddForm" class="row g-3">
                        <input type="hidden" id="ev_form_client_id" name="client_id" value="">
                        <div class="col-md-5">
                            <label class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(tvClientsTr('engineer_visit_date', 'Дата и время'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="datetime-local" id="ev_form_date" name="visit_date" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(tvClientsTr('engineer_visit_cost', 'Стоимость (€)'), ENT_QUOTES, 'UTF-8') ?></label>
                            <input type="number" step="0.01" min="0" id="ev_form_cost" name="cost" class="form-control" value="0.00" required>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button type="submit" id="ev_form_submit" class="btn w-100" style="background:linear-gradient(135deg,#D4AF6A,#E7C98A);color:#060B11;font-weight:700;border-radius:11px;padding:9px;">
                                <i class="uil uil-check me-1"></i><?= htmlspecialchars(tvClientsTr('engineer_visit_add', 'Записать выезд'), ENT_QUOTES, 'UTF-8') ?>
                            </button>
                        </div>
                        <div class="col-12">
                            <label class="form-label" style="color:#E7C98A;"><?= htmlspecialchars(tvClientsTr('engineer_visit_work_done', 'Что делал / что исправлял'), ENT_QUOTES, 'UTF-8') ?> *</label>
                            <textarea id="ev_form_work_done" name="work_done" class="form-control" rows="2" required placeholder="<?= htmlspecialchars(tvClientsTr('engineer_visit_note_placeholder', 'Например: замена кабеля, настройка приставки, ремонт Wi-Fi'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
                        </div>
                    </form>
                </div>

                <!-- Таблица истории выездов клиента -->
                <h6 class="mb-2" style="color:#CBD5E1;"><?= htmlspecialchars(tvClientsTr('engineer_visit_history', 'История выездов'), ENT_QUOTES, 'UTF-8') ?></h6>
                <div class="table-responsive">
                    <table class="table table-sm tvc-table">
                        <thead>
                            <tr>
                                <th><?= htmlspecialchars(tvClientsTr('engineer_visit_date', 'Дата'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(tvClientsTr('engineer_visit_work_done', 'Что делал'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(tvClientsTr('engineer_visit_cost', 'Стоимость'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody id="ev_modal_tbody">
                            <tr><td colspan="4" class="text-center" style="color:#94A3B8;">Загрузка...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <a href="engineer_visits.php" class="btn btn-glass btn-sm me-auto" style="color:#E7C98A;">
                    <i class="uil uil-list-ul me-1"></i><?= htmlspecialchars(tvClientsTr('engineer_visits_open_log', 'Весь журнал выездов'), ENT_QUOTES, 'UTF-8') ?>
                </a>
                <button type="button" class="btn btn-glass" data-bs-dismiss="modal"><?= htmlspecialchars(t('close'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
        </div>
    </div>
</div>

<!-- Модальное окно удаления -->
<div class="modal fade tvc-modal" id="deleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= htmlspecialchars(t('delete_client'), ENT_QUOTES, 'UTF-8') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('close'), ENT_QUOTES, 'UTF-8') ?>"></button>
            </div>
            <div class="modal-body">
                <p><?= htmlspecialchars(t('delete_client_confirm'), ENT_QUOTES, 'UTF-8') ?> <strong id="delete_client_name"></strong>?</p>
                <form id="deleteForm" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="client_id" id="delete_client_id">
                    <button type="submit" name="delete_client" class="btn w-100" style="background:rgba(248,113,113,0.22);color:#FCA5A5;border:1px solid rgba(248,113,113,0.40);border-radius:11px;font-weight:600;"><?= htmlspecialchars(t('delete'), ENT_QUOTES, 'UTF-8') ?></button>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="../js/address-map.js"></script>
<script>
    const tvCsrfToken = <?= json_encode($csrf_token, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    let inlineAddPicker = null;
    let editModalPicker = null;

    document.addEventListener('DOMContentLoaded', function () {
        // Аккордеон встроенного добавления клиента + ленивый запуск карты Leaflet
        const toggleBtn = document.getElementById('toggleInlineAddBtn');
        const panel = document.getElementById('inlineAddPanel');
        const toggleIcon = document.getElementById('toggleInlineAddIcon');
        if (toggleBtn && panel) {
            toggleBtn.addEventListener('click', function () {
                const isOpen = panel.classList.toggle('open');
                if (toggleIcon) toggleIcon.textContent = isOpen ? '▲' : '▼';
                if (isOpen) {
                    if (!inlineAddPicker) {
                        inlineAddPicker = new window.IptvAddressMapPicker({
                            geocodeUrl: '../api/geocode.php',
                            csrfToken: tvCsrfToken,
                            addressInput: '#inline_add_address',
                            latInput: '#inline_add_lat',
                            lngInput: '#inline_add_lng',
                            countrySelect: '#inline_add_country',
                            searchBtn: '#inline_add_search_btn',
                            clearBtn: '#inline_add_clear_btn',
                            dropdown: '#inline_add_suggestions',
                            statusEl: '#inline_add_status',
                            mapEl: '#inline_add_map',
                        });
                    }
                    inlineAddPicker.invalidate();
                }
            });
        }

        // Инвалидация размера карты при открытии модалки редактирования
        const editModalEl = document.getElementById('editModal');
        if (editModalEl) {
            editModalEl.addEventListener('shown.bs.modal', function () {
                if (editModalPicker) {
                    editModalPicker.invalidate();
                }
            });
        }

        // Расчёт заработка (добавление)
        const paidInput = document.querySelector('#inlineAddPanel input[name="paid"]');
        const costInput = document.querySelector('#inlineAddPanel input[name="provider_cost"]');
        const earnedInput = document.querySelector('#inlineAddPanel input[name="earned"]');
        function calculateEarned() {
            const paid = parseFloat(paidInput.value) || 0;
            const cost = parseFloat(costInput.value) || 0;
            earnedInput.value = (paid - cost).toFixed(2);
        }
        if (paidInput && costInput && earnedInput) {
            paidInput.addEventListener('input', calculateEarned);
            costInput.addEventListener('input', calculateEarned);
        }

        // Расчёт заработка (редактирование)
        const editPaidInput = document.getElementById('edit_paid');
        const editCostInput = document.getElementById('edit_provider_cost');
        const editEarnedInput = document.getElementById('edit_earned');
        function calcEditEarned() {
            const paid = parseFloat(editPaidInput.value) || 0;
            const cost = parseFloat(editCostInput.value) || 0;
            editEarnedInput.value = (paid - cost).toFixed(2);
        }
        if (editPaidInput && editCostInput && editEarnedInput) {
            editPaidInput.addEventListener('input', calcEditEarned);
            editCostInput.addEventListener('input', calcEditEarned);
        }

        // Расчёт заработка (продление)
        const extendPaid = document.getElementById('extend_paid');
        const extendCost = document.getElementById('extend_provider_cost');
        const extendEarned = document.getElementById('extend_earned');
        function calcExtendEarned() {
            const paid = parseFloat(extendPaid?.value) || 0;
            const cost = parseFloat(extendCost?.value) || 0;
            if (extendEarned) extendEarned.value = (paid - cost).toFixed(2);
        }
        if (extendPaid && extendCost && extendEarned) {
            extendPaid.addEventListener('input', calcExtendEarned);
            extendCost.addEventListener('input', calcExtendEarned);
        }

        <?php if (isset($_GET['edit'])): ?>
            editClient(<?= (int) $_GET['edit'] ?>);
        <?php endif; ?>
    });

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function editClient(clientId) {
        fetch('get_client.php?id=' + encodeURIComponent(clientId), { credentials: 'same-origin' })
            .then(response => response.json())
            .then(data => {
                if (!data.success || !data.client) return;
                const client = data.client;
                document.getElementById('edit_client_id').value = client.id;
                document.getElementById('edit_first_name').value = client.first_name || '';
                document.getElementById('edit_phone').value = client.phone || '';
                document.getElementById('edit_provider_id').value = client.provider_id || '';
                document.getElementById('edit_subscription_date').value = client.subscription_date || '';
                document.getElementById('edit_months').value = client.months || 1;
                document.getElementById('edit_login').value = client.login || '';
                document.getElementById('edit_password').value = client.password || '';
                document.getElementById('edit_device_count').value = client.device_count || 1;
                document.getElementById('edit_viewing_program').value = client.viewing_program || '';
                document.getElementById('edit_paid').value = client.paid ?? 0;
                document.getElementById('edit_provider_cost').value = client.provider_cost ?? 0;
                document.getElementById('edit_earned').value = ((parseFloat(client.paid) || 0) - (parseFloat(client.provider_cost) || 0)).toFixed(2);
                document.getElementById('edit_engineer_visit_fee').value = parseFloat(client.engineer_visit_fee || 0).toFixed(2);
                document.getElementById('edit_engineer_visit_note').value = client.engineer_visit_note || '';
                document.getElementById('edit_notes').value = client.notes || '';

                const editModal = new bootstrap.Modal(document.getElementById('editModal'));
                editModal.show();

                if (!editModalPicker) {
                    editModalPicker = new window.IptvAddressMapPicker({
                        geocodeUrl: '../api/geocode.php',
                        csrfToken: tvCsrfToken,
                        addressInput: '#edit_address',
                        latInput: '#edit_latitude',
                        lngInput: '#edit_longitude',
                        countrySelect: '#edit_address_country',
                        searchBtn: '#edit_address_search_btn',
                        clearBtn: '#edit_address_clear_btn',
                        dropdown: '#edit_address_suggestions',
                        statusEl: '#edit_address_status',
                        mapEl: '#edit_address_map',
                    });
                }

                // Безопасная установка координат (никогда не записывает "null" -> 0.0!)
                const safeLat = window.iptvIsValidCoord(client.latitude, client.longitude) ? client.latitude : '';
                const safeLng = window.iptvIsValidCoord(client.latitude, client.longitude) ? client.longitude : '';
                editModalPicker.setLocation(safeLat, safeLng, client.address || '');
            })
            .catch(error => console.error('Error:', error));
    }

    function extendSubscription(clientId) {
        document.getElementById('extend_client_id').value = clientId;
        fetch('get_client.php?id=' + encodeURIComponent(clientId), { credentials: 'same-origin' })
            .then(response => response.json())
            .then(data => {
                if (!data.success || !data.client) return;
                const currentExp = data.client.expiration_date;
                document.getElementById('extend_current_expiration').value = currentExp || '';
                calculateNewExpiration(currentExp, 1);

                const monthsInput = document.getElementById('extend_months_to_add');
                const newMonthsInput = monthsInput.cloneNode(true);
                monthsInput.parentNode.replaceChild(newMonthsInput, monthsInput);
                newMonthsInput.addEventListener('input', function () {
                    calculateNewExpiration(currentExp, parseInt(this.value, 10) || 0);
                });

                new bootstrap.Modal(document.getElementById('extendModal')).show();
            })
            .catch(error => console.error('Error:', error));
    }

    function calculateNewExpiration(currentDateStr, monthsToAdd) {
        if (!currentDateStr) return;
        const date = new Date(currentDateStr);
        date.setMonth(date.getMonth() + monthsToAdd);
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, '0');
        const d = String(date.getDate()).padStart(2, '0');
        document.getElementById('extend_new_expiration').value = `${y}-${m}-${d}`;
    }

    function deleteClient(id, name) {
        document.getElementById('delete_client_id').value = id;
        document.getElementById('delete_client_name').textContent = name;
        new bootstrap.Modal(document.getElementById('deleteModal')).show();
    }

    function viewClient(clientId) {
        fetch('get_client.php?id=' + encodeURIComponent(clientId), { credentials: 'same-origin' })
            .then(response => response.json())
            .then(data => {
                if (!data.success || !data.client) return;
                const client = data.client;
                const feeVal = parseFloat(client.engineer_visits_total ?? client.engineer_visit_fee ?? 0);
                const visitsList = Array.isArray(client.engineer_visits) ? client.engineer_visits : [];
                const visitsCount = Number.isFinite(Number(client.engineer_visits_count)) ? Number(client.engineer_visits_count) : visitsList.length;
                const hasCoords = window.iptvIsValidCoord(client.latitude, client.longitude);
                const visitsHistoryHtml = visitsList.length > 0
                    ? `<div class="table-responsive mt-2"><table class="table table-sm tvc-table"><thead><tr><th><?= htmlspecialchars(tvClientsTr('engineer_visit_date', 'Дата'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(tvClientsTr('engineer_visit_work_done', 'Что делал'), ENT_QUOTES, 'UTF-8') ?></th><th><?= htmlspecialchars(tvClientsTr('engineer_visit_cost', 'Стоимость'), ENT_QUOTES, 'UTF-8') ?></th></tr></thead><tbody>` +
                      visitsList.map(v => `<tr><td style="white-space:nowrap;color:#CBD5E1;">${escapeHtml(String(v.visit_date || '').slice(0, 16))}</td><td>${escapeHtml(v.work_done || '')}</td><td><span class="tvc-fee-badge">€${parseFloat(v.cost || 0).toFixed(2)}</span></td></tr>`).join('') +
                      `</tbody></table></div>`
                    : `<div class="p-2 rounded" style="background:rgba(8,16,26,0.55);color:#64748B;font-size:13px;"><?= htmlspecialchars(tvClientsTr('engineer_visits_empty', 'Выездов инженера пока не записано.'), ENT_QUOTES, 'UTF-8') ?></div>`;
                const html = `
                    <div class="row g-3">
                        <div class="col-md-6">
                            <p>
                                <strong><?= htmlspecialchars(t('status'), ENT_QUOTES, 'UTF-8') ?>:</strong>
                                ${client.days_left !== undefined && client.days_left !== null
                                    ? (client.days_left >= 0
                                        ? `<span class="tvc-status-pill tvc-status-pill--ok"><?= htmlspecialchars(t('active'), ENT_QUOTES, 'UTF-8') ?></span>`
                                        : `<span class="tvc-status-pill tvc-status-pill--exp"><?= htmlspecialchars(t('expired'), ENT_QUOTES, 'UTF-8') ?></span>`)
                                    : ''}
                            </p>
                            <p><strong><?= htmlspecialchars(t('name'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.first_name)}</p>
                            <p><strong><?= htmlspecialchars(t('phone'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.phone)}</p>
                            <p><strong><?= htmlspecialchars(t('address'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.address) || '<?= htmlspecialchars(t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                            <p><strong><?= htmlspecialchars(tvClientsTr('map_coordinates', 'Координаты'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${hasCoords ? `<span style="color:#6EE7B7;">${Number(client.latitude).toFixed(6)}, ${Number(client.longitude).toFixed(6)}</span>` : `<span style="color:#FDE047;"><?= htmlspecialchars(tvClientsTr('map_coordinates_missing', 'Не указаны'), ENT_QUOTES, 'UTF-8') ?></span>`}</p>
                            <p><strong><?= htmlspecialchars(t('provider'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.operator) || '<?= htmlspecialchars(t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                        </div>
                        <div class="col-md-6">
                            <p><strong><?= htmlspecialchars(t('subscription_date'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.subscription_date)}</p>
                            <p><strong><?= htmlspecialchars(t('subscription_term'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.months)} <?= htmlspecialchars(t('months_suffix'), ENT_QUOTES, 'UTF-8') ?></p>
                            ${client.expiration_date ? `<p><strong><?= htmlspecialchars(t('current_expiration'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.expiration_date)}</p>` : ''}
                            <p><strong><?= htmlspecialchars(t('login_label'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.login) || '<?= htmlspecialchars(t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                            <p><strong><?= htmlspecialchars(t('password_label'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.password) || '<?= htmlspecialchars(t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                            <p><strong><?= htmlspecialchars(t('device_count'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.device_count)} · ${escapeHtml(client.viewing_program) || '<?= htmlspecialchars(t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                        </div>
                        <div class="col-12">
                            <hr style="border-color:rgba(255,255,255,0.08);">
                            <div class="row g-2">
                                <div class="col-sm-3"><strong><?= htmlspecialchars(t('paid_eur'), ENT_QUOTES, 'UTF-8') ?>:</strong> €${parseFloat(client.paid || 0).toFixed(2)}</div>
                                <div class="col-sm-3"><strong><?= htmlspecialchars(t('provider_cost_eur'), ENT_QUOTES, 'UTF-8') ?>:</strong> €${parseFloat(client.provider_cost || 0).toFixed(2)}</div>
                                <div class="col-sm-3"><strong><?= htmlspecialchars(t('my_earned_eur'), ENT_QUOTES, 'UTF-8') ?>:</strong> <span style="color:#2DD4BF;font-weight:700;">€${parseFloat(client.earned || 0).toFixed(2)}</span></div>
                                <div class="col-sm-3"><strong><?= htmlspecialchars(tvClientsTr('engineer_visits_nav', 'Выезды инженера'), ENT_QUOTES, 'UTF-8') ?>:</strong> <span style="color:#E7C98A;font-weight:700;">${visitsCount}× · €${feeVal.toFixed(2)}</span></div>
                            </div>
                            <hr style="border-color:rgba(255,255,255,0.08);">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <strong style="color:#E7C98A;"><i class="uil uil-wrench me-1"></i><?= htmlspecialchars(tvClientsTr('engineer_visit_history', 'История выездов инженера'), ENT_QUOTES, 'UTF-8') ?> (${visitsCount})</strong>
                                <button type="button" class="btn btn-sm btn-glass" id="viewModalAddVisitBtn" style="color:#E7C98A;border-color:rgba(212,175,106,0.38);">+ <?= htmlspecialchars(tvClientsTr('engineer_visit_add', 'Записать выезд'), ENT_QUOTES, 'UTF-8') ?></button>
                            </div>
                            ${visitsHistoryHtml}
                            <hr style="border-color:rgba(255,255,255,0.08);">
                            <p class="mb-1"><strong><?= htmlspecialchars(t('notes'), ENT_QUOTES, 'UTF-8') ?>:</strong></p>
                            <div class="p-2 rounded text-break" style="background:rgba(8,16,26,0.75);border:1px solid rgba(255,255,255,0.08);">${escapeHtml(client.notes) || '<?= htmlspecialchars(t('none'), ENT_QUOTES, 'UTF-8') ?>'}</div>
                            <div class="mt-3 d-grid d-md-flex justify-content-md-end gap-2">
                                <button type="button" class="btn btn-glass" id="viewModalEditBtn" style="color:#E7C98A;"><?= htmlspecialchars(t('edit'), ENT_QUOTES, 'UTF-8') ?></button>
                                <button type="button" class="btn" id="viewModalDeleteBtn" style="background:rgba(248,113,113,0.18);color:#FCA5A5;border:1px solid rgba(248,113,113,0.34);border-radius:10px;"><?= htmlspecialchars(t('delete_client'), ENT_QUOTES, 'UTF-8') ?></button>
                            </div>
                        </div>
                    </div>
                `;
                document.getElementById('clientInfo').innerHTML = html;

                const addVisitBtn = document.getElementById('viewModalAddVisitBtn');
                if (addVisitBtn) {
                    addVisitBtn.onclick = function () {
                        const inst = bootstrap.Modal.getInstance(document.getElementById('viewModal'));
                        if (inst) inst.hide();
                        openEngineerVisits(client.id);
                    };
                }

                const editBtn = document.getElementById('viewModalEditBtn');
                if (editBtn) {
                    editBtn.onclick = function () {
                        const inst = bootstrap.Modal.getInstance(document.getElementById('viewModal'));
                        if (inst) inst.hide();
                        editClient(client.id);
                    };
                }
                const delBtn = document.getElementById('viewModalDeleteBtn');
                if (delBtn) {
                    delBtn.onclick = function () {
                        const inst = bootstrap.Modal.getInstance(document.getElementById('viewModal'));
                        if (inst) inst.hide();
                        deleteClient(client.id, client.first_name);
                    };
                }
                new bootstrap.Modal(document.getElementById('viewModal')).show();
            })
            .catch(error => console.error('Error:', error));
    }

    function sendRenewalSMS(phone, clientName) {
        const cleanPhone = String(phone || '').replace(/\D/g, '');
        fetch(`get_sms_template.php?name=${encodeURIComponent(clientName)}&phone=${encodeURIComponent(phone)}`, { credentials: 'same-origin' })
            .then(response => response.json())
            .then(data => {
                if (!data.success) return;
                const message = data.template;
                const isAndroid = /Android/i.test(navigator.userAgent);
                const isIOS = /iPhone|iPad|iPod/i.test(navigator.userAgent);
                if (isAndroid || isIOS) {
                    window.location.href = `sms:${cleanPhone}${isIOS ? '&' : '?'}body=${encodeURIComponent(message)}`;
                } else {
                    if (confirm(<?= json_encode(t('confirm_sms'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + ` ${phone}?\n\n` + <?= json_encode(t('text'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + `:\n${message}`)) {
                        navigator.clipboard.writeText(message).then(() => {
                            alert(<?= json_encode(t('sms_copied'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + `\n` + <?= json_encode(t('number'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> + `: ${phone}`);
                        }).catch(() => {
                            alert(`${phone}\n${message}`);
                        });
                    }
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert(<?= json_encode(t('error_loading_sms'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
            });
    }

    // ===== Журнал выездов инженера (AJAX модалка по клиенту) =====
    let currentEvClientId = 0;

    function nowLocalDateTimeInput() {
        const d = new Date();
        const pad = n => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }

    function showEvModalAlert(type, msg) {
        const el = document.getElementById('ev_modal_alert');
        if (!el) return;
        const st = type === 'error'
            ? 'background:rgba(248,113,113,0.16);border:1px solid rgba(248,113,113,0.36);color:#FCA5A5;'
            : 'background:rgba(52,211,153,0.14);border:1px solid rgba(52,211,153,0.34);color:#6EE7B7;';
        el.setAttribute('style', 'padding:10px 14px;border-radius:10px;font-size:13px;' + st);
        el.textContent = msg;
        el.classList.remove('d-none');
    }

    function updateClientRowVisitCell(clientId, visitCount, totalCost, latestWork) {
        const cell = document.getElementById(`client-visit-cell-${clientId}`);
        if (!cell) return;
        if (visitCount > 0 || totalCost > 0) {
            const noteHtml = latestWork ? `<div class="tvc-fee-note">${escapeHtml(latestWork)}</div>` : '';
            cell.innerHTML = `<button type="button" class="tvc-fee-badge" style="cursor:pointer;" onclick="openEngineerVisits(${Number(clientId)})">${visitCount > 0 ? visitCount + '× · ' : ''}€${Number(totalCost).toFixed(2)}</button>${noteHtml}`;
        } else {
            cell.innerHTML = '<span style="color:#64748B;">—</span>';
        }
    }

    function renderEngineerVisitsTable(visits, visitCount, totalCost) {
        document.getElementById('ev_modal_count').textContent = String(visitCount || 0);
        document.getElementById('ev_modal_total').textContent = '€' + Number(totalCost || 0).toFixed(2);
        const tbody = document.getElementById('ev_modal_tbody');
        if (!Array.isArray(visits) || visits.length === 0) {
            tbody.innerHTML = '<tr><td colspan="4" class="text-center" style="color:#94A3B8;"><?= htmlspecialchars(tvClientsTr('engineer_visits_empty', 'Выездов инженера пока не записано.'), ENT_QUOTES, 'UTF-8') ?></td></tr>';
            return;
        }
        tbody.innerHTML = visits.map(v => `
            <tr>
                <td style="white-space:nowrap;color:#CBD5E1;">${escapeHtml(String(v.visit_date || '').slice(0, 16))}</td>
                <td>${escapeHtml(v.work_done || '')}</td>
                <td><span class="tvc-fee-badge">€${parseFloat(v.cost || 0).toFixed(2)}</span></td>
                <td class="text-end">
                    <button type="button" class="btn btn-sm btn-glass" style="color:#FCA5A5;border-color:rgba(248,113,113,0.34);" onclick="deleteEngineerVisit(${Number(v.id)})" title="<?= htmlspecialchars(t('delete'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="uil uil-trash"></i>
                    </button>
                </td>
            </tr>
        `).join('');
    }

    function openEngineerVisits(clientId) {
        currentEvClientId = Number(clientId);
        document.getElementById('ev_form_client_id').value = String(currentEvClientId);
        document.getElementById('ev_form_date').value = nowLocalDateTimeInput();
        document.getElementById('ev_form_cost').value = '0.00';
        document.getElementById('ev_form_work_done').value = '';
        document.getElementById('ev_modal_alert').classList.add('d-none');
        document.getElementById('ev_modal_tbody').innerHTML = '<tr><td colspan="4" class="text-center" style="color:#94A3B8;">Загрузка...</td></tr>';

        const modalEl = document.getElementById('engineerVisitsModal');
        const modal = bootstrap.Modal.getOrCreateInstance ? bootstrap.Modal.getOrCreateInstance(modalEl) : new bootstrap.Modal(modalEl);
        modal.show();

        fetch(`../api/engineer_visits.php?action=list&client_id=${encodeURIComponent(currentEvClientId)}`, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-CSRF-Token': tvCsrfToken },
        })
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                showEvModalAlert('error', data.error || 'Ошибка загрузки выездов');
                return;
            }
            document.getElementById('ev_modal_client_name').textContent = (data.client && data.client.first_name) ? data.client.first_name : ('#' + currentEvClientId);
            renderEngineerVisitsTable(data.visits, data.visit_count, data.total_cost);
        })
        .catch(() => showEvModalAlert('error', 'Ошибка сети при загрузке выездов'));
    }

    async function deleteEngineerVisit(visitId) {
        if (!confirm(<?= json_encode(tvClientsTr('engineer_visit_delete_confirm', 'Удалить эту запись выезда?'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)) {
            return;
        }
        try {
            const fd = new FormData();
            fd.append('action', 'delete');
            fd.append('csrf_token', tvCsrfToken);
            fd.append('visit_id', String(visitId));
            const res = await fetch('../api/engineer_visits.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-CSRF-Token': tvCsrfToken },
                body: fd,
            });
            const data = await res.json();
            if (res.ok && data.success) {
                renderEngineerVisitsTable(data.visits, data.visit_count, data.total_cost);
                const latestWork = (data.visits && data.visits.length > 0) ? data.visits[0].work_done : '';
                updateClientRowVisitCell(currentEvClientId, data.visit_count, data.total_cost, latestWork);
                showEvModalAlert('success', <?= json_encode(tvClientsTr('engineer_visit_deleted_success', 'Запись выезда удалена.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
            } else {
                showEvModalAlert('error', (data && data.error) ? data.error : `HTTP ${res.status}`);
            }
        } catch (err) {
            showEvModalAlert('error', 'Ошибка сети при удалении записи');
        }
    }

    const evAddForm = document.getElementById('engineerVisitAddForm');
    if (evAddForm) {
        evAddForm.addEventListener('submit', async function (e) {
            e.preventDefault();
            const submitBtn = document.getElementById('ev_form_submit');
            submitBtn.disabled = true;
            try {
                const fd = new FormData(evAddForm);
                fd.append('action', 'add');
                fd.append('csrf_token', tvCsrfToken);
                const res = await fetch('../api/engineer_visits.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Accept': 'application/json', 'X-CSRF-Token': tvCsrfToken },
                    body: fd,
                });
                const data = await res.json();
                if (res.ok && data.success) {
                    renderEngineerVisitsTable(data.visits, data.visit_count, data.total_cost);
                    const latestWork = (data.visits && data.visits.length > 0) ? data.visits[0].work_done : '';
                    updateClientRowVisitCell(currentEvClientId, data.visit_count, data.total_cost, latestWork);
                    document.getElementById('ev_form_work_done').value = '';
                    document.getElementById('ev_form_cost').value = '0.00';
                    document.getElementById('ev_form_date').value = nowLocalDateTimeInput();
                    showEvModalAlert('success', <?= json_encode(tvClientsTr('engineer_visit_added_success', 'Выезд инженера успешно записан!'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
                } else {
                    showEvModalAlert('error', (data && data.error) ? data.error : `HTTP ${res.status}`);
                }
            } catch (err) {
                showEvModalAlert('error', 'Ошибка сети при сохранении выезда');
            } finally {
                submitBtn.disabled = false;
            }
        });
    }

    window.addEventListener('load', function () {
        if (window.location.hash) {
            const hash = window.location.hash.substring(1);
            if (hash.startsWith('extend-')) {
                const id = hash.split('-')[1];
                if (id) extendSubscription(id);
            } else if (hash.startsWith('edit-')) {
                const id = hash.split('-')[1];
                if (id) editClient(id);
            } else if (hash.startsWith('client-')) {
                const id = hash.split('-')[1];
                if (id) viewClient(id);
            }
        }
    });
</script>
<?php include '../includes/footer.php'; ?>
