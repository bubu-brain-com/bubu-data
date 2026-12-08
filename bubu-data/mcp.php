<?php
/**
 * mcp.php — BUBU DATA MCP endpoint for AI agents
 *
 * MCP Protocol 2025-06-18 (Streamable HTTP Transport)
 * JSON-RPC 2.0 over HTTP POST
 * Auth: Authorization: Bearer dv-xxx...
 *
 * Security: HTTPS and explicit configured same-origin/client-origin policy
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/mcp.php';

// Enforce HTTPS
enforce_ssl();

header('Cache-Control: no-store');

// Shared ingress budget: 600 requests per minute per IP.
$clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (!Security::mcp_rate_limit('mcp-ingress:' . $clientIp, 600, 60)) {
    Security::rate_limit_headers(60);
    header('Content-Type: application/json');
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32002, 'message' => 'Rate limit exceeded'],
    ]);
    exit();
}

// Browser origins are explicit; server-to-server MCP requests normally omit Origin.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowedOrigins = [BubuApplication::url()];
if (defined('MCP_ALLOWED_ORIGINS') && is_array(MCP_ALLOWED_ORIGINS)) {
    $allowedOrigins = array_merge($allowedOrigins, MCP_ALLOWED_ORIGINS);
}
if ($origin !== '' && !in_array($origin, $allowedOrigins, true)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'origin_not_allowed']);
    exit();
}
if ($origin !== '') {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, GET, DELETE, OPTIONS');
    header(
        'Access-Control-Allow-Headers: Content-Type, Authorization, MCP-Session-Id, MCP-Protocol-Version, Accept',
    );
    header('Access-Control-Expose-Headers: MCP-Protocol-Version, WWW-Authenticate');
    header('Vary: Origin');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit();
}

// Stateless Streamable HTTP: POST JSON-RPC; unsupported stream/session methods return 405.
$handler = new MCPHandler();
$handler->handle();
