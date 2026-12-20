<?php
require_once __DIR__ . '/includes/auth.php';
requireAuth();

$csrf_token = $security->generateCsrfToken();

// Получаем только клиентов без валидных координат (не перезаписываем уже сохранённые!)
$query = "SELECT id, first_name, address FROM tv_clients WHERE (latitude IS NULL OR longitude IS NULL OR (latitude = 0 AND longitude = 0)) AND address IS NOT NULL AND address != ''";
$clients = [];
try {
    $clients = $conn->query($query)->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Geocode all load error: ' . $e->getMessage());
}

$total = count($clients);
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Массовое геокодирование</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.0.0-beta1/dist/css/bootstrap.min.css">
    <style>
        body {
            min-height: 100vh;
            padding: 28px 16px;
            background:
                radial-gradient(ellipse 80% 55% at 15% 10%, rgba(20, 75, 83, 0.36), transparent 60%),
                radial-gradient(ellipse 60% 45% at 88% 12%, rgba(201, 169, 110, 0.16), transparent 55%),
                linear-gradient(160deg, #060B11 0%, #0A141E 100%);
            color: #F8FAFC;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Arial, sans-serif;
        }
        .geo-glass-card {
            background: rgba(16, 29, 43, 0.76);
            backdrop-filter: blur(18px);
            -webkit-backdrop-filter: blur(18px);
            border: 1px solid rgba(255, 255, 255, 0.10);
            border-top: 1px solid rgba(148, 185, 200, 0.20);
            border-radius: 16px;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.42);
        }
        .geo-glass-header {
            background: rgba(8, 16, 26, 0.65);
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 16px 16px 0 0;
            padding: 14px 18px;
        }
        .title-gold {
            background: linear-gradient(135deg, #D4AF6A 0%, #E7C98A 60%, #F5DFB0 100%);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }
        .progress {
            height: 26px;
            margin: 14px 0;
            background: rgba(8, 16, 26, 0.85);
            border: 1px solid rgba(255, 255, 255, 0.10);
            border-radius: 9999px;
            overflow: hidden;
        }
        .progress-bar {
            background: linear-gradient(90deg, #14B8A6 0%, #2DD4BF 100%);
            color: #042F2E;
            font-weight: 700;
        }
        .geo-status-box {
            padding: 12px 16px;
            border-radius: 12px;
            background: rgba(45, 212, 191, 0.12);
            border: 1px solid rgba(45, 212, 191, 0.30);
            color: #5EEAD4;
            margin-bottom: 16px;
        }
        .log {
            max-height: 420px;
            overflow-y: auto;
            padding: 16px;
        }
        .log-entry {
            padding: 10px 14px;
            border-radius: 10px;
            margin-bottom: 8px;
            font-size: 13.5px;
            border: 1px solid transparent;
        }
        .log-entry--success {
            background: rgba(52, 211, 153, 0.14);
            border-color: rgba(52, 211, 153, 0.30);
            color: #6EE7B7;
        }
        .log-entry--danger {
            background: rgba(248, 113, 113, 0.14);
            border-color: rgba(248, 113, 113, 0.30);
            color: #FCA5A5;
        }
        .log-entry--info {
            background: rgba(45, 212, 191, 0.12);
            border-color: rgba(45, 212, 191, 0.28);
            color: #5EEAD4;
        }
        .btn-glass {
            background: rgba(255, 255, 255, 0.06);
            color: #F8FAFC;
            border: 1px solid rgba(255, 255, 255, 0.14);
            border-radius: 11px;
            padding: 9px 16px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .btn-glass:hover {
            background: rgba(45, 212, 191, 0.16);
            border-color: rgba(45, 212, 191, 0.40);
            color: #F8FAFC;
        }
    </style>
</head>
<body>
    <div class="container" style="max-width: 900px;">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h1 class="fs-3 mb-1">Массовое <span class="title-gold">геокодирование</span></h1>
                <p class="mb-0" style="color:#94A3B8;">Клиентов без сохранённых координат: <strong style="color:#F8FAFC;"><?= $total ?></strong></p>
            </div>
            <a href="pages/map.php" class="btn-glass">← Вернуться на карту</a>
        </div>

        <div class="progress">
            <div id="progress-bar" class="progress-bar progress-bar-striped progress-bar-animated" style="width: 0%"></div>
        </div>

        <div id="status" class="geo-status-box">
            Подготовка геокодирования...
        </div>

        <div class="geo-glass-card">
            <div class="geo-glass-header">
                <h5 class="mb-0">Лог геокодирования</h5>
            </div>
            <div class="log" id="log"></div>
        </div>
    </div>

    <script>
        const clients = <?= json_encode($clients, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '[]' ?>;
        const csrfToken = <?= json_encode($csrf_token, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?: '""' ?>;
        let current = 0;
        const total = <?= (int) $total ?>;

        function updateProgress() {
            const percent = total > 0 ? Math.round((current / total) * 100) : 100;
            const pBar = document.getElementById('progress-bar');
            pBar.style.width = percent + '%';
            pBar.textContent = percent + '%';
            document.getElementById('status').textContent = `Обработано: ${current}/${total} (${percent}%)`;
        }

        function addLog(message, type = 'info') {
            const log = document.getElementById('log');
            const entry = document.createElement('div');
            entry.className = 'log-entry log-entry--' + type;
            entry.textContent = message;
            log.appendChild(entry);
            log.scrollTop = log.scrollHeight;
        }

        async function geocodeNext() {
            if (current >= total) {
                addLog('Геокодирование завершено!', 'success');
                const pBar = document.getElementById('progress-bar');
                pBar.classList.remove('progress-bar-animated');
                return;
            }

            const client = clients[current];
            current++;

            try {
                const response = await fetch('api/geocode_single.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': csrfToken,
                    },
                    body: JSON.stringify({
                        client_id: client.id,
                        address: client.address,
                        csrf_token: csrfToken,
                    }),
                });

                const rawText = await response.text();
                let result = null;
                try { result = JSON.parse(rawText); } catch (e) {}

                if (response.ok && result && result.success) {
                    addLog(`✓ ${client.first_name}: ${client.address} → ${result.short_name || result.display_name}`, 'success');
                } else {
                    const errMsg = (result && result.error) ? result.error : `HTTP ${response.status}`;
                    addLog(`✗ ${client.first_name}: ${client.address} — ${errMsg}`, 'danger');
                    if (response.status === 401 || response.status === 403) {
                        document.getElementById('status').textContent = `Остановлено (${errMsg}). Обновите страницу.`;
                        return;
                    }
                }
            } catch (error) {
                addLog(`✗ ${client.first_name}: ${client.address} — Ошибка сети`, 'danger');
            }

            updateProgress();
            setTimeout(geocodeNext, 1100);
        }

        if (total > 0) {
            geocodeNext();
        } else {
            addLog('Все клиенты с адресами уже имеют точные координаты!', 'success');
            updateProgress();
        }
    </script>
</body>
</html>
