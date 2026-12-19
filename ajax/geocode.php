<?php
/**
 * Серверный прокси геокодирования и обратного геокодирования для адресов клиентов.
 * Использует OpenStreetMap Nominatim (с корректным User-Agent и viewbox-приоритетом)
 * и автоматический fallback на Photon (Komoot) для нечёткого поиска/автодополнения.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!isset($_SESSION['admin_logged_in']) || $_SESSION['admin_logged_in'] !== true) {
    http_response_code(401);
    echo json_encode([
        'ok' => false,
        'error' => 'Требуется авторизация',
    ], JSON_UNESCAPED_UNICODE);
    exit();
}

const GEOCODE_USER_AGENT = 'StanDigital-PNL-Admin/1.0 (https://pnl.standigital.lv)';
const GEOCODE_CACHE_TTL = 600; // 10 минут

/**
 * Выполняет HTTP GET запрос через cURL или stream context с обязательным User-Agent.
 */
function geocodeHttpGet(string $url, int $timeout = 6): ?array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => [
                'User-Agent: ' . GEOCODE_USER_AGENT,
                'Accept: application/json',
                'Accept-Language: ru,lv,en;q=0.8',
            ],
        ]);
        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }
        $decoded = json_decode($body, true);
        return is_array($decoded) ? $decoded : null;
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => $timeout,
            'ignore_errors' => true,
            'header' => "User-Agent: " . GEOCODE_USER_AGENT . "\r\n" .
                        "Accept: application/json\r\n" .
                        "Accept-Language: ru,lv,en;q=0.8\r\n",
        ],
    ]);

    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return null;
    }
    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Чтение/запись временного файлового кеша в системной temp-директории (вне репозитория).
 */
function geocodeCachePath(string $key): string
{
    $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'pnl_geocode_cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
}

function geocodeCacheGet(string $key): ?array
{
    $path = geocodeCachePath($key);
    if (!is_file($path)) {
        return null;
    }
    if ((time() - filemtime($path)) > GEOCODE_CACHE_TTL) {
        @unlink($path);
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function geocodeCacheSet(string $key, array $data): void
{
    $path = geocodeCachePath($key);
    @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

/**
 * Убирает номера квартир/подъездов/офисов, из-за которых OSM часто не находит здание.
 */
function normalizeAddressForGeocoding(string $query): string
{
    $clean = trim(preg_replace('/\s+/u', ' ', $query));
    // Удаляем "кв. 12", "квартира 12", "dz. 12", "dzīv. 12", "apt 12", "подъезд 2", "этаж 3", "оф. 5"
    $clean = preg_replace(
        '/(?:,\s*|\s+)(?:кв\.?|квартира|dz\.?|dzīv\.?|apt\.?|flat|подъезд|под\.?|этаж|эт\.?|офис|оф\.?|каб\.?)\s*[0-9a-zA-Zа-яА-ЯёЁ\-\/]+/iu',
        '',
        $clean
    );
    return trim($clean, " ,\t\n\r\0\x0B");
}

/**
 * Человекочитаемая метка типа объекта.
 */
function geocodeTypeLabel(string $type, string $class = ''): string
{
    $map = [
        'house' => 'Дом',
        'building' => 'Здание',
        'residential' => 'Жилой дом',
        'apartments' => 'Дом',
        'road' => 'Улица',
        'street' => 'Улица',
        'highway' => 'Улица',
        'city' => 'Город',
        'town' => 'Город',
        'village' => 'Посёлок',
        'suburb' => 'Район',
        'postcode' => 'Индекс',
        'amenity' => 'Объект',
        'shop' => 'Объект',
        'office' => 'Офис',
    ];
    $t = strtolower($type);
    $c = strtolower($class);
    if (isset($map[$t])) {
        return $map[$t];
    }
    if (isset($map[$c])) {
        return $map[$c];
    }
    return 'Адрес';
}

/**
 * Формирует компактный адрес из address-деталей Nominatim.
 */
function formatNominatimShortAddress(array $item): string
{
    $addr = is_array($item['address'] ?? null) ? $item['address'] : [];
    $parts = [];

    $road = $addr['road'] ?? $addr['pedestrian'] ?? $addr['footway'] ?? $addr['path'] ?? $addr['neighbourhood'] ?? '';
    $house = $addr['house_number'] ?? '';
    if ($road !== '') {
        $parts[] = $house !== '' ? ($road . ' ' . $house) : $road;
    } elseif (!empty($item['name'])) {
        $parts[] = (string) $item['name'];
    }

    $city = $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? $addr['municipality'] ?? $addr['county'] ?? '';
    if ($city !== '' && !in_array($city, $parts, true)) {
        $parts[] = $city;
    }

    $postcode = $addr['postcode'] ?? '';
    if ($postcode !== '') {
        $parts[] = $postcode;
    }

    $country = $addr['country'] ?? '';
    if ($country !== '') {
        $parts[] = $country;
    }

    if (empty($parts)) {
        return (string) ($item['display_name'] ?? '');
    }
    return implode(', ', $parts);
}

/**
 * Разрешённый список кодов стран для фильтра.
 */
function resolveCountryCodes(string $countryParam): string
{
    $c = strtolower(trim($countryParam));
    if ($c === '' || $c === 'all') {
        return '';
    }
    if ($c === 'eu') {
        return 'lv,lt,ee,de,pl,fi,se,no,gb,fr,es,it,cz,nl,be,at,ch,ua,by';
    }
    if (preg_match('/^[a-z]{2}(,[a-z]{2})*$/', $c)) {
        return $c;
    }
    return '';
}

/**
 * Поиск через Nominatim.
 */
function searchNominatim(string $query, string $countryCodes, int $limit): array
{
    $params = [
        'q' => $query,
        'format' => 'jsonv2',
        'addressdetails' => 1,
        'limit' => $limit,
        'dedupe' => 1,
        'accept-language' => 'ru,lv,en',
        // Приоритет на Латвию (без bounded=1, чтобы адреса других стран тоже находились)
        'viewbox' => '20.9,58.1,28.3,55.6',
    ];
    if ($countryCodes !== '') {
        $params['countrycodes'] = $countryCodes;
    }

    $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query($params);
    $raw = geocodeHttpGet($url);
    if (!is_array($raw)) {
        return [];
    }

    $results = [];
    foreach ($raw as $item) {
        if (!isset($item['lat'], $item['lon'])) {
            continue;
        }
        $lat = (float) $item['lat'];
        $lng = (float) $item['lon'];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            continue;
        }
        $addr = is_array($item['address'] ?? null) ? $item['address'] : [];
        $hasHouse = !empty($addr['house_number']);
        $results[] = [
            'display_name' => (string) ($item['display_name'] ?? ''),
            'short_name' => formatNominatimShortAddress($item),
            'lat' => round($lat, 7),
            'lng' => round($lng, 7),
            'type' => (string) ($item['type'] ?? ''),
            'type_label' => $hasHouse ? 'Дом' : geocodeTypeLabel((string) ($item['type'] ?? ''), (string) ($item['class'] ?? '')),
            'has_house_number' => $hasHouse,
            'country_code' => strtolower((string) ($addr['country_code'] ?? '')),
            'source' => 'nominatim',
        ];
    }
    return $results;
}

/**
 * Fallback-поиск через Photon (Komoot) — отлично справляется с частичным вводом и кириллицей/латиницей.
 */
function searchPhoton(string $query, string $countryCodes, int $limit): array
{
    $params = [
        'q' => $query,
        'limit' => $limit,
        'lat' => '56.9496',
        'lon' => '24.1052',
    ];
    $url = 'https://photon.komoot.io/api/?' . http_build_query($params);
    $raw = geocodeHttpGet($url);
    if (!is_array($raw) || !isset($raw['features']) || !is_array($raw['features'])) {
        return [];
    }

    $allowedCountries = $countryCodes !== '' ? explode(',', $countryCodes) : [];
    $results = [];
    foreach ($raw['features'] as $feature) {
        $coords = $feature['geometry']['coordinates'] ?? null;
        $props = $feature['properties'] ?? [];
        if (!is_array($coords) || count($coords) < 2) {
            continue;
        }
        // В GeoJSON порядок координат [longitude, latitude] — строго переводим в lat/lng!
        $lng = (float) $coords[0];
        $lat = (float) $coords[1];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            continue;
        }

        $cc = strtolower((string) ($props['countrycode'] ?? ''));
        if (!empty($allowedCountries) && $cc !== '' && !in_array($cc, $allowedCountries, true)) {
            continue;
        }

        $parts = [];
        $street = (string) ($props['street'] ?? '');
        $house = (string) ($props['housenumber'] ?? '');
        $name = (string) ($props['name'] ?? '');
        if ($street !== '') {
            $parts[] = $house !== '' ? ($street . ' ' . $house) : $street;
        } elseif ($name !== '') {
            $parts[] = $name;
        }
        foreach (['city', 'district', 'state', 'postcode', 'country'] as $field) {
            $val = (string) ($props[$field] ?? '');
            if ($val !== '' && !in_array($val, $parts, true)) {
                $parts[] = $val;
            }
        }
        $display = implode(', ', $parts);
        if ($display === '') {
            continue;
        }

        $shortParts = [];
        if ($street !== '') {
            $shortParts[] = $house !== '' ? ($street . ' ' . $house) : $street;
        } elseif ($name !== '') {
            $shortParts[] = $name;
        }
        if (!empty($props['city'])) {
            $shortParts[] = (string) $props['city'];
        }
        if (!empty($props['postcode'])) {
            $shortParts[] = (string) $props['postcode'];
        }
        if (!empty($props['country'])) {
            $shortParts[] = (string) $props['country'];
        }

        $results[] = [
            'display_name' => $display,
            'short_name' => implode(', ', $shortParts ?: $parts),
            'lat' => round($lat, 7),
            'lng' => round($lng, 7),
            'type' => (string) ($props['osm_value'] ?? $props['type'] ?? ''),
            'type_label' => $house !== '' ? 'Дом' : geocodeTypeLabel((string) ($props['osm_value'] ?? $props['type'] ?? ''), (string) ($props['osm_key'] ?? '')),
            'has_house_number' => $house !== '',
            'country_code' => $cc,
            'source' => 'photon',
        ];
    }
    return $results;
}

/**
 * Обратное геокодирование по точным координатам.
 */
function reverseGeocode(float $lat, float $lng): ?array
{
    $params = [
        'format' => 'jsonv2',
        'lat' => sprintf('%.7F', $lat),
        'lon' => sprintf('%.7F', $lng),
        'zoom' => 18,
        'addressdetails' => 1,
        'accept-language' => 'ru,lv,en',
    ];
    $url = 'https://nominatim.openstreetmap.org/reverse?' . http_build_query($params);
    $raw = geocodeHttpGet($url);

    if (is_array($raw) && !empty($raw['display_name']) && empty($raw['error'])) {
        return [
            'display_name' => (string) $raw['display_name'],
            'short_name' => formatNominatimShortAddress($raw),
            'lat' => round($lat, 7),
            'lng' => round($lng, 7),
            'source' => 'nominatim',
        ];
    }

    // Fallback: Photon reverse
    $pUrl = 'https://photon.komoot.io/reverse?' . http_build_query([
        'lat' => sprintf('%.7F', $lat),
        'lon' => sprintf('%.7F', $lng),
    ]);
    $pRaw = geocodeHttpGet($pUrl);
    if (is_array($pRaw) && !empty($pRaw['features'][0]['properties'])) {
        $props = $pRaw['features'][0]['properties'];
        $parts = [];
        $street = (string) ($props['street'] ?? '');
        $house = (string) ($props['housenumber'] ?? '');
        if ($street !== '') {
            $parts[] = $house !== '' ? ($street . ' ' . $house) : $street;
        } elseif (!empty($props['name'])) {
            $parts[] = (string) $props['name'];
        }
        foreach (['city', 'postcode', 'country'] as $field) {
            if (!empty($props[$field])) {
                $parts[] = (string) $props[$field];
            }
        }
        $formatted = implode(', ', $parts);
        if ($formatted !== '') {
            return [
                'display_name' => $formatted,
                'short_name' => $formatted,
                'lat' => round($lat, 7),
                'lng' => round($lng, 7),
                'source' => 'photon',
            ];
        }
    }

    return null;
}

$action = trim((string) ($_GET['action'] ?? 'search'));

if ($action === 'search') {
    $rawQuery = trim((string) ($_GET['q'] ?? ''));
    $queryLen = function_exists('mb_strlen') ? mb_strlen($rawQuery, 'UTF-8') : strlen($rawQuery);
    if ($queryLen < 2 || $queryLen > 250) {
        echo json_encode([
            'ok' => true,
            'results' => [],
            'message' => 'Введите минимум 2 символа для поиска адреса.',
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $countryCodes = resolveCountryCodes((string) ($_GET['country'] ?? ''));
    $limit = max(1, min(10, (int) ($_GET['limit'] ?? 6)));
    $normalizedQuery = normalizeAddressForGeocoding($rawQuery);
    $effectiveQuery = $normalizedQuery !== '' ? $normalizedQuery : $rawQuery;

    $lowerQuery = function_exists('mb_strtolower') ? mb_strtolower($effectiveQuery, 'UTF-8') : strtolower($effectiveQuery);
    $cacheKey = 'search|' . $lowerQuery . '|' . $countryCodes . '|' . $limit;
    $cached = geocodeCacheGet($cacheKey);
    if ($cached !== null) {
        $cached['cached'] = true;
        echo json_encode($cached, JSON_UNESCAPED_UNICODE);
        exit();
    }

    $results = searchNominatim($effectiveQuery, $countryCodes, $limit);
    if (empty($results) && $effectiveQuery !== $rawQuery) {
        $results = searchNominatim($rawQuery, $countryCodes, $limit);
    }
    if (empty($results)) {
        $results = searchPhoton($effectiveQuery, $countryCodes, $limit);
    }
    if (empty($results) && $countryCodes !== '') {
        // Если с фильтром по стране ничего не найдено — пробуем глобальный поиск с подсказкой
        $results = searchPhoton($effectiveQuery, '', $limit);
    }

    $payload = [
        'ok' => true,
        'query' => $rawQuery,
        'normalized_query' => $effectiveQuery,
        'results' => $results,
    ];

    if (!empty($results)) {
        geocodeCacheSet($cacheKey, $payload);
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}

if ($action === 'reverse') {
    $latRaw = $_GET['lat'] ?? null;
    $lngRaw = $_GET['lng'] ?? ($_GET['lon'] ?? null);

    if (!is_numeric($latRaw) || !is_numeric($lngRaw)) {
        http_response_code(400);
        echo json_encode([
            'ok' => false,
            'error' => 'Некорректные координаты lat/lng',
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $lat = (float) $latRaw;
    $lng = (float) $lngRaw;
    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
        http_response_code(400);
        echo json_encode([
            'ok' => false,
            'error' => 'Координаты вне допустимого диапазона',
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $cacheKey = 'reverse|' . sprintf('%.6F,%.6F', $lat, $lng);
    $cached = geocodeCacheGet($cacheKey);
    if ($cached !== null) {
        $cached['cached'] = true;
        echo json_encode($cached, JSON_UNESCAPED_UNICODE);
        exit();
    }

    $result = reverseGeocode($lat, $lng);
    if ($result === null) {
        echo json_encode([
            'ok' => false,
            'error' => 'Не удалось определить адрес для выбранной точки',
            'lat' => round($lat, 7),
            'lng' => round($lng, 7),
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $payload = [
        'ok' => true,
        'result' => $result,
    ];
    geocodeCacheSet($cacheKey, $payload);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit();
}

http_response_code(400);
echo json_encode([
    'ok' => false,
    'error' => 'Неизвестное действие',
], JSON_UNESCAPED_UNICODE);
