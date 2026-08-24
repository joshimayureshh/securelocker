<?php
require_once 'config.php';

// Redirect if already logged in
if (isLoggedIn()) {
    header('Location: dashboard.php');
    exit();
}

$alert = [
    'type' => '',    // 'error', 'success', 'warning', 'info'
    'message' => ''
];

// Check for query parameter notifications
if (isset($_GET['reset']) && $_GET['reset'] === 'success') {
    $alert = ['type' => 'success', 'message' => 'Password reset successfully. Please sign in with your new password.'];
} elseif (isset($_GET['registered']) && $_GET['registered'] === '1') {
    $alert = ['type' => 'success', 'message' => 'Account created successfully! Please sign in.'];
} elseif (isset($_GET['logout']) && $_GET['logout'] === '1') {
    $alert = ['type' => 'info', 'message' => 'You have been logged out successfully.'];
}

$active_tab = 'login'; // 'login' or 'register'

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!validateCSRFToken()) {
        $alert = ['type' => 'warning', 'message' => 'Security session expired. Please refresh the page and try again.'];
    } else {
        $action = $_POST['action'] ?? 'login';
        
        // ==========================================
        // 1. LOGIN VALIDATION & AUTHENTICATION
        // ==========================================
        if ($action === 'login') {
            $active_tab = 'login';
            $email = sanitize($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            
            if (empty($email)) {
                $alert = ['type' => 'error', 'message' => 'Please enter your email address.'];
            } elseif (!isValidEmail($email)) {
                $alert = ['type' => 'error', 'message' => 'Please enter a valid email address.'];
            } elseif (empty($password)) {
                $alert = ['type' => 'error', 'message' => 'Please enter your password.'];
            } else {
                $db = getDB();
                try {
                    $stmt = $db->prepare("SELECT id, name, email, password_hash FROM users WHERE LOWER(email) = LOWER(?)");
                    $stmt->execute([$email]);
                    $user = $stmt->fetch();
                    
                    if (!$user) {
                        $alert = ['type' => 'error', 'message' => 'No account found with this email address.'];
                    } elseif (!password_verify($password, $user['password_hash'])) {
                        $alert = ['type' => 'error', 'message' => 'Incorrect password. Please try again.'];
                    } else {
                        // Successful login
                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['user_name'] = $user['name'];
                        $_SESSION['user_email'] = $user['email'];
                        
                        if (function_exists('logActivity')) {
                            logActivity($user['id'], 'login', 'User logged in successfully');
                        }
                        
                        header('Location: dashboard.php');
                        exit();
                    }
                } catch (PDOException $e) {
                    error_log("Login DB error: " . $e->getMessage());
                    $alert = ['type' => 'error', 'message' => 'A secure connection error occurred. Please try again.'];
                }
            }
        } 
        
        // ==========================================
        // 2. REGISTRATION VALIDATION & CREATION
        // ==========================================
        elseif ($action === 'register') {
            $active_tab = 'register';
            $name = sanitize($_POST['name'] ?? '');
            $email = sanitize($_POST['email'] ?? '');
            $password = $_POST['password'] ?? '';
            $confirm_password = $_POST['confirm_password'] ?? '';
            
            if (empty($name)) {
                $alert = ['type' => 'error', 'message' => 'Please enter your full name.'];
            } elseif (strlen($name) < 2) {
                $alert = ['type' => 'error', 'message' => 'Name must be at least 2 characters long.'];
            } elseif (empty($email)) {
                $alert = ['type' => 'error', 'message' => 'Please enter your email address.'];
            } elseif (!isValidEmail($email)) {
                $alert = ['type' => 'error', 'message' => 'Please enter a valid email address.'];
            } else {
                // Check if email already exists in database before proceeding
                $db = getDB();
                try {
                    $stmt = $db->prepare("SELECT id FROM users WHERE LOWER(email) = LOWER(:email)");
                    $stmt->execute([':email' => $email]);
                    
                    if ($stmt->fetch()) {
                        $alert = ['type' => 'error', 'message' => 'An account with this email already exists. Please log in or use another email address.'];
                    } elseif (empty($password)) {
                        $alert = ['type' => 'error', 'message' => 'Please enter a password.'];
                    } else {
                        // Validate Password Security Policy
                        $policyCheck = validatePasswordPolicy($password);
                        if (!$policyCheck['valid']) {
                            $alert = ['type' => 'error', 'message' => $policyCheck['message']];
                        } elseif (empty($confirm_password)) {
                            $alert = ['type' => 'error', 'message' => 'Please confirm your password.'];
                        } elseif ($password !== $confirm_password) {
                            $alert = ['type' => 'error', 'message' => 'Passwords do not match.'];
                        } else {
                            // All validations passed -> Secure account creation
                            $password_hash = password_hash($password, PASSWORD_BCRYPT);
                            
                            $stmt = $db->prepare("
                                INSERT INTO users (name, email, password_hash, created_at) 
                                VALUES (:name, :email, :password_hash, NOW())
                                RETURNING id
                            ");
                            $stmt->execute([
                                ':name' => $name,
                                ':email' => $email,
                                ':password_hash' => $password_hash
                            ]);
                            
                            $result = $stmt->fetch(PDO::FETCH_ASSOC);
                            $user_id = $result['id'];
                            
                            $_SESSION['user_id'] = $user_id;
                            $_SESSION['user_name'] = $name;
                            $_SESSION['user_email'] = $email;
                            
                            if (function_exists('logActivity')) {
                                logActivity($user_id, 'register', 'New user registered and logged in');
                            }
                            
                            header('Location: dashboard.php');
                            exit();
                        }
                    }
                } catch (PDOException $e) {
                    error_log("Registration DB error: " . $e->getMessage());
                    $alert = ['type' => 'error', 'message' => 'An error occurred during account creation. Please try again.'];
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
    <title><?= $active_tab === 'register' ? 'Create Account' : 'Sign in' ?> | Secure Locker</title>
    <!-- PWA Manifest & Mobile App Meta Tags -->
    <link rel="manifest" href="manifest.json">
    <meta name="theme-color" content="#061d48">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="SecureLocker">
    <link rel="apple-touch-icon" href="assets/images/icon-192.png">
    <style>
        /* ===== GOOGLE / MODERN RESET & STYLES ===== */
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

        .login-wrapper {
            width: 100%;
            max-width: 440px;
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        /* ===== MAIN CARD ===== */
        .login-container {
            background: #ffffff;
            border-radius: 28px;
            box-shadow: 0 10px 40px rgba(0, 0, 0, 0.08), 0 0 0 1px rgba(0, 0, 0, 0.04);
            width: 100%;
            padding: 38px 32px 32px;
            animation: gCardFadeIn 0.35s cubic-bezier(0.2, 0, 0, 1);
        }

        @keyframes gCardFadeIn {
            from {
                opacity: 0;
                transform: translateY(16px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        /* ===== LOGO & HEADERS ===== */
        .login-brand {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            margin-bottom: 24px;
        }

        .login-brand-logo {
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 12px;
        }

        .brand-logo-img {
            width: 48px;
            height: 48px;
            object-fit: contain;
            filter: drop-shadow(0 4px 10px rgba(0, 0, 0, 0.15));
        }

        .login-brand h1 {
            font-size: 24px;
            font-weight: 600;
            color: #1f1f1f;
            margin-bottom: 4px;
            letter-spacing: -0.3px;
        }

        .login-brand p {
            font-size: 14px;
            color: #5e5e5e;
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

        /* Password field */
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

        /* ===== PASSWORD REQUIREMENTS BOX ===== */
        .password-rules-box {
            margin-top: 10px;
            padding: 10px 12px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .rule-item {
            font-size: 12px;
            color: #64748b;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s ease;
        }

        .rule-item.valid {
            color: #16a34a;
            font-weight: 550;
        }

        .rule-icon {
            font-size: 11px;
            width: 14px;
            display: inline-block;
            text-align: center;
        }

        /* ===== BUTTONS & ACTIONS ===== */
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
        }

        .btn-primary:hover {
            background: #0842a0;
            box-shadow: 0 4px 12px rgba(11, 87, 208, 0.35);
            transform: translateY(-1px);
        }

        .btn-primary:active {
            transform: translateY(0);
        }

        .btn-primary:disabled {
            opacity: 0.6;
            cursor: not-allowed;
            transform: none;
        }

        /* ===== SWITCHER & LINKS ===== */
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
            border: 1px solid transparent;
            color: #0b57d0;
            font-size: 14px;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            padding: 8px 16px;
            border-radius: 100px;
            text-decoration: none;
            transition: all 0.2s ease;
        }

        .btn-text-action:hover {
            background: rgba(11, 87, 208, 0.08);
        }

        .forgot-link {
            text-align: right;
            margin-bottom: 14px;
        }

        .forgot-link a {
            color: #0b57d0;
            text-decoration: none;
            font-size: 13.5px;
            font-weight: 550;
            transition: color 0.2s;
        }

        .forgot-link a:hover {
            text-decoration: underline;
        }

        /* ===== HINT TEXT ===== */
        .hint-text {
            font-size: 12px;
            color: #747775;
            margin-top: 5px;
            display: block;
        }

        /* ===== FOOTER ===== */
        .login-footer {
            width: 100%;
            display: flex;
            justify-content: center;
            align-items: center;
            margin-top: 22px;
            padding: 0 12px;
            font-size: 12px;
            color: #5e5e5e;
            font-weight: 500;
        }

        @media (max-width: 480px) {
            .login-container {
                padding: 28px 20px 24px;
                border-radius: 22px;
            }
        }
    </style>
</head>
<body>
    <div class="login-wrapper">
        <!-- Main Card -->
        <div class="login-container">
            
            <!-- 1. SIGN IN FORM -->
            <div id="loginForm" style="<?= $active_tab === 'register' ? 'display: none;' : '' ?>">
                <div class="login-brand">
                    <div class="login-brand-logo">
                        <img src="assets/images/logo.png" alt="Secure Locker Logo" class="brand-logo-img">
                    </div>
                    <h1>Sign in</h1>
                    <p>to continue to Secure Locker</p>
                </div>
                
                <div class="login-body">
                    <!-- Alert Notification Container for Login -->
                    <div id="loginAlertBox" class="alert-container">
                        <?php if (!empty($alert['message']) && $active_tab === 'login'): ?>
                            <div class="alert alert-<?= htmlspecialchars($alert['type']) ?>" id="serverLoginAlert">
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
                    
                    <form method="POST" id="signInForm" onsubmit="return handleLoginSubmit(this)">
                        <input type="hidden" name="csrf_token" value="<?= generateCSRFToken() ?>">
                        <input type="hidden" name="action" value="login">
                        
                        <div class="form-group">
                            <label for="loginEmail">Email address</label>
                            <input type="text" name="email" id="loginEmail" placeholder="name@example.com" value="<?= (isset($_POST['action']) && $_POST['action'] === 'login' && isset($_POST['email'])) ? htmlspecialchars($_POST['email']) : '' ?>" autocomplete="email">
                        </div>
                        
                        <div class="form-group">
                            <label for="loginPassword">Password</label>
                            <div class="password-field">
                                <input type="password" name="password" id="loginPassword" placeholder="Enter password" autocomplete="current-password">
                                <button type="button" class="toggle-password" onclick="togglePassword('loginPassword', this)" aria-label="Toggle password visibility">👁️</button>
                            </div>
                        </div>

                        <div class="forgot-link">
                            <a href="forgot_password.php">Forgot password?</a>
                        </div>
                        
                        <button type="submit" class="btn-primary" id="loginSubmitBtn">Sign in</button>
                        
                        <div class="card-actions-row">
                            <button type="button" class="btn-text-action" onclick="showSignup()">Create account</button>
                        </div>
                    </form>
                </div>
            </div>
            
            <!-- 2. SIGN UP / REGISTRATION FORM -->
            <div id="signupForm" style="<?= $active_tab !== 'register' ? 'display: none;' : '' ?>">
                <div class="login-brand">
                    <div class="login-brand-logo">
                        <img src="assets/images/logo.png" alt="Secure Locker Logo" class="brand-logo-img">
                    </div>
                    <h1>Create account</h1>
                    <p>to start using Secure Locker</p>
                </div>
                
                <div class="login-body">
                    <!-- Alert Notification Container for Registration -->
                    <div id="signupAlertBox" class="alert-container">
                        <?php if (!empty($alert['message']) && $active_tab === 'register'): ?>
                            <div class="alert alert-<?= htmlspecialchars($alert['type']) ?>" id="serverSignupAlert">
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
                    
                    <form method="POST" id="registerForm" onsubmit="return handleRegisterSubmit(this)">
                        <input type="hidden" name="csrf_token" value="<?= generateCSRFToken() ?>">
                        <input type="hidden" name="action" value="register">
                        
                        <div class="form-group">
                            <label for="regName">Full Name</label>
                            <input type="text" name="name" id="regName" placeholder="e.g. Rahul Sharma" value="<?= (isset($_POST['action']) && $_POST['action'] === 'register' && isset($_POST['name'])) ? htmlspecialchars($_POST['name']) : '' ?>" autocomplete="name">
                        </div>
                        
                        <div class="form-group">
                            <label for="regEmail">Email address</label>
                            <input type="text" name="email" id="regEmail" placeholder="name@example.com" value="<?= (isset($_POST['action']) && $_POST['action'] === 'register' && isset($_POST['email'])) ? htmlspecialchars($_POST['email']) : '' ?>" autocomplete="email">
                        </div>
                        
                        <div class="form-group">
                            <label for="signupPassword">Password</label>
                            <div class="password-field">
                                <input type="password" name="password" id="signupPassword" placeholder="Create a strong password" autocomplete="new-password" oninput="checkSignupPassword(this.value)">
                                <button type="button" class="toggle-password" onclick="togglePassword('signupPassword', this)" aria-label="Toggle password visibility">👁️</button>
                            </div>
                            
                            <!-- Interactive Password Requirements List -->
                            <div class="password-rules-box" id="passwordRulesBox">
                                <div class="rule-item" id="ruleLength"><span class="rule-icon">⚪</span> At least 8 characters</div>
                                <div class="rule-item" id="ruleUpper"><span class="rule-icon">⚪</span> At least one uppercase letter (A-Z)</div>
                                <div class="rule-item" id="ruleLower"><span class="rule-icon">⚪</span> At least one lowercase letter (a-z)</div>
                                <div class="rule-item" id="ruleNumber"><span class="rule-icon">⚪</span> At least one number (0-9)</div>
                                <div class="rule-item" id="ruleSpecial"><span class="rule-icon">⚪</span> At least one special symbol (!@#$%^&*)</div>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label for="confirmPassword">Confirm Password</label>
                            <div class="password-field">
                                <input type="password" name="confirm_password" id="confirmPassword" placeholder="Re-enter password" autocomplete="new-password" oninput="checkPasswordMatch()">
                                <button type="button" class="toggle-password" onclick="togglePassword('confirmPassword', this)" aria-label="Toggle password visibility">👁️</button>
                            </div>
                            <small id="matchStatus" class="hint-text" style="display: none;"></small>
                        </div>
                        
                        <button type="submit" class="btn-primary" id="registerSubmitBtn">Create account</button>
                        
                        <div class="card-actions-row">
                            <button type="button" class="btn-text-action" onclick="showLogin()">Sign in instead</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- Footer -->
        <div class="login-footer">
            <span>Secure Locker</span>
        </div>
    </div>
    
    <script>
        // ==========================================
        // UI ALERT SYSTEM (SUCCESS / ERROR / WARNING / INFO)
        // ==========================================
        function showAlert(type, message, targetContainerId) {
            const container = document.getElementById(targetContainerId);
            if (!container) return;

            let iconSvg = '';
            if (type === 'success') {
                iconSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6L9 17l-5-5"/></svg>';
            } else if (type === 'warning') {
                iconSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
            } else if (type === 'info') {
                iconSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>';
            } else {
                iconSvg = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>';
            }

            container.innerHTML = `
                <div class="alert alert-${type}">
                    <span class="alert-icon">${iconSvg}</span>
                    <span class="alert-content">${escapeHtml(message)}</span>
                    <button type="button" class="alert-close" onclick="dismissAlert(this)">&times;</button>
                </div>
            `;

            // Auto dismiss after 6 seconds
            setupAutoDismiss(container.querySelector('.alert'));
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

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        // ==========================================
        // SWITCH BETWEEN LOGIN & REGISTER
        // ==========================================
        function showSignup() {
            document.getElementById('loginForm').style.display = 'none';
            document.getElementById('signupForm').style.display = 'block';
            document.title = 'Create Account | Secure Locker';
        }
        
        function showLogin() {
            document.getElementById('signupForm').style.display = 'none';
            document.getElementById('loginForm').style.display = 'block';
            document.title = 'Sign in | Secure Locker';
        }
        
        function togglePassword(inputId, btn) {
            const input = document.getElementById(inputId);
            if (!input) return;
            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            btn.textContent = isPassword ? '👁️‍🗨️' : '👁️';
        }

        // ==========================================
        // CLIENT-SIDE VALIDATION & HELPER CHECKS
        // ==========================================
        function isValidEmailClient(email) {
            const re = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            return re.test(String(email).toLowerCase());
        }

        function handleLoginSubmit(form) {
            const email = form.email.value.trim();
            const password = form.password.value;

            if (!email) {
                showAlert('error', 'Please enter your email address.', 'loginAlertBox');
                form.email.focus();
                return false;
            }
            if (!isValidEmailClient(email)) {
                showAlert('error', 'Please enter a valid email address.', 'loginAlertBox');
                form.email.focus();
                return false;
            }
            if (!password) {
                showAlert('error', 'Please enter your password.', 'loginAlertBox');
                form.password.focus();
                return false;
            }

            const btn = form.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = 'Signing in...';
            }
            return true;
        }

        function handleRegisterSubmit(form) {
            const name = form.name.value.trim();
            const email = form.email.value.trim();
            const password = form.password.value;
            const confirmPassword = form.confirm_password.value;

            if (!name) {
                showAlert('error', 'Please enter your full name.', 'signupAlertBox');
                form.name.focus();
                return false;
            }
            if (name.length < 2) {
                showAlert('error', 'Name must be at least 2 characters long.', 'signupAlertBox');
                form.name.focus();
                return false;
            }
            if (!email) {
                showAlert('error', 'Please enter your email address.', 'signupAlertBox');
                form.email.focus();
                return false;
            }
            if (!isValidEmailClient(email)) {
                showAlert('error', 'Please enter a valid email address.', 'signupAlertBox');
                form.email.focus();
                return false;
            }
            if (!password) {
                showAlert('error', 'Please enter a password.', 'signupAlertBox');
                form.password.focus();
                return false;
            }

            // Client check for policy
            const policyIssues = [];
            if (password.length < 8) policyIssues.push('At least 8 characters');
            if (!/[A-Z]/.test(password)) policyIssues.push('At least one uppercase letter (A-Z)');
            if (!/[a-z]/.test(password)) policyIssues.push('At least one lowercase letter (a-z)');
            if (!/[0-9]/.test(password)) policyIssues.push('At least one number (0-9)');
            if (!/[!@#$%^&*()\-_=+{};:,<.>\/?~`|\[\]]/.test(password)) policyIssues.push('At least one special character (!@#$%^&* etc.)');

            if (policyIssues.length > 0) {
                showAlert('error', 'Password must meet all security requirements shown below.', 'signupAlertBox');
                form.password.focus();
                return false;
            }

            if (!confirmPassword) {
                showAlert('error', 'Please confirm your password.', 'signupAlertBox');
                form.confirm_password.focus();
                return false;
            }
            if (password !== confirmPassword) {
                showAlert('error', 'Passwords do not match.', 'signupAlertBox');
                form.confirm_password.focus();
                return false;
            }

            const btn = form.querySelector('button[type="submit"]');
            if (btn) {
                btn.disabled = true;
                btn.innerHTML = 'Creating account...';
            }
            return true;
        }

        function setRuleStatus(elemId, isValid) {
            const el = document.getElementById(elemId);
            if (!el) return;
            if (isValid) {
                el.classList.add('valid');
                el.querySelector('.rule-icon').textContent = '✅';
            } else {
                el.classList.remove('valid');
                el.querySelector('.rule-icon').textContent = '⚪';
            }
        }

        function checkSignupPassword(pwd) {
            setRuleStatus('ruleLength', pwd.length >= 8);
            setRuleStatus('ruleUpper', /[A-Z]/.test(pwd));
            setRuleStatus('ruleLower', /[a-z]/.test(pwd));
            setRuleStatus('ruleNumber', /[0-9]/.test(pwd));
            setRuleStatus('ruleSpecial', /[!@#$%^&*()\-_=+{};:,<.>\/?~`|\[\]]/.test(pwd));
            checkPasswordMatch();
        }

        function checkPasswordMatch() {
            const pwd = document.getElementById('signupPassword').value;
            const confirm = document.getElementById('confirmPassword').value;
            const matchStatus = document.getElementById('matchStatus');
            
            if (!confirm) {
                matchStatus.style.display = 'none';
                return;
            }
            
            matchStatus.style.display = 'block';
            if (pwd === confirm) {
                matchStatus.style.color = '#16a34a';
                matchStatus.textContent = '✅ Passwords match';
            } else {
                matchStatus.style.color = '#dc2626';
                matchStatus.textContent = '❌ Passwords do not match';
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            // Keep login and registration strictly in clean light mode
            document.body.classList.remove('dark-theme');

            // Setup auto-dismiss on any server-rendered alerts
            document.querySelectorAll('.alert').forEach(alert => setupAutoDismiss(alert));
        });
    </script>
    <script src="js/pwa.js"></script>
</body>
</html>