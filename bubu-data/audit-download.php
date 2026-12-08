<?php
/** Read-only owner audit export. Never exports tokens, passwords or request payloads. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/audit.php';
enforce_ssl();
Auth::startSession();
Auth::requireLogin();
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox; default-src 'none'");
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit();
}
try {
    $customer = Auth::currentCustomer();
    if (!$customer || !(int) $customer['activated']) {
        throw new DomainException('This account does not have active access.', 403);
    }
    $filters = Audit::filters($_GET);
    $rows = Audit::listForCustomer($customer['id'], 10000, 0, $filters);
    $out = fopen('php://temp/maxmemory:1048576', 'w+b');
    if (!$out) {
        throw new RuntimeException('Temporary CSV stream unavailable.');
    }
    fputcsv($out, ['Action', 'Agent', 'Path', 'Time (UTC)'], ',', '"', '');
    foreach ($rows as $row) {
        fputcsv(
            $out,
            array_map(
                [Audit::class, 'csvCell'],
                [
                    $row['action'],
                    $row['agent_name'] ?? '—',
                    $row['path'],
                    gmdate('Y-m-d\TH:i:s\Z', (int) $row['timestamp']),
                ],
            ),
            ',',
            '"',
            '',
        );
    }
    $size = ftell($out);
    rewind($out);
    session_write_close();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="bubu-audit.csv"');
    header('X-Export-Limit: 10000');
    header('Content-Length: ' . $size);
    if (fpassthru($out) !== $size) {
        error_log('BUBU audit CSV response interrupted.');
    }
    fclose($out);
} catch (DomainException $e) {
    http_response_code($e->getCode() === 403 ? 403 : 400);
    header('Content-Type: text/plain; charset=UTF-8');
    echo $e->getMessage();
} catch (Throwable $e) {
    error_log('BUBU audit export failed: ' . get_class($e));
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Activity could not be exported. Choose a shorter date range and try again.';
}
