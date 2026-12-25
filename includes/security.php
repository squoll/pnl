<?php
/**
 * Security functions for IPTV Dashboard
 * Защита от bruteforce, rate limiting, IP blocking, CSRF и session hijack
 */

class Security
{
    private $conn;
    private $max_attempts = 5;       // Максимум попыток входа
    private $lockout_time = 900;     // 15 минут блокировки
    private $attempt_window = 300;   // 5 минут окно для подсчета попыток
    private $remember_cookie_name = 'iptv_remember';
    private $remember_lifetime = 2592000; // 30 дней

    public function __construct($db_connection)
    {
        $this->conn = $db_connection;
        $this->createSecurityTables();
    }

    /**
     * Создание таблиц безопасности (совместимо с database.sql)
     */
    private function createSecurityTables()
    {
        if (!$this->conn) {
            return;
        }
        try {
            // Таблица для отслеживания попыток входа
            $this->conn->exec("
                CREATE TABLE IF NOT EXISTS login_attempts (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    ip_address VARCHAR(45) NOT NULL,
                    username VARCHAR(100),
                    attempt_time DATETIME NOT NULL,
                    success TINYINT(1) DEFAULT 0,
                    user_agent TEXT,
                    INDEX idx_ip (ip_address),
                    INDEX idx_time (attempt_time)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // Таблица заблокированных IP
            $this->conn->exec("
                CREATE TABLE IF NOT EXISTS blocked_ips (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    ip_address VARCHAR(45) NOT NULL UNIQUE,
                    blocked_at DATETIME NOT NULL,
                    blocked_until DATETIME NOT NULL,
                    reason VARCHAR(255),
                    attempts_count INT DEFAULT 0,
                    INDEX idx_ip (ip_address),
                    INDEX idx_until (blocked_until)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");

            // Проверяем, существует ли старая несовместимая структура security_logs
            $result = $this->conn->query("SHOW TABLES LIKE 'security_logs'");
            if ($result && $result->rowCount() > 0) {
                $columns = $this->conn->query("SHOW COLUMNS FROM security_logs")->fetchAll(PDO::FETCH_ASSOC);
                $has_event_type = false;

                foreach ($columns as $column) {
                    if (($column['Field'] ?? '') === 'event_type') {
                        $has_event_type = true;
                        break;
                    }
                }

                if (!$has_event_type) {
                    $this->conn->exec("RENAME TABLE security_logs TO security_logs_old");
                    $this->conn->exec("
                        CREATE TABLE security_logs (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            event_type VARCHAR(50) NOT NULL,
                            ip_address VARCHAR(45),
                            username VARCHAR(100),
                            description TEXT,
                            created_at DATETIME NOT NULL,
                            severity ENUM('low', 'medium', 'high', 'critical') DEFAULT 'low',
                            INDEX idx_event_type (event_type),
                            INDEX idx_created_at (created_at),
                            INDEX idx_severity (severity)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                    ");
                    $this->conn->exec("DROP TABLE IF EXISTS security_logs_old");
                }
            } else {
                $this->conn->exec("
                    CREATE TABLE IF NOT EXISTS security_logs (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        event_type VARCHAR(50) NOT NULL,
                        ip_address VARCHAR(45),
                        username VARCHAR(100),
                        description TEXT,
                        created_at DATETIME NOT NULL,
                        severity ENUM('low', 'medium', 'high', 'critical') DEFAULT 'low',
                        INDEX idx_event_type (event_type),
                        INDEX idx_created_at (created_at),
                        INDEX idx_severity (severity)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                ");
            }

            // Таблица токенов "Запомнить меня"
            $this->conn->exec("
                CREATE TABLE IF NOT EXISTS user_remember_tokens (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    selector VARCHAR(32) NOT NULL UNIQUE,
                    token_hash VARCHAR(64) NOT NULL,
                    expires_at DATETIME NOT NULL,
                    created_at DATETIME NOT NULL,
                    INDEX idx_user_id (user_id),
                    INDEX idx_expires_at (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } catch (PDOException $e) {
            error_log('Security tables creation error: ' . $e->getMessage());
        }
    }

    /**
     * Проверка IP на блокировку
     */
    public function isIpBlocked($ip)
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT * FROM blocked_ips
                WHERE ip_address = ? AND blocked_until > NOW()
                LIMIT 1
            ");
            $stmt->execute([(string) $ip]);
            $blocked = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($blocked) {
                $this->logSecurityEvent(
                    'ip_blocked_attempt',
                    $ip,
                    null,
                    'Попытка доступа с заблокированного IP. Блокировка до: ' . ($blocked['blocked_until'] ?? ''),
                    'medium'
                );
                return true;
            }

            // Очистка истекших блокировок
            $this->conn->exec("DELETE FROM blocked_ips WHERE blocked_until < NOW()");

            return false;
        } catch (PDOException $e) {
            error_log('IP block check error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Проверка количества попыток входа
     */
    public function checkLoginAttempts($ip, $username = null)
    {
        try {
            $windowSeconds = (int) $this->attempt_window;
            $stmt = $this->conn->prepare("
                SELECT COUNT(*) as attempts
                FROM login_attempts
                WHERE ip_address = ?
                AND success = 0
                AND attempt_time > DATE_SUB(NOW(), INTERVAL {$windowSeconds} SECOND)
            ");
            $stmt->execute([(string) $ip]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            $attempts = (int) ($result['attempts'] ?? 0);

            if ($attempts >= $this->max_attempts) {
                $this->blockIp($ip, "Превышен лимит попыток входа: {$attempts}");
                return false;
            }

            return true;
        } catch (PDOException $e) {
            error_log('Login attempts check error: ' . $e->getMessage());
            return true;
        }
    }

    /**
     * Регистрация попытки входа
     */
    public function logLoginAttempt($ip, $username, $success)
    {
        try {
            $user_agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown');

            $stmt = $this->conn->prepare("
                INSERT INTO login_attempts (ip_address, username, attempt_time, success, user_agent)
                VALUES (?, ?, NOW(), ?, ?)
            ");
            $stmt->execute([(string) $ip, $username, $success ? 1 : 0, $user_agent]);

            // Очистка старых записей (старше 24 часов)
            $this->conn->exec("
                DELETE FROM login_attempts
                WHERE attempt_time < DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ");

            if (!$success) {
                $this->logSecurityEvent('login_failed', $ip, $username, 'Неудачная попытка входа', 'low');
            }
        } catch (PDOException $e) {
            error_log('Login attempt logging error: ' . $e->getMessage());
        }
    }

    /**
     * Блокировка IP адреса
     */
    private function blockIp($ip, $reason)
    {
        try {
            $lockoutSeconds = (int) $this->lockout_time;
            $stmt = $this->conn->prepare("
                INSERT INTO blocked_ips (ip_address, blocked_at, blocked_until, reason, attempts_count)
                VALUES (?, NOW(), DATE_ADD(NOW(), INTERVAL {$lockoutSeconds} SECOND), ?, 1)
                ON DUPLICATE KEY UPDATE
                    blocked_at = NOW(),
                    blocked_until = DATE_ADD(NOW(), INTERVAL {$lockoutSeconds} SECOND),
                    attempts_count = attempts_count + 1,
                    reason = ?
            ");
            $stmt->execute([(string) $ip, (string) $reason, (string) $reason]);

            $this->logSecurityEvent('ip_blocked', $ip, null, "IP заблокирован: $reason", 'high');
        } catch (PDOException $e) {
            error_log('IP blocking error: ' . $e->getMessage());
        }
    }

    /**
     * Логирование событий безопасности
     */
    public function logSecurityEvent($event_type, $ip, $username, $description, $severity = 'low')
    {
        $allowedSeverities = ['low', 'medium', 'high', 'critical'];
        if (!in_array($severity, $allowedSeverities, true)) {
            $severity = 'low';
        }

        try {
            $stmt = $this->conn->prepare("
                INSERT INTO security_logs (event_type, ip_address, username, description, created_at, severity)
                VALUES (?, ?, ?, ?, NOW(), ?)
            ");
            $stmt->execute([(string) $event_type, (string) $ip, $username, (string) $description, $severity]);

            // Очистка старых логов (старше 30 дней)
            $this->conn->exec("
                DELETE FROM security_logs
                WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 DAY)
            ");
        } catch (PDOException $e) {
            error_log('Security event logging error: ' . $e->getMessage());
        }
    }

    /**
     * Получение IP клиента
     */
    public function getClientIp()
    {
        $remote_addr = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');

        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP']) && filter_var($_SERVER['HTTP_CF_CONNECTING_IP'], FILTER_VALIDATE_IP)) {
            return (string) $_SERVER['HTTP_CF_CONNECTING_IP'];
        }

        return $remote_addr;
    }

    /**
     * Проверка на подозрительную активность
     */
    public function detectSuspiciousActivity()
    {
        $suspicious = false;
        $ip = $this->getClientIp();

        $request_uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $sql_patterns = [
            '/union.*select/i',
            '/select.*from/i',
            '/<script/i',
            '/javascript:/i',
            '/onclick=/i',
            '/onerror=/i',
        ];

        foreach ($sql_patterns as $pattern) {
            if (preg_match($pattern, $request_uri)) {
                $this->logSecurityEvent(
                    'suspicious_request',
                    $ip,
                    null,
                    "Подозрительный запрос обнаружен: $request_uri",
                    'critical'
                );
                $suspicious = true;
                break;
            }
        }

        $user_agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $bot_patterns = ['/bot/i', '/crawler/i', '/spider/i', '/scraper/i'];

        foreach ($bot_patterns as $pattern) {
            if (preg_match($pattern, $user_agent)) {
                $this->logSecurityEvent('bot_detected', $ip, null, "Обнаружен бот: $user_agent", 'low');
                break;
            }
        }

        return $suspicious;
    }

    /**
     * Генерация CSRF токена
     */
    public function generateCsrfToken()
    {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Проверка CSRF токена (fail-closed, безопасна в PHP 8)
     */
    public function verifyCsrfToken($token)
    {
        if (!is_string($token) || $token === '' || empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Защита сессии от перехвата
     */
    public function secureSession()
    {
        if (!isset($_SESSION['session_created'])) {
            $_SESSION['session_created'] = time();
        } elseif (time() - (int) $_SESSION['session_created'] > 1800) {
            session_regenerate_id(true);
            $_SESSION['session_created'] = time();
        }

        $current_ip = $this->getClientIp();
        $current_ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

        if (isset($_SESSION['session_ip']) && $_SESSION['session_ip'] !== $current_ip) {
            $this->logSecurityEvent(
                'session_hijack_attempt',
                $current_ip,
                $_SESSION['username'] ?? null,
                'Попытка перехвата сессии - смена IP',
                'critical'
            );
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            return false;
        }

        if (isset($_SESSION['session_ua']) && $_SESSION['session_ua'] !== $current_ua) {
            $this->logSecurityEvent(
                'session_hijack_attempt',
                $current_ip,
                $_SESSION['username'] ?? null,
                'Попытка перехвата сессии - смена User-Agent',
                'critical'
            );
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            return false;
        }

        $_SESSION['session_ip'] = $current_ip;
        $_SESSION['session_ua'] = $current_ua;

        return true;
    }

    /**
     * Определение HTTPS (включая работу за прокси / Cloudflare)
     */
    private function isHttpsRequest(): bool
    {
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    }

    /**
     * Установка или удаление cookie "Запомнить меня"
     */
    private function setRememberCookie(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie($this->remember_cookie_name, $value, [
            'expires'  => $expires,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $this->isHttpsRequest(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Создание постоянного токена "Запомнить меня" (selector + SHA-256 validator)
     */
    public function createRememberToken(int $userId): bool
    {
        if ($userId <= 0 || !$this->conn) {
            return false;
        }

        try {
            // Удаляем старый токен этого браузера, если был
            $this->clearRememberToken();

            // Очистка просроченных токенов
            $this->conn->exec("DELETE FROM user_remember_tokens WHERE expires_at < NOW()");

            $selector = bin2hex(random_bytes(16));
            $validator = bin2hex(random_bytes(32));
            $tokenHash = hash('sha256', $validator);
            $expiresTs = time() + $this->remember_lifetime;
            $expiresAt = date('Y-m-d H:i:s', $expiresTs);

            $stmt = $this->conn->prepare("
                INSERT INTO user_remember_tokens (user_id, selector, token_hash, expires_at, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$userId, $selector, $tokenHash, $expiresAt]);

            $cookieVal = $selector . ':' . $validator;
            $this->setRememberCookie($cookieVal, $expiresTs);
            $_COOKIE[$this->remember_cookie_name] = $cookieVal;

            return true;
        } catch (Throwable $e) {
            error_log('createRememberToken error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Удаление токена "Запомнить меня" для текущего браузера
     */
    public function clearRememberToken(): void
    {
        $raw = (string) ($_COOKIE[$this->remember_cookie_name] ?? '');
        if ($raw !== '' && strpos($raw, ':') !== false && $this->conn) {
            [$selector] = explode(':', $raw, 2);
            if (preg_match('/^[a-f0-9]{32}$/', $selector)) {
                try {
                    $stmt = $this->conn->prepare("DELETE FROM user_remember_tokens WHERE selector = ?");
                    $stmt->execute([$selector]);
                } catch (PDOException $e) {
                    error_log('clearRememberToken error: ' . $e->getMessage());
                }
            }
        }

        $this->setRememberCookie('', time() - 42000);
        unset($_COOKIE[$this->remember_cookie_name]);
    }

    /**
     * Восстановление сессии по cookie "Запомнить меня"
     */
    public function loginFromRememberCookie(): bool
    {
        $raw = (string) ($_COOKIE[$this->remember_cookie_name] ?? '');
        if ($raw === '' || strpos($raw, ':') === false || !$this->conn) {
            return false;
        }

        [$selector, $validator] = explode(':', $raw, 2);
        if (!preg_match('/^[a-f0-9]{32}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
            $this->clearRememberToken();
            return false;
        }

        $clientIp = $this->getClientIp();
        if ($this->isIpBlocked($clientIp)) {
            return false;
        }

        try {
            $stmt = $this->conn->prepare("
                SELECT t.id AS token_id, t.user_id, t.token_hash, u.username
                FROM user_remember_tokens t
                INNER JOIN users u ON u.id = t.user_id
                WHERE t.selector = ? AND t.expires_at > NOW()
                LIMIT 1
            ");
            $stmt->execute([$selector]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$row || !hash_equals((string) $row['token_hash'], hash('sha256', $validator))) {
                $this->clearRememberToken();
                return false;
            }

            if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
                session_set_cookie_params([
                    'lifetime' => 0,
                    'path'     => '/',
                    'domain'   => '',
                    'secure'   => $this->isHttpsRequest(),
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
                session_start();
            }

            if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                session_regenerate_id(true);
            }

            $_SESSION['admin_logged_in'] = true;
            $_SESSION['user_id'] = (int) $row['user_id'];
            $_SESSION['username'] = (string) $row['username'];
            $_SESSION['login_time'] = time();
            $_SESSION['last_activity'] = time();
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            $_SESSION['session_id'] = session_id();
            $_SESSION['session_ip'] = $clientIp;
            $_SESSION['session_ua'] = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            $_SESSION['session_created'] = time();
            $_SESSION['remember_me'] = true;

            // Продлеваем скользящий срок действия токена еще на 30 дней
            $newExpiresTs = time() + $this->remember_lifetime;
            $newExpiresAt = date('Y-m-d H:i:s', $newExpiresTs);
            $upd = $this->conn->prepare("UPDATE user_remember_tokens SET expires_at = ? WHERE id = ?");
            $upd->execute([$newExpiresAt, (int) $row['token_id']]);
            $this->setRememberCookie($raw, $newExpiresTs);

            return true;
        } catch (Throwable $e) {
            error_log('loginFromRememberCookie error: ' . $e->getMessage());
            return false;
        }
    }
}
