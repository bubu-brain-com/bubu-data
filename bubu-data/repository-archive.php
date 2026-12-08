<?php
/** Authenticated snapshot downloads; archive creation finishes before any body is sent. */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/repository.php';
require_once __DIR__ . '/lib/archive-response.php';
$archive = null;
try {
    [$customer, $args] = archive_request();
    $archive = (new RepositoryService($customer['id']))->snapshotArchive($args);
    archive_send($archive, $archive['format'], $archive['filename']);
} catch (Throwable $e) {
    archive_error($e);
} finally {
    if ($archive && is_resource($archive['stream'])) {
        fclose($archive['stream']);
    }
}
