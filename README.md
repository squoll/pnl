<a id="readme-top"></a>

[![Contributors][contributors-shield]][contributors-url]
[![Forks][forks-shield]][forks-url]
[![Stargazers][stars-shield]][stars-url]
[![Issues][issues-shield]][issues-url]

# Simple CRM / PNL Панель управления

Панель управления для IPTV-бизнеса и веб-агентства: учет клиентов, счетов, банковских выписок, хостинга, IPTV-подписок, платных выездов инженера, IPTV-провайдеров и финансовой аналитики.

## Возможности

- **Аналитика и дашборд**: современные интерактивные графики (Chart.js 4), KPI по доходам, налогам по кварталам, доходам от подписок и отдельному заработку на платных выездах инженера / исправлениях.
- **IPTV-клиенты и карта**: управление подписками, учет стоимости подписки и платных выездов инженера (`engineer_visit_fee`), автодополнение адресов и интерактивная карта с синхронизацией пина и координат (`latitude`, `longitude`).
- **IPTV-провайдеры**: хранение данных операторов, проверка баланса через AJAX (с безопасной загрузкой учетных данных из `config/local.php`), ручное обновление баланса.
- **Клиенты, счета, банк и хостинг**: база клиентов, загрузка PDF-счетов и банковских выписок с проверкой типа файла, контроль сроков хостинга.
- **Безопасная установка с нуля**: встроенный веб-установщик `install.php` и полная схема `database.sql`.

---

## Системные требования

- **PHP** `>= 7.4` (рекомендуется PHP `8.1+`)
- **MySQL** `>= 5.7` или **MariaDB** `>= 10.3`
- Расширения PHP: `pdo`, `pdo_mysql`, `curl`, `mbstring`, `json`
- Веб-сервер: Apache (с `mod_rewrite` / `.htaccess`) или Nginx + PHP-FPM
- Права на запись для веб-сервера в директории `config/` и `uploads/`

---

## Быстрая установка через веб-установщик (`install.php`)

1. Клонируйте репозиторий на сервер:
   ```bash
   git clone https://github.com/squoll/pnl.git
   cd pnl
   ```
2. Убедитесь, что веб-сервер имеет права на запись в `config/` и `uploads/`:
   ```bash
   chmod 755 config uploads
   ```
3. Откройте сайт в браузере — при отсутствии `config/local.php` вы автоматически будете перенаправлены на `install.php` (или откройте `https://ваш-домен/install.php` напрямую).
4. Проверьте статус требований PHP и заполните форму:
   - параметры подключения к MySQL / MariaDB (можно включить автоматическое создание БД);
   - логин и пароль первого администратора (пароль сохраняется через `password_hash()`);
   - при необходимости — настройки IPTV-провайдера Elbrus (можно заполнить позже).
5. Нажмите **«Установить панель и создать базу данных»**. Установщик:
   - импортирует все таблицы из `database.sql`;
   - создаст администратора;
   - сгенерирует локальный файл `config/local.php` и заблокирует повторный запуск установщика.
6. **После успешной установки удалите файл `install.php`** с боевого сервера.

> **Повторная установка**: если потребуется запустить мастер заново, удалите файлы `config/local.php` и `install.lock` и откройте `install.php`.

---

## Ручная установка (без веб-установщика)

1. Создайте базу данных в MySQL / MariaDB с кодировкой `utf8mb4_unicode_ci`:
   ```sql
   CREATE DATABASE pnl_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
2. Импортируйте полную схему базы данных:
   ```bash
   mysql -u YOUR_USER -p pnl_crm < database.sql
   ```
3. Скопируйте шаблон конфигурации и заполните реальные параметры подключения:
   ```bash
   cp config/config.example.php config/local.php
   ```
   Отредактируйте `config/local.php`, указав данные в секции `'db'` (и при необходимости `'elbrus'`), а также установите `'installed' => true`.
4. Откройте `index.php` в браузере и зарегистрируйте первого администратора.
5. Удалите `install.php` с сервера.

---

## Безопасность и хранение секретов

- **Все пароли, ключи API и учетные данные БД и провайдеров** хранятся **только** в `config/local.php`, который добавлен в `.gitignore` и никогда не публикуется в GitHub.
- В репозитории хранится только пустой шаблон `config/config.example.php`.
- Папка `config/` защищена правилом `config/.htaccess` от прямого HTTP-доступа.
- Папка `uploads/` защищена правилом `uploads/.htaccess`, запрещающим выполнение PHP-скриптов, а загруженные клиентские PDF-документы исключены из Git через `.gitignore`.
- Для Nginx добавьте в конфигурацию запрет доступа к `config/local.php`, скрытым файлам и выполнению PHP внутри `uploads/`:
  ```nginx
  location ~ ^/config/ {
      deny all;
  }
  location ~* ^/uploads/.*\.php$ {
      deny all;
  }
  ```

---

## Contributing

1. Fork the Project
2. Create your Feature Branch (`git checkout -b feature/AmazingFeature`)
3. Commit your Changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the Branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

---

## Contact

Project Link: [https://github.com/squoll/pnl](https://github.com/squoll/pnl)

[contributors-shield]: https://img.shields.io/github/contributors/squoll/pnl.svg?style=for-the-badge
[contributors-url]: https://github.com/squoll/pnl/graphs/contributors
[forks-shield]: https://img.shields.io/github/forks/squoll/pnl.svg?style=for-the-badge
[forks-url]: https://github.com/squoll/pnl/network/members
[stars-shield]: https://img.shields.io/github/stars/squoll/pnl.svg?style=for-the-badge
[stars-url]: https://github.com/squoll/pnl/stargazers
[issues-shield]: https://img.shields.io/github/issues/squoll/pnl.svg?style=for-the-badge
[issues-url]: https://github.com/squoll/pnl/issues
