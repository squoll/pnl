<?php
/**
 * ElbrusBalance — live balance client for streaming-elbrus.su.
 *
 * Security & policy notes:
 * - Never stores hardcoded credentials; reads configuration exclusively from
 *   config/local.php ('elbrus' section) or ELBRUS_* environment variables.
 * - Never attempts to solve, compute, or bypass CAPTCHAs or JS anti-bot /
 *   anti-DDoS challenges (e.g. LWvddos / slowAES / Turnstile / reCAPTCHA).
 *   When such a challenge is encountered, stops immediately and returns a
 *   structured error so the user can configure an official API endpoint or
 *   check the balance manually.
 */
class ElbrusBalance
{
    private const DEFAULT_URL = 'https://streaming-elbrus.su';
    private const DEFAULT_CACHE_TTL = 120; // seconds
    private const CONNECT_TIMEOUT = 10;
    private const REQUEST_TIMEOUT = 15;
    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';

    /** @var array<string, string> */
    private $config = [];

    /** @var int */
    private $cacheTtl;

    /**
     * @param array<string, mixed>|null $overrideConfig Optional config override (for testing)
     * @param int                       $cacheTtl       Cache lifetime in seconds
     */
    public function __construct(?array $overrideConfig = null, int $cacheTtl = self::DEFAULT_CACHE_TTL)
    {
        $this->cacheTtl = max(0, $cacheTtl);
        $this->config = $this->loadConfig($overrideConfig);
    }

    /**
     * Load Elbrus configuration from config/local.php with ELBRUS_* env fallbacks.
     *
     * @param array<string, mixed>|null $overrideConfig
     * @return array<string, string>
     */
    private function loadConfig(?array $overrideConfig = null): array
    {
        $localElbrus = [];
        $localPath = dirname(__DIR__) . '/config/local.php';

        if (is_file($localPath) && is_readable($localPath)) {
            $loaded = include $localPath;
            if (is_array($loaded) && isset($loaded['elbrus']) && is_array($loaded['elbrus'])) {
                $localElbrus = $loaded['elbrus'];
            }
        }

        if ($overrideConfig !== null) {
            $localElbrus = array_merge($localElbrus, $overrideConfig);
        }

        $pick = static function (string $key, string $envName, string $default = '') use ($localElbrus): string {
            if (isset($localElbrus[$key]) && is_scalar($localElbrus[$key]) && trim((string)$localElbrus[$key]) !== '') {
                return trim((string)$localElbrus[$key]);
            }
            $envVal = getenv($envName);
            if ($envVal !== false && trim($envVal) !== '') {
                return trim($envVal);
            }
            return $default;
        };

        $url = rtrim($pick('url', 'ELBRUS_URL', self::DEFAULT_URL), '/');
        $balanceUrl = $pick('balance_url', 'ELBRUS_BALANCE_URL', $url . '/lk/balance');

        return [
            'url'         => $url,
            'balance_url' => $balanceUrl,
            'api_url'     => $pick('api_url', 'ELBRUS_API_URL', ''),
            'api_key'     => $pick('api_key', 'ELBRUS_API_KEY', ''),
            'email'       => $pick('email', 'ELBRUS_EMAIL', ''),
            'password'    => $pick('password', 'ELBRUS_PASSWORD', ''),
        ];
    }

    /**
     * Whether API endpoint or login credentials are configured.
     */
    public function isConfigured(): bool
    {
        if ($this->config['api_url'] !== '') {
            return true;
        }
        return $this->config['email'] !== '' && $this->config['password'] !== '';
    }

    /**
     * Return safe, non-sensitive config metadata for UI rendering.
     *
     * @return array<string, mixed>
     */
    public function getPublicConfig(): array
    {
        return [
            'url'             => $this->config['url'],
            'balance_url'     => $this->config['balance_url'],
            'has_api'         => $this->config['api_url'] !== '',
            'has_credentials' => $this->config['email'] !== '' && $this->config['password'] !== '',
            'configured'      => $this->isConfigured(),
            'email_masked'    => $this->maskEmail($this->config['email']),
        ];
    }

    /**
     * Read cached balance without making network requests.
     *
     * @return array<string, mixed>|null
     */
    public function getCachedBalance(): ?array
    {
        if ($this->cacheTtl <= 0) {
            return null;
        }
        $cacheFile = $this->getCacheFilePath();
        if (!is_file($cacheFile) || !is_readable($cacheFile)) {
            return null;
        }
        $raw = @file_get_contents($cacheFile);
        if ($raw === false) {
            return null;
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['success']) || !isset($data['cached_at'])) {
            return null;
        }
        if ((time() - (int)$data['cached_at']) > $this->cacheTtl) {
            return null;
        }

        $data['cached'] = true;
        return $data;
    }

    /**
     * Fetch live balance from Elbrus (official API if configured, otherwise standard HTTP login).
     *
     * @param bool $forceRefresh Skip cache and fetch live
     * @return array<string, mixed>
     */
    public function getBalance(bool $forceRefresh = false): array
    {
        if (!$forceRefresh) {
            $cached = $this->getCachedBalance();
            if ($cached !== null) {
                return $cached;
            }
        }

        if (!function_exists('curl_init')) {
            return $this->errorResult(
                'curl_missing',
                'Расширение PHP cURL не установлено. Установите php-curl для проверки баланса.'
            );
        }

        if (!$this->isConfigured()) {
            return $this->errorResult(
                'not_configured',
                'Интеграция Elbrus не настроена. Укажите api_url (или email/password) в config/local.php.'
            );
        }

        if ($this->config['api_url'] !== '') {
            $result = $this->fetchViaApi();
        } else {
            $result = $this->fetchViaWeb();
        }

        if (!empty($result['success'])) {
            $this->writeCache($result);
        }

        return $result;
    }

    /**
     * Fetch balance from an official configured API endpoint.
     *
     * @return array<string, mixed>
     */
    private function fetchViaApi(): array
    {
        $headers = ['Accept: application/json, text/html;q=0.9'];
        if ($this->config['api_key'] !== '') {
            $headers[] = 'Authorization: Bearer ' . $this->config['api_key'];
            $headers[] = 'X-API-Key: ' . $this->config['api_key'];
        }

        $resp = $this->httpRequest('GET', $this->config['api_url'], null, $headers, null);
        if (!$resp['ok']) {
            return $this->errorResult('network_error', 'Ошибка сети при обращении к API Elbrus: ' . $resp['error']);
        }

        $challenge = $this->detectAntiBotChallenge($resp['http_code'], $resp['body']);
        if ($challenge !== null) {
            return $this->errorResult('antibot_blocked', $challenge, true, $resp['http_code']);
        }

        if ($resp['http_code'] === 401 || $resp['http_code'] === 403) {
            return $this->errorResult(
                'auth_failed',
                'API Elbrus отклонил авторизацию (HTTP ' . $resp['http_code'] . '). Проверьте api_key в config/local.php.',
                false,
                $resp['http_code']
            );
        }

        if ($resp['http_code'] >= 400) {
            return $this->errorResult(
                'network_error',
                'API Elbrus вернул ошибку HTTP ' . $resp['http_code'] . '.',
                false,
                $resp['http_code']
            );
        }

        // Try JSON parsing first
        $json = json_decode($resp['body'], true);
        if (is_array($json)) {
            $parsed = $this->parseBalanceFromJson($json);
            if ($parsed !== null) {
                return $this->successResult($parsed['amount'], $parsed['currency'], 'api', $parsed['raw']);
            }
        }

        // Fallback to HTML/text pattern parsing
        $parsedHtml = self::parseBalanceFromHtml($resp['body']);
        if ($parsedHtml !== null) {
            return $this->successResult($parsedHtml['amount'], $parsedHtml['currency'], 'api', $parsedHtml['raw']);
        }

        return $this->errorResult(
            'parse_error',
            'Не удалось извлечь значение баланса из ответа API Elbrus.'
        );
    }

    /**
     * Fetch balance via standard HTTP session login to /lk/balance.
     * Immediately halts if an anti-bot / JS challenge is returned.
     *
     * @return array<string, mixed>
     */
    private function fetchViaWeb(): array
    {
        $cookieFile = @tempnam(sys_get_temp_dir(), 'elbrus_ck_');
        if ($cookieFile === false) {
            return $this->errorResult('network_error', 'Не удалось создать временный файл cookie.');
        }

        try {
            // Step 1: Request balance URL (or redirected login page)
            $step1 = $this->httpRequest('GET', $this->config['balance_url'], null, [], $cookieFile);
            if (!$step1['ok']) {
                return $this->errorResult('network_error', 'Не удалось подключиться к Elbrus: ' . $step1['error']);
            }

            $challenge = $this->detectAntiBotChallenge($step1['http_code'], $step1['body']);
            if ($challenge !== null) {
                return $this->errorResult('antibot_blocked', $challenge, true, $step1['http_code']);
            }

            // Already logged in / balance directly available
            $directParsed = self::parseBalanceFromHtml($step1['body']);
            if ($directParsed !== null) {
                return $this->successResult($directParsed['amount'], $directParsed['currency'], 'web', $directParsed['raw']);
            }

            // Step 2: Locate login form
            $formSourceUrl = $step1['effective_url'] ?: $this->config['balance_url'];
            $form = $this->extractLoginForm($step1['body'], $formSourceUrl);

            if ($form === null) {
                // Try common login page paths if /lk/balance didn't render the login form directly
                foreach (['/login', '/lk/login', '/auth/login'] as $path) {
                    $loginPageResp = $this->httpRequest('GET', $this->config['url'] . $path, null, [], $cookieFile);
                    if (!$loginPageResp['ok']) {
                        continue;
                    }
                    $loginChallenge = $this->detectAntiBotChallenge($loginPageResp['http_code'], $loginPageResp['body']);
                    if ($loginChallenge !== null) {
                        return $this->errorResult('antibot_blocked', $loginChallenge, true, $loginPageResp['http_code']);
                    }
                    $candidate = $this->extractLoginForm(
                        $loginPageResp['body'],
                        $loginPageResp['effective_url'] ?: ($this->config['url'] . $path)
                    );
                    if ($candidate !== null) {
                        $form = $candidate;
                        break;
                    }
                }
            }

            if ($form === null) {
                return $this->errorResult(
                    'parse_error',
                    'Не найдена форма входа на сайте Elbrus. Возможно, изменилась структура сайта или требуется ручной вход.',
                    false,
                    $step1['http_code']
                );
            }

            // Build standard POST payload from form hidden fields + credentials
            $postFields = $form['hidden'];
            $postFields[$form['email_field']] = $this->config['email'];
            $postFields[$form['password_field']] = $this->config['password'];

            $step2 = $this->httpRequest(
                'POST',
                $form['action'],
                http_build_query($postFields),
                ['Content-Type: application/x-www-form-urlencoded'],
                $cookieFile
            );

            if (!$step2['ok']) {
                return $this->errorResult('network_error', 'Ошибка при отправке формы входа Elbrus: ' . $step2['error']);
            }

            $challenge2 = $this->detectAntiBotChallenge($step2['http_code'], $step2['body']);
            if ($challenge2 !== null) {
                return $this->errorResult('antibot_blocked', $challenge2, true, $step2['http_code']);
            }

            $afterLoginParsed = self::parseBalanceFromHtml($step2['body']);
            if ($afterLoginParsed !== null) {
                return $this->successResult($afterLoginParsed['amount'], $afterLoginParsed['currency'], 'web', $afterLoginParsed['raw']);
            }

            // Step 3: Fetch /lk/balance with authenticated cookies
            $step3 = $this->httpRequest('GET', $this->config['balance_url'], null, [], $cookieFile);
            if (!$step3['ok']) {
                return $this->errorResult('network_error', 'Ошибка загрузки страницы баланса Elbrus: ' . $step3['error']);
            }

            $challenge3 = $this->detectAntiBotChallenge($step3['http_code'], $step3['body']);
            if ($challenge3 !== null) {
                return $this->errorResult('antibot_blocked', $challenge3, true, $step3['http_code']);
            }

            $parsed = self::parseBalanceFromHtml($step3['body']);
            if ($parsed !== null) {
                return $this->successResult($parsed['amount'], $parsed['currency'], 'web', $parsed['raw']);
            }

            // Check if still redirected back to a login form (invalid credentials)
            if ($this->extractLoginForm($step3['body'], $step3['effective_url'] ?: $this->config['balance_url']) !== null) {
                return $this->errorResult(
                    'auth_failed',
                    'Не удалось войти в кабинет Elbrus. Проверьте email и пароль в config/local.php.',
                    false,
                    $step3['http_code']
                );
            }

            return $this->errorResult(
                'parse_error',
                'Страница баланса загружена, но строка баланса (например, «Ваш баланс ... ₽») не найдена.',
                false,
                $step3['http_code']
            );
        } finally {
            if (is_file($cookieFile)) {
                @unlink($cookieFile);
            }
        }
    }

    /**
     * Detect anti-DDoS, JS proof-of-work, or CAPTCHA gates.
     * Returns an informative Russian error message if blocked, or null if clear.
     */
    public function detectAntiBotChallenge(int $httpCode, string $body): ?string
    {
        $markers = [
            'slowaes'                                     => 'JS anti-DDoS защита (slowAES)',
            'lwvddos'                                     => 'JS anti-DDoS защита (LWvddos)',
            'please turn javascript on and reload'        => 'JS-проверка браузера',
            'cf-turnstile'                                => 'Cloudflare Turnstile',
            'challenges.cloudflare.com'                   => 'Cloudflare anti-bot',
            'just a moment...'                            => 'Cloudflare anti-bot',
            'g-recaptcha'                                 => 'Google reCAPTCHA',
            'recaptcha/api.js'                            => 'Google reCAPTCHA',
            'h-captcha'                                   => 'hCaptcha',
            'hcaptcha.com'                                => 'hCaptcha',
            'altcha'                                      => 'Altcha proof-of-work',
            'verify you are human'                        => 'Проверка «Вы человек»',
            'checking your browser'                       => 'Проверка браузера anti-bot',
        ];

        $lower = strtolower($body);
        foreach ($markers as $needle => $label) {
            if (strpos($lower, $needle) !== false) {
                return sprintf(
                    'Сайт %s защищён anti-DDoS/anti-bot проверкой (%s), которая блокирует автоматический вход. '
                    . 'Для автообновления укажите официальный API (api_url) в config/local.php или откройте кабинет вручную.',
                    parse_url($this->config['url'], PHP_URL_HOST) ?: 'streaming-elbrus.su',
                    $label
                );
            }
        }

        if ($httpCode === 202 && (stripos($body, 'document.cookie') !== false || stripos($body, '<script') !== false)) {
            return sprintf(
                'Сайт %s вернул HTTP 202 с JS anti-bot проверкой, блокирующей автоматический запрос. '
                . 'Настройте официальный API (api_url) в config/local.php или проверьте баланс вручную.',
                parse_url($this->config['url'], PHP_URL_HOST) ?: 'streaming-elbrus.su'
            );
        }

        return null;
    }

    /**
     * Parse balance text from HTML or plain text (e.g. "Ваш баланс 1253.96 ₽").
     *
     * @return array{amount: float, currency: string, raw: string}|null
     */
    public static function parseBalanceFromHtml(string $html): ?array
    {
        // Strip script/style blocks first, then HTML tags
        $clean = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', $html);
        $text = html_entity_decode(strip_tags((string)$clean), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\xC2\xA0", ' ', $text); // NBSP -> space
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim((string)$text);

        $patterns = [
            // "Ваш баланс 1253.96 ₽" / "Ваш баланс: 1 253,96 руб."
            '/ваш\s+баланс\s*[:\-–]?\s*([+-]?\d[\d\s]*(?:[.,]\d{1,2})?)\s*(₽|руб\.?|RUB|€|EUR|\$|USD)?/iu',
            // Generic "Баланс: 1253.96 ₽" (requires currency symbol/code to avoid false positives)
            '/баланс\s*[:\-–]?\s*([+-]?\d[\d\s]*(?:[.,]\d{1,2})?)\s*(₽|руб\.?|RUB|€|EUR|\$|USD)/iu',
            // English fallback "Balance: 1253.96 RUB"
            '/balance\s*[:\-–]?\s*([+-]?\d[\d\s]*(?:[.,]\d{1,2})?)\s*(₽|RUB|€|EUR|\$|USD)/iu',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $numStr = preg_replace('/\s+/', '', $m[1]);
                $numStr = str_replace(',', '.', (string)$numStr);
                if (!is_numeric($numStr)) {
                    continue;
                }
                $currency = self::normalizeCurrency($m[2] ?? '₽');
                return [
                    'amount'   => round((float)$numStr, 2),
                    'currency' => $currency,
                    'raw'      => trim($m[0]),
                ];
            }
        }

        return null;
    }

    /**
     * Parse balance from a JSON API response.
     *
     * @param array<string, mixed> $json
     * @return array{amount: float, currency: string, raw: string}|null
     */
    private function parseBalanceFromJson(array $json): ?array
    {
        $candidates = [
            $json['balance'] ?? null,
            $json['amount'] ?? null,
            $json['data']['balance'] ?? null,
            $json['data']['amount'] ?? null,
            $json['result']['balance'] ?? null,
            $json['user']['balance'] ?? null,
        ];

        $currencyRaw = $json['currency']
            ?? $json['data']['currency']
            ?? $json['result']['currency']
            ?? '₽';

        foreach ($candidates as $val) {
            if (is_int($val) || is_float($val)) {
                $currency = self::normalizeCurrency((string)$currencyRaw);
                $amount = round((float)$val, 2);
                return [
                    'amount'   => $amount,
                    'currency' => $currency,
                    'raw'      => $amount . ' ' . $currency,
                ];
            }
            if (is_string($val)) {
                $normalized = str_replace([',', ' ', "\xC2\xA0"], ['.', '', ''], trim($val));
                if (is_numeric($normalized)) {
                    $currency = self::normalizeCurrency((string)$currencyRaw);
                    $amount = round((float)$normalized, 2);
                    return [
                        'amount'   => $amount,
                        'currency' => $currency,
                        'raw'      => $val,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Extract login form action, hidden fields, and credential input names from HTML.
     *
     * @return array{action: string, email_field: string, password_field: string, hidden: array<string, string>}|null
     */
    private function extractLoginForm(string $html, string $currentUrl): ?array
    {
        if (stripos($html, '<form') === false || stripos($html, 'password') === false) {
            return null;
        }

        if (!class_exists('DOMDocument')) {
            return null;
        }

        $dom = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $forms = $dom->getElementsByTagName('form');
        foreach ($forms as $form) {
            $inputs = $form->getElementsByTagName('input');
            $passwordField = null;
            $emailField = null;
            $hidden = [];

            foreach ($inputs as $input) {
                $type = strtolower((string)$input->getAttribute('type'));
                $name = trim((string)$input->getAttribute('name'));
                if ($name === '') {
                    continue;
                }

                if ($type === 'password') {
                    $passwordField = $name;
                } elseif ($type === 'hidden') {
                    $hidden[$name] = (string)$input->getAttribute('value');
                } elseif (in_array($type, ['email', 'text', ''], true) && $emailField === null) {
                    if (preg_match('/email|login|user/i', $name) || $type === 'email') {
                        $emailField = $name;
                    }
                }
            }

            if ($passwordField !== null) {
                $actionAttr = trim((string)$form->getAttribute('action'));
                $actionUrl = $this->resolveUrl($currentUrl, $actionAttr);
                return [
                    'action'         => $actionUrl,
                    'email_field'    => $emailField ?? 'email',
                    'password_field' => $passwordField,
                    'hidden'         => $hidden,
                ];
            }
        }

        return null;
    }

    /**
     * Execute a cURL HTTP request with safe timeouts and SSL verification.
     *
     * @param string              $method
     * @param string              $url
     * @param string|null         $postBody
     * @param array<int, string>  $headers
     * @param string|null         $cookieFile
     * @return array{ok: bool, http_code: int, body: string, effective_url: string, error: string}
     */
    private function httpRequest(
        string $method,
        string $url,
        ?string $postBody,
        array $headers,
        ?string $cookieFile
    ): array {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'effective_url' => $url, 'error' => 'curl_init failed'];
        }

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::REQUEST_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => self::USER_AGENT,
            CURLOPT_ENCODING       => '',
        ];

        if ($headers !== []) {
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }

        if ($cookieFile !== null) {
            $opts[CURLOPT_COOKIEJAR] = $cookieFile;
            $opts[CURLOPT_COOKIEFILE] = $cookieFile;
        }

        if (strtoupper($method) === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = (string)$postBody;
        }

        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        curl_close($ch);

        if ($errno !== 0 || $body === false) {
            return [
                'ok'            => false,
                'http_code'     => $httpCode,
                'body'          => '',
                'effective_url' => $effectiveUrl,
                'error'         => $error !== '' ? $error : ('cURL error #' . $errno),
            ];
        }

        return [
            'ok'            => true,
            'http_code'     => $httpCode,
            'body'          => (string)$body,
            'effective_url' => $effectiveUrl,
            'error'         => '',
        ];
    }

    private function resolveUrl(string $baseUrl, string $relative): string
    {
        if ($relative === '') {
            return $baseUrl;
        }
        if (preg_match('#^https?://#i', $relative)) {
            return $relative;
        }
        $parts = parse_url($baseUrl);
        $scheme = $parts['scheme'] ?? 'https';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $origin = $scheme . '://' . $host . $port;

        if ($relative[0] === '/') {
            return $origin . $relative;
        }
        $basePath = $parts['path'] ?? '/';
        $dir = rtrim(dirname($basePath), '/');
        return $origin . ($dir === '' ? '' : $dir) . '/' . $relative;
    }

    private static function normalizeCurrency(string $raw): string
    {
        $trimmed = trim($raw);
        $val = function_exists('mb_strtolower') ? mb_strtolower($trimmed, 'UTF-8') : strtolower($trimmed);
        if ($val === '' || $val === '₽' || $val === 'rub' || strpos($val, 'руб') !== false) {
            return '₽';
        }
        if ($val === '€' || $val === 'eur') {
            return '€';
        }
        if ($val === '$' || $val === 'usd') {
            return '$';
        }
        return $trimmed;
    }

    private function maskEmail(string $email): string
    {
        if ($email === '' || strpos($email, '@') === false) {
            return '';
        }
        [$local, $domain] = explode('@', $email, 2);
        $len = strlen($local);
        if ($len <= 2) {
            $masked = substr($local, 0, 1) . '***';
        } else {
            $masked = substr($local, 0, 2) . str_repeat('*', min(5, $len - 2)) . substr($local, -1);
        }
        return $masked . '@' . $domain;
    }

    private function getCacheFilePath(): string
    {
        $key = sha1($this->config['url'] . '|' . $this->config['api_url'] . '|' . $this->config['email']);
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'pnl_elbrus_balance_' . $key . '.json';
    }

    /**
     * @param array<string, mixed> $result
     */
    private function writeCache(array $result): void
    {
        if ($this->cacheTtl <= 0) {
            return;
        }
        $payload = $result;
        $payload['cached_at'] = time();
        @file_put_contents($this->getCacheFilePath(), json_encode($payload, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    /**
     * @return array<string, mixed>
     */
    private function successResult(float $amount, string $currency, string $source, string $rawText): array
    {
        return [
            'success'            => true,
            'balance'            => $amount,
            'currency'           => $currency,
            'formatted'          => number_format($amount, 2, '.', ' ') . ' ' . $currency,
            'raw_text'           => $rawText,
            'source'             => $source,
            'cached'             => false,
            'updated_at'         => date('Y-m-d H:i:s'),
            'balance_url'        => $this->config['balance_url'],
            'blocked_by_antibot' => false,
            'code'               => 'ok',
            'error'              => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function errorResult(
        string $code,
        string $message,
        bool $blockedByAntiBot = false,
        ?int $httpCode = null
    ): array {
        return [
            'success'            => false,
            'balance'            => null,
            'currency'           => '₽',
            'formatted'          => null,
            'raw_text'           => null,
            'source'             => $this->config['api_url'] !== '' ? 'api' : 'web',
            'cached'             => false,
            'updated_at'         => date('Y-m-d H:i:s'),
            'balance_url'        => $this->config['balance_url'],
            'blocked_by_antibot' => $blockedByAntiBot,
            'http_code'          => $httpCode,
            'code'               => $code,
            'error'              => $message,
        ];
    }
}
