<a id="readme-top"></a>

<div align="center">

# IPTV Management & P&L Dashboard

**A modern, self-hosted IPTV CRM & Profit-and-Loss (P&L) platform designed for IPTV operators.**  
Track subscriptions, monthly revenue, expenses, net profit, paid engineer visits, provider balances, interactive client geolocation, SMS renewal reminders, WebAuthn Passkeys, security logs, and system health — all inside a dark luxury glassmorphism Bento UI.

[![PHP](https://img.shields.io/badge/PHP-7.4%2B%20%7C%208.1%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
[![MySQL / MariaDB](https://img.shields.io/badge/MySQL%20%7C%20MariaDB-5.7%2B%20%7C%2010.3%2B-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Chart.js](https://img.shields.io/badge/Chart.js-4.4-FF6384?style=for-the-badge&logo=chartdotjs&logoColor=white)](https://www.chartjs.org/)
[![Leaflet](https://img.shields.io/badge/Leaflet-OpenStreetMap-199900?style=for-the-badge&logo=leaflet&logoColor=white)](https://leafletjs.com/)
[![License: MIT](https://img.shields.io/badge/License-MIT-2DD4BF?style=for-the-badge)](LICENSE)

[![Contributors][contributors-shield]][contributors-url]
[![Forks][forks-shield]][forks-url]
[![Stargazers][stars-shield]][stars-url]
[![Issues][issues-shield]][issues-url]

<p align="center">
  <a href="#-key-features">Key Features</a> &bull;
  <a href="#-screenshots">Screenshots</a> &bull;
  <a href="#-tech-stack">Tech Stack</a> &bull;
  <a href="#-project-structure">Structure</a> &bull;
  <a href="#-quick-installation">Installation</a> &bull;
  <a href="#-security">Security</a>
</p>

<br />

<img src="docs/screenshots/dashboard-overview.png" alt="IPTV Management & P&L Dashboard Overview" width="100%" />

</div>

---

## 📌 Overview

**IPTV Management & P&L Dashboard** is a lightweight, zero-framework PHP & MySQL operations hub built for managing an IPTV business end-to-end. It brings together real-time financial analytics, subscriber lifecycle management, interactive geolocation, paid on-site engineer visits, provider balance monitoring, multi-language support (**EN / RU / LV**), PWA mobile readiness, and enterprise-grade authentication (**WebAuthn / Passkeys** + brute-force protection).

---

## ✨ Key Features

### 📊 Financial Analytics & P&L Hub
- **Real-Time KPI Bento Cards**: Total clients, expiring subscriptions badge, net profit, subscription revenue, provider expenses, and separate earnings from paid engineer visits / repairs.
- **Interactive Charts (Chart.js 4.4)**: Monthly Income, Expenses & Profit trend lines, Subscriptions vs. Engineer Visits comparison bars, and Revenue Breakdown donut chart with automated peak-month insights.
- **Period Filtering**: Switch seamlessly across years and track payment history (`tv_payments`) and renewal events (`tv_events`).

### 📺 Subscriber Management & Live Margin Calculator
- **Full IPTV Client Directory**: Manage subscriptions, durations, renewal alerts, device counts, viewing apps, credentials, and quick search/filters.
- **Live Financial Summary**: Instant calculation of **Client Pays**, **Provider Cost**, **Your Earnings**, **Profit Margin (%)**, and **Engineer Visit Fee** while adding or editing a client.
- **SMS Renewal Templates**: Built-in customizable SMS templates (`pages/sms_settings.php`) for fast renewal notifications.

### 🗺️ Interactive Client Map & Accurate Geocoding
- **Leaflet + OpenStreetMap**: Color-coded markers for active (> 30 days), new (last 30 days), expiring soon (≤ 30 days), and expired clients, with marker clustering and coverage stats.
- **Address Autocomplete & Batch Geocoding**: Drag-and-drop map pin sync (`js/address-map.js`), single-address lookup (`api/geocode_single.php`), and one-click batch geocoding (`geocode_all.php` / `api/geocode.php`).

### 🛠️ Paid Engineer Visits & Repairs Log
- **Dedicated Service Ledger (`tv_engineer_visits`)**: Log on-site visits, hardware setup, cable replacements, and troubleshooting with date/time, client association, and service fee (`pages/engineer_visits.php`, `api/engineer_visits.php`).
- **Service Metrics**: Track total paid visits, total repair earnings, clients served, and average visit cost separately from subscription income.

### 🔌 IPTV Providers & Live Balance Sync
- **Multi-Provider Directory**: Store operator websites, referral links, credentials, and multi-currency balances (`₽`, `€`, `$`).
- **Automated Balance Check**: Live AJAX balance sync via `includes/ElbrusBalance.php` and `api/provider_balance.php` (loading credentials securely from `config/local.php`), with manual override support.

### 🩺 System Health, Backups & Localization
- **Business & DB Metrics (`pages/system_health.php`)**: Live **ARPU (30 days)**, **Churn Rate**, per-table row counts and disk usage, plus **one-click SQL database backup download** (`api/download_backup.php`).
- **Multi-Language UI & PWA**: Native English (`lang/en.php`), Russian (`lang/ru.php`), and Latvian (`lang/lv.php`) translations, plus Progressive Web App support (`js/pwa.js`).

### 🔐 WebAuthn Passkeys & Security Hardening
- **Passwordless Login**: Biometric / Passkey registration and login via WebAuthn (`api/webauthn_register.php`, `api/webauthn_login.php`).
- **Security Audit & IP Blocking**: Full security audit trail (`pages/security_logs.php`, `security_logs`), failed login tracking (`login_attempts`), and automated IP blocking (`blocked_ips`).

---

## 📸 Screenshots

<table>
  <tr>
    <td align="center" width="50%">
      <img src="docs/screenshots/analytics-breakdown.png" alt="Revenue Breakdown & Analytics" width="100%" /><br />
      <b>Revenue Breakdown &amp; Monthly Analytics</b><br />
      <sub>Profit vs. expense ratio, monthly bars, and automated performance insights.</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/screenshots/client-map.png" alt="Interactive Client Map" width="100%" /><br />
      <b>Interactive Client Map</b><br />
      <sub>Leaflet + OpenStreetMap view with geocoding coverage and color-coded status legend.</sub>
    </td>
  </tr>
  <tr>
    <td align="center" width="50%">
      <img src="docs/screenshots/add-client-geocoding.png" alt="Add Client with Map Picker" width="100%" /><br />
      <b>Add Client &amp; Live Margin Calculator</b><br />
      <sub>Address autocomplete, draggable map pin, and real-time profit &amp; margin summary.</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/screenshots/engineer-visits.png" alt="Engineer Visits Log" width="100%" /><br />
      <b>Engineer Visits &amp; Repairs Log</b><br />
      <sub>Track paid on-site visits, repair details, clients served, and average visit cost.</sub>
    </td>
  </tr>
  <tr>
    <td align="center" colspan="2">
      <img src="docs/screenshots/system-health.png" alt="System Health & Database Statistics" width="75%" /><br />
      <b>System Health &amp; Database Statistics</b><br />
      <sub>ARPU, 30-day churn rate, 11-table database stats, and one-click SQL backup.</sub>
    </td>
  </tr>
</table>

---

## 🛠️ Tech Stack

| Layer | Technology |
| :--- | :--- |
| **Backend** | PHP `>= 7.4` (recommended `8.1+`), PDO (`pdo_mysql`), cURL, Sessions & CSRF protection |
| **Database** | MySQL `>= 5.7` or MariaDB `>= 10.3` (`utf8mb4_unicode_ci`) |
| **Authentication** | `password_hash()` + WebAuthn / Passkeys (`includes/webauthn_lib/`) |
| **Frontend UI** | Vanilla JS, Dark Luxury Glassmorphism Bento CSS, PWA (`js/pwa.js`) |
| **Charts & Maps** | Chart.js 4.4, Leaflet.js, OpenStreetMap & Nominatim Geocoding |
| **Localization** | Built-in i18n (`lang/en.php`, `lang/ru.php`, `lang/lv.php`) |
| **Web Server** | Apache (`.htaccess`) or Nginx + PHP-FPM |

---

## 📂 Project Structure

```text
pnl/
├── index.php                 # Main P&L Dashboard Hub (KPIs & Chart.js analytics)
├── login.php / logout.php    # Password & WebAuthn Passkey authentication
├── install.php               # Guided web installer (delete after setup)
├── database.sql              # Complete MySQL / MariaDB schema (11 tables)
├── geocode_all.php           # Batch address geocoding utility
├── pages/
│   ├── tv_clients.php        # IPTV client directory, search & subscriptions
│   ├── add_client.php        # Add client form with map picker & margin calculator
│   ├── map.php               # Full-screen interactive Leaflet client map
│   ├── engineer_visits.php   # Paid engineer visits & repairs log
│   ├── tv_providers.php      # IPTV providers & live/manual balance management
│   ├── system_health.php     # ARPU, churn rate, DB table stats & backup
│   ├── security_logs.php     # Audit logs, login attempts & blocked IPs
│   ├── sms_settings.php      # Renewal SMS templates configuration
│   └── account.php           # Admin profile & Passkey management
├── api/
│   ├── provider_balance.php  # Live IPTV provider balance check
│   ├── engineer_visits.php   # Engineer visits CRUD endpoint
│   ├── geocode.php           # Batch & address geocoding API
│   ├── geocode_single.php    # Single client geocoding endpoint
│   ├── get_expiring_count.php# Live expiring subscriptions counter
│   ├── download_backup.php   # Authenticated SQL backup download
│   └── webauthn_*.php        # Passkey registration & login endpoints
├── includes/
│   ├── auth.php              # Session guard & auth helpers
│   ├── security.php          # CSRF, brute-force & IP blocking helpers
│   ├── i18n.php              # Multi-language loader (EN / RU / LV)
│   ├── ElbrusBalance.php     # Elbrus IPTV provider balance client
│   └── webauthn_lib/         # WebAuthn / FIDO2 server library
├── config/
│   ├── config.example.php    # Safe config template (committed to Git)
│   ├── local.php             # Local DB & provider secrets (gitignored)
│   ├── db.php                # PDO connection bootstrap
│   └── .htaccess             # Blocks direct HTTP access to config/
├── lang/                     # Translations: en.php, ru.php, lv.php
├── js/                       # script.js, address-map.js, pwa.js
├── css/                      # Dark glassmorphism Bento theme (style.css)
└── docs/screenshots/         # README preview images
```

---

## ⚙️ System Requirements

- **PHP** `>= 7.4` (PHP `8.1+` recommended)
- **MySQL** `>= 5.7` or **MariaDB** `>= 10.3`
- **PHP Extensions**: `pdo`, `pdo_mysql`, `curl`, `mbstring`, `json`, `openssl`
- **Web Server**: Apache (with `.htaccess` enabled) or Nginx + PHP-FPM
- **HTTPS**: Recommended in production (required for WebAuthn Passkeys & PWA)

---

## 🚀 Quick Installation

### Option 1: Web Installer (`install.php`) — Recommended

1. **Clone the repository** onto your server:
   ```bash
   git clone https://github.com/squoll/pnl.git
   cd pnl
   ```

2. **Ensure write permissions** for `config/`:
   ```bash
   chmod 755 config
   ```

3. **Open the site in your browser** — if `config/local.php` is not present, you will be redirected to `install.php` (or visit `https://your-domain.com/install.php` directly).

4. **Complete the setup wizard**:
   - Verify all PHP extension and permission checks.
   - Enter your MySQL / MariaDB credentials (optionally create the database automatically).
   - Create the first administrator account (stored with `password_hash()`).
   - *(Optional)* Configure Elbrus IPTV provider credentials.

5. **Run the installer** — it imports `database.sql`, creates the admin user, writes `config/local.php`, and creates `install.lock`.

6. **Delete `install.php` from production** after setup finishes:
   ```bash
   rm install.php
   ```

> **Re-running the installer**: Delete `config/local.php` and `install.lock`, then revisit `install.php`.

---

### Option 2: Manual Installation (CLI)

1. **Create a UTF-8 database**:
   ```sql
   CREATE DATABASE pnl_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

2. **Import the full schema**:
   ```bash
   mysql -u YOUR_USER -p pnl_crm < database.sql
   ```

3. **Copy the configuration template** and fill in your credentials:
   ```bash
   cp config/config.example.php config/local.php
   ```
   Edit `config/local.php` with your `'db'` (and optional `'elbrus'`) settings and set `'installed' => true`.

4. **Open `login.php`** to sign in and **remove `install.php`**.

---

## 🗄️ Database Schema

`database.sql` provisions 11 InnoDB tables (`utf8mb4_unicode_ci`):

| Table | Purpose |
| :--- | :--- |
| `users` | Panel administrators (`password_hash()` authentication) |
| `webauthn_credentials` | Registered Passkey / biometric credentials |
| `tv_clients` | IPTV subscribers, subscriptions, devices, pricing & map coordinates |
| `tv_providers` | IPTV operators, referral links & multi-currency balances |
| `tv_payments` | Subscription payment ledger for P&L calculations |
| `tv_events` | Subscription lifecycle & renewal event history |
| `tv_engineer_visits` | Paid engineer visits, repair notes & service fees |
| `security_logs` | Security audit trail of logins and admin actions |
| `login_attempts` | Failed login attempt tracking for brute-force protection |
| `blocked_ips` | Automatically or manually blocked IP addresses |
| `logs` | General system activity logs |

---

## 🔒 Security

- **No Secrets in Git**: All database credentials, API tokens, and provider logins are stored solely in `config/local.php` (gitignored). Only `config/config.example.php` is tracked.
- **Config Protection**: `config/.htaccess` denies direct HTTP access to configuration files.
- **Strong Auth & Brute-Force Defense**: `password_hash()`, WebAuthn Passkeys, CSRF validation, failed-attempt rate limiting, and IP blocking.
- **Nginx Hardening**: If running on Nginx, block direct access to `config/` and hidden files:
  ```nginx
  location ~ ^/config/ {
      deny all;
  }

  location ~ /\. {
      deny all;
  }
  ```

---

## 🤝 Contributing

Contributions, issues, and feature requests are welcome!

1. Fork the repository
2. Create your feature branch (`git checkout -b feature/amazing-feature`)
3. Commit your changes (`git commit -m 'Add amazing feature'`)
4. Push to the branch (`git push origin feature/amazing-feature`)
5. Open a Pull Request

---

## 📄 License

Distributed under the **MIT License**. See [LICENSE](LICENSE) for details.

---

## 📬 Contact

- **Repository**: [https://github.com/squoll/pnl](https://github.com/squoll/pnl)

<p align="right">(<a href="#readme-top">back to top</a>)</p>

<!-- Markdown link & badge references -->
[contributors-shield]: https://img.shields.io/github/contributors/squoll/pnl.svg?style=for-the-badge
[contributors-url]: https://github.com/squoll/pnl/graphs/contributors
[forks-shield]: https://img.shields.io/github/forks/squoll/pnl.svg?style=for-the-badge
[forks-url]: https://github.com/squoll/pnl/network/members
[stars-shield]: https://img.shields.io/github/stars/squoll/pnl.svg?style=for-the-badge
[stars-url]: https://github.com/squoll/pnl/stargazers
[issues-shield]: https://img.shields.io/github/issues/squoll/pnl.svg?style=for-the-badge
[issues-url]: https://github.com/squoll/pnl/issues
