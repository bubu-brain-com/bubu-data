<?php
/**
 * lib/auth.php — Login, 2FA, and session management.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/crypto.php';

class Auth
{
    /**
     * Start a secure session.
     */
    public static function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_trans_sid', '0');
            session_name(FORCE_SSL ? BubuApplication::SESSION_COOKIE : SESSION_NAME);
            session_set_cookie_params([
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => FORCE_SSL,
                'path' => '/',
                'domain' => '',
            ]);
            session_start();
            $now = time();
            if (
                isset($_SESSION['session_created']) &&
                ($now - $_SESSION['session_created'] >= 43200 ||
                    $now - ($_SESSION['session_seen'] ?? 0) >= 1800)
            ) {
                $_SESSION = [];
                session_regenerate_id(true);
            }
            $_SESSION['session_created'] ??= $now;
            $_SESSION['session_seen'] = $now;
        }
    }

    private static function renewLogin(): void
    {
        session_regenerate_id(true);
        $_SESSION['session_created'] = $_SESSION['session_seen'] = time();
        unset($_SESSION['csrf_token']);
    }

    /**
     * Customer login, step 1: verify email and password.
     * Returns 'ok' when a second factor is required, or 'invalid' for invalid credentials.
     */
    public static function loginStep1(string $email, string $password): string
    {
        self::startSession();
        if (!Security::auth_rate_limit('customer_password', $email)) {
            Security::rate_limit_headers(300);
            return 'invalid';
        }
        $pdo = db();
        $stmt = $pdo->prepare('SELECT * FROM customers WHERE email = ? AND activated = 1');
        $stmt->execute([$email]);
        $customer = $stmt->fetch();

        if (!$customer) {
            return 'invalid';
        }

        if (!password_verify($password, $customer['password_hash'])) {
            return 'invalid';
        }

        // Is a second factor required?
        if (empty($customer['totp_secret'])) {
            // An activated account should already have a second-factor secret.
            return 'invalid';
        }

        session_regenerate_id(true);
        $_SESSION['pending_login'] = $customer['id'];
        $_SESSION['pending_login_at'] = time();
        return 'ok';
    }

    public static function loginStep2(string $code): bool
    {
        self::startSession();
        if (!Security::auth_rate_limit('customer_totp', $_SESSION['pending_login'] ?? null)) {
            Security::rate_limit_headers(300);
            return false;
        }
        if (
            empty($_SESSION['pending_login']) ||
            time() - ($_SESSION['pending_login_at'] ?? 0) > 300
        ) {
            return false;
        }

        $pdo = db();
        $stmt = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
        $stmt->execute([$_SESSION['pending_login']]);
        $customer = $stmt->fetch();

        if (!$customer || (int) $customer['activated'] !== 1 || !$customer['totp_secret']) {
            return false;
        }

        // Decrypt the TOTP secret.
        $totpSecret = Crypto::decrypt($customer['totp_secret']);
        if ($totpSecret === false) {
            return false;
        }

        if (!TOTP::verify($totpSecret, $code)) {
            return false;
        }

        // Login succeeded.
        self::renewLogin();
        $_SESSION['customer_id'] = $customer['id'];
        $_SESSION['customer_email'] = $customer['email'];
        unset($_SESSION['pending_login'], $_SESSION['pending_login_at']);

        return true;
    }

    /**
     * Activate a customer account using the initial password and activation key.
     * Returns 'ok', 'invalid', or 'already'.
     */
    public static function activate(string $email, string $password, string $activationKey): string
    {
        $pdo = db();
        $stmt = $pdo->prepare('SELECT * FROM customers WHERE email = ?');
        $stmt->execute([$email]);
        $customer = $stmt->fetch();

        if (!$customer) {
            return 'invalid';
        }

        if ($customer['activated'] == 1) {
            return 'already';
        }

        // Verify the activation key.
        if (!hash_equals($customer['activation_key'] ?? '', $activationKey)) {
            return 'invalid';
        }

        // Verify the initial password.
        if (!password_verify($password, $customer['password_hash'])) {
            return 'invalid';
        }

        // Mark the account as activated.
        $stmt = $pdo->prepare('UPDATE customers SET activated = 1 WHERE id = ?');
        $stmt->execute([$customer['id']]);

        $_SESSION['pending_2fa_setup'] = $customer['id'];

        return 'ok';
    }

    public static function complete2FASetup(string $secret, string $code): bool
    {
        self::startSession();
        if (!Security::auth_rate_limit('customer_setup', $_SESSION['pending_2fa_setup'] ?? null)) {
            Security::rate_limit_headers(300);
            return false;
        }
        if (empty($_SESSION['pending_2fa_setup'])) {
            return false;
        }

        if (!TOTP::verify($secret, $code)) {
            return false;
        }

        $pdo = db();
        $encryptedSecret = Crypto::encrypt($secret);
        $stmt = $pdo->prepare('UPDATE customers SET totp_secret = ? WHERE id = ?');
        $stmt->execute([$encryptedSecret, $_SESSION['pending_2fa_setup']]);

        // Sign in automatically.
        self::renewLogin();
        $_SESSION['customer_id'] = $_SESSION['pending_2fa_setup'];
        $stmt = $pdo->prepare('SELECT email FROM customers WHERE id = ?');
        $stmt->execute([$_SESSION['pending_2fa_setup']]);
        $customer = $stmt->fetch();
        $_SESSION['customer_email'] = $customer['email'] ?? '';

        unset($_SESSION['pending_2fa_setup']);

        return true;
    }

    public static function isLoggedIn(): bool
    {
        self::startSession();
        if (empty($_SESSION['customer_id'])) {
            return false;
        }
        $s = db()->prepare('SELECT activated FROM customers WHERE id=?');
        $s->execute([$_SESSION['customer_id']]);
        if ((int) $s->fetchColumn() === 1) {
            return true;
        }
        unset($_SESSION['customer_id'], $_SESSION['customer_email']);
        return false;
    }

    /**
     * Return the current customer ID.
     */
    public static function customerId(): ?string
    {
        self::startSession();
        return $_SESSION['customer_id'] ?? null;
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
    }

    public static function requireLogin(): void
    {
        if (!self::isLoggedIn()) {
            header('Location: index.php');
            exit();
        }
    }

    public static function changePassword(string $oldPassword, string $newPassword): bool
    {
        $customerId = self::customerId();
        if (!$customerId) {
            return false;
        }

        $pdo = db();
        $stmt = $pdo->prepare('SELECT password_hash FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();

        if (!password_verify($oldPassword, $customer['password_hash'])) {
            return false;
        }

        $hash = password_hash($newPassword, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare('UPDATE customers SET password_hash = ? WHERE id = ?');
        return $stmt->execute([$hash, $customerId]);
    }

    /**
     * Reset 2FA by generating a new secret.
     * Requires password confirmation.
     */
    public static function reset2FA(string $password): array|false
    {
        $customerId = self::customerId();
        if (!$customerId) {
            return false;
        }

        $pdo = db();
        $stmt = $pdo->prepare('SELECT password_hash FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();

        if (!password_verify($password, $customer['password_hash'])) {
            return false;
        }

        $newSecret = TOTP::generateSecret();
        // Remove the old secret; the new secret still requires confirmation.
        $stmt = $pdo->prepare('UPDATE customers SET totp_secret = NULL WHERE id = ?');
        $stmt->execute([$customerId]);

        session_regenerate_id(true);
        unset(
            $_SESSION['customer_id'],
            $_SESSION['customer_email'],
            $_SESSION['setup_totp_secret'],
        );
        $_SESSION['pending_2fa_setup'] = $customerId;
        $_SESSION['setup_totp_secret'] = $newSecret;

        return ['secret' => $newSecret];
    }

    /**
     * Get the current customer record.
     */
    public static function currentCustomer(): ?array
    {
        $customerId = self::customerId();
        if (!$customerId) {
            return null;
        }

        $pdo = db();
        $stmt = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch();
        return $customer ?: null;
    }

    /**
     * Administrator login, step 1: verify the password.
     * Returns 'ok' when 2FA is required, 'setup' when it must be configured, or 'invalid'.
     */
    public static function adminLoginStep1(string $password): string
    {
        self::startSession();
        if (!Security::auth_rate_limit('admin_password', 'admin')) {
            Security::rate_limit_headers(300);
            return 'invalid';
        }
        if (!password_verify($password, ADMIN_PASSWORD_HASH)) {
            return 'invalid';
        }

        self::startSession();
        session_regenerate_id(true);
        $_SESSION['admin_pending'] = true;
        $_SESSION['admin_pending_at'] = time();

        // Check whether administrator 2FA is already configured.
        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT setup_complete, totp_secret FROM admin_settings WHERE id = 1',
        );
        $stmt->execute();
        $admin = $stmt->fetch();

        if (!$admin || !$admin['setup_complete'] || empty($admin['totp_secret'])) {
            return 'setup';
        }

        return 'ok';
    }

    public static function adminLoginStep2(string $code): bool
    {
        self::startSession();
        if (!Security::auth_rate_limit('admin_totp', 'admin')) {
            Security::rate_limit_headers(300);
            return false;
        }
        if (
            empty($_SESSION['admin_pending']) ||
            time() - ($_SESSION['admin_pending_at'] ?? 0) > 300
        ) {
            return false;
        }

        $pdo = db();
        $stmt = $pdo->prepare(
            'SELECT totp_secret FROM admin_settings WHERE id = 1 AND setup_complete = 1',
        );
        $stmt->execute();
        $admin = $stmt->fetch();

        if (!$admin || empty($admin['totp_secret'])) {
            return false;
        }

        $totpSecret = Crypto::decrypt($admin['totp_secret']);
        if ($totpSecret === false) {
            return false;
        }

        if (!TOTP::verify($totpSecret, $code)) {
            return false;
        }

        self::renewLogin();
        $_SESSION['is_admin'] = true;
        unset($_SESSION['admin_pending'], $_SESSION['admin_pending_at']);
        return true;
    }

    public static function completeAdmin2FASetup(string $secret, string $code): bool
    {
        self::startSession();
        if (!Security::auth_rate_limit('admin_setup', 'admin')) {
            Security::rate_limit_headers(300);
            return false;
        }
        if (
            empty($_SESSION['admin_pending']) ||
            time() - ($_SESSION['admin_pending_at'] ?? 0) > 300
        ) {
            return false;
        }

        if (!TOTP::verify($secret, $code)) {
            return false;
        }

        $pdo = db();
        $encryptedSecret = Crypto::encrypt($secret);
        // Create or update admin_settings.
        $stmt = $pdo->prepare('SELECT id FROM admin_settings WHERE id = 1');
        $stmt->execute();
        $exists = (bool) $stmt->fetch();
        if ($exists) {
            $stmt = $pdo->prepare(
                'UPDATE admin_settings SET totp_secret = ?, setup_complete = 1 WHERE id = 1',
            );
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO admin_settings (id, totp_secret, setup_complete, created) VALUES (1, ?, 1, ?)',
            );
        }
        $stmt->execute($exists ? [$encryptedSecret] : [$encryptedSecret, time()]);

        self::renewLogin();
        $_SESSION['is_admin'] = true;
        unset($_SESSION['admin_pending'], $_SESSION['admin_pending_at']);
        return true;
    }

    /**
     * Reset administrator 2FA using a new secret.
     */
    public static function resetAdmin2FA(string $password): array|false
    {
        if (!password_verify($password, ADMIN_PASSWORD_HASH)) {
            return false;
        }

        $pdo = db();
        $stmt = $pdo->prepare(
            'UPDATE admin_settings SET totp_secret = NULL, setup_complete = 0 WHERE id = 1',
        );
        $stmt->execute();

        self::startSession();
        session_regenerate_id(true);
        unset($_SESSION['is_admin']);
        $_SESSION['admin_pending'] = true;
        $_SESSION['admin_pending_at'] = time();
        return ['secret' => TOTP::generateSecret()];
    }

    public static function isAdmin(): bool
    {
        self::startSession();
        return !empty($_SESSION['is_admin']);
    }

}
