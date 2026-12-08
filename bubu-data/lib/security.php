<?php
/**
 * CSRF, inert file metadata, signed downloads and persistent request budgets.
 */

require_once __DIR__ . '/../bootstrap.php';

class Security
{
    /** Virtual paths always use /, independently of the server operating system. */
    public static function parent_path(string $path): string
    {
        $separator = strrpos($path, '/');
        if ($separator === false) {
            return '.';
        }
        return $separator === 0 ? '/' : substr($path, 0, $separator);
    }

    /**
     * Generate a CSRF token.
     */
    public static function csrf_token(): string
    {
        if (session_status() === PHP_SESSION_NONE) {
            require_once __DIR__ . '/auth.php';
            Auth::startSession();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Validate a CSRF token for a POST request.
     */
    public static function csrf_check(): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            require_once __DIR__ . '/auth.php';
            Auth::startSession();
        }
        $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        return is_string($token) &&
            !empty($_SESSION['csrf_token']) &&
            hash_equals($_SESSION['csrf_token'], $token);
    }

    /**
     * Prevent path traversal.
     * Return a sanitized path, or false for an unsafe path.
     */
    public static function sanitize_path(string $path): string|false
    {
        if (!mb_check_encoding($path, 'UTF-8')) {
            return false;
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $path)) {
            return false;
        }
        $path = str_replace('\\', '/', $path);
        $parts = array_values(array_filter(explode('/', $path), fn($p) => $p !== ''));
        foreach ($parts as $part) {
            if ($part === '.' || $part === '..' || mb_strlen($part) > 255) {
                return false;
            }
        }
        return '/' . implode('/', $parts);
    }

    /** Detect metadata only; file types never restrict inert storage. */
    public static function detect_mime(string $data): string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($data) ?: 'application/octet-stream';
        return $mime;
    }

    public static function check_size(int $size): bool
    {
        return $size >= 0 && $size <= MAX_FILE_SIZE;
    }

    /**
     * Generate a signed URL token: base64(payload) plus HMAC.
     */
    public static function make_signed_url(string $fileId, int $expires, array $agent): string
    {
        $payload = [
            'fileId' => $fileId,
            'expires' => $expires,
            'customer' => $agent['customer_id'],
            'agent_id' => $agent['id'],
            'credential_hash' => $agent['_credential_hash'] ?? $agent['token_hash'],
        ];
        $encoded = rtrim(
            strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
        return 'v2.' .
            $encoded .
            '.' .
            hash_hmac('sha256', "bubu-vault-download-v2\n" . $encoded, APP_SECRET);
    }
    /**
     * Signed URL Token for file uploads (side-channel).
     * Same HMAC mechanism as make_signed_url, but carries upload metadata.
     */
    public static function make_upload_url(
        string $artifactId,
        int $expires,
        array $agent,
        string $name,
        int $size,
        string $mime = 'application/octet-stream',
    ): string {
        $payload = [
            'artifact_id' => $artifactId,
            'fileId' => $artifactId,
            'expected_name' => $name,
            'expected_size' => $size,
            'expected_mime' => $mime,
            'expires' => $expires,
            'customer' => $agent['customer_id'],
            'agent_id' => $agent['id'],
            'credential_hash' => $agent['_credential_hash'] ?? $agent['token_hash'],
        ];
        $encoded = rtrim(
            strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'),
            '=',
        );
        return 'v2.' .
            $encoded .
            '.' .
            hash_hmac('sha256', "bubu-vault-download-v2\n" . $encoded, APP_SECRET);
    }

    public static function verify_signed_url(
        string $token,
        string $permission = 'can_read',
    ): array|false {
        if (!in_array($permission, ['can_read', 'can_write'], true) || strlen($token) > 4096) {
            return false;
        }
        $parts = explode('.', $token);
        if (
            count($parts) !== 3 ||
            $parts[0] !== 'v2' ||
            !hash_equals(
                hash_hmac('sha256', "bubu-vault-download-v2\n" . $parts[1], APP_SECRET),
                $parts[2],
            )
        ) {
            return false;
        }
        $raw = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $data = $raw === false ? null : json_decode($raw, true);
        if (
            !is_array($data) ||
            !is_int($data['expires'] ?? null) ||
            $data['expires'] <= time() ||
            $data['expires'] > time() + 3600
        ) {
            return false;
        }
        foreach (['fileId', 'customer', 'agent_id', 'credential_hash'] as $key) {
            if (!is_string($data[$key] ?? null)) {
                return false;
            }
        }
        require_once __DIR__ . '/credentials.php';
        $agent = agent_for_credential(
            db(),
            $data['credential_hash'],
            $data['agent_id'],
            $data['customer'],
        );
        if (!$agent || empty($agent[$permission])) {
            return false;
        }
        return $data + ['agent' => $agent];
    }

    /**
     * Persistent network budget, shared across sessions.
     */
    public static function rate_limit(
        string $action,
        int $maxAttempts = 5,
        int $windowSeconds = 300,
    ): bool {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
        return self::mcp_rate_limit('auth:' . $action . ':' . $ip, $maxAttempts, $windowSeconds);
    }

    /** Independent network and account budgets; no raw account identifiers retained. */
    public static function auth_rate_limit(string $action, ?string $account = null): bool
    {
        if (!self::rate_limit($action, 10, 300)) {
            return false;
        }
        return $account === null ||
            self::mcp_rate_limit(
                'auth-account:' . $action . ':' . mb_strtolower(trim($account)),
                30,
                300,
            );
    }

    public static function rate_limit_headers(int $seconds): void
    {
        http_response_code(429);
        header('Retry-After: ' . $seconds);
        header('Cache-Control: no-store');
    }

    public static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    public static function json_response($data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit();
    }

    /**
     * IP-based MCP rate limiting using SQLite.
     * Allow 60 requests per minute per IP.
     */
    public static function mcp_rate_limit(
        string $ip,
        int $maxRequests = 60,
        int $windowSeconds = 60,
    ): bool {
        $pdo = db();
        $key = hash('sha256', $ip); // Do not retain raw IP addresses in the throttle table.
        $now = time();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            // Keep longer login windows intact when short MCP windows are used.
            $pdo->prepare('DELETE FROM mcp_rate_limits WHERE timestamp < ?')->execute([
                $now - 86400,
            ]);
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM mcp_rate_limits WHERE ip = ? AND timestamp > ?',
            );
            $stmt->execute([$key, $now - $windowSeconds]);
            $allowed = (int) $stmt->fetchColumn() < $maxRequests;
            if ($allowed) {
                $pdo->prepare('INSERT INTO mcp_rate_limits (ip, timestamp) VALUES (?, ?)')->execute(
                    [$key, $now],
                );
            }
            $pdo->exec('COMMIT');
            return $allowed;
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public static function generate_token(): string
    {
        return 'dv-' . bin2hex(random_bytes(24));
    }

    public static function hash_token(string $token): string
    {
        return hash('sha256', $token);
    }
}
