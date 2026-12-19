-- ============================================================================
-- Полная схема базы данных CRM / PNL админ-панели (MySQL 5.7+ / MariaDB 10.3+)
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. Пользователи (администраторы панели)
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(255) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Клиенты (веб-агентство / общие клиенты)
CREATE TABLE IF NOT EXISTS clients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(255) NOT NULL,
    last_name VARCHAR(255) NOT NULL DEFAULT '',
    company VARCHAR(255) DEFAULT NULL,
    hosting VARCHAR(255) DEFAULT NULL,
    company_number VARCHAR(50) DEFAULT NULL,
    phone VARCHAR(50) DEFAULT NULL,
    email VARCHAR(255) DEFAULT NULL,
    address VARCHAR(255) DEFAULT NULL,
    latitude DECIMAL(10,7) DEFAULT NULL,
    longitude DECIMAL(10,7) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Счета/балансы клиентов
CREATE TABLE IF NOT EXISTS accounts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT DEFAULT NULL,
    account_number VARCHAR(50) NOT NULL,
    balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_accounts_client_id (client_id),
    CONSTRAINT fk_accounts_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Инвойсы (счета на оплату)
CREATE TABLE IF NOT EXISTS invoices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    invoice_number VARCHAR(50) DEFAULT NULL,
    invoice_date DATE DEFAULT NULL,
    issue_date DATE DEFAULT NULL,
    due_date DATE DEFAULT NULL,
    paid_date DATE DEFAULT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    tax DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    total DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    description VARCHAR(500) DEFAULT NULL,
    file_path VARCHAR(255) DEFAULT NULL,
    status ENUM('pending', 'paid') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_invoices_client_id (client_id),
    INDEX idx_invoices_invoice_date (invoice_date),
    CONSTRAINT fk_invoices_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Банковские выписки
CREATE TABLE IF NOT EXISTS bank_statements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT NOT NULL,
    amount_received DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    file_path VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_bank_statements_invoice_id (invoice_id),
    CONSTRAINT fk_bank_statements_invoice FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Хостинг клиентов
CREATE TABLE IF NOT EXISTS hosting (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    website_url VARCHAR(255) NOT NULL,
    hosting_start DATE NOT NULL,
    hosting_end DATE NOT NULL,
    price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hosting_client_id (client_id),
    CONSTRAINT fk_hosting_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. IPTV-провайдеры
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
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. IPTV-клиенты (подписки, платные выезды инженера, геолокация)
CREATE TABLE IF NOT EXISTS tv_clients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    first_name VARCHAR(255) NOT NULL,
    phone VARCHAR(50) NOT NULL DEFAULT '',
    address VARCHAR(255) NOT NULL DEFAULT '',
    provider_id INT DEFAULT NULL,
    subscription_date DATE NOT NULL,
    months INT NOT NULL DEFAULT 1,
    subscription_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    engineer_visit_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    engineer_visit_note VARCHAR(255) DEFAULT NULL,
    login VARCHAR(255) NOT NULL DEFAULT '',
    password VARCHAR(255) NOT NULL DEFAULT '',
    device_count INT NOT NULL DEFAULT 1,
    viewing_program VARCHAR(255) DEFAULT '',
    latitude DECIMAL(10,7) DEFAULT NULL,
    longitude DECIMAL(10,7) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_tv_clients_provider_id (provider_id),
    INDEX idx_tv_clients_subscription_date (subscription_date),
    CONSTRAINT fk_tv_clients_provider FOREIGN KEY (provider_id) REFERENCES tv_providers(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
