<?php
/** Versioned authenticated envelopes; independent from the TOTP encryption format. */
function repository_encrypt(string $plain): string
{
    $key = hash('sha256', "bubu-repository-object-v1\0" . APP_SECRET, true);
    if (function_exists('sodium_crypto_secretbox')) {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'S1.' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
    }
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('Authenticated encryption unavailable.');
    }
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt(
        $plain,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        'bubu-repository-object-v1',
        16,
    );
    if ($cipher === false || strlen($tag) !== 16) {
        throw new RuntimeException('Encryption failed.');
    }
    return 'G1.' . base64_encode($iv . $tag . $cipher);
}
function repository_decrypt(string $envelope): string|false
{
    $key = hash('sha256', "bubu-repository-object-v1\0" . APP_SECRET, true);
    $raw = base64_decode(substr($envelope, 3), true);
    if ($raw === false) {
        return false;
    }
    if (
        str_starts_with($envelope, 'S1.') &&
        function_exists('sodium_crypto_secretbox_open') &&
        strlen($raw) >= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES
    ) {
        return sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key,
        );
    }
    if (
        str_starts_with($envelope, 'G1.') &&
        function_exists('openssl_decrypt') &&
        strlen($raw) >= 28
    ) {
        return openssl_decrypt(
            substr($raw, 28),
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, 12),
            substr($raw, 12, 16),
            'bubu-repository-object-v1',
        );
    }
    return false;
}
