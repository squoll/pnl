<?php
// pages/engineer_visits.php - Журнал выездов инженера
include_once '../includes/auth.php';
requireAuth();
require_once '../includes/i18n.php';
require_once '../api/engineer_visits.php';

$csrf_token = $security->generateCsrfToken();
ensureEngineerVisitsTable($conn);

function evTr(string $key, string $fallback): string
{
    $val = t($key);
    return ($val !== $key) ? $val : $fallback;
}

$error = null;
$success = null;

// Обработка POST-форм (добавление / удаление выезда)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$security->verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        $error = t('invalid_csrf_token');
    } else {
        $currentUser = isset($_SESSION['username']) ? (string) $_SESSION['username'] : null;

        if (isset($_POST['add_visit'])) {
            $clientId = (int) ($_POST['client_id'] ?? 0);
            $visitDate = trim((string) ($_POST['visit_date'] ?? ''));
            $workDone = trim((string) ($_POST['work_done'] ?? ''));
            $costRaw = str_replace(',', '.', trim((string) ($_POST['cost'] ?? '0')));
            $cost = is_numeric($costRaw) ? (float) $costRaw : -1.0;

            if ($clientId <= 0 || $workDone === '' || $cost < 0) {
                $error = 'Выберите клиента, опишите выполненные работы и укажите корректную стоимость (>= 0).';
            } else {
                try {
                    addEngineerVisitRecord($conn, $clientId, $visitDate, $workDone, $cost, $currentUser);
                    $success = evTr('engineer_visit_added_success', 'Выезд инженера успешно записан!');
                } catch (Exception $e) {
                    error_log('pages/engineer_visits add error: ' . $e->getMessage());
                    $error = 'Ошибка при сохранении выезда инженера.';
                }
            }
        } elseif (isset($_POST['delete_visit'])) {
            $visitId = (int) ($_POST['visit_id'] ?? 0);
            if ($visitId > 0) {
                try {
                    deleteEngineerVisitRecord($conn, $visitId, $currentUser);
                    $success = evTr('engineer_visit_deleted_success', 'Запись выезда удалена.');
                } catch (Exception $e) {
                    error_log('pages/engineer_visits delete error: ' . $e->getMessage());
                    $error = 'Ошибка при удалении записи выезда.';
                }
            }
        }
    }
}

// Справочник клиентов для выпадающего списка и фильтра
$allClients = [];
try {
    $allClients = $conn->query("SELECT id, first_name, phone, address FROM tv_clients ORDER BY first_name ASC")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('pages/engineer_visits clients load error: ' . $e->getMessage());
}

// Доступные годы для фильтра
$availableYears = [];
try {
    $availableYears = $conn->query("SELECT DISTINCT YEAR(visit_date) AS y FROM tv_engineer_visits ORDER BY y DESC")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
}

// Фильтры
$filterClientId = isset($_GET['client_id']) ? (int) $_GET['client_id'] : 0;
$filterYear = isset($_GET['year']) ? (int) $_GET['year'] : 0;
$filterSearch = trim((string) ($_GET['search'] ?? ''));

// Сводные KPI по всему журналу (и с учётом фильтра)
$kpi = [
    'total_visits' => 0,
    'total_cost' => 0.0,
    'unique_clients' => 0,
    'avg_cost' => 0.0,
];
try {
    $row = $conn->query("
        SELECT
            COUNT(*) AS total_visits,
            COALESCE(SUM(cost), 0) AS total_cost,
            COUNT(DISTINCT client_id) AS unique_clients,
            COALESCE(AVG(cost), 0) AS avg_cost
        FROM tv_engineer_visits
    ")->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $kpi['total_visits'] = (int) $row['total_visits'];
        $kpi['total_cost'] = (float) $row['total_cost'];
        $kpi['unique_clients'] = (int) $row['unique_clients'];
        $kpi['avg_cost'] = (float) $row['avg_cost'];
    }
} catch (PDOException $e) {
    error_log('pages/engineer_visits kpi error: ' . $e->getMessage());
}

// Подсчёт количества выездов на каждого клиента (для бейджа «N выезда»)
$clientVisitCounts = [];
try {
    foreach ($conn->query("SELECT client_id, COUNT(*) AS cnt FROM tv_engineer_visits GROUP BY client_id")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $clientVisitCounts[(int) $r['client_id']] = (int) $r['cnt'];
    }
} catch (PDOException $e) {
}

// Выборка журнала выездов с фильтрами
$visits = [];
try {
    $sql = "
        SELECT
            v.*,
            c.first_name AS client_name,
            c.phone AS client_phone,
            c.address AS client_address
        FROM tv_engineer_visits v
        LEFT JOIN tv_clients c ON c.id = v.client_id
    ";
    $where = [];
    $params = [];

    if ($filterClientId > 0) {
        $where[] = "v.client_id = ?";
        $params[] = $filterClientId;
    }
    if ($filterYear > 0) {
        $where[] = "YEAR(v.visit_date) = ?";
        $params[] = $filterYear;
    }
    if ($filterSearch !== '') {
        $like = '%' . $filterSearch . '%';
        $where[] = "(LOWER(v.work_done) LIKE LOWER(?) OR LOWER(c.first_name) LIKE LOWER(?) OR LOWER(c.phone) LIKE LOWER(?))";
        array_push($params, $like, $like, $like);
    }

    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }
    $sql .= " ORDER BY v.visit_date DESC, v.id DESC";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $visits = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('pages/engineer_visits list error: ' . $e->getMessage());
    $error = 'Ошибка при загрузке журнала выездов.';
}

include '../includes/header.php';
?>
<style>
    .ev-page { color: var(--text-primary, #F8FAFC); }
    .ev-hero {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.20);
        border-radius: 16px;
        padding: 20px 24px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .ev-title-gold {
        background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
        -webkit-background-clip: text;
        background-clip: text;
        color: transparent;
    }
    .ev-kpi-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(215px, 1fr));
        gap: 16px;
        margin-bottom: 20px;
    }
    .ev-kpi-card {
        position: relative;
        overflow: hidden;
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.20);
        border-radius: 16px;
        padding: 18px 20px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
    }
    .ev-kpi-card::before {
        content: "";
        position: absolute;
        top: 0; left: 0; right: 0;
        height: 3px;
        background: linear-gradient(90deg, #2DD4BF, #14B8A6);
    }
    .ev-kpi-card--gold {
        background: linear-gradient(135deg, rgba(212, 175, 106, 0.17) 0%, rgba(16, 29, 43, 0.84) 100%);
        border-color: rgba(212, 175, 106, 0.38);
        box-shadow: 0 12px 32px rgba(0, 0, 0, 0.42), 0 0 24px rgba(212, 175, 106, 0.12);
    }
    .ev-kpi-card--gold::before { background: linear-gradient(90deg, #D4AF6A, #E7C98A); }
    .ev-kpi-label {
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #94A3B8;
        margin-bottom: 8px;
    }
    .ev-kpi-card--gold .ev-kpi-label { color: #E7C98A; }
    .ev-kpi-value {
        font-size: 27px;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
        color: #F8FAFC;
        line-height: 1.2;
    }
    .ev-kpi-card--gold .ev-kpi-value { color: #E7C98A; }
    .ev-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top: 1px solid rgba(148, 185, 200, 0.18);
        border-radius: 16px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        margin-bottom: 20px;
    }
    .ev-glass-card .card-header {
        background: rgba(8, 16, 26, 0.62);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px 16px 0 0;
        color: #F8FAFC;
        padding: 14px 18px;
    }
    .ev-glass-card .card-body { padding: 18px; }
    .ev-page .form-control,
    .ev-page .form-select {
        background-color: var(--bg-input, rgba(8, 16, 26, 0.82));
        border: 1px solid rgba(255, 255, 255, 0.12);
        border-radius: 11px;
        color: #F8FAFC;
        color-scheme: dark;
    }
    .ev-page .form-control:focus,
    .ev-page .form-select:focus {
        background-color: rgba(8, 16, 26, 0.94);
        border-color: #2DD4BF;
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        color: #F8FAFC;
    }
    .ev-page .form-select option { background: #0A141E; color: #F8FAFC; }
    .ev-page label { color: #94A3B8; font-size: 13px; font-weight: 600; }
    .ev-table { color: #F8FAFC !important; margin-bottom: 0; }
    .ev-table th {
        background: rgba(8, 16, 26, 0.72) !important;
        color: #94A3B8 !important;
        border-color: rgba(255, 255, 255, 0.08) !important;
        font-size: 11.5px;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    .ev-table td {
        border-color: rgba(255, 255, 255, 0.06) !important;
        color: #F8FAFC !important;
        background: transparent !important;
        vertical-align: middle;
    }
    .ev-table tbody tr:hover td { background: rgba(45, 212, 191, 0.05) !important; }
    .ev-gold-badge {
        display: inline-block;
        padding: 3px 10px;
        border-radius: 9999px;
        font-weight: 700;
        font-size: 12px;
        font-variant-numeric: tabular-nums;
        background: rgba(212, 175, 106, 0.18);
        color: #E7C98A;
        border: 1px solid rgba(212, 175, 106, 0.38);
        white-space: nowrap;
    }
    .ev-count-pill {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 9999px;
        font-size: 11px;
        font-weight: 600;
        background: rgba(45, 212, 191, 0.15);
        color: #5EEAD4;
        border: 1px solid rgba(45, 212, 191, 0.30);
        margin-left: 6px;
    }
    .btn-gold-cta {
        background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 100%);
        color: #060B11;
        border: none;
        border-radius: 11px;
        font-weight: 700;
        box-shadow: 0 4px 16px rgba(212, 175, 106, 0.25);
    }
    .btn-gold-cta:hover { filter: brightness(1.07); color: #060B11; }
    .btn-teal {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        color: #042F2E;
        border: none;
        border-radius: 11px;
        font-weight: 600;
    }
    .btn-teal:hover { filter: brightness(1.08); color: #042F2E; }
    .btn-glass {
        background: rgba(255, 255, 255, 0.06);
        color: #F8FAFC;
        border: 1px solid rgba(255, 255, 255, 0.14);
        border-radius: 10px;
    }
    .btn-glass:hover { background: rgba(255, 255, 255, 0.12); color: #F8FAFC; }
</style>

<div class="p-4 ev-page">
    <div class="ev-hero mb-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h1 class="fs-3 mb-1"><i class="uil uil-wrench me-2" style="color:#E7C98A;"></i><?= htmlspecialchars(evTr('engineer_visits_log_title', 'Журнал выездов инженера'), ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="mb-0" style="color:#94A3B8;"><?= htmlspecialchars(evTr('engineer_visits_log_subtitle', 'История всех выездов, ремонтов и исправлений по клиентам'), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div class="d-flex gap-2">
            <a href="tv_clients.php" class="btn btn-glass btn-sm px-3"><i class="uil uil-users-alt me-1"></i><?= htmlspecialchars(t('clients'), ENT_QUOTES, 'UTF-8') ?></a>
            <a href="../index.php" class="btn btn-glass btn-sm px-3"><i class="uil uil-estate me-1"></i><?= htmlspecialchars(t('home'), ENT_QUOTES, 'UTF-8') ?></a>
        </div>
    </div>

    <?php if ($error !== null): ?>
        <div class="alert alert-danger alert-dismissible fade show" style="background:rgba(248,113,113,0.14);border:1px solid rgba(248,113,113,0.34);color:#FCA5A5;border-radius:12px;">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if ($success !== null): ?>
        <div class="alert alert-success alert-dismissible fade show" style="background:rgba(52,211,153,0.14);border:1px solid rgba(52,211,153,0.34);color:#6EE7B7;border-radius:12px;">
            <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- KPI -->
    <div class="ev-kpi-grid">
        <div class="ev-kpi-card">
            <div class="ev-kpi-label"><?= htmlspecialchars(evTr('engineer_visits_count', 'Всего выездов'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="ev-kpi-value" style="color:#2DD4BF;"><?= $kpi['total_visits'] ?></div>
        </div>
        <div class="ev-kpi-card ev-kpi-card--gold">
            <div class="ev-kpi-label"><?= htmlspecialchars(evTr('engineer_visits_earned_title', 'Заработано на исправлениях / выездах'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="ev-kpi-value">€<?= number_format($kpi['total_cost'], 2, '.', ' ') ?></div>
        </div>
        <div class="ev-kpi-card">
            <div class="ev-kpi-label"><?= htmlspecialchars(evTr('engineer_visits_unique_clients', 'Уникальных клиентов'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="ev-kpi-value"><?= $kpi['unique_clients'] ?></div>
        </div>
        <div class="ev-kpi-card">
            <div class="ev-kpi-label"><?= htmlspecialchars(evTr('engineer_visits_avg_cost', 'Средняя стоимость выезда'), ENT_QUOTES, 'UTF-8') ?></div>
            <div class="ev-kpi-value" style="color:#34D399;">€<?= number_format($kpi['avg_cost'], 2, '.', ' ') ?></div>
        </div>
    </div>

    <!-- Быстрая форма записи нового выезда -->
    <div class="ev-glass-card">
        <div class="card-header">
            <h5 class="mb-0" style="color:#E7C98A;"><i class="uil uil-plus-circle me-1"></i><?= htmlspecialchars(evTr('engineer_visit_add', 'Записать выезд инженера'), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body">
            <form method="POST" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                <div class="col-md-4">
                    <label class="form-label"><?= htmlspecialchars(t('client'), ENT_QUOTES, 'UTF-8') ?> *</label>
                    <select name="client_id" class="form-select" required>
                        <option value="">Выберите клиента...</option>
                        <?php foreach ($allClients as $cl): ?>
                            <option value="<?= (int) $cl['id'] ?>" <?= $filterClientId === (int) $cl['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string) ($cl['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                <?= !empty($cl['phone']) ? ' (' . htmlspecialchars((string) $cl['phone'], ENT_QUOTES, 'UTF-8') . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label"><?= htmlspecialchars(evTr('engineer_visit_date', 'Дата и время'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="datetime-local" name="visit_date" class="form-control" value="<?= date('Y-m-d\TH:i') ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label"><?= htmlspecialchars(evTr('engineer_visit_cost', 'Стоимость (€)'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="number" name="cost" step="0.01" min="0" class="form-control" value="0.00" required>
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" name="add_visit" class="btn btn-gold-cta w-100 py-2">
                        <i class="uil uil-check me-1"></i><?= htmlspecialchars(evTr('engineer_visit_add', 'Записать выезд'), ENT_QUOTES, 'UTF-8') ?>
                    </button>
                </div>
                <div class="col-12">
                    <label class="form-label"><?= htmlspecialchars(evTr('engineer_visit_work_done', 'Что делал / что исправлял'), ENT_QUOTES, 'UTF-8') ?> *</label>
                    <textarea name="work_done" class="form-control" rows="2" required placeholder="<?= htmlspecialchars(evTr('engineer_visit_note_placeholder', 'Например: замена кабеля, настройка приставки, перепрошивка роутера'), ENT_QUOTES, 'UTF-8') ?>"></textarea>
                </div>
            </form>
        </div>
    </div>

    <!-- Фильтры -->
    <div class="ev-glass-card">
        <div class="card-body">
            <form method="GET" class="row g-3 align-items-end">
                <div class="col-md-4">
                    <label class="form-label"><?= htmlspecialchars(t('client'), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="client_id" class="form-select">
                        <option value="0">Все клиенты</option>
                        <?php foreach ($allClients as $cl): ?>
                            <option value="<?= (int) $cl['id'] ?>" <?= $filterClientId === (int) $cl['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string) ($cl['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label"><?= htmlspecialchars(ucfirst(t('year')), ENT_QUOTES, 'UTF-8') ?></label>
                    <select name="year" class="form-select">
                        <option value="0">Все годы</option>
                        <?php foreach ($availableYears as $yr): ?>
                            <option value="<?= (int) $yr ?>" <?= $filterYear === (int) $yr ? 'selected' : '' ?>><?= (int) $yr ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Поиск по работам / клиенту</label>
                    <input type="search" name="search" class="form-control" value="<?= htmlspecialchars($filterSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Например: приставка, кабель, имя...">
                </div>
                <div class="col-md-2 d-flex gap-2">
                    <button type="submit" class="btn btn-teal w-100"><?= htmlspecialchars(t('apply_filters'), ENT_QUOTES, 'UTF-8') ?></button>
                    <?php if ($filterClientId > 0 || $filterYear > 0 || $filterSearch !== ''): ?>
                        <a href="engineer_visits.php" class="btn btn-glass">✕</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- Таблица журнала выездов -->
    <div class="ev-glass-card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><?= htmlspecialchars(evTr('engineer_visit_history', 'История выездов'), ENT_QUOTES, 'UTF-8') ?> (<?= count($visits) ?>)</h5>
        </div>
        <div class="card-body">
            <?php if (empty($visits)): ?>
                <p class="text-center mb-0" style="color:#94A3B8;"><?= htmlspecialchars(evTr('engineer_visits_empty', 'Выездов инженера пока не записано.'), ENT_QUOTES, 'UTF-8') ?></p>
            <?php else: ?>
                <div class="table-responsive table-responsive-cards">
                    <table class="table ev-table mobile-card-table">
                        <thead>
                            <tr>
                                <th><?= htmlspecialchars(evTr('engineer_visit_date', 'Дата'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(t('client'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(evTr('engineer_visit_work_done', 'Что делал'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(evTr('engineer_visit_cost', 'Стоимость (€)'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(evTr('engineer_visit_engineer', 'Инженер'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(t('actions'), ENT_QUOTES, 'UTF-8') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($visits as $v): ?>
                                <?php
                                    $cid = (int) ($v['client_id'] ?? 0);
                                    $cVisitsCount = $clientVisitCounts[$cid] ?? 1;
                                    $vDateFmt = !empty($v['visit_date']) ? date('d.m.Y H:i', strtotime((string) $v['visit_date']) ?: time()) : '—';
                                ?>
                                <tr>
                                    <td data-label="<?= htmlspecialchars(evTr('engineer_visit_date', 'Дата'), ENT_QUOTES, 'UTF-8') ?>" style="white-space:nowrap;color:#CBD5E1;"><?= htmlspecialchars($vDateFmt, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td class="td-name">
                                        <a href="tv_clients.php?search=<?= urlencode((string) ($v['client_name'] ?? '')) ?>" style="color:#F8FAFC;font-weight:600;text-decoration:none;">
                                            <?= htmlspecialchars((string) ($v['client_name'] ?? ('ID #' . $cid)), ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                        <span class="ev-count-pill"><?= $cVisitsCount ?>×</span>
                                        <?php if (!empty($v['client_phone'])): ?>
                                            <div style="font-size:12px;color:#64748B;"><?= htmlspecialchars((string) $v['client_phone'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="<?= htmlspecialchars(evTr('engineer_visit_work_done', 'Что делал'), ENT_QUOTES, 'UTF-8') ?>"><?= nl2br(htmlspecialchars((string) ($v['work_done'] ?? ''), ENT_QUOTES, 'UTF-8')) ?></td>
                                    <td data-label="<?= htmlspecialchars(evTr('engineer_visit_cost', 'Стоимость'), ENT_QUOTES, 'UTF-8') ?>">
                                        <span class="ev-gold-badge">€<?= number_format((float) ($v['cost'] ?? 0), 2, '.', ' ') ?></span>
                                    </td>
                                    <td data-label="<?= htmlspecialchars(evTr('engineer_visit_engineer', 'Инженер'), ENT_QUOTES, 'UTF-8') ?>" style="color:#94A3B8;"><?= htmlspecialchars((string) ($v['created_by'] ?? '—'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td data-label="<?= htmlspecialchars(t('actions'), ENT_QUOTES, 'UTF-8') ?>">
                                        <form method="POST" style="display:inline;" onsubmit="return confirm(<?= json_encode(evTr('engineer_visit_delete_confirm', 'Удалить эту запись выезда?'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="visit_id" value="<?= (int) $v['id'] ?>">
                                            <button type="submit" name="delete_visit" class="btn btn-sm btn-glass" style="color:#FCA5A5;border-color:rgba(248,113,113,0.34);" title="<?= htmlspecialchars(t('delete'), ENT_QUOTES, 'UTF-8') ?>">
                                                <i class="uil uil-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php include '../includes/footer.php'; ?>
