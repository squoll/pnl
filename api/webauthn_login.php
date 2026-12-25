<?php
// Require library FIRST so session can unserialize ByteBuffer objects if any exist
require_once __DIR__ . '/../includes/webauthn_lib/WebAuthn-master/src/WebAuthn.php';

if (session_status() === PHP_SESSION_NONE) {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/security.php';

header('Content-Type: application/json; charset=utf-8');

$security = new Security($conn);
$client_ip = $security->getClientIp();

if ($security->isIpBlocked($client_ip)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'msg' => 'IP blocked'], JSON_UNESCAPED_UNICODE);
    exit();
}

$rpId = explode(':', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'))[0];
$WebAuthn = new \lbuchs\WebAuthn\WebAuthn(
    'IPTV Dashboard',
    $rpId,
    ['android-key', 'android-safetynet', 'apple', 'fido-u2f', 'none', 'packed', 'tpm'],
    true
);

$action = (string) ($_GET['action'] ?? '');

if ($action === 'getArgs') {
    try {
        $stmt = $conn->query("SELECT credential_id FROM webauthn_credentials");
        $credentials = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $allowedCredentials = [];
        foreach ($credentials as $credId) {
            $decoded = base64_decode((string) $credId, true);
            if ($decoded !== false) {
                $allowedCredentials[] = $decoded;
            }
        }

        $getArgs = $WebAuthn->getGetArgs(
            $allowedCredentials,
            20,
            true,
            true,
            true,
            true,
            true,
            'preferred'
        );

        $_SESSION['webauthn_challenge'] = base64_encode($WebAuthn->getChallenge()->getBinaryString());
        echo json_encode($getArgs);
    } catch (\Throwable $ex) {
        error_log('WebAuthn getGetArgs error: ' . $ex->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'msg' => 'Ошибка подготовки входа по ключу'], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

if ($action === 'process') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'msg' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $csrfToken = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!$security->verifyCsrfToken($csrfToken)) {
        http_response_code(403);
        $security->logSecurityEvent('csrf_attack', $client_ip, null, 'Invalid CSRF token on WebAuthn login', 'high');
        echo json_encode(['success' => false, 'msg' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $clientDataJSON = base64_decode(strtr((string) ($_POST['clientDataJSON'] ?? ''), '-_', '+/'));
    $authenticatorData = base64_decode(strtr((string) ($_POST['authenticatorData'] ?? ''), '-_', '+/'));
    $signature = base64_decode(strtr((string) ($_POST['signature'] ?? ''), '-_', '+/'));
    $id = base64_decode(strtr((string) ($_POST['id'] ?? ''), '-_', '+/'));

    $challengeB64 = (string) ($_SESSION['webauthn_challenge'] ?? '');
    if ($challengeB64 === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'msg' => 'Сессия проверки устарела. Попробуйте снова.'], JSON_UNESCAPED_UNICODE);
        exit();
    }
    unset($_SESSION['webauthn_challenge']);

    $credIdBase64 = base64_encode($id);

    try {
        $challenge = new \lbuchs\WebAuthn\Binary\ByteBuffer(base64_decode($challengeB64));
        $stmt = $conn->prepare("SELECT * FROM webauthn_credentials WHERE credential_id = ? LIMIT 1");
        $stmt->execute([$credIdBase64]);
        $cred = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$cred) {
            throw new Exception('Credential not found');
        }

        $WebAuthn->processGet(
            $clientDataJSON,
            $authenticatorData,
            $signature,
            $cred['public_key'],
            $challenge,
            null,
            false,
            true
        );

        $stmt = $conn->prepare("SELECT * FROM users WHERE id = ? LIMIT 1");
        $stmt->execute([(int) $cred['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            throw new Exception('User not found');
        }

        $security->logLoginAttempt($client_ip, $user['username'], true);
        $security->logSecurityEvent('login_success', $client_ip, $user['username'], 'WebAuthn login success', 'low');

        session_regenerate_id(true);
        $_SESSION['admin_logged_in'] = true;
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['login_time'] = time();
        $_SESSION['last_activity'] = time();
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['session_id'] = session_id();
        $_SESSION['session_ip'] = $client_ip;
        $_SESSION['session_ua'] = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $_SESSION['session_created'] = time();

        $rememberMe = !empty($_POST['remember_me']) && $_POST['remember_me'] !== '0';
        $_SESSION['remember_me'] = $rememberMe;
        if ($rememberMe) {
            $security->createRememberToken((int) $user['id']);
        } else {
            $security->clearRememberToken();
        }

        echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $ex) {
        error_log('WebAuthn login error: ' . $ex->getMessage());
        http_response_code(401);
        echo json_encode(['success' => false, 'msg' => 'Ошибка входа по ключу безопасности'], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

http_response_code(400);
echo json_encode(['success' => false, 'msg' => 'Invalid action'], JSON_UNESCAPED_UNICODE);
