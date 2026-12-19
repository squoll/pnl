<?php
/**
 * Пример локальной конфигурации IPTV Management Dashboard (БЕЗ реальных паролей).
 *
 * Скопируйте этот файл в `config/local.php` и заполните своими данными,
 * либо откройте `install.php` в браузере для автоматической установки с нуля.
 *
 * Файл `config/local.php` добавлен в `.gitignore` и никогда не попадает в Git.
 */

return [
    'db' => [
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => 'your_database_name',
        'user'    => 'your_database_user',
        'pass'    => 'your_database_password',
        'charset' => 'utf8mb4',
    ],

    'elbrus' => [
        'url'         => 'https://streaming-elbrus.su',
        'balance_url' => 'https://streaming-elbrus.su/lk/balance',
        'api_url'     => '', // Опционально: официальный API-эндпоинт для баланса
        'api_key'     => '', // Опционально: API-ключ / Bearer token
        'email'       => '', // Логин/email личного кабинета провайдера
        'password'    => '', // Пароль личного кабинета провайдера
    ],

    'debug'        => false,
    'installed'    => false,
    'installed_at' => null,
];
