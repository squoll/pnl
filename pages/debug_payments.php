<?php
require_once '../includes/auth.php';
requireAuth();
require_once '../includes/i18n.php';

function debugPayTr(string $key, string $fallback): string
{
    $val = t($key);
    return ($val !== $key) ? $val : $fallback;
}

// Проверяем наличие колонки payment_type
$hasPaymentType = false;
try {
    $cols = $conn->query("SHOW COLUMNS FROM tv_payments LIKE 'payment_type'")->fetchAll(PDO::FETCH_ASSOC);
    $hasPaymentType = count($cols) > 0;
} catch (PDOException $e) {
    $hasPaymentType = false;
}

$payments = [];
$year_totals = [];
try {
    $stmt = $conn->query("
        SELECT
            tp.*,
            c.first_name,
            c.phone
        FROM tv_payments tp
        LEFT JOIN tv_clients c ON c.id = tp.client_id
        ORDER BY tp.created_at DESC
        LIMIT 100
    ");
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($hasPaymentType) {
        $stmt = $conn->query("
            SELECT
                year,
                COUNT(*) AS records,
                COALESCE(SUM(CASE WHEN payment_type <> 'engineer_visit' THEN paid ELSE 0 END), 0) AS sub_paid,
                COALESCE(SUM(CASE WHEN payment_type <> 'engineer_visit' THEN provider_cost ELSE 0 END), 0) AS sub_cost,
                COALESCE(SUM(CASE WHEN payment_type <> 'engineer_visit' THEN earned ELSE 0 END), 0) AS sub_earned,
                COALESCE(SUM(CASE WHEN payment_type = 'engineer_visit' THEN earned ELSE 0 END), 0) AS engineer_earned,
                COALESCE(SUM(earned), 0) AS total_earned
            FROM tv_payments
            GROUP BY year
            ORDER BY year DESC
        ");
    } else {
        $stmt = $conn->query("
            SELECT
                year,
                COUNT(*) AS records,
                COALESCE(SUM(paid), 0) AS sub_paid,
                COALESCE(SUM(provider_cost), 0) AS sub_cost,
                COALESCE(SUM(earned), 0) AS sub_earned,
                0 AS engineer_earned,
                COALESCE(SUM(earned), 0) AS total_earned
            FROM tv_payments
            GROUP BY year
            ORDER BY year DESC
        ");
    }
    $year_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('debug_payments query error: ' . $e->getMessage());
}
?>
<?php include '../includes/header.php'; ?>
<style>
    .dp-page { color: var(--text-primary, #F8FAFC); }
    .dp-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.18);
        border-radius: 16px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        overflow: hidden;
    }
    .dp-glass-card .card-header {
        background: rgba(8, 16, 26, 0.65);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        color: var(--text-primary, #F8FAFC);
        padding: 14px 18px;
    }
    .dp-glass-card .card-body { padding: 16px 18px; }
    .dp-table {
        width: 100%;
        color: var(--text-primary, #F8FAFC);
        margin-bottom: 0;
    }
    .dp-table th {
        background: rgba(8, 16, 26, 0.72) !important;
        color: var(--text-secondary, #94A3B8) !important;
        border-color: rgba(255, 255, 255, 0.08) !important;
        font-size: 11.5px;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    .dp-table td {
        border-color: rgba(255, 255, 255, 0.06) !important;
        color: var(--text-primary, #F8FAFC) !important;
        font-variant-numeric: tabular-nums;
        background: transparent !important;
    }
    .dp-table tbody tr:hover td {
        background: rgba(45, 212, 191, 0.05) !important;
    }
    .dp-badge {
        display: inline-block;
        padding: 3px 9px;
        border-radius: 9999px;
        font-size: 11.5px;
        font-weight: 600;
        border: 1px solid transparent;
    }
    .dp-badge--sub { background: rgba(45, 212, 191, 0.15); color: #5EEAD4; border-color: rgba(45, 212, 191, 0.32); }
    .dp-badge--renewal { background: rgba(59, 130, 246, 0.16); color: #93C5FD; border-color: rgba(59, 130, 246, 0.32); }
    .dp-badge--engineer { background: rgba(212, 175, 106, 0.18); color: #E7C98A; border-color: rgba(212, 175, 106, 0.38); }
    .dp-btn-teal {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        color: #042F2E;
        border: none;
        border-radius: 11px;
        font-weight: 600;
        padding: 9px 16px;
        text-decoration: none;
    }
    .dp-btn-glass {
        background: rgba(255, 255, 255, 0.06);
        color: #F8FAFC;
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 11px;
        padding: 9px 16px;
        text-decoration: none;
    }
    .dp-btn-glass:hover { background: rgba(255, 255, 255, 0.12); color: #F8FAFC; }
</style>

<div class="p-4 dp-page">
    <div class="dp-glass-card mb-4 p-4">
        <h1 class="fs-3 mb-1"><?= htmlspecialchars(t('debug_payments_title'), ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="mb-0" style="color:#94A3B8;"><?= htmlspecialchars(t('debug_payments_subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
    </div>

    <div class="dp-glass-card mb-4">
        <div class="card-header">
            <h5 class="mb-0"><?= htmlspecialchars(t('debug_year_totals'), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body">
            <div class="table-responsive table-responsive-cards">
                <table class="table dp-table mobile-card-table">
                    <thead>
                        <tr>
                            <th><?= htmlspecialchars(ucfirst(t('year')), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(t('records_count'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(ucfirst(t('income')), ENT_QUOTES, 'UTF-8') ?> (€)</th>
                            <th><?= htmlspecialchars(ucfirst(t('expenses')), ENT_QUOTES, 'UTF-8') ?> (€)</th>
                            <th><?= htmlspecialchars(t('profit_eur'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(debugPayTr('engineer_visit_fee_short', 'Выезды инженера (€)'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th>Итого (€)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($year_totals as $row): ?>
                            <?php
                                $subPaid = (float) ($row['sub_paid'] ?? 0);
                                $subCost = (float) ($row['sub_cost'] ?? 0);
                                $subEarned = (float) ($row['sub_earned'] ?? 0);
                                $engEarned = (float) ($row['engineer_earned'] ?? 0);
                                $totEarned = (float) ($row['total_earned'] ?? 0);
                            ?>
                            <tr>
                                <td class="td-name"><strong><?= (int) ($row['year'] ?? 0) ?></strong></td>
                                <td data-label="<?= htmlspecialchars(t('records_count'), ENT_QUOTES, 'UTF-8') ?>"><?= (int) ($row['records'] ?? 0) ?></td>
                                <td data-label="<?= htmlspecialchars(ucfirst(t('income')), ENT_QUOTES, 'UTF-8') ?>"><?= number_format($subPaid, 2) ?></td>
                                <td data-label="<?= htmlspecialchars(ucfirst(t('expenses')), ENT_QUOTES, 'UTF-8') ?>"><?= number_format($subCost, 2) ?></td>
                                <td data-label="<?= htmlspecialchars(t('profit_eur'), ENT_QUOTES, 'UTF-8') ?>" style="color:<?= $subEarned >= 0 ? '#2DD4BF' : '#F87171' ?>;font-weight:600;"><?= number_format($subEarned, 2) ?></td>
                                <td data-label="<?= htmlspecialchars(debugPayTr('engineer_visit_fee_short', 'Выезды инженера'), ENT_QUOTES, 'UTF-8') ?>" style="color:#E7C98A;font-weight:600;"><?= number_format($engEarned, 2) ?></td>
                                <td data-label="Итого (€)" style="color:<?= $totEarned >= 0 ? '#34D399' : '#F87171' ?>;font-weight:700;"><?= number_format($totEarned, 2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($year_totals)): ?>
                            <tr><td colspan="7" class="text-center" style="color:#94A3B8;">Нет записей платежей.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="dp-glass-card">
        <div class="card-header">
            <h5 class="mb-0"><?= htmlspecialchars(t('last_100_payments'), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body">
            <div class="table-responsive table-responsive-cards">
                <table class="table table-sm dp-table mobile-card-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th><?= htmlspecialchars(t('client'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th>Тип</th>
                            <th><?= htmlspecialchars(ucfirst(t('year')), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(ucfirst(t('income')), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(ucfirst(t('expenses')), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(t('profit'), ENT_QUOTES, 'UTF-8') ?></th>
                            <th><?= htmlspecialchars(t('date_created'), ENT_QUOTES, 'UTF-8') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($payments as $payment): ?>
                            <?php
                                $ptype = (string) ($payment['payment_type'] ?? 'subscription');
                                if ($ptype === 'engineer_visit') {
                                    $typeClass = 'dp-badge--engineer';
                                    $typeLabel = debugPayTr('payment_type_engineer_visit', 'Выезд инженера');
                                } elseif ($ptype === 'renewal') {
                                    $typeClass = 'dp-badge--renewal';
                                    $typeLabel = debugPayTr('payment_type_renewal', 'Продление');
                                } else {
                                    $typeClass = 'dp-badge--sub';
                                    $typeLabel = debugPayTr('payment_type_subscription', 'Подписка');
                                }
                                $pPaid = (float) ($payment['paid'] ?? 0);
                                $pCost = (float) ($payment['provider_cost'] ?? 0);
                                $pEarned = (float) ($payment['earned'] ?? 0);
                            ?>
                            <tr>
                                <td data-label="ID"><?= (int) ($payment['id'] ?? 0) ?></td>
                                <td class="td-name">
                                    <?= htmlspecialchars((string) ($payment['first_name'] ?? 'N/A'), ENT_QUOTES, 'UTF-8') ?>
                                    <small style="color:#64748B;">(ID: <?= (int) ($payment['client_id'] ?? 0) ?>)</small>
                                </td>
                                <td data-label="Тип"><span class="dp-badge <?= $typeClass ?>"><?= htmlspecialchars($typeLabel, ENT_QUOTES, 'UTF-8') ?></span></td>
                                <td data-label="<?= htmlspecialchars(ucfirst(t('year')), ENT_QUOTES, 'UTF-8') ?>"><?= (int) ($payment['year'] ?? 0) ?></td>
                                <td data-label="<?= htmlspecialchars(ucfirst(t('income')), ENT_QUOTES, 'UTF-8') ?>" style="color:<?= $pPaid < 0 ? '#F87171' : '#F8FAFC' ?>;"><?= number_format($pPaid, 2) ?></td>
                                <td data-label="<?= htmlspecialchars(ucfirst(t('expenses')), ENT_QUOTES, 'UTF-8') ?>" style="color:<?= $pCost < 0 ? '#F87171' : '#94A3B8' ?>;"><?= number_format($pCost, 2) ?></td>
                                <td data-label="<?= htmlspecialchars(t('profit'), ENT_QUOTES, 'UTF-8') ?>" style="color:<?= $ptype === 'engineer_visit' ? '#E7C98A' : ($pEarned >= 0 ? '#34D399' : '#F87171') ?>;font-weight:600;"><?= number_format($pEarned, 2) ?></td>
                                <td data-label="<?= htmlspecialchars(t('date_created'), ENT_QUOTES, 'UTF-8') ?>" style="color:#94A3B8;"><?= htmlspecialchars((string) ($payment['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($payments)): ?>
                            <tr><td colspan="8" class="text-center" style="color:#94A3B8;">Платежей пока нет.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="mt-3 d-flex flex-wrap gap-2">
        <a href="tv_clients.php" class="dp-btn-teal"><?= htmlspecialchars(t('back_to_clients'), ENT_QUOTES, 'UTF-8') ?></a>
        <a href="engineer_visits.php" class="dp-btn-glass" style="color:#E7C98A;border-color:rgba(212,175,106,0.36);"><?= htmlspecialchars(debugPayTr('engineer_visits_open_log', 'Журнал выездов инженера'), ENT_QUOTES, 'UTF-8') ?></a>
        <a href="../index.php" class="dp-btn-glass"><?= htmlspecialchars(t('back_to_home'), ENT_QUOTES, 'UTF-8') ?></a>
    </div>
</div>
<?php include '../includes/footer.php'; ?>
