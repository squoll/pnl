<?php
require_once 'includes/auth.php';
requireAuth();
require_once 'includes/i18n.php';

// Вспомогательные проверки существования таблиц и колонок (безопасная деградация до миграции)
if (!function_exists('iptvDashTableExists')) {
    function iptvDashTableExists(PDO $conn, string $table): bool
    {
        static $cache = [];
        $allowed = ['tv_clients', 'tv_payments', 'tv_providers', 'tv_events', 'tv_engineer_visits'];
        if (!in_array($table, $allowed, true)) {
            return false;
        }
        if (array_key_exists($table, $cache)) {
            return $cache[$table];
        }
        try {
            $stmt = $conn->prepare('SHOW TABLES LIKE ?');
            $stmt->execute([$table]);
            $cache[$table] = (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            $cache[$table] = false;
        }
        return $cache[$table];
    }
}

if (!function_exists('iptvDashColumnExists')) {
    function iptvDashColumnExists(PDO $conn, string $table, string $column): bool
    {
        static $cache = [];
        $allowed = ['tv_clients', 'tv_payments', 'tv_providers', 'tv_events', 'tv_engineer_visits'];
        if (!in_array($table, $allowed, true)) {
            return false;
        }
        $key = $table . '.' . $column;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        try {
            $stmt = $conn->prepare("SHOW COLUMNS FROM `{$table}` LIKE ?");
            $stmt->execute([$column]);
            $cache[$key] = (bool) $stmt->fetchColumn();
        } catch (PDOException $e) {
            $cache[$key] = false;
        }
        return $cache[$key];
    }
}

if (!function_exists('iptvDashEur')) {
    function iptvDashEur(float $val): string
    {
        return number_format($val, 2, ',', ' ') . ' €';
    }
}

// Обеспечиваем наличие таблиц для графиков и WebAuthn
try {
    $conn->exec("CREATE TABLE IF NOT EXISTS tv_payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        client_id INT NOT NULL,
        year INT NOT NULL,
        paid DECIMAL(10,2) NOT NULL,
        provider_cost DECIMAL(10,2) NOT NULL,
        earned DECIMAL(10,2) NOT NULL,
        payment_type ENUM('subscription','renewal','engineer_visit') NOT NULL DEFAULT 'subscription',
        created_at DATETIME NOT NULL,
        INDEX(client_id), INDEX(year)
    )");
} catch (PDOException $e) {
    error_log('tv_payments init error: ' . $e->getMessage());
}

try {
    $conn->exec("CREATE TABLE IF NOT EXISTS tv_events (
        id INT AUTO_INCREMENT PRIMARY KEY,
        type VARCHAR(32) NOT NULL,
        client_id INT,
        provider_id INT,
        amount DECIMAL(10,2),
        months INT,
        metadata TEXT,
        user VARCHAR(64),
        created_at DATETIME NOT NULL,
        INDEX(client_id), INDEX(type), INDEX(created_at)
    )");
} catch (PDOException $e) {
    error_log('tv_events init error: ' . $e->getMessage());
}

try {
    $conn->exec("CREATE TABLE IF NOT EXISTS webauthn_credentials (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        credential_id VARCHAR(255) NOT NULL,
        public_key TEXT NOT NULL,
        user_handle VARCHAR(255) DEFAULT NULL,
        sign_count INT NOT NULL DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY(credential_id)
    )");
} catch (PDOException $e) {
    error_log('webauthn_credentials init error: ' . $e->getMessage());
}

$has_payment_type = iptvDashColumnExists($conn, 'tv_payments', 'payment_type');
$has_visit_fee = iptvDashColumnExists($conn, 'tv_clients', 'engineer_visit_fee');
$has_visits_table = iptvDashTableExists($conn, 'tv_engineer_visits');

// Год аналитики
$real_current_year = (int) date('Y');
$current_year = isset($_GET['year']) ? (int) $_GET['year'] : $real_current_year;
if ($current_year < 2000 || $current_year > 2100) {
    $current_year = $real_current_year;
}

// Доступные годы для выпадающего фильтра
$available_years = [$real_current_year, $current_year];
try {
    $yrStmt = $conn->query("SELECT DISTINCT year FROM tv_payments WHERE year IS NOT NULL");
    foreach ($yrStmt->fetchAll(PDO::FETCH_COLUMN) as $y) {
        $yi = (int) $y;
        if ($yi >= 2000 && $yi <= 2100) {
            $available_years[] = $yi;
        }
    }
} catch (PDOException $e) {
}
try {
    $yrStmt = $conn->query("SELECT DISTINCT YEAR(subscription_date) FROM tv_clients WHERE subscription_date IS NOT NULL");
    foreach ($yrStmt->fetchAll(PDO::FETCH_COLUMN) as $y) {
        $yi = (int) $y;
        if ($yi >= 2000 && $yi <= 2100) {
            $available_years[] = $yi;
        }
    }
} catch (PDOException $e) {
}
if ($has_visits_table) {
    try {
        $yrStmt = $conn->query("SELECT DISTINCT YEAR(visit_date) FROM tv_engineer_visits WHERE visit_date IS NOT NULL");
        foreach ($yrStmt->fetchAll(PDO::FETCH_COLUMN) as $y) {
            $yi = (int) $y;
            if ($yi >= 2000 && $yi <= 2100) {
                $available_years[] = $yi;
            }
        }
    } catch (PDOException $e) {
    }
}
$available_years = array_values(array_unique($available_years));
rsort($available_years);

// Основные счётчики
$total_clients = 0;
$total_providers = 0;
$expiring_soon = 0;
try {
    $total_clients = (int) $conn->query("SELECT COUNT(*) FROM tv_clients")->fetchColumn();
    $total_providers = (int) $conn->query("SELECT COUNT(*) FROM tv_providers")->fetchColumn();
    $expiring_soon = (int) $conn->query("SELECT COUNT(*) FROM tv_clients WHERE DATE_ADD(subscription_date, INTERVAL months MONTH) BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 1 MONTH)")->fetchColumn();
} catch (PDOException $e) {
    error_log('Dashboard counters error: ' . $e->getMessage());
}

// KPI по подпискам (исключаем payment_type = 'engineer_visit', если колонка существует)
$sub_type_cond = $has_payment_type ? " AND payment_type <> 'engineer_visit'" : '';

$total_earned = 0.0;
$total_paid = 0.0;
$total_cost = 0.0;
try {
    $stmt = $conn->prepare("SELECT COALESCE(SUM(earned), 0) AS earned, COALESCE(SUM(paid), 0) AS paid, COALESCE(SUM(provider_cost), 0) AS cost FROM tv_payments WHERE year = ?{$sub_type_cond}");
    $stmt->execute([$current_year]);
    $kpiRow = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($kpiRow) {
        $total_earned = (float) ($kpiRow['earned'] ?? 0);
        $total_paid = (float) ($kpiRow['paid'] ?? 0);
        $total_cost = (float) ($kpiRow['cost'] ?? 0);
    }
} catch (PDOException $e) {
    error_log('Dashboard subscription KPI error: ' . $e->getMessage());
}

// KPI по платным выездам инженера / исправлениям (отдельно от подписок!)
// Первичный источник — журнал tv_engineer_visits, с фолбэком на tv_payments / tv_clients
$engineer_visits_year = 0.0;
$engineer_visits_all_time = 0.0;
$engineer_visits_count = 0;
$engineer_visits_monthly = array_fill(0, 12, 0.0);
$loaded_from_visits_table = false;

if ($has_visits_table) {
    try {
        $stmtAll = $conn->query("SELECT COUNT(*) AS cnt, COALESCE(SUM(cost), 0) AS total FROM tv_engineer_visits");
        $allRow = $stmtAll->fetch(PDO::FETCH_ASSOC);
        if ($allRow && (int) ($allRow['cnt'] ?? 0) > 0) {
            $loaded_from_visits_table = true;
            $engineer_visits_count = (int) $allRow['cnt'];
            $engineer_visits_all_time = (float) ($allRow['total'] ?? 0);

            $stmtYr = $conn->prepare("SELECT COALESCE(SUM(cost), 0) FROM tv_engineer_visits WHERE YEAR(visit_date) = ?");
            $stmtYr->execute([$current_year]);
            $engineer_visits_year = (float) ($stmtYr->fetchColumn() ?: 0);

            $stmtM = $conn->prepare("SELECT MONTH(visit_date) AS month, COALESCE(SUM(cost), 0) AS total FROM tv_engineer_visits WHERE YEAR(visit_date) = ? GROUP BY MONTH(visit_date) ORDER BY month");
            $stmtM->execute([$current_year]);
            foreach ($stmtM->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $idx = (int) $row['month'] - 1;
                if ($idx >= 0 && $idx < 12) {
                    $engineer_visits_monthly[$idx] = round((float) $row['total'], 2);
                }
            }
        }
    } catch (PDOException $e) {
        error_log('Dashboard tv_engineer_visits error: ' . $e->getMessage());
    }
}

if (!$loaded_from_visits_table && $has_payment_type) {
    try {
        $stmt = $conn->prepare("SELECT COALESCE(SUM(earned), 0) FROM tv_payments WHERE year = ? AND payment_type = 'engineer_visit'");
        $stmt->execute([$current_year]);
        $engineer_visits_year = (float) ($stmt->fetchColumn() ?: 0);

        $stmtAll = $conn->query("SELECT COALESCE(SUM(earned), 0) AS total, COUNT(*) AS cnt FROM tv_payments WHERE payment_type = 'engineer_visit' AND earned > 0");
        $allRow = $stmtAll->fetch(PDO::FETCH_ASSOC);
        if ($allRow) {
            $engineer_visits_all_time = (float) ($allRow['total'] ?? 0);
            $engineer_visits_count = (int) ($allRow['cnt'] ?? 0);
        }

        $stmtM = $conn->prepare("SELECT MONTH(created_at) AS month, COALESCE(SUM(earned), 0) AS total FROM tv_payments WHERE YEAR(created_at) = ? AND payment_type = 'engineer_visit' GROUP BY MONTH(created_at) ORDER BY month");
        $stmtM->execute([$current_year]);
        foreach ($stmtM->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $idx = (int) $row['month'] - 1;
            if ($idx >= 0 && $idx < 12) {
                $engineer_visits_monthly[$idx] = round((float) $row['total'], 2);
            }
        }
    } catch (PDOException $e) {
        error_log('Dashboard engineer visit payments error: ' . $e->getMessage());
    }
}

if (!$loaded_from_visits_table && $has_visit_fee) {
    try {
        $stmtCliAll = $conn->query("SELECT COALESCE(SUM(engineer_visit_fee), 0) AS total, COUNT(*) AS cnt FROM tv_clients WHERE engineer_visit_fee > 0");
        $cliRow = $stmtCliAll->fetch(PDO::FETCH_ASSOC);
        if ($cliRow) {
            $cliTotal = (float) ($cliRow['total'] ?? 0);
            $cliCnt = (int) ($cliRow['cnt'] ?? 0);
            if ($cliTotal > $engineer_visits_all_time) {
                $engineer_visits_all_time = $cliTotal;
            }
            if ($cliCnt > $engineer_visits_count) {
                $engineer_visits_count = $cliCnt;
            }
        }

        if ($engineer_visits_year <= 0.0) {
            $stmtCliYr = $conn->prepare("SELECT COALESCE(SUM(engineer_visit_fee), 0) FROM tv_clients WHERE YEAR(COALESCE(subscription_date, DATE(created_at))) = ? AND engineer_visit_fee > 0");
            $stmtCliYr->execute([$current_year]);
            $engineer_visits_year = (float) ($stmtCliYr->fetchColumn() ?: 0);

            $stmtCliM = $conn->prepare("SELECT MONTH(COALESCE(subscription_date, DATE(created_at))) AS month, COALESCE(SUM(engineer_visit_fee), 0) AS total FROM tv_clients WHERE YEAR(COALESCE(subscription_date, DATE(created_at))) = ? AND engineer_visit_fee > 0 GROUP BY MONTH(COALESCE(subscription_date, DATE(created_at))) ORDER BY month");
            $stmtCliM->execute([$current_year]);
            foreach ($stmtCliM->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $idx = (int) $row['month'] - 1;
                if ($idx >= 0 && $idx < 12) {
                    $engineer_visits_monthly[$idx] = round((float) $row['total'], 2);
                }
            }
        }
    } catch (PDOException $e) {
        error_log('Dashboard tv_clients engineer_visit_fee error: ' . $e->getMessage());
    }
}

// Клиенты с истекающими подписками
$expiring_clients = [];
try {
    $stmt = $conn->prepare("
        SELECT c.*, p.operator,
               DATEDIFF(DATE_ADD(c.subscription_date, INTERVAL c.months MONTH), NOW()) AS days_left
        FROM tv_clients c
        LEFT JOIN tv_providers p ON c.provider_id = p.id
        WHERE DATE_ADD(c.subscription_date, INTERVAL c.months MONTH) BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 1 MONTH)
        ORDER BY days_left ASC
        LIMIT 6
    ");
    $stmt->execute();
    $expiring_clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Expiring clients query error: ' . $e->getMessage());
}

// Помесячные данные для графиков
$new_clients_data = array_fill(0, 12, 0);
$renewals_data = array_fill(0, 12, 0);
$earnings_data = array_fill(0, 12, 0.0);
$paid_data = array_fill(0, 12, 0.0);
$cost_data = array_fill(0, 12, 0.0);

try {
    if ($has_payment_type) {
        $stmt = $conn->prepare("
            SELECT MONTH(created_at) AS month, COUNT(*) AS count
            FROM tv_payments
            WHERE YEAR(created_at) = ? AND payment_type = 'subscription'
            GROUP BY MONTH(created_at)
            ORDER BY month
        ");
        $stmt->execute([$current_year]);
        $new_clients_by_month = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare("
            SELECT MONTH(created_at) AS month, COUNT(*) AS count
            FROM tv_payments
            WHERE YEAR(created_at) = ? AND payment_type = 'renewal'
            GROUP BY MONTH(created_at)
            ORDER BY month
        ");
        $stmt->execute([$current_year]);
        $renewals_by_month = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmt = $conn->prepare("
            SELECT MONTH(tp.created_at) AS month, COUNT(*) AS count
            FROM tv_payments tp
            INNER JOIN tv_clients c ON c.id = tp.client_id
            WHERE YEAR(tp.created_at) = ?
              AND YEAR(c.subscription_date) = YEAR(tp.created_at)
              AND MONTH(c.subscription_date) = MONTH(tp.created_at)
            GROUP BY MONTH(tp.created_at)
            ORDER BY month
        ");
        $stmt->execute([$current_year]);
        $new_clients_by_month = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare("
            SELECT MONTH(tp.created_at) AS month, COUNT(*) AS count
            FROM tv_payments tp
            INNER JOIN tv_clients c ON c.id = tp.client_id
            WHERE YEAR(tp.created_at) = ?
              AND NOT (YEAR(c.subscription_date) = YEAR(tp.created_at) AND MONTH(c.subscription_date) = MONTH(tp.created_at))
            GROUP BY MONTH(tp.created_at)
            ORDER BY month
        ");
        $stmt->execute([$current_year]);
        $renewals_by_month = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if (empty($new_clients_by_month)) {
        $stmt = $conn->prepare("
            SELECT MONTH(subscription_date) AS month, COUNT(*) AS count
            FROM tv_clients
            WHERE YEAR(subscription_date) = ?
            GROUP BY MONTH(subscription_date)
            ORDER BY month
        ");
        $stmt->execute([$current_year]);
        $new_clients_by_month = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($new_clients_by_month as $row) {
        $idx = (int) $row['month'] - 1;
        if ($idx >= 0 && $idx < 12) {
            $new_clients_data[$idx] = (int) $row['count'];
        }
    }
    foreach ($renewals_by_month as $row) {
        $idx = (int) $row['month'] - 1;
        if ($idx >= 0 && $idx < 12) {
            $renewals_data[$idx] = (int) $row['count'];
        }
    }

    $stmt = $conn->prepare("
        SELECT MONTH(created_at) AS month,
               COALESCE(SUM(earned), 0) AS earned_total,
               COALESCE(SUM(paid), 0) AS paid_total,
               COALESCE(SUM(provider_cost), 0) AS cost_total
        FROM tv_payments
        WHERE YEAR(created_at) = ?{$sub_type_cond}
        GROUP BY MONTH(created_at)
        ORDER BY month
    ");
    $stmt->execute([$current_year]);
    $finRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($finRows)) {
        $stmt = $conn->prepare("
            SELECT MONTH(subscription_date) AS month,
                   COALESCE(SUM(earned), 0) AS earned_total,
                   COALESCE(SUM(paid), 0) AS paid_total,
                   COALESCE(SUM(provider_cost), 0) AS cost_total
            FROM tv_clients
            WHERE YEAR(subscription_date) = ? AND (earned > 0 OR paid > 0)
            GROUP BY MONTH(subscription_date)
            ORDER BY month
        ");
        $stmt->execute([$current_year]);
        $finRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($finRows as $row) {
        $idx = (int) $row['month'] - 1;
        if ($idx >= 0 && $idx < 12) {
            $earnings_data[$idx] = round((float) $row['earned_total'], 2);
            $paid_data[$idx] = round((float) $row['paid_total'], 2);
            $cost_data[$idx] = round((float) $row['cost_total'], 2);
        }
    }
} catch (PDOException $e) {
    error_log('Dashboard monthly charts error: ' . $e->getMessage());
}

// Подсчет аналитического инсайта
$months_labels = [
    (string) t('month_jan'), (string) t('month_feb'), (string) t('month_mar'), (string) t('month_apr'),
    (string) t('month_may'), (string) t('month_jun'), (string) t('month_jul'), (string) t('month_aug'),
    (string) t('month_sep'), (string) t('month_oct'), (string) t('month_nov'), (string) t('month_dec'),
];

$combined_year_profit = $total_earned + $engineer_visits_year;
$visits_share_pct = $combined_year_profit > 0 ? round(($engineer_visits_year / $combined_year_profit) * 100, 1) : 0.0;
$peak_month_idx = -1;
$peak_month_val = 0.0;
for ($m = 0; $m < 12; $m++) {
    $mSum = $earnings_data[$m] + $engineer_visits_monthly[$m];
    if ($mSum > $peak_month_val) {
        $peak_month_val = $mSum;
        $peak_month_idx = $m;
    }
}

// Events Pagination Logic
$page = max(1, (int) ($_GET['page'] ?? 1));
$limit = 5;
$offset = ($page - 1) * $limit;
$total_events = 0;
$total_pages = 1;
$events = [];

try {
    $total_events = (int) $conn->query("SELECT COUNT(*) FROM tv_events")->fetchColumn();
    $total_pages = max(1, (int) ceil($total_events / $limit));
    $stmt = $conn->prepare("
        SELECT e.*, c.first_name, c.phone, p.operator
        FROM tv_events e
        LEFT JOIN tv_clients c ON c.id = e.client_id
        LEFT JOIN tv_providers p ON p.id = e.provider_id
        ORDER BY e.created_at DESC
        LIMIT :limit OFFSET :offset
    ");
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Dashboard events query error: ' . $e->getMessage());
}

$dashboard_payload = [
    'year' => $current_year,
    'months' => $months_labels,
    'new_clients' => $new_clients_data,
    'renewals' => $renewals_data,
    'earnings' => $earnings_data,
    'paid' => $paid_data,
    'cost' => $cost_data,
    'engineer_visits' => $engineer_visits_monthly,
    'totals' => [
        'sub_profit' => round($total_earned, 2),
        'engineer_visits' => round($engineer_visits_year, 2),
        'provider_cost' => round($total_cost, 2),
    ],
    'labels' => [
        'new_subs' => (string) t('chart_new_subs'),
        'renewals' => (string) t('chart_renewals'),
        'earnings' => (string) t('chart_earnings'),
        'engineer_visits' => (string) (t('chart_engineer_visits') ?? 'Выезды инженера / исправления'),
        'new_clients' => (string) t('chart_new_clients'),
        'earnings_hundreds' => (string) t('chart_earnings_hundreds'),
        'income' => (string) t('income') . ' (€)',
        'expenses' => (string) t('expenses') . ' (€)',
        'profit' => (string) t('profit') . ' (€)',
        'total_revenue' => (string) (t('chart_total_revenue') ?? 'Итого доход'),
        'confirm_sms' => (string) t('confirm_sms'),
        'sms_copied' => (string) t('sms_copied'),
        'error_loading_sms' => (string) t('error_loading_sms'),
        'number' => (string) t('number'),
        'text' => (string) t('text'),
    ],
];

$payload_json = json_encode(
    $dashboard_payload,
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
);
?>
<?php include 'includes/header.php'; ?>
    <div class="p-4">
        <!-- Hero Header -->
        <div class="bento-hero mb-4">
            <div>
                <h1 class="bento-hero-title">
                    <?= htmlspecialchars((string) t('dashboard_brand'), ENT_QUOTES, 'UTF-8') ?>
                    <span class="heading-gold">Hub</span>
                </h1>
                <p class="bento-hero-sub">
                    <?= htmlspecialchars((string) t('hello_user'), ENT_QUOTES, 'UTF-8') ?>,
                    <strong class="text-white"><?= htmlspecialchars((string) ($_SESSION['username'] ?? 'Admin'), ENT_QUOTES, 'UTF-8') ?></strong>
                    &middot; <?= htmlspecialchars((string) t('welcome_title'), ENT_QUOTES, 'UTF-8') ?>
                </p>
            </div>
            <div class="bento-hero-actions">
                <form method="get" action="" class="year-pill-form">
                    <label for="dashboard-year-select">
                        <i class="uil-calendar-alt"></i>
                        <?= htmlspecialchars((string) (t('dashboard_period') ?? 'Период'), ENT_QUOTES, 'UTF-8') ?>:
                    </label>
                    <select id="dashboard-year-select" name="year" class="year-pill-select" onchange="this.form.submit()">
                        <?php foreach ($available_years as $yr): ?>
                            <option value="<?= (int) $yr ?>" <?= $yr === $current_year ? 'selected' : '' ?>>
                                <?= (int) $yr ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <a href="pages/add_client.php" class="btn btn-primary btn-sm px-3">
                    <i class="uil-user-plus me-1"></i> <?= htmlspecialchars((string) t('add_client'), ENT_QUOTES, 'UTF-8') ?>
                </a>
                <form method="post" action="api/download_backup.php" class="d-inline m-0">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($_SESSION['csrf_token'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit" class="btn btn-outline-info btn-sm px-3" title="<?= htmlspecialchars((string) (t('db_backup_desc') ?? 'Скачать актуальную копию базы'), ENT_QUOTES, 'UTF-8') ?>">
                        <i class="uil-database me-1"></i> <?= htmlspecialchars((string) (t('download_db_backup') ?? 'Скачать бэкап базы'), ENT_QUOTES, 'UTF-8') ?>
                    </button>
                </form>
            </div>
        </div>

        <!-- Row 1: KPI Bento Grid -->
        <section class="bento-kpi-grid mb-4" aria-label="Ключевые показатели">
            <article class="bento-kpi-card bento-kpi-card--blue">
                <div class="bento-kpi-top">
                    <span class="bento-kpi-label"><?= htmlspecialchars((string) t('clients'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="bento-kpi-icon"><i class="uil-users-alt"></i></span>
                </div>
                <div class="bento-kpi-value"><?= number_format($total_clients, 0, ',', ' ') ?></div>
                <div class="bento-kpi-meta">
                    <span class="bento-pill"><?= htmlspecialchars((string) t('providers'), ENT_QUOTES, 'UTF-8') ?>: <?= number_format($total_providers, 0, ',', ' ') ?></span>
                </div>
            </article>

            <article class="bento-kpi-card bento-kpi-card--coral">
                <div class="bento-kpi-top">
                    <span class="bento-kpi-label"><?= htmlspecialchars((string) t('subscriptions'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="bento-kpi-icon"><i class="uil-user-exclamation"></i></span>
                </div>
                <div class="bento-kpi-value"><?= number_format($expiring_soon, 0, ',', ' ') ?></div>
                <div class="bento-kpi-meta">
                    <span><?= htmlspecialchars((string) t('expiring_soon_desc'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            </article>

            <article class="bento-kpi-card bento-kpi-card--emerald">
                <div class="bento-kpi-top">
                    <span class="bento-kpi-label"><?= htmlspecialchars((string) t('profit'), ENT_QUOTES, 'UTF-8') ?> (<?= (int) $current_year ?>)</span>
                    <span class="bento-kpi-icon"><i class="uil-euro"></i></span>
                </div>
                <div class="bento-kpi-value"><?= htmlspecialchars(iptvDashEur($total_earned), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="bento-kpi-meta">
                    <span class="bento-pill"><?= htmlspecialchars((string) t('earned_in'), ENT_QUOTES, 'UTF-8') ?> <?= (int) $current_year ?></span>
                </div>
            </article>

            <article class="bento-kpi-card bento-kpi-card--teal">
                <div class="bento-kpi-top">
                    <span class="bento-kpi-label"><?= htmlspecialchars((string) (t('subscription_revenue') ?? t('income')), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="bento-kpi-icon"><i class="uil-chart-line"></i></span>
                </div>
                <div class="bento-kpi-value"><?= htmlspecialchars(iptvDashEur($total_paid), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="bento-kpi-meta">
                    <span class="bento-pill"><?= htmlspecialchars((string) t('for_year'), ENT_QUOTES, 'UTF-8') ?> <?= (int) $current_year ?></span>
                </div>
            </article>

            <article class="bento-kpi-card bento-kpi-card--amber">
                <div class="bento-kpi-top">
                    <span class="bento-kpi-label"><?= htmlspecialchars((string) t('expenses'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="bento-kpi-icon"><i class="uil-bill"></i></span>
                </div>
                <div class="bento-kpi-value"><?= htmlspecialchars(iptvDashEur($total_cost), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="bento-kpi-meta">
                    <span class="bento-pill"><?= htmlspecialchars((string) t('for_year'), ENT_QUOTES, 'UTF-8') ?> <?= (int) $current_year ?></span>
                </div>
            </article>

            <!-- Выделенная золотая карточка: Заработано на исправлениях / выездах инженера -->
            <a href="pages/engineer_visits.php" class="bento-kpi-card bento-kpi-card--gold bento-kpi-card--featured text-decoration-none" title="<?= htmlspecialchars((string) (t('engineer_visits_open_log') ?? 'Открыть журнал выездов'), ENT_QUOTES, 'UTF-8') ?>">
                <div class="bento-kpi-top">
                    <span class="bento-kpi-label"><?= htmlspecialchars((string) (t('engineer_visits_earned_title') ?? 'Заработано на исправлениях / выездах инженера'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="bento-kpi-icon"><i class="uil-wrench"></i></span>
                </div>
                <div class="bento-kpi-value"><?= htmlspecialchars(iptvDashEur($engineer_visits_all_time), ENT_QUOTES, 'UTF-8') ?></div>
                <div class="bento-kpi-meta">
                    <span class="bento-pill"><?= htmlspecialchars((string) (t('engineer_visits_count') ?? 'Выездов'), ENT_QUOTES, 'UTF-8') ?>: <?= number_format($engineer_visits_count, 0, ',', ' ') ?></span>
                    <span><?= (int) $current_year ?>: <?= htmlspecialchars(iptvDashEur($engineer_visits_year), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            </a>
        </section>

        <!-- Row 2: Full-Width Hero Spline Area Chart -->
        <section class="mb-4">
            <div class="bento-chart-card">
                <div class="bento-chart-header">
                    <div>
                        <h2 class="bento-chart-title"><?= htmlspecialchars((string) t('finance_chart_title'), ENT_QUOTES, 'UTF-8') ?></h2>
                        <p class="bento-chart-subtitle"><?= htmlspecialchars((string) t('earnings_monthly'), ENT_QUOTES, 'UTF-8') ?> &middot; <?= (int) $current_year ?></p>
                    </div>
                    <span class="bento-badge">
                        <i class="uil-chart-growth"></i>
                        <?= htmlspecialchars(iptvDashEur($combined_year_profit), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
                <div class="bento-canvas-wrap bento-canvas-wrap--hero">
                    <canvas id="chartFinance"></canvas>
                </div>
            </div>
        </section>

        <!-- Row 3: 2-Column Bento Split (Subscriptions vs Engineer Visits + Revenue Mix Donut & Insight) -->
        <section class="row g-3 mb-4">
            <div class="col-xl-7">
                <div class="bento-chart-card">
                    <div class="bento-chart-header">
                        <div>
                            <h2 class="bento-chart-title"><?= htmlspecialchars((string) (t('chart_tv_vs_visits_title') ?? 'Подписки vs выезды инженера'), ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="bento-chart-subtitle"><?= htmlspecialchars((string) t('earnings_monthly'), ENT_QUOTES, 'UTF-8') ?> (€) &middot; <?= (int) $current_year ?></p>
                        </div>
                        <div class="bento-toggle-group" role="group">
                            <button type="button" class="bento-toggle-btn is-active" data-visits-mode="grouped"><?= htmlspecialchars((string) (t('chart_mode_grouped') ?? 'Рядом'), ENT_QUOTES, 'UTF-8') ?></button>
                            <button type="button" class="bento-toggle-btn" data-visits-mode="stacked"><?= htmlspecialchars((string) (t('chart_mode_stacked') ?? 'С накоплением'), ENT_QUOTES, 'UTF-8') ?></button>
                        </div>
                    </div>
                    <div class="bento-canvas-wrap">
                        <canvas id="myChart2"></canvas>
                    </div>
                </div>
            </div>

            <div class="col-xl-5">
                <div class="bento-chart-card">
                    <div class="bento-chart-header">
                        <div>
                            <h2 class="bento-chart-title"><?= htmlspecialchars((string) (t('chart_revenue_mix_title') ?? 'Структура доходов'), ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="bento-chart-subtitle"><?= htmlspecialchars((string) (t('chart_revenue_mix_subtitle') ?? 'Подписки, выезды инженера и расходы'), ENT_QUOTES, 'UTF-8') ?> (<?= (int) $current_year ?>)</p>
                        </div>
                        <span class="bento-badge bento-badge--gold"><?= (int) $current_year ?></span>
                    </div>
                    <div class="bento-canvas-wrap bento-canvas-wrap--donut">
                        <canvas id="revenueMixDonut"></canvas>
                    </div>
                    <ul id="revenueMixLegend" class="bento-donut-legend"></ul>

                    <!-- Frosted teal-tinted Insight Callout -->
                    <div class="bento-insight-callout">
                        <span class="bento-insight-icon"><i class="uil-lightbulb-alt"></i></span>
                        <div class="bento-insight-body">
                            <span class="bento-insight-title"><?= htmlspecialchars((string) (t('insight_title') ?? 'Аналитический инсайт'), ENT_QUOTES, 'UTF-8') ?></span>
                            <?php if ($engineer_visits_year > 0 && $combined_year_profit > 0): ?>
                                <?= htmlspecialchars((string) (t('engineer_visits_earned_title') ?? 'Выезды инженера'), ENT_QUOTES, 'UTF-8') ?>:
                                <strong><?= htmlspecialchars(iptvDashEur($engineer_visits_year), ENT_QUOTES, 'UTF-8') ?></strong>
                                (<strong><?= htmlspecialchars(str_replace('.', ',', (string) $visits_share_pct), ENT_QUOTES, 'UTF-8') ?>%</strong> <?= htmlspecialchars((string) t('for_year'), ENT_QUOTES, 'UTF-8') ?> <?= (int) $current_year ?>).
                                <?php if ($peak_month_idx >= 0): ?>
                                    Пик: <strong><?= htmlspecialchars($months_labels[$peak_month_idx], ENT_QUOTES, 'UTF-8') ?></strong> (<?= htmlspecialchars(iptvDashEur($peak_month_val), ENT_QUOTES, 'UTF-8') ?>).
                                <?php endif; ?>
                            <?php elseif ($peak_month_idx >= 0 && $peak_month_val > 0): ?>
                                Лучший месяц <?= (int) $current_year ?>: <strong><?= htmlspecialchars($months_labels[$peak_month_idx], ENT_QUOTES, 'UTF-8') ?></strong> — <strong><?= htmlspecialchars(iptvDashEur($peak_month_val), ENT_QUOTES, 'UTF-8') ?></strong>.
                            <?php else: ?>
                                <?= htmlspecialchars((string) t('statistics_year'), ENT_QUOTES, 'UTF-8') ?>: данные обновляются автоматически при добавлении подписок и платных выездов инженера.
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Row 4: Subscriptions/Renewals Bar + Combined Year Trend -->
        <section class="row g-3 mb-4">
            <div class="col-lg-6">
                <div class="bento-chart-card">
                    <div class="bento-chart-header">
                        <div>
                            <h2 class="bento-chart-title"><?= htmlspecialchars((string) t('subscriptions_and_renewals'), ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="bento-chart-subtitle"><?= (int) $current_year ?></p>
                        </div>
                    </div>
                    <div class="bento-canvas-wrap">
                        <canvas id="myChart"></canvas>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="bento-chart-card">
                    <div class="bento-chart-header">
                        <div>
                            <h2 class="bento-chart-title"><?= htmlspecialchars((string) t('statistics_year'), ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="bento-chart-subtitle"><?= htmlspecialchars((string) t('chart_new_clients'), ENT_QUOTES, 'UTF-8') ?> &middot; <?= htmlspecialchars((string) t('chart_earnings_hundreds'), ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                    </div>
                    <div class="bento-canvas-wrap">
                        <canvas id="chart3"></canvas>
                    </div>
                </div>
            </div>
        </section>

        <!-- Expiring Subscriptions -->
        <section class="admins mb-4">
            <div class="box p-4">
                <h4 class="mb-3"><?= htmlspecialchars((string) t('subscriptions_expiring_header'), ENT_QUOTES, 'UTF-8') ?></h4>
                <?php if (empty($expiring_clients)): ?>
                    <p class="text-muted mb-0"><?= htmlspecialchars((string) t('no_expiring_subscriptions'), ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                    <?php foreach ($expiring_clients as $client): ?>
                        <?php $daysLeft = (int) ($client['days_left'] ?? 0); ?>
                        <div class="admin bento-list-item d-flex align-items-center p-3 mb-2" style="cursor: pointer;" onclick="viewIndexClient(<?= (int) $client['id'] ?>);">
                            <div class="img flex-shrink-0">
                                <div class="rounded-circle bg-<?= $daysLeft <= 7 ? 'danger' : ($daysLeft <= 14 ? 'warning' : 'info') ?> d-flex align-items-center justify-content-center" style="width: 52px; height: 52px;">
                                    <span class="text-white fw-bold"><?= $daysLeft ?><?= htmlspecialchars((string) t('days_short'), ENT_QUOTES, 'UTF-8') ?></span>
                                </div>
                            </div>
                            <div class="ms-3 flex-grow-1" style="min-width: 0;">
                                <h3 class="fs-6 fw-bold mb-1 text-white"><?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></h3>
                                <p class="mb-1 small text-muted"><?= htmlspecialchars((string) t('phone'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) ($client['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
                                <p class="mb-0 small text-muted text-truncate">
                                    <?= htmlspecialchars((string) t('address'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) ($client['address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                    | <?= htmlspecialchars((string) t('provider'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) ($client['operator'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                </p>
                            </div>
                            <?php if (!empty($client['phone'])): ?>
                                <div class="ms-2 flex-shrink-0">
                                    <button type="button" class="btn btn-sm btn-outline-success"
                                            data-phone="<?= htmlspecialchars((string) ($client['phone'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            data-name="<?= htmlspecialchars((string) ($client['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                            onclick="event.stopPropagation(); sendRenewalSMS(this.dataset.phone, this.dataset.name); return false;"
                                            title="<?= htmlspecialchars((string) t('send_sms'), ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="uil-envelope"></i> SMS
                                    </button>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <!-- Event Feed -->
        <section class="mb-2">
            <div class="box p-4">
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <h4 class="mb-0"><?= htmlspecialchars((string) t('event_feed'), ENT_QUOTES, 'UTF-8') ?></h4>
                    <span class="bento-badge"><?= number_format($total_events, 0, ',', ' ') ?> <?= htmlspecialchars((string) (t('events_total') ?? 'events'), ENT_QUOTES, 'UTF-8') ?></span>
                </div>

                <?php if (empty($events)): ?>
                    <p class="text-muted mb-0"><?= htmlspecialchars((string) t('no_events'), ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-2">
                        <?php foreach ($events as $ev): ?>
                            <?php
                            $evType = (string) ($ev['type'] ?? '');
                            $evBg = $evType === 'payment_recorded' ? 'bg-success' : ($evType === 'engineer_visit' ? 'bg-warning' : ($evType === 'client_created' ? 'bg-primary' : 'bg-info'));
                            $evSymbol = $evType === 'payment_recorded' ? '€' : ($evType === 'engineer_visit' ? '🔧' : ($evType === 'client_created' ? '+' : '+M'));
                            $evTitle = $evType === 'payment_recorded'
                                ? (string) t('payment')
                                : ($evType === 'engineer_visit'
                                    ? (string) (t('payment_type_engineer_visit') ?? 'Выезд инженера')
                                    : ($evType === 'client_created' ? (string) t('new_client') : (string) t('renewal')));
                            ?>
                            <div class="bento-list-item d-flex align-items-center p-2 px-3">
                                <div class="flex-shrink-0">
                                    <div class="rounded-circle d-flex align-items-center justify-content-center <?= $evBg ?>" style="width: 38px; height: 38px;">
                                        <span class="text-white fw-bold small"><?= $evSymbol ?></span>
                                    </div>
                                </div>
                                <div class="ms-3 flex-grow-1" style="min-width: 0;">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-1">
                                        <h3 class="fs-6 mb-0 fw-semibold text-white"><?= htmlspecialchars($evTitle, ENT_QUOTES, 'UTF-8') ?></h3>
                                        <small class="text-muted"><?= htmlspecialchars((string) ($ev['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                                    </div>
                                    <p class="mb-0 small text-muted text-break">
                                        <?= htmlspecialchars((string) t('client'), ENT_QUOTES, 'UTF-8') ?>:
                                        <strong class="text-white"><?= htmlspecialchars((string) ($ev['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                                        <?php if (!empty($ev['operator'])): ?> | <?= htmlspecialchars((string) $ev['operator'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                                        <?php if ($evType === 'payment_recorded' || $evType === 'engineer_visit'): ?>
                                            | <span class="fw-bold" style="color: var(--accent-teal);">€<?= number_format((float) ($ev['amount'] ?? 0), 2) ?></span>
                                        <?php elseif ($evType === 'subscription_extended'): ?>
                                            | <?= (int) ($ev['months'] ?? 0) ?> <?= htmlspecialchars((string) (t('mon') ?? 'mon'), ENT_QUOTES, 'UTF-8') ?>.
                                        <?php endif; ?>
                                        <?php if (!empty($ev['user'])): ?> | <i class="uil-user"></i> <?= htmlspecialchars((string) $ev['user'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>
                                    </p>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <?php if ($total_pages > 1): ?>
                        <?php $yearQuery = $current_year !== $real_current_year ? ('&year=' . $current_year) : ''; ?>
                        <nav aria-label="Event feed pagination" class="mt-3">
                            <ul class="pagination pagination-sm justify-content-center mb-0">
                                <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                                    <a class="page-link" href="?page=<?= $page - 1 ?><?= $yearQuery ?>" aria-label="Previous"><span aria-hidden="true">&laquo;</span></a>
                                </li>
                                <?php
                                $range = 2;
                                $start_page = max(1, $page - $range);
                                $end_page = min($total_pages, $page + $range);
                                if ($start_page > 1) {
                                    echo '<li class="page-item"><a class="page-link" href="?page=1' . $yearQuery . '">1</a></li>';
                                    if ($start_page > 2) {
                                        echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                                    }
                                }
                                for ($i = $start_page; $i <= $end_page; $i++) {
                                    echo '<li class="page-item ' . ($i === $page ? 'active' : '') . '"><a class="page-link" href="?page=' . $i . $yearQuery . '">' . $i . '</a></li>';
                                }
                                if ($end_page < $total_pages) {
                                    if ($end_page < $total_pages - 1) {
                                        echo '<li class="page-item disabled"><span class="page-link">...</span></li>';
                                    }
                                    echo '<li class="page-item"><a class="page-link" href="?page=' . $total_pages . $yearQuery . '">' . $total_pages . '</a></li>';
                                }
                                ?>
                                <li class="page-item <?= ($page >= $total_pages) ? 'disabled' : '' ?>">
                                    <a class="page-link" href="?page=<?= $page + 1 ?><?= $yearQuery ?>" aria-label="Next"><span aria-hidden="true">&raquo;</span></a>
                                </li>
                            </ul>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </section>
    </div>

<!-- Модальное окно просмотра клиента на главной -->
<div class="modal fade" id="viewIndexModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><?= htmlspecialchars((string) t('client_info'), ENT_QUOTES, 'UTF-8') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars((string) t('close'), ENT_QUOTES, 'UTF-8') ?>"></button>
            </div>
            <div class="modal-body" id="indexClientInfo"></div>
            <div class="modal-footer justify-content-between flex-wrap gap-2">
                <div class="d-flex flex-wrap gap-2">
                    <a href="#" id="indexBtnExtend" class="btn btn-success"><?= htmlspecialchars((string) t('extend_subscription_title'), ENT_QUOTES, 'UTF-8') ?></a>
                    <a href="#" id="indexBtnEdit" class="btn btn-primary"><?= htmlspecialchars((string) t('edit_client'), ENT_QUOTES, 'UTF-8') ?></a>
                    <a href="#" id="indexBtnVisits" class="btn btn-gold"><i class="uil-wrench me-1"></i><?= htmlspecialchars((string) (t('engineer_visits_nav') ?? 'Выезды инженера'), ENT_QUOTES, 'UTF-8') ?></a>
                </div>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars((string) t('close'), ENT_QUOTES, 'UTF-8') ?></button>
            </div>
        </div>
    </div>
</div>

<script id="iptv-dashboard-data" type="application/json"><?= $payload_json !== false ? $payload_json : '{}' ?></script>
<script>
(function() {
    'use strict';

    const dataEl = document.getElementById('iptv-dashboard-data');
    const D = dataEl ? JSON.parse(dataEl.textContent || '{}') : {};
    const L = D.labels || {};
    const months = D.months || [];

    const PALETTE = {
        teal: '#2DD4BF',
        tealGlow: 'rgba(45, 212, 191, 0.52)',
        tealTop: 'rgba(45, 212, 191, 0.30)',
        tealBottom: 'rgba(45, 212, 191, 0.00)',
        tealBarTop: 'rgba(45, 212, 191, 0.94)',
        tealBarBottom: 'rgba(20, 184, 166, 0.38)',
        blue: '#3B82F6',
        blueTop: 'rgba(59, 130, 246, 0.24)',
        blueBottom: 'rgba(59, 130, 246, 0.00)',
        blueBarTop: 'rgba(59, 130, 246, 0.92)',
        blueBarBottom: 'rgba(59, 130, 246, 0.38)',
        gold: '#EAB308',
        goldWarm: '#F2B94B',
        goldTop: 'rgba(234, 179, 8, 0.26)',
        goldBottom: 'rgba(234, 179, 8, 0.00)',
        goldBarTop: 'rgba(231, 201, 138, 0.95)',
        goldBarBottom: 'rgba(212, 175, 106, 0.42)',
        emerald: '#34D399',
        coral: '#F87171',
        textPrimary: '#F8FAFC',
        textSecondary: '#94A3B8',
        grid: 'rgba(255, 255, 255, 0.06)',
        ringBorder: 'rgba(10, 19, 29, 0.92)',
        emptyRing: 'rgba(255, 255, 255, 0.09)'
    };

    const FONT = 'Inter, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';

    function fmtEur(val) {
        const num = Number.isFinite(Number(val)) ? Number(val) : 0;
        return new Intl.NumberFormat('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(num) + ' €';
    }

    function fmtCompactEur(val) {
        const num = Number.isFinite(Number(val)) ? Number(val) : 0;
        if (Math.abs(num) >= 1000) {
            return (num / 1000).toFixed(1).replace('.', ',') + 'k €';
        }
        return Math.round(num) + ' €';
    }

    function makeGrad(ctx, chartArea, topColor, bottomColor) {
        if (!chartArea) return topColor;
        const g = ctx.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
        g.addColorStop(0, topColor);
        g.addColorStop(1, bottomColor);
        return g;
    }

    const splineGlowPlugin = {
        id: 'iptvSplineGlow',
        beforeDatasetDraw(chart, args) {
            const ds = chart.data.datasets[args.index];
            if (!ds || !ds.iptvGlow) return;
            const ctx = chart.ctx;
            ctx.save();
            ctx.shadowColor = ds.iptvGlow;
            ctx.shadowBlur = 14;
            ctx.shadowOffsetY = 2;
        },
        afterDatasetDraw(chart, args) {
            const ds = chart.data.datasets[args.index];
            if (!ds || !ds.iptvGlow) return;
            chart.ctx.restore();
        }
    };

    const hoverGuidePlugin = {
        id: 'iptvHoverGuide',
        afterDatasetsDraw(chart) {
            if (chart.config.type !== 'line') return;
            const active = chart.tooltip?.getActiveElements?.() || [];
            if (!active.length) return;
            const x = active[0].element.x;
            const { top, bottom } = chart.chartArea;
            const ctx = chart.ctx;
            ctx.save();
            ctx.beginPath();
            ctx.setLineDash([4, 4]);
            ctx.lineWidth = 1;
            ctx.strokeStyle = 'rgba(45, 212, 191, 0.38)';
            ctx.moveTo(x, top);
            ctx.lineTo(x, bottom);
            ctx.stroke();
            ctx.restore();
        }
    };

    const donutCenterPlugin = {
        id: 'iptvDonutCenter',
        afterDraw(chart, args, opts) {
            if (!opts || !opts.enabled || !chart.chartArea) return;
            const { ctx, chartArea } = chart;
            const cx = (chartArea.left + chartArea.right) / 2;
            const cy = (chartArea.top + chartArea.bottom) / 2;
            let total = 0;
            if (!opts.isEmpty) {
                (chart.data.datasets[0]?.data || []).forEach((v, idx) => {
                    if (chart.getDataVisibility(idx)) total += Number(v) || 0;
                });
            }
            ctx.save();
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.font = `600 11px ${FONT}`;
            ctx.fillStyle = PALETTE.textSecondary;
            ctx.fillText(opts.subtitle || 'Итого', cx, cy - 11);
            ctx.font = `700 17px ${FONT}`;
            ctx.fillStyle = PALETTE.textPrimary;
            ctx.fillText(fmtEur(total), cx, cy + 11);
            ctx.restore();
        }
    };

    window.addEventListener('load', function() {
        if (typeof Chart === 'undefined') return;

        Chart.defaults.font.family = FONT;
        Chart.defaults.font.size = 12;
        Chart.defaults.color = PALETTE.textSecondary;
        Chart.defaults.borderColor = PALETTE.grid;
        Chart.defaults.plugins.tooltip.backgroundColor = 'rgba(8, 16, 26, 0.95)';
        Chart.defaults.plugins.tooltip.titleColor = PALETTE.textPrimary;
        Chart.defaults.plugins.tooltip.bodyColor = '#CBD5E1';
        Chart.defaults.plugins.tooltip.footerColor = PALETTE.teal;
        Chart.defaults.plugins.tooltip.borderColor = 'rgba(45, 212, 191, 0.28)';
        Chart.defaults.plugins.tooltip.borderWidth = 1;
        Chart.defaults.plugins.tooltip.padding = 12;
        Chart.defaults.plugins.tooltip.cornerRadius = 11;

        // 1. Hero Chart: Доходы, расходы, прибыль и выезды инженера
        const cf = document.getElementById('chartFinance');
        if (cf) {
            new Chart(cf, {
                type: 'line',
                plugins: [splineGlowPlugin, hoverGuidePlugin],
                data: {
                    labels: months,
                    datasets: [
                        {
                            label: L.profit || 'Прибыль (€)',
                            data: D.earnings || [],
                            borderColor: PALETTE.teal,
                            iptvGlow: PALETTE.tealGlow,
                            borderWidth: 3,
                            tension: 0.42,
                            fill: true,
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.tealTop, PALETTE.tealBottom),
                            pointRadius: 3.5,
                            pointHoverRadius: 7,
                            pointBackgroundColor: '#ECFEFF',
                            pointBorderColor: PALETTE.teal,
                            pointBorderWidth: 2.5
                        },
                        {
                            label: L.income || 'Доходы (€)',
                            data: D.paid || [],
                            borderColor: PALETTE.blue,
                            borderWidth: 2,
                            tension: 0.42,
                            fill: true,
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.blueTop, PALETTE.blueBottom),
                            pointRadius: 2.5,
                            pointHoverRadius: 5.5,
                            pointBackgroundColor: '#DBEAFE',
                            pointBorderColor: PALETTE.blue,
                            pointBorderWidth: 2
                        },
                        {
                            label: L.engineer_visits || 'Выезды инженера',
                            data: D.engineer_visits || [],
                            borderColor: PALETTE.goldWarm,
                            borderWidth: 2.2,
                            tension: 0.42,
                            fill: true,
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.goldTop, PALETTE.goldBottom),
                            pointRadius: 3,
                            pointHoverRadius: 6,
                            pointBackgroundColor: '#FEF9C3',
                            pointBorderColor: PALETTE.gold,
                            pointBorderWidth: 2
                        },
                        {
                            label: L.expenses || 'Расходы (€)',
                            data: D.cost || [],
                            borderColor: PALETTE.coral,
                            borderDash: [5, 4],
                            borderWidth: 2,
                            tension: 0.42,
                            fill: false,
                            pointRadius: 2,
                            pointHoverRadius: 5,
                            pointBackgroundColor: '#FEE2E2',
                            pointBorderColor: PALETTE.coral,
                            pointBorderWidth: 2
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'end',
                            labels: { color: PALETTE.textSecondary, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14, font: { weight: '600' } }
                        },
                        tooltip: {
                            callbacks: {
                                label: ctx => ` ${ctx.dataset.label}: ${fmtEur(ctx.parsed.y)}`
                            }
                        }
                    },
                    scales: {
                        x: { grid: { display: false }, border: { display: false }, ticks: { color: PALETTE.textSecondary } },
                        y: {
                            beginAtZero: true,
                            border: { display: false, dash: [4, 5] },
                            grid: { color: PALETTE.grid, drawTicks: false },
                            ticks: { color: PALETTE.textSecondary, padding: 8, callback: v => fmtCompactEur(v) }
                        }
                    }
                }
            });
        }

        // 2. Subscriptions Profit vs Paid Engineer Visits (Bar + Grouped/Stacked Toggle)
        const c2 = document.getElementById('myChart2');
        if (c2) {
            const visitsBarChart = new Chart(c2, {
                type: 'bar',
                data: {
                    labels: months,
                    datasets: [
                        {
                            label: L.earnings || 'Заработок (подписки)',
                            data: D.earnings || [],
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.tealBarTop, PALETTE.tealBarBottom),
                            hoverBackgroundColor: PALETTE.teal,
                            borderRadius: 8,
                            borderSkipped: false,
                            maxBarThickness: 22
                        },
                        {
                            label: L.engineer_visits || 'Выезды инженера',
                            data: D.engineer_visits || [],
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.goldBarTop, PALETTE.goldBarBottom),
                            hoverBackgroundColor: PALETTE.goldWarm,
                            borderRadius: 8,
                            borderSkipped: false,
                            maxBarThickness: 22
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'start',
                            labels: { color: PALETTE.textSecondary, usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10, padding: 14, font: { weight: '600' } }
                        },
                        tooltip: {
                            callbacks: {
                                label: ctx => ` ${ctx.dataset.label}: ${fmtEur(ctx.parsed.y)}`,
                                footer: items => {
                                    const s = items.reduce((a, it) => a + (Number(it.parsed.y) || 0), 0);
                                    return `${L.total_revenue || 'Итого'}: ${fmtEur(s)}`;
                                }
                            }
                        }
                    },
                    scales: {
                        x: { stacked: false, grid: { display: false }, border: { display: false }, ticks: { color: PALETTE.textSecondary } },
                        y: {
                            stacked: false,
                            beginAtZero: true,
                            border: { display: false, dash: [4, 5] },
                            grid: { color: PALETTE.grid, drawTicks: false },
                            ticks: { color: PALETTE.textSecondary, padding: 8, callback: v => fmtCompactEur(v) }
                        }
                    }
                }
            });

            document.querySelectorAll('[data-visits-mode]').forEach(btn => {
                btn.addEventListener('click', function() {
                    const stacked = this.dataset.visitsMode === 'stacked';
                    document.querySelectorAll('[data-visits-mode]').forEach(b => b.classList.toggle('is-active', b === this));
                    visitsBarChart.options.scales.x.stacked = stacked;
                    visitsBarChart.options.scales.y.stacked = stacked;
                    visitsBarChart.update();
                });
            });
        }

        // 3. Revenue Mix Donut + Interactive Legend
        const cd = document.getElementById('revenueMixDonut');
        const legendEl = document.getElementById('revenueMixLegend');
        if (cd) {
            const totals = D.totals || {};
            const mixItems = [
                { label: L.profit || 'Прибыль (подписки)', value: Number(totals.sub_profit) || 0, color: PALETTE.teal },
                { label: L.engineer_visits || 'Выезды инженера', value: Number(totals.engineer_visits) || 0, color: PALETTE.gold },
                { label: L.expenses || 'Расходы (провайдеры)', value: Number(totals.provider_cost) || 0, color: PALETTE.blue }
            ];
            const mixSum = mixItems.reduce((a, i) => a + i.value, 0);
            const isEmpty = mixSum <= 0;

            const donutChart = new Chart(cd, {
                type: 'doughnut',
                plugins: [donutCenterPlugin],
                data: {
                    labels: isEmpty ? ['—'] : mixItems.map(i => i.label),
                    datasets: [{
                        data: isEmpty ? [1] : mixItems.map(i => i.value),
                        backgroundColor: isEmpty ? [PALETTE.emptyRing] : mixItems.map(i => i.color),
                        borderColor: PALETTE.ringBorder,
                        borderWidth: isEmpty ? 0 : 3.5,
                        hoverOffset: isEmpty ? 0 : 6,
                        borderRadius: isEmpty ? 0 : 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '70%',
                    plugins: {
                        legend: { display: false },
                        iptvDonutCenter: { enabled: true, isEmpty, subtitle: L.total_revenue || 'Итого' },
                        tooltip: {
                            enabled: !isEmpty,
                            callbacks: {
                                label: ctx => {
                                    const val = Number(ctx.parsed) || 0;
                                    const pct = mixSum > 0 ? ((val / mixSum) * 100).toFixed(1).replace('.', ',') : '0,0';
                                    return ` ${ctx.label}: ${fmtEur(val)} (${pct}%)`;
                                }
                            }
                        }
                    }
                }
            });

            if (legendEl) {
                legendEl.innerHTML = '';
                mixItems.forEach((item, idx) => {
                    const pct = mixSum > 0 ? ((item.value / mixSum) * 100).toFixed(1).replace('.', ',') : '0,0';
                    const li = document.createElement('li');
                    li.className = 'bento-donut-legend-item';
                    li.innerHTML = `
                        <span class="d-flex align-items-center gap-2 text-truncate">
                            <span class="bento-legend-dot" style="background:${item.color};color:${item.color};"></span>
                            <span class="text-truncate" style="color:#94A3B8;"></span>
                        </span>
                        <span class="d-flex align-items-center gap-2 flex-shrink-0">
                            <strong style="color:#F8FAFC;"></strong>
                            <span class="bento-badge" style="padding:2px 7px;font-size:0.7rem;">${pct}%</span>
                        </span>`;
                    li.querySelector('span[style="color:#94A3B8;"]').textContent = item.label;
                    li.querySelector('strong').textContent = fmtEur(item.value);
                    if (!isEmpty) {
                        li.addEventListener('click', () => {
                            donutChart.toggleDataVisibility(idx);
                            donutChart.update();
                            li.classList.toggle('is-hidden', !donutChart.getDataVisibility(idx));
                        });
                    }
                    legendEl.appendChild(li);
                });
            }
        }

        // 4. Subscriptions & Renewals Rounded Bar Chart
        const c1 = document.getElementById('myChart');
        if (c1) {
            new Chart(c1, {
                type: 'bar',
                data: {
                    labels: months,
                    datasets: [
                        {
                            label: L.new_subs || 'Новые подписки',
                            data: D.new_clients || [],
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.tealBarTop, PALETTE.tealBarBottom),
                            hoverBackgroundColor: PALETTE.teal,
                            borderRadius: 7,
                            borderSkipped: false,
                            maxBarThickness: 20
                        },
                        {
                            label: L.renewals || 'Продления',
                            data: D.renewals || [],
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.blueBarTop, PALETTE.blueBarBottom),
                            hoverBackgroundColor: PALETTE.blue,
                            borderRadius: 7,
                            borderSkipped: false,
                            maxBarThickness: 20
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'start',
                            labels: { color: PALETTE.textSecondary, usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 10, padding: 14, font: { weight: '600' } }
                        }
                    },
                    scales: {
                        x: { grid: { display: false }, border: { display: false }, ticks: { color: PALETTE.textSecondary } },
                        y: {
                            beginAtZero: true,
                            border: { display: false, dash: [4, 5] },
                            grid: { color: PALETTE.grid, drawTicks: false },
                            ticks: { color: PALETTE.textSecondary, precision: 0 }
                        }
                    }
                }
            });
        }

        // 5. Combined Year Statistics Area Chart
        const c3 = document.getElementById('chart3');
        if (c3) {
            new Chart(c3, {
                type: 'line',
                plugins: [splineGlowPlugin, hoverGuidePlugin],
                data: {
                    labels: months,
                    datasets: [
                        {
                            label: L.new_clients || 'Новые клиенты',
                            data: D.new_clients || [],
                            borderColor: PALETTE.blue,
                            borderWidth: 2.2,
                            tension: 0.4,
                            fill: true,
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, PALETTE.blueTop, PALETTE.blueBottom),
                            pointRadius: 3,
                            pointHoverRadius: 6,
                            pointBackgroundColor: '#DBEAFE',
                            pointBorderColor: PALETTE.blue,
                            pointBorderWidth: 2
                        },
                        {
                            label: L.earnings_hundreds || 'Заработок (сотни €)',
                            data: (D.earnings || []).map(v => Number(((Number(v) || 0) / 100).toFixed(2))),
                            borderColor: PALETTE.emerald,
                            iptvGlow: 'rgba(52, 211, 153, 0.45)',
                            borderWidth: 2.5,
                            tension: 0.4,
                            fill: true,
                            backgroundColor: ctx => makeGrad(ctx.chart.ctx, ctx.chart.chartArea, 'rgba(52, 211, 153, 0.25)', 'rgba(52, 211, 153, 0.0)'),
                            pointRadius: 3,
                            pointHoverRadius: 6,
                            pointBackgroundColor: '#ECFDF5',
                            pointBorderColor: PALETTE.emerald,
                            pointBorderWidth: 2
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'start',
                            labels: { color: PALETTE.textSecondary, usePointStyle: true, pointStyle: 'circle', boxWidth: 8, padding: 14, font: { weight: '600' } }
                        }
                    },
                    scales: {
                        x: { grid: { display: false }, border: { display: false }, ticks: { color: PALETTE.textSecondary } },
                        y: {
                            beginAtZero: true,
                            border: { display: false, dash: [4, 5] },
                            grid: { color: PALETTE.grid, drawTicks: false },
                            ticks: { color: PALETTE.textSecondary }
                        }
                    }
                }
            });
        }
    });

    window.sendRenewalSMS = function(phone, clientName) {
        const cleanPhone = String(phone || '').replace(/\D/g, '');
        fetch(`pages/get_sms_template.php?name=${encodeURIComponent(clientName)}&phone=${encodeURIComponent(phone)}`)
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    const message = data.template;
                    const isAndroid = /Android/i.test(navigator.userAgent);
                    const isIOS = /iPhone|iPad|iPod/i.test(navigator.userAgent);
                    if (isAndroid || isIOS) {
                        window.location.href = `sms:${cleanPhone}${isIOS ? '&' : '?'}body=${encodeURIComponent(message)}`;
                    } else if (confirm(`${L.confirm_sms} ${phone}?\n\n${L.text}:\n${message}`)) {
                        navigator.clipboard.writeText(message).then(() => {
                            alert(`${L.sms_copied}\n${L.number}: ${phone}`);
                        }).catch(() => {
                            alert(`${L.number}: ${phone}\n${message}`);
                        });
                    }
                }
            })
            .catch(err => {
                console.error('SMS error:', err);
                alert(L.error_loading_sms || 'Error');
            });
    };

    function escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    window.viewIndexClient = function(clientId) {
        fetch('pages/get_client.php?id=' + encodeURIComponent(clientId))
            .then(r => r.json())
            .then(data => {
                if (!data.success || !data.client) return;
                const client = data.client;
                const visitsList = Array.isArray(client.engineer_visits) ? client.engineer_visits : [];
                const visitsCount = Number.isFinite(Number(client.engineer_visits_count))
                    ? Number(client.engineer_visits_count)
                    : visitsList.length;
                const visitsTotal = Number.isFinite(Number(client.engineer_visits_total))
                    ? Number(client.engineer_visits_total)
                    : parseFloat(client.engineer_visit_fee || 0);
                const visitNote = client.engineer_visit_note || '';

                let visitsSectionHtml = '';
                if (visitsCount > 0 || visitsTotal > 0 || visitsList.length > 0) {
                    const recentItems = visitsList.slice(0, 5).map(v => `
                        <li class="d-flex justify-content-between align-items-start gap-2 py-1" style="border-bottom:1px solid rgba(255,255,255,0.07);">
                            <div style="min-width:0;">
                                <small class="text-muted d-block">${escapeHtml(v.visit_date || v.created_at || '')}</small>
                                <span>${escapeHtml(v.work_done || '')}</span>
                            </div>
                            <strong class="flex-shrink-0" style="color:#E7C98A;">€${parseFloat(v.cost || 0).toFixed(2)}</strong>
                        </li>
                    `).join('');
                    visitsSectionHtml = `
                        <div class="mt-3 p-3 rounded" style="background:rgba(212,175,106,0.10);border:1px solid rgba(212,175,106,0.28);">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                <strong style="color:#E7C98A;"><i class="uil-wrench me-1"></i><?= htmlspecialchars((string) (t('engineer_visit_history') ?? 'История выездов инженера'), ENT_QUOTES, 'UTF-8') ?></strong>
                                <span class="bento-badge bento-badge--gold">${visitsCount}× &middot; €${visitsTotal.toFixed(2)}</span>
                            </div>
                            ${recentItems
                                ? `<ul class="list-unstyled mb-0 small">${recentItems}</ul>`
                                : (visitNote ? `<p class="mb-0 small">${escapeHtml(visitNote)}</p>` : '')}
                        </div>
                    `;
                }

                const html = `
                    <div class="row">
                        <div class="col-md-6">
                            <p>
                                <strong><?= htmlspecialchars((string) t('status'), ENT_QUOTES, 'UTF-8') ?>:</strong>
                                ${client.days_left !== undefined ?
                                    (client.days_left >= 0
                                        ? '<span class="badge bg-success"><?= htmlspecialchars((string) t('active'), ENT_QUOTES, 'UTF-8') ?></span>'
                                        : '<span class="badge bg-danger"><?= htmlspecialchars((string) t('expired'), ENT_QUOTES, 'UTF-8') ?></span>') : ''}
                            </p>
                            <p><strong><?= htmlspecialchars((string) t('name'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.first_name)}</p>
                            <p><strong><?= htmlspecialchars((string) t('phone'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.phone)}</p>
                            <p><strong><?= htmlspecialchars((string) t('address'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.address) || '<?= htmlspecialchars((string) t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                            <p><strong><?= htmlspecialchars((string) t('provider'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.operator) || '<?= htmlspecialchars((string) t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                        </div>
                        <div class="col-md-6">
                            <p><strong><?= htmlspecialchars((string) t('subscription_date'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.subscription_date)}</p>
                            <p><strong><?= htmlspecialchars((string) t('subscription_term'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.months)} <?= htmlspecialchars((string) t('months_suffix'), ENT_QUOTES, 'UTF-8') ?></p>
                            ${client.expiration_date ? `<p><strong><?= htmlspecialchars((string) t('current_expiration'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.expiration_date)}</p>` : ''}
                            ${client.days_left !== undefined ?
                                (client.days_left >= 0
                                    ? `<p><strong><?= htmlspecialchars((string) t('map_popup_days_left'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${Math.floor(client.days_left / 30) > 0 ? Math.floor(client.days_left / 30) + ' <?= htmlspecialchars((string) t('months_suffix'), ENT_QUOTES, 'UTF-8') ?> ' : ''}${client.days_left % 30} <?= htmlspecialchars((string) t('days'), ENT_QUOTES, 'UTF-8') ?></p>`
                                    : `<p><strong><?= htmlspecialchars((string) t('map_popup_days_left'), ENT_QUOTES, 'UTF-8') ?>:</strong> <span class="text-danger"><?= htmlspecialchars((string) t('expired'), ENT_QUOTES, 'UTF-8') ?></span></p>`) : ''}
                            <p><strong><?= htmlspecialchars((string) t('login_label'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.login) || '<?= htmlspecialchars((string) t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                            <p><strong><?= htmlspecialchars((string) t('password_label'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.password) || '<?= htmlspecialchars((string) t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                        </div>
                        <div class="col-12">
                            <hr>
                            <p><strong><?= htmlspecialchars((string) t('device_count'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.device_count)}</p>
                            <p><strong><?= htmlspecialchars((string) t('viewing_program_label'), ENT_QUOTES, 'UTF-8') ?>:</strong> ${escapeHtml(client.viewing_program) || '<?= htmlspecialchars((string) t('none'), ENT_QUOTES, 'UTF-8') ?>'}</p>
                            <p><strong><?= htmlspecialchars((string) t('paid_eur'), ENT_QUOTES, 'UTF-8') ?>:</strong> €${parseFloat(client.paid || 0).toFixed(2)}</p>
                            <p><strong><?= htmlspecialchars((string) t('provider_cost_eur'), ENT_QUOTES, 'UTF-8') ?>:</strong> €${parseFloat(client.provider_cost || 0).toFixed(2)}</p>
                            <p><strong><?= htmlspecialchars((string) t('my_earned_eur'), ENT_QUOTES, 'UTF-8') ?>:</strong> €${parseFloat(client.earned || 0).toFixed(2)}</p>
                            ${visitsSectionHtml}
                            <hr>
                            <p><strong><?= htmlspecialchars((string) t('notes'), ENT_QUOTES, 'UTF-8') ?>:</strong></p>
                            <div class="bg-dark p-2 rounded text-white">${escapeHtml(client.notes) || '<?= htmlspecialchars((string) t('none'), ENT_QUOTES, 'UTF-8') ?>'}</div>
                        </div>
                    </div>
                `;
                document.getElementById('indexClientInfo').innerHTML = html;
                document.getElementById('indexBtnExtend').href = 'pages/tv_clients.php#extend-' + encodeURIComponent(client.id);
                document.getElementById('indexBtnEdit').href = 'pages/tv_clients.php#edit-' + encodeURIComponent(client.id);
                const visitsBtn = document.getElementById('indexBtnVisits');
                if (visitsBtn) {
                    visitsBtn.href = 'pages/engineer_visits.php?client_id=' + encodeURIComponent(client.id);
                }
                const viewModal = new bootstrap.Modal(document.getElementById('viewIndexModal'));
                viewModal.show();
            })
            .catch(err => console.error('Client view error:', err));
    };
})();
</script>
<?php include 'includes/footer.php'; ?>
