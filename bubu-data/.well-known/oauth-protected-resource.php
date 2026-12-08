<?php
/**
 * .well-known/oauth-protected-resource.php
 * RFC 9728 — OAuth 2.0 Protected Resource Metadata
 *
 * OAuth clients discover this endpoint through the WWW-Authenticate header.
 * Path variant: /.well-known/oauth-protected-resource/mcp.php
 * Root variant: /.well-known/oauth-protected-resource
 */

require_once __DIR__ . '/../bootstrap.php';

header('Content-Type: application/json');
header('Cache-Control: public, max-age=3600');

$mcpUrl = BubuApplication::url() . '/mcp.php';

echo json_encode(
    [
        'resource' => $mcpUrl,
        'authorization_servers' => [BubuApplication::url()],
        'scopes_supported' => BubuApplication::OAUTH_SCOPES,
        'bearer_methods_supported' => ['header'],
    ],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
);
