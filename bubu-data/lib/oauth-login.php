<?php
/** Server-side continuation for a single OAuth login transaction. */
function oauth_session_cleanup(string $key): void
{
    $flows = $_SESSION[$key] ?? [];
    if (!is_array($flows)) $flows = [];
    foreach ($flows as $id => $flow) {
        if (!is_array($flow) || (int) ($flow['created'] ?? 0) < time() - 600) unset($flows[$id]);
    }
    $_SESSION[$key] = $flows;
}

function oauth_session_create(string $key, array $flow): string
{
    oauth_session_cleanup($key);
    while (count($_SESSION[$key]) >= 10) array_shift($_SESSION[$key]);
    $id = bin2hex(random_bytes(16));
    $_SESSION[$key][$id] = ['created' => time()] + $flow;
    return $id;
}

function oauth_login_cleanup(): void
{
    oauth_session_cleanup('oauth_login_flows');
}

function oauth_login_create(array $params): string
{
    return oauth_session_create('oauth_login_flows', ['params' => $params]);
}

function oauth_login_request_id(): string
{
    $value =
        $_POST['oauth_flow'] ?? ($_GET['oauth_flow'] ?? (isset($_GET['oauth']) ? 'invalid' : ''));
    return is_string($value) ? $value : 'invalid';
}

function oauth_login_exists(string $id): bool
{
    oauth_login_cleanup();
    return preg_match('/\A[a-f0-9]{32}\z/', $id) === 1 &&
        isset($_SESSION['oauth_login_flows'][$id]);
}

function oauth_login_destination(string $id): ?string
{
    if ($id === '') {
        return 'dashboard.php';
    }
    if (!oauth_login_exists($id)) {
        return null;
    }
    $params = $_SESSION['oauth_login_flows'][$id]['params'];
    // The authorize endpoint revalidates the request and consumes only this transaction.
    $params['action'] = 'authorize';
    $params['login_flow'] = $id;
    return 'oauth.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}
