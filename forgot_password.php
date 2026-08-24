<?php
// forgot_password.php - Secure Password Recovery with Gmail OTP & 3-Attempt Rate Limiting
require_once 'config.php';
require_once 'mailer.php';

// Helper function to mask email address for privacy
function maskUserEmail($email) {
    $parts = explode('@', $email);
    if (count($parts) < 2) return $email;
    $name = $parts[0];
    $len = strlen($name);
    if ($len <= 2) {
        $maskedName = substr($name, 0, 1) . '*';
    } else {
        $maskedName = substr($name, 0, 2) . str_repeat('*', max(1, $len - 3)) . substr($name, -1);
    }
    return $maskedName . '@' . $parts[1];
}

// Ensure rate limiting & reset columns exist in database
function ensureResetColumnsExist($db) {
    static $checked = false;
    if ($checked) return;
    try {
        $db->exec("
            ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_token VARCHAR(10);
            ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_expires_at TIMESTAMP;
            ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_attempts INTEGER DEFAULT 0;
            ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_attempt_time TIMESTAMP;
            ALTER TABLE users ADD COLUMN IF NOT EXISTS reset_lockout_until TIMESTAMP;
        ");
        $checked = true;
    } catch (Exception $e) {
        // Silently continue if column creation fails or already exists
        error_log("Column check warning: " . $e->getMessage());
    }
}

// Redirect if already logged in
if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit();
}

$alert = [
    'type' => '',    // 'error', 'success', 'warning', 'info'
    'message' => ''
];
$step = 1; // 1: Enter Email, 2: Enter Code & New Password, 3: Success
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $alert = ['type' => 'warning', 'message' => 'Security token expired. Please try again.'];
    } else {
        $action = $_POST['action'] ?? '';
        $db = getDB();
        ensureResetColumnsExist($db);

        // ==========================================
        // STEP 1: REQUEST RECOVERY OTP (3-ATTEMPT LIMIT)
        // ==========================================
        if ($action === 'request_code') {
            $email = sanitize($_POST['email'] ?? '');

            if (empty($email)) {
                $alert = ['type' => 'error', 'message' => 'Please enter your email address.'];
            } elseif (!isValidEmail($email)) {
                $alert = ['type' => 'error', 'message' => 'Please enter a valid email address.'];
            } else {
                try {
                    $stmt = $db->prepare("
                        SELECT id, name, email, reset_attempts, reset_attempt_time, reset_lockout_until 
                        FROM users 
                        WHERE LOWER(email) = LOWER(?)
                    ");
                    $stmt->execute([$email]);
                    $user = $stmt->fetch();

                    if ($user) {
                        $now = time();
                        $lockoutUntil = !empty($user['reset_lockout_until']) ? strtotime($user['reset_lockout_until']) : null;
                        $attemptTime = !empty($user['reset_attempt_time']) ? strtotime($user['reset_attempt_time']) : null;
                        $attempts = intval($user['reset_attempts'] ?? 0);

                        // 1. Check if currently locked out
                        if ($lockoutUntil && $lockoutUntil > $now) {
                            $alert = [
                                'type' => 'error',
                                'message' => 'Too many password reset attempts. Please try again in 1 hour.'
                            ];
                            // HALT: DO NOT SEND EMAIL
                        } else {
                            // 2. Check 1-hour rolling window
                            if (!$attemptTime || ($now - $attemptTime) > 3600) {
                                // Window expired or first attempt: Reset window
                                $attempts = 1;
                                $attemptTimeStr = date('Y-m-d H:i:s', $now);
                                $lockoutStr = null;
                            } else {
                                // Within current 1-hour window
                                if ($attempts >= 3) {
                                    // Already made 3 attempts -> Activate 1-hour lockout
                                    $lockoutTime = $now + 3600;
                                    $update = $db->prepare("UPDATE users SET reset_lockout_until = :lockout WHERE id = :id");
                                    $update->execute([
                                        ':lockout' => date('Y-m-d H:i:s', $lockoutTime),
                                        ':id' => $user['id']
                                    ]);

                                    $alert = [
                                        'type' => 'error',
                                        'message' => 'Too many password reset attempts. Please try again in 1 hour.'
                                    ];
                                    // HALT: DO NOT SEND EMAIL
                                    $user = null; // Prevent sending
                                } else {
                                    $attempts++;
                                    $attemptTimeStr = date('Y-m-d H:i:s', $attemptTime);
                                    // If this is the 3rd attempt, set lockout timestamp for 1 hour
                                    $lockoutStr = ($attempts >= 3) ? date('Y-m-d H:i:s', $now + 3600) : null;
                                }
                            }

                            // 3. Process OTP generation and email dispatch if not locked out
                            if ($user && $attempts <= 3) {
                                // Generate a secure 6-digit numeric verification code
                                $code = strval(random_int(100000, 999999));
                                $expires = date('Y-m-d H:i:s', strtotime('+15 minutes'));

                                // Save reset token, expiration, attempt count, and lockout timestamp
                                $update = $db->prepare("
                                    UPDATE users 
                                    SET reset_token = :token, 
                                        reset_expires_at = :expires, 
                                        reset_attempts = :attempts, 
                                        reset_attempt_time = :attempt_time, 
                                        reset_lockout_until = :lockout 
                                    WHERE id = :id
                                ");
                                $update->execute([
                                    ':token' => $code,
                                    ':expires' => $expires,
                                    ':attempts' => $attempts,
                                    ':attempt_time' => $attemptTimeStr,
                                    ':lockout' => $lockoutStr,
                                    ':id' => $user['id']
                                ]);

                                if (function_exists('logActivity')) {
                                    logActivity($user['id'], 'password_reset_request', "Requested password reset code (Attempt $attempts of 3)");
                                }

                                // Send OTP directly to user's registered Gmail via SMTP / Mailer
                                $email_sent = false;
                                if (function_exists('sendOTPEmail') && defined('SMTP_ENABLED') && SMTP_ENABLED) {
                                    $email_sent = sendOTPEmail($user['email'], $user['name'], $code);
                                }

                                $step = 2;
                                $masked = maskUserEmail($user['email']);

                                if ($email_sent) {
                                    $alert = [
                                        'type' => 'success',
                                        'message' => "A 6-digit OTP has been sent to your Gmail ($masked). (Attempt $attempts of 3)"
                                    ];
                                } else {
                                    if (defined('SMTP_ENABLED') && SMTP_ENABLED) {
                                        $alert = [
                                            'type' => 'warning',
                                            'message' => "Could not send OTP to $masked. Please verify Gmail SMTP credentials in config.php. (Attempt $attempts of 3)"
                                        ];
                                    } else {
                                        $alert = [
                                            'type' => 'success',
                                            'message' => "A 6-digit recovery OTP has been generated for $masked. (Attempt $attempts of 3)"
                                        ];
                                    }
                                }
                            }
                        }
                    } else {
                        $alert = ['type' => 'error', 'message' => 'No account found with this email address.'];
                    }
                } catch (PDOException $e) {
                    error_log("Forgot password DB error: " . $e->getMessage());
                    $alert = ['type' => 'error', 'message' => 'A database error occurred. Please try again.'];
                }
            }
        }

        // ==========================================
        // STEP 2: VERIFY CODE & RESET PASSWORD
        // ==========================================
        elseif ($action === 'reset_password') {
            $email = sanitize($_POST['email'] ?? '');
            $code = trim($_POST['code'] ?? '');
            $password = $_POST['password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';

            if (empty($email)) {
                $alert = ['type' => 'error', 'message' => 'Email address is missing from the reset request.'];
                $step = 1;
            } elseif (empty($code)) {
                $alert = ['type' => 'error', 'message' => 'Please enter the 6-digit verification code sent to your email.'];
                $step = 2;
            } elseif (strlen($code) !== 6 || !ctype_digit($code)) {
                $alert = ['type' => 'error', 'message' => 'Verification code must be exactly 6 numeric digits.'];
                $step = 2;
            } elseif (empty($password)) {
                $alert = ['type' => 'error', 'message' => 'Please enter a new password.'];
                $step = 2;
            } else {
                // Server-side password policy validation
                $policyCheck = validatePasswordPolicy($password);
                if (!$policyCheck['valid']) {
                    $alert = ['type' => 'error', 'message' => 'Password requirement failed: ' . $policyCheck['message']];
                    $step = 2;
                } elseif (empty($confirm_password)) {
                    $alert = ['type' => 'error', 'message' => 'Please confirm your new password.'];
                    $step = 2;
                } elseif ($password !== $confirm_password) {
                    $alert = ['type' => 'error', 'message' => 'Passwords do not match. Please verify both entries.'];
                    $step = 2;
                } else {
                    try {
                        $stmt = $db->prepare("
                            SELECT id, name, email, reset_token, reset_expires_at 
                            FROM users 
                            WHERE LOWER(email) = LOWER(?)
                        ");
                        $stmt->execute([$email]);
                        $user = $stmt->fetch();

                        if (!$user || empty($user['reset_token'])) {
                            $alert = ['type' => 'error', 'message' => 'No active password reset request found. Please request a new recovery code.'];
                            $step = 1;
                        } elseif ($user['reset_token'] !== $code) {
                            $alert = ['type' => 'error', 'message' => 'Invalid verification code. Please check the 6-digit code in your email and try again.'];
                            $step = 2;
                        } elseif (strtotime($user['reset_expires_at']) < time()) {
                            $alert = ['type' => 'error', 'message' => 'This recovery code has expired (valid for 15 minutes). Please request a new code.'];
                            $step = 1;
                        } else {
                            // Password is valid and code is correct -> Update password & CLEAR reset counters
                            $new_hash = password_hash($password, PASSWORD_BCRYPT);
                            $update = $db->prepare("
                                UPDATE users 
                                SET password_hash = :hash, 
                                    reset_token = NULL, 
                                    reset_expires_at = NULL,
                                    reset_attempts = 0,
                                    reset_attempt_time = NULL,
                                    reset_lockout_until = NULL
                                WHERE id = :id
                            ");
                            $update->execute([
                                ':hash' => $new_hash,
                                ':id' => $user['id']
                            ]);

                            if (function_exists('logActivity')) {
                                logActivity($user['id'], 'password_reset_success', 'Password successfully reset via forgot password flow');
                            }

                            $step = 3;
                            $alert = ['type' => 'success', 'message' => 'Your password has been reset successfully! You can now sign in.'];
                        }
                    } catch (PDOException $e) {
                        error_log("Password reset exception: " . $e->getMessage());
                        $alert = ['type' => 'error', 'message' => 'Failed to reset password due to a database error. Please try again.'];
                        $step = 2;
                    }
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Account Recovery | Secure Locker</title>
    <!-- PWA Manifest & Mobile App Meta Tags -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#061d48">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="SecureLocker">
    <link rel="apple-touch-icon" href="assets/images/icon-192.png">
    <style>
        /* ===== MODERN GOOGLE-STYLE LIGHT CARD STYLES ===== */
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background: #f0f4f9;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px 16px;
            color: #1f1f1f;
        }

        .recovery-wrapper {
            width: 100%;
            max-width: 440px;
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        .recovery-card {
            background: #ffffff;
            border-radius: 28px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.08), 0 0 0 1px rgba(0, 0, 0, 0.04);
            width: 100%;
            padding: 38px 32px 32px;
            animation: cardFadeIn 0.35s cubic-bezier(0.2, 0, 0, 1);
        }

        @keyframes cardFadeIn {
            from {
                opacity: 0;
                transform: translateY(16px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .brand-header {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            margin-bottom: 24px;
        }

        .brand-logo-img {
            width: 48px;
            height: 48px;
            object-fit: contain;
            filter: drop-shadow(0 4px 10px rgba(0, 0, 0, 0.15));
            margin-bottom: 12px;
        }

        .brand-header h1 {
            font-size: 24px;
            font-weight: 600;
            color: #1f1f1f;
            margin-bottom: 4px;
            letter-spacing: -0.3px;
        }

        .brand-header p {
            font-size: 13.5px;
            color: #5e5e5e;
            line-height: 1.45;
        }

        /* ===== ALERTS & MESSAGING SYSTEM (4 STATES) ===== */
        .alert-container {
            margin-bottom: 18px;
        }

        .alert {
            padding: 12px 14px;
            border-radius: 12px;
            font-size: 13.5px;
            line-height: 1.45;
            display: flex;
            align-items: flex-start;
            gap: 10px;
            position: relative;
            animation: alertSlideDown 0.3s cubic-bezier(0.16, 1, 0.3, 1);
            transition: opacity 0.3s ease, transform 0.3s ease;
        }

        @keyframes alertSlideDown {
            from {
                opacity: 0;
                transform: translateY(-8px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .alert-icon {
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            width: 18px;
            height: 18px;
            margin-top: 1px;
        }

        .alert-icon svg {
            width: 18px;
            height: 18px;
        }

        .alert-content {
            flex: 1;
            font-weight: 500;
        }

        .alert-close {
            flex-shrink: 0;
            background: none;
            border: none;
            font-size: 16px;
            line-height: 1;
            cursor: pointer;
            padding: 2px 4px;
            opacity: 0.6;
            transition: opacity 0.2s;
            color: inherit;
        }

        .alert-close:hover {
            opacity: 1;
        }

        /* 1. Error State */
        .alert-error {
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }
        .alert-error .alert-icon {
            color: #dc2626;
        }

        /* 2. Success State */
        .alert-success {
            background: #edfdf3;
            color: #166534;
            border: 1px solid #bbf7d0;
        }
        .alert-success .alert-icon {
            color: #16a34a;
        }

        /* 3. Warning State */
        .alert-warning {
            background: #fffbeb;
            color: #92400e;
            border: 1px solid #fde68a;
        }
        .alert-warning .alert-icon {
            color: #d97706;
        }

        /* 4. Information State */
        .alert-info {
            background: #eff6ff;
            color: #1e40af;
            border: 1px solid #bfdbfe;
        }
        .alert-info .alert-icon {
            color: #2563eb;
        }

        /* ===== FORMS ===== */
        .form-group {
            margin-bottom: 18px;
        }

        label {
            display: block;
            margin-bottom: 6px;
            color: #444746;
            font-weight: 600;
            font-size: 13.5px;
        }

        input {
            width: 100%;
            padding: 12px 14px;
            border: 1.5px solid #747775;
            border-radius: 12px;
            font-size: 14.5px;
            font-family: inherit;
            transition: all 0.2s ease;
            background: #ffffff;
            color: #1f1f1f;
        }

        input:focus {
            outline: none;
            border-color: #0b57d0;
            box-shadow: 0 0 0 3px rgba(11, 87, 208, 0.18);
        }

        .code-input {
            font-size: 22px;
            font-weight: 700;
            letter-spacing: 6px;
            text-align: center;
            font-family: monospace;
        }

        .password-field {
            position: relative;
        }

        .toggle-password {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #747775;
            cursor: pointer;
            font-size: 16px;
            padding: 6px;
            border-radius: 50%;
            transition: background 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .toggle-password:hover {
            background: rgba(0, 0, 0, 0.06);
            color: #1f1f1f;
        }

        /* STRENGTH BAR */
        .strength-meter-wrap {
            margin-top: 6px;
        }

        .strength-bar-bg {
            height: 4px;
            background: #e2e8f0;
            border-radius: 4px;
            overflow: hidden;
        }

        .strength-bar-fill {
            height: 100%;
            width: 0%;
            transition: all 0.3s ease;
            border-radius: 4px;
        }

        .strength-text {
            font-size: 11.5px;
            font-weight: 600;
            margin-top: 4px;
            display: block;
        }

        /* BUTTONS */
        .btn-primary {
            width: 100%;
            padding: 13px 24px;
            border: none;
            border-radius: 100px;
            font-size: 15px;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            background: #0b57d0;
            color: white;
            transition: all 0.25s ease;
            box-shadow: 0 2px 6px rgba(11, 87, 208, 0.25);
            margin-top: 8px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .btn-primary:hover {
            background: #0842a0;
            box-shadow: 0 4px 12px rgba(11, 87, 208, 0.35);
            transform: translateY(-1px);
        }

        .btn-primary:active {
            transform: translateY(0);
        }

        /* SUCCESS STATE */
        .success-box {
            text-align: center;
            padding: 12px 0;
        }

        .success-icon-badge {
            width: 60px;
            height: 60px;
            border-radius: 50%;
            background: #dcfce7;
            color: #166534;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 16px;
        }

        .success-box h2 {
            font-size: 20px;
            font-weight: 700;
            color: #111827;
            margin-bottom: 8px;
        }

        .success-box p {
            font-size: 14px;
            color: #4b5563;
            margin-bottom: 24px;
            line-height: 1.5;
        }

        /* CARD ACTIONS */
        .card-actions-row {
            display: flex;
            align-items: center;
            justify-content: center;
            margin-top: 22px;
            padding-top: 18px;
            border-top: 1px solid #e5e7eb;
        }

        .btn-text-action {
            background: transparent;
            border: none;
            color: #0b57d0;
            font-size: 14px;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            padding: 8px 16px;
            border-radius: 100px;
            text-decoration: none;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .btn-text-action:hover {
            background: rgba(11, 87, 208, 0.08);
        }

        .recovery-footer {
            margin-top: 22px;
            font-size: 12px;
            color: #5e5e5e;
            font-weight: 500;
        }

        @media (max-width: 480px) {
            .recovery-card {
                padding: 28px 20px 24px;
                border-radius: 22px;
            }
        }
    </style>
</head>
<body>
    <div class="recovery-wrapper">
        <div class="recovery-card">
            <!-- BRAND LOGO & TITLE -->
            <div class="brand-header">
                <img src="assets/images/logo.png" alt="Secure Locker Logo" class="brand-logo-img">
                <h1>Account Recovery</h1>
                <p>
                    <?php if ($step === 1): ?>
                        Enter your registered email address to recover your account
                    <?php elseif ($step === 2): ?>
                        Enter the 6-digit recovery code and choose a new password
                    <?php else: ?>
                        Password reset completed successfully
                    <?php endif; ?>
                </p>
            </div>

            <!-- ALERTS -->
            <div class="alert-container">
                <?php if (!empty($alert['message'])): ?>
                    <div class="alert alert-<?= htmlspecialchars($alert['type']) ?>">
                        <span class="alert-icon">
                            <?php if ($alert['type'] === 'success'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>
                            <?php elseif ($alert['type'] === 'warning'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                            <?php elseif ($alert['type'] === 'info'): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                            <?php else: ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>
                            <?php endif; ?>
                        </span>
                        <span class="alert-content"><?= htmlspecialchars($alert['message']) ?></span>
                        <button type="button" class="alert-close" onclick="dismissAlert(this)">&times;</button>
                    </div>
                <?php endif; ?>
            </div>

            <!-- STEP 1: ENTER EMAIL -->
            <?php if ($step === 1): ?>
                <form method="POST" action="forgot_password.php">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="request_code">

                    <div class="form-group">
                        <label for="recoveryEmail">Email address</label>
                        <input type="email" id="recoveryEmail" name="email" required placeholder="name@example.com" value="<?php echo htmlspecialchars($email); ?>" autofocus autocomplete="email">
                    </div>

                    <button type="submit" class="btn-primary">
                        Send Recovery Code
                    </button>
                </form>

            <!-- STEP 2: ENTER 6-DIGIT CODE & NEW PASSWORD -->
            <?php elseif ($step === 2): ?>
                <form method="POST" action="forgot_password.php" autocomplete="off" onsubmit="return validateResetForm();">
                    <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                    <input type="hidden" name="action" value="reset_password">
                    <input type="hidden" name="email" value="<?php echo htmlspecialchars($email); ?>">

                    <!-- Dummy fields to prevent browser password manager from stealing OTP field as username -->
                    <input type="text" name="prevent_autofill_user" id="prevent_autofill_user" style="display:none" autocomplete="username" tabindex="-1">
                    <input type="password" name="prevent_autofill_pass" id="prevent_autofill_pass" style="display:none" autocomplete="current-password" tabindex="-1">

                    <div class="form-group">
                        <label for="recoveryCode">Enter 6-Digit OTP Code</label>
                        <input type="text" id="recoveryCode" name="code" required placeholder="123456" maxlength="6" class="code-input" value="" autofocus autocomplete="one-time-code" inputmode="numeric" pattern="[0-9]{6}">
                    </div>

                    <div class="form-group">
                        <label for="newPassword">New Password</label>
                        <div class="password-field">
                            <input type="password" id="newPassword" name="password" required placeholder="Enter new password" autocomplete="new-password" oninput="checkStrength(this.value)">
                            <button type="button" class="toggle-password" onclick="togglePasswordVisibility('newPassword', this)" aria-label="Toggle password visibility">👁️</button>
                        </div>
                        <div class="strength-meter-wrap">
                            <div class="strength-bar-bg">
                                <div class="strength-bar-fill" id="strengthBarFill"></div>
                            </div>
                            <span class="strength-text" id="strengthText"></span>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="confirmNewPassword">Confirm New Password</label>
                        <div class="password-field">
                            <input type="password" id="confirmNewPassword" name="confirm_password" required placeholder="Re-enter new password" autocomplete="new-password">
                            <button type="button" class="toggle-password" onclick="togglePasswordVisibility('confirmNewPassword', this)" aria-label="Toggle password visibility">👁️</button>
                        </div>
                    </div>

                    <button type="submit" class="btn-primary">
                        Reset Password &amp; Sign In
                    </button>
                </form>

            <!-- STEP 3: SUCCESS CONFIRMATION -->
            <?php elseif ($step === 3): ?>
                <div class="success-box">
                    <div class="success-icon-badge">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" style="width: 32px; height: 32px;">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </div>
                    <h2>Password Reset Complete!</h2>
                    <p>Your password has been securely updated. You can now log into your Secure Locker account with your new password.</p>
                    <a href="login.php" class="btn-primary">
                        Sign In Now
                    </a>
                </div>
            <?php endif; ?>

            <!-- CARD FOOTER ACTION -->
            <?php if ($step !== 3): ?>
                <div class="card-actions-row">
                    <a href="login.php" class="btn-text-action">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="width: 15px; height: 15px;">
                            <line x1="19" y1="12" x2="5" y2="12"></line>
                            <polyline points="12 19 5 12 12 5"></polyline>
                        </svg>
                        <span>Back to Sign in</span>
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <div class="recovery-footer">
            <span>Secure Locker</span>
        </div>
    </div>

    <script>
        function togglePasswordVisibility(inputId, btn) {
            const input = document.getElementById(inputId);
            if (!input) return;
            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            btn.textContent = isPassword ? '👁️‍🗨️' : '👁️';
        }

        function checkStrength(pass) {
            const bar = document.getElementById('strengthBarFill');
            const txt = document.getElementById('strengthText');
            if (!bar || !txt) return;

            if (!pass) {
                bar.style.width = '0%';
                txt.textContent = '';
                return;
            }

            let score = 0;
            if (pass.length >= 8) score++;
            if (/[A-Z]/.test(pass)) score++;
            if (/[a-z]/.test(pass)) score++;
            if (/[0-9]/.test(pass)) score++;
            if (/[!@#$%^&*()\-_=+{};:,<.>\/?~`|\[\]]/.test(pass)) score++;

            if (score <= 2) {
                bar.style.width = '33%';
                bar.style.backgroundColor = '#ef4444';
                txt.textContent = 'Weak password';
                txt.style.color = '#dc2626';
            } else if (score <= 4) {
                bar.style.width = '66%';
                bar.style.backgroundColor = '#f59e0b';
                txt.textContent = 'Moderate password';
                txt.style.color = '#d97706';
            } else {
                bar.style.width = '100%';
                bar.style.backgroundColor = '#10b981';
                txt.textContent = 'Strong password';
                txt.style.color = '#059669';
            }
        }

        function validateResetForm() {
            const p1 = document.getElementById('newPassword').value;
            const p2 = document.getElementById('confirmNewPassword').value;
            if (p1 !== p2) {
                alert('Passwords do not match. Please re-enter your password.');
                return false;
            }
            if (p1.length < 8) {
                alert('Password must be at least 8 characters long.');
                return false;
            }
            return true;
        }

        function dismissAlert(btn) {
            const alert = btn.closest('.alert');
            if (alert) {
                alert.style.opacity = '0';
                alert.style.transform = 'translateY(-6px)';
                setTimeout(() => alert.remove(), 250);
            }
        }

        function setupAutoDismiss(alertElem) {
            if (!alertElem) return;
            setTimeout(() => {
                if (alertElem && alertElem.parentNode) {
                    alertElem.style.opacity = '0';
                    alertElem.style.transform = 'translateY(-6px)';
                    setTimeout(() => alertElem.remove(), 250);
                }
            }, 6000);
        }

        document.addEventListener('DOMContentLoaded', function() {
            document.body.classList.remove('dark-theme');
            document.querySelectorAll('.alert').forEach(alert => setupAutoDismiss(alert));

            // Prevent browser password autofill from filling username into OTP box
            const codeInput = document.getElementById('recoveryCode');
            const newPass = document.getElementById('newPassword');
            const confirmPass = document.getElementById('confirmNewPassword');

            function clearAutofillArtifacts() {
                if (codeInput && codeInput.value && !/^\d{6}$/.test(codeInput.value)) {
                    codeInput.value = '';
                }
                if (newPass && (!codeInput || !codeInput.value || codeInput.value.length < 6)) {
                    newPass.value = '';
                    checkStrength('');
                }
                if (confirmPass && (!codeInput || !codeInput.value || codeInput.value.length < 6)) {
                    confirmPass.value = '';
                }
            }

            clearAutofillArtifacts();
            setTimeout(clearAutofillArtifacts, 50);
            setTimeout(clearAutofillArtifacts, 200);
        });
    </script>
    <script src="js/pwa.js"></script>
</body>
</html>
