<?php
// Require library FIRST so session can unserialize ByteBuffer objects if any exist
require_once __DIR__ . '/../includes/webauthn_lib/WebAuthn-master/src/WebAuthn.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

header('Content-Type: application/json; charset=utf-8');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'msg' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit();
}

$user = getCurrentUser();
if (!$user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'msg' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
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
        $createArgs = $WebAuthn->getCreateArgs(
            (string) $user['id'],
            (string) $user['username'],
            (string) $user['username'],
            20,
            false,
            'preferred'
        );

        $_SESSION['webauthn_challenge'] = base64_encode($WebAuthn->getChallenge()->getBinaryString());
        echo json_encode($createArgs);
    } catch (\Throwable $ex) {
        error_log('WebAuthn getCreateArgs error: ' . $ex->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'msg' => 'Ошибка подготовки ключа безопасности'], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

if ($action === 'process') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'msg' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    // Обязательная fail-closed CSRF проверка
    $csrfToken = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!$security->verifyCsrfToken($csrfToken)) {
        http_response_code(403);
        $security->logSecurityEvent('csrf_attack', $security->getClientIp(), $user['username'] ?? null, 'Invalid CSRF token on WebAuthn register', 'high');
        echo json_encode(['success' => false, 'msg' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
        exit();
    }

    $clientDataJSON = base64_decode(strtr((string) ($_POST['clientDataJSON'] ?? ''), '-_', '+/'));
    $attestationObject = base64_decode(strtr((string) ($_POST['attestationObject'] ?? ''), '-_', '+/'));

    $challengeB64 = (string) ($_SESSION['webauthn_challenge'] ?? '');
    if ($challengeB64 === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'msg' => 'Сессия проверки устарела. Попробуйте снова.'], JSON_UNESCAPED_UNICODE);
        exit();
    }
    unset($_SESSION['webauthn_challenge']);

    try {
        $challenge = new \lbuchs\WebAuthn\Binary\ByteBuffer(base64_decode($challengeB64));
        $data = $WebAuthn->processCreate($clientDataJSON, $attestationObject, $challenge, false, true, false);

        $credentialId = base64_encode($data->credentialId);
        $publicKey = $data->credentialPublicKey;

        $conn->exec("CREATE TABLE IF NOT EXISTS webauthn_credentials (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            credential_id VARCHAR(255) NOT NULL,
            public_key TEXT NOT NULL,
            user_handle VARCHAR(255) DEFAULT NULL,
            sign_count INT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_user_id (user_id),
            INDEX idx_cred_id (credential_id(191)),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $stmt = $conn->prepare("INSERT INTO webauthn_credentials (user_id, credential_id, public_key) VALUES (?, ?, ?)");
        $stmt->execute([(int) $user['id'], $credentialId, $publicKey]);

        $security->logSecurityEvent('webauthn_registered', $security->getClientIp(), $user['username'] ?? null, 'WebAuthn device registered', 'low');

        echo json_encode(['success' => true], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $ex) {
        error_log('WebAuthn register error: ' . $ex->getMessage());
        http_response_code(400);
        echo json_encode(['success' => false, 'msg' => 'Ошибка регистрации ключа безопасности'], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

http_response_code(400);
echo json_encode(['success' => false, 'msg' => 'Invalid action'], JSON_UNESCAPED_UNICODE);
