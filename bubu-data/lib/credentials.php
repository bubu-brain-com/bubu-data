<?php
/** One live credential check for MCP and signed download redemption. */
require_once __DIR__ . '/db.php';
function agent_for_credential(
    PDO $pdo,
    string $hash,
    ?string $id = null,
    ?string $customer = null,
): array|false {
    $s = $pdo->prepare('SELECT * FROM agent_tokens WHERE token_hash=?');
    $s->execute([$hash]);
    $agent = $s->fetch();
    if (!$agent || str_starts_with($agent['name'], 'oauth:')) {
        if (
            !$pdo
                ->query(
                    "SELECT 1 FROM sqlite_master WHERE type='table' AND name='oauth_access_tokens'",
                )
                ->fetchColumn()
        ) {
            return false;
        }
        require_once __DIR__ . '/oauth-core.php';
        db_oauth_migrate($pdo);
        $s = $pdo->prepare(
            'SELECT * FROM oauth_access_tokens WHERE token_hash=? AND expires>? AND resource=?',
        );
        $s->execute([$hash, time(), oauth_resource()]);
        $token = $s->fetch();
        if (!$token || !oauth_scopes($token['scope'])) {
            return false;
        }
        $s = $pdo->prepare('SELECT * FROM agent_tokens WHERE customer_id=? AND id=?');
        $s->execute([$token['customer_id'], $token['agent_id']]);
        $agent = $s->fetch();
        if (!$agent) {
            return false;
        }
        $agent['_oauth_scopes'] = oauth_scopes($token['scope']);
        if (!in_array('mcp', $agent['_oauth_scopes'], true)) {
            $agent['can_read'] =
                $agent['can_read'] && in_array('files:read', $agent['_oauth_scopes'], true);
            $write = in_array('files:write', $agent['_oauth_scopes'], true);
            foreach (['can_write', 'can_delete', 'can_manage'] as $right) {
                $agent[$right] = !empty($agent[$right]) && $write;
            }
            $agent['can_repo_create'] = 0;
        }
    }
    if (
        ($id !== null && $agent['id'] !== $id) ||
        ($customer !== null && $agent['customer_id'] !== $customer)
    ) {
        return false;
    }
    $s = $pdo->prepare('SELECT activated FROM customers WHERE id=?');
    $s->execute([$agent['customer_id']]);
    if ((int) $s->fetchColumn() !== 1) {
        return false;
    }
    $agent['_credential_hash'] = $hash;
    return $agent;
}
