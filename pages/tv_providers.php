<?php
// pages/tv_providers.php — Управление провайдерами с балансом Elbrus и ручным/AJAX обновлением
include_once '../includes/auth.php';

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: ../login.php');
    exit();
}

require_once '../includes/i18n.php';
require_once '../includes/ElbrusBalance.php';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = (string)$_SESSION['csrf_token'];

/**
 * Helper for i18n keys with safe fallback if key is not translated.
 */
if (!function_exists('tvProvT')) {
    function tvProvT(string $key, string $fallback): string
    {
        $val = t($key);
        return ($val !== '' && $val !== $key) ? (string)$val : $fallback;
    }
}

/**
 * Safe external URL validator (allows only http/https).
 */
if (!function_exists('iptvSafeProviderUrl')) {
    function iptvSafeProviderUrl(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (!preg_match('~^https?://~i', $raw)) {
            if (preg_match('~^[a-z0-9.-]+\.[a-z]{2,}(/.*)?$~i', $raw)) {
                $raw = 'https://' . $raw;
            } else {
                return null;
            }
        }
        return filter_var($raw, FILTER_VALIDATE_URL) ? $raw : null;
    }
}

$error = null;
$success = null;

// Определяем опциональные колонки tv_providers для обратной совместимости
$tv_provider_cols = [];
try {
    $colStmt = $conn->query('SHOW COLUMNS FROM tv_providers');
    foreach ($colStmt->fetchAll(PDO::FETCH_ASSOC) as $colRow) {
        if (isset($colRow['Field'])) {
            $tv_provider_cols[strtolower((string)$colRow['Field'])] = true;
        }
    }
} catch (PDOException $e) {
    error_log('Error inspecting tv_providers columns: ' . $e->getMessage());
}
$has_currency_col = isset($tv_provider_cols['balance_currency']);
$has_updated_col = isset($tv_provider_cols['balance_updated_at']);

// Удаление провайдера
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_provider'])) {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $csrf)) {
        $error = tvProvT('invalid_csrf_token', 'Неверный токен безопасности');
    } else {
        $provider_id = (int)($_POST['provider_id'] ?? 0);
        if ($provider_id <= 0) {
            $error = tvProvT('error_provider_delete', 'Ошибка при удалении провайдера');
        } else {
            try {
                // Защита от случайного удаления провайдера с привязанными клиентами
                $cntStmt = $conn->prepare('SELECT COUNT(*) FROM tv_clients WHERE provider_id = ?');
                $cntStmt->execute([$provider_id]);
                $clientCount = (int)$cntStmt->fetchColumn();

                if ($clientCount > 0) {
                    $error = 'Невозможно удалить провайдера: к нему привязано клиентов: ' . $clientCount . '. Сначала измените провайдера у этих клиентов.';
                } else {
                    $stmt = $conn->prepare('DELETE FROM tv_providers WHERE id = ?');
                    $stmt->execute([$provider_id]);
                    $success = tvProvT('provider_delete_success', 'Провайдер успешно удален!');
                }
            } catch (PDOException $e) {
                error_log('Error deleting provider: ' . $e->getMessage());
                $error = tvProvT('error_provider_delete', 'Ошибка при удалении провайдера');
            }
        }
    }
}

// Добавление провайдера
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_provider'])) {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $csrf)) {
        $error = tvProvT('invalid_csrf_token', 'Неверный токен безопасности');
    } else {
        $operator = trim((string)($_POST['operator'] ?? ''));
        $website = trim((string)($_POST['website'] ?? ''));
        $login = trim((string)($_POST['login'] ?? ''));
        $password = trim((string)($_POST['password'] ?? ''));
        $referral_link = trim((string)($_POST['referral_link'] ?? ''));
        $rawBalance = str_replace([',', ' ', "\xC2\xA0"], ['.', '', ''], trim((string)($_POST['balance'] ?? '0')));
        $balance = is_numeric($rawBalance) ? round((float)$rawBalance, 2) : 0.00;
        $balance_currency = trim((string)($_POST['balance_currency'] ?? '₽'));
        if (!in_array($balance_currency, ['₽', '€', '$'], true)) {
            $balance_currency = '₽';
        }

        if ($website !== '' && !preg_match('~^https?://~i', $website)) {
            $website = 'https://' . $website;
        }
        if ($referral_link !== '' && !preg_match('~^https?://~i', $referral_link)) {
            $referral_link = 'https://' . $referral_link;
        }

        if ($operator === '') {
            $error = tvProvT('error_operator_required', 'Название оператора обязательно для заполнения');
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
                $success = tvProvT('provider_add_success', 'Провайдер успешно добавлен!');
            } catch (PDOException $e) {
                error_log('Error adding provider: ' . $e->getMessage());
                $error = tvProvT('error_provider_add', 'Ошибка при добавлении провайдера');
            }
        }
    }
}

// Ручное обновление баланса (POST fallback без JS)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_balance'])) {
    $csrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrf_token, $csrf)) {
        $error = tvProvT('invalid_csrf_token', 'Неверный токен безопасности');
    } else {
        $provider_id = (int)($_POST['provider_id'] ?? 0);
        $rawBalance = str_replace([',', ' ', "\xC2\xA0"], ['.', '', ''], trim((string)($_POST['new_balance'] ?? '')));
        $currency = trim((string)($_POST['balance_currency'] ?? ''));

        if ($provider_id <= 0 || $rawBalance === '' || !is_numeric($rawBalance)) {
            $error = 'Укажите корректное числовое значение баланса.';
        } else {
            $new_balance = round((float)$rawBalance, 2);
            try {
                $sets = ['balance = ?'];
                $params = [$new_balance];
                if ($has_currency_col && in_array($currency, ['₽', '€', '$'], true)) {
                    $sets[] = 'balance_currency = ?';
                    $params[] = $currency;
                }
                if ($has_updated_col) {
                    $sets[] = 'balance_updated_at = NOW()';
                }
                $params[] = $provider_id;
                $stmt = $conn->prepare('UPDATE tv_providers SET ' . implode(', ', $sets) . ' WHERE id = ?');
                $stmt->execute($params);
                $success = tvProvT('provider_balance_updated', 'Баланс успешно обновлён!');
            } catch (PDOException $e) {
                error_log('Error updating provider balance: ' . $e->getMessage());
                $error = 'Ошибка при обновлении баланса провайдера.';
            }
        }
    }
}

// Загрузка актуального списка провайдеров
$providers = [];
try {
    $stmt = $conn->query('SELECT * FROM tv_providers ORDER BY operator ASC, id ASC');
    $providers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Error loading providers: ' . $e->getMessage());
    $error = tvProvT('error_providers_load', 'Ошибка загрузки провайдеров');
}

// Инициализация клиента Elbrus (только безопасная мета-информация + локальный кэш без сетевой задержки)
$elbrus_client = new ElbrusBalance();
$elbrus_meta = $elbrus_client->getPublicConfig();
$elbrus_cached = $elbrus_client->getCachedBalance();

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

$elbrus_balance_href = iptvSafeProviderUrl((string)($elbrus_meta['balance_url'] ?? 'https://streaming-elbrus.su/lk/balance'))
    ?? 'https://streaming-elbrus.su/lk/balance';

$i18n_antibot_fallback = tvProvT(
    'provider_balance_antibot',
    'Сайт streaming-elbrus.su защищён anti-DDoS/anti-bot проверкой, которая блокирует автоматический вход. Настройте официальный API (api_url) в config/local.php или откройте ЛК вручную.'
);
$i18n_not_configured = tvProvT(
    'provider_balance_not_configured',
    'Интеграция Elbrus не настроена. Укажите секцию elbrus (api_url/api_key или email/password) в config/local.php либо обновите баланс вручную ниже.'
);

include '../includes/header.php';
?>

<style>
.iptv-providers-page {
    color: var(--text-primary, #F8FAFC);
}
.iptv-providers-page code {
    background: rgba(8, 16, 26, 0.85);
    color: #5EEAD4;
    border: 1px solid rgba(45, 212, 191, 0.24);
    border-radius: 6px;
    padding: 1px 6px;
    font-size: 0.88em;
}
.iptv-prov-hero {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding: 20px 24px;
    margin-bottom: 22px;
    border-radius: 16px;
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    border-top-color: rgba(148, 185, 200, 0.20);
    box-shadow: 0 10px 28px rgba(0, 0, 0, 0.34);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
}
.iptv-prov-hero h1 {
    margin: 0;
    font-size: 1.55rem;
    font-weight: 700;
    letter-spacing: -0.02em;
    color: var(--text-primary, #F8FAFC);
}
.iptv-prov-hero h1 .gold-accent {
    color: var(--accent-gold-light, #E7C98A);
}
.iptv-prov-count-pill {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 7px 14px;
    border-radius: 9999px;
    font-size: 0.85rem;
    font-weight: 600;
    color: var(--text-secondary, #94A3B8);
    background: rgba(8, 16, 26, 0.72);
    border: 1px solid rgba(255, 255, 255, 0.10);
    font-variant-numeric: tabular-nums;
}
.iptv-prov-count-pill strong {
    color: var(--accent-teal, #2DD4BF);
}
.iptv-prov-alert {
    padding: 13px 17px;
    border-radius: 12px;
    margin-bottom: 18px;
    font-size: 0.92rem;
    line-height: 1.5;
    backdrop-filter: blur(12px);
    -webkit-backdrop-filter: blur(12px);
}
.iptv-prov-alert-success {
    background: rgba(52, 211, 153, 0.13);
    border: 1px solid rgba(52, 211, 153, 0.36);
    color: #A7F3D0;
}
.iptv-prov-alert-danger {
    background: rgba(248, 113, 113, 0.14);
    border: 1px solid rgba(248, 113, 113, 0.38);
    color: #FECACA;
}
.iptv-prov-alert-warning {
    background: rgba(234, 179, 8, 0.13);
    border: 1px solid rgba(212, 175, 106, 0.42);
    color: #FDE68A;
}
.iptv-prov-alert-info {
    background: rgba(45, 212, 191, 0.11);
    border: 1px solid rgba(45, 212, 191, 0.30);
    color: #CCFBF1;
}
.iptv-glass-card {
    position: relative;
    overflow: hidden;
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    border-top-color: rgba(148, 185, 200, 0.20);
    border-radius: 16px;
    box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    backdrop-filter: blur(18px);
    -webkit-backdrop-filter: blur(18px);
    transition: background-color 0.22s ease, border-color 0.22s ease;
}
.iptv-glass-card:hover {
    background: var(--bg-card-hover, rgba(20, 36, 52, 0.86));
    border-color: rgba(45, 212, 191, 0.22);
}
.iptv-elbrus-card {
    padding: 22px 26px;
    margin-bottom: 22px;
}
.iptv-elbrus-card::before {
    content: "";
    position: absolute;
    inset: 0;
    pointer-events: none;
    background:
        radial-gradient(circle at 0% 0%, rgba(45, 212, 191, 0.15), transparent 46%),
        radial-gradient(circle at 100% 100%, rgba(212, 175, 106, 0.14), transparent 46%);
}
.iptv-elbrus-card > * {
    position: relative;
    z-index: 1;
}
.iptv-elbrus-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
}
.iptv-elbrus-title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin: 0 0 8px 0;
    font-size: 1.08rem;
    font-weight: 600;
    color: var(--text-primary, #F8FAFC);
}
.iptv-elbrus-title .brand-gold {
    color: var(--accent-gold-light, #E7C98A);
}
.iptv-status-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 11px;
    border-radius: 9999px;
    font-size: 0.76rem;
    font-weight: 600;
    border: 1px solid transparent;
}
.iptv-status-ok {
    background: rgba(52, 211, 153, 0.16);
    border-color: rgba(52, 211, 153, 0.38);
    color: #34D399;
}
.iptv-status-warn {
    background: rgba(234, 179, 8, 0.16);
    border-color: rgba(212, 175, 106, 0.42);
    color: #F2B94B;
}
.iptv-status-muted {
    background: rgba(148, 163, 184, 0.14);
    border-color: rgba(148, 163, 184, 0.28);
    color: #CBD5E1;
}
.iptv-status-err {
    background: rgba(248, 113, 113, 0.16);
    border-color: rgba(248, 113, 113, 0.38);
    color: #F87171;
}
.iptv-elbrus-balance {
    font-size: 2.2rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.02em;
    color: var(--text-primary, #F8FAFC);
    text-shadow: 0 0 24px rgba(45, 212, 191, 0.28);
    margin: 4px 0 6px 0;
}
.iptv-elbrus-meta {
    font-size: 0.84rem;
    color: var(--text-secondary, #94A3B8);
}
.iptv-elbrus-status-box {
    margin-top: 15px;
    margin-bottom: 0;
    display: none;
}
.iptv-elbrus-status-box.visible {
    display: block;
}
.iptv-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 9px 16px;
    border-radius: 11px;
    border: 1px solid transparent;
    font-size: 0.88rem;
    font-weight: 600;
    cursor: pointer;
    text-decoration: none;
    transition: background 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease, transform 0.15s ease, opacity 0.2s ease;
}
.iptv-btn:disabled {
    opacity: 0.6;
    cursor: wait;
}
.iptv-btn-teal {
    background: linear-gradient(135deg, rgba(45, 212, 191, 0.28) 0%, rgba(20, 184, 166, 0.22) 100%);
    border-color: rgba(94, 234, 212, 0.55);
    color: #F0FDFA;
    box-shadow: 0 0 18px rgba(45, 212, 191, 0.18), inset 0 1px 0 rgba(255, 255, 255, 0.14);
}
.iptv-btn-teal:hover:not(:disabled) {
    background: linear-gradient(135deg, rgba(45, 212, 191, 0.42) 0%, rgba(56, 189, 248, 0.28) 100%);
    border-color: #5EEAD4;
    color: #FFFFFF;
    box-shadow: 0 0 24px rgba(45, 212, 191, 0.32);
    transform: translateY(-1px);
}
.iptv-btn-glass {
    background: rgba(10, 19, 29, 0.66);
    border-color: rgba(255, 255, 255, 0.14);
    color: var(--text-primary, #F8FAFC);
}
.iptv-btn-glass:hover:not(:disabled) {
    background: rgba(212, 175, 106, 0.13);
    border-color: rgba(212, 175, 106, 0.48);
    color: var(--accent-gold-light, #E7C98A);
    transform: translateY(-1px);
}
.iptv-btn-emerald {
    background: linear-gradient(135deg, rgba(52, 211, 153, 0.28) 0%, rgba(20, 184, 166, 0.24) 100%);
    border-color: rgba(52, 211, 153, 0.52);
    color: #ECFDF5;
    box-shadow: 0 0 16px rgba(52, 211, 153, 0.16);
}
.iptv-btn-emerald:hover:not(:disabled) {
    background: linear-gradient(135deg, rgba(52, 211, 153, 0.42) 0%, rgba(20, 184, 166, 0.34) 100%);
    border-color: #34D399;
    color: #FFFFFF;
    transform: translateY(-1px);
}
.iptv-btn-coral {
    background: rgba(248, 113, 113, 0.14);
    border-color: rgba(248, 113, 113, 0.38);
    color: #FCA5A5;
}
.iptv-btn-coral:hover:not(:disabled) {
    background: rgba(248, 113, 113, 0.26);
    border-color: #F87171;
    color: #FEE2E2;
}
.iptv-btn-sm {
    padding: 6px 11px;
    font-size: 0.82rem;
    border-radius: 9px;
}
.iptv-spinner {
    display: inline-block;
    width: 14px;
    height: 14px;
    border: 2px solid currentColor;
    border-right-color: transparent;
    border-radius: 50%;
    animation: iptvProvSpin 0.7s linear infinite;
}
@keyframes iptvProvSpin {
    to { transform: rotate(360deg); }
}
.iptv-prov-accordion-toggle {
    width: 100%;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 14px 20px;
    margin-bottom: 14px;
    border-radius: 14px;
    background: var(--bg-card, rgba(16, 29, 43, 0.72));
    border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
    border-top-color: rgba(148, 185, 200, 0.18);
    color: var(--text-primary, #F8FAFC);
    font-size: 0.96rem;
    font-weight: 600;
    cursor: pointer;
    box-shadow: 0 6px 20px rgba(0, 0, 0, 0.28);
    backdrop-filter: blur(16px);
    -webkit-backdrop-filter: blur(16px);
    transition: background-color 0.2s ease, border-color 0.2s ease, color 0.2s ease;
}
.iptv-prov-accordion-toggle:hover {
    background: var(--bg-card-hover, rgba(20, 36, 52, 0.86));
    border-color: rgba(45, 212, 191, 0.36);
    color: #5EEAD4;
}
.iptv-prov-accordion-panel {
    display: none;
    padding: 22px;
    margin-bottom: 24px;
}
.iptv-prov-accordion-panel.open {
    display: block;
}
.iptv-providers-page .form-label {
    font-size: 0.78rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: var(--text-secondary, #94A3B8);
    margin-bottom: 6px;
}
.iptv-providers-page .form-control,
.iptv-providers-page .form-select {
    background-color: var(--bg-input, rgba(8, 16, 26, 0.80));
    border: 1px solid rgba(255, 255, 255, 0.12);
    border-radius: 11px;
    color: var(--text-primary, #F8FAFC);
    color-scheme: dark;
}
.iptv-providers-page .form-control::placeholder {
    color: var(--text-muted, #64748B);
}
.iptv-providers-page .form-control:focus,
.iptv-providers-page .form-select:focus {
    background-color: rgba(8, 16, 26, 0.92);
    border-color: var(--accent-teal, #2DD4BF);
    color: var(--text-primary, #F8FAFC);
    box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
}
.iptv-providers-page .form-select option {
    background-color: #0A141E;
    color: #F8FAFC;
}
.iptv-provider-card-header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 15px 20px;
    background: rgba(8, 16, 26, 0.56);
    border-bottom: 1px solid rgba(255, 255, 255, 0.08);
}
.iptv-provider-card-header h5 {
    margin: 0;
    font-size: 1.05rem;
    font-weight: 700;
    color: var(--text-primary, #F8FAFC);
    display: flex;
    align-items: center;
    gap: 8px;
}
.iptv-provider-elbrus-tag {
    font-size: 0.7rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    padding: 2px 8px;
    border-radius: 9999px;
    color: var(--accent-gold-light, #E7C98A);
    background: rgba(212, 175, 106, 0.16);
    border: 1px solid rgba(212, 175, 106, 0.36);
}
.iptv-provider-card-body {
    padding: 18px 20px;
}
.iptv-provider-meta-row {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
    padding: 7px 0;
    border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    font-size: 0.9rem;
}
.iptv-provider-meta-row:last-of-type {
    border-bottom: none;
}
.iptv-provider-meta-label {
    color: var(--text-secondary, #94A3B8);
    font-weight: 500;
}
.iptv-provider-meta-val {
    color: var(--text-primary, #F8FAFC);
    text-align: right;
    word-break: break-word;
}
.iptv-provider-meta-val a {
    color: #5EEAD4;
    text-decoration: none;
}
.iptv-provider-meta-val a:hover {
    color: var(--accent-gold-light, #E7C98A);
    text-decoration: underline;
}
.iptv-balance-box {
    margin: 14px 0;
    padding: 14px 16px;
    border-radius: 12px;
    background: rgba(8, 16, 26, 0.62);
    border: 1px solid rgba(45, 212, 191, 0.22);
}
.iptv-balance-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 10px;
}
.iptv-balance-figure {
    font-size: 1.38rem;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    color: var(--accent-teal, #2DD4BF);
    cursor: pointer;
    border-bottom: 1px dashed rgba(45, 212, 191, 0.50);
}
.iptv-balance-figure:hover {
    color: var(--accent-gold-light, #E7C98A);
    border-bottom-color: rgba(231, 201, 138, 0.65);
}
.iptv-balance-updated {
    font-size: 0.78rem;
    color: var(--text-muted, #64748B);
}
.iptv-balance-form {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}
.iptv-balance-form input[type="number"] {
    flex: 1 1 120px;
    min-width: 110px;
    font-variant-numeric: tabular-nums;
}
.iptv-balance-form select {
    width: 82px;
    flex: 0 0 auto;
}
.iptv-ref-group {
    display: flex;
    gap: 8px;
    margin-top: 12px;
}
.iptv-ref-group input {
    flex: 1 1 auto;
    font-size: 0.84rem;
}
.iptv-empty-providers {
    padding: 36px 24px;
    text-align: center;
    color: var(--text-secondary, #94A3B8);
}
.iptv-prov-toast {
    position: fixed;
    right: 22px;
    bottom: 76px;
    z-index: 1080;
    background: rgba(10, 19, 29, 0.94);
    color: #F8FAFC;
    border: 1px solid rgba(45, 212, 191, 0.42);
    padding: 11px 18px;
    border-radius: 12px;
    font-size: 0.88rem;
    box-shadow: 0 12px 30px rgba(0, 0, 0, 0.50), 0 0 20px rgba(45, 212, 191, 0.15);
    backdrop-filter: blur(14px);
    -webkit-backdrop-filter: blur(14px);
    opacity: 0;
    pointer-events: none;
    transform: translateY(10px);
    transition: opacity 0.2s ease, transform 0.2s ease;
}
.iptv-prov-toast.show {
    opacity: 1;
    transform: translateY(0);
}
</style>

<div class="p-3 p-md-4 iptv-providers-page"
     data-api-url="../api/provider_balance.php"
     data-csrf="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>"
     data-antibot-fallback="<?= htmlspecialchars($i18n_antibot_fallback, ENT_QUOTES, 'UTF-8') ?>"
     data-not-configured="<?= htmlspecialchars($i18n_not_configured, ENT_QUOTES, 'UTF-8') ?>">

    <!-- Заголовок -->
    <div class="iptv-prov-hero">
        <h1>
            <i class="uil-briefcase-alt me-2" style="color: var(--accent-gold-light, #E7C98A);"></i>
            <?= htmlspecialchars(tvProvT('providers_manage', 'Управление провайдерами'), ENT_QUOTES, 'UTF-8') ?>
        </h1>
        <span class="iptv-prov-count-pill">
            <?= htmlspecialchars(tvProvT('providers_total', 'Всего провайдеров'), ENT_QUOTES, 'UTF-8') ?>:
            <strong><?= count($providers) ?></strong>
        </span>
    </div>

    <?php if ($error !== null): ?>
        <div class="iptv-prov-alert iptv-prov-alert-danger"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($success !== null): ?>
        <div class="iptv-prov-alert iptv-prov-alert-success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- Карточка живого баланса Streaming-Elbrus -->
    <div class="iptv-glass-card iptv-elbrus-card" id="elbrus-balance-card">
        <div class="iptv-elbrus-top">
            <div>
                <h2 class="iptv-elbrus-title">
                    <span><?= htmlspecialchars(tvProvT('provider_balance_live_title', 'Баланс Streaming-Elbrus'), ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if (!empty($elbrus_meta['configured'])): ?>
                        <span class="iptv-status-pill <?= !empty($elbrus_meta['has_api']) ? 'iptv-status-ok' : 'iptv-status-muted' ?>" id="elbrus-status-badge">
                            <?= !empty($elbrus_meta['has_api']) ? 'API настроен' : 'Логин настроен' ?>
                        </span>
                    <?php else: ?>
                        <span class="iptv-status-pill iptv-status-warn" id="elbrus-status-badge">Не настроен</span>
                    <?php endif; ?>
                </h2>

                <div class="iptv-elbrus-balance" id="elbrus-balance-value">
                    <?php if ($elbrus_initial_balance !== null): ?>
                        <?= htmlspecialchars(number_format($elbrus_initial_balance, 2, '.', ' ') . ' ' . $elbrus_initial_currency, ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        — ₽
                    <?php endif; ?>
                </div>

                <div class="iptv-elbrus-meta" id="elbrus-last-updated">
                    <?php if ($elbrus_initial_updated): ?>
                        Обновлено: <?= htmlspecialchars($elbrus_initial_updated, ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        Баланс ещё не синхронизировался автоматически
                    <?php endif; ?>
                    <?php if (!empty($elbrus_meta['email_masked'])): ?>
                        &nbsp;·&nbsp; Аккаунт: <?= htmlspecialchars((string)$elbrus_meta['email_masked'], ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="iptv-btn iptv-btn-teal" id="btn-check-elbrus-balance">
                    <i class="uil-sync"></i>
                    <span><?= htmlspecialchars(tvProvT('provider_balance_check', 'Проверить баланс'), ENT_QUOTES, 'UTF-8') ?></span>
                </button>
                <a href="<?= htmlspecialchars($elbrus_balance_href, ENT_QUOTES, 'UTF-8') ?>"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="iptv-btn iptv-btn-glass">
                    <i class="uil-external-link-alt"></i>
                    <span><?= htmlspecialchars(tvProvT('provider_balance_open_lk', 'Открыть ЛК баланса'), ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            </div>
        </div>

        <?php if (empty($elbrus_meta['configured'])): ?>
            <div class="iptv-prov-alert iptv-prov-alert-info iptv-elbrus-status-box visible" id="elbrus-status-box">
                <?= htmlspecialchars($i18n_not_configured, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php else: ?>
            <div class="iptv-prov-alert iptv-elbrus-status-box" id="elbrus-status-box"></div>
        <?php endif; ?>
    </div>

    <!-- Сворачиваемая форма добавления провайдера -->
    <button type="button" class="iptv-prov-accordion-toggle" id="iptv-add-provider-toggle" aria-expanded="false">
        <span><i class="uil-plus-circle me-2" style="color: var(--accent-teal, #2DD4BF);"></i><?= htmlspecialchars(tvProvT('provider_add', 'Добавить провайдера'), ENT_QUOTES, 'UTF-8') ?></span>
        <span id="iptv-add-provider-arrow">▾</span>
    </button>
    <div class="iptv-glass-card iptv-prov-accordion-panel" id="iptv-add-provider-panel">
        <form method="POST">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="prov-operator"><?= htmlspecialchars(tvProvT('operator_name', 'Название оператора'), ENT_QUOTES, 'UTF-8') ?> *</label>
                    <input type="text" id="prov-operator" name="operator" class="form-control" placeholder="Streaming-Elbrus" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="prov-website"><?= htmlspecialchars(tvProvT('website', 'Вебсайт'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="url" id="prov-website" name="website" class="form-control" placeholder="https://streaming-elbrus.su">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="prov-login"><?= htmlspecialchars(tvProvT('login_label', 'Логин'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="text" id="prov-login" name="login" class="form-control" autocomplete="off">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="prov-password"><?= htmlspecialchars(tvProvT('password_label', 'Пароль'), ENT_QUOTES, 'UTF-8') ?></label>
                    <div class="d-flex gap-2">
                        <input type="password" id="prov-password" name="password" class="form-control" autocomplete="new-password">
                        <button type="button" class="iptv-btn iptv-btn-glass iptv-btn-sm" id="iptv-toggle-new-pass" title="Показать/скрыть пароль">
                            <i class="uil-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="prov-referral"><?= htmlspecialchars(tvProvT('referral_link', 'Реферальная ссылка'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="url" id="prov-referral" name="referral_link" class="form-control" placeholder="https://">
                </div>
                <div class="<?= $has_currency_col ? 'col-md-4' : 'col-md-6' ?>">
                    <label class="form-label" for="prov-balance"><?= htmlspecialchars(tvProvT('balance_eur', 'Баланс'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="number" step="0.01" id="prov-balance" name="balance" class="form-control" value="0.00">
                </div>
                <?php if ($has_currency_col): ?>
                    <div class="col-md-2">
                        <label class="form-label" for="prov-currency">Валюта</label>
                        <select id="prov-currency" name="balance_currency" class="form-select">
                            <option value="₽">₽</option>
                            <option value="€">€</option>
                            <option value="$">$</option>
                        </select>
                    </div>
                <?php endif; ?>
                <div class="col-12 mt-3">
                    <button type="submit" name="add_provider" class="iptv-btn iptv-btn-emerald w-100">
                        <i class="uil-check-circle"></i>
                        <span><?= htmlspecialchars(tvProvT('add_provider_btn', 'Добавить провайдера'), ENT_QUOTES, 'UTF-8') ?></span>
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Список провайдеров -->
    <?php if (empty($providers)): ?>
        <div class="iptv-glass-card iptv-empty-providers">
            Провайдеры пока не добавлены. Нажмите «<?= htmlspecialchars(tvProvT('provider_add', 'Добавить провайдера'), ENT_QUOTES, 'UTF-8') ?>» выше.
        </div>
    <?php else: ?>
        <div class="row g-4">
            <?php foreach ($providers as $provider):
                $pid = (int)($provider['id'] ?? 0);
                $operatorName = (string)($provider['operator'] ?? '');
                $websiteRaw = (string)($provider['website'] ?? '');
                $websiteHref = iptvSafeProviderUrl($websiteRaw);
                $loginRaw = (string)($provider['login'] ?? '');
                $hasPassword = trim((string)($provider['password'] ?? '')) !== '';
                $refRaw = (string)($provider['referral_link'] ?? '');
                $balanceVal = (float)($provider['balance'] ?? 0);
                $currencyVal = (string)($provider['balance_currency'] ?? '₽');
                if ($currencyVal === '') {
                    $currencyVal = '₽';
                }
                $updatedAt = (string)($provider['balance_updated_at'] ?? '');
                $isElbrus = stripos($operatorName, 'elbrus') !== false || stripos($websiteRaw, 'elbrus') !== false;
            ?>
                <div class="col-lg-6">
                    <div class="iptv-glass-card h-100" data-provider-card="<?= $pid ?>" data-is-elbrus="<?= $isElbrus ? '1' : '0' ?>">
                        <div class="iptv-provider-card-header">
                            <h5>
                                <span><?= htmlspecialchars($operatorName, ENT_QUOTES, 'UTF-8') ?></span>
                                <?php if ($isElbrus): ?>
                                    <span class="iptv-provider-elbrus-tag">Elbrus</span>
                                <?php endif; ?>
                            </h5>
                            <form method="POST"
                                  class="d-inline js-delete-provider-form"
                                  data-confirm="<?= htmlspecialchars(tvProvT('delete_provider_confirm', 'Вы уверены, что хотите удалить этого провайдера?'), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="provider_id" value="<?= $pid ?>">
                                <button type="submit" name="delete_provider" class="iptv-btn iptv-btn-coral iptv-btn-sm">
                                    <i class="uil-trash-alt"></i>
                                    <span><?= htmlspecialchars(tvProvT('delete_provider', 'Удалить'), ENT_QUOTES, 'UTF-8') ?></span>
                                </button>
                            </form>
                        </div>

                        <div class="iptv-provider-card-body">
                            <?php if ($websiteRaw !== ''): ?>
                                <div class="iptv-provider-meta-row">
                                    <span class="iptv-provider-meta-label"><?= htmlspecialchars(tvProvT('website', 'Вебсайт'), ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="iptv-provider-meta-val">
                                        <?php if ($websiteHref !== null): ?>
                                            <a href="<?= htmlspecialchars($websiteHref, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer">
                                                <?= htmlspecialchars($websiteRaw, ENT_QUOTES, 'UTF-8') ?>
                                            </a>
                                        <?php else: ?>
                                            <?= htmlspecialchars($websiteRaw, ENT_QUOTES, 'UTF-8') ?>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            <?php endif; ?>

                            <?php if ($loginRaw !== ''): ?>
                                <div class="iptv-provider-meta-row">
                                    <span class="iptv-provider-meta-label"><?= htmlspecialchars(tvProvT('login_label', 'Логин'), ENT_QUOTES, 'UTF-8') ?></span>
                                    <span class="iptv-provider-meta-val"><?= htmlspecialchars($loginRaw, ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            <?php endif; ?>

                            <div class="iptv-provider-meta-row">
                                <span class="iptv-provider-meta-label"><?= htmlspecialchars(tvProvT('password_label', 'Пароль'), ENT_QUOTES, 'UTF-8') ?></span>
                                <span class="iptv-provider-meta-val" style="color: var(--text-muted, #64748B);" title="Пароль скрыт в целях безопасности">
                                    <?= $hasPassword ? '••••••••' : 'Не задан' ?>
                                </span>
                            </div>

                            <!-- Блок баланса с ручным/AJAX редактированием и live-синхронизацией -->
                            <div class="iptv-balance-box">
                                <div class="iptv-balance-top">
                                    <div>
                                        <span class="iptv-balance-figure"
                                              data-balance-display="<?= $pid ?>"
                                              data-balance-value="<?= htmlspecialchars(number_format($balanceVal, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                              data-currency="<?= htmlspecialchars($currencyVal, ENT_QUOTES, 'UTF-8') ?>"
                                              title="Нажмите для быстрого редактирования">
                                            <?= htmlspecialchars(number_format($balanceVal, 2, '.', ' ') . ' ' . $currencyVal, ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <div class="iptv-balance-updated" data-updated-label="<?= $pid ?>">
                                            <?= $updatedAt !== '' ? ('Обновлено: ' . htmlspecialchars($updatedAt, ENT_QUOTES, 'UTF-8')) : 'Ручной ввод / синхронизация' ?>
                                        </div>
                                    </div>
                                    <?php if ($isElbrus): ?>
                                        <button type="button"
                                                class="iptv-btn iptv-btn-glass iptv-btn-sm js-sync-provider-card"
                                                data-provider-id="<?= $pid ?>"
                                                title="<?= htmlspecialchars(tvProvT('provider_balance_check', 'Проверить баланс'), ENT_QUOTES, 'UTF-8') ?>">
                                            <i class="uil-sync"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>

                                <form method="POST" class="iptv-balance-form js-manual-balance-form" data-provider-id="<?= $pid ?>">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="provider_id" value="<?= $pid ?>">
                                    <input type="hidden" name="update_balance" value="1">
                                    <input type="number"
                                           name="new_balance"
                                           step="0.01"
                                           class="form-control form-control-sm"
                                           value="<?= htmlspecialchars(number_format($balanceVal, 2, '.', ''), ENT_QUOTES, 'UTF-8') ?>"
                                           data-balance-input="<?= $pid ?>"
                                           required>
                                    <?php if ($has_currency_col): ?>
                                        <select name="balance_currency" class="form-select form-select-sm" data-currency-select="<?= $pid ?>">
                                            <option value="₽" <?= $currencyVal === '₽' ? 'selected' : '' ?>>₽</option>
                                            <option value="€" <?= $currencyVal === '€' ? 'selected' : '' ?>>€</option>
                                            <option value="$" <?= $currencyVal === '$' ? 'selected' : '' ?>>$</option>
                                        </select>
                                    <?php endif; ?>
                                    <button type="submit" class="iptv-btn iptv-btn-teal iptv-btn-sm">
                                        <?= htmlspecialchars(tvProvT('provider_balance_update', 'Обновить'), ENT_QUOTES, 'UTF-8') ?>
                                    </button>
                                </form>
                            </div>

                            <?php if ($refRaw !== ''): ?>
                                <div class="iptv-ref-group">
                                    <input type="text"
                                           class="form-control form-control-sm"
                                           value="<?= htmlspecialchars($refRaw, ENT_QUOTES, 'UTF-8') ?>"
                                           readonly>
                                    <button type="button"
                                            class="iptv-btn iptv-btn-glass iptv-btn-sm js-copy-ref"
                                            data-copy="<?= htmlspecialchars($refRaw, ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="uil-copy"></i>
                                        <span><?= htmlspecialchars(tvProvT('copy_btn', 'Копировать'), ENT_QUOTES, 'UTF-8') ?></span>
                                    </button>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="iptv-prov-toast" id="iptv-prov-toast" role="status" aria-live="polite"></div>

<script>
(function () {
    const root = document.querySelector('.iptv-providers-page');
    if (!root) return;

    const apiUrl = root.dataset.apiUrl || '../api/provider_balance.php';
    const csrfToken = root.dataset.csrf || '';
    const antibotFallback = root.dataset.antibotFallback || 'Anti-bot protection blocked automated login.';
    const notConfiguredMsg = root.dataset.notConfigured || 'Elbrus integration is not configured.';

    const toastEl = document.getElementById('iptv-prov-toast');
    const balanceValueEl = document.getElementById('elbrus-balance-value');
    const lastUpdatedEl = document.getElementById('elbrus-last-updated');
    const statusBadgeEl = document.getElementById('elbrus-status-badge');
    const statusBoxEl = document.getElementById('elbrus-status-box');
    const checkBtn = document.getElementById('btn-check-elbrus-balance');

    let toastTimer = null;
    function showToast(msg) {
        if (!toastEl) return;
        toastEl.textContent = msg;
        toastEl.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () {
            toastEl.classList.remove('show');
        }, 3000);
    }

    function setBadge(kind, text) {
        if (!statusBadgeEl) return;
        statusBadgeEl.className = 'iptv-status-pill iptv-status-' + kind;
        statusBadgeEl.textContent = text;
    }

    function setStatusBox(type, text) {
        if (!statusBoxEl) return;
        statusBoxEl.className = 'iptv-prov-alert iptv-elbrus-status-box visible iptv-prov-alert-' + type;
        statusBoxEl.textContent = text;
    }

    function formatMoney(num, currency) {
        return Number(num).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' ' + (currency || '₽');
    }

    function updateProviderCardUI(providerId, amount, currency, updatedAt) {
        const num = Number(amount);
        if (isNaN(num)) return;

        const displayEl = root.querySelector('[data-balance-display="' + providerId + '"]');
        const inputEl = root.querySelector('[data-balance-input="' + providerId + '"]');
        const selectEl = root.querySelector('[data-currency-select="' + providerId + '"]');
        const updatedEl = root.querySelector('[data-updated-label="' + providerId + '"]');
        const cardEl = root.querySelector('[data-provider-card="' + providerId + '"]');

        const curr = currency || (selectEl ? selectEl.value : '') || (displayEl ? displayEl.dataset.currency : '₽') || '₽';
        const formatted = formatMoney(num, curr);

        if (displayEl) {
            displayEl.textContent = formatted;
            displayEl.dataset.balanceValue = num.toFixed(2);
            displayEl.dataset.currency = curr;
        }
        if (inputEl) {
            inputEl.value = num.toFixed(2);
        }
        if (selectEl && currency) {
            selectEl.value = currency;
        }
        if (updatedEl && updatedAt) {
            updatedEl.textContent = 'Обновлено: ' + updatedAt;
        }
        if (cardEl && cardEl.dataset.isElbrus === '1') {
            if (balanceValueEl) {
                balanceValueEl.textContent = formatted;
            }
            if (lastUpdatedEl && updatedAt) {
                lastUpdatedEl.textContent = 'Обновлено: ' + updatedAt;
            }
        }
    }

    async function checkElbrusBalance(opts) {
        const options = opts || {};
        const btn = options.button || checkBtn;
        const origHtml = btn ? btn.innerHTML : '';

        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="iptv-spinner"></span> Проверка...';
        }

        try {
            const payload = {
                action: 'fetch',
                refresh: options.refresh ? 1 : 0,
                csrf_token: csrfToken
            };
            if (options.providerId) {
                payload.provider_id = Number(options.providerId);
            }

            const resp = await fetch(apiUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify(payload)
            });

            const contentType = resp.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) {
                setBadge('err', 'Ошибка сессии');
                setStatusBox('danger', 'Сессия истекла или сервер вернул неожиданный ответ. Перезагрузите страницу и войдите снова.');
                return;
            }

            const data = await resp.json();

            if (data.success) {
                if (balanceValueEl) {
                    balanceValueEl.textContent = data.formatted || formatMoney(data.balance, data.currency);
                }
                if (lastUpdatedEl) {
                    const suffix = data.cached ? ' (из кэша)' : '';
                    lastUpdatedEl.textContent = 'Обновлено: ' + (data.updated_at || 'только что') + suffix;
                }
                setBadge('ok', data.source === 'api' ? 'Актуально (API)' : 'Актуально');
                setStatusBox('success', 'Баланс успешно получен' + (data.synced ? ' и сохранён в базе данных.' : '.'));

                if (Array.isArray(data.synced_provider_ids)) {
                    data.synced_provider_ids.forEach(function (id) {
                        updateProviderCardUI(id, data.balance, data.currency, data.updated_at);
                    });
                }
                showToast('Баланс Elbrus обновлён');
            } else if (data.blocked_by_antibot || data.code === 'antibot_blocked') {
                setBadge('warn', 'Заблокировано anti-bot');
                setStatusBox('warning', data.error || antibotFallback);
            } else if (data.code === 'not_configured') {
                setBadge('warn', 'Не настроен');
                setStatusBox('info', data.error || notConfiguredMsg);
            } else {
                setBadge('err', 'Ошибка');
                setStatusBox('danger', data.error || 'Не удалось получить баланс Elbrus.');
            }
        } catch (err) {
            setBadge('err', 'Ошибка сети');
            setStatusBox('danger', 'Ошибка подключения к серверу панели.');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = origHtml;
            }
        }
    }

    if (checkBtn) {
        checkBtn.addEventListener('click', function () {
            checkElbrusBalance({ refresh: true, button: checkBtn });
        });
    }

    root.querySelectorAll('.js-sync-provider-card').forEach(function (btn) {
        btn.addEventListener('click', function () {
            checkElbrusBalance({ refresh: true, providerId: btn.dataset.providerId, button: btn });
        });
    });

    // Сворачиваемая форма добавления
    const toggleBtn = document.getElementById('iptv-add-provider-toggle');
    const panelEl = document.getElementById('iptv-add-provider-panel');
    const arrowEl = document.getElementById('iptv-add-provider-arrow');
    if (toggleBtn && panelEl) {
        toggleBtn.addEventListener('click', function () {
            const isOpen = panelEl.classList.toggle('open');
            toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            if (arrowEl) {
                arrowEl.textContent = isOpen ? '▴' : '▾';
            }
        });
    }

    // Показать/скрыть пароль при добавлении
    const togglePassBtn = document.getElementById('iptv-toggle-new-pass');
    const newPassInput = document.getElementById('prov-password');
    if (togglePassBtn && newPassInput) {
        togglePassBtn.addEventListener('click', function () {
            newPassInput.type = newPassInput.type === 'password' ? 'text' : 'password';
        });
    }

    // Подтверждение удаления (без inline JS)
    root.querySelectorAll('.js-delete-provider-form').forEach(function (form) {
        form.addEventListener('submit', function (e) {
            const msg = form.dataset.confirm || 'Удалить провайдера?';
            if (!window.confirm(msg)) {
                e.preventDefault();
            }
        });
    });

    // Клик по сумме баланса фокусирует поле редактирования нужной карточки
    root.querySelectorAll('[data-balance-display]').forEach(function (el) {
        el.addEventListener('click', function () {
            const pid = el.dataset.balanceDisplay;
            const input = root.querySelector('[data-balance-input="' + pid + '"]');
            if (input) {
                input.value = el.dataset.balanceValue || input.value;
                input.focus();
                input.select();
            }
        });
    });

    // AJAX-обновление ручного баланса (с безопасным POST fallback)
    root.querySelectorAll('.js-manual-balance-form').forEach(function (form) {
        form.addEventListener('submit', async function (e) {
            e.preventDefault();
            const pid = form.dataset.providerId;
            const input = form.querySelector('input[name="new_balance"]');
            const select = form.querySelector('select[name="balance_currency"]');
            const submitBtn = form.querySelector('button[type="submit"]');
            if (!pid || !input) return;

            const origHtml = submitBtn ? submitBtn.innerHTML : '';
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.innerHTML = '<span class="iptv-spinner"></span>';
            }

            try {
                const body = {
                    action: 'manual_update',
                    provider_id: Number(pid),
                    balance: input.value,
                    csrf_token: csrfToken
                };
                if (select) {
                    body.currency = select.value;
                }

                const resp = await fetch(apiUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': csrfToken
                    },
                    body: JSON.stringify(body)
                });

                const contentType = resp.headers.get('content-type') || '';
                if (!contentType.includes('application/json')) {
                    form.submit();
                    return;
                }

                const data = await resp.json();
                if (data && data.success) {
                    updateProviderCardUI(pid, data.balance, data.currency || (select ? select.value : null), data.updated_at);
                    showToast('Баланс сохранён');
                } else {
                    showToast((data && data.error) ? data.error : 'Ошибка сохранения баланса');
                }
            } catch (err) {
                form.submit();
            } finally {
                if (submitBtn) {
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = origHtml;
                }
            }
        });
    });

    // Безопасное копирование реферальной ссылки
    root.querySelectorAll('.js-copy-ref').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const text = btn.dataset.copy || '';
            if (!text) return;

            const onCopied = function () {
                const orig = btn.innerHTML;
                btn.innerHTML = '<i class="uil-check"></i>';
                showToast('Ссылка скопирована');
                setTimeout(function () {
                    btn.innerHTML = orig;
                }, 1800);
            };

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(onCopied, function () {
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
                    onCopied();
                } catch (e) {
                    showToast('Не удалось скопировать ссылку');
                }
                document.body.removeChild(ta);
            }
        });
    });
})();
</script>

<?php include '../includes/footer.php'; ?>
