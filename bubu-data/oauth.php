<?php
/** Authorization code + S256, explicit consent, resource-bound opaque tokens. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/oauth-login.php';
require_once __DIR__ . '/lib/oauth-core.php';
require_once __DIR__ . '/lib/oauth-metadata.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/ui.php';
enforce_ssl();
header('Cache-Control: no-store, private');
header('Pragma: no-cache');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit();
}
db_oauth_migrate(db());
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';
if ($method === 'GET' && ($action === 'authorize' || isset($_GET['response_type']))) {
    handleAuthorize();
} elseif ($method === 'POST' && $action === 'consent') {
    handleConsent();
} elseif ($method === 'POST' && ($action === 'token' || isset($_POST['grant_type']))) {
    handleToken();
} elseif ($method === 'POST' && $action === 'revoke') {
    handleRevoke();
} elseif ($method === 'POST' && $action === 'register') {
    handleRegister();
} elseif ($method === 'GET' && $action === 'metadata') {
    oauthJson(oauth_server_metadata());
} elseif ($method === 'GET' && $action === 'jwks') {
    oauthJson(['keys' => []]);
} else {
    oauthError('invalid_request', 'Unknown OAuth endpoint');
}

function oauthJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
}
function oauthError(string $error, string $description, int $status = 400): void
{
    oauthJson(['error' => $error, 'error_description' => $description], $status);
}
function oauthInput(array $input, string $key, string $default = ''): string
{
    return isset($input[$key]) && is_string($input[$key]) ? $input[$key] : $default;
}
function oauthClient(string $id): array|false
{
    $s = db()->prepare('SELECT * FROM oauth_clients WHERE client_id=?');
    $s->execute([$id]);
    return $s->fetch();
}
function oauthAuthenticateClient(): array|false
{
    $client = oauthClient(oauthInput($_POST, 'client_id'));
    // Only the explicitly advertised body methods are implemented; never silently ignore Basic.
    $secret = oauthInput($_POST, 'client_secret');
    if (
        !$client ||
        !empty($_SERVER['HTTP_AUTHORIZATION']) ||
        ($client['auth_method'] === 'client_secret_post' &&
            ($secret === '' ||
                !hash_equals((string) $client['client_secret'], hash('sha256', $secret)))) ||
        ($client['auth_method'] === 'none' && $secret !== '')
    ) {
        oauthError('invalid_client', 'Client authentication failed', 401);
        return false;
    }
    return $client;
}
function handleAuthorize(): void
{
    $p = [];
    foreach (
        [
            'response_type',
            'client_id',
            'redirect_uri',
            'scope',
            'state',
            'code_challenge',
            'code_challenge_method',
            'resource',
        ]
        as $key
    ) {
        $p[$key] = oauthInput($_GET, $key);
    }
    if ($p['response_type'] !== 'code') {
        oauthError('unsupported_response_type', 'Only code supported');
        return;
    }
    $client = oauthClient($p['client_id']);
    if (!$client) {
        oauthError('invalid_client', 'Register this client before authorizing');
        return;
    }
    $uris = json_decode($client['redirect_uris'], true) ?: [$client['redirect_uri']];
    if (!oauth_https_redirect($p['redirect_uri']) || !in_array($p['redirect_uri'], $uris, true)) {
        oauthError('invalid_request', 'Redirect URI does not match the registered client');
        return;
    }
    if (!oauth_scopes($p['scope'])) {
        oauthError('invalid_scope', 'Request explicit supported scopes');
        return;
    }
    if ($p['resource'] !== oauth_resource()) {
        oauthError('invalid_target', 'Unknown or missing resource');
        return;
    }
    if (
        $p['code_challenge_method'] !== 'S256' ||
        !preg_match('/\A[A-Za-z0-9_-]{43}\z/', $p['code_challenge'])
    ) {
        oauthError('invalid_request', 'Valid S256 PKCE required');
        return;
    }
    Auth::startSession();
    $flowId = oauthInput($_GET, 'login_flow');
    if ($flowId !== '') {
        if (
            !oauth_login_exists($flowId) ||
            $_SESSION['oauth_login_flows'][$flowId]['params'] !== $p
        ) {
            oauthError('invalid_request', 'Login transaction expired or changed');
            return;
        }
    }
    if (!Auth::isLoggedIn()) {
        $id = $flowId !== '' ? $flowId : oauth_login_create($p);
        session_write_close();
        header('Location: index.php?oauth_flow=' . rawurlencode($id));
        return;
    }
    if (!oauth_customer_active(db(), (string) $_SESSION['customer_id'])) {
        oauthError('access_denied', 'Account unavailable', 403);
        return;
    }
    if ($flowId !== '') {
        unset($_SESSION['oauth_login_flows'][$flowId]);
    }
    oauth_login_cleanup();
    $id = oauth_session_create('oauth_consents', ['params' => $p, 'customer_id' => $_SESSION['customer_id']]);
    $csrf = Security::csrf_token();
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html><html lang="en-US"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Allow connection — BUBU DATA</title><?php ui_styles(); ?></head>
<body class="auth-page"><main class="auth-container"><div class="auth-card"><h1>Allow connection</h1>
<p><strong><?= Security::e(
    $client['client_name'],
) ?></strong> wants to connect to your BUBU DATA account.</p>
<p>Client: <code><?= Security::e($p['client_id']) ?></code></p>
<p>Return address: <code><?= Security::e($p['redirect_uri']) ?></code></p>
<p><?= in_array('mcp', oauth_scopes($p['scope']), true)
    ? 'Use file and project tools, within the agent and project permissions you grant.'
    : 'Access files within the requested read and write permissions.' ?></p>
<p>Requested permissions: <code><?= Security::e($p['scope']) ?></code></p>
<?php if (
    in_array('offline_access', oauth_scopes($p['scope']), true)
): ?><p>This connection may renew access for up to 30 days without signing in again. Revoke the agent under Agents to end access.</p><?php endif; ?>
<form method="post" action="oauth.php?action=consent"><input type="hidden" name="csrf_token" value="<?= Security::e(
    $csrf,
) ?>"><input type="hidden" name="consent_id" value="<?= Security::e(
    $id,
) ?>"><button class="btn btn-primary" name="decision" value="allow">Allow access</button><button class="btn btn-secondary" name="decision" value="deny">Deny</button></form>
</div></main></body></html>
<?php
}
function handleConsent(): void
{
    Auth::startSession();
    $id = oauthInput($_POST, 'consent_id');
    $f = $_SESSION['oauth_consents'][$id] ?? null;
    if (
        !Security::csrf_check() ||
        !$f ||
        $f['created'] < time() - 600 ||
        $f['customer_id'] !== Auth::customerId() ||
        !oauth_customer_active(db(), $f['customer_id'])
    ) {
        oauthError('access_denied', 'Consent expired or invalid', 403);
        return;
    }
    $decision = oauthInput($_POST, 'decision');
    if (!in_array($decision, ['allow', 'deny'], true)) {
        oauthError('invalid_request', 'Choose allow or deny');
        return;
    }
    unset($_SESSION['oauth_consents'][$id]);
    $p = $f['params'];
    $response = ['state' => $p['state']];
    if ($decision === 'deny') {
        $response['error'] = 'access_denied';
    } else {
        $code = 'ac-' . bin2hex(random_bytes(32));
        $s = db()->prepare(
            'INSERT INTO oauth_auth_codes(id,client_id,customer_id,code_hash,redirect_uri,scope,code_challenge,code_challenge_method,expires,resource) VALUES(?,?,?,?,?,?,?,?,?,?)',
        );
        $s->execute([
            db_generate_id(),
            $p['client_id'],
            $f['customer_id'],
            hash('sha256', $code),
            $p['redirect_uri'],
            $p['scope'],
            $p['code_challenge'],
            'S256',
            time() + 300,
            $p['resource'],
        ]);
        $response['code'] = $code;
        Audit::log($f['customer_id'], null, 'oauth:consent', $p['client_id']);
    }
    session_write_close();
    header(
        'Location: ' .
            $p['redirect_uri'] .
            (str_contains($p['redirect_uri'], '?') ? '&' : '?') .
            http_build_query($response),
    );
}
function oauthThrottle(string $action, int $limit): bool
{
    if (
        Security::mcp_rate_limit($action . ':' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $limit, 60)
    ) {
        return true;
    }
    Security::rate_limit_headers(60);
    oauthError('temporarily_unavailable', 'Rate limit exceeded', 429);
    return false;
}
function handleToken(): void
{
    if (!oauthThrottle('oauth_token', 30)) {
        return;
    }
    $client = oauthAuthenticateClient();
    if (!$client) {
        return;
    }
    if (oauthInput($_POST, 'resource') !== oauth_resource()) {
        oauthError('invalid_target', 'Unknown or missing resource');
        return;
    }
    $grant = oauthInput($_POST, 'grant_type');
    if (!in_array($grant, ['authorization_code', 'refresh_token'], true)) {
        oauthError('unsupported_grant_type', 'Unsupported grant');
        return;
    }
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $raw = oauthInput($_POST, $grant === 'authorization_code' ? 'code' : 'refresh_token');
        $table = $grant === 'authorization_code' ? 'oauth_auth_codes' : 'oauth_refresh_tokens';
        $hashColumn = $grant === 'authorization_code' ? 'code_hash' : 'token_hash';
        $s = $pdo->prepare("SELECT * FROM $table WHERE $hashColumn=? AND client_id=?");
        $s->execute([hash('sha256', $raw), $client['client_id']]);
        $stored = $s->fetch();
        if (
            !$stored ||
            (int) $stored['expires'] <= time() ||
            $stored['resource'] !== oauth_resource() ||
            !oauth_customer_active($pdo, $stored['customer_id'])
        ) {
            $pdo->exec('ROLLBACK');
            oauthError('invalid_grant', 'Invalid or expired grant');
            return;
        }
        if ($grant === 'authorization_code') {
            $verifier = oauthInput($_POST, 'code_verifier');
            $expected = rtrim(
                strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'),
                '=',
            );
            if (
                $stored['redirect_uri'] !== oauthInput($_POST, 'redirect_uri') ||
                !preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier) ||
                !hash_equals($stored['code_challenge'], $expected)
            ) {
                $pdo->exec('ROLLBACK');
                oauthError('invalid_grant', 'Redirect or PKCE mismatch');
                return;
            }
            $pdo->prepare('DELETE FROM oauth_auth_codes WHERE id=?')->execute([$stored['id']]);
            $stored['family_id'] = db_generate_id();
            $stored['agent_id'] = oauthAgent($pdo, $stored);
            $refreshExpiry = time() + 86400 * 30;
        } else {
            if ((int) $stored['used'] !== 0) {
                oauth_revoke_family($pdo, $stored['family_id']);
                $pdo->exec('COMMIT');
                oauthError('invalid_grant', 'Refresh token reuse; reconnect required');
                return;
            }
            // A deleted agent is a revoked connection; refresh must never recreate it.
            $s = $pdo->prepare('SELECT id FROM agent_tokens WHERE id=? AND customer_id=?');
            $s->execute([$stored['agent_id'], $stored['customer_id']]);
            if (!$s->fetch()) {
                oauth_revoke_family($pdo, $stored['family_id']);
                $pdo->exec('COMMIT');
                oauthError('invalid_grant', 'Agent access revoked');
                return;
            }
            if (isset($_POST['scope']) && oauthInput($_POST, 'scope') !== $stored['scope']) {
                $pdo->exec('ROLLBACK');
                oauthError('invalid_scope', 'Scope changes require reauthorization');
                return;
            }
            $pdo->prepare('UPDATE oauth_refresh_tokens SET used=1 WHERE id=?')->execute([
                $stored['id'],
            ]);
            $pdo->prepare('DELETE FROM oauth_access_tokens WHERE family_id=?')->execute([
                $stored['family_id'],
            ]);
            $refreshExpiry = (int) $stored['expires'];
        }
        $response = oauthIssueTokens($pdo, $stored, $refreshExpiry);
        $pdo->exec('COMMIT');
        oauthJson($response);
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}
function oauthAgent(PDO $pdo, array $grant): string
{
    // Keep previously assigned repository grants on reauthorization of a legacy DCR client.
    $name = 'oauth:' . $grant['client_id'];
    $legacy = 'oauth:' . substr($grant['client_id'], 0, 16);
    $s = $pdo->prepare('SELECT id FROM agent_tokens WHERE customer_id=? AND name=?');
    $s->execute([$grant['customer_id'], $name]);
    $id = $s->fetchColumn();
    if (!$id && str_starts_with($grant['client_id'], 'cc-')) {
        $s = $pdo->prepare('SELECT COUNT(*) FROM oauth_clients WHERE substr(client_id,1,16)=?');
        $s->execute([substr($grant['client_id'], 0, 16)]);
        if ((int) $s->fetchColumn() === 1) {
            $s = $pdo->prepare('SELECT id FROM agent_tokens WHERE customer_id=? AND name=?');
            $s->execute([$grant['customer_id'], $legacy]);
            $id = $s->fetchColumn();
            if ($id) {
                $pdo->prepare('UPDATE agent_tokens SET name=? WHERE id=?')->execute([$name, $id]);
            }
        }
    }
    if ($id) {
        return $id;
    }
    $id = db_generate_id();
    $scopes = oauth_scopes($grant['scope']);
    $write = in_array('mcp', $scopes, true) || in_array('files:write', $scopes, true);
    $pdo->prepare(
        'INSERT INTO agent_tokens(id,customer_id,name,token_hash,folder,can_read,can_write,can_delete,created) VALUES(?,?,?,?,?,1,?,0,?)',
    )->execute([
        $id,
        $grant['customer_id'],
        $name,
        hash('sha256', random_bytes(32)),
        '/oauth-' . substr(hash('sha256', $grant['client_id']), 0, 12),
        (int) $write,
        time(),
    ]);
    return $id;
}
function oauthIssueTokens(PDO $pdo, array $grant, int $refreshExpiry): array
{
    $access = Security::generate_token();
    $pdo->prepare(
        'INSERT INTO oauth_access_tokens(id,client_id,customer_id,token_hash,scope,expires,resource,family_id,agent_id) VALUES(?,?,?,?,?,?,?,?,?)',
    )->execute([
        db_generate_id(),
        $grant['client_id'],
        $grant['customer_id'],
        hash('sha256', $access),
        $grant['scope'],
        time() + 3600,
        $grant['resource'],
        $grant['family_id'],
        $grant['agent_id'],
    ]);
    $result = [
        'access_token' => $access,
        'token_type' => 'Bearer',
        'expires_in' => 3600,
        'scope' => $grant['scope'],
    ];
    if (in_array('offline_access', oauth_scopes($grant['scope']), true)) {
        $refresh = 'rt-' . bin2hex(random_bytes(32));
        $pdo->prepare(
            'INSERT INTO oauth_refresh_tokens(id,client_id,customer_id,token_hash,scope,expires,resource,family_id,agent_id) VALUES(?,?,?,?,?,?,?,?,?)',
        )->execute([
            db_generate_id(),
            $grant['client_id'],
            $grant['customer_id'],
            hash('sha256', $refresh),
            $grant['scope'],
            $refreshExpiry,
            $grant['resource'],
            $grant['family_id'],
            $grant['agent_id'],
        ]);
        $result['refresh_token'] = $refresh;
    }
    return $result;
}
function handleRevoke(): void
{
    if (!oauthThrottle('oauth_revoke', 30)) {
        return;
    }
    $client = oauthAuthenticateClient();
    if (!$client) {
        return;
    }
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        foreach (['oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
            $s = $pdo->prepare("SELECT family_id FROM $table WHERE token_hash=? AND client_id=?");
            $s->execute([hash('sha256', oauthInput($_POST, 'token')), $client['client_id']]);
            $family = $s->fetchColumn();
            if ($family) {
                oauth_revoke_family($pdo, $family);
            }
        }
        $pdo->exec('COMMIT');
        oauthJson([]);
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}
function handleRegister(): void
{
    if (!oauthThrottle('oauth_register', 10)) {
        return;
    }
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }
    $uris = $input['redirect_uris'] ?? [];
    $method = oauthInput($input, 'token_endpoint_auth_method', 'none');
    $grants = $input['grant_types'] ?? ['authorization_code'];
    $responses = $input['response_types'] ?? ['code'];
    if (
        !is_array($uris) ||
        !array_is_list($uris) ||
        !$uris ||
        count($uris) > 10 ||
        array_filter($uris, fn($u) => !oauth_https_redirect($u)) ||
        !in_array($method, ['none', 'client_secret_post'], true) ||
        !is_array($grants) ||
        !array_is_list($grants) ||
        count(array_filter($grants, 'is_string')) !== count($grants) ||
        array_diff($grants, ['authorization_code', 'refresh_token']) ||
        !in_array('authorization_code', $grants, true) ||
        $responses !== ['code'] ||
        !oauth_scopes(oauthInput($input, 'scope', 'mcp offline_access'))
    ) {
        oauthError('invalid_client_metadata', 'Unsupported or invalid client metadata');
        return;
    }
    $id = 'cc-' . bin2hex(random_bytes(16));
    $secret = $method === 'none' ? null : bin2hex(random_bytes(32));
    $name = mb_substr(oauthInput($input, 'client_name', 'MCP-Client'), 0, 120);
    db()
        ->prepare(
            'INSERT INTO oauth_clients(client_id,redirect_uri,redirect_uris,client_secret,client_name,auth_method,created) VALUES(?,?,?,?,?,?,?)',
        )
        ->execute([
            $id,
            $uris[0],
            json_encode(array_values(array_unique($uris))),
            $secret ? hash('sha256', $secret) : null,
            $name,
            $method,
            time(),
        ]);
    $response = [
        'client_id' => $id,
        'client_name' => $name,
        'redirect_uris' => $uris,
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => $method,
        'scope' => oauthInput($input, 'scope', 'mcp offline_access'),
        'client_id_issued_at' => time(),
    ];
    if ($secret) {
        $response['client_secret'] = $secret;
        $response['client_secret_expires_at'] = 0;
    }
    oauthJson($response, 201);
}
