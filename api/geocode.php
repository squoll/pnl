<?php
/**
 * Серверный прокси геокодирования и обратного геокодирования для IPTV Dashboard.
 * Может подключаться как библиотека (require_once) или вызываться напрямую как AJAX endpoint.
 * Использует OpenStreetMap Nominatim с корректным User-Agent + автоматический fallback на Photon (Komoot).
 */

if (!defined('IPTV_GEOCODE_USER_AGENT')) {
    define('IPTV_GEOCODE_USER_AGENT', 'IPTV-Dashboard/2.0 (OpenStreetMap Nominatim Client)');
}
if (!defined('IPTV_GEOCODE_CACHE_TTL')) {
    define('IPTV_GEOCODE_CACHE_TTL', 600); // 10 минут
}

if (!function_exists('iptvParseCoord')) {
    /**
     * Валидация географической координаты; отклоняет пустые значения, строку "null" и некорректные числа.
     */
    function iptvParseCoord($raw, float $min, float $max): ?float
    {
        if ($raw === null) {
            return null;
        }
        $str = trim((string) $raw);
        if ($str === '' || strcasecmp($str, 'null') === 0 || !is_numeric($str)) {
            return null;
        }
        $val = (float) $str;
        if (!is_finite($val) || $val < $min || $val > $max) {
            return null;
        }
        return round($val, 7);
    }
}

if (!function_exists('iptvSanitizeLatLngPair')) {
    /**
     * Возвращает [lat, lng] или [null, null], если пара невалидна или указывает на (0, 0).
     */
    function iptvSanitizeLatLngPair($latRaw, $lngRaw): array
    {
        $lat = iptvParseCoord($latRaw, -90.0, 90.0);
        $lng = iptvParseCoord($lngRaw, -180.0, 180.0);
        if ($lat === null || $lng === null) {
            return [null, null];
        }
        if (abs($lat) < 0.000001 && abs($lng) < 0.000001) {
            return [null, null];
        }
        return [$lat, $lng];
    }
}

if (!function_exists('iptvGeocodeHttpGet')) {
    function iptvGeocodeHttpGet(string $url, int $timeout = 6): ?array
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
                    'User-Agent: ' . IPTV_GEOCODE_USER_AGENT,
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
                'header' => "User-Agent: " . IPTV_GEOCODE_USER_AGENT . "\r\n" .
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
}

if (!function_exists('iptvGeocodeCachePath')) {
    function iptvGeocodeCachePath(string $key): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'iptv_geocode_cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return $dir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }
}

if (!function_exists('iptvGeocodeCacheGet')) {
    function iptvGeocodeCacheGet(string $key): ?array
    {
        $path = iptvGeocodeCachePath($key);
        if (!is_file($path)) {
            return null;
        }
        if ((time() - filemtime($path)) > IPTV_GEOCODE_CACHE_TTL) {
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
}

if (!function_exists('iptvGeocodeCacheSet')) {
    function iptvGeocodeCacheSet(string $key, array $data): void
    {
        $path = iptvGeocodeCachePath($key);
        @file_put_contents($path, json_encode($data, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}

if (!function_exists('iptvNormalizeAddressForGeocode')) {
    /**
     * Убирает суффиксы квартир/подъездов/этажей/офисов, которые ломают поиск дома в Nominatim.
     */
    function iptvNormalizeAddressForGeocode(string $query): string
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', $query));
        $clean = (string) preg_replace(
            '/(?:,\s*|\s+)(?:кв\.?|квартира|dz\.?|dzīv\.?|apt\.?|flat|подъезд|под\.?|этаж|эт\.?|офис|оф\.?|каб\.?|корп\.?|korp\.?)\s*[0-9a-zA-Zа-яА-ЯёЁ\-\/]+/iu',
            '',
            $clean
        );
        // Убираем хвостовой "-12" после номера дома (например "Brīvības 10-45" -> "Brīvības 10")
        $clean = (string) preg_replace('/(\d+[a-zA-Z]?)\s*-\s*\d+(?=\s*(?:,|$))/u', '$1', $clean);
        return trim($clean, " ,\t\n\r\0\x0B");
    }
}

if (!function_exists('iptvGeocodeTypeLabel')) {
    function iptvGeocodeTypeLabel(string $type, string $class = ''): string
    {
        $map = [
            'house'       => 'Дом',
            'building'    => 'Здание',
            'residential' => 'Дом',
            'apartments'  => 'Дом',
            'road'        => 'Улица',
            'street'      => 'Улица',
            'highway'     => 'Улица',
            'city'        => 'Город',
            'town'        => 'Город',
            'village'     => 'Посёлок',
            'suburb'      => 'Район',
            'postcode'    => 'Индекс',
            'amenity'     => 'Объект',
            'shop'        => 'Объект',
            'office'      => 'Офис',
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
}

if (!function_exists('iptvFormatNominatimShort')) {
    function iptvFormatNominatimShort(array $item): string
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

        return !empty($parts) ? implode(', ', $parts) : (string) ($item['display_name'] ?? '');
    }
}

if (!function_exists('iptvResolveCountryCodes')) {
    function iptvResolveCountryCodes(string $countryParam): string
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
}

if (!function_exists('iptvSearchNominatim')) {
    function iptvSearchNominatim(string $query, string $countryCodes, int $limit, string $lang = 'ru'): array
    {
        $acceptLang = in_array($lang, ['ru', 'lv', 'en'], true) ? ($lang . ',ru,lv,en') : 'ru,lv,en';
        $params = [
            'q' => $query,
            'format' => 'jsonv2',
            'addressdetails' => 1,
            'limit' => $limit,
            'dedupe' => 1,
            'accept-language' => $acceptLang,
            // Viewbox-приоритет на Латвию без bounded=1, чтобы адреса других стран также находились
            'viewbox' => '20.9,58.1,28.3,55.6',
        ];
        if ($countryCodes !== '') {
            $params['countrycodes'] = $countryCodes;
        }

        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query($params);
        $raw = iptvGeocodeHttpGet($url);
        if (!is_array($raw)) {
            return [];
        }

        $results = [];
        foreach ($raw as $item) {
            if (!isset($item['lat'], $item['lon'])) {
                continue;
            }
            [$lat, $lng] = iptvSanitizeLatLngPair($item['lat'], $item['lon']);
            if ($lat === null || $lng === null) {
                continue;
            }
            $addr = is_array($item['address'] ?? null) ? $item['address'] : [];
            $hasHouse = !empty($addr['house_number']);
            $results[] = [
                'display_name' => (string) ($item['display_name'] ?? ''),
                'short_name' => iptvFormatNominatimShort($item),
                'lat' => $lat,
                'lng' => $lng,
                'lon' => $lng,
                'type' => (string) ($item['type'] ?? ''),
                'type_label' => $hasHouse ? 'Дом' : iptvGeocodeTypeLabel((string) ($item['type'] ?? ''), (string) ($item['class'] ?? '')),
                'has_house_number' => $hasHouse,
                'country_code' => strtolower((string) ($addr['country_code'] ?? '')),
                'source' => 'nominatim',
            ];
        }
        return $results;
    }
}

if (!function_exists('iptvSearchPhoton')) {
    function iptvSearchPhoton(string $query, string $countryCodes, int $limit): array
    {
        $params = [
            'q' => $query,
            'limit' => $limit,
            'lat' => '56.9496',
            'lon' => '24.1052',
        ];
        $url = 'https://photon.komoot.io/api/?' . http_build_query($params);
        $raw = iptvGeocodeHttpGet($url);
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
            // Строгий перевод GeoJSON [lng, lat] -> (lat, lng)
            [$lat, $lng] = iptvSanitizeLatLngPair($coords[1], $coords[0]);
            if ($lat === null || $lng === null) {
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
            foreach (['city', 'postcode', 'country'] as $field) {
                if (!empty($props[$field])) {
                    $shortParts[] = (string) $props[$field];
                }
            }

            $results[] = [
                'display_name' => $display,
                'short_name' => implode(', ', $shortParts ?: $parts),
                'lat' => $lat,
                'lng' => $lng,
                'lon' => $lng,
                'type' => (string) ($props['osm_value'] ?? $props['type'] ?? ''),
                'type_label' => $house !== '' ? 'Дом' : iptvGeocodeTypeLabel((string) ($props['osm_value'] ?? $props['type'] ?? ''), (string) ($props['osm_key'] ?? '')),
                'has_house_number' => $house !== '',
                'country_code' => $cc,
                'source' => 'photon',
            ];
        }
        return $results;
    }
}

if (!function_exists('iptvGeocodeSearch')) {
    function iptvGeocodeSearch(string $rawQuery, string $country = '', int $limit = 6, string $lang = 'ru'): array
    {
        $rawQuery = trim($rawQuery);
        $len = function_exists('mb_strlen') ? mb_strlen($rawQuery, 'UTF-8') : strlen($rawQuery);
        if ($len < 2 || $len > 250) {
            return [];
        }

        $countryCodes = iptvResolveCountryCodes($country);
        $limit = max(1, min(10, $limit));
        $normalized = iptvNormalizeAddressForGeocode($rawQuery);
        $effective = $normalized !== '' ? $normalized : $rawQuery;

        $lower = function_exists('mb_strtolower') ? mb_strtolower($effective, 'UTF-8') : strtolower($effective);
        $cacheKey = 'search|' . $lower . '|' . $countryCodes . '|' . $limit . '|' . $lang;
        $cached = iptvGeocodeCacheGet($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $results = iptvSearchNominatim($effective, $countryCodes, $limit, $lang);
        if (empty($results) && $effective !== $rawQuery) {
            $results = iptvSearchNominatim($rawQuery, $countryCodes, $limit, $lang);
        }
        if (empty($results)) {
            $results = iptvSearchPhoton($effective, $countryCodes, $limit);
        }
        if (empty($results) && $countryCodes !== '') {
            // Если по выбранной стране ничего нет — глобальный fallback
            $results = iptvSearchNominatim($effective, '', $limit, $lang);
            if (empty($results)) {
                $results = iptvSearchPhoton($effective, '', $limit);
            }
        }

        if (!empty($results)) {
            iptvGeocodeCacheSet($cacheKey, $results);
        }
        return $results;
    }
}

if (!function_exists('iptvGeocodeBestMatch')) {
    /**
     * Серверный fallback-поиск лучшего совпадения для сохранения координат.
     */
    function iptvGeocodeBestMatch(string $address, string $country = '', string $lang = 'ru'): ?array
    {
        $candidates = iptvGeocodeSearch($address, $country, 5, $lang);
        if (empty($candidates)) {
            return null;
        }
        // Приоритет на совпадение с номером дома
        foreach ($candidates as $cand) {
            if (!empty($cand['has_house_number'])) {
                return $cand;
            }
        }
        return $candidates[0];
    }
}

if (!function_exists('iptvGeocodeReverse')) {
    function iptvGeocodeReverse(float $lat, float $lng, string $lang = 'ru'): ?array
    {
        $cacheKey = 'reverse|' . sprintf('%.6F,%.6F|%s', $lat, $lng, $lang);
        $cached = iptvGeocodeCacheGet($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        $acceptLang = in_array($lang, ['ru', 'lv', 'en'], true) ? ($lang . ',ru,lv,en') : 'ru,lv,en';
        $params = [
            'format' => 'jsonv2',
            'lat' => sprintf('%.7F', $lat),
            'lon' => sprintf('%.7F', $lng),
            'zoom' => 18,
            'addressdetails' => 1,
            'accept-language' => $acceptLang,
        ];
        $url = 'https://nominatim.openstreetmap.org/reverse?' . http_build_query($params);
        $raw = iptvGeocodeHttpGet($url);

        if (is_array($raw) && !empty($raw['display_name']) && empty($raw['error'])) {
            $res = [
                'display_name' => (string) $raw['display_name'],
                'short_name' => iptvFormatNominatimShort($raw),
                'lat' => round($lat, 7),
                'lng' => round($lng, 7),
                'lon' => round($lng, 7),
                'source' => 'nominatim',
            ];
            iptvGeocodeCacheSet($cacheKey, $res);
            return $res;
        }

        $pUrl = 'https://photon.komoot.io/reverse?' . http_build_query([
            'lat' => sprintf('%.7F', $lat),
            'lon' => sprintf('%.7F', $lng),
        ]);
        $pRaw = iptvGeocodeHttpGet($pUrl);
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
                $res = [
                    'display_name' => $formatted,
                    'short_name' => $formatted,
                    'lat' => round($lat, 7),
                    'lng' => round($lng, 7),
                    'lon' => round($lng, 7),
                    'source' => 'photon',
                ];
                iptvGeocodeCacheSet($cacheKey, $res);
                return $res;
            }
        }

        return null;
    }
}

// Выполняем HTTP endpoint только при прямом обращении к api/geocode.php
$isDirectEndpoint = isset($_SERVER['SCRIPT_FILENAME']) && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME']);
if ($isDirectEndpoint) {
    require_once __DIR__ . '/../includes/auth.php';

    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    if (!isLoggedIn()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Not authorized'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // Fail-closed CSRF проверка (заголовок X-CSRF-Token или параметр csrf_token)
    $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_GET['csrf_token'] ?? ($_POST['csrf_token'] ?? ''));
    if (!isset($security) || !$security->verifyCsrfToken((string) $csrfToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $lang = isset($_SESSION['lang']) && is_string($_SESSION['lang']) ? $_SESSION['lang'] : 'ru';
    $action = trim((string) ($_GET['action'] ?? 'search'));

    if ($action === 'search') {
        $q = trim((string) ($_GET['q'] ?? ''));
        $country = (string) ($_GET['country'] ?? '');
        $limit = max(1, min(10, (int) ($_GET['limit'] ?? 6)));
        $results = iptvGeocodeSearch($q, $country, $limit, $lang);

        echo json_encode([
            'ok' => true,
            'query' => $q,
            'results' => $results,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    if ($action === 'reverse') {
        [$lat, $lng] = iptvSanitizeLatLngPair($_GET['lat'] ?? null, $_GET['lng'] ?? ($_GET['lon'] ?? null));
        if ($lat === null || $lng === null) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid coordinates'], JSON_UNESCAPED_UNICODE);
            exit();
        }

        $result = iptvGeocodeReverse($lat, $lng, $lang);
        if ($result === null) {
            echo json_encode([
                'ok' => false,
                'error' => 'Address not found for coordinates',
                'lat' => $lat,
                'lng' => $lng,
            ], JSON_UNESCAPED_UNICODE);
            exit();
        }

        echo json_encode([
            'ok' => true,
            'result' => $result,
        ], JSON_UNESCAPED_UNICODE);
        exit();
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action'], JSON_UNESCAPED_UNICODE);
    exit();
}
