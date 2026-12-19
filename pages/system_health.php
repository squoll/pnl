<?php
require_once __DIR__ . '/../includes/auth.php';
requireAuth();
require_once __DIR__ . '/../includes/i18n.php';

$csrfToken = $security->generateCsrfToken();

// Функция для форматирования байт
function formatBytes($bytes, $precision = 2)
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max((float) $bytes, 0.0);
    $pow = (int) floor(($bytes > 0 ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    return round($bytes / (1024 ** $pow), $precision) . ' ' . $units[$pow];
}

// Статистика базы данных
$dbStats = [];
$totalSize = 0;
try {
    $stmt = $conn->query("SHOW TABLE STATUS");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $size = (float) ($row['Data_length'] ?? 0) + (float) ($row['Index_length'] ?? 0);
        $totalSize += $size;
        $dbStats[] = [
            'name'    => (string) ($row['Name'] ?? ''),
            'rows'    => (int) ($row['Rows'] ?? 0),
            'size'    => $size,
            'updated' => $row['Update_time'] ?? null,
        ];
    }
} catch (PDOException $e) {
    error_log('System health DB stats error: ' . $e->getMessage());
}

// Аналитика
$activeClients = 0;
$revenue30d = 0.0;
$expired30d = 0;
$totalClients = 0;

try {
    $activeClients = (int) $conn->query("SELECT COUNT(*) FROM tv_clients WHERE DATE_ADD(subscription_date, INTERVAL months MONTH) > NOW()")->fetchColumn();
    $revenue30d = (float) ($conn->query("SELECT COALESCE(SUM(earned), 0) FROM tv_payments WHERE created_at > DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn() ?: 0);
    $expired30d = (int) $conn->query("
        SELECT COUNT(*)
        FROM tv_clients
        WHERE DATE_ADD(subscription_date, INTERVAL months MONTH) BETWEEN DATE_SUB(NOW(), INTERVAL 30 DAY) AND NOW()
    ")->fetchColumn();
    $totalClients = (int) $conn->query("SELECT COUNT(*) FROM tv_clients")->fetchColumn();
} catch (PDOException $e) {
    error_log('System health analytics error: ' . $e->getMessage());
}

$analytics = [
    'arpu'           => $activeClients > 0 ? round($revenue30d / $activeClients, 2) : 0.0,
    'churn'          => $totalClients > 0 ? round(($expired30d / $totalClients) * 100, 1) : 0.0,
    'active_clients' => $activeClients,
    'total_clients'  => $totalClients,
    'expired_30d'    => $expired30d,
];

include __DIR__ . '/../includes/header.php';
?>

<style>
    .iptv-health-page .bento-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top-color: var(--border-glass-top, rgba(148, 185, 200, 0.18));
        border-radius: 16px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-health-page .bento-glass-card .card-header {
        background: rgba(8, 16, 25, 0.56);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px 16px 0 0;
        padding: 15px 20px;
    }
    .iptv-health-page .kpi-tile {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top-color: var(--border-glass-top, rgba(148, 185, 200, 0.18));
        border-radius: 16px;
        padding: 24px 20px;
        text-align: center;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.34);
    }
    .iptv-health-page .kpi-tile h3 {
        font-size: 13px;
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        color: var(--text-secondary, #94A3B8);
        margin-bottom: 12px;
    }
    .iptv-health-page .kpi-value {
        font-size: 36px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        line-height: 1.15;
        margin-bottom: 8px;
    }
    .iptv-health-page .kpi-value.teal { color: var(--accent-teal, #2DD4BF); }
    .iptv-health-page .kpi-value.coral { color: #F87171; }
    .iptv-health-page .kpi-value.gold { color: var(--accent-gold-light, #E7C98A); }
    .iptv-health-page .kpi-caption {
        color: var(--text-muted, #64748B);
        font-size: 13px;
        margin: 0;
    }
    .iptv-health-page .btn-teal-cta {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        border: 1px solid rgba(94, 234, 212, 0.45);
        color: #042126;
        font-weight: 700;
        border-radius: 11px;
        padding: 10px 18px;
    }
    .iptv-health-page .btn-teal-cta:hover {
        color: #042126;
        filter: brightness(1.06);
    }
    .iptv-health-page .health-table {
        color: var(--text-primary, #F8FAFC);
        margin-bottom: 0;
        font-variant-numeric: tabular-nums;
    }
    .iptv-health-page .health-table thead th {
        background: rgba(8, 16, 25, 0.72);
        color: var(--text-secondary, #94A3B8);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        text-transform: uppercase;
        font-size: 11.5px;
        letter-spacing: 0.06em;
        padding: 12px 14px;
    }
    .iptv-health-page .health-table td {
        border-color: rgba(255, 255, 255, 0.06);
        color: var(--text-primary, #F8FAFC);
        padding: 12px 14px;
    }
    .iptv-health-page .health-table tbody tr:hover {
        background: rgba(45, 212, 191, 0.05);
    }
</style>

<div class="p-4 iptv-health-page">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <h2 class="fs-3 mb-1" style="font-weight: 700; color: var(--text-primary, #F8FAFC);"><?= htmlspecialchars((string) (t('system_health_title') ?? 'System Health & Analytics'), ENT_QUOTES, 'UTF-8') ?></h2>
            <p class="mb-0 small" style="color: var(--text-secondary, #94A3B8);">Метрики базы данных и резервное копирование</p>
        </div>
        <form method="POST" action="../api/download_backup.php" style="margin: 0;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="btn btn-teal-cta">
                <i class="uil-download-alt me-1"></i> <?= htmlspecialchars((string) (t('download_backup') ?? 'Download Backup'), ENT_QUOTES, 'UTF-8') ?>
            </button>
        </form>
    </div>

    <!-- Analytics Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="kpi-tile h-100">
                <h3><?= htmlspecialchars((string) (t('arpu_30d') ?? 'ARPU (30 Days)'), ENT_QUOTES, 'UTF-8') ?></h3>
                <div class="kpi-value teal">&euro;<?= number_format($analytics['arpu'], 2, '.', ' ') ?></div>
                <p class="kpi-caption"><?= htmlspecialchars((string) (t('avg_revenue_user') ?? 'Average Revenue Per User'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </div>
        <div class="col-md-4">
            <div class="kpi-tile h-100">
                <h3><?= htmlspecialchars((string) (t('churn_rate') ?? 'Churn Rate'), ENT_QUOTES, 'UTF-8') ?></h3>
                <div class="kpi-value coral"><?= number_format($analytics['churn'], 1, '.', '') ?>%</div>
                <p class="kpi-caption"><?= (int) $expired30d ?> <?= htmlspecialchars((string) (t('clients_expired_30d') ?? 'clients expired in last 30 days'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </div>
        <div class="col-md-4">
            <div class="kpi-tile h-100">
                <h3><?= htmlspecialchars((string) (t('db_size') ?? 'Database Size'), ENT_QUOTES, 'UTF-8') ?></h3>
                <div class="kpi-value gold"><?= htmlspecialchars(formatBytes($totalSize), ENT_QUOTES, 'UTF-8') ?></div>
                <p class="kpi-caption"><?= count($dbStats) ?> <?= htmlspecialchars((string) (t('tables') ?? 'tables'), ENT_QUOTES, 'UTF-8') ?></p>
            </div>
        </div>
    </div>

    <!-- Database Stats Table -->
    <div class="card bento-glass-card">
        <div class="card-header">
            <h5 class="mb-0"><i class="uil-server me-2" style="color: var(--accent-teal, #2DD4BF);"></i><?= htmlspecialchars((string) (t('db_stats') ?? 'Database Statistics'), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive table-responsive-cards p-md-0 p-2">
                <table class="table health-table mb-0 mobile-card-table">
                    <thead>
                        <tr>
                            <th class="ps-4"><?= htmlspecialchars((string) (t('table_name') ?? 'Table Name'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) (t('rows') ?? 'Rows'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) (t('size') ?? 'Size'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars((string) (t('last_updated') ?? 'Last Updated'), ENT_QUOTES, 'UTF-8') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($dbStats as $stat): ?>
                        <tr>
                            <td class="ps-md-4 font-monospace td-name" style="color: var(--accent-gold-light, #E7C98A);"><?= htmlspecialchars($stat['name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="<?= htmlspecialchars((string) (t('rows') ?? 'Rows'), ENT_QUOTES, 'UTF-8') ?>"><?= number_format((int) $stat['rows']) ?></td>
                            <td data-label="<?= htmlspecialchars((string) (t('size') ?? 'Size'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(formatBytes($stat['size']), ENT_QUOTES, 'UTF-8') ?></td>
                            <td data-label="<?= htmlspecialchars((string) (t('last_updated') ?? 'Last Updated'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($stat['updated'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($dbStats)): ?>
                        <tr>
                            <td colspan="4" class="text-center py-4" style="color: var(--text-muted, #64748B);">Нет данных о таблицах</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
