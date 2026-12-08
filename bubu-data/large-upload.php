<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/large-uploads.php';
enforce_ssl();
header('Cache-Control: private, no-store');
header("Content-Security-Policy: sandbox; default-src 'none'");
try {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $origins = [BubuApplication::url()];
    // Preserve an explicitly HTTP-enabled localhost profile, using direct server
    // transport/peer information only; never trust forwarded origin headers.
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if (!FORCE_SSL && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && preg_match('/\A(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?\z/iD', $host)) {
        $https = in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on','1'], true);
        $origins[] = ($https ? 'https://' : 'http://') . strtolower($host);
    }
    if ($origin !== '' && !in_array(rtrim($origin, '/'), $origins, true)) throw new DomainException('Origin is not allowed.', 403);
    if (!is_string($_GET['t'] ?? null)) throw new DomainException('Upload capability required.', 403);
    [$service, $id] = LargeUploads::fromToken($_GET['t']);
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'GET') {
        Security::json_response($service->status($id));
    } elseif ($method === 'PUT') {
        $part = $_GET['part'] ?? '';
        if (!is_string($part) || !preg_match('/\A(?:0|[1-9][0-9]{0,3})\z/D', $part)) throw new DomainException('Invalid chunk index.', 400);
        $length = filter_var($_SERVER['CONTENT_LENGTH'] ?? '', FILTER_VALIDATE_INT);
        if ($length === false || $length < 1 || $length > FileObjects::CHUNK_SIZE) throw new DomainException('Invalid chunk Content-Length.', 413);
        $input = fopen('php://input', 'rb');
        if (!$input) throw new DomainException('Chunk body is unavailable.', 400);
        try { $service->put($id, (int) $part, $length, $_SERVER['HTTP_X_CHUNK_SHA256'] ?? '', $input); }
        finally { fclose($input); }
        http_response_code(204);
    } elseif ($method === 'POST') {
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1024) throw new DomainException('Completion payload is too large.', 413);
        $body = file_get_contents('php://input', false, null, 0, 1025);
        try { $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR); }
        catch (JsonException $error) { throw new DomainException('Invalid completion JSON.', 400); }
        if (!is_array($data) || ($data['action'] ?? '') !== 'complete' || array_diff(array_keys($data), ['action', 'sha256'])
            || (isset($data['sha256']) && !is_string($data['sha256']))) throw new DomainException('Invalid completion parameters.', 400);
        Security::json_response($service->complete($id, $data['sha256'] ?? null));
    } elseif ($method === 'DELETE') {
        $service->cancel($id);
        Security::json_response(['ok' => true]);
    } else {
        header('Allow: GET, PUT, POST, DELETE');
        throw new DomainException('Method not allowed.', 405);
    }
} catch (DomainException $error) {
    if ($error->getCode() === 429) header('Retry-After: 60');
    Security::json_response(['error' => $error->getMessage()], in_array($error->getCode(), [400,403,404,405,409,410,413,429,503,507], true) ? $error->getCode() : 400);
} catch (Throwable $error) {
    error_log('BUBU chunk upload failed: ' . get_class($error));
    Security::json_response(['error' => 'The upload could not be completed safely. Resume or cancel the session.'], 500);
}
