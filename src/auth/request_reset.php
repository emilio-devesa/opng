<?php

require_once __DIR__ . '/../bootstrap.php';
session_start_secured();
require("../includes/ratelimit.php");
require_once("../includes/password_reset.php");
require_once("../includes/mail_templates.php");
require_once("../includes/captcha.php");
require_once("../includes/audit_log.php");
$asset_version = opng_asset_version();
$service_unavailable_message = opng_error_text('error_service_unavailable');

if (!in_array($_SERVER["REQUEST_METHOD"], ["GET", "POST"], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

$message = "";
$reset_link = null;
$pending_mail = null;
$response_status = 200;
$simulation_enabled = password_reset_simulation_enabled();
$reset_available = password_reset_available();
$posted_email = http_string_parameter($_POST, 'email', 100) ?? '';

if (!$reset_available) {
    $message = "Password resets are unavailable for this installation. Please contact the administrator.";
} elseif ($_SERVER["REQUEST_METHOD"] === "POST") {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        $message = "The request could not be validated. Please reload the page and try again.";
    } elseif (
        ($email = http_string_parameter($_POST, 'email', 100)) === null
        || ($captcha_answer = http_string_parameter($_POST, 'captcha_answer', 5)) === null
    ) {
        $message = "Please enter a valid email address and CAPTCHA.";
    } else {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $message = "Please enter a valid email address.";
        } else {
            $message = "If an account exists for this address, a reset link has been sent.";
            $db = database_connect();

            if (!$db) {
                $message = "The password reset service is temporarily unavailable.";
            } else {
                // The address budget is recorded before the CAPTCHA, so a wrong
                // answer consumes it (SEC-19). The account budget is recorded
                // after a solved CAPTCHA: otherwise anybody could block the
                // recovery of somebody else's account for free (SEC-39).
                $limit = rate_limit_hit($db, 'reset_ip', rate_limit_client(), 5, 3600);
                $captcha_ok = $limit === RateLimitResult::Allowed && captcha_validate($captcha_answer);
                if ($captcha_ok) {
                    $limit = rate_limit_hit($db, 'reset_account', strtolower($email), 5, 3600);
                }

                if ($limit === RateLimitResult::Unavailable) {
                    $message = $service_unavailable_message;
                    $response_status = 503;
                } elseif ($limit === RateLimitResult::Limited) {
                    $message = "If an account exists for this address, a reset link has been sent.";
                } elseif (!$captcha_ok) {
                    $message = "Incorrect CAPTCHA. Please try again.";
                } else {
                    audit_log_record($db, null, 'auth.reset_requested', audit_log_email_target($email));
                    $stmt = null;
                    $update = null;
                    try {
                        $stmt = $db->prepare("SELECT id, email FROM users WHERE email = ?");
                        $stmt->bind_param("s", $email);
                        $stmt->execute();
                        $result = $stmt->get_result();
                        $user = $result ? $result->fetch_assoc() : null;
                        if (!$result) {
                            error_log("OPNG request_reset.php: could not read account lookup result");
                            $message = "The password reset service is temporarily unavailable.";
                        } elseif ($user !== null) {
                            $token = bin2hex(random_bytes(32));
                            $token_hash = hash('sha256', $token);
                            $user_id = (int) $user['id'];
                            $update = $db->prepare(
                                "UPDATE users
                                 SET reset_token = ?, reset_token_expires = NOW() + INTERVAL 10 MINUTE
                                 WHERE id = ?"
                            );
                            $update->bind_param("si", $token_hash, $user_id);
                            if (!$update->execute()) {
                                error_log("OPNG request_reset.php: " . $update->error);
                                $message = "The password reset service is temporarily unavailable.";
                            } elseif ($update->affected_rows === 1) {
                                if ($simulation_enabled) {
                                    // Local development keeps the link on the
                                    // page; nothing is sent to a real mailbox.
                                    $reset_link = "reset_password.php?token=" . urlencode($token);
                                } else {
                                    $link = password_reset_link($token);
                                    if ($link === null) {
                                        // password_reset_available() already
                                        // requires OPNG_PUBLIC_URL; keep the
                                        // fail-closed guard if it changes.
                                        error_log('OPNG request_reset.php: OPNG_PUBLIC_URL is missing or invalid');
                                        $message = "The password reset service is temporarily unavailable.";
                                    } else {
                                        $pending_mail = [
                                            'to' => (string) ($user['email'] ?? $email),
                                            'message' => opng_mail_password_reset_message(
                                                $link,
                                                opng_current_locale()
                                            ),
                                        ];
                                    }
                                }
                            }
                            $update->close();
                            $update = null;
                        } else {
                            // Run the same statement shape for an unknown
                            // address so timing does not confirm whether an
                            // account exists (SEC-10).
                            $db->query('UPDATE users SET reset_token = reset_token WHERE id = 0');
                        }
                        if ($result instanceof mysqli_result) {
                            $result->free();
                        }
                        $stmt->close();
                        $stmt = null;
                    } catch (mysqli_sql_exception $exception) {
                        error_log("OPNG request_reset.php: " . $exception->getMessage());
                        if ($update instanceof mysqli_stmt) {
                            $update->close();
                        }
                        if ($stmt instanceof mysqli_stmt) {
                            $stmt->close();
                        }
                        $message = "The password reset service is temporarily unavailable.";
                    }
                }

                $db->close();
            }
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $_SESSION['reset_request_flash'] = [
        'message' => $message,
        'reset_link' => $reset_link,
        'status' => $response_status,
        'email' => $posted_email,
    ];
    header("Location: request_reset.php", true, 303);
    if ($pending_mail !== null) {
        // Answer first. Waiting for the mail server only when the account
        // exists would reveal it to anybody with a clock (SEC-38).
        opng_finish_response();
        $delivered = opng_mail_send(
            $pending_mail['to'],
            $pending_mail['message']['subject'],
            $pending_mail['message']['text'],
            $pending_mail['message']['html']
        );
        $db = database_connect();
        if ($db) {
            audit_log_record(
                $db,
                null,
                $delivered ? 'auth.reset_delivered' : 'auth.reset_delivery_failed',
                audit_log_email_target($pending_mail['to'])
            );
            $db->close();
        }
    }
    exit;
}

if (isset($_SESSION['reset_request_flash'])) {
    $request_flash = $_SESSION['reset_request_flash'];
    unset($_SESSION['reset_request_flash']);
    if ($reset_available && is_array($request_flash)) {
        if (isset($request_flash['message']) && is_string($request_flash['message'])) {
            $message = $request_flash['message'];
        }
        if (isset($request_flash['reset_link']) && is_string($request_flash['reset_link'])) {
            $reset_link = $request_flash['reset_link'];
        }
        if (isset($request_flash['status']) && is_int($request_flash['status'])) {
            $response_status = $request_flash['status'];
        }
        if (isset($request_flash['email']) && is_string($request_flash['email'])) {
            $posted_email = $request_flash['email'];
        }
    }
}

if ($response_status !== 200) {
    http_response_code($response_status);
}

$message_key = match ($message) {
    "Password resets are unavailable for this installation. Please contact the administrator." => 'reset_unavailable',
    "The request could not be validated. Please reload the page and try again." => 'request_invalid',
    "Please enter a valid email address and CAPTCHA." => 'reset_email_captcha_required',
    "Please enter a valid email address." => 'email_invalid',
    "Incorrect CAPTCHA. Please try again." => 'captcha_incorrect',
    "If an account exists for this address, a reset link has been sent." => 'reset_requested_sent',
    "If an account exists for this address, a reset link has been generated." => 'reset_requested',
    "The password reset service is temporarily unavailable." => 'reset_service_unavailable',
    $service_unavailable_message => 'error_service_unavailable',
    default => '',
};
$message_is_error = in_array($message_key, [
    'reset_unavailable',
    'request_invalid',
    'reset_email_captcha_required',
    'email_invalid',
    'captcha_incorrect',
    'reset_service_unavailable',
    'error_service_unavailable',
], true);
$email_invalid = in_array($message_key, ['reset_email_captcha_required', 'email_invalid'], true);
$captcha_invalid = in_array($message_key, ['reset_email_captcha_required', 'captcha_incorrect'], true);
?>
<?php
$lang_attr = 'en';
$page_title = 'Request Password Reset';
$page_title_i18n = 'request_reset_title';
$base = '../';
require(__DIR__ . '/../includes/layout_header.php');
?>
    <section class="auth-page">
    <h1 data-i18n="request_reset_title">Request Password Reset</h1>

    <?php if ($simulation_enabled): ?>
        <p data-i18n="development_reset_notice">Development-only email simulation. The reset link is shown only on localhost and only while OPNG_DEV_RESET=1.</p>
    <?php endif; ?>

    <?php if ($message !== ""): ?>
        <p role="<?php echo $message_is_error ? 'alert' : 'status'; ?>" id="form-error"<?php echo $message_key !== '' ? ' data-i18n="' . htmlspecialchars($message_key, ENT_QUOTES, 'UTF-8') . '"' : ''; ?>>
            <?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?>
        </p>
    <?php endif; ?>

    <?php if ($reset_link !== null): ?>
        <section aria-labelledby="simulated-email-title">
            <h2 id="simulated-email-title" data-i18n="simulated_email">Simulated email</h2>
            <p data-i18n="reset_link_details">A password reset was requested for this account. The link expires in 10 minutes and can be used once.</p>
            <p><a href="<?php echo htmlspecialchars($reset_link, ENT_QUOTES, 'UTF-8'); ?>" data-i18n="open_reset_link">Open local reset link</a></p>
        </section>
    <?php endif; ?>

    <?php if ($reset_available): ?>
        <form method="post" id="reset-form" class="auth-form">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8'); ?>">
            <p>
                <label for="email" data-i18n="email">Email:</label>
                <input id="email" type="email" name="email" maxlength="100" value="<?php echo htmlspecialchars($posted_email, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $email_invalid ? ' aria-invalid="true" aria-describedby="form-error" autofocus' : ''; ?> required>
            </p>
            <?php captcha_render('captcha.php', $captcha_invalid ? 'form-error' : null); ?>
            <button type="submit" data-i18n="send_reset_link">Send Reset Link</button>
        </form>
        <script src="../assets/js/refresh-captcha.js?v=<?php echo $asset_version; ?>"></script>
    <?php endif; ?>
    <p><a href="login.php" data-i18n="return_to_sign_in">Return to sign in</a></p>
    </section>
<?php require(__DIR__ . '/../includes/layout_footer.php'); ?>
