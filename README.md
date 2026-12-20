<a id="readme-top"></a>

<div align="center">

# StanDigital PNL — IPTV & Agency CRM Hub

**A modern, self-hosted P&L (Profit & Loss) and CRM dashboard built for IPTV operators and digital agencies.**  
Track subscriptions, monthly revenue, expenses, quarterly taxes, paid engineer visits, provider balances, interactive client geolocation, PDF invoices, bank statements, and hosting renewals — all in a sleek dark glassmorphism interface.

[![PHP](https://img.shields.io/badge/PHP-7.4%2B%20%7C%208.1%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
[![MySQL / MariaDB](https://img.shields.io/badge/MySQL%20%7C%20MariaDB-5.7%2B%20%7C%2010.3%2B-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://www.mysql.com/)
[![Chart.js](https://img.shields.io/badge/Chart.js-4.x-FF6384?style=for-the-badge&logo=chartdotjs&logoColor=white)](https://www.chartjs.org/)
[![Leaflet](https://img.shields.io/badge/Leaflet-OpenStreetMap-199900?style=for-the-badge&logo=leaflet&logoColor=white)](https://leafletjs.com/)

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

<img src="docs/screenshots/dashboard-overview.png" alt="StanDigital PNL Dashboard Overview" width="100%" />

</div>

---

## 📌 Overview

**StanDigital PNL** is a lightweight, zero-framework PHP & MySQL management panel designed for running an **IPTV business** alongside a **web agency**. Instead of juggling spreadsheets for renewals, invoices, provider top-ups, and on-site repairs, everything lives in one unified dark-mode dashboard with real-time financial metrics and geographic visibility.

---

## ✨ Key Features

### 📊 Financial Analytics & P&L Dashboard
- **Real-Time KPI Cards**: Active clients, expiring subscriptions, net profit, subscription revenue, expenses, and separate earnings from paid engineer visits / repairs.
- **Interactive Charts (Chart.js 4)**: Monthly Income vs. Expenses vs. Profit trend lines, Subscriptions vs. Engineer Visits comparison bars, and Revenue Breakdown donut chart with automatic monthly insights.
- **Quarterly Tax Tracking**: Built-in quarterly tax summaries with deadline countdown cards.

### 📺 IPTV Clients, Subscriptions & Interactive Map
- **Subscription Lifecycle**: Track start dates, duration in months, renewal deadlines, device counts, viewing apps, and live expiring-soon alerts in the sidebar.
- **Interactive Client Map (Leaflet + OpenStreetMap)**: Color-coded markers for active, new, expiring soon, and expired subscribers, with one-click address geocoding (`ajax/geocode.php`) and draggable map pins synced to `latitude` / `longitude`.
- **Live Financial Margin Preview**: Instant calculation of client payment, provider cost, net earnings, and profit margin when adding or editing clients.

### 🛠️ Paid Engineer Visits & Repairs
- **Dedicated Service Revenue**: Separate tracking of `engineer_visit_fee` and repair notes (`engineer_visit_note`) so hardware setup, cable replacement, and troubleshooting income is clearly distinguished from recurring subscription revenue.

### 🔌 IPTV Providers & Balance Sync
- **Multi-Provider Management**: Store operator credentials, websites, referral links, and multi-currency balances (`₽`, `€`, `$`).
- **AJAX Balance Check**: Live balance synchronization via `lib/ElbrusBalance.php` and `ajax/provider_balance.php` (loading credentials securely from `config/local.php`), plus manual balance override fallback.

### 🧾 Agency CRM: Clients, Invoices, Bank & Hosting
- **Client Directory & Accounts**: Manage web agency clients, company numbers, contacts, and account balances.
- **PDF Invoicing & Bank Statements**: Generate invoices via FPDF / TCPDF (`lib/InvoiceGenerator.php`, `generate_pdf.php`), upload and attach PDF invoices and bank statements with MIME/file validation, and mark invoices paid via AJAX (`ajax/mark_paid.php`).
- **Hosting Renewal Tracker**: Monitor client websites, hosting start/end dates, pricing, and create hosting invoices on the fly (`ajax/create_hosting_invoice.php`).

### 🚀 Turnkey Web Installer & Hardened Security
- **Guided Setup Wizard (`install.php`)**: Environment checks, automatic database creation, full `database.sql` schema import, admin account creation with `password_hash()`, and automatic lock-out after installation.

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
      <sub>Leaflet + OpenStreetMap view with geocoding coverage and status legend.</sub>
    </td>
  </tr>
  <tr>
    <td align="center" width="50%">
      <img src="docs/screenshots/add-client-geocoding.png" alt="Add Client with Map Picker" width="100%" /><br />
      <b>Add Client &amp; Live Margin Calculator</b><br />
      <sub>Address autocomplete, draggable map pin, and real-time profit summary.</sub>
    </td>
    <td align="center" width="50%">
      <img src="docs/screenshots/engineer-visits.png" alt="Engineer Visits Log" width="100%" /><br />
      <b>Engineer Visits &amp; Repairs Log</b><br />
      <sub>Track paid on-site visits, repair details, and average service revenue.</sub>
    </td>
  </tr>
  <tr>
    <td align="center" colspan="2">
      <img src="docs/screenshots/system-health.png" alt="System Health & Database Statistics" width="75%" /><br />
      <b>System Health &amp; Database Statistics</b><br />
      <sub>ARPU, 30-day churn rate, database table sizes, and one-click SQL backup.</sub>
    </td>
  </tr>
</table>

---

## 🛠️ Tech Stack

| Layer | Technology |
| :--- | :--- |
| **Backend** | PHP `>= 7.4` (recommended `8.1+`), PDO (`pdo_mysql`), cURL, Sessions & CSRF tokens |
| **Database** | MySQL `>= 5.7` or MariaDB `>= 10.3` (`utf8mb4_unicode_ci`) |
| **Frontend UI** | Vanilla JS, Custom Dark Glassmorphism CSS, Inter Typography, Font Awesome 6 |
| **Charts & Maps** | Chart.js 4, Leaflet.js, OpenStreetMap & Nominatim Geocoding |
| **PDF Generation** | FPDF (`fpdf/`) & TCPDF (`composer.json`) |
| **Web Server** | Apache (`mod_rewrite` / `.htaccess`) or Nginx + PHP-FPM |

---

## 📂 Project Structure

```text
pnl/
├── admin.php                 # Main authenticated shell, sidebar navigation & router
├── index.php                 # Login & initial admin registration screen
├── install.php               # Interactive web installer (delete after setup)
├── database.sql              # Complete MySQL / MariaDB schema (8 core tables)
├── generate_pdf.php          # PDF invoice generation endpoint
├── download_invoice.php      # Authenticated PDF invoice download handler
├── pages/
│   ├── dashboard.php         # P&L KPIs, Chart.js analytics & quarterly tax cards
│   ├── tv_clients.php        # IPTV subscribers, subscriptions, map & engineer fees
│   ├── tv_providers.php      # IPTV operators & live/manual balance management
│   ├── clients.php           # Agency client directory & geocoding
│   ├── invoices.php          # Invoice management & PDF uploads
│   ├── bank.php              # Bank statements reconciliation
│   ├── hosting.php           # Client hosting periods & renewal tracking
│   └── edit_client.php       # Client editor with map coordinates
├── ajax/
│   ├── geocode.php           # Address lookup / reverse geocoding proxy
│   ├── provider_balance.php  # Live IPTV provider balance check
│   ├── mark_paid.php         # Quick invoice payment status toggle
│   └── create_hosting_invoice.php
├── lib/
│   ├── ElbrusBalance.php     # Elbrus IPTV provider balance integration
│   └── InvoiceGenerator.php  # PDF invoice builder
├── config/
│   ├── config.example.php    # Safe template (committed to Git)
│   ├── local.php             # Local secrets & DB credentials (gitignored)
│   ├── db.php                # PDO connection loader
│   └── .htaccess             # Blocks direct HTTP access to config/
├── js/                       # Interactive admin scripts & Leaflet address-map.js
├── css/                      # Dark glassmorphism styles (style.css, admin.css)
├── uploads/                  # Private uploaded PDFs (protected & gitignored)
└── docs/screenshots/         # README preview images
```

---

## ⚙️ System Requirements

- **PHP** `>= 7.4` (PHP `8.1+` recommended)
- **MySQL** `>= 5.7` or **MariaDB** `>= 10.3`
- **PHP Extensions**: `pdo`, `pdo_mysql`, `curl`, `mbstring`, `json`
- **Web Server**: Apache (with `.htaccess` enabled) or Nginx + PHP-FPM
- **Writable Permissions**: Web server write access to `config/` and `uploads/`

---

## 🚀 Quick Installation

### Option 1: Web Installer (`install.php`) — Recommended

1. **Clone the repository** onto your server:
   ```bash
   git clone https://github.com/squoll/pnl.git
   cd pnl
   ```

2. **Set write permissions** for `config/` and `uploads/`:
   ```bash
   chmod 755 config uploads
   ```

3. **Open the site in your browser** — if `config/local.php` does not exist yet, you will be automatically redirected to `install.php` (or visit `https://your-domain.com/install.php` directly).

4. **Complete the setup wizard**:
   - Verify all PHP extension & permission checks pass.
   - Enter your MySQL / MariaDB connection details (optionally enable automatic database creation).
   - Create the first administrator account (passwords are securely hashed using PHP's `password_hash()`).
   - *(Optional)* Configure Elbrus IPTV provider credentials (can also be added later).

5. **Run the installer** — it will import `database.sql`, create the admin user, generate `config/local.php`, and lock itself with `install.lock`.

6. **Remove `install.php` from production** after installation completes:
   ```bash
   rm install.php
   ```

> **Re-running the installer**: To start fresh, delete `config/local.php` and `install.lock`, then open `install.php`.

---

### Option 2: Manual Installation (CLI)

1. **Create a UTF-8 database** in MySQL / MariaDB:
   ```sql
   CREATE DATABASE pnl_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

2. **Import the database schema**:
   ```bash
   mysql -u YOUR_USER -p pnl_crm < database.sql
   ```

3. **Create your local config** from the example template:
   ```bash
   cp config/config.example.php config/local.php
   ```
   Edit `config/local.php`, fill in the `'db'` (and optional `'elbrus'`) sections, and set `'installed' => true`.

4. **Install Composer dependencies** *(optional, for TCPDF support)*:
   ```bash
   composer install --no-dev
   ```

5. **Open `index.php`** in your browser to register the first administrator, then **delete `install.php`**.

---

## 🗄️ Database Schema

`database.sql` provisions 8 relational InnoDB tables (`utf8mb4_unicode_ci`):

| Table | Purpose |
| :--- | :--- |
| `users` | Panel administrators with `password_hash()` authentication |
| `clients` | Agency clients with company info, contact details & map coordinates |
| `accounts` | Client account numbers and balances |
| `invoices` | Client invoices, taxes, due/paid dates, statuses & PDF file paths |
| `bank_statements` | Incoming bank statement records linked to invoices |
| `hosting` | Client website hosting periods, URLs & pricing |
| `tv_providers` | IPTV operators, referral links & multi-currency balances |
| `tv_clients` | IPTV subscriptions, devices, viewing apps, engineer visit fees & geolocation |

---

## 🔒 Security

- **Zero Secrets in Git**: All database credentials, API keys, and IPTV provider logins live exclusively in `config/local.php`, which is excluded via `.gitignore`. Only `config/config.example.php` is tracked.
- **Directory Protection**: `config/.htaccess` blocks all direct HTTP requests to configuration files, and `uploads/.htaccess` disables PHP script execution inside the upload folder. Uploaded client PDFs are ignored by Git.
- **Authentication & CSRF**: Admin passwords use `password_hash()` / `password_verify()` with `session_regenerate_id(true)` on login, and state-changing forms are protected by CSRF tokens.
- **Nginx Hardening**: If you deploy on Nginx, include these rules in your server block:
  ```nginx
  location ~ ^/config/ {
      deny all;
  }

  location ~* ^/uploads/.*\.php$ {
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
