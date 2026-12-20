-- ============================================================================
-- Полная чистая схема базы данных IPTV Management Dashboard
-- MySQL 5.7+ / MariaDB 10.3+ (БЕЗ персональных и боевых данных)
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Пользователи (администраторы)
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    last_login TIMESTAMP NULL DEFAULT NULL,
    login_attempts INT NOT NULL DEFAULT 0,
    locked_until TIMESTAMP NULL DEFAULT NULL,
    password_changed_at TIMESTAMP NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. IPTV-провайдеры
CREATE TABLE IF NOT EXISTS tv_providers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    operator VARCHAR(255) NOT NULL,
    website VARCHAR(255) DEFAULT '',
    login VARCHAR(255) DEFAULT '',
    password VARCHAR(255) DEFAULT '',
    referral_link VARCHAR(500) DEFAULT '',
    balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    balance_currency VARCHAR(16) NOT NULL DEFAULT '₽',
    balance_updated_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. IPTV-клиенты (подписки, геолокация, платные выезды инженера)
CREATE TABLE IF NOT EXISTS tv_clients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(255) NOT NULL,
    phone VARCHAR(50) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL DEFAULT '',
    latitude DECIMAL(10,8) DEFAULT NULL,
    longitude DECIMAL(11,8) DEFAULT NULL,
    provider_id INT DEFAULT NULL,
    subscription_date DATE NOT NULL,
    months INT NOT NULL DEFAULT 1,
    login VARCHAR(255) NOT NULL DEFAULT '',
    password VARCHAR(255) NOT NULL DEFAULT '',
    device_count INT NOT NULL DEFAULT 1,
    viewing_program VARCHAR(255) NOT NULL DEFAULT '',
    paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    provider_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    earned DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    engineer_visit_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    engineer_visit_note VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    notes TEXT DEFAULT NULL,
    INDEX idx_tv_clients_provider_id (provider_id),
    INDEX idx_tv_clients_subscription_date (subscription_date),
    CONSTRAINT fk_tv_clients_provider FOREIGN KEY (provider_id) REFERENCES tv_providers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. История платежей (подписки, продления, платные выезды инженера)
CREATE TABLE IF NOT EXISTS tv_payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    year INT NOT NULL,
    paid DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    provider_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    earned DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    payment_type ENUM('subscription', 'renewal', 'engineer_visit') NOT NULL DEFAULT 'subscription',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tv_payments_client_id (client_id),
    INDEX idx_tv_payments_year (year),
    INDEX idx_tv_payments_type (payment_type),
    INDEX idx_tv_payments_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4.1. Журнал выездов инженера (кто, когда, что делал и сколько стоило)
CREATE TABLE IF NOT EXISTS tv_engineer_visits (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    visit_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    work_done TEXT NOT NULL,
    cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    payment_id INT DEFAULT NULL,
    created_by VARCHAR(100) DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_visit_client_date (client_id, visit_date),
    INDEX idx_visit_date (visit_date),
    CONSTRAINT fk_engineer_visit_client FOREIGN KEY (client_id) REFERENCES tv_clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Лента событий панели
CREATE TABLE IF NOT EXISTS tv_events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(32) NOT NULL,
    client_id INT DEFAULT NULL,
    provider_id INT DEFAULT NULL,
    amount DECIMAL(10,2) DEFAULT NULL,
    months INT DEFAULT NULL,
    metadata TEXT DEFAULT NULL,
    user VARCHAR(64) DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tv_events_client_id (client_id),
    INDEX idx_tv_events_type (type),
    INDEX idx_tv_events_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Ключи WebAuthn / Passkey
CREATE TABLE IF NOT EXISTS webauthn_credentials (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    credential_id VARCHAR(255) NOT NULL,
    public_key TEXT NOT NULL,
    user_handle VARCHAR(255) DEFAULT NULL,
    sign_count INT NOT NULL DEFAULT 0,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_webauthn_credential_id (credential_id),
    INDEX idx_webauthn_user_id (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Журнал событий безопасности (соответствует includes/security.php)
CREATE TABLE IF NOT EXISTS security_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    event_type VARCHAR(50) NOT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    username VARCHAR(100) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    severity ENUM('low', 'medium', 'high', 'critical') NOT NULL DEFAULT 'low',
    INDEX idx_security_logs_event_type (event_type),
    INDEX idx_security_logs_created_at (created_at),
    INDEX idx_security_logs_severity (severity)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Попытки входа (rate limiting)
CREATE TABLE IF NOT EXISTS login_attempts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL,
    username VARCHAR(100) DEFAULT NULL,
    attempt_time DATETIME NOT NULL,
    success TINYINT(1) NOT NULL DEFAULT 0,
    user_agent TEXT DEFAULT NULL,
    INDEX idx_login_attempts_ip (ip_address),
    INDEX idx_login_attempts_time (attempt_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Заблокированные IP-адреса
CREATE TABLE IF NOT EXISTS blocked_ips (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ip_address VARCHAR(45) NOT NULL UNIQUE,
    blocked_at DATETIME NOT NULL,
    blocked_until DATETIME NOT NULL,
    reason VARCHAR(255) DEFAULT NULL,
    attempts_count INT NOT NULL DEFAULT 0,
    INDEX idx_blocked_ips_ip (ip_address),
    INDEX idx_blocked_ips_until (blocked_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Общие системные логи
CREATE TABLE IF NOT EXISTS logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    action VARCHAR(255) NOT NULL,
    details TEXT DEFAULT NULL,
    ip_address VARCHAR(45) DEFAULT NULL,
    user_agent TEXT DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_logs_created_at (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
