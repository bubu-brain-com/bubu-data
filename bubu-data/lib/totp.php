<?php
/**
 * lib/totp.php — TOTP implementation in plain PHP, following RFC 6238.
 * Compatible with authenticator apps such as Google Authenticator and Authy.
 * Uses PHP core functions: random_bytes, hash_hmac, and pack/unpack.
 */

class TOTP
{
    /**
     * Generate a Base32-encoded TOTP secret: 32 characters, or 160 bits.
     */
    public static function generateSecret(): string
    {
        $bytes = random_bytes(20);
        return self::base32_encode($bytes);
    }

    /**
     * Generate an OTP URI for a QR code.
     * otpauth://totp/Label?secret=SECRET&issuer=ISSUER
     */
    public static function getOTPAuthURI(
        string $label,
        string $secret,
        string $issuer = 'BUBU-DATA',
    ): string {
        return sprintf(
            'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
            rawurlencode($label),
            $secret,
            rawurlencode($issuer),
        );
    }

    /**
     * Validate a TOTP code.
     * Accept the current 30-second time window and one adjacent window on each side.
     */
    public static function verify(string $secret, string $code, ?int $timestamp = null): bool
    {
        if ($timestamp === null) {
            $timestamp = time();
        }
        $secret_bin = self::base32_decode($secret);
        if ($secret_bin === false) {
            return false;
        }

        $timestamp = (int) floor($timestamp / 30);

        // Check the current and adjacent time windows.
        for ($offset = -1; $offset <= 1; $offset++) {
            $expected = self::calculateCode($secret_bin, $timestamp + $offset);
            if (hash_equals($expected, $code)) {
                return true;
            }
        }
        return false;
    }

    private static function calculateCode(string $secret_bin, int $counter): string
    {
        // Encode the counter as an eight-byte big-endian value.
        $binary = pack('N', 0) . pack('N', $counter);

        // HMAC-SHA1
        $hash = hash_hmac('sha1', $binary, $secret_bin, true);

        // Dynamic Truncation (RFC 4226)
        $offset = ord($hash[19]) & 0xf;
        $code =
            ((ord($hash[$offset]) & 0x7f) << 24) |
            ((ord($hash[$offset + 1]) & 0xff) << 16) |
            ((ord($hash[$offset + 2]) & 0xff) << 8) |
            (ord($hash[$offset + 3]) & 0xff);
        $code = $code % 1000000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }

    private static function base32_encode(string $data): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $output = '';
        $bits = 0;
        $value = 0;

        for ($i = 0; $i < strlen($data); $i++) {
            $value = ($value << 8) | ord($data[$i]);
            $bits += 8;
            while ($bits >= 5) {
                $output .= $alphabet[($value >> ($bits - 5)) & 31];
                $bits -= 5;
            }
        }
        if ($bits > 0) {
            $output .= $alphabet[($value << (5 - $bits)) & 31];
        }
        return $output;
    }

    private static function base32_decode(string $b32): string|false
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper($b32);
        $output = '';
        $bits = 0;
        $value = 0;

        for ($i = 0; $i < strlen($b32); $i++) {
            $pos = strpos($alphabet, $b32[$i]);
            if ($pos === false) {
                continue; // Ignore padding/invalid chars
            }
            $value = ($value << 5) | $pos;
            $bits += 5;
            if ($bits >= 8) {
                $output .= chr(($value >> ($bits - 8)) & 0xff);
                $bits -= 8;
            }
        }
        return $output;
    }
}
