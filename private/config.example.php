<?php
/** Copy to config.php and configure locally. Never commit the real config.php. */
// Native PHP reads its service environment. The optional WASM host forwards only
// these named process settings through prefixed runtime constants, never HTTP input.
function bubu_data_setting(string $name, string $fallback): string {
    if (defined($name)) return (string) constant($name);
    $value = getenv($name);
    return $value === false ? $fallback : $value;
}
define('APP_DOMAIN', bubu_data_setting('BUBU_DATA_DOMAIN', 'example.invalid'));
define('APP_URL', rtrim(bubu_data_setting('BUBU_DATA_URL', 'https://' . APP_DOMAIN), '/'));
define('APP_SECRET', bubu_data_setting('BUBU_DATA_APP_SECRET', 'REPLACE_WITH_64_HEX_CHARACTERS_FROM_RANDOM_BYTES'));
define('ADMIN_PASSWORD_HASH', bubu_data_setting('BUBU_DATA_ADMIN_PASSWORD_HASH', 'REPLACE_WITH_PASSWORD_HASH'));

// Cookie name for local HTTP tests. HTTPS always uses __Host-BUBU_DATA.
const SESSION_NAME = 'BUBU_DATA_SESSION';
const FORCE_SSL = true;
const DEBUG = false;
const MAX_FILE_SIZE = 5242880; // 5 MiB for inline, multipart and project objects; chunked Vault files allow 5 GiB.
const MAX_AGENTS = 5;
const DEFAULT_STORAGE_LIMIT = 5368709120; // 5 GiB per customer.
const DB_PATH = __DIR__ . '/data/vault.db';
// Additional exact HTTPS origins, only when required by a browser-based client.
const MCP_ALLOWED_ORIGINS = [];

// Fail closed until this installation has its own domain, key and admin hash.
$bubuDataURL = parse_url(APP_URL);
if (APP_DOMAIN === 'example.invalid'
    || !preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/i', APP_DOMAIN)
    || !$bubuDataURL || ($bubuDataURL['scheme'] ?? '') !== 'https'
    || strcasecmp($bubuDataURL['host'] ?? '', APP_DOMAIN) !== 0
    || isset($bubuDataURL['user']) || isset($bubuDataURL['pass'])
    || isset($bubuDataURL['query']) || isset($bubuDataURL['fragment'])
    || !in_array($bubuDataURL['path'] ?? '', ['', '/'], true)
    || preg_match('/[\x00-\x20\x7f]/', APP_URL)
    || !preg_match('/\A[0-9a-f]{64}\z/i', APP_SECRET)
    || empty(password_get_info(ADMIN_PASSWORD_HASH)['algo'])) {
    http_response_code(500);
    exit('Installation configuration incomplete.');
}

function base_url(): string {
    return APP_URL;
}

function enforce_ssl(): void {
    if (!FORCE_SSL || PHP_SAPI === 'cli') {
        return;
    }
    // Do not trust client-supplied forwarded headers. Expect direct HTTPS here.
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    if ($https === 'on' || $https === '1') {
        return;
    }
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    if (!str_starts_with($uri, '/') || str_starts_with($uri, '//')
        || str_contains($uri, "\r") || str_contains($uri, "\n")) {
        $uri = '/';
    }
    header('Location: ' . APP_URL . $uri, true, 308);
    exit;
}
