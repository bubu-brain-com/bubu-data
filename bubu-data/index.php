<?php
/**
 * index.php — Sign-in, activation and two-factor setup
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/ui.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/totp.php';
require_once __DIR__ . '/lib/oauth-login.php';

// Require HTTPS
enforce_ssl();

Auth::startSession();
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
$oauthFlowId = oauth_login_request_id();
$oauthFlowInvalid = $oauthFlowId !== '' && !oauth_login_exists($oauthFlowId);
$oauthError =
    'This connection request has expired. Start the connection again in your MCP client. No connection was completed.';

// Logout
if (($_POST['action'] ?? ($_GET['action'] ?? '')) === 'logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Security::csrf_check()) {
        http_response_code($_SERVER['REQUEST_METHOD'] === 'POST' ? 403 : 405);
        header('Allow: POST');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Use the Sign out button in BUBU DATA.';
        exit();
    }
    Auth::logout();
    header('Location: index.php');
    exit();
}

// Continue an existing signed-in session
if (Auth::isLoggedIn() && !$oauthFlowInvalid) {
    $destination = oauth_login_destination($oauthFlowId);
    if ($destination !== null) {
        session_write_close();
        header('Location: ' . $destination);
        exit();
    }
    $oauthFlowInvalid = true;
}

// Cancel only a pending login; never weaken an established account session or OAuth validation.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_login') {
    if (!Security::csrf_check()) {
        http_response_code(403);
        exit('This form has expired. Reload the page and try again.');
    }
    unset(
        $_SESSION['pending_login'],
        $_SESSION['pending_2fa_setup'],
        $_SESSION['pending_2fa_email'],
        $_SESSION['setup_totp_secret'],
    );
    session_regenerate_id(true);
    header(
        'Location: index.php' .
            ($oauthFlowId !== '' ? '?oauth_flow=' . rawurlencode($oauthFlowId) : ''),
    );
    exit();
}
// Restore a pending two-factor setup
$show2FASetup = !empty($_SESSION['pending_2fa_setup']);
$setupSecret = null;
$setupQR = null;
$show2FAVerify = !empty($_SESSION['pending_login']);

if ($show2FASetup && $_SERVER['REQUEST_METHOD'] === 'GET') {
    // Generate a setup secret if needed
    if (empty($_SESSION['setup_totp_secret'])) {
        $_SESSION['setup_totp_secret'] = TOTP::generateSecret();
    }
    $setupSecret = $_SESSION['setup_totp_secret'];
    $customerEmail = $_SESSION['pending_2fa_email'] ?? 'user';
    $setupQR = TOTP::getOTPAuthURI('BUBU-DATA:' . $customerEmail, $setupSecret);
}

$error = $oauthFlowInvalid ? $oauthError : '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$oauthFlowInvalid) {
    $action = $_POST['action'] ?? '';

    if (!Security::csrf_check()) {
        $error = 'This form has expired. Reload the page and try again.';
    } elseif ($action === 'login_step1') {
        // Sign-in step one: email and password
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';

        if (!Security::rate_limit('login', 5, 300)) {
            Security::rate_limit_headers(300);
            $error = 'Too many sign-in attempts. Try again in five minutes.';
        } else {
            $result = Auth::loginStep1($email, $password);
            if ($result === 'ok') {
                // Request the authenticator code
                $show2FASetup = false;
                $show2FAVerify = true;
            } else {
                $error = 'Incorrect email address or password.';
            }
        }
    } elseif ($action === 'login_step2') {
        // Sign-in step two: authenticator code
        $code = trim($_POST['totp_code'] ?? '');
        if (Auth::loginStep2($code)) {
            $destination = oauth_login_destination($oauthFlowId);
            if ($destination !== null) {
                session_write_close();
                header('Location: ' . $destination);
                exit();
            }
            $oauthFlowInvalid = true;
            $error = $oauthError;
        } else {
            $error = 'Incorrect verification code.';
            $show2FAVerify = true;
        }
    } elseif ($action === 'activate') {
        // Activation: email, initial password and activation key
        $email = trim($_POST['email'] ?? '');
        $password = $_POST['password'] ?? '';
        $activationKey = trim($_POST['activation_key'] ?? '');

        if (!Security::rate_limit('activate', 5, 300)) {
            Security::rate_limit_headers(300);
            $error = 'Too many attempts. Try again in five minutes.';
        } else {
            $result = Auth::activate($email, $password, $activationKey);
            if ($result === 'ok') {
                // Load the email address for two-factor setup
                $pdo = db();
                $stmt = $pdo->prepare('SELECT email FROM customers WHERE id = ?');
                $stmt->execute([$_SESSION['pending_2fa_setup']]);
                $cust = $stmt->fetch();
                $_SESSION['pending_2fa_email'] = $cust['email'] ?? '';

                // Generate the setup secret immediately
                if (empty($_SESSION['setup_totp_secret'])) {
                    $_SESSION['setup_totp_secret'] = TOTP::generateSecret();
                }
                $setupSecret = $_SESSION['setup_totp_secret'];
                $setupQR = TOTP::getOTPAuthURI(
                    'BUBU-DATA:' . ($cust['email'] ?? 'user'),
                    $setupSecret,
                );

                $success = 'Account activated. Set up two-factor authentication to continue.';
                $show2FASetup = true;
            } elseif ($result === 'already') {
                $error = 'This account is already active. Sign in to continue.';
            } else {
                $error =
                    'Activation failed. Check your email, initial password and activation key.';
            }
        }
    } elseif ($action === 'complete_2fa') {
        // Complete two-factor setup
        $code = trim($_POST['totp_code'] ?? '');
        $secret = $_SESSION['setup_totp_secret'] ?? '';

        if (Auth::complete2FASetup($secret, $code)) {
            unset($_SESSION['setup_totp_secret']);
            $destination = oauth_login_destination($oauthFlowId);
            if ($destination !== null) {
                session_write_close();
                header('Location: ' . $destination);
                exit();
            }
            $oauthFlowInvalid = true;
            $error = $oauthError;
        } else {
            $error = 'Incorrect verification code. Check your authenticator and try again.';
            $show2FASetup = true;
            $setupSecret = $_SESSION['setup_totp_secret'] ?? '';
            $setupQR = TOTP::getOTPAuthURI(
                'BUBU-DATA:' . ($_SESSION['pending_2fa_email'] ?? 'user'),
                $setupSecret,
            );
        }
    }
}

$csrfToken = Security::csrf_token();
?>
<!DOCTYPE html>
<html lang="en-US">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>BUBU DATA — Sign in</title>
<?php ui_styles(); ?>
<meta name="theme-color" content="#f5f6f8">
<link rel="manifest" href="manifest.json">
<link rel="apple-touch-icon" href="assets/brand/favicon/apple-touch-icon.png">
<link rel="icon" type="image/svg+xml" href="assets/brand/favicon/favicon.svg">
<link rel="icon" href="assets/brand/favicon/favicon.ico" sizes="any">
</head>
<body class="auth-page">

<main class="auth-container" id="main-content">
    <div class="auth-card">
      <div class="auth-logo">
           <img src="assets/brand/logos/brand-mark-color.svg" alt="BUBU DATA" class="logo-img-lg" width="72" height="64">
           <h1>BUBU <em>DATA</em></h1>
          <p class="auth-subtitle">Your files. Your agents. Your workspace.</p>
      </div>

<?php if (
    $oauthFlowId !== '' &&
    !$oauthFlowInvalid
): ?><p class="alert alert-info" role="status">Connect your client. After two-factor verification, you will return to your client automatically.</p><?php endif; ?>
<?php if ($error): ?>
        <div role="alert" class="alert alert-error"><?= Security::e($error) ?></div>
<?php endif; ?>
<?php if ($success): ?>
        <div role="status" class="alert alert-success"><?= Security::e($success) ?></div>
<?php endif; ?>

<?php if ($oauthFlowInvalid): ?>
<p class="auth-hint">Return to your MCP client and start a new connection request.</p>
<p><a class="btn btn-secondary" href="index.php">Open BUBU DATA</a></p>
<?php elseif ($show2FASetup): ?>
        <h2>Set up two-factor authentication</h2>
        <p class="auth-hint">Scan this QR code with a TOTP authenticator app.</p>
        
        <div class="qr-section">
            <div id="qrcode"></div>
            <div class="secret-display">
                <p>Or enter this setup key manually:</p>
                <code class="totp-secret" tabindex="0"><?= Security::e($setupSecret ?? '') ?></code>
            </div>
        </div>
        
        <form method="POST" action="index.php">
            <input type="hidden" name="oauth_flow" value="<?= Security::e($oauthFlowId) ?>">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="complete_2fa">
            <div class="form-group">
                <label for="totp_code">Verification code (6 digits)</label>
                <input type="text" id="totp_code" name="totp_code" 
                       pattern="[0-9]{6}" maxlength="6" 
                       placeholder="123456" required autofocus
                       inputmode="numeric" autocomplete="one-time-code">
            </div>
            <button type="submit" class="btn btn-primary btn-full">Enable two-factor authentication</button>
        </form>

<?php elseif (!empty($show2FAVerify)): ?>
        <h2>Verify your identity</h2>
        <p class="auth-hint">Enter the six-digit code from your authenticator app.</p>
        
        <form method="POST" action="index.php">
            <input type="hidden" name="oauth_flow" value="<?= Security::e($oauthFlowId) ?>">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="login_step2">
            <div class="form-group">
                <label for="totp_code">Verification code</label>
                <input type="text" id="totp_code" name="totp_code" 
                       pattern="[0-9]{6}" maxlength="6" 
                       placeholder="123456" required autofocus
                       inputmode="numeric" autocomplete="one-time-code">
            </div>
            <button type="submit" class="btn btn-primary btn-full">Sign in</button>
        </form>
        <form method="post" action="index.php<?= $oauthFlowId !== ''
            ? '?oauth_flow=' . rawurlencode($oauthFlowId)
            : '' ?>" class="auth-footer"><input type="hidden" name="csrf_token" value="<?= $csrfToken ?>"><input type="hidden" name="action" value="cancel_login"><button type="submit" class="btn btn-secondary">Back to sign-in</button></form>
        <p class="brand-footer">BUBU DATA · powered by <a href="https://swarmworx.com" target="_blank" rel="noopener noreferrer">swarmworx.com</a></p>

<?php else: ?>
        <h2>Sign in</h2>
        <form method="POST" action="index.php">
            <input type="hidden" name="oauth_flow" value="<?= Security::e($oauthFlowId) ?>">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="login_step1">
            <div class="form-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" required autofocus
                       placeholder="you@example.com" autocomplete="username" autocapitalize="none" spellcheck="false">
            </div>
            <div class="form-group">
                <label for="password">Password</label>
                <input type="password" id="password" name="password" required
                       placeholder="••••••••" autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-primary btn-full">Continue</button>
        </form>

        <details class="activation-panel" <?= ($_POST['action'] ?? '') === 'activate'
            ? 'open'
            : '' ?>><summary>Activate an account</summary>

        <h2>Activate account</h2>
        <p class="auth-hint">Use the initial password and activation key provided by your administrator.</p>
        <form method="POST" action="index.php">
            <input type="hidden" name="oauth_flow" value="<?= Security::e($oauthFlowId) ?>">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="activate">
            <div class="form-group">
                <label for="act_email">Email</label>
                <input type="email" id="act_email" name="email" required
                       placeholder="you@example.com" autocomplete="username" autocapitalize="none" spellcheck="false">
            </div>
            <div class="form-group">
                <label for="act_password">Initial password</label>
                <input type="password" id="act_password" name="password" required
                       placeholder="••••••••" autocomplete="current-password">
            </div>
            <div class="form-group">
                <label for="act_key">Activation key</label>
                <input type="text" id="act_key" name="activation_key" required
                       placeholder="XXXX-XXXX-XXXX">
            </div>
            <button type="submit" class="btn btn-secondary btn-full">Activate account</button>
        </form></details>
<?php endif; ?>
<div class="auth-help"><details><summary>Help with sign-in and verification</summary><p>To activate your account, ask your administrator for your email address, initial password and activation key. You will then set up an authenticator app.</p><p>If a code is rejected, check your phone clock and use the current code. If you have lost your authenticator, contact your administrator.</p></details></div>
    </div>
</main>

<script src="<?= Security::e(ui_asset('assets/qrcode.min.js')) ?>"></script>
<script nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>">
(function() {
    var qrData = <?= json_encode(
        $setupQR ?? '',
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
    ) ?>;
    if (qrData && document.getElementById('qrcode')) {
        var qr = qrcode(0, 'M');
        qr.addData(qrData);
        qr.make();
        document.getElementById('qrcode').innerHTML = qr.createSvgTag({cellSize: 5, margin: 2});
    }
})();
</script>

<script src="<?= Security::e(ui_asset('assets/ui.js')) ?>" defer></script>
</body>
</html>
