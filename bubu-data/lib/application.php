<?php
/** Non-secret runtime identity; configuration remains in the private config.php. */
final class BubuApplication
{
    public const VERSION = '2.3.6';
    public const OAUTH_SCOPES = ['files:read', 'files:write', 'mcp', 'offline_access'];
    public const SESSION_COOKIE = '__Host-BUBU_DATA';
    public static function url(): string
    {
        return rtrim(base_url(), '/');
    }
    public const MCP_PROTOCOL = '2025-06-18';
    public const MCP_PROTOCOLS = ['2025-03-26', '2025-06-18'];
}
