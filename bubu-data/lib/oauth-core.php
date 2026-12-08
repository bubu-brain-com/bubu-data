<?php
/** Shared OAuth schema and policy. No remote metadata fetching or implicit registration. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';

function oauth_resource(): string
{
    return BubuApplication::url() . '/mcp.php';
}
function oauth_scopes(string $scope): array|false
{
    $values = array_values(array_unique(explode(' ', trim($scope))));
    if (!$values || array_diff($values, BubuApplication::OAUTH_SCOPES)) {
        return false;
    }
    if (!array_intersect($values, ['mcp', 'files:read', 'files:write'])) {
        return false;
    }
    return $values;
}
function oauth_https_redirect(mixed $uri): bool
{
    if (!is_string($uri) || preg_match('/[\x00-\x20\x7f]/', $uri)) {
        return false;
    }
    $p = parse_url($uri);
    return $p &&
        ($p['scheme'] ?? '') === 'https' &&
        !empty($p['host']) &&
        !isset($p['fragment']) &&
        !isset($p['user']) &&
        !isset($p['pass']);
}
function db_oauth_migrate(PDO $pdo): void
{
    // Transaction + per-table checks also repair older partial migrations safely.
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->exec('BEGIN IMMEDIATE');
    try {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS oauth_clients (client_id TEXT PRIMARY KEY, redirect_uri TEXT NOT NULL, client_secret TEXT, created INTEGER)',
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS oauth_auth_codes (id TEXT PRIMARY KEY, client_id TEXT NOT NULL, customer_id TEXT NOT NULL, code_hash TEXT NOT NULL, redirect_uri TEXT NOT NULL, scope TEXT, code_challenge TEXT NOT NULL, code_challenge_method TEXT NOT NULL, expires INTEGER NOT NULL, used INTEGER DEFAULT 0)',
        );
        foreach (['oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS $table (id TEXT PRIMARY KEY, client_id TEXT NOT NULL, customer_id TEXT NOT NULL, token_hash TEXT NOT NULL, scope TEXT, expires INTEGER NOT NULL)",
            );
        }
        $columns = [
            'oauth_clients' => [
                'redirect_uris' => "TEXT NOT NULL DEFAULT '[]'",
                'client_name' => "TEXT NOT NULL DEFAULT 'MCP-Client'",
                'auth_method' => "TEXT NOT NULL DEFAULT 'none'",
            ],
            'oauth_auth_codes' => ['resource' => "TEXT NOT NULL DEFAULT ''"],
            'oauth_access_tokens' => [
                'resource' => "TEXT NOT NULL DEFAULT ''",
                'family_id' => "TEXT NOT NULL DEFAULT ''",
                'agent_id' => "TEXT NOT NULL DEFAULT ''",
            ],
            'oauth_refresh_tokens' => [
                'resource' => "TEXT NOT NULL DEFAULT ''",
                'family_id' => "TEXT NOT NULL DEFAULT ''",
                'agent_id' => "TEXT NOT NULL DEFAULT ''",
                'used' => 'INTEGER NOT NULL DEFAULT 0',
            ],
        ];
        foreach ($columns as $table => $definitions) {
            $existing = array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(), 'name');
            foreach ($definitions as $column => $definition) {
                if (!in_array($column, $existing, true)) {
                    $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
                }
            }
        }
        // Legacy clients remain registered, but tokens without resource binding require reauthorization.
        $pdo->exec(
            "UPDATE oauth_clients SET auth_method='client_secret_post' WHERE client_secret IS NOT NULL AND auth_method='none'",
        );
        foreach (['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
            $pdo->exec(
                "DELETE FROM $table WHERE resource='' OR expires < " . (time() - 86400 * 30),
            );
        }
        foreach (['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
            $pdo->exec(
                "CREATE INDEX IF NOT EXISTS idx_{$table}_hash ON $table(" .
                    ($table === 'oauth_auth_codes' ? 'code_hash' : 'token_hash') .
                    ')',
            );
        }
        if ($ownsTransaction) $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        if ($ownsTransaction) $pdo->exec('ROLLBACK');
        throw $e;
    }
}
function oauth_revoke_family(PDO $pdo, string $family): void
{
    if ($family === '') {
        return;
    }
    foreach (['oauth_access_tokens', 'oauth_refresh_tokens'] as $table) {
        $pdo->prepare("DELETE FROM $table WHERE family_id=?")->execute([$family]);
    }
}
function oauth_customer_active(PDO $pdo, string $id): bool
{
    $s = $pdo->prepare('SELECT activated FROM customers WHERE id=?');
    $s->execute([$id]);
    return (int) $s->fetchColumn() === 1;
}
