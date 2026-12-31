<?php

// SPDX-License-Identifier: GPL-2.0-or-later

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

// auth/security.php
// Account security page: MFA status, enrollment, recovery codes and links to
// personal API tokens and the trash (10.2/10.3/10.4).
session_start_secured();
require_once('../includes/admin_guard.php');
require_once('../includes/reauth.php');
require_once('../includes/auth.php');
require_once('../includes/audit_log.php');
$asset_version = opng_asset_version();

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

$db = database_connect();
if (!$db) {
    opng_error_redirect('error_database_unavailable', '../error.php');
}

$user_id = require_authenticated_user();
$role = refresh_account_role($db) ?? 'guest';
$is_admin = $role === 'admin';
$record = mfa_user_record($db, $user_id);
if ($record === null) {
    $db->close();
    opng_error_redirect('error_auth_unavailable', '../error.php');
}
$mfa_enabled = $record['mfa_enabled'];

$form_error_key = '';
$recovery_codes = [];
$enroll_secret = null;

if (isset($_GET['cancel'])) {
    unset($_SESSION['mfa_security_enroll']);
    $db->close();
    header('Location: security.php');
    exit;
}

// The new secret stays in the session until its first code is confirmed, so a
// reload does not silently rotate the key.
$security_enrollment = $_SESSION['mfa_security_enroll'] ?? null;
if (
    !is_array($security_enrollment)
    || ($security_enrollment['user_id'] ?? null) !== $user_id
    || ($security_enrollment['session_version'] ?? null) !== (int) $_SESSION['session_version']
    || ($security_enrollment['replace'] ?? null) !== $mfa_enabled
    || !is_string($security_enrollment['secret'] ?? null)
    || !is_int($security_enrollment['expires'] ?? null)
    || $security_enrollment['expires'] < time()
) {
    unset($_SESSION['mfa_security_enroll']);
    $security_enrollment = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        opng_error_redirect('error_csrf', '../error.php');
    }
    $action = http_string_parameter($_POST, 'action', 24, false) ?? '';
    $password = http_string_parameter($_POST, 'current_password', 72, false);
    $code = http_string_parameter($_POST, 'mfa_code', 32, false) ?? '';

    if ($action === 'start_enroll') {
        if (!$is_admin) {
            $form_error_key = 'error_permission';
        } elseif (mfa_key() === null) {
            $form_error_key = 'error_mfa_key_missing';
        } else {
            // A stolen session alone must not install or replace the second
            // factor (SEC-36).
            $reauth = reauthenticate_user($db, $user_id, $password, 'security_mfa_enroll', $code);
            if ($reauth !== ReauthResult::Allowed) {
                $form_error_key = reauth_error_key($reauth);
            } else {
                $security_enrollment = [
                    'user_id' => $user_id,
                    'session_version' => (int) $_SESSION['session_version'],
                    'replace' => $mfa_enabled,
                    'secret' => mfa_generate_secret(),
                    'expires' => time() + OPNG_MFA_ENROLL_TTL,
                ];
                $_SESSION['mfa_security_enroll'] = $security_enrollment;
            }
        }
    } elseif ($action === 'confirm_enroll') {
        $step = $security_enrollment === null ? null : mfa_totp_step($security_enrollment['secret'], $code);
        if (!$is_admin) {
            $form_error_key = 'error_permission';
        } elseif ($security_enrollment === null || $step === null) {
            $form_error_key = 'error_mfa_code';
        } else {
            $recovery_codes = mfa_generate_recovery_codes();
            $enabled = mfa_enable_for_user(
                $db,
                $user_id,
                $security_enrollment['session_version'],
                $security_enrollment['secret'],
                $step,
                $recovery_codes,
                $security_enrollment['replace']
            );
            audit_log_record(
                $db,
                $user_id,
                $enabled ? 'auth.mfa_enrolled' : 'auth.mfa_enroll_failed',
                ''
            );
            unset($_SESSION['mfa_security_enroll']);
            if (!$enabled) {
                $recovery_codes = [];
                $form_error_key = 'error_mfa_unavailable';
            } else {
                $_SESSION['session_version'] = $security_enrollment['session_version'] + 1;
                $mfa_enabled = true;
            }
            $security_enrollment = null;
        }
    } elseif ($action === 'regenerate') {
        if (!$mfa_enabled) {
            $form_error_key = 'error_mfa_code';
        } else {
            $reauth = reauthenticate_user($db, $user_id, $password, 'security_mfa_recovery', $code);
            if ($reauth !== ReauthResult::Allowed) {
                $form_error_key = reauth_error_key($reauth);
            } else {
                $recovery_codes = mfa_generate_recovery_codes();
                if (mfa_replace_recovery_codes($db, $user_id, $recovery_codes)) {
                    audit_log_record($db, $user_id, 'auth.mfa_recovery_regenerated', '');
                } else {
                    $recovery_codes = [];
                    $form_error_key = 'error_mfa_unavailable';
                }
            }
        }
    }
}

if ($security_enrollment !== null) {
    $enroll_secret = $security_enrollment['secret'];
}

$db->close();

if ($form_error_key !== '') {
    http_response_code(opng_error_status($form_error_key));
}

$lang_attr = 'en';
$page_title = 'Account security';
$page_title_i18n = 'security_title';
$base = '../';
require(__DIR__ . '/../includes/layout_header.php');
?>
    <section class="auth-page security-page">
        <h1 data-i18n="security_title">Account security</h1>

        <?php if ($form_error_key !== ''): ?>
        <p class="form-error" id="form-error" role="alert" data-i18n="<?php echo htmlspecialchars($form_error_key, ENT_QUOTES, 'UTF-8'); ?>">
            <?php echo htmlspecialchars(opng_error_text($form_error_key), ENT_QUOTES, 'UTF-8'); ?>
        </p>
        <?php endif; ?>

        <?php if ($recovery_codes !== []): ?>
        <section class="box" aria-labelledby="recovery-title">
            <h2 id="recovery-title" data-i18n="mfa_recovery_title">Recovery codes</h2>
            <p role="status" data-i18n="mfa_recovery_notice">Store these one-time codes somewhere safe. Each code works once and they will not be shown again.</p>
            <ul class="recovery-code-list">
                <?php foreach ($recovery_codes as $recovery_code): ?>
                <li><code><?php echo htmlspecialchars($recovery_code, ENT_QUOTES, 'UTF-8'); ?></code></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endif; ?>

        <section class="box" aria-labelledby="mfa-title">
            <h2 id="mfa-title" data-i18n="mfa_section_title">Two-factor authentication</h2>
            <?php if (!$is_admin): ?>
                <p data-i18n="mfa_admin_only">Two-factor authentication is available for administrator accounts.</p>
            <?php elseif ($enroll_secret !== null): ?>
                <p data-i18n="mfa_enroll_intro">Scan the QR code with your authenticator app. If you cannot scan it, open the manual setup and enter the secret key. Then enter the six-digit code shown by the app.</p>
                <div class="mfa-qr" id="mfa-qr"
                     data-otpauth="<?php echo htmlspecialchars(mfa_otpauth_uri($enroll_secret, $record['username']), ENT_QUOTES, 'UTF-8'); ?>"
                     data-label="<?php echo htmlspecialchars(opng_t('mfa_qr_label', 'QR code for authenticator setup'), ENT_QUOTES, 'UTF-8'); ?>"></div>
                <details class="mfa-manual">
                    <summary data-i18n="mfa_manual_summary">Can't scan the QR code?</summary>
                    <dl class="mfa-secret">
                        <div><dt data-i18n="mfa_secret_label">Secret key:</dt><dd><code class="mfa-secret-key"><?php echo htmlspecialchars($enroll_secret, ENT_QUOTES, 'UTF-8'); ?></code></dd></div>
                        <div><dt data-i18n="mfa_uri_label">Setup URI:</dt><dd><code class="mfa-uri"><?php echo htmlspecialchars(mfa_otpauth_uri($enroll_secret, $record['username']), ENT_QUOTES, 'UTF-8'); ?></code></dd></div>
                    </dl>
                </details>
                <form method="post" class="auth-form">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="confirm_enroll">
                    <p>
                        <label for="enroll_code" data-i18n="mfa_code">Authentication code:</label>
                        <input id="enroll_code" type="text" name="mfa_code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" required autofocus>
                    </p>
                    <button type="submit" data-i18n="mfa_activate">Activate</button>
                </form>
                <p><a href="security.php?cancel=1" data-i18n="cancel">Cancel</a></p>
            <?php elseif ($mfa_enabled): ?>
                <p role="status" data-i18n="mfa_status_enabled">Two-factor authentication is enabled for this account.</p>
                <h3 data-i18n="mfa_regenerate">Generate new recovery codes</h3>
                <form method="post" class="auth-form" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="regenerate">
                    <p>
                        <label for="regen_password" data-i18n="reauth_password">Current password:</label>
                        <input id="regen_password" type="password" name="current_password" maxlength="72" autocomplete="current-password" required>
                    </p>
                    <p>
                        <label for="regen_code" data-i18n="mfa_code">Authentication code:</label>
                        <input id="regen_code" type="text" name="mfa_code" maxlength="32" inputmode="numeric" autocomplete="one-time-code" required>
                    </p>
                    <button type="submit" data-i18n="mfa_regenerate">Generate new recovery codes</button>
                </form>
                <h3 data-i18n="mfa_replace_title">Use another device</h3>
                <p class="form-help" data-i18n="mfa_replace_help">Set up the authenticator app again, for example on a new phone. The current one keeps working until you confirm the new one. The recovery codes are replaced too.</p>
                <form method="post" class="auth-form" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="start_enroll">
                    <p>
                        <label for="replace_password" data-i18n="reauth_password">Current password:</label>
                        <input id="replace_password" type="password" name="current_password" maxlength="72" autocomplete="current-password" required>
                    </p>
                    <p>
                        <label for="replace_code" data-i18n="mfa_code">Authentication code:</label>
                        <input id="replace_code" type="text" name="mfa_code" maxlength="32" inputmode="numeric" autocomplete="one-time-code" required>
                    </p>
                    <button type="submit" data-i18n="mfa_continue">Continue</button>
                </form>
            <?php else: ?>
                <p data-i18n="mfa_status_disabled">Two-factor authentication is not enabled for this account.</p>
                <form method="post" class="auth-form" autocomplete="off">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="action" value="start_enroll">
                    <p>
                        <label for="enable_password" data-i18n="reauth_password">Current password:</label>
                        <input id="enable_password" type="password" name="current_password" maxlength="72" autocomplete="current-password" required>
                    </p>
                    <button type="submit" data-i18n="mfa_enable">Enable two-factor authentication</button>
                </form>
            <?php endif; ?>
        </section>

        <section class="box" aria-labelledby="account-tools-title">
            <h2 id="account-tools-title" data-i18n="account_tools">Account tools</h2>
            <ul class="account-tools-list">
                <li><a href="tokens.php" data-i18n="api_tokens_title">API tokens</a></li>
                <li><a href="trash.php" data-i18n="trash_title">Trash</a></li>
                <li><a href="change_password.php" data-i18n="change_password">Change password</a></li>
            </ul>
        </section>
    </section>
<?php if ($enroll_secret !== null): ?>
<script src="../assets/vendor/qrcode-generator.min.js?v=<?php echo $asset_version; ?>" defer></script>
<script src="../assets/js/mfa-qr.js?v=<?php echo $asset_version; ?>" defer></script>
<?php endif; ?>
<?php require(__DIR__ . '/../includes/layout_footer.php'); ?>
