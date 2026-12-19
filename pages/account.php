<?php
require_once __DIR__ . '/../includes/auth.php';
requireAuth();
require_once __DIR__ . '/../includes/i18n.php';

$error = '';
$success = '';
$user = null;

$csrfToken = $security->generateCsrfToken();

try {
    $stmt = $conn->prepare('SELECT id, username, password FROM users WHERE id = ? LIMIT 1');
    $stmt->execute([(int) ($_SESSION['user_id'] ?? 0)]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log('Account DB error: ' . $e->getMessage());
    $error = (string) t('account_db_error');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedCsrf = (string) ($_POST['csrf_token'] ?? '');
    if (!$security->verifyCsrfToken($submittedCsrf)) {
        $error = (string) t('invalid_csrf_token');
    } else {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');

        if (!$user) {
            $error = (string) t('account_user_not_found');
        } elseif ($new === '' || strlen($new) < 8) {
            $error = (string) t('account_password_short');
        } elseif ($new !== $confirm) {
            $error = (string) t('account_passwords_mismatch');
        } else {
            if (!password_verify($current, (string) ($user['password'] ?? ''))) {
                $error = (string) t('account_current_wrong');
            } else {
                try {
                    $hash = password_hash($new, PASSWORD_DEFAULT);
                    $upd = $conn->prepare('UPDATE users SET password = ?, password_changed_at = NOW() WHERE id = ?');
                    $upd->execute([$hash, (int) $user['id']]);
                    $success = (string) t('account_success');
                    $security->logSecurityEvent(
                        'password_changed',
                        $security->getClientIp(),
                        $user['username'],
                        'Password successfully changed',
                        'medium'
                    );
                } catch (PDOException $e) {
                    error_log('Password update error: ' . $e->getMessage());
                    $error = (string) t('account_update_error');
                }
            }
        }
    }
}

include __DIR__ . '/../includes/header.php';
?>

<style>
    .iptv-account-page .bento-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top-color: var(--border-glass-top, rgba(148, 185, 200, 0.18));
        border-radius: 16px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-account-page .bento-glass-card .card-header {
        background: rgba(8, 16, 25, 0.56);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px 16px 0 0;
        padding: 16px 20px;
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-account-page .bento-glass-card.gold-accent {
        border-color: rgba(212, 175, 106, 0.34);
        background: linear-gradient(145deg, rgba(28, 36, 48, 0.78), rgba(16, 29, 43, 0.74));
    }
    .iptv-account-page .bento-glass-card.teal-accent {
        border-color: rgba(45, 212, 191, 0.32);
    }
    .iptv-account-page .bento-hero-title {
        color: var(--text-primary, #F8FAFC);
        font-weight: 700;
        letter-spacing: -0.02em;
    }
    .iptv-account-page .bento-hero-title span {
        color: var(--accent-gold-light, #E7C98A);
    }
    .iptv-account-page .bento-sub {
        color: var(--text-secondary, #94A3B8);
    }
    .iptv-account-page .form-label {
        color: var(--text-secondary, #94A3B8);
        font-size: 13px;
        font-weight: 500;
    }
    .iptv-account-page .form-control {
        background: var(--bg-input, rgba(8, 16, 26, 0.80));
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: var(--text-primary, #F8FAFC);
        border-radius: 11px;
        color-scheme: dark;
    }
    .iptv-account-page .form-control:focus {
        border-color: var(--accent-teal, #2DD4BF);
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        background: rgba(8, 16, 26, 0.94);
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-account-page .btn-teal-cta {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        border: 1px solid rgba(94, 234, 212, 0.45);
        color: #042126;
        font-weight: 700;
        border-radius: 11px;
        padding: 10px 20px;
    }
    .iptv-account-page .btn-teal-cta:hover {
        color: #042126;
        filter: brightness(1.06);
    }
    .iptv-account-page .btn-gold-outline {
        background: rgba(212, 175, 106, 0.14);
        border: 1px solid rgba(212, 175, 106, 0.44);
        color: var(--accent-gold-light, #E7C98A);
        font-weight: 600;
        border-radius: 11px;
        padding: 10px 18px;
    }
    .iptv-account-page .btn-gold-outline:hover {
        background: rgba(212, 175, 106, 0.24);
        color: var(--text-primary, #F8FAFC);
    }
</style>

<div class="p-4 iptv-account-page">
    <div class="welcome mb-4">
        <div class="content rounded-3 p-3 bento-glass-card">
            <h1 class="fs-3 bento-hero-title mb-1"><?= htmlspecialchars((string) t('account_title'), ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="mb-0 bento-sub"><?= htmlspecialchars((string) t('account_subtitle'), ENT_QUOTES, 'UTF-8') ?> <strong style="color: var(--accent-gold-light, #E7C98A);"><?= htmlspecialchars((string) ($user['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong></p>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="alert alert-success alert-dismissible fade show">
            <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="card bento-glass-card">
        <div class="card-header">
            <h5 class="mb-0"><i class="uil-lock-alt me-2" style="color: var(--accent-teal, #2DD4BF);"></i><?= htmlspecialchars((string) t('account_change_password'), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body">
            <form method="POST" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="col-12 col-md-6">
                    <label class="form-label"><?= htmlspecialchars((string) t('account_current_password'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="password" name="current_password" class="form-control" required autocomplete="current-password">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label"><?= htmlspecialchars((string) t('account_new_password'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="password" name="new_password" class="form-control" required minlength="8" autocomplete="new-password">
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label"><?= htmlspecialchars((string) t('account_confirm_password'), ENT_QUOTES, 'UTF-8') ?></label>
                    <input type="password" name="confirm_password" class="form-control" required minlength="8" autocomplete="new-password">
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-teal-cta"><?= htmlspecialchars((string) t('account_update_btn'), ENT_QUOTES, 'UTF-8') ?></button>
                </div>
            </form>
        </div>
    </div>

    <div class="card bento-glass-card gold-accent mt-4">
        <div class="card-header">
            <h5 class="mb-0"><i class="uil-database me-2" style="color: var(--accent-gold-light, #E7C98A);"></i><?= htmlspecialchars((string) (t('db_backup_title') ?? 'Резервное копирование'), ENT_QUOTES, 'UTF-8') ?></h5>
        </div>
        <div class="card-body">
            <p class="bento-sub mb-3"><?= htmlspecialchars((string) (t('db_backup_desc') ?? 'Скачать актуальную копию базы данных (.sql)'), ENT_QUOTES, 'UTF-8') ?></p>
            <form method="POST" action="../api/download_backup.php" style="display:inline;">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <button type="submit" class="btn btn-gold-outline">
                    <i class="uil-download-alt me-1"></i> <?= htmlspecialchars((string) (t('download_db_backup') ?? 'Скачать бэкап базы'), ENT_QUOTES, 'UTF-8') ?>
                </button>
            </form>
        </div>
    </div>

    <div class="card bento-glass-card teal-accent mt-4" id="webauthnRegisterContainer" style="display: none;">
        <div class="card-header">
            <h5 class="mb-0"><i class="uil-shield-check me-2" style="color: var(--accent-teal, #2DD4BF);"></i>Face ID / Fingerprint</h5>
        </div>
        <div class="card-body">
            <p class="bento-sub">Вы можете использовать Face ID или отпечаток пальца для быстрого входа без пароля.</p>
            <button type="button" class="btn btn-teal-cta" id="btnRegisterWebAuthn">Зарегистрировать устройство</button>
        </div>
    </div>
</div>

<script>
    const accountCsrfToken = <?= json_encode($csrfToken, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function base64urlToBuffer(base64url) {
        const padding = '='.repeat((4 - base64url.length % 4) % 4);
        const base64 = (base64url + padding).replace(/-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);
        for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray.buffer;
    }

    function bufferToBase64url(buffer) {
        const bytes = new Uint8Array(buffer);
        let str = '';
        for (let i = 0; i < bytes.byteLength; i++) {
            str += String.fromCharCode(bytes[i]);
        }
        return window.btoa(str).replace(/\+/g, '-').replace(/\//g, '_').replace(/=/g, '');
    }

    if (window.PublicKeyCredential) {
        PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().then(function(available) {
            if (available) {
                document.getElementById('webauthnRegisterContainer').style.display = 'block';
            }
        });
    }

    document.getElementById('btnRegisterWebAuthn').addEventListener('click', async function() {
        try {
            const getArgsResp = await fetch('../api/webauthn_register.php?action=getArgs');
            const getArgs = await getArgsResp.json();

            if (!getArgs.publicKey) {
                alert('Registration failed: ' + (getArgs.msg || 'Invalid server response'));
                return;
            }

            getArgs.publicKey.challenge = base64urlToBuffer(getArgs.publicKey.challenge);
            getArgs.publicKey.user.id = base64urlToBuffer(getArgs.publicKey.user.id);
            if (getArgs.publicKey.excludeCredentials) {
                for (let i = 0; i < getArgs.publicKey.excludeCredentials.length; i++) {
                    getArgs.publicKey.excludeCredentials[i].id = base64urlToBuffer(getArgs.publicKey.excludeCredentials[i].id);
                }
            }

            const cred = await navigator.credentials.create(getArgs);

            const formData = new FormData();
            formData.append('csrf_token', accountCsrfToken);
            formData.append('clientDataJSON', bufferToBase64url(cred.response.clientDataJSON));
            formData.append('attestationObject', bufferToBase64url(cred.response.attestationObject));

            const processResp = await fetch('../api/webauthn_register.php?action=process', {
                method: 'POST',
                headers: { 'X-CSRF-Token': accountCsrfToken },
                body: formData
            });
            const processData = await processResp.json();

            if (processData.success) {
                localStorage.setItem('faceid_enabled', '1');
                alert('Face ID / Fingerprint registered successfully!');
            } else {
                alert('Registration failed: ' + (processData.msg || 'Unknown error'));
            }
        } catch (err) {
            console.error(err);
            if (err && err.name !== 'NotAllowedError') {
                alert('Face ID / Fingerprint registration failed.');
            }
        }
    });
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
