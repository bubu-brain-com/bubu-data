<?php
/** One metadata contract for OAuth discovery and the routed metadata endpoint. */
require_once __DIR__ . '/../bootstrap.php';
function oauth_server_metadata(): array
{
    $issuer = BubuApplication::url();
    $base = $issuer . '/oauth.php';
    return [
        'issuer' => $issuer,
        'authorization_endpoint' => $base . '?action=authorize',
        'token_endpoint' => $base . '?action=token',
        'registration_endpoint' => $base . '?action=register',
        'revocation_endpoint' => $base . '?action=revoke',
        'jwks_uri' => $base . '?action=jwks',
        'response_types_supported' => ['code'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'code_challenge_methods_supported' => ['S256'],
        'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post'],
        'scopes_supported' => BubuApplication::OAUTH_SCOPES,
        'service_documentation' => $issuer . '/',
        'ui_locales_supported' => ['en-US'],
    ];
}
