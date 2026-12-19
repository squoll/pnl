<?php
/**
 * AJAX endpoint for TV provider live balance checks and manual balance updates.
 * Protected by config/check_auth.php.
 */
require_once dirname(__DIR__) . '/config/check_auth.php';
require_once dirname(__DIR__) . '/lib/ElbrusBalance.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

/**
 * Helper to check if a column exists in tv_providers so we remain backward compatible.
 */
function tvProvidersHasColumn(PDO $conn, string $column): bool
{
    static $columns = null;
    if ($columns === null) {
        $columns = [];
        try {
            $stmt = $conn->query('SHOW COLUMNS FROM tv_providers');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (isset($row['Field'])) {
                    $columns[strtolower((string)$row['Field'])] = true;
                }
            }
        } catch (Throwable $e) {
            return false;
        }
    }
    return isset($columns[strtolower($column)]);
}

/**
 * Update a provider's balance in DB with optional currency & timestamp columns.
 */
function updateProviderBalanceInDb(PDO $conn, int $providerId, float $balance, ?string $currency = null): bool
{
    $sets = ['balance = ?'];
    $params = [$balance];

    if ($currency !== null && tvProvidersHasColumn($conn, 'balance_currency')) {
        $sets[] = 'balance_currency = ?';
        $params[] = $currency;
    }
    if (tvProvidersHasColumn($conn, 'balance_updated_at')) {
        $sets[] = 'balance_updated_at = NOW()';
    }

    $params[] = $providerId;
    $sql = 'UPDATE tv_providers SET ' . implode(', ', $sets) . ' WHERE id = ?';
    $stmt = $conn->prepare($sql);
    return $stmt->execute($params) && $stmt->rowCount() >= 0;
}

/**
 * Load JSON body if Content-Type is application/json, otherwise merge POST/GET params.
 *
 * @return array<string, mixed>
 */
function readRequestInput(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $decoded = json_decode((string)$raw, true);
        if (is_array($decoded)) {
            return array_merge($_GET, $decoded);
        }
    }
    return array_merge($_GET, $_POST);
}

$input = readRequestInput();
$action = (string)($input['action'] ?? 'fetch');

// Handle manual AJAX balance update
if ($action === 'manual_update') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'error' => 'Метод не поддерживается. Используйте POST.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $csrfToken = (string)($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (empty($_SESSION['tv_providers_csrf']) || !hash_equals((string)$_SESSION['tv_providers_csrf'], $csrfToken)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Ошибка проверки безопасности (CSRF). Обновите страницу.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $providerId = isset($input['provider_id']) ? (int)$input['provider_id'] : 0;
    $rawBalance = $input['balance'] ?? $input['new_balance'] ?? null;
    $normalized = is_scalar($rawBalance) ? str_replace([',', ' '], ['.', ''], trim((string)$rawBalance)) : '';

    if ($providerId <= 0 || $normalized === '' || !is_numeric($normalized)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Укажите корректный ID провайдера и числовой баланс.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        require_once dirname(__DIR__) . '/config/db.php';
        if (!isset($conn) || !($conn instanceof PDO)) {
            throw new RuntimeException('Подключение к базе данных недоступно.');
        }

        $amount = round((float)$normalized, 2);
        updateProviderBalanceInDb($conn, $providerId, $amount);

        echo json_encode([
            'success'     => true,
            'provider_id' => $providerId,
            'balance'     => $amount,
            'formatted'   => number_format($amount, 2, '.', ' '),
            'updated_at'  => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error'   => 'Ошибка при сохранении баланса в БД.',
        ], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Default action: live balance fetch from Elbrus
$forceRefresh = !empty($input['refresh']) && $input['refresh'] !== '0' && $input['refresh'] !== 'false';
$providerId = isset($input['provider_id']) ? (int)$input['provider_id'] : 0;
$syncDb = !isset($input['sync_db']) || ($input['sync_db'] !== '0' && $input['sync_db'] !== 'false' && $input['sync_db'] !== false);

$client = new ElbrusBalance();
$result = $client->getBalance($forceRefresh);
$result['synced'] = false;
$result['synced_provider_ids'] = [];

// Sync live fetched balance to tv_providers table when fetch succeeded
if (!empty($result['success']) && $result['balance'] !== null && $syncDb) {
    try {
        require_once dirname(__DIR__) . '/config/db.php';
        if (isset($conn) && $conn instanceof PDO) {
            if ($providerId > 0) {
                if (updateProviderBalanceInDb($conn, $providerId, (float)$result['balance'], (string)$result['currency'])) {
                    $result['synced'] = true;
                    $result['synced_provider_ids'][] = $providerId;
                }
            } else {
                $stmt = $conn->prepare(
                    "SELECT id FROM tv_providers WHERE LOWER(website) LIKE '%elbrus%' OR LOWER(operator) LIKE '%elbrus%'"
                );
                $stmt->execute();
                $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
                foreach ($ids as $id) {
                    $intId = (int)$id;
                    if ($intId > 0 && updateProviderBalanceInDb($conn, $intId, (float)$result['balance'], (string)$result['currency'])) {
                        $result['synced'] = true;
                        $result['synced_provider_ids'][] = $intId;
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Balance fetch itself succeeded; keep DB sync non-fatal
        $result['sync_warning'] = 'Баланс получен, но не удалось синхронизировать с БД.';
    }
}

echo json_encode($result, JSON_UNESCAPED_UNICODE);
