<?php
require_once __DIR__ . '/auth.php';

/** Shared owner authentication and bounded archive request decoding. */
function archive_request(): array
{
    enforce_ssl();
    Auth::startSession();
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox; default-src 'none'");
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        throw new DomainException('Only POST requests are allowed.', 405);
    }
    if (!Auth::isLoggedIn()) throw new DomainException('Sign in again to continue.', 401);
    if (!is_string($_POST['csrf_token'] ?? null) || !Security::csrf_check()) {
        throw new DomainException('This form has expired. Reload the page and try again.', 403);
    }
    $customer = Auth::currentCustomer();
    if (!$customer || (int) $customer['activated'] !== 1) {
        throw new DomainException('This account does not have active access.', 403);
    }
    $payload = $_POST['payload'] ?? null;
    if (!is_string($payload) || strlen($payload) > 3145728) {
        throw new DomainException('Invalid export request.', 400);
    }
    try { $args = json_decode($payload, true, 16, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { throw new DomainException('Invalid export parameters.', 400); }
    if (!is_array($args)) throw new DomainException('Invalid export parameters.', 400);
    session_write_close();
    return [$customer, $args];
}

function archive_send(array $archive, string $format, string $filename): void
{
    header('Content-Type: ' . ($format === 'zip' ? 'application/zip' : 'application/x-tar'));
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . $archive['size']);
    header('X-Archive-Bytes: ' . $archive['size']);
    if (isset($archive['files'])) header('X-Archive-Files: ' . $archive['files']);
    if (fpassthru($archive['stream']) !== $archive['size']) error_log('BUBU archive response interrupted.');
}

function archive_error(Throwable $error): void
{
    $domain = $error instanceof DomainException;
    $status = $domain && in_array($error->getCode(), [400, 401, 403, 404, 405, 409, 413, 500], true) ? $error->getCode() : ($domain ? 400 : 500);
    if (!$domain) error_log('BUBU archive failed: ' . get_class($error));
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $domain ? $error->getMessage() : 'The archive could not be created safely.'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
}
