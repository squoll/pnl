<?php
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once BASE_PATH . '/config/db.php';

$is_direct_access = !isset($page);

// Проверка авторизации
if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    header('Location: ' . ($is_direct_access ? '../index.php' : 'index.php'));
    exit();
}

if (!function_exists('pnl_hosting_plural')) {
    function pnl_hosting_plural(int $number, string $one, string $few, string $many): string
    {
        $n = abs($number) % 100;
        $n1 = $n % 10;
        if ($n > 10 && $n < 20) {
            return $many;
        }
        if ($n1 > 1 && $n1 < 5) {
            return $few;
        }
        if ($n1 === 1) {
            return $one;
        }
        return $many;
    }
}

if (!function_exists('pnl_format_hosting_remaining')) {
    function pnl_format_hosting_remaining(?string $hostingEnd): string
    {
        if (empty($hostingEnd)) {
            return '—';
        }
        try {
            $endDate = new DateTime($hostingEnd);
            $endDate->setTime(0, 0, 0);
            $today = new DateTime('today');
        } catch (Exception $e) {
            return htmlspecialchars((string) $hostingEnd, ENT_QUOTES, 'UTF-8');
        }

        $interval = $today->diff($endDate);

        if ($interval->days === 0) {
            return '<span style="color: #d97706; font-weight: 600;">Истекает сегодня</span>';
        }

        $parts = [];
        if ($interval->y > 0) {
            $parts[] = $interval->y . ' ' . pnl_hosting_plural($interval->y, 'год', 'года', 'лет');
        }
        if ($interval->m > 0) {
            $parts[] = $interval->m . ' ' . pnl_hosting_plural($interval->m, 'месяц', 'месяца', 'месяцев');
        }
        if ($interval->d > 0 || empty($parts)) {
            $parts[] = $interval->d . ' ' . pnl_hosting_plural($interval->d, 'день', 'дня', 'дней');
        }
        $durationText = implode(' ', $parts);

        if ($interval->invert === 1) {
            return '<span style="color: #dc3545; font-weight: 600;">Истёк (' . htmlspecialchars($durationText, ENT_QUOTES, 'UTF-8') . ' назад)</span>';
        }

        if ($interval->days <= 30) {
            return '<span style="color: #d97706; font-weight: 600;">' . htmlspecialchars($durationText, ENT_QUOTES, 'UTF-8') . '</span>';
        }

        return htmlspecialchars($durationText, ENT_QUOTES, 'UTF-8');
    }
}

// Обработка формы добавления хостинга
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_hosting'])) {
    $client_id = filter_var($_POST['client_id'] ?? null, FILTER_VALIDATE_INT);
    $website_url = trim((string) ($_POST['website_url'] ?? ''));
    $hosting_start = trim((string) ($_POST['hosting_start'] ?? ''));
    $hosting_end = trim((string) ($_POST['hosting_end'] ?? ''));
    $price = 14.52; // Фиксированная цена

    if ($client_id === false || $client_id <= 0 || $website_url === '' || $hosting_start === '' || $hosting_end === '') {
        $error_message = 'Все поля обязательны для заполнения.';
    } else {
        try {
            $stmt = $conn->prepare("INSERT INTO hosting (client_id, website_url, hosting_start, hosting_end, price) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$client_id, $website_url, $hosting_start, $hosting_end, $price]);
            $success_message = 'Хостинг успешно добавлен!';
        } catch (PDOException $e) {
            error_log('Ошибка при добавлении хостинга: ' . $e->getMessage());
            $error_message = 'Ошибка при добавлении хостинга.';
        }
    }
}

// Получаем список клиентов
$clients = [];
try {
    $stmt = $conn->query("SELECT * FROM clients");
    $clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Ошибка при получении клиентов в hosting.php: ' . $e->getMessage());
    $error_message = 'Ошибка при получении клиентов.';
}

// Получаем хостинги с информацией о клиентах
$hostings = [];
try {
    $stmt = $conn->query("
        SELECT h.*, c.first_name, c.last_name
        FROM hosting h
        JOIN clients c ON h.client_id = c.id
    ");
    $hostings = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Ошибка при получении хостингов: ' . $e->getMessage());
    $error_message = 'Ошибка при получении хостингов.';
}

if ($is_direct_access):
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>Хостинг</title>
    <link rel="stylesheet" href="../css/admin.css">
    <link rel="stylesheet" href="../css/style.css">
</head>
<body>
<?php endif; ?>
    <style>
        .hosting-page h1, .hosting-page h2 {
            color: #333;
        }
        .hosting-page .success-message, .hosting-page .error-message {
            padding: 10px;
            margin: 10px 0;
            border-radius: 5px;
        }
        .hosting-page .success-message {
            background-color: #d4edda;
            color: #155724;
        }
        .hosting-page .error-message {
            background-color: #f8d7da;
            color: #721c24;
        }
        .hosting-page .form-group {
            margin-bottom: 15px;
        }
        .hosting-page .form-group label {
            display: block;
            margin-bottom: 5px;
            color: #333;
        }
        .hosting-page .form-group input, .hosting-page .form-group select {
            width: 100%;
            padding: 10px;
            margin-top: 5px;
            border: 1px solid #ccc;
            border-radius: 4px;
            box-shadow: 0 2px 5px rgba(0, 0, 0, 0.1);
        }
        .hosting-page .form-group button {
            background-color: #007bff;
            color: white;
            border: none;
            padding: 10px;
            border-radius: 4px;
            cursor: pointer;
            transition: background-color 0.3s;
            width: 100%;
        }
        .hosting-page .form-group button:hover {
            background-color: #0056b3;
        }
        .hosting-page table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 20px;
        }
        .hosting-page th, .hosting-page td {
            border: 1px solid #ddd;
            padding: 10px;
            text-align: left;
        }
        .hosting-page th {
            background-color: #007bff;
            color: white;
        }
        .hosting-page tr:hover {
            background-color: #f1f1f1;
        }
    </style>

    <div class="hosting-page">
    <h1>Хостинг</h1>

    <?php if (isset($success_message)): ?>
        <div class="success-message"><?php echo htmlspecialchars($success_message, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <?php if (isset($error_message)): ?>
        <div class="error-message"><?php echo htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8'); ?></div>
    <?php endif; ?>

    <h2>Добавить новый хостинг</h2>
    <form method="post" action="">
        <div class="form-group">
            <label for="client_id">Выберите клиента:</label>
            <select name="client_id" id="client_id" required>
                <option value="">Выберите клиента</option>
                <?php foreach ($clients as $client): ?>
                    <option value="<?php echo (int) $client['id']; ?>"><?php echo htmlspecialchars(($client['first_name'] ?? '') . ' ' . ($client['last_name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="website_url">URL сайта:</label>
            <input type="text" name="website_url" id="website_url" placeholder="URL сайта" required>
        </div>
        <div class="form-group">
            <label for="hosting_start">Дата начала:</label>
            <input type="date" name="hosting_start" id="hosting_start" required>
        </div>
        <div class="form-group">
            <label for="hosting_end">Дата окончания:</label>
            <input type="date" name="hosting_end" id="hosting_end" required>
        </div>
        <div class="form-group">
            <button type="submit" name="add_hosting">Добавить хостинг</button>
        </div>
    </form>

    <h2>Список хостингов</h2>
    <table>
        <thead>
            <tr>
                <th>Клиент</th>
                <th>URL сайта</th>
                <th>Дата начала</th>
                <th>Дата окончания</th>
                <th>Осталось</th>
                <th>Действия</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($hostings)): ?>
                <?php foreach ($hostings as $hosting): ?>
                    <tr>
                        <td><?php echo htmlspecialchars(trim(($hosting['first_name'] ?? '') . ' ' . ($hosting['last_name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($hosting['website_url'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($hosting['hosting_start'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars((string) ($hosting['hosting_end'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo pnl_format_hosting_remaining($hosting['hosting_end'] ?? null); ?></td>
                        <td>
                            <a href="<?php echo ($is_direct_access ? '../' : ''); ?>download_invoice.php?id=<?php echo (int) $hosting['id']; ?>">Скачать счет</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="6">Нет хостингов для отображения.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
<?php if ($is_direct_access): ?>
</body>
</html>
<?php endif; ?>
