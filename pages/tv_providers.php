<?php
$is_direct_access = !isset($page);

if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Проверка авторизации
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: ' . ($is_direct_access ? '../index.php' : 'index.php'));
    exit();
}

require_once BASE_PATH . '/config/db.php';
require_once BASE_PATH . '/lib/ElbrusBalance.php';

// CSRF-токен для форм на странице провайдеров
if (empty($_SESSION['tv_providers_csrf'])) {
    $_SESSION['tv_providers_csrf'] = bin2hex(random_bytes(24));
}
$csrf_token = $_SESSION['tv_providers_csrf'];

$success_message = null;
$error_message = null;

/**
 * Проверка наличия колонки в таблице tv_providers (для обратной совместимости со старой БД).
 */
$tv_provider_columns = [];
try {
    $colStmt = $conn->query('SHOW COLUMNS FROM tv_providers');
    foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $colRow) {
        if (isset($colRow['Field'])) {
            $tv_provider_columns[strtolower((string)$colRow['Field'])] = true;
        }
    }
} catch (PDOException $e) {
    $error_message = 'Таблица tv_providers недоступна. Выполните установку базы данных через install.php.';
}

$has_currency_col = isset($tv_provider_columns['balance_currency']);
$has_updated_col = isset($tv_provider_columns['balance_updated_at']);

// Обработка формы добавления провайдера
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_provider'])) {
    $posted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $posted_token)) {
        $error_message = 'Ошибка проверки безопасности (CSRF). Обновите страницу и повторите попытку.';
    } else {
        $operator = trim((string)($_POST['operator'] ?? ''));
        $website = trim((string)($_POST['website'] ?? ''));
        $login = trim((string)($_POST['login'] ?? ''));
        $password = trim((string)($_POST['password'] ?? ''));
        $referral_link = trim((string)($_POST['referral_link'] ?? ''));
        $raw_balance = str_replace([',', ' '], ['.', ''], trim((string)($_POST['balance'] ?? '0')));
        $balance = is_numeric($raw_balance) ? round((float)$raw_balance, 2) : 0.00;
        $balance_currency = trim((string)($_POST['balance_currency'] ?? '₽'));
        if (!in_array($balance_currency, ['₽', '€', '$'], true)) {
            $balance_currency = '₽';
        }

        if ($operator === '') {
            $error_message = 'Поле «Оператор» обязательно для заполнения.';
        } else {
            try {
                if ($has_currency_col && $has_updated_col) {
                    $stmt = $conn->prepare(
                        'INSERT INTO tv_providers (operator, website, login, password, referral_link, balance, balance_currency, balance_updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())'
                    );
                    $stmt->execute([$operator, $website, $login, $password, $referral_link, $balance, $balance_currency]);
                } else {
                    $stmt = $conn->prepare(
                        'INSERT INTO tv_providers (operator, website, login, password, referral_link, balance) VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$operator, $website, $login, $password, $referral_link, $balance]);
                }
                $success_message = 'Провайдер успешно добавлен!';
            } catch (PDOException $e) {
                $error_message = 'Ошибка при добавлении провайдера в базу данных.';
            }
        }
    }
}

// Обработка ручного изменения баланса (POST fallback без JS)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_balance'])) {
    $posted_token = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $posted_token)) {
        $error_message = 'Ошибка проверки безопасности (CSRF). Обновите страницу и повторите попытку.';
    } else {
        $provider_id = (int)($_POST['provider_id'] ?? 0);
        $raw_balance = str_replace([',', ' '], ['.', ''], trim((string)($_POST['new_balance'] ?? '')));

        if ($provider_id <= 0 || $raw_balance === '' || !is_numeric($raw_balance)) {
            $error_message = 'Укажите корректное числовое значение баланса.';
        } else {
            $new_balance = round((float)$raw_balance, 2);
            try {
                if ($has_updated_col) {
                    $stmt = $conn->prepare('UPDATE tv_providers SET balance = ?, balance_updated_at = NOW() WHERE id = ?');
                } else {
                    $stmt = $conn->prepare('UPDATE tv_providers SET balance = ? WHERE id = ?');
                }
                $stmt->execute([$new_balance, $provider_id]);
                $success_message = 'Баланс успешно обновлён!';
            } catch (PDOException $e) {
                $error_message = 'Ошибка при обновлении баланса.';
            }
        }
    }
}

// Получение списка провайдеров
$providers = [];
if (!empty($tv_provider_columns)) {
    try {
        $stmt = $conn->query('SELECT * FROM tv_providers ORDER BY id ASC');
        $providers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $error_message = 'Не удалось загрузить список провайдеров.';
    }
}

// Подготовка данных Elbrus (безопасная мета-информация + кэш без блокирующего сетевого запроса при рендере)
$elbrus_client = new ElbrusBalance();
$elbrus_meta = $elbrus_client->getPublicConfig();
$elbrus_cached = $elbrus_client->getCachedBalance();

// Ищем провайдера Elbrus в БД, чтобы показать сохранённый баланс сразу при загрузке
$elbrus_db_provider = null;
foreach ($providers as $prov) {
    $op = (string)($prov['operator'] ?? '');
    $web = (string)($prov['website'] ?? '');
    if (stripos($op, 'elbrus') !== false || stripos($web, 'elbrus') !== false) {
        $elbrus_db_provider = $prov;
        break;
    }
}

$elbrus_initial_balance = null;
$elbrus_initial_currency = '₽';
$elbrus_initial_updated = null;

if ($elbrus_cached !== null && isset($elbrus_cached['balance'])) {
    $elbrus_initial_balance = (float)$elbrus_cached['balance'];
    $elbrus_initial_currency = (string)($elbrus_cached['currency'] ?? '₽');
    $elbrus_initial_updated = (string)($elbrus_cached['updated_at'] ?? '');
} elseif ($elbrus_db_provider !== null) {
    $elbrus_initial_balance = (float)($elbrus_db_provider['balance'] ?? 0);
    $elbrus_initial_currency = (string)($elbrus_db_provider['balance_currency'] ?? '₽');
    $elbrus_initial_updated = !empty($elbrus_db_provider['balance_updated_at'])
        ? (string)$elbrus_db_provider['balance_updated_at']
        : null;
}

$ajax_balance_url = $is_direct_access ? '../ajax/provider_balance.php' : 'ajax/provider_balance.php';

/**
 * Безопасная нормализация URL для href (разрешает только http/https).
 */
if (!function_exists('tvSafeExternalUrl')) {
    function tvSafeExternalUrl(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $raw)) {
            if (preg_match('#^[a-z0-9.-]+\.[a-z]{2,}(/.*)?$#i', $raw)) {
                $raw = 'https://' . $raw;
            } else {
                return null;
            }
        }
        return filter_var($raw, FILTER_VALIDATE_URL) ? $raw : null;
    }
}

$elbrus_balance_href = tvSafeExternalUrl((string)($elbrus_meta['balance_url'] ?? 'https://streaming-elbrus.su/lk/balance'))
    ?? 'https://streaming-elbrus.su/lk/balance';

if ($is_direct_access):
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Управление TV-провайдерами</title>
    <link rel="stylesheet" href="../css/admin.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body class="tv-providers-standalone">
<?php endif; ?>

<style>
body.tv-providers-standalone {
    margin: 0;
    padding: 24px;
    min-height: 100vh;
    color: var(--text-primary, #F8FAFC);
    background:
        radial-gradient(ellipse 80% 50% at 15% 0%, rgba(20, 75, 83, 0.35), transparent 60%),
        radial-gradient(ellipse 60% 45% at 90% 100%, rgba(201, 169, 110, 0.16), transparent 60%),
        linear-gradient(155deg, var(--bg-base, #060B11) 0%, var(--bg-deep, #0A141E) 100%);
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
}
.tv-providers-page {
    max-width: 1280px;
    margin: 0 auto;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    color: var(--text-primary, #F8FAFC);
}
.tv-providers-page * {
    box-sizing: border-box;
}
.tv-providers-page code {
    background: rgba(8, 16, 26, 0.85);
    color: #5EEAD4;
    border: 1px solid rgba(45, 212, 191, 0.22);
    border-radius: 6px;
    padding: 1px 6px;
    font-size: 0.9em;
}
.tv-providers-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 22px;
}
.tv-providers-header h1 {
    margin: 0;
    font-size: 26px;
    font-weight: 700;
    letter-spacing: -0.02em;
    color: var(--text-primary, #F8FAFC);
}
.tv-providers-header h1 .tv-title-gold {
    color: var(--accent-gold, #E7C98A);
}
.tv-providers-count-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 14px;
    border-radius: 9999px;
    font-size: 13px;
    font-weight: 600;
    color: var(--text-secondary, #94A3B8);
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
    font-variant-numeric: tabular-nums;
}
.tv-providers-count-pill strong {
    color: var(--accent-teal, #2DD4BF);
}
.tv-alert {
    padding: 12px 16px;
    border-radius: 12px;
    margin-bottom: 16px;
    font-size: 14px;
    line-height: 1.5;
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}
.tv-alert-success {
    background: rgba(52, 211, 153, 0.12);
    border: 1px solid rgba(52, 211, 153, 0.34);
    color: #A7F3D0;
}
.tv-alert-error {
    background: rgba(248, 113, 113, 0.13);
    border: 1px solid rgba(248, 113, 113, 0.36);
    color: #FECACA;
}
.tv-alert-warning {
    background: rgba(234, 179, 8, 0.13);
    border: 1px solid rgba(212, 175, 106, 0.40);
    color: #FDE68A;
}
.tv-alert-info {
    background: rgba(45, 212, 191, 0.10);
    border: 1px solid rgba(45, 212, 191, 0.28);
    color: #CCFBF1;
}
.elbrus-card {
    position: relative;
    overflow: hidden;
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    border-top-color: rgba(148, 185, 200, 0.22);
    border-radius: 16px;
    padding: 22px 26px;
    margin-bottom: 22px;
    box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    transition: background-color 0.25s ease, border-color 0.25s ease;
}
.elbrus-card::before {
    content: "";
    position: absolute;
    inset: 0;
    pointer-events: none;
    background:
        radial-gradient(circle at 0% 0%, rgba(45, 212, 191, 0.14), transparent 45%),
        radial-gradient(circle at 100% 100%, rgba(212, 175, 106, 0.12), transparent 45%);
}
.elbrus-card > * {
    position: relative;
    z-index: 1;
}
.elbrus-card:hover {
    background: var(--bg-card-hover, rgba(20, 36, 52, 0.86));
    border-color: rgba(45, 212, 191, 0.24);
}
.elbrus-card-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
}
.elbrus-card-title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 0 0 8px 0;
    font-size: 17px;
    font-weight: 600;
    color: var(--text-primary, #F8FAFC);
}
.elbrus-card-title .elbrus-brand-accent {
    color: var(--accent-gold, #E7C98A);
}
.elbrus-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 11px;
    border-radius: 9999px;
    font-size: 12px;
    font-weight: 600;
    letter-spacing: 0.01em;
    border: 1px solid transparent;
}
.elbrus-badge-ok {
    background: rgba(52, 211, 153, 0.16);
    border-color: rgba(52, 211, 153, 0.38);
    color: #34D399;
}
.elbrus-badge-warn {
    background: rgba(234, 179, 8, 0.16);
    border-color: rgba(212, 175, 106, 0.42);
    color: #F2B94B;
}
.elbrus-badge-muted {
    background: rgba(148, 163, 184, 0.14);
    border-color: rgba(148, 163, 184, 0.28);
    color: #CBD5E1;
}
.elbrus-badge-err {
    background: rgba(248, 113, 113, 0.16);
    border-color: rgba(248, 113, 113, 0.38);
    color: #F87171;
}
.elbrus-balance-value {
    font-size: 36px;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    color: var(--text-primary, #F8FAFC);
    text-shadow: 0 0 24px rgba(45, 212, 191, 0.28);
    letter-spacing: -0.02em;
    margin: 6px 0 6px 0;
}
.elbrus-meta {
    font-size: 13px;
    color: var(--text-secondary, #94A3B8);
}
.elbrus-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}
.elbrus-status-box {
    margin-top: 16px;
    margin-bottom: 0;
    display: none;
}
.elbrus-status-box.visible {
    display: block;
}
.tv-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 10px 16px;
    border-radius: 11px;
    border: 1px solid transparent;
    font-size: 14px;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    transition: background 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease, transform 0.15s ease, opacity 0.2s ease;
}
.tv-btn:disabled {
    opacity: 0.6;
    cursor: wait;
}
.tv-btn-primary {
    background: linear-gradient(135deg, rgba(45, 212, 191, 0.28) 0%, rgba(20, 184, 166, 0.22) 100%);
    border-color: rgba(94, 234, 212, 0.55);
    color: #F0FDFA;
    box-shadow: 0 0 18px rgba(45, 212, 191, 0.18), inset 0 1px 0 rgba(255, 255, 255, 0.14);
}
.tv-btn-primary:hover:not(:disabled) {
    background: linear-gradient(135deg, rgba(45, 212, 191, 0.42) 0%, rgba(56, 189, 248, 0.28) 100%);
    border-color: #5EEAD4;
    box-shadow: 0 0 24px rgba(45, 212, 191, 0.32);
    transform: translateY(-1px);
}
.tv-btn-outline {
    background: rgba(10, 19, 29, 0.65);
    border-color: rgba(255, 255, 255, 0.14);
    color: var(--text-primary, #F8FAFC);
}
.tv-btn-outline:hover:not(:disabled) {
    background: rgba(212, 175, 106, 0.12);
    border-color: rgba(212, 175, 106, 0.50);
    color: var(--accent-gold, #E7C98A);
    transform: translateY(-1px);
}
.tv-btn-success {
    background: linear-gradient(135deg, rgba(52, 211, 153, 0.28) 0%, rgba(20, 184, 166, 0.24) 100%);
    border-color: rgba(52, 211, 153, 0.52);
    color: #ECFDF5;
    box-shadow: 0 0 16px rgba(52, 211, 153, 0.16);
}
.tv-btn-success:hover:not(:disabled) {
    background: linear-gradient(135deg, rgba(52, 211, 153, 0.42) 0%, rgba(20, 184, 166, 0.34) 100%);
    border-color: #34D399;
    box-shadow: 0 0 22px rgba(52, 211, 153, 0.28);
    transform: translateY(-1px);
}
.tv-btn-sm {
    padding: 6px 11px;
    font-size: 13px;
    border-radius: 9px;
}
.tv-spinner {
    display: inline-block;
    width: 14px;
    height: 14px;
    border: 2px solid currentColor;
    border-right-color: transparent;
    border-radius: 50%;
    animation: tvSpin 0.7s linear infinite;
}
@keyframes tvSpin {
    to { transform: rotate(360deg); }
}
.tv-accordion-btn {
    width: 100%;
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    color: var(--text-primary, #F8FAFC);
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    border-top-color: rgba(148, 185, 200, 0.18);
    padding: 13px 18px;
    border-radius: 14px;
    font-size: 15px;
    font-weight: 600;
    text-align: left;
    cursor: pointer;
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 14px;
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    box-shadow: 0 6px 20px rgba(0, 0, 0, 0.26);
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;
}
.tv-accordion-btn:hover {
    background: var(--bg-card-hover, rgba(20, 36, 52, 0.86));
    border-color: rgba(45, 212, 191, 0.35);
    color: #5EEAD4;
}
.tv-accordion-panel {
    display: none;
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    border-top-color: rgba(148, 185, 200, 0.18);
    border-radius: 16px;
    padding: 22px;
    margin-bottom: 22px;
    box-shadow: 0 10px 28px rgba(0, 0, 0, 0.34);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
}
.tv-accordion-panel.open {
    display: block;
}
.tv-form-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 15px;
    margin-bottom: 18px;
}
.tv-form-group label {
    display: block;
    font-size: 12px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--text-secondary, #94A3B8);
    margin-bottom: 6px;
}
.tv-form-group input,
.tv-form-group select {
    width: 100%;
    padding: 10px 12px;
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 11px;
    font-size: 14px;
    color: var(--text-primary, #F8FAFC);
    background: var(--bg-input, rgba(8, 16, 26, 0.80));
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
}
.tv-form-group input::placeholder {
    color: var(--text-muted, #64748B);
}
.tv-form-group select option {
    background: #0A141E;
    color: #F8FAFC;
}
.tv-form-group input:focus,
.tv-form-group select:focus {
    outline: none;
    border-color: var(--accent-teal, #2DD4BF);
    box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
}
.tv-password-wrap {
    display: flex;
    gap: 6px;
}
.tv-table-card {
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    border-top-color: rgba(148, 185, 200, 0.18);
    border-radius: 16px;
    overflow: hidden;
    box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
}
.tv-table-scroll {
    overflow-x: auto;
    scrollbar-color: rgba(148, 163, 184, 0.3) transparent;
    scrollbar-width: thin;
}
.tv-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 14px;
    color: var(--text-primary, #F8FAFC);
}
.tv-table th {
    background: rgba(8, 16, 26, 0.72);
    color: var(--text-secondary, #94A3B8);
    font-size: 12px;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    text-align: left;
    padding: 13px 15px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
    white-space: nowrap;
}
.tv-table td {
    padding: 13px 15px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    vertical-align: middle;
    color: var(--text-primary, #F8FAFC);
}
.tv-table tbody tr {
    transition: background-color 0.18s ease;
}
.tv-table tbody tr:hover {
    background: rgba(45, 212, 191, 0.06);
}
.tv-table tbody tr:last-child td {
    border-bottom: none;
}
.tv-table a {
    color: #5EEAD4;
    text-decoration: none;
    transition: color 0.18s ease;
}
.tv-table a:hover {
    color: var(--accent-gold, #E7C98A);
    text-decoration: underline;
}
.tv-balance-cell {
    display: flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
}
.tv-balance-amount {
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    color: var(--accent-teal, #2DD4BF);
    cursor: pointer;
    border-bottom: 1px dashed rgba(45, 212, 191, 0.55);
    transition: color 0.18s ease, border-color 0.18s ease;
}
.tv-balance-amount:hover {
    color: var(--accent-gold, #E7C98A);
    border-bottom-color: rgba(231, 201, 138, 0.65);
}
.tv-inline-update {
    display: flex;
    align-items: center;
    gap: 6px;
    flex-wrap: nowrap;
}
.tv-inline-update input[type="number"] {
    width: 112px;
    padding: 6px 9px;
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 9px;
    font-size: 13px;
    font-variant-numeric: tabular-nums;
    color: var(--text-primary, #F8FAFC);
    background: var(--bg-input, rgba(8, 16, 26, 0.80));
}
.tv-inline-update input[type="number"]:focus {
    outline: none;
    border-color: var(--accent-teal, #2DD4BF);
    box-shadow: 0 0 0 2px rgba(45, 212, 191, 0.18);
}
.tv-muted {
    color: var(--text-muted, #64748B);
    font-size: 13px;
}
.tv-copy-btn {
    background: rgba(8, 16, 26, 0.72);
    color: #CBD5E1;
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 8px;
    padding: 5px 9px;
    font-size: 12px;
    cursor: pointer;
    max-width: 220px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    display: inline-block;
    transition: background-color 0.18s ease, border-color 0.18s ease, color 0.18s ease;
}
.tv-copy-btn:hover {
    background: rgba(45, 212, 191, 0.14);
    border-color: rgba(45, 212, 191, 0.42);
    color: #F0FDFA;
}
.tv-empty-state {
    padding: 32px 24px;
    text-align: center;
    color: var(--text-secondary, #94A3B8);
    font-size: 14px;
}
.tv-toast {
    position: fixed;
    right: 22px;
    bottom: 22px;
    z-index: 9999;
    background: rgba(10, 19, 29, 0.92);
    color: #F8FAFC;
    border: 1px solid rgba(45, 212, 191, 0.40);
    padding: 11px 18px;
    border-radius: 12px;
    font-size: 14px;
    box-shadow: 0 12px 30px rgba(0, 0, 0, 0.48), 0 0 20px rgba(45, 212, 191, 0.14);
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
    opacity: 0;
    pointer-events: none;
    transform: translateY(10px);
    transition: opacity 0.2s, transform 0.2s;
}
.tv-toast.show {
    opacity: 1;
    transform: translateY(0);
}
@media (max-width: 640px) {
    .elbrus-card {
        padding: 18px;
    }
    .elbrus-balance-value {
        font-size: 28px;
    }
}
</style>

<div class="tv-providers-page" data-ajax-url="<?= htmlspecialchars($ajax_balance_url, ENT_QUOTES, 'UTF-8') ?>" data-csrf="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
    <div class="tv-providers-header">
        <h1>TV-<span class="tv-title-gold">провайдеры</span></h1>
        <span class="tv-providers-count-pill">Всего провайдеров: <strong><?= count($providers) ?></strong></span>
    </div>

    <?php if ($success_message !== null): ?>
        <div class="tv-alert tv-alert-success"><?= htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($error_message !== null): ?>
        <div class="tv-alert tv-alert-error"><?= htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- Карточка живого баланса Streaming-Elbrus -->
    <div class="elbrus-card" id="elbrus-balance-card">
        <div class="elbrus-card-top">
            <div>
                <h2 class="elbrus-card-title">
                    <span>Баланс <span class="elbrus-brand-accent">Streaming-Elbrus</span></span>
                    <?php if (!empty($elbrus_meta['configured'])): ?>
                        <span class="elbrus-badge <?= !empty($elbrus_meta['has_api']) ? 'elbrus-badge-ok' : 'elbrus-badge-muted' ?>" id="elbrus-status-badge">
                            <?= !empty($elbrus_meta['has_api']) ? 'API настроен' : 'Логин настроен' ?>
                        </span>
                    <?php else: ?>
                        <span class="elbrus-badge elbrus-badge-warn" id="elbrus-status-badge">Не настроен</span>
                    <?php endif; ?>
                </h2>

                <div class="elbrus-balance-value" id="elbrus-balance-value">
                    <?php if ($elbrus_initial_balance !== null): ?>
                        <?= htmlspecialchars(number_format($elbrus_initial_balance, 2, '.', ' ') . ' ' . $elbrus_initial_currency, ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        — ₽
                    <?php endif; ?>
                </div>

                <div class="elbrus-meta" id="elbrus-last-updated">
                    <?php if ($elbrus_initial_updated): ?>
                        Последнее обновление: <?= htmlspecialchars($elbrus_initial_updated, ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        Баланс ещё не синхронизировался автоматически
                    <?php endif; ?>
                    <?php if (!empty($elbrus_meta['email_masked'])): ?>
                        &nbsp;·&nbsp; Аккаунт: <?= htmlspecialchars((string)$elbrus_meta['email_masked'], ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="elbrus-actions">
                <button type="button" class="tv-btn tv-btn-primary" id="btn-check-elbrus-balance">
                    Проверить баланс
                </button>
                <a href="<?= htmlspecialchars($elbrus_balance_href, ENT_QUOTES, 'UTF-8') ?>"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="tv-btn tv-btn-outline">
                    Открыть ЛК баланса ↗
                </a>
            </div>
        </div>

        <?php if (empty($elbrus_meta['configured'])): ?>
            <div class="tv-alert tv-alert-info elbrus-status-box visible" id="elbrus-status-box">
                Интеграция Elbrus не настроена. Для автоматической проверки укажите секцию <code>elbrus</code>
                (<code>api_url</code> / <code>api_key</code> или <code>email</code> / <code>password</code>)
                в файле <code>config/local.php</code>. Вы также можете открыть ЛК вручную и ввести баланс в таблице ниже.
            </div>
        <?php else: ?>
            <div class="tv-alert elbrus-status-box" id="elbrus-status-box"></div>
        <?php endif; ?>
    </div>

    <!-- Аккордеон для добавления нового провайдера -->
    <button type="button" class="tv-accordion-btn" id="tv-add-provider-toggle" aria-expanded="false">
        <span>+ Добавить нового провайдера</span>
        <span id="tv-add-provider-arrow">▾</span>
    </button>
    <div class="tv-accordion-panel" id="tv-add-provider-panel">
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <div class="tv-form-grid">
                <div class="tv-form-group">
                    <label for="tv-operator">Оператор *</label>
                    <input type="text" id="tv-operator" name="operator" placeholder="Например, Streaming-Elbrus" required>
                </div>
                <div class="tv-form-group">
                    <label for="tv-website">Сайт</label>
                    <input type="text" id="tv-website" name="website" placeholder="https://streaming-elbrus.su">
                </div>
                <div class="tv-form-group">
                    <label for="tv-login">Логин</label>
                    <input type="text" id="tv-login" name="login" autocomplete="off">
                </div>
                <div class="tv-form-group">
                    <label for="tv-password">Пароль</label>
                    <div class="tv-password-wrap">
                        <input type="password" id="tv-password" name="password" autocomplete="new-password">
                        <button type="button" class="tv-btn tv-btn-outline tv-btn-sm" id="tv-toggle-new-pass" title="Показать/скрыть пароль">👁</button>
                    </div>
                </div>
                <div class="tv-form-group">
                    <label for="tv-referral">Реферальная ссылка</label>
                    <input type="text" id="tv-referral" name="referral_link" placeholder="https://...">
                </div>
                <div class="tv-form-group">
                    <label for="tv-balance">Начальный баланс</label>
                    <input type="number" id="tv-balance" name="balance" step="0.01" value="0.00">
                </div>
                <?php if ($has_currency_col): ?>
                <div class="tv-form-group">
                    <label for="tv-currency">Валюта</label>
                    <select id="tv-currency" name="balance_currency">
                        <option value="₽">₽ (RUB)</option>
                        <option value="€">€ (EUR)</option>
                        <option value="$">$ (USD)</option>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <button type="submit" name="add_provider" class="tv-btn tv-btn-success">Добавить провайдера</button>
        </form>
    </div>

    <!-- Таблица провайдеров -->
    <div class="tv-table-card">
        <div class="tv-table-scroll">
            <?php if (!empty($providers)): ?>
                <table class="tv-table">
                    <thead>
                        <tr>
                            <th>Оператор</th>
                            <th>Сайт</th>
                            <th>Логин</th>
                            <th>Пароль</th>
                            <th>Реферальная ссылка</th>
                            <th>Баланс</th>
                            <th>Обновлён</th>
                            <th>Обновление баланса</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($providers as $provider):
                            $pid = (int)$provider['id'];
                            $opName = (string)($provider['operator'] ?? '');
                            $webRaw = (string)($provider['website'] ?? '');
                            $webHref = tvSafeExternalUrl($webRaw);
                            $refRaw = (string)($provider['referral_link'] ?? '');
                            $balanceVal = (float)($provider['balance'] ?? 0);
                            $currencyVal = (string)($provider['balance_currency'] ?? '₽');
                            $updatedAt = (string)($provider['balance_updated_at'] ?? '');
                            $hasPassword = trim((string)($provider['password'] ?? '')) !== '';
                            $isElbrus = stripos($opName, 'elbrus') !== false || stripos($webRaw, 'elbrus') !== false;
                        ?>
                            <tr data-provider-row="<?= $pid ?>" data-is-elbrus="<?= $isElbrus ? '1' : '0' ?>">
                                <td><strong><?= htmlspecialchars($opName, ENT_QUOTES, 'UTF-8') ?></strong></td>
                                <td>
                                    <?php if ($webHref !== null): ?>
                                        <a href="<?= htmlspecialchars($webHref, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">
                                            <?= htmlspecialchars($webRaw, ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                    <?php elseif ($webRaw !== ''): ?>
                                        <?= htmlspecialchars($webRaw, ENT_QUOTES, 'UTF-8') ?>
                                    <?php else: ?>
                                        <span class="tv-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?= trim((string)($provider['login'] ?? '')) !== ''
                                        ? htmlspecialchars((string)$provider['login'], ENT_QUOTES, 'UTF-8')
                                        : '<span class="tv-muted">—</span>' ?>
                                </td>
                                <td>
                                    <?php if ($hasPassword): ?>
                                        <span class="tv-muted" title="Пароль скрыт в целях безопасности">••••••••</span>
                                    <?php else: ?>
                                        <span class="tv-muted">Не задан</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($refRaw !== ''): ?>
                                        <button type="button"
                                                class="tv-copy-btn"
                                                data-copy="<?= htmlspecialchars($refRaw, ENT_QUOTES, 'UTF-8') ?>"
                                                title="Нажмите, чтобы скопировать ссылку">
                                            <?= htmlspecialchars($refRaw, ENT_QUOTES, 'UTF-8') ?>
                                        </button>
                                    <?php else: ?>
                                        <span class="tv-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="tv-balance-cell">
                                        <span class="tv-balance-amount"
                                              data-edit-provider="<?= $pid ?>"
                                              data-balance-value="<?= htmlspecialchars(number_format($balanceVal, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                              data-currency="<?= htmlspecialchars($currencyVal, ENT_QUOTES, 'UTF-8') ?>"
                                              title="Нажмите, чтобы заполнить поле редактирования">
                                            <?= htmlspecialchars(number_format($balanceVal, 2, '.', ' ') . ' ' . $currencyVal, ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <?php if ($isElbrus): ?>
                                            <button type="button"
                                                    class="tv-btn tv-btn-outline tv-btn-sm js-sync-provider"
                                                    data-provider-id="<?= $pid ?>"
                                                    title="Проверить живой баланс Elbrus">
                                                ↻
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <span class="tv-muted" data-updated-cell="<?= $pid ?>">
                                        <?= $updatedAt !== '' ? htmlspecialchars($updatedAt, ENT_QUOTES, 'UTF-8') : '—' ?>
                                    </span>
                                </td>
                                <td>
                                    <form method="POST" class="tv-inline-update js-manual-balance-form" data-provider-id="<?= $pid ?>">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="provider_id" value="<?= $pid ?>">
                                        <input type="hidden" name="update_balance" value="1">
                                        <input type="number"
                                               name="new_balance"
                                               step="0.01"
                                               value="<?= htmlspecialchars(number_format($balanceVal, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                               placeholder="Баланс"
                                               data-balance-input="<?= $pid ?>"
                                               required>
                                        <button type="submit" name="update_balance" class="tv-btn tv-btn-primary tv-btn-sm">
                                            Сохранить
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <div class="tv-empty-state">
                    Провайдеры пока не добавлены. Нажмите «+ Добавить нового провайдера» выше.
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="tv-toast" id="tv-providers-toast" role="status" aria-live="polite"></div>

<script>
(function () {
    const root = document.querySelector('.tv-providers-page');
    if (!root) return;

    const ajaxUrl = root.dataset.ajaxUrl || 'ajax/provider_balance.php';
    const csrfToken = root.dataset.csrf || '';
    const toastEl = document.getElementById('tv-providers-toast');
    const balanceValueEl = document.getElementById('elbrus-balance-value');
    const lastUpdatedEl = document.getElementById('elbrus-last-updated');
    const statusBadgeEl = document.getElementById('elbrus-status-badge');
    const statusBoxEl = document.getElementById('elbrus-status-box');
    const checkBtn = document.getElementById('btn-check-elbrus-balance');

    let toastTimer = null;
    function showToast(message) {
        if (!toastEl) return;
        toastEl.textContent = message;
        toastEl.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            toastEl.classList.remove('show');
        }, 3000);
    }

    function setStatusBox(type, text) {
        if (!statusBoxEl) return;
        statusBoxEl.className = 'tv-alert elbrus-status-box visible tv-alert-' + type;
        statusBoxEl.textContent = text;
    }

    function setBadge(kind, text) {
        if (!statusBadgeEl) return;
        statusBadgeEl.className = 'elbrus-badge elbrus-badge-' + kind;
        statusBadgeEl.textContent = text;
    }

    function updateRowBalance(providerId, amount, currency, updatedAt) {
        const displayEl = root.querySelector('[data-edit-provider="' + providerId + '"]');
        const inputEl = root.querySelector('[data-balance-input="' + providerId + '"]');
        const updatedEl = root.querySelector('[data-updated-cell="' + providerId + '"]');
        const num = Number(amount);
        if (isNaN(num)) return;

        const curr = currency || (displayEl ? displayEl.dataset.currency : '₽') || '₽';
        const formatted = num.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' ' + curr;

        if (displayEl) {
            displayEl.textContent = formatted;
            displayEl.dataset.balanceValue = num.toFixed(2);
            displayEl.dataset.currency = curr;
        }
        if (inputEl) {
            inputEl.value = num.toFixed(2);
        }
        if (updatedEl && updatedAt) {
            updatedEl.textContent = updatedAt;
        }
        const rowEl = root.querySelector('[data-provider-row="' + providerId + '"]');
        if (rowEl && rowEl.dataset.isElbrus === '1') {
            if (balanceValueEl) {
                balanceValueEl.textContent = formatted;
            }
            if (lastUpdatedEl && updatedAt) {
                lastUpdatedEl.textContent = 'Последнее обновление: ' + updatedAt;
            }
        }
    }

    async function fetchElbrusBalance(options) {
        const opts = options || {};
        const triggerBtn = opts.button || checkBtn;
        const origHtml = triggerBtn ? triggerBtn.innerHTML : '';

        if (triggerBtn) {
            triggerBtn.disabled = true;
            triggerBtn.innerHTML = '<span class="tv-spinner"></span> Проверка...';
        }

        const params = new URLSearchParams();
        params.set('action', 'fetch');
        params.set('refresh', opts.refresh ? '1' : '0');
        if (opts.providerId) {
            params.set('provider_id', String(opts.providerId));
        }

        try {
            const resp = await fetch(ajaxUrl + '?' + params.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });

            const contentType = resp.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) {
                setBadge('err', 'Ошибка сессии');
                setStatusBox('error', 'Сессия истекла или сервер вернул неожиданный ответ. Перезагрузите страницу и войдите снова.');
                return;
            }

            const data = await resp.json();

            if (data.success) {
                if (balanceValueEl) {
                    balanceValueEl.textContent = data.formatted || (Number(data.balance).toFixed(2) + ' ' + (data.currency || '₽'));
                }
                if (lastUpdatedEl) {
                    const suffix = data.cached ? ' (из кэша)' : '';
                    lastUpdatedEl.textContent = 'Последнее обновление: ' + (data.updated_at || 'только что') + suffix;
                }
                setBadge('ok', data.source === 'api' ? 'Актуально (API)' : 'Актуально');
                setStatusBox('success', 'Баланс успешно получен' + (data.synced ? ' и сохранён в базе данных.' : '.'));

                if (Array.isArray(data.synced_provider_ids)) {
                    data.synced_provider_ids.forEach(function (id) {
                        updateRowBalance(id, data.balance, data.currency, data.updated_at);
                    });
                }
                showToast('Баланс Elbrus обновлён');
            } else if (data.blocked_by_antibot || data.code === 'antibot_blocked') {
                setBadge('warn', 'Заблокировано anti-bot');
                setStatusBox(
                    'warning',
                    data.error || 'Сайт streaming-elbrus.su защищён anti-DDoS/anti-bot проверкой, которая блокирует автоматический вход. Откройте ЛК баланса по кнопке справа или настройте официальный API (api_url) в config/local.php.'
                );
            } else if (data.code === 'not_configured') {
                setBadge('warn', 'Не настроен');
                setStatusBox('info', data.error || 'Укажите настройки Elbrus в config/local.php.');
            } else {
                setBadge('err', 'Ошибка');
                setStatusBox('error', data.error || 'Не удалось получить баланс Elbrus.');
            }
        } catch (err) {
            setBadge('err', 'Ошибка сети');
            setStatusBox('error', 'Ошибка при обращении к серверу панели. Проверьте подключение.');
        } finally {
            if (triggerBtn) {
                triggerBtn.disabled = false;
                triggerBtn.innerHTML = origHtml;
            }
        }
    }

    if (checkBtn) {
        checkBtn.addEventListener('click', function () {
            fetchElbrusBalance({ refresh: true, button: checkBtn });
        });
    }

    // Кнопки синхронизации в строках таблицы (для провайдеров Elbrus)
    root.querySelectorAll('.js-sync-provider').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const pid = btn.dataset.providerId;
            fetchElbrusBalance({ refresh: true, providerId: pid, button: btn });
        });
    });

    // Аккордеон добавления провайдера
    const toggleBtn = document.getElementById('tv-add-provider-toggle');
    const panelEl = document.getElementById('tv-add-provider-panel');
    const arrowEl = document.getElementById('tv-add-provider-arrow');
    if (toggleBtn && panelEl) {
        toggleBtn.addEventListener('click', function () {
            const isOpen = panelEl.classList.toggle('open');
            toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            if (arrowEl) {
                arrowEl.textContent = isOpen ? '▴' : '▾';
            }
        });
    }

    // Показать/скрыть пароль в форме добавления
    const togglePassBtn = document.getElementById('tv-toggle-new-pass');
    const newPassInput = document.getElementById('tv-password');
    if (togglePassBtn && newPassInput) {
        togglePassBtn.addEventListener('click', function () {
            newPassInput.type = newPassInput.type === 'password' ? 'text' : 'password';
        });
    }

    // Безопасное копирование реферальной ссылки
    root.querySelectorAll('.tv-copy-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const text = btn.dataset.copy || '';
            if (!text) return;
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    showToast('Реферальная ссылка скопирована');
                }, function () {
                    showToast('Не удалось скопировать ссылку');
                });
            } else {
                const ta = document.createElement('textarea');
                ta.value = text;
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                try {
                    document.execCommand('copy');
                    showToast('Реферальная ссылка скопирована');
                } catch (e) {
                    showToast('Не удалось скопировать ссылку');
                }
                document.body.removeChild(ta);
            }
        });
    });

    // Клик по балансу в строке фокусирует именно поле этой строки
    root.querySelectorAll('[data-edit-provider]').forEach(function (el) {
        el.addEventListener('click', function () {
            const pid = el.dataset.editProvider;
            const input = root.querySelector('[data-balance-input="' + pid + '"]');
            if (input) {
                input.value = el.dataset.balanceValue || input.value;
                input.focus();
                input.select();
            }
        });
    });

    // AJAX-сохранение ручного баланса (с сохранением стандартного POST fallback)
    root.querySelectorAll('.js-manual-balance-form').forEach(function (form) {
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const pid = form.dataset.providerId;
            const input = form.querySelector('input[name="new_balance"]');
            const submitBtn = form.querySelector('button[type="submit"]');
            if (!pid || !input) return;

            const origText = submitBtn ? submitBtn.textContent : '';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.textContent = '...';
            }

            try {
                const resp = await fetch(ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': csrfToken
                    },
                    body: JSON.stringify({
                        action: 'manual_update',
                        provider_id: Number(pid),
                        balance: input.value,
                        csrf_token: csrfToken
                    })
                });
                const data = await resp.json();
                if (data && data.success) {
                    updateRowBalance(pid, data.balance, null, data.updated_at);
                    showToast('Баланс сохранён');
                } else {
                    showToast((data && data.error) ? data.error : 'Ошибка сохранения баланса');
                }
            } catch (err) {
                // Fallback на обычную отправку формы
                form.submit();
            } finally {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.textContent = origText;
                }
            }
        });
    });
})();
</script>

<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
