<?php
/**
 * lib/crypto.php — Encrypt sensitive data such as TOTP secrets.
 * Use libsodium when available, with OpenSSL AES-256-GCM as a fallback.
 */

class Crypto
{
    private static ?string $key = null;

    /**
     * Derive a 32-byte key from APP_SECRET for sodium.
     */
    private static function getKey(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        // Use APP_SECRET as a seed for the 32-byte sodium_crypto_secretbox key.
        self::$key = substr(hash('sha256', APP_SECRET, true), 0, 32);
        return self::$key;
    }

    /**
     * Encrypt data.
     * Return base64(nonce + ciphertext).
     */
    public static function encrypt(string $plaintext): string
    {
        $key = self::getKey();

        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $key);
            return base64_encode($nonce . $ciphertext);
        }

        // Fallback: OpenSSL AES-256-GCM
        $iv = random_bytes(12); // 12 bytes for GCM
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypt data.
     * Return plaintext, or false on failure.
     */
    public static function decrypt(string $encrypted): string|false
    {
        $key = self::getKey();
        $data = base64_decode($encrypted, true);
        if ($data === false || strlen($data) < 24) {
            return false;
        }

        if (function_exists('sodium_crypto_secretbox')) {
            $nonceSize = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
            if (strlen($data) < $nonceSize + 1) {
                return false;
            }
            $nonce = substr($data, 0, $nonceSize);
            $ciphertext = substr($data, $nonceSize);
            $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $key);
            return $plaintext !== false ? $plaintext : false;
        }

        // Fallback: OpenSSL AES-256-GCM
        $iv = substr($data, 0, 12);
        $tag = substr($data, 12, 16);
        $ciphertext = substr($data, 28);
        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plaintext !== false ? $plaintext : false;
    }
}
