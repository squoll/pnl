<?php
$is_direct_access = (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? ''));

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($conn) || !($conn instanceof PDO)) {
    require_once __DIR__ . '/../config/db.php';
}

// Проверка авторизации
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: ' . ($is_direct_access ? '../index.php' : 'index.php'));
    exit();
}

if (!function_exists('dashboardTableExists')) {
    function dashboardTableExists(PDO $conn, string $table): bool
    {
        static $cache = [];
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }
        try {
            $stmt = $conn->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([$table]);
            $cache[$table] = (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('Dashboard table check error (' . $table . '): ' . $e->getMessage());
            $cache[$table] = false;
        }
        return $cache[$table];
    }
}

if (!function_exists('dashboardColumnExists')) {
    function dashboardColumnExists(PDO $conn, string $table, string $column): bool
    {
        static $cache = [];
        $allowedTables = ['clients', 'invoices', 'tv_clients', 'tv_providers', 'hosting', 'bank_statements'];
        if (!in_array($table, $allowedTables, true)) {
            return false;
        }
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        if (!dashboardTableExists($conn, $table)) {
            $cache[$key] = false;
            return false;
        }
        try {
            $stmt = $conn->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
            $stmt->execute([$column]);
            $cache[$key] = (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            error_log('Dashboard column check error (' . $key . '): ' . $e->getMessage());
            $cache[$key] = false;
        }
        return $cache[$key];
    }
}

if (!function_exists('dashboardFormatEur')) {
    function dashboardFormatEur(float $amount): string
    {
        return number_format($amount, 2, ',', ' ') . ' €';
    }
}

if (!function_exists('dashboardScalar')) {
    function dashboardScalar(PDO $conn, string $sql, array $params = []): float
    {
        try {
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $val = $stmt->fetchColumn();
            return $val !== false && $val !== null ? (float) $val : 0.0;
        } catch (PDOException $e) {
            error_log('Dashboard query error: ' . $e->getMessage());
            return 0.0;
        }
    }
}

if (!function_exists('createQuarterCard')) {
    function createQuarterCard(int $quarter, float $taxAmount, string $dueMonth, string $dueDay, int $year, bool $isPrevYear = false): void
    {
        $displayYear = $isPrevYear ? ($year - 1) : $year;
        $dueYear = ($quarter === 4 && !$isPrevYear) ? ($year + 1) : $year;
        $dueDateStr = sprintf('%04d-%02d-%02d', $dueYear, (int) $dueMonth, (int) $dueDay);
        $cardId = sprintf('q%d_%d%s', $quarter, $displayYear, $isPrevYear ? '_prev' : '');

        $today = new DateTimeImmutable('today');
        $dueDate = DateTimeImmutable::createFromFormat('Y-m-d', $dueDateStr) ?: $today;
        $diffDays = (int) $today->diff($dueDate)->format('%r%a');

        if ($diffDays > 0) {
            $daysLabel = 'Осталось ' . $diffDays . ' дн.';
            $daysClass = 'days-remaining';
        } elseif ($diffDays === 0) {
            $daysLabel = 'Срок оплаты сегодня';
            $daysClass = 'days-remaining is-overdue';
        } else {
            $daysLabel = 'Просрочено на ' . abs($diffDays) . ' дн.';
            $daysClass = 'days-remaining is-overdue';
        }

        $safeCardId = htmlspecialchars($cardId, ENT_QUOTES, 'UTF-8');
        $title = $quarter . '-й квартал ' . $displayYear;
        $dueFormatted = $dueDate->format('d.m.Y');
        ?>
        <div class="quarter-card" data-quarter-card="<?php echo $safeCardId; ?>">
            <div class="quarter-card-top">
                <h3 class="quarter-header"><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h3>
                <span class="quarter-deadline">до <?php echo htmlspecialchars($dueFormatted, ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <div class="quarter-amount"><?php echo htmlspecialchars(dashboardFormatEur($taxAmount), ENT_QUOTES, 'UTF-8'); ?></div>
            <p class="<?php echo $daysClass; ?>" id="days_<?php echo $safeCardId; ?>">
                <i class="fas fa-clock" aria-hidden="true"></i>
                <?php echo htmlspecialchars($daysLabel, ENT_QUOTES, 'UTF-8'); ?>
            </p>
            <div class="paid-status" id="paid_<?php echo $safeCardId; ?>">
                <i class="fas fa-check-circle" aria-hidden="true"></i> Налог оплачен
            </div>
            <label class="quarter-checkbox-label" for="checkbox_<?php echo $safeCardId; ?>">
                <input
                    type="checkbox"
                    class="quarter-checkbox"
                    id="checkbox_<?php echo $safeCardId; ?>"
                    data-quarter-id="<?php echo $safeCardId; ?>"
                >
                <span>Отметить как оплаченный</span>
            </label>
        </div>
        <?php
    }
}

// Текущий и выбранный год аналитики
$current_year = (int) date('Y');
$selected_year = isset($_GET['year']) ? (int) $_GET['year'] : $current_year;
if ($selected_year < 2000 || $selected_year > 2100) {
    $selected_year = $current_year;
}

$has_clients = dashboardTableExists($conn, 'clients');
$has_invoices = dashboardTableExists($conn, 'invoices');
$has_tv_clients = dashboardTableExists($conn, 'tv_clients');
$has_hosting = dashboardTableExists($conn, 'hosting');

// Определяем актуальные колонки таблицы invoices (совместимость со старой и новой схемой)
$has_inv_invoice_date = $has_invoices && dashboardColumnExists($conn, 'invoices', 'invoice_date');
$has_inv_issue_date = $has_invoices && dashboardColumnExists($conn, 'invoices', 'issue_date');
$has_inv_legacy_date = $has_invoices && dashboardColumnExists($conn, 'invoices', 'date');
$has_inv_total = $has_invoices && dashboardColumnExists($conn, 'invoices', 'total');
$has_inv_amount = $has_invoices && dashboardColumnExists($conn, 'invoices', 'amount');
$has_inv_tax = $has_invoices && dashboardColumnExists($conn, 'invoices', 'tax');

if ($has_inv_invoice_date && $has_inv_issue_date) {
    $invoice_date_expr = 'COALESCE(invoice_date, issue_date)';
} elseif ($has_inv_invoice_date) {
    $invoice_date_expr = 'invoice_date';
} elseif ($has_inv_issue_date) {
    $invoice_date_expr = 'issue_date';
} elseif ($has_inv_legacy_date) {
    $invoice_date_expr = '`date`';
} else {
    $invoice_date_expr = null;
}

if ($has_inv_total && $has_inv_amount) {
    $invoice_income_expr = 'COALESCE(total, amount, 0)';
} elseif ($has_inv_total) {
    $invoice_income_expr = 'COALESCE(total, 0)';
} elseif ($has_inv_amount) {
    $invoice_income_expr = 'COALESCE(amount, 0)';
} else {
    $invoice_income_expr = '0';
}

$invoice_tax_expr = $has_inv_tax ? 'COALESCE(tax, 0)' : '0';

// Определяем актуальные колонки таблицы tv_clients (подписки + платные выезды инженера)
$has_tv_sub_date = $has_tv_clients && dashboardColumnExists($conn, 'tv_clients', 'subscription_date');
$has_tv_months = $has_tv_clients && dashboardColumnExists($conn, 'tv_clients', 'months');
$has_tv_sub_price = $has_tv_clients && dashboardColumnExists($conn, 'tv_clients', 'subscription_price');
$has_tv_visit_fee = $has_tv_clients && dashboardColumnExists($conn, 'tv_clients', 'engineer_visit_fee');
$has_tv_created_at = $has_tv_clients && dashboardColumnExists($conn, 'tv_clients', 'created_at');

if ($has_tv_sub_date && $has_tv_created_at) {
    $tv_date_expr = 'COALESCE(subscription_date, DATE(created_at))';
} elseif ($has_tv_sub_date) {
    $tv_date_expr = 'subscription_date';
} elseif ($has_tv_created_at) {
    $tv_date_expr = 'DATE(created_at)';
} else {
    $tv_date_expr = null;
}

// 1. Основные KPI показатели
$clients_count = $has_clients ? (int) dashboardScalar($conn, 'SELECT COUNT(*) FROM clients') : 0;
$invoices_count = $has_invoices ? (int) dashboardScalar($conn, 'SELECT COUNT(*) FROM invoices') : 0;
$invoices_year_count = ($has_invoices && $invoice_date_expr !== null)
    ? (int) dashboardScalar($conn, "SELECT COUNT(*) FROM invoices WHERE YEAR({$invoice_date_expr}) = ?", [$selected_year])
    : 0;

$total_income = $has_invoices
    ? dashboardScalar($conn, "SELECT COALESCE(SUM({$invoice_income_expr}), 0) FROM invoices")
    : 0.0;
$year_income = ($has_invoices && $invoice_date_expr !== null)
    ? dashboardScalar($conn, "SELECT COALESCE(SUM({$invoice_income_expr}), 0) FROM invoices WHERE YEAR({$invoice_date_expr}) = ?", [$selected_year])
    : 0.0;

$total_taxes = $has_invoices
    ? dashboardScalar($conn, "SELECT COALESCE(SUM({$invoice_tax_expr}), 0) FROM invoices")
    : 0.0;
$year_taxes = ($has_invoices && $invoice_date_expr !== null)
    ? dashboardScalar($conn, "SELECT COALESCE(SUM({$invoice_tax_expr}), 0) FROM invoices WHERE YEAR({$invoice_date_expr}) = ?", [$selected_year])
    : 0.0;

// 2. KPI по TV-подпискам и платным выездам инженера (исправлениям)
$tv_clients_count = $has_tv_clients ? (int) dashboardScalar($conn, 'SELECT COUNT(*) FROM tv_clients') : 0;
$tv_expiring_count = ($has_tv_clients && $has_tv_sub_date && $has_tv_months)
    ? (int) dashboardScalar($conn, 'SELECT COUNT(*) FROM tv_clients WHERE DATE_ADD(subscription_date, INTERVAL months MONTH) <= NOW() + INTERVAL 1 MONTH')
    : 0;

$tv_subscription_total = $has_tv_sub_price
    ? dashboardScalar($conn, 'SELECT COALESCE(SUM(subscription_price), 0) FROM tv_clients')
    : 0.0;
$tv_subscription_year = ($has_tv_sub_price && $tv_date_expr !== null)
    ? dashboardScalar($conn, "SELECT COALESCE(SUM(subscription_price), 0) FROM tv_clients WHERE YEAR({$tv_date_expr}) = ?", [$selected_year])
    : 0.0;

$engineer_visits_total = $has_tv_visit_fee
    ? dashboardScalar($conn, 'SELECT COALESCE(SUM(engineer_visit_fee), 0) FROM tv_clients')
    : 0.0;
$engineer_visits_year = ($has_tv_visit_fee && $tv_date_expr !== null)
    ? dashboardScalar($conn, "SELECT COALESCE(SUM(engineer_visit_fee), 0) FROM tv_clients WHERE YEAR({$tv_date_expr}) = ?", [$selected_year])
    : 0.0;
$engineer_visits_count = $has_tv_visit_fee
    ? (int) dashboardScalar($conn, 'SELECT COUNT(*) FROM tv_clients WHERE engineer_visit_fee > 0')
    : 0;

// Хостинг (для структуры общих доходов, если используется)
$hosting_total = ($has_hosting && dashboardColumnExists($conn, 'hosting', 'price'))
    ? dashboardScalar($conn, 'SELECT COALESCE(SUM(price), 0) FROM hosting')
    : 0.0;

$tv_combined_total = $tv_subscription_total + $engineer_visits_total;
$engineer_visits_share = $tv_combined_total > 0
    ? round(($engineer_visits_total / $tv_combined_total) * 100, 1)
    : 0.0;

$all_revenue_total = $total_income + $tv_subscription_total + $engineer_visits_total + $hosting_total;
$year_combined_total = $year_income + $tv_subscription_year + $engineer_visits_year;

// 3. Помесячная аналитика за выбранный год
$monthly_invoices = array_fill(0, 12, 0.0);
$monthly_subscriptions = array_fill(0, 12, 0.0);
$monthly_visits = array_fill(0, 12, 0.0);

if ($has_invoices && $invoice_date_expr !== null) {
    try {
        $stmt = $conn->prepare("
            SELECT MONTH({$invoice_date_expr}) AS m,
                   COALESCE(SUM({$invoice_income_expr}), 0) AS total_val
            FROM invoices
            WHERE YEAR({$invoice_date_expr}) = ?
            GROUP BY MONTH({$invoice_date_expr})
        ");
        $stmt->execute([$selected_year]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $idx = (int) $row['m'] - 1;
            if ($idx >= 0 && $idx < 12) {
                $monthly_invoices[$idx] = round((float) $row['total_val'], 2);
            }
        }
    } catch (PDOException $e) {
        error_log('Dashboard monthly invoices error: ' . $e->getMessage());
    }
}

if ($has_tv_clients && $tv_date_expr !== null && ($has_tv_sub_price || $has_tv_visit_fee)) {
    $subExpr = $has_tv_sub_price ? 'COALESCE(SUM(subscription_price), 0)' : '0';
    $visitExpr = $has_tv_visit_fee ? 'COALESCE(SUM(engineer_visit_fee), 0)' : '0';
    try {
        $stmt = $conn->prepare("
            SELECT MONTH({$tv_date_expr}) AS m,
                   {$subExpr} AS sub_total,
                   {$visitExpr} AS visit_total
            FROM tv_clients
            WHERE YEAR({$tv_date_expr}) = ?
            GROUP BY MONTH({$tv_date_expr})
        ");
        $stmt->execute([$selected_year]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $idx = (int) $row['m'] - 1;
            if ($idx >= 0 && $idx < 12) {
                $monthly_subscriptions[$idx] = round((float) $row['sub_total'], 2);
                $monthly_visits[$idx] = round((float) $row['visit_total'], 2);
            }
        }
    } catch (PDOException $e) {
        error_log('Dashboard monthly TV analytics error: ' . $e->getMessage());
    }
}

// Вычисляем лучший месяц выбранного года для аналитического инсайта
$month_names_full = [
    'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
    'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'
];
$peak_month_idx = -1;
$peak_month_val = 0.0;
for ($m = 0; $m < 12; $m++) {
    $sum = $monthly_invoices[$m] + $monthly_subscriptions[$m] + $monthly_visits[$m];
    if ($sum > $peak_month_val) {
        $peak_month_val = $sum;
        $peak_month_idx = $m;
    }
}

// 4. Квартальные налоги и доходы
$getInvoiceMetricForPeriod = static function (string $metricExpr, string $startDate, string $endDate) use ($conn, $has_invoices, $invoice_date_expr): float {
    if (!$has_invoices || $invoice_date_expr === null) {
        return 0.0;
    }
    return dashboardScalar(
        $conn,
        "SELECT COALESCE(SUM({$metricExpr}), 0) FROM invoices WHERE {$invoice_date_expr} BETWEEN ? AND ?",
        [$startDate, $endDate]
    );
};

$q1_tax = round($getInvoiceMetricForPeriod($invoice_tax_expr, "{$selected_year}-01-01", "{$selected_year}-03-31"), 2);
$q2_tax = round($getInvoiceMetricForPeriod($invoice_tax_expr, "{$selected_year}-04-01", "{$selected_year}-06-30"), 2);
$q3_tax = round($getInvoiceMetricForPeriod($invoice_tax_expr, "{$selected_year}-07-01", "{$selected_year}-09-30"), 2);
$q4_tax = round($getInvoiceMetricForPeriod($invoice_tax_expr, "{$selected_year}-10-01", "{$selected_year}-12-31"), 2);

$q1_income = round($getInvoiceMetricForPeriod($invoice_income_expr, "{$selected_year}-01-01", "{$selected_year}-03-31"), 2);
$q2_income = round($getInvoiceMetricForPeriod($invoice_income_expr, "{$selected_year}-04-01", "{$selected_year}-06-30"), 2);
$q3_income = round($getInvoiceMetricForPeriod($invoice_income_expr, "{$selected_year}-07-01", "{$selected_year}-09-30"), 2);
$q4_income = round($getInvoiceMetricForPeriod($invoice_income_expr, "{$selected_year}-10-01", "{$selected_year}-12-31"), 2);

$prev_year = $selected_year - 1;
$prev_year_q4_tax = round($getInvoiceMetricForPeriod($invoice_tax_expr, "{$prev_year}-10-01", "{$prev_year}-12-31"), 2);

// Список доступных лет для фильтра
$available_years = [$current_year, $selected_year];
if ($has_invoices && $invoice_date_expr !== null) {
    try {
        $stmt = $conn->query("SELECT DISTINCT YEAR({$invoice_date_expr}) AS y FROM invoices WHERE {$invoice_date_expr} IS NOT NULL");
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $y) {
            $yi = (int) $y;
            if ($yi >= 2000 && $yi <= 2100) {
                $available_years[] = $yi;
            }
        }
    } catch (PDOException $e) {
        error_log('Dashboard years query error (invoices): ' . $e->getMessage());
    }
}
if ($has_tv_clients && $tv_date_expr !== null) {
    try {
        $stmt = $conn->query("SELECT DISTINCT YEAR({$tv_date_expr}) AS y FROM tv_clients WHERE {$tv_date_expr} IS NOT NULL");
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $y) {
            $yi = (int) $y;
            if ($yi >= 2000 && $yi <= 2100) {
                $available_years[] = $yi;
            }
        }
    } catch (PDOException $e) {
        error_log('Dashboard years query error (tv_clients): ' . $e->getMessage());
    }
}
$available_years = array_values(array_unique($available_years));
rsort($available_years);

// Подготовка данных для Chart.js 4.x
$dashboard_chart_payload = [
    'year' => $selected_year,
    'currency' => '€',
    'months' => ['Янв', 'Фев', 'Мар', 'Апр', 'Май', 'Июн', 'Июл', 'Авг', 'Сен', 'Окт', 'Ноя', 'Дек'],
    'monthly' => [
        'invoices' => $monthly_invoices,
        'subscriptions' => $monthly_subscriptions,
        'engineer_visits' => $monthly_visits,
    ],
    'mix' => [
        'invoices' => round($total_income, 2),
        'subscriptions' => round($tv_subscription_total, 2),
        'engineer_visits' => round($engineer_visits_total, 2),
        'hosting' => round($hosting_total, 2),
    ],
    'quarters' => [
        'labels' => ['1 кв.', '2 кв.', '3 кв.', '4 кв.'],
        'taxes' => [$q1_tax, $q2_tax, $q3_tax, $q4_tax],
        'income' => [$q1_income, $q2_income, $q3_income, $q4_income],
    ],
];

$chart_json = json_encode(
    $dashboard_chart_payload,
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);

if ($is_direct_access):
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Админ-панель — Панель управления</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="../css/admin.css">
    <link rel="stylesheet" href="../css/style.css">
    <script src="../js/admin.js"></script>
</head>
<body class="main-area">
<?php endif; ?>

<div class="dashboard-shell">
    <!-- Hero Header -->
    <div class="dashboard-topbar">
        <div>
            <h1 class="dashboard-heading">Панель <span class="heading-gold">управления</span></h1>
            <p class="dashboard-subtitle">Финансовая аналитика, подписки TV, платные выезды инженера и квартальные налоги</p>
        </div>
        <div class="dashboard-controls">
            <span class="dashboard-total-pill">
                <i class="fas fa-chart-line" aria-hidden="true"></i>
                Всего доход: <strong><?php echo htmlspecialchars(dashboardFormatEur($all_revenue_total), ENT_QUOTES, 'UTF-8'); ?></strong>
            </span>
            <form method="get" action="" class="year-filter-form">
                <?php if (!$is_direct_access): ?>
                    <input type="hidden" name="page" value="dashboard">
                <?php endif; ?>
                <label for="dashboard-year-select"><i class="fas fa-calendar-alt" aria-hidden="true"></i> Период:</label>
                <select id="dashboard-year-select" name="year" class="year-filter-select" onchange="this.form.submit()">
                    <?php foreach ($available_years as $yr): ?>
                        <option value="<?php echo (int) $yr; ?>" <?php echo $yr === $selected_year ? 'selected' : ''; ?>>
                            <?php echo (int) $yr; ?> год
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    </div>

    <!-- Row 1: KPI Bento Cards -->
    <section class="kpi-grid" aria-label="Ключевые показатели">
        <article class="kpi-card kpi-card--blue">
            <div class="kpi-card-top">
                <span class="kpi-label">Клиенты</span>
                <span class="kpi-icon"><i class="fas fa-users" aria-hidden="true"></i></span>
            </div>
            <div class="kpi-value"><?php echo number_format($clients_count, 0, ',', ' '); ?></div>
            <div class="kpi-meta">
                <span class="kpi-pill">TV: <?php echo number_format($tv_clients_count, 0, ',', ' '); ?></span>
                <?php if ($tv_expiring_count > 0): ?>
                    <span class="kpi-pill kpi-pill--danger">Истекает: <?php echo (int) $tv_expiring_count; ?></span>
                <?php endif; ?>
            </div>
        </article>

        <article class="kpi-card kpi-card--cyan">
            <div class="kpi-card-top">
                <span class="kpi-label">Счета</span>
                <span class="kpi-icon"><i class="fas fa-file-invoice-dollar" aria-hidden="true"></i></span>
            </div>
            <div class="kpi-value"><?php echo number_format($invoices_count, 0, ',', ' '); ?></div>
            <div class="kpi-meta">
                <span class="kpi-pill">За <?php echo (int) $selected_year; ?>: <?php echo number_format($invoices_year_count, 0, ',', ' '); ?></span>
            </div>
        </article>

        <article class="kpi-card kpi-card--emerald">
            <div class="kpi-card-top">
                <span class="kpi-label">Доход по счетам</span>
                <span class="kpi-icon"><i class="fas fa-wallet" aria-hidden="true"></i></span>
            </div>
            <div class="kpi-value"><?php echo htmlspecialchars(dashboardFormatEur($total_income), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="kpi-meta">
                <span class="kpi-pill kpi-pill--emerald">За <?php echo (int) $selected_year; ?>: <?php echo htmlspecialchars(dashboardFormatEur($year_income), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
        </article>

        <article class="kpi-card kpi-card--teal">
            <div class="kpi-card-top">
                <span class="kpi-label">Доход от подписок TV</span>
                <span class="kpi-icon"><i class="fas fa-tv" aria-hidden="true"></i></span>
            </div>
            <div class="kpi-value"><?php echo htmlspecialchars(dashboardFormatEur($tv_subscription_total), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="kpi-meta">
                <span class="kpi-pill">За <?php echo (int) $selected_year; ?>: <?php echo htmlspecialchars(dashboardFormatEur($tv_subscription_year), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
        </article>

        <article class="kpi-card kpi-card--amber kpi-card--gold-featured kpi-card--featured">
            <div class="kpi-card-top">
                <span class="kpi-label">Заработано на исправлениях / выездах инженера</span>
                <span class="kpi-icon"><i class="fas fa-tools" aria-hidden="true"></i></span>
            </div>
            <div class="kpi-value"><?php echo htmlspecialchars(dashboardFormatEur($engineer_visits_total), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="kpi-meta">
                <span class="kpi-pill">Выездов: <?php echo number_format($engineer_visits_count, 0, ',', ' '); ?></span>
                <span>За <?php echo (int) $selected_year; ?>: <?php echo htmlspecialchars(dashboardFormatEur($engineer_visits_year), ENT_QUOTES, 'UTF-8'); ?></span>
                <?php if ($tv_combined_total > 0): ?>
                    <span>(<?php echo htmlspecialchars(str_replace('.', ',', (string) $engineer_visits_share), ENT_QUOTES, 'UTF-8'); ?>% TV)</span>
                <?php endif; ?>
            </div>
        </article>

        <article class="kpi-card kpi-card--rose">
            <div class="kpi-card-top">
                <span class="kpi-label">Общие налоги</span>
                <span class="kpi-icon"><i class="fas fa-landmark" aria-hidden="true"></i></span>
            </div>
            <div class="kpi-value"><?php echo htmlspecialchars(dashboardFormatEur($total_taxes), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="kpi-meta">
                <span class="kpi-pill">За <?php echo (int) $selected_year; ?>: <?php echo htmlspecialchars(dashboardFormatEur($year_taxes), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
        </article>
    </section>

    <!-- Row 2 & Row 3: Bento Analytics Charts -->
    <section class="charts-grid" aria-label="Аналитические графики">
        <!-- Row 2: Full-width Hero Smooth Spline Area Chart -->
        <article class="chart-card chart-card--hero">
            <div class="chart-card-header">
                <div>
                    <h2 class="chart-card-title">Динамика доходов</h2>
                    <p class="chart-card-subtitle">Совокупный тренд и структура выручки по месяцам за <?php echo (int) $selected_year; ?> год (счета, подписки TV, выезды инженера)</p>
                </div>
                <span class="chart-badge">
                    <i class="fas fa-chart-area" aria-hidden="true"></i>
                    За <?php echo (int) $selected_year; ?>: <?php echo htmlspecialchars(dashboardFormatEur($year_combined_total), ENT_QUOTES, 'UTF-8'); ?>
                </span>
            </div>
            <div class="chart-canvas-wrap chart-canvas-wrap--hero">
                <canvas id="revenueTrendChart" aria-label="График динамики доходов по месяцам" role="img"></canvas>
                <div class="chart-fallback"></div>
            </div>
        </article>

        <!-- Row 3 Left: TV Subscriptions vs Paid Engineer Visits -->
        <article class="chart-card chart-card--bento-left">
            <div class="chart-card-header">
                <div>
                    <h2 class="chart-card-title">Подписки TV vs выезды инженера</h2>
                    <p class="chart-card-subtitle">Помесячное сравнение выручки от подписок и исправлений за <?php echo (int) $selected_year; ?> год</p>
                </div>
                <div class="chart-toggle-group" role="group" aria-label="Режим отображения столбцов">
                    <button type="button" class="chart-toggle-btn is-active" data-tv-chart-mode="grouped">Рядом</button>
                    <button type="button" class="chart-toggle-btn" data-tv-chart-mode="stacked">С накоплением</button>
                </div>
            </div>
            <div class="chart-canvas-wrap">
                <canvas id="tvVsVisitsChart" aria-label="Сравнение доходов от подписок TV и выездов инженера" role="img"></canvas>
                <div class="chart-fallback"></div>
            </div>
        </article>

        <!-- Row 3 Right: Thick Segmented Donut + Insight Callout -->
        <article class="chart-card chart-card--bento-right">
            <div class="chart-card-header">
                <div>
                    <h2 class="chart-card-title">Структура доходов</h2>
                    <p class="chart-card-subtitle">Распределение выручки по направлениям за всё время</p>
                </div>
                <span class="chart-badge chart-badge--gold">
                    <i class="fas fa-chart-pie" aria-hidden="true"></i> Доли
                </span>
            </div>
            <div class="chart-canvas-wrap chart-canvas-wrap--doughnut">
                <canvas id="revenueMixChart" aria-label="Кольцевая диаграмма структуры доходов" role="img"></canvas>
                <div class="chart-fallback"></div>
            </div>
            <ul id="revenueMixLegend" class="chart-legend-list" aria-label="Легенда структуры доходов"></ul>

            <!-- Матовый бирюзовый баннер-инсайт -->
            <div class="insight-callout" role="note">
                <span class="insight-callout-icon" aria-hidden="true"><i class="fas fa-lightbulb"></i></span>
                <div class="insight-callout-body">
                    <span class="insight-callout-title">Аналитический инсайт</span>
                    <?php if ($tv_combined_total > 0 && $engineer_visits_total > 0): ?>
                        Платные выезды инженера принесли <strong><?php echo htmlspecialchars(dashboardFormatEur($engineer_visits_total), ENT_QUOTES, 'UTF-8'); ?></strong>
                        (<strong><?php echo htmlspecialchars(str_replace('.', ',', (string) $engineer_visits_share), ENT_QUOTES, 'UTF-8'); ?>%</strong> выручки TV-направления за <?php echo number_format($engineer_visits_count, 0, ',', ' '); ?> выезд.).
                        <?php if ($peak_month_idx >= 0): ?>
                            Пик <?php echo (int) $selected_year; ?> года — <strong><?php echo htmlspecialchars($month_names_full[$peak_month_idx], ENT_QUOTES, 'UTF-8'); ?></strong> (<?php echo htmlspecialchars(dashboardFormatEur($peak_month_val), ENT_QUOTES, 'UTF-8'); ?>).
                        <?php endif; ?>
                    <?php elseif ($peak_month_idx >= 0 && $peak_month_val > 0): ?>
                        Самый доходный месяц за <?php echo (int) $selected_year; ?> год — <strong><?php echo htmlspecialchars($month_names_full[$peak_month_idx], ENT_QUOTES, 'UTF-8'); ?></strong> с результатом <strong><?php echo htmlspecialchars(dashboardFormatEur($peak_month_val), ENT_QUOTES, 'UTF-8'); ?></strong>.
                    <?php else: ?>
                        Добавьте счета, подписки TV или платные выезды инженера — графики и финансовые подсказки обновятся автоматически.
                    <?php endif; ?>
                </div>
            </div>
        </article>
    </section>

    <!-- Row 4: Quarterly Tax Chart + Dark-Glass Quarterly Payment Cards -->
    <section class="tax-bento-grid" aria-label="Квартальные налоги">
        <article class="chart-card chart-card--tax">
            <div class="chart-card-header">
                <div>
                    <h2 class="chart-card-title">Налоги и доход по кварталам</h2>
                    <p class="chart-card-subtitle">Квартальная нагрузка к доходу по счетам (<?php echo (int) $selected_year; ?>)</p>
                </div>
                <span class="chart-badge chart-badge--gold">Налог: <?php echo htmlspecialchars(dashboardFormatEur($q1_tax + $q2_tax + $q3_tax + $q4_tax), ENT_QUOTES, 'UTF-8'); ?></span>
            </div>
            <div class="chart-canvas-wrap">
                <canvas id="quarterlyTaxChart" aria-label="График налогов и доходов по кварталам" role="img"></canvas>
                <div class="chart-fallback"></div>
            </div>
        </article>

        <div class="dashboard-section dashboard-section--quarters">
            <div class="quarters-section-header">
                <div>
                    <h2 class="quarters-title">Оплата налога по кварталам (<?php echo (int) $selected_year; ?>)</h2>
                    <p class="quarters-subtitle">Отмечайте оплаченные периоды — статус сохраняется автоматически</p>
                </div>
            </div>
            <div class="quarters-container">
                <?php
                createQuarterCard(1, $q1_tax, '04', '23', $selected_year);
                createQuarterCard(2, $q2_tax, '07', '23', $selected_year);
                createQuarterCard(3, $q3_tax, '10', '23', $selected_year);
                createQuarterCard(4, $q4_tax, '01', '23', $selected_year);

                if ((int) date('n') === 1 && $selected_year === $current_year) {
                    createQuarterCard(4, $prev_year_q4_tax, '01', '23', $selected_year, true);
                }
                ?>
            </div>
        </div>
    </section>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script id="dashboard-chart-data" type="application/json"><?php echo $chart_json !== false ? $chart_json : '{}'; ?></script>

<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
