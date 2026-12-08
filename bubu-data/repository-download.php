<?php
/** Signed, short-lived repository downloads; scope and live credentials are rechecked. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/repository.php';
require_once __DIR__ . '/lib/file-response.php';
enforce_ssl();
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox; default-src 'none'");
$history = null;
try {
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit();
    }
    $token = $_GET['t'] ?? '';
    if (!is_string($token) || strlen($token) > 4096) {
        throw new DomainException('Invalid download link.', 403);
    }
    $data = RepositoryService::verifyDownload($token);
    $service = RepositoryService::fromDownload($data);
    if (!empty($data['export'])) {
        // Plan and authorize before sending headers; the preparation emits no content.
        $service->call('repo_export', ['repo_id' => $data['repo']]);
        $history = tmpfile();
        if ($history === false) {
            throw new RuntimeException('Temporary export unavailable.');
        }
        $written = 0;
        $service->exportStream($data['repo'], function ($chunk) use ($history, &$written) {
            $length = strlen($chunk);
            $written += $length;
            if ($written > 134217728) {
                throw new DomainException('The history export exceeds 128 MiB.', 413);
            }
            for ($at = 0; $at < $length; ) {
                $n = fwrite($history, substr($chunk, $at, 1048576));
                if ($n === false || $n === 0) {
                    throw new RuntimeException('Export write failed.');
                }
                $at += $n;
            }
        });
        rewind($history);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="bubu-repository.fast-import"');
        header('Content-Length: ' . $written);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD' && fpassthru($history) !== $written) {
            error_log('BUBU history response interrupted.');
        }
        fclose($history);
        $history = null;
        exit();
    }
    $object = $service->downloadObject($data['repo'], $data['hash'] ?? '');
    file_response($object['bytes'], basename($data['path'] ?? 'download.bin'));
} catch (DomainException $e) {
    http_response_code(in_array($e->getCode(), [403, 404, 409, 413], true) ? $e->getCode() : 400);
    header('Content-Type: text/plain; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $e->getMessage();
    }
} catch (Throwable $e) {
    error_log('BUBU repository download failed: ' . get_class($e));
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'The download could not be prepared.';
} finally {
    if (is_resource($history)) {
        fclose($history);
    }
}
