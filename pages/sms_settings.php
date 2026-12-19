<?php
require_once __DIR__ . '/../includes/auth.php';
requireAuth();
require_once __DIR__ . '/../includes/i18n.php';

$template_file = __DIR__ . '/../config/sms_template.txt';
$csrfToken = $security->generateCsrfToken();
$error = null;
$success = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_template'])) {
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    if (!$security->verifyCsrfToken($csrf)) {
        $error = (string) t('invalid_csrf_token');
    } else {
        $template = trim((string) ($_POST['sms_template'] ?? ''));
        if (strlen($template) > 2000) {
            $error = 'Шаблон SMS слишком длинный (максимум 2000 символов).';
        } else {
            if (@file_put_contents($template_file, $template) !== false) {
                $success = (string) t('sms_saved_success');
            } else {
                $error = 'Не удалось сохранить файл шаблона SMS. Проверьте права на запись.';
            }
        }
    }
}

$default_template = (string) t('sms_default_template');
$loaded = is_file($template_file) ? @file_get_contents($template_file) : false;
$current_template = ($loaded !== false) ? $loaded : $default_template;

include __DIR__ . '/../includes/header.php';
?>

<style>
    .iptv-sms-page .bento-glass-card {
        background: var(--bg-card, rgba(16, 29, 43, 0.72));
        backdrop-filter: blur(16px);
        -webkit-backdrop-filter: blur(16px);
        border: 1px solid var(--border-glass, rgba(255, 255, 255, 0.10));
        border-top-color: var(--border-glass-top, rgba(148, 185, 200, 0.18));
        border-radius: 16px;
        box-shadow: 0 10px 28px rgba(0, 0, 0, 0.36);
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-sms-page .bento-glass-card .card-header {
        background: rgba(8, 16, 25, 0.56);
        border-bottom: 1px solid rgba(255, 255, 255, 0.08);
        border-radius: 16px 16px 0 0;
        padding: 15px 20px;
    }
    .iptv-sms-page .form-control {
        background: var(--bg-input, rgba(8, 16, 26, 0.80));
        border: 1px solid rgba(255, 255, 255, 0.12);
        color: var(--text-primary, #F8FAFC);
        border-radius: 12px;
        color-scheme: dark;
    }
    .iptv-sms-page .form-control:focus {
        border-color: var(--accent-teal, #2DD4BF);
        box-shadow: 0 0 0 3px rgba(45, 212, 191, 0.18);
        background: rgba(8, 16, 26, 0.94);
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-sms-page .var-tag {
        background: rgba(45, 212, 191, 0.12);
        border: 1px solid rgba(45, 212, 191, 0.34);
        color: var(--text-primary, #F8FAFC);
        border-radius: 9999px;
        padding: 5px 12px;
    }
    .iptv-sms-page .var-tag:hover {
        background: rgba(45, 212, 191, 0.24);
        border-color: rgba(94, 234, 212, 0.56);
        color: var(--text-primary, #F8FAFC);
    }
    .iptv-sms-page .var-tag code {
        color: var(--accent-gold-light, #E7C98A);
        background: transparent;
    }
    .iptv-sms-page .btn-teal-cta {
        background: linear-gradient(135deg, #14B8A6 0%, #2DD4BF 100%);
        border: 1px solid rgba(94, 234, 212, 0.45);
        color: #042126;
        font-weight: 700;
        border-radius: 11px;
        padding: 11px 20px;
    }
    .iptv-sms-page .btn-teal-cta:hover {
        color: #042126;
        filter: brightness(1.06);
    }
    .iptv-sms-page hr {
        border-color: rgba(255, 255, 255, 0.10);
        opacity: 1;
    }
</style>

<section class="p-4 iptv-sms-page">
    <div class="welcome mb-4">
        <div class="content rounded-3 p-3 bento-glass-card">
            <h1 class="fs-3 mb-1" style="font-weight: 700;"><?= htmlspecialchars((string) t('sms_settings_title'), ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="mb-0" style="color: var(--text-secondary, #94A3B8);"><?= htmlspecialchars((string) t('sms_settings_subtitle'), ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </div>

    <?php if ($error !== null): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($success !== null): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="card bento-glass-card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="uil-comment-alt-lines me-2" style="color: var(--accent-teal, #2DD4BF);"></i><?= htmlspecialchars((string) t('sms_template_card'), ENT_QUOTES, 'UTF-8') ?></h5>
                </div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <div class="mb-3">
                            <label class="form-label" style="color: var(--text-secondary, #94A3B8);"><?= htmlspecialchars((string) t('sms_template_label'), ENT_QUOTES, 'UTF-8') ?></label>
                            <textarea name="sms_template" id="sms_template" class="form-control" rows="6" maxlength="2000" required><?= htmlspecialchars($current_template, ENT_QUOTES, 'UTF-8') ?></textarea>
                            <div class="form-text mt-2" style="color: var(--text-secondary, #94A3B8);">
                                <?= htmlspecialchars((string) t('available_variables'), ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars((string) (t('click_to_insert') ?? 'нажмите для вставки'), ENT_QUOTES, 'UTF-8') ?>):
                                <div class="mt-2 d-flex flex-wrap gap-2">
                                    <button type="button" class="btn btn-sm var-tag" data-tag="{NAME}"><code>{NAME}</code> — <?= htmlspecialchars((string) t('var_name'), ENT_QUOTES, 'UTF-8') ?></button>
                                    <button type="button" class="btn btn-sm var-tag" data-tag="{PHONE}"><code>{PHONE}</code> — <?= htmlspecialchars((string) t('var_phone'), ENT_QUOTES, 'UTF-8') ?></button>
                                    <button type="button" class="btn btn-sm var-tag" data-tag="{DAYS}"><code>{DAYS}</code> — <?= htmlspecialchars((string) t('var_days'), ENT_QUOTES, 'UTF-8') ?></button>
                                </div>
                            </div>
                        </div>
                        <button type="submit" name="save_template" class="btn btn-teal-cta w-100"><?= htmlspecialchars((string) t('save_template'), ENT_QUOTES, 'UTF-8') ?></button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card bento-glass-card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="uil-info-circle me-2" style="color: var(--accent-gold-light, #E7C98A);"></i><?= htmlspecialchars((string) t('info'), ENT_QUOTES, 'UTF-8') ?></h5>
                </div>
                <div class="card-body" style="color: var(--text-secondary, #94A3B8);">
                    <h6 style="color: var(--text-primary, #F8FAFC);"><?= htmlspecialchars((string) t('sms_how_it_works'), ENT_QUOTES, 'UTF-8') ?></h6>
                    <p class="small">
                        <strong style="color: var(--accent-teal, #2DD4BF);"><?= htmlspecialchars((string) t('sms_android_title'), ENT_QUOTES, 'UTF-8') ?>:</strong> <?= htmlspecialchars((string) t('sms_android_hint'), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <p class="small">
                        <strong style="color: var(--accent-gold-light, #E7C98A);"><?= htmlspecialchars((string) t('sms_pc_title'), ENT_QUOTES, 'UTF-8') ?>:</strong> <?= htmlspecialchars((string) t('sms_pc_hint'), ENT_QUOTES, 'UTF-8') ?>
                    </p>
                    <hr>
                    <h6 style="color: var(--text-primary, #F8FAFC);"><?= htmlspecialchars((string) t('sms_button_visible'), ENT_QUOTES, 'UTF-8') ?></h6>
                    <ul class="small mb-0">
                        <li><?= htmlspecialchars((string) t('sms_rule_1'), ENT_QUOTES, 'UTF-8') ?></li>
                        <li><?= htmlspecialchars((string) t('sms_rule_2'), ENT_QUOTES, 'UTF-8') ?></li>
                        <li><?= htmlspecialchars((string) t('sms_rule_3'), ENT_QUOTES, 'UTF-8') ?></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
document.querySelectorAll('.var-tag').forEach(function(btn) {
    btn.addEventListener('click', function() {
        const tag = this.dataset.tag || '';
        const textarea = document.getElementById('sms_template');
        if (!textarea) return;
        const start = textarea.selectionStart;
        const end = textarea.selectionEnd;
        const text = textarea.value;
        textarea.value = text.substring(0, start) + tag + text.substring(end);
        textarea.focus();
        textarea.selectionStart = textarea.selectionEnd = start + tag.length;
    });
});
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>
