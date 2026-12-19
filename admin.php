<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!defined('BASE_PATH')) {
    define('BASE_PATH', __DIR__);
}
require_once __DIR__ . '/config/db.php';

// Проверка авторизации
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: index.php');
    exit();
}

// Текущая страница и допустимые маршруты
$page = (string) ($_GET['page'] ?? 'dashboard');
$allowed_pages = [
    'dashboard',
    'clients',
    'invoices',
    'bank',
    'hosting',
    'edit_client',
    'client_invoices',
    'tv_clients',
    'tv_providers',
];

$page_titles = [
    'dashboard'       => 'Панель управления',
    'clients'         => 'Клиенты',
    'invoices'        => 'Счета',
    'bank'            => 'Банковские выписки',
    'hosting'         => 'Хостинг',
    'edit_client'     => 'Редактирование клиента',
    'client_invoices' => 'Счета клиента',
    'tv_clients'      => 'TV Клиенты',
    'tv_providers'    => 'TV Провайдеры',
];
$current_title = $page_titles[$page] ?? 'Админ-панель';
$tv_section_active = in_array($page, ['tv_clients', 'tv_providers'], true);

// Получаем количество клиентов с истекающей подпиской
$clients_with_expiring_subscriptions = 0;
try {
    $stmt = $conn->prepare("SELECT COUNT(*) FROM tv_clients WHERE DATE_ADD(subscription_date, INTERVAL months MONTH) <= NOW() + INTERVAL 1 MONTH");
    $stmt->execute();
    $clients_with_expiring_subscriptions = (int) $stmt->fetchColumn();
} catch (PDOException $e) {
    error_log('TV clients expiring count error: ' . $e->getMessage());
    $clients_with_expiring_subscriptions = 0;
}

$admin_username = (string) ($_SESSION['username'] ?? 'Admin');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($current_title, ENT_QUOTES, 'UTF-8'); ?> — StanDigital PNL</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="css/style.css">
    <link rel="stylesheet" href="css/admin.css">
    <style>
        /* Dark Luxury Glassmorphism Shell Safeguards */
        :root {
            --bg-base: #060B11;
            --bg-deep: #0A141E;
            --bg-glass-shell: rgba(10, 19, 29, 0.76);
            --bg-sidebar: rgba(8, 16, 25, 0.88);
            --bg-card: rgba(16, 29, 43, 0.72);
            --bg-card-hover: rgba(20, 36, 52, 0.86);
            --bg-input: rgba(8, 16, 26, 0.80);
            --border-glass: rgba(255, 255, 255, 0.10);
            --border-highlight: rgba(148, 185, 200, 0.18);
            --accent-teal: #2DD4BF;
            --accent-teal-dark: #14B8A6;
            --accent-gold: #D4AF6A;
            --accent-gold-light: #E7C98A;
            --text-primary: #F8FAFC;
            --text-secondary: #94A3B8;
            --text-muted: #64748B;
            --danger: #F87171;
            --success: #34D399;
        }

        html, body {
            min-height: 100%;
            margin: 0;
            padding: 0;
            background: linear-gradient(155deg, var(--bg-base) 0%, var(--bg-deep) 55%, #07131C 100%);
            color: var(--text-primary);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
            color-scheme: dark;
        }

        /* Ambient fluid ocean-teal & champagne-gold wave backdrop */
        .pnl-ambient-backdrop {
            position: fixed;
            inset: 0;
            z-index: 0;
            overflow: hidden;
            pointer-events: none;
            background:
                radial-gradient(ellipse 68% 52% at 14% 12%, rgba(20, 75, 83, 0.36) 0%, transparent 65%),
                radial-gradient(ellipse 52% 46% at 88% 18%, rgba(201, 169, 110, 0.14) 0%, transparent 62%),
                radial-gradient(ellipse 60% 50% at 72% 88%, rgba(13, 45, 54, 0.42) 0%, transparent 68%);
        }

        .pnl-ambient-backdrop svg {
            position: absolute;
            inset: 0;
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        body.pnl-dark-theme > div.pnl-shell-wrap {
            position: relative;
            z-index: auto;
            min-height: 100vh;
            padding: 18px;
            display: flex;
            flex-direction: column;
        }

        .pnl-glass-shell {
            position: relative;
            flex: 1;
            width: 100%;
            max-width: 1560px;
            margin: 0 auto;
            display: flex;
            border-radius: 22px;
            background: transparent;
            border: 1px solid var(--border-glass);
            box-shadow:
                inset 0 1px 0 var(--border-highlight),
                0 24px 64px rgba(0, 0, 0, 0.52);
        }

        .pnl-glass-shell::before {
            content: "";
            position: absolute;
            inset: 0;
            border-radius: inherit;
            background: var(--bg-glass-shell);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            pointer-events: none;
            z-index: 0;
        }

        /* Left Sidebar */
        .pnl-glass-shell .sidebar {
            width: 252px;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            background: var(--bg-sidebar);
            border-right: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 21px 0 0 21px;
            padding: 22px 14px 18px;
            position: relative;
            z-index: auto;
        }

        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 4px 10px 22px;
            margin-bottom: 10px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            text-decoration: none;
        }

        .sidebar-emblem {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: linear-gradient(145deg, rgba(212, 175, 106, 0.22), rgba(20, 184, 166, 0.14));
            border: 1px solid rgba(212, 175, 106, 0.40);
            box-shadow: 0 6px 18px rgba(0, 0, 0, 0.35), inset 0 1px 0 rgba(231, 201, 138, 0.35);
            flex-shrink: 0;
        }

        .sidebar-brand-text {
            display: flex;
            flex-direction: column;
            line-height: 1.2;
        }

        .sidebar-brand-title {
            font-size: 15px;
            font-weight: 700;
            letter-spacing: 0.01em;
            color: var(--text-primary);
        }

        .sidebar-brand-sub {
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.10em;
            text-transform: uppercase;
            color: var(--accent-gold);
            margin-top: 2px;
        }

        .sidebar-nav-label {
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 0.12em;
            text-transform: uppercase;
            color: var(--text-muted);
            padding: 6px 12px 8px;
        }

        .pnl-glass-shell .sidebar ul {
            list-style: none;
            margin: 0;
            padding: 0;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .pnl-glass-shell .sidebar ul li {
            margin: 0;
        }

        .pnl-glass-shell .sidebar .nav-link,
        .pnl-glass-shell .sidebar .accordion-header {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 11px 13px;
            border-radius: 11px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
            cursor: pointer;
            border: 1px solid transparent;
            background: transparent;
            transition: background 0.2s ease, color 0.2s ease, border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .pnl-glass-shell .sidebar .nav-link i,
        .pnl-glass-shell .sidebar .accordion-header i:first-child {
            width: 18px;
            text-align: center;
            font-size: 14px;
            color: var(--text-muted);
            transition: color 0.2s ease;
        }

        .pnl-glass-shell .sidebar .nav-link:hover,
        .pnl-glass-shell .sidebar .accordion-header:hover {
            background: rgba(255, 255, 255, 0.05);
            color: var(--text-primary);
            border-color: rgba(255, 255, 255, 0.06);
        }

        .pnl-glass-shell .sidebar .nav-link:hover i,
        .pnl-glass-shell .sidebar .accordion-header:hover i:first-child {
            color: var(--accent-teal);
        }

        .pnl-glass-shell .sidebar .nav-link.active,
        .pnl-glass-shell .sidebar .accordion-header.section-active {
            background: linear-gradient(135deg, rgba(45, 212, 191, 0.24) 0%, rgba(56, 189, 248, 0.14) 100%);
            border-color: rgba(94, 234, 212, 0.42);
            color: var(--text-primary);
            box-shadow: 0 0 20px rgba(45, 212, 191, 0.16), inset 0 1px 0 rgba(255, 255, 255, 0.14);
        }

        .pnl-glass-shell .sidebar .nav-link.active i,
        .pnl-glass-shell .sidebar .accordion-header.section-active i:first-child {
            color: var(--accent-teal);
        }

        .pnl-glass-shell .sidebar .arrow {
            margin-left: auto;
            font-size: 11px;
            color: var(--text-muted);
            transition: transform 0.25s ease;
        }

        .pnl-glass-shell .sidebar .accordion-header.active .arrow {
            transform: rotate(180deg);
            color: var(--accent-teal);
        }

        .pnl-glass-shell .sidebar .accordion-content {
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.28s ease;
            padding-left: 10px;
        }

        .pnl-glass-shell .sidebar .accordion-content.active {
            max-height: 220px;
            margin-top: 4px;
        }

        .pnl-glass-shell .sidebar .accordion-content .nav-link {
            padding: 9px 12px 9px 30px;
            font-size: 13.5px;
            margin-bottom: 3px;
        }

        .notification-badge {
            margin-left: auto;
            background: rgba(248, 113, 113, 0.20);
            color: #FCA5A5;
            border: 1px solid rgba(248, 113, 113, 0.45);
            border-radius: 9999px;
            padding: 1px 7px;
            font-size: 11px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            line-height: 1.5;
        }

        .sidebar-footer {
            margin-top: auto;
            padding-top: 16px;
            border-top: 1px solid rgba(255, 255, 255, 0.07);
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        .sidebar-user-chip {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 9px 11px;
            border-radius: 12px;
            background: rgba(16, 29, 43, 0.65);
            border: 1px solid rgba(255, 255, 255, 0.08);
        }

        .sidebar-user-avatar {
            width: 30px;
            height: 30px;
            border-radius: 9999px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            font-weight: 700;
            color: #06131A;
            background: linear-gradient(135deg, var(--accent-gold-light), var(--accent-gold));
            flex-shrink: 0;
        }

        .sidebar-user-meta {
            min-width: 0;
            flex: 1;
        }

        .sidebar-user-name {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-primary);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .sidebar-user-role {
            font-size: 11px;
            color: var(--text-muted);
        }

        .sidebar-logout-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 9px 12px;
            border-radius: 11px;
            text-decoration: none;
            font-size: 13px;
            font-weight: 600;
            color: #FCA5A5;
            background: rgba(248, 113, 113, 0.10);
            border: 1px solid rgba(248, 113, 113, 0.24);
            transition: background 0.2s ease, border-color 0.2s ease, color 0.2s ease;
        }

        .sidebar-logout-btn:hover {
            background: rgba(248, 113, 113, 0.20);
            border-color: rgba(248, 113, 113, 0.45);
            color: #FEE2E2;
        }

        .sidebar-motto {
            font-size: 11px;
            line-height: 1.45;
            color: var(--text-muted);
            text-align: center;
            padding: 2px 6px 0;
            letter-spacing: 0.01em;
        }

        .sidebar-motto span {
            color: var(--accent-gold);
        }

        /* Main Workspace Column */
        .pnl-workspace {
            position: relative;
            z-index: auto;
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
        }

        .pnl-glass-shell .admin-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding: 14px 26px;
            background: rgba(8, 16, 25, 0.52);
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
            border-radius: 0 21px 0 0;
            position: sticky;
            top: 0;
            z-index: 15;
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
        }

        .header-left {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
        }

        .mobile-drawer-btn {
            display: none;
            align-items: center;
            justify-content: center;
            width: 38px;
            height: 38px;
            border-radius: 11px;
            background: rgba(16, 29, 43, 0.85);
            border: 1px solid rgba(255, 255, 255, 0.12);
            color: var(--text-primary);
            cursor: pointer;
            font-size: 16px;
            padding: 0;
            flex-shrink: 0;
        }

        .mobile-drawer-btn:hover {
            border-color: rgba(45, 212, 191, 0.45);
            color: var(--accent-teal);
        }

        .header-breadcrumb {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: var(--text-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .header-breadcrumb .crumb-current {
            color: var(--text-primary);
            font-weight: 600;
        }

        .header-right {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-left: auto;
        }

        .header-action-pill {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 7px 14px;
            border-radius: 9999px;
            font-size: 12.5px;
            font-weight: 600;
            text-decoration: none;
            color: var(--text-secondary);
            background: rgba(16, 29, 43, 0.72);
            border: 1px solid rgba(255, 255, 255, 0.10);
            transition: all 0.2s ease;
        }

        .header-action-pill:hover {
            color: var(--text-primary);
            border-color: rgba(45, 212, 191, 0.42);
            background: rgba(20, 36, 52, 0.90);
        }

        .header-action-pill.logout-pill:hover {
            color: #FCA5A5;
            border-color: rgba(248, 113, 113, 0.42);
        }

        .pnl-glass-shell .main-area {
            flex: 1;
            min-width: 0;
            padding: 26px 28px 34px;
            background: transparent;
        }

        #sidebarOverlay.sidebar-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(3, 7, 12, 0.72);
            backdrop-filter: blur(4px);
            z-index: 90;
        }

        #sidebarOverlay.sidebar-overlay.active {
            display: block;
        }

        .pnl-not-found {
            padding: 48px 24px;
            text-align: center;
            background: var(--bg-card);
            border: 1px solid var(--border-glass);
            border-radius: 16px;
        }

        .pnl-not-found h1 {
            margin: 0 0 10px;
            color: var(--accent-gold-light);
            font-size: 24px;
        }

        .pnl-not-found p {
            margin: 0;
            color: var(--text-secondary);
        }

        @media (max-width: 960px) {
            body.pnl-dark-theme > div.pnl-shell-wrap {
                padding: 10px;
            }

            .pnl-glass-shell {
                border-radius: 16px;
            }

            .mobile-drawer-btn {
                display: inline-flex;
            }

            .pnl-glass-shell .sidebar {
                position: fixed;
                top: 0;
                bottom: 0;
                left: 0;
                width: 268px;
                border-radius: 0;
                transform: translateX(-105%);
                transition: transform 0.26s cubic-bezier(0.4, 0, 0.2, 1);
                z-index: 100;
                box-shadow: 16px 0 48px rgba(0, 0, 0, 0.65);
            }

            .pnl-glass-shell .sidebar.drawer-open {
                transform: translateX(0);
            }

            .pnl-glass-shell .admin-header {
                padding: 12px 16px;
                border-radius: 15px 15px 0 0;
            }

            .pnl-glass-shell .main-area {
                padding: 18px 16px 28px;
            }
        }
    </style>
    <script src="js/admin.js"></script>
</head>
<body class="pnl-dark-theme">
    <!-- Layered Ambient Ocean-Teal & Champagne-Gold Wave Backdrop -->
    <div class="ambient-backdrop pnl-ambient-backdrop" aria-hidden="true">
        <svg viewBox="0 0 1600 1000" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
            <defs>
                <linearGradient id="pnlWaveTeal1" x1="0%" y1="0%" x2="100%" y2="100%">
                    <stop offset="0%" stop-color="#144B53" stop-opacity="0.34"/>
                    <stop offset="55%" stop-color="#0D2D36" stop-opacity="0.20"/>
                    <stop offset="100%" stop-color="#060B11" stop-opacity="0"/>
                </linearGradient>
                <linearGradient id="pnlWaveGold" x1="0%" y1="0%" x2="100%" y2="0%">
                    <stop offset="0%" stop-color="#C9A96E" stop-opacity="0"/>
                    <stop offset="45%" stop-color="#E5C98E" stop-opacity="0.16"/>
                    <stop offset="100%" stop-color="#C9A96E" stop-opacity="0"/>
                </linearGradient>
                <linearGradient id="pnlWaveTeal2" x1="100%" y1="0%" x2="0%" y2="100%">
                    <stop offset="0%" stop-color="#2DD4BF" stop-opacity="0.10"/>
                    <stop offset="50%" stop-color="#144B53" stop-opacity="0.22"/>
                    <stop offset="100%" stop-color="#0A141E" stop-opacity="0"/>
                </linearGradient>
            </defs>
            <path d="M-100,260 C240,120 520,380 910,220 C1230,90 1440,210 1700,140 L1700,-50 L-100,-50 Z" fill="url(#pnlWaveTeal1)"/>
            <path d="M-100,760 C260,600 620,840 1040,670 C1310,560 1490,640 1700,560 L1700,1050 L-100,1050 Z" fill="url(#pnlWaveTeal2)"/>
            <path d="M-80,320 C310,190 640,420 1020,250 C1290,130 1470,220 1680,170" fill="none" stroke="url(#pnlWaveGold)" stroke-width="2.2"/>
            <path d="M-80,680 C340,560 720,760 1120,610 C1370,515 1510,575 1680,520" fill="none" stroke="url(#pnlWaveGold)" stroke-width="1.6"/>
        </svg>
    </div>

    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <div class="pnl-shell-wrap">
        <div class="pnl-glass-shell admin-content">
            <aside class="sidebar" id="adminSidebar" aria-label="Навигация панели">
                <a href="?page=dashboard" class="sidebar-brand">
                    <span class="sidebar-emblem" aria-hidden="true">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M12 2.5L20.5 7.5V16.5L12 21.5L3.5 16.5V7.5L12 2.5Z" stroke="#E7C98A" stroke-width="1.7"/>
                            <path d="M12 6.5L16.8 12L12 17.5L7.2 12L12 6.5Z" fill="url(#emblemGrad)"/>
                            <defs>
                                <linearGradient id="emblemGrad" x1="7.2" y1="6.5" x2="16.8" y2="17.5" gradientUnits="userSpaceOnUse">
                                    <stop stop-color="#E7C98A"/>
                                    <stop offset="1" stop-color="#2DD4BF"/>
                                </linearGradient>
                            </defs>
                        </svg>
                    </span>
                    <span class="sidebar-brand-text">
                        <span class="sidebar-brand-title">StanDigital</span>
                        <span class="sidebar-brand-sub">PNL Hub</span>
                    </span>
                </a>

                <div class="sidebar-nav-label">Управление</div>
                <ul>
                    <li>
                        <a href="?page=dashboard" class="nav-link<?php echo $page === 'dashboard' ? ' active' : ''; ?>">
                            <i class="fas fa-chart-line"></i>
                            <span>Главная</span>
                        </a>
                    </li>
                    <li>
                        <a href="?page=clients" class="nav-link<?php echo in_array($page, ['clients', 'edit_client', 'client_invoices'], true) ? ' active' : ''; ?>">
                            <i class="fas fa-users"></i>
                            <span>Клиенты</span>
                        </a>
                    </li>
                    <li>
                        <a href="?page=invoices" class="nav-link<?php echo $page === 'invoices' ? ' active' : ''; ?>">
                            <i class="fas fa-file-invoice-dollar"></i>
                            <span>Счета</span>
                        </a>
                    </li>
                    <li>
                        <a href="?page=bank" class="nav-link<?php echo $page === 'bank' ? ' active' : ''; ?>">
                            <i class="fas fa-university"></i>
                            <span>Банк</span>
                        </a>
                    </li>
                    <li>
                        <a href="?page=hosting" class="nav-link<?php echo $page === 'hosting' ? ' active' : ''; ?>">
                            <i class="fas fa-server"></i>
                            <span>Хостинг</span>
                        </a>
                    </li>
                    <li class="accordion">
                        <div class="accordion-header<?php echo $tv_section_active ? ' active section-active' : ''; ?>" role="button" tabindex="0" aria-expanded="<?php echo $tv_section_active ? 'true' : 'false'; ?>">
                            <i class="fa-solid fa-tv"></i>
                            <span>TV Сервис</span>
                            <?php if ($clients_with_expiring_subscriptions > 0): ?>
                                <span class="notification-badge" title="Истекающие подписки"><?php echo (int) $clients_with_expiring_subscriptions; ?></span>
                            <?php endif; ?>
                            <i class="fa-solid fa-chevron-down arrow"></i>
                        </div>
                        <div class="accordion-content<?php echo $tv_section_active ? ' active' : ''; ?>">
                            <a href="?page=tv_clients" class="nav-link<?php echo $page === 'tv_clients' ? ' active' : ''; ?>">
                                <i class="fas fa-user-friends"></i>
                                <span>Клиенты</span>
                                <?php if ($clients_with_expiring_subscriptions > 0): ?>
                                    <span class="notification-badge"><?php echo (int) $clients_with_expiring_subscriptions; ?></span>
                                <?php endif; ?>
                            </a>
                            <a href="?page=tv_providers" class="nav-link<?php echo $page === 'tv_providers' ? ' active' : ''; ?>">
                                <i class="fas fa-broadcast-tower"></i>
                                <span>Провайдеры</span>
                            </a>
                        </div>
                    </li>
                </ul>

                <div class="sidebar-footer">
                    <div class="sidebar-user-chip">
                        <div class="sidebar-user-avatar" aria-hidden="true">
                            <?php echo htmlspecialchars(strtoupper(substr($admin_username !== '' ? $admin_username : 'A', 0, 1)), ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                        <div class="sidebar-user-meta">
                            <div class="sidebar-user-name"><?php echo htmlspecialchars($admin_username, ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="sidebar-user-role">Администратор</div>
                        </div>
                    </div>
                    <a href="logout.php" class="sidebar-logout-btn">
                        <i class="fas fa-sign-out-alt"></i>
                        <span>Выйти</span>
                    </a>
                    <div class="sidebar-motto">
                        Ясность финансов &bull; <span>StanDigital</span>
                    </div>
                </div>
            </aside>

            <div class="pnl-workspace">
                <header class="admin-header">
                    <div class="header-left">
                        <button type="button" class="mobile-drawer-btn" id="sidebarToggleBtn" aria-label="Открыть меню" aria-controls="adminSidebar" aria-expanded="false">
                            <i class="fas fa-bars"></i>
                        </button>
                        <div class="header-breadcrumb">
                            <span>PNL Hub</span>
                            <i class="fas fa-chevron-right" style="font-size: 10px; opacity: 0.6;"></i>
                            <span class="crumb-current"><?php echo htmlspecialchars($current_title, ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                    </div>
                    <div class="header-right">
                        <a href="register.php" class="header-action-pill" title="Добавить администратора">
                            <i class="fas fa-user-plus" style="color: var(--accent-gold);"></i>
                            <span>Админ</span>
                        </a>
                        <a href="logout.php" class="header-action-pill logout-pill">
                            <i class="fas fa-sign-out-alt"></i>
                            <span>Выйти</span>
                        </a>
                    </div>
                </header>

                <main class="main-area">
                    <?php
                    if (in_array($page, $allowed_pages, true) && is_file(__DIR__ . "/pages/$page.php")) {
                        include __DIR__ . "/pages/$page.php";
                    } else {
                        echo '<div class="pnl-not-found"><h1>Страница не найдена</h1><p>Запрошенный раздел не существует или недоступен.</p></div>';
                    }
                    ?>
                </main>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const accordionHeaders = document.querySelectorAll('.accordion-header');
            accordionHeaders.forEach(function(header) {
                const toggleAccordion = function() {
                    header.classList.toggle('active');
                    const content = header.nextElementSibling;
                    if (content) {
                        content.classList.toggle('active');
                    }
                    header.setAttribute('aria-expanded', header.classList.contains('active') ? 'true' : 'false');
                };
                header.addEventListener('click', toggleAccordion);
                header.addEventListener('keydown', function(e) {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        toggleAccordion();
                    }
                });
            });

            const sidebar = document.getElementById('adminSidebar');
            const toggleBtn = document.getElementById('sidebarToggleBtn');
            const overlay = document.getElementById('sidebarOverlay');

            function closeDrawer() {
                if (sidebar) sidebar.classList.remove('drawer-open');
                if (overlay) overlay.classList.remove('active');
                if (toggleBtn) toggleBtn.setAttribute('aria-expanded', 'false');
            }

            if (toggleBtn && sidebar && overlay) {
                toggleBtn.addEventListener('click', function() {
                    const isOpen = sidebar.classList.toggle('drawer-open');
                    overlay.classList.toggle('active', isOpen);
                    toggleBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
                });
                overlay.addEventListener('click', closeDrawer);
                document.addEventListener('keydown', function(e) {
                    if (e.key === 'Escape') {
                        closeDrawer();
                    }
                });
            }
        });
    </script>
</body>
</html>
