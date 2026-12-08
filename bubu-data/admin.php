<?php
/**
 * admin.php — Operator account management with password and two-factor authentication
 *
 * Sign-in flow:
 * 1. Administrator password from private configuration
 * 2. First sign-in: scan a QR code and verify an authenticator code
 *    Later sign-ins: verify a six-digit authenticator code
 * 3. Account management
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/ui.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/totp.php';
require_once __DIR__ . '/lib/operator.php';

// Require HTTPS
enforce_ssl();

Auth::startSession();
header('Cache-Control: no-store, private');

$message = '';
$error = '';

// Logout
if (($_POST['action'] ?? ($_GET['action'] ?? '')) === 'admin_logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Security::csrf_check()) {
        http_response_code($_SERVER['REQUEST_METHOD'] === 'POST' ? 403 : 405);
        header('Allow: POST');
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Use the Sign out button in BUBU DATA.';
        exit();
    }
    if (Auth::isAdmin()) {
        Audit::operator('sign_out');
    }
    $_SESSION = [];
    session_destroy();
    header('Location: admin.php');
    exit();
}

// Step one: administrator password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'admin_login') {
    if (!Security::csrf_check()) {
        $error = 'This form has expired. Reload the page and try again.';
    } else {
        $password = $_POST['admin_password'] ?? '';
        $result = Auth::adminLoginStep1($password);
        if ($result === 'invalid') {
            $error = 'Incorrect administrator password.';
        } elseif ($result === 'setup') {
            // Generate a secret for first-time two-factor setup
            if (empty($_SESSION['admin_setup_secret'])) {
                $_SESSION['admin_setup_secret'] = TOTP::generateSecret();
            }
            $showAdmin2FASetup = true;
        }
        // Show the verification form when the result is 'ok'
    }
}

// Step two: complete first-time two-factor setup
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    ($_POST['action'] ?? '') === 'admin_complete_2fa_setup'
) {
    if (!Security::csrf_check()) {
        $error = 'This form has expired. Reload the page and try again.';
    } else {
        $code = trim($_POST['totp_code'] ?? '');
        $secret = $_SESSION['admin_setup_secret'] ?? '';
        if (Auth::completeAdmin2FASetup($secret, $code)) {
            Audit::operator('two_factor_setup');
            unset($_SESSION['admin_setup_secret']);
            header('Location: admin.php');
            exit();
        } else {
            $error = 'Incorrect verification code. Check your authenticator and try again.';
            $showAdmin2FASetup = true;
        }
    }
}

// Step two: verify an existing authenticator
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'admin_2fa_verify') {
    if (!Security::csrf_check()) {
        $error = 'This form has expired. Reload the page and try again.';
    } else {
        $code = trim($_POST['totp_code'] ?? '');
        if (Auth::adminLoginStep2($code)) {
            Audit::operator('sign_in');
            header('Location: admin.php');
            exit();
        } else {
            $error = 'Incorrect verification code.';
            $showAdmin2FA = true;
        }
    }
}

// Restore the pending authenticator step
if (!Auth::isAdmin() && !empty($_SESSION['admin_pending']) && !isset($showAdmin2FASetup)) {
    // Determine whether setup or verification is required
    $pdo = db();
    $stmt = $pdo->prepare('SELECT setup_complete, totp_secret FROM admin_settings WHERE id = 1');
    $stmt->execute();
    $admin = $stmt->fetch();
    if ($admin && $admin['setup_complete'] && !empty($admin['totp_secret'])) {
        $showAdmin2FA = true;
    } else {
        if (empty($_SESSION['admin_setup_secret'])) {
            $_SESSION['admin_setup_secret'] = TOTP::generateSecret();
        }
        $showAdmin2FASetup = true;
    }
}

if (Auth::isAdmin() && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Security::csrf_check()) {
        $error = 'This form has expired. Reload the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        try {
            $result = operator_action($action, $_POST);
            $message = $result['message'];
            if (!empty($result['setup'])) {
                $showAdmin2FASetup = true;
            }
        } catch (DomainException $exception) {
            http_response_code($exception->getCode() ?: 400);
            $error = $exception->getMessage();
        } catch (Throwable $exception) {
            http_response_code(500);
            error_log('BUBU operator action failed: ' . get_class($exception));
            $error = 'The change could not be completed. No account data was changed.';
        }
    }
}

// Load accounts
$customers = [];
if (Auth::isAdmin()) {
    $pdo = db();
    $stmt = $pdo->query('SELECT c.*, 
        (SELECT COUNT(*) FROM agent_tokens WHERE customer_id = c.id) as agent_count,
        (SELECT COUNT(*) FROM files WHERE customer_id = c.id AND name != ".folder") as file_count,
        (SELECT COALESCE(SUM(size), 0) FROM files WHERE customer_id = c.id AND name != ".folder") as storage_used
        FROM customers c ORDER BY c.created DESC');
    $customers = $stmt->fetchAll();
}

$csrfToken = Security::csrf_token();
?>
<!DOCTYPE html>
<html lang="en-US">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>BUBU DATA — Admin</title>
<?php ui_styles(); ?>
<meta name="theme-color" content="#f5f6f8">
<link rel="apple-touch-icon" href="assets/brand/favicon/apple-touch-icon.png">
<link rel="icon" type="image/svg+xml" href="assets/brand/favicon/favicon.svg">
<link rel="icon" href="assets/brand/favicon/favicon.ico" sizes="any">
</head>
<body class="<?= Auth::isAdmin() ? 'admin-page' : 'auth-page' ?>">

<main class="<?= Auth::isAdmin() ? 'admin-container' : 'auth-container' ?>" id="main-content">
    <div class="<?= Auth::isAdmin() ? 'admin-card' : 'auth-card' ?>">
        
<?php if (Auth::isAdmin()): ?>
        <div class="admin-header">
           <h1>Account administration</h1>
           <img src="assets/brand/logos/brand-mark-color.svg" alt="BUBU DATA" class="logo-img admin-brand-mark">
            <form method="post" action="admin.php"><input type="hidden" name="csrf_token" value="<?= $csrfToken ?>"><input type="hidden" name="action" value="admin_logout"><button type="submit" class="btn btn-secondary btn-sm">Sign out</button></form>
        </div>

<?php if ($message): ?>
        <div role="status" class="alert alert-success message-lines"><?= htmlspecialchars($message, ENT_QUOTES | ENT_HTML5, 'UTF-8') ?></div>
<?php endif; ?>
<?php if ($error): ?>
        <div role="alert" class="alert alert-error"><?= Security::e($error) ?></div>
<?php endif; ?>

        <details class="account-create"><summary class="btn btn-primary">Create an account</summary><h2>Create an account</h2>
        <form method="POST" action="admin.php" class="admin-form">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="create_customer">
            <div class="form-row">
                <div class="form-group">
                    <label for="customer-email">Email</label>
                    <input type="email" name="email" required placeholder="user@example.com" id="customer-email" autocomplete="username" autocapitalize="none" spellcheck="false">
                </div>
                <div class="form-group">
                    <label for="customer-start-password">Initial password</label>
                    <input type="password" name="start_password" autocomplete="new-password" required minlength="8" placeholder="At least eight characters" id="customer-start-password">
                </div>
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="customer-plan">Plan</label>
                    <select name="plan" id="customer-plan">
                        <option value="business">Business (5 GiB default)</option>
                        <option value="pro">Pro (10 GiB default)</option>
                        <option value="starter">Starter (1 GiB default)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="customer-storage-limit">Storage limit (bytes)</label>
                    <input type="number" name="storage_limit" value="<?= DEFAULT_STORAGE_LIMIT ?>" min="1048576" id="customer-storage-limit">
                </div>
            </div>
            <button type="submit" class="btn btn-primary">Create account</button>
        </form>

        </details><hr class="admin-divider">

        <h2>Accounts (<?= count($customers) ?>)</h2>
<?php if (empty($customers)): ?>
        <p class="empty-state">No accounts yet.</p>
<?php else: ?>
        <table class="data-table">
            <thead>
                <tr>
                    <th>Email</th>
                    <th>Status</th>
                    <th>Plan</th>
                    <th>Agents</th>
                    <th>Files</th>
                    <th>Storage</th>
                    <th>Activation key</th>
                    <th>Created</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
<?php foreach ($customers as $c): ?>
                <tr>
                    <td><?= Security::e($c['email']) ?></td>
                    <td>
<?php if ($c['activated'] == -1): ?>
                        <span class="badge badge-danger">Suspended</span>
<?php elseif ($c['activated'] == 0): ?>
                        <span class="badge badge-warning">Not activated</span>
<?php else: ?>
                        <span class="badge badge-success">Active</span>
<?php endif; ?>
                    </td>
                    <td><?= Security::e($c['plan']) ?></td>
                    <td><?= (int) $c['agent_count'] ?></td>
                    <td><?= (int) $c['file_count'] ?></td>
                    <td><?= ui_format_size((int) $c['storage_used']) ?> / <?= ui_format_size(
     (int) $c['storage_limit'],
 ) ?></td>
                    <td><code><?= Security::e($c['activation_key'] ?? '—') ?></code></td>
                    <td><?= date('Y-m-d H:i', (int) $c['created']) ?></td>
                    <td class="actions">
<?php if ($c['activated'] != -1): ?>
                        <form method="POST" action="admin.php" class="inline-action">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                            <input type="hidden" name="action" value="toggle_block">
                            <input type="hidden" name="customer_id" value="<?= Security::e(
                                $c['id'],
                            ) ?>">
                            <button type="submit" class="btn-icon" aria-label="Suspend account" title="Suspend account" data-confirm="Suspend this account? Connected clients will lose access."><?= ui_icon(
                                'lock',
                            ) ?></button>
                        </form>
<?php else: ?>
                        <form method="POST" action="admin.php" class="inline-action">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                            <input type="hidden" name="action" value="toggle_block">
                            <input type="hidden" name="customer_id" value="<?= Security::e(
                                $c['id'],
                            ) ?>">
                            <button type="submit" class="btn-icon" aria-label="Reactivate account" title="Reactivate account"><?= ui_icon(
                                'lock',
                            ) ?></button>
                        </form>
<?php endif; ?>
                        <?php if ($c['activated'] == 0): ?>
                        <form method="POST" action="admin.php" class="inline-action">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                            <input type="hidden" name="action" value="regenerate_activation">
                            <input type="hidden" name="customer_id" value="<?= Security::e(
                                $c['id'],
                            ) ?>">
                            <button type="submit" class="btn-icon" aria-label="New activation key" title="New activation key">🔄</button>
                        </form>
                        <?php endif; ?>
                        <form method="POST" action="admin.php" class="inline-action">
                            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                            <input type="hidden" name="action" value="delete_customer">
                            <input type="hidden" name="customer_id" value="<?= Security::e(
                                $c['id'],
                            ) ?>">
                            <button type="submit" class="btn-icon btn-delete" aria-label="Delete" title="Delete" data-confirm="Permanently delete this account and all its data? This cannot be undone."><?= ui_icon(
                                'trash',
                            ) ?></button>
                        </form>
                    </td>
                </tr>
                <tr class="customer-details-row">
                    <td colspan="9" class="customer-details">
                        <details>
                            <summary>Edit storage, plan and password</summary>
                            <div class="customer-edit-forms">
                                <form method="POST" action="admin.php" class="inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                    <input type="hidden" name="action" value="update_storage_limit">
                                    <input type="hidden" name="customer_id" value="<?= Security::e(
                                        $c['id'],
                                    ) ?>">
                                    <label>Storage limit (bytes):</label>
                                    <input type="number" name="storage_limit" value="<?= (int) $c[
                                        'storage_limit'
                                    ] ?>" min="1048576" step="1048576">
                                    <button type="submit" class="btn btn-secondary btn-sm">Save</button>
                                </form>
                                <form method="POST" action="admin.php" class="inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                    <input type="hidden" name="action" value="update_plan">
                                    <input type="hidden" name="customer_id" value="<?= Security::e(
                                        $c['id'],
                                    ) ?>">
                                    <label>Plan:</label>
                                    <select name="plan">
                                        <option value="starter" <?= $c['plan'] === 'starter'
                                            ? 'selected'
                                            : '' ?>>Starter (1 GiB default)</option>
                                        <option value="business" <?= $c['plan'] === 'business'
                                            ? 'selected'
                                            : '' ?>>Business (5 GiB default)</option>
                                        <option value="pro" <?= $c['plan'] === 'pro'
                                            ? 'selected'
                                            : '' ?>>Pro (10 GiB default)</option>
                                    </select>
                                    <button type="submit" class="btn btn-secondary btn-sm">Update plan</button>
                                </form>
                                <form method="POST" action="admin.php" class="inline-form">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                    <input type="hidden" name="action" value="reset_customer_password">
                                    <input type="hidden" name="customer_id" value="<?= Security::e(
                                        $c['id'],
                                    ) ?>">
                                    <label>New password:</label>
                                    <input type="password" name="new_password" autocomplete="new-password" minlength="8" placeholder="At least eight characters">
                                    <button type="submit" class="btn btn-secondary btn-sm">Reset password</button>
                                </form>
                            </div>
                        </details>
                    </td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table>
<?php endif; ?>

        <hr class="admin-divider">
        
        <h2>Reset administrator authenticator</h2>
        <form method="POST" action="admin.php" class="admin-form admin-security-form">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="admin_reset_2fa">
            <div class="form-group">
                <label for="admin-confirm-password">Confirm administrator password</label>
                <input type="password" name="admin_password_confirm" required placeholder="••••••••••••" id="admin-confirm-password" autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-secondary btn-sm" data-confirm="Reset your administrator authenticator? You will need to complete setup again.">Reset authenticator</button>
        </form>

        <hr class="admin-divider">
        <p class="admin-footer">
            <a href="index.php">Account sign-in</a>
             · BUBU DATA · powered by <a href="https://swarmworx.com" target="_blank" rel="noopener noreferrer">swarmworx.com</a>
        </p>

<?php elseif (isset($showAdmin2FASetup)): ?>
        <div class="auth-logo">
            <img src="assets/brand/logos/brand-mark-color.svg" alt="BUBU DATA" class="logo-img-lg">
            <h1>Set up administrator verification</h1>
            <p class="auth-subtitle">Set up two-factor authentication before continuing.</p>
        </div>

<?php if ($error): ?>
        <div role="alert" class="alert alert-error"><?= Security::e($error) ?></div>
<?php endif; ?>

<?php
$setupSecret = $_SESSION['admin_setup_secret'] ?? '';
$setupQR = TOTP::getOTPAuthURI('BUBU-DATA:admin', $setupSecret);
?>
        <div class="totp-setup">
            <div class="qr-container">
                <div id="qrcode"></div>
            </div>
            <div class="totp-instructions">
                <p><strong>1.</strong> Open your TOTP authenticator app.</p>
                <p><strong>2.</strong> Scan the QR code.</p>
                <p><strong>3.</strong> Enter the six-digit verification code.</p>
                <p class="totp-manual">Manual setup key: <code class="totp-secret" tabindex="0"><?= Security::e(
                    $setupSecret,
                ) ?></code></p>
            </div>
        </div>

        <form method="POST" action="admin.php">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="admin_complete_2fa_setup">
            <div class="form-group">
                <label for="totp_code">Verification code (6 digits)</label>
                <input type="text" id="totp_code" name="totp_code" 
                       pattern="[0-9]{6}" maxlength="6" required autofocus
                       placeholder="000000" inputmode="numeric">
            </div>
            <button type="submit" class="btn btn-primary btn-full">Enable two-factor authentication</button>
        </form>

<?php elseif (isset($showAdmin2FA) || !empty($_SESSION['admin_pending'])): ?>
        <div class="auth-logo">
            <img src="assets/brand/logos/brand-mark-color.svg" alt="BUBU DATA" class="logo-img-lg">
            <h1>Verify administrator sign-in</h1>
            <p class="auth-subtitle">Enter the six-digit code from your authenticator app.</p>
        </div>

<?php if ($error): ?>
        <div role="alert" class="alert alert-error"><?= Security::e($error) ?></div>
<?php endif; ?>

        <form method="POST" action="admin.php">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="admin_2fa_verify">
            <div class="form-group">
                <label for="totp_code">Verification code</label>
                <input type="text" id="totp_code" name="totp_code" 
                       pattern="[0-9]{6}" maxlength="6" required autofocus
                       placeholder="000000" inputmode="numeric">
            </div>
            <button type="submit" class="btn btn-primary btn-full">Sign in</button>
        </form>

<?php else: ?>
        <div class="auth-logo">
            <img src="assets/brand/logos/brand-mark-color.svg" alt="BUBU DATA" class="logo-img-lg">
            <h1>Administrator sign-in</h1>
            <p class="auth-subtitle">Protected by password and two-factor authentication</p>
        </div>

<?php if ($error): ?>
        <div role="alert" class="alert alert-error"><?= Security::e($error) ?></div>
<?php endif; ?>

        <form method="POST" action="admin.php">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="admin_login">
            <div class="form-group">
                <label for="admin_password">Administrator password</label>
                <input type="password" id="admin_password" name="admin_password" required autofocus
                       placeholder="••••••••••••" autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-primary btn-full">Continue</button>
        </form>

<?php endif; ?>
<?php if (Auth::isAdmin()): ?>
        <section aria-labelledby="operatorActivityTitle">
            <h2 id="operatorActivityTitle">Operator activity</h2>
            <p>The latest 50 completed administrator actions. Entries remain after an account is deleted.</p>
            <table><thead><tr><th scope="col">Time (UTC)</th><th scope="col">Action</th><th scope="col">Account ID</th></tr></thead><tbody>
<?php foreach (Audit::operatorHistory() as $entry): ?>
                <tr><td><?= Security::e(
                    gmdate('Y-m-d H:i:s', $entry['timestamp']),
                ) ?></td><td><?= Security::e($entry['action']) ?></td><td><?= Security::e(
    $entry['customer_id'],
) ?></td></tr>
<?php endforeach; ?>
            </tbody></table>
        </section>
<?php endif; ?>
    </div>
</main>

<script src="<?= Security::e(ui_asset('assets/qrcode.min.js')) ?>"></script>
<script nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>">
(function() {
    var qrData = <?= json_encode(
        $setupQR ?? '',
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
    ) ?>;
    if (qrData) {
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
