<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/audit.php';

/** Account changes and their operator audit entry commit together. */
function operator_action(string $action, array $input): array
{
    if (!Auth::isAdmin()) {
        throw new DomainException('Administrator sign-in is required.', 403);
    }
    foreach ($input as $key => $value) {
        if (!is_string($value)) {
            throw new DomainException('Invalid form field: ' . $key, 400);
        }
    }
    $actions = [
        'create_customer',
        'toggle_block',
        'delete_customer',
        'regenerate_activation',
        'update_storage_limit',
        'update_plan',
        'reset_customer_password',
        'admin_reset_2fa',
    ];
    if (!in_array($action, $actions, true)) {
        throw new DomainException('Unknown operator action.', 400);
    }
    $pdo = db();
    $session = $_SESSION;
    $pdo->beginTransaction();
    try {
        $customerId = $input['customer_id'] ?? '';
        $customer = null;
        if (!in_array($action, ['create_customer', 'admin_reset_2fa'], true)) {
            $select = $pdo->prepare('SELECT * FROM customers WHERE id = ?');
            $select->execute([$customerId]);
            $customer = $select->fetch();
            if (!$customer) {
                throw new DomainException('Account not found.', 404);
            }
        }
        $result = [];
        switch ($action) {
            case 'create_customer':
                $email = trim($input['email'] ?? '');
                $password = $input['start_password'] ?? '';
                $plan = $input['plan'] ?? 'business';
                $limit = filter_var(
                    $input['storage_limit'] ?? (string) DEFAULT_STORAGE_LIMIT,
                    FILTER_VALIDATE_INT,
                );
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw new DomainException('Enter a valid email address.', 400);
                }
                if (strlen($password) < 8) {
                    throw new DomainException(
                        'The initial password must contain at least eight characters.',
                        400,
                    );
                }
                if (!in_array($plan, ['starter', 'business', 'pro'], true)) {
                    throw new DomainException('Invalid plan.', 400);
                }
                if ($limit === false || $limit < 1048576) {
                    throw new DomainException('The storage limit must be at least 1 MiB.', 400);
                }
                $select = $pdo->prepare('SELECT 1 FROM customers WHERE email = ?');
                $select->execute([$email]);
                if ($select->fetchColumn()) {
                    throw new DomainException('This email address is already registered.', 409);
                }
                $customerId = db_generate_id();
                $key = strtoupper(implode('-', str_split(bin2hex(random_bytes(6)), 4)));
                $insert = $pdo->prepare(
                    'INSERT INTO customers (id,email,password_hash,activated,activation_key,storage_limit,plan,created) VALUES (?,?,?,0,?,?,?,?)',
                );
                $insert->execute([
                    $customerId,
                    $email,
                    password_hash($password, PASSWORD_BCRYPT),
                    $key,
                    $limit,
                    $plan,
                    time(),
                ]);
                $result[
                    'message'
                ] = "Account created.\nEmail: $email\nActivation key: $key\nInitial password: as entered";
                break;
            case 'toggle_block':
                $state = (int) $customer['activated'];
                if (!in_array($state, [1, -1], true)) {
                    throw new DomainException('Only active accounts can be suspended.', 400);
                }
                $pdo->prepare('UPDATE customers SET activated = ? WHERE id = ?')->execute([
                    -$state,
                    $customerId,
                ]);
                $result['message'] = $state === 1 ? 'Account suspended.' : 'Account reactivated.';
                break;
            case 'delete_customer':
                foreach (
                    [
                        'oauth_auth_codes',
                        'oauth_access_tokens',
                        'oauth_refresh_tokens',
                        'upload_artifacts',
                        'large_uploads',
                    ]
                    as $table
                ) {
                    $exists = $pdo->prepare(
                        "SELECT 1 FROM sqlite_master WHERE type='table' AND name=?",
                    );
                    $exists->execute([$table]);
                    if ($exists->fetchColumn()) {
                        $pdo->prepare("DELETE FROM $table WHERE customer_id = ?")->execute([
                            $customerId,
                        ]);
                    }
                }
                foreach (['agent_tokens', 'files', 'audit_log'] as $table) {
                    $pdo->prepare("DELETE FROM $table WHERE customer_id = ?")->execute([
                        $customerId,
                    ]);
                }
                $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$customerId]);
                $result['message'] = 'Account deleted.';
                break;
            case 'regenerate_activation':
                $key = strtoupper(implode('-', str_split(bin2hex(random_bytes(6)), 4)));
                $pdo->prepare('UPDATE customers SET activation_key = ? WHERE id = ?')->execute([
                    $key,
                    $customerId,
                ]);
                $result['message'] = 'New activation key: ' . $key;
                break;
            case 'update_storage_limit':
                $limit = filter_var($input['storage_limit'] ?? '', FILTER_VALIDATE_INT);
                if ($limit === false || $limit < 1048576) {
                    throw new DomainException('The storage limit must be at least 1 MiB.', 400);
                }
                $pdo->prepare('UPDATE customers SET storage_limit = ? WHERE id = ?')->execute([
                    $limit,
                    $customerId,
                ]);
                $result['message'] = 'Storage limit updated.';
                break;
            case 'update_plan':
                $plan = $input['plan'] ?? '';
                if (!in_array($plan, ['starter', 'business', 'pro'], true)) {
                    throw new DomainException('Invalid plan.', 400);
                }
                $pdo->prepare('UPDATE customers SET plan = ? WHERE id = ?')->execute([
                    $plan,
                    $customerId,
                ]);
                $result['message'] = 'Plan updated to: ' . ucfirst($plan);
                break;
            case 'reset_customer_password':
                $password = $input['new_password'] ?? '';
                if (strlen($password) < 8) {
                    throw new DomainException(
                        'The new password must contain at least eight characters.',
                        400,
                    );
                }
                $pdo->prepare('UPDATE customers SET password_hash = ? WHERE id = ?')->execute([
                    password_hash($password, PASSWORD_BCRYPT),
                    $customerId,
                ]);
                $result['message'] = 'Password reset.';
                break;
            case 'admin_reset_2fa':
                $reset = Auth::resetAdmin2FA($input['admin_password_confirm'] ?? '');
                if ($reset === false) {
                    throw new DomainException('Incorrect password.', 400);
                }
                $_SESSION['admin_setup_secret'] = $reset['secret'];
                $result['setup'] = true;
                $result['message'] = 'Two-factor authentication reset. Set it up again now.';
                break;
        }
        if ($action === 'delete_customer') {
            $pdo->prepare('INSERT OR IGNORE INTO file_cleanup_queue(customer_id,created) VALUES(?,?)')->execute([$customerId, time()]);
        }
        Audit::operator($action, $customerId);
        $pdo->commit();
        if ($action === 'delete_customer') {
            require_once __DIR__ . '/file-objects.php';
            try {
                $clean = FileObjects::collectCustomer($pdo, $customerId);
                if ($clean) $pdo->prepare('DELETE FROM file_cleanup_queue WHERE customer_id=?')->execute([$customerId]);
            } catch (Throwable $cleanupError) { $clean = false; }
            if (!$clean) {
                $result['cleanup_pending'] = true;
                $result['message'] .= ' Stored data cleanup is pending; run scheduled maintenance.';
            }
        }
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $_SESSION = $session;
        throw $error;
    }
}
