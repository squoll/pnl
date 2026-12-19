<?php
/**
 * api/provider_balance.php — Auth + fail-closed CSRF protected JSON endpoint
 * for TV provider live balance checks (ElbrusBalance) and manual balance updates.
 */
require_once dirname(__DIR__) . '/includes/auth.php';
require_once dirname(__DIR__) . '/includes/ElbrusBalance.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (!function_exists('isLoggedIn') || !isLoggedIn()) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'code'    => 'unauthorized',
        'error'   => 'Требуется авторизация. Обновите страницу и войдите снова.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Parse JSON request body when sent, merged with POST/GET parameters.
 *
 * @return array<string, mixed>
 */
function iptvReadProviderInput(): array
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

/**
 * Backward-compatible column check on tv_providers.
 */
function iptvProvidersHasColumn(PDO $db, string $column): bool
{
    static $cols = null;
    if ($cols === null) {
        $cols = [];
        try {
            $stmt = $db->query('SHOW COLUMNS FROM tv_providers');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (isset($row['Field'])) {
                    $cols[strtolower((string)$row['Field'])] = true;
                }
            }
        } catch (Throwable $e) {
            return false;
        }
    }
    return isset($cols[strtolower($column)]);
}

/**
 * Update provider balance (and optional currency/timestamp columns when present).
 */
function iptvUpdateProviderBalance(PDO $db, int $providerId, float $balance, ?string $currency = null): bool
{
    $sets = ['balance = ?'];
    $params = [$balance];

    if ($currency !== null && iptvProvidersHasColumn($db, 'balance_currency')) {
        $sets[] = 'balance_currency = ?';
        $params[] = $currency;
    }
    if (iptvProvidersHasColumn($db, 'balance_updated_at')) {
        $sets[] = 'balance_updated_at = NOW()';
    }

    $params[] = $providerId;
    $sql = 'UPDATE tv_providers SET ' . implode(', ', $sets) . ' WHERE id = ?';
    $stmt = $db->prepare($sql);
    return $stmt->execute($params);
}

$input = iptvReadProviderInput();
$action = (string)($input['action'] ?? 'fetch');

// Fail-closed CSRF verification for all actions (both fetch+DB sync and manual_update)
$csrfToken = (string)($input['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if (empty($_SESSION['csrf_token']) || !hash_equals((string)$_SESSION['csrf_token'], $csrfToken)) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'code'    => 'csrf_invalid',
        'error'   => 'Ошибка проверки безопасности (CSRF). Обновите страницу и повторите попытку.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$db = isset($conn) && $conn instanceof PDO ? $conn : (isset($pdo) && $pdo instanceof PDO ? $pdo : null);

// Manual balance update via AJAX
if ($action === 'manual_update') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'success' => false,
            'code'    => 'method_not_allowed',
            'error'   => 'Метод не поддерживается. Используйте POST.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $providerId = isset($input['provider_id']) ? (int)$input['provider_id'] : 0;
    $rawBalance = $input['balance'] ?? $input['new_balance'] ?? null;
    $normalized = is_scalar($rawBalance) ? str_replace([',', ' ', "\xC2\xA0"], ['.', '', ''], trim((string)$rawBalance)) : '';

    $currency = null;
    if (isset($input['currency']) && is_scalar($input['currency'])) {
        $cand = trim((string)$input['currency']);
        if (in_array($cand, ['₽', '€', '$'], true)) {
            $currency = $cand;
        }
    }

    if ($providerId <= 0 || $normalized === '' || !is_numeric($normalized)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'code'    => 'invalid_input',
            'error'   => 'Укажите корректный ID провайдера и числовой баланс.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($db === null) {
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'code'    => 'db_unavailable',
            'error'   => 'Подключение к базе данных недоступно.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $amount = round((float)$normalized, 2);
        iptvUpdateProviderBalance($db, $providerId, $amount, $currency);

        echo json_encode([
            'success'     => true,
            'provider_id' => $providerId,
            'balance'     => $amount,
            'currency'    => $currency,
            'formatted'   => number_format($amount, 2, '.', ' '),
            'updated_at'  => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('Provider manual_update error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'code'    => 'db_error',
            'error'   => 'Ошибка при сохранении баланса в базе данных.',
        ], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// Default action: live balance fetch from Elbrus (+ optional DB sync)
$forceRefresh = !empty($input['refresh']) && $input['refresh'] !== '0' && $input['refresh'] !== 'false';
$providerId = isset($input['provider_id']) ? (int)$input['provider_id'] : 0;
$syncDb = !isset($input['sync_db']) || ($input['sync_db'] !== '0' && $input['sync_db'] !== 'false' && $input['sync_db'] !== false);

$client = new ElbrusBalance();
$result = $client->getBalance($forceRefresh);
$result['synced'] = false;
$result['synced_provider_ids'] = [];

if (!empty($result['success']) && $result['balance'] !== null && $syncDb && $db !== null) {
    try {
        if ($providerId > 0) {
            if (iptvUpdateProviderBalance($db, $providerId, (float)$result['balance'], (string)$result['currency'])) {
                $result['synced'] = true;
                $result['synced_provider_ids'][] = $providerId;
            }
        } else {
            $stmt = $db->prepare(
                "SELECT id FROM tv_providers WHERE LOWER(website) LIKE '%elbrus%' OR LOWER(operator) LIKE '%elbrus%'"
            );
            $stmt->execute();
            $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                $intId = (int)$id;
                if ($intId > 0 && iptvUpdateProviderBalance($db, $intId, (float)$result['balance'], (string)$result['currency'])) {
                    $result['synced'] = true;
                    $result['synced_provider_ids'][] = $intId;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('Provider balance DB sync error: ' . $e->getMessage());
        $result['sync_warning'] = 'Баланс получен, но не удалось синхронизировать с БД.';
    }
}

echo json_encode($result, JSON_UNESCAPED_UNICODE);
