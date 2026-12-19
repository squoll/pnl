<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/i18n.php';
requireAuth();

$error = null;
$success = null;

// Обработка удаления логов
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'clear_logs') {
    if (!$security->verifyCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = (string) t('invalid_csrf_token');
    } else {
        $range = (string) ($_POST['range'] ?? 'all');
        try {
            $clientIp = $security->getClientIp();
            $username = $_SESSION['username'] ?? 'admin';
            switch ($range) {
                case 'week':
                    $conn->exec("DELETE FROM security_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)");
                    $security->logSecurityEvent('logs_cleared', $clientIp, $username, 'Logs older than 7 days cleared', 'medium');
                    break;
                case 'month':
                    $conn->exec("DELETE FROM security_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)");
                    $security->logSecurityEvent('logs_cleared', $clientIp, $username, 'Logs older than 30 days cleared', 'medium');
                    break;
                case 'all':
                default:
                    $conn->exec("DELETE FROM security_logs");
                    $security->logSecurityEvent('logs_cleared', $clientIp, $username, 'All logs cleared', 'high');
                    break;
            }
            $success = (string) t('logs_cleared_success');
        } catch (PDOException $e) {
            error_log('Clear security logs error: ' . $e->getMessage());
            $error = (string) t('logs_clear_error');
        }
    }
}

$filter_type = (string) ($_GET['type'] ?? 'all');
$filter_severity = (string) ($_GET['severity'] ?? 'all');
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$per_page = 50;
$offset = ($page - 1) * $per_page;

$where_conditions = [];
$params = [];

if ($filter_type !== 'all') {
    $where_conditions[] = 'event_type = ?';
    $params[] = $filter_type;
}

if ($filter_severity !== 'all') {
    $where_conditions[] = 'severity = ?';
    $params[] = $filter_severity;
}

$where_clause = !empty($where_conditions) ? 'WHERE ' . implode(' AND ', $where_conditions) : '';

$total_records = 0;
$total_pages = 1;
$logs = [];
$blocked_ips = [];
$critical_count = 0;

try {
    $stmt = $conn->prepare("SELECT COUNT(*) FROM security_logs $where_clause");
    $stmt->execute($params);
    $total_records = (int) $stmt->fetchColumn();
    $total_pages = max(1, (int) ceil($total_records / $per_page));

    $query = "SELECT * FROM security_logs $where_clause ORDER BY created_at DESC LIMIT " . (int) $per_page . ' OFFSET ' . (int) $offset;
    $stmt = $conn->prepare($query);
    $stmt->execute($params);
    $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $blocked_ips = $conn->query("SELECT ip_address, blocked_until, reason, attempts_count FROM blocked_ips WHERE blocked_until > NOW() ORDER BY attempts_count DESC")->fetchAll(PDO::FETCH_ASSOC);
    $critical_count = (int) $conn->query("SELECT COUNT(*) FROM security_logs WHERE severity = 'critical' AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
} catch (PDOException $e) {
    error_log('Security logs fetch error: ' . $e->getMessage());
    $error = $error ?? 'Ошибка при загрузке журнала безопасности.';
}

$allowedSeverities = ['low', 'medium', 'high', 'critical'];

include __DIR__ . '/../includes/header.php';
?>

<style>
    .iptv-logs-page .bento-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top-color: var(--border-glass-top, rgba(148, 185, 200, 0.18));
        border-radius: 16px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-logs-page .bento-glass-card .card-header {
        background: rgba(8, 16, 25, 0.56);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px 16px 0 0;
        padding: 15px 20px;
    }
    .iptv-logs-page .stat-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top-color: var(--border-glass-top, rgba(148, 185, 200, 0.18));
        border-radius: 16px;
        padding: 20px 22px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.34);
    }
    .iptv-logs-page .stat-card h5 {
        font-size: 13px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--text-secondary, #94A3B8);
        margin-bottom: 10px;
    }
    .iptv-logs-page .stat-card h2 {
        font-size: 30px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        margin-bottom: 4px;
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-logs-page .stat-card.teal-kpi h2 { color: var(--accent-teal, #2DD4BF); }
    .iptv-logs-page .stat-card.gold-kpi h2 { color: var(--accent-gold-light, #E7C98A); }
    .iptv-logs-page .stat-card.coral-kpi h2 { color: #F87171; }
    .iptv-logs-page .severity-pill {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 9999px;
        font-size: 11px;
        font-weight: 700;
        letter-spacing: 0.04em;
    }
    .iptv-logs-page .severity-low {
        background: rgba(52, 211, 153, 0.14);
        border: 1px solid rgba(52, 211, 153, 0.34);
        color: #6EE7B7;
    }
    .iptv-logs-page .severity-medium {
        background: rgba(234, 179, 8, 0.16);
        border: 1px solid rgba(234, 179, 8, 0.38);
        color: #FDE047;
    }
    .iptv-logs-page .severity-high {
        background: rgba(251, 146, 60, 0.16);
        border: 1px solid rgba(251, 146, 60, 0.42);
        color: #FDBA74;
    }
    .iptv-logs-page .severity-critical {
        background: rgba(248, 113, 113, 0.18);
        border: 1px solid rgba(248, 113, 113, 0.48);
        color: #FCA5A5;
    }
    .iptv-logs-page .log-table {
        font-size: 0.875rem;
        color: var(--text-primary, #F8FAFC);
        margin-bottom: 0;
    }
    .iptv-logs-page .log-table thead th {
        background: rgba(8, 16, 25, 0.72);
        color: var(--text-secondary, #94A3B8);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        text-transform: uppercase;
        font-size: 11px;
        letter-spacing: 0.05em;
        padding: 11px 12px;
    }
    .iptv-logs-page .log-table td {
        border-color: rgba(255, 255, 255, 0.06);
        color: var(--text-primary, #F8FAFC);
        vertical-align: middle;
        padding: 10px 12px;
    }
    .iptv-logs-page .log-table tbody tr:hover {
        background: rgba(45, 212, 191, 0.05);
    }
    .iptv-logs-page code {
        background: rgba(8, 16, 26, 0.78);
        color: var(--accent-teal, #2DD4BF);
        padding: 2px 7px;
        border-radius: 6px;
        border: 1px solid rgba(255, 255, 255, 0.08);
    }
    .iptv-logs-page .form-select {
        background-color: var(--bg-input, rgba(8, 16, 26, 0.80));
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: var(--text-primary, #F8FAFC);
        border-radius: 11px;
        color-scheme: dark;
    }
    .iptv-logs-page .form-select:focus {
        border-color: var(--accent-teal, #2DD4BF);
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
    }
    .iptv-logs-page .pagination .page-link {
        background: rgba(16, 29, 43, 0.72);
        border-color: rgba(255, 255, 255, 0.10);
        color: var(--text-secondary, #94A3B8);
    }
    .iptv-logs-page .pagination .page-item.active .page-link {
        background: linear-gradient(135deg, #14B8A6, #2DD4BF);
        border-color: rgba(94, 234, 212, 0.50);
        color: #042126;
        font-weight: 700;
    }
    .iptv-logs-modal .modal-content {
        background: rgba(12, 23, 36, 0.96);
        backdrop-filter: blur(18px);
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 16px;
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-logs-modal .modal-header,
    .iptv-logs-modal .modal-footer {
        border-color: rgba(255, 255, 255, 0.08);
    }
    .iptv-logs-modal .btn-close {
        filter: invert(1) grayscale(100%) brightness(180%);
    }
</style>

<div class="p-4 iptv-logs-page">
    <div class="welcome mb-4">
        <div class="content rounded-3 p-3 bento-glass-card">
            <h1 class="fs-3 mb-1" style="font-weight: 700;"><?= htmlspecialchars((string) t('logs_title'), ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="mb-0" style="color: var(--text-secondary, #94A3B8);"><?= htmlspecialchars((string) t('logs_subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="stat-card teal-kpi mb-0 h-100">
                <h5><?= htmlspecialchars((string) t('logs_total_events'), ENT_QUOTES, 'UTF-8') ?></h5>
                <h2><?= number_format($total_records) ?></h2>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card gold-kpi mb-0 h-100">
                <h5><?= htmlspecialchars((string) t('logs_blocked_ips'), ENT_QUOTES, 'UTF-8') ?></h5>
                <h2><?= count($blocked_ips) ?></h2>
            </div>
        </div>
        <div class="col-md-4">
            <div class="stat-card coral-kpi mb-0 h-100">
                <h5><?= htmlspecialchars((string) t('logs_critical_events'), ENT_QUOTES, 'UTF-8') ?></h5>
                <h2><?= number_format($critical_count) ?></h2>
                <small style="color: var(--text-muted, #64748B);"><?= htmlspecialchars((string) t('logs_last_24h'), ENT_QUOTES, 'UTF-8') ?></small>
            </div>
        </div>
    </div>

    <?php if (!empty($blocked_ips)): ?>
    <div class="card bento-glass-card mb-4">
        <div class="card-header">
            <h5 class="mb-0"><?= htmlspecialchars((string) t('logs_blocked_ips_title'), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body">
            <div class="table-responsive table-responsive-cards">
                <table class="table table-sm log-table mobile-card-table">
                    <thead>
                        <tr>
                            <th><?= htmlspecialchars((string) t('logs_ip_address'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_reason'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_attempts'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_blocked_until'), ENT_QUOTES, 'UTF-8') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($blocked_ips as $blocked): ?>
                        <tr>
                            <td class="td-name"><code><?= htmlspecialchars((string) ($blocked['ip_address'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code></td>
                            <td data-label="<?= htmlspecialchars((string) t('logs_reason'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($blocked['reason'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="<?= htmlspecialchars((string) t('logs_attempts'), ENT_QUOTES, 'UTF-8') ?>"><span class="severity-pill severity-critical"><?= (int) ($blocked['attempts_count'] ?? 0) ?></span></td>
                            <td data-label="<?= htmlspecialchars((string) t('logs_blocked_until'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($blocked['blocked_until'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="card bento-glass-card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h5 class="mb-0"><?= htmlspecialchars((string) t('logs_filters'), ENT_QUOTES, 'UTF-8') ?></h5>
            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#clearLogsModal">
                <i class="uil-trash-alt"></i> <?= htmlspecialchars((string) t('logs_clear'), ENT_QUOTES, 'UTF-8') ?>
            </button>
        </div>
        <div class="card-body">
            <?php if ($error !== null): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <?php if ($success !== null): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <form method="GET" class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" style="color: var(--text-secondary, #94A3B8);"><?= htmlspecialchars((string) t('logs_event_type'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="type" class="form-select">
                        <option value="all" <?= $filter_type === 'all' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_all_types'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="login_success" <?= $filter_type === 'login_success' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_login_success'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="login_failed" <?= $filter_type === 'login_failed' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_login_failed'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="ip_blocked" <?= $filter_type === 'ip_blocked' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_ip_blocked'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="csrf_attack" <?= $filter_type === 'csrf_attack' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_csrf_attack'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="bot_detected" <?= $filter_type === 'bot_detected' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_bot_detected'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="suspicious_request" <?= $filter_type === 'suspicious_request' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_suspicious_request'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="session_hijack_attempt" <?= $filter_type === 'session_hijack_attempt' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_session_hijack'), ENT_QUOTES, 'UTF-8') ?></option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label" style="color: var(--text-secondary, #94A3B8);"><?= htmlspecialchars((string) t('logs_severity'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="severity" class="form-select">
                        <option value="all" <?= $filter_severity === 'all' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_all_levels'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="low" <?= $filter_severity === 'low' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_low'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="medium" <?= $filter_severity === 'medium' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_medium'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="high" <?= $filter_severity === 'high' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_high'), ENT_QUOTES, 'UTF-8') ?></option>
                        <option value="critical" <?= $filter_severity === 'critical' ? 'selected' : '' ?>><?= htmlspecialchars((string) t('filter_critical'), ENT_QUOTES, 'UTF-8') ?></option>
                    </select>
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100"><?= htmlspecialchars((string) t('logs_apply'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </form>
        </div>
    </div>

    <div class="card bento-glass-card">
        <div class="card-header">
            <h5 class="mb-0"><?= htmlspecialchars(sprintf((string) t('logs_page_title'), $page, $total_pages), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body">
            <div class="table-responsive table-responsive-cards">
                <table class="table table-sm log-table mobile-card-table">
                    <thead>
                        <tr>
                            <th><?= htmlspecialchars((string) t('logs_id'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_time'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_type'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_ip'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_user'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_description'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) t('logs_level'), ENT_QUOTES, 'UTF-8') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                            <?php
                            $rawSev = strtolower((string) ($log['severity'] ?? 'low'));
                            $sev = in_array($rawSev, $allowedSeverities, true) ? $rawSev : 'low';
                            ?>
                            <tr>
                                <td class="td-name">#<?= (int) ($log['id'] ?? 0) ?> <span class="ms-2 severity-pill severity-<?= $sev ?> d-md-none"><?= strtoupper($sev) ?></span></td>
                                <td data-label="<?= htmlspecialchars((string) t('logs_time'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($log['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                <td data-label="<?= htmlspecialchars((string) t('logs_type'), ENT_QUOTES, 'UTF-8') ?>"><code><?= htmlspecialchars((string) ($log['event_type'] ?? 'unknown'), ENT_QUOTES, 'UTF-8') ?></code></td>
                                <td data-label="<?= htmlspecialchars((string) t('logs_ip'), ENT_QUOTES, 'UTF-8') ?>"><code><?= htmlspecialchars((string) ($log['ip_address'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?></code></td>
                                <td data-label="<?= htmlspecialchars((string) t('logs_user'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($log['username'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="td-block" data-label="<?= htmlspecialchars((string) t('logs_description'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($log['description'] ?? t('logs_no_desc')), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="d-none d-md-table-cell" data-label="<?= htmlspecialchars((string) t('logs_level'), ENT_QUOTES, 'UTF-8') ?>"><span class="severity-pill severity-<?= $sev ?>"><?= strtoupper($sev) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($logs)): ?>
                            <tr>
                                <td colspan="7" class="text-center py-4" style="color: var(--text-muted, #64748B);">Записи не найдены</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($total_pages > 1): ?>
            <nav aria-label="Logs pagination" class="mt-3">
                <ul class="pagination justify-content-center">
                    <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                        <a class="page-link" href="?page=<?= $page - 1 ?>&type=<?= urlencode($filter_type) ?>&severity=<?= urlencode($filter_severity) ?>" aria-label="Previous">&laquo;</a>
                    </li>
                    <?php
                    $range = 2;
                    $start_p = max(1, $page - $range);
                    $end_p = min($total_pages, $page + $range);
                    if ($start_p > 1) {
                        echo '<li class="page-item"><a class="page-link" href="?page=1&type=' . urlencode($filter_type) . '&severity=' . urlencode($filter_severity) . '">1</a></li>';
                        if ($start_p > 2) {
                            echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                        }
                    }
                    for ($i = $start_p; $i <= $end_p; $i++) {
                        echo '<li class="page-item ' . ($i === $page ? 'active' : '') . '"><a class="page-link" href="?page=' . $i . '&type=' . urlencode($filter_type) . '&severity=' . urlencode($filter_severity) . '">' . $i . '</a></li>';
                    }
                    if ($end_p < $total_pages) {
                        if ($end_p < $total_pages - 1) {
                            echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                        }
                        echo '<li class="page-item"><a class="page-link" href="?page=' . $total_pages . '&type=' . urlencode($filter_type) . '&severity=' . urlencode($filter_severity) . '">' . $total_pages . '</a></li>';
                    }
                    ?>
                    <li class="page-item <?= ($page >= $total_pages) ? 'disabled' : '' ?>">
                        <a class="page-link" href="?page=<?= $page + 1 ?>&type=<?= urlencode($filter_type) ?>&severity=<?= urlencode($filter_severity) ?>" aria-label="Next">&raquo;</a>
                    </li>
                </ul>
            </nav>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Clear Logs Modal -->
<div class="modal fade iptv-logs-modal" id="clearLogsModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= htmlspecialchars((string) t('logs_clear_title'), ENT_QUOTES, 'UTF-8') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($security->generateCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="clear_logs">
                <div class="modal-body">
                    <p style="color: var(--text-secondary, #94A3B8);"><?= htmlspecialchars((string) t('logs_clear_confirm'), ENT_QUOTES, 'UTF-8') ?></p>

                    <div class="mb-3">
                        <label class="form-label" style="color: var(--text-secondary, #94A3B8);"><?= htmlspecialchars((string) t('logs_clear_range'), ENT_QUOTES, 'UTF-8') ?></label>
                        <select name="range" class="form-select" style="background: rgba(8,16,26,0.85); color: #F8FAFC; border-color: rgba(255,255,255,0.14); color-scheme: dark;">
                            <option value="all"><?= htmlspecialchars((string) t('logs_range_all'), ENT_QUOTES, 'UTF-8') ?></option>
                            <option value="week"><?= htmlspecialchars((string) t('logs_range_week'), ENT_QUOTES, 'UTF-8') ?></option>
                            <option value="month"><?= htmlspecialchars((string) t('logs_range_month'), ENT_QUOTES, 'UTF-8') ?></option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars((string) t('cancel'), ENT_QUOTES, 'UTF-8') ?></button>
                    <button type="submit" class="btn btn-danger"><?= htmlspecialchars((string) t('logs_clear'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
