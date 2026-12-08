<?php
/** Dynamic policy belongs to PHP; Apache owns transport/static-file headers. */
function csp_nonce(): string
{
    static $nonce;
    return $nonce ??= base64_encode(random_bytes(24));
}
header(
    "Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-" .
        csp_nonce() .
        "'; script-src-attr 'none'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-ancestors 'self'; form-action 'self'; base-uri 'self'; object-src 'none'",
);
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(), usb=()');
