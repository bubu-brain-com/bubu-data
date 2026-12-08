<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/vault.php';
require_once __DIR__ . '/lib/repository-archive.php';
require_once __DIR__ . '/lib/archive-response.php';
$archive = null;
$pdo = null;
try {
    [$customer, $args] = archive_request();
    RepositoryArchive::validateSelection($args);
    foreach ($args['paths'] ?? [] as $path) {
        if ($path !== Security::sanitize_path($path)) {
            throw new DomainException('Invalid selection path.', 400);
        }
    }
    $pdo = db();
    $pdo->beginTransaction();
    $vault = new Vault($customer['id']);
    $files = $vault->listAllFiles();
    $tree = [];
    $total = 0;
    $matched = [];
    foreach ($files as $file) {
        $path = ($file['path'] === '/' ? '' : $file['path']) . '/' . $file['name'];
        $include = !empty($args['all']);
        foreach ($args['paths'] ?? [] as $selected) {
            if (
                $selected === '/' ||
                $path === $selected ||
                str_starts_with($path, $selected . '/')
            ) {
                $include = true;
                $matched[$selected] = true;
            }
        }
        if (!$include) {
            continue;
        }
        $relative = ltrim($path, '/');
        RepositoryArchive::safePath($relative);
        $total += (int) $file['size'];
        if ($total > RepositoryArchive::MAX_BYTES || count($tree) >= 2000) {
            throw new DomainException(
                'The selection is too large. Download a smaller selection.',
                413,
            );
        }
        $tree[$relative] = ['id' => $file['id'], 'mode' => '100644'];
    }
    foreach ($vault->getAllFolders() as $folder) {
        $include = !empty($args['all']);
        foreach ($args['paths'] ?? [] as $selected) {
            if (
                $selected === '/' ||
                $folder['path'] === $selected ||
                str_starts_with($folder['path'], $selected . '/')
            ) {
                $include = true;
                $matched[$selected] = true;
            }
        }
        if (!$include) {
            continue;
        }
        $relative = ltrim($folder['path'], '/');
        if ($relative === '') {
            continue;
        }
        RepositoryArchive::safePath($relative);
        if (isset($tree[$relative])) {
            throw new DomainException(
                'A file and a folder have the same path in this selection.',
                400,
            );
        }
        if (count($tree) >= 2000) {
            throw new DomainException('Too many items. Download a smaller selection.', 413);
        }
        $tree[$relative] = ['directory' => true, 'mode' => '100755'];
    }
    foreach ($args['paths'] ?? [] as $selected) {
        if (!isset($matched[$selected])) {
            throw new DomainException(
                'A selected path no longer exists. Refresh the selection.',
                404,
            );
        }
    }
    if (!$tree) {
        throw new DomainException('Select at least one file or folder to download.', 400);
    }
    ksort($tree, SORT_STRING);
    $archive = RepositoryArchive::build($args['format'], $tree, function ($entry) use ($vault) {
        $file = $vault->getFile($entry['id']);
        if (!$file) {
            throw new DomainException('This file is no longer available.', 409);
        }
        $file['bytes'] = FileObjects::bytes($file, MAX_FILE_SIZE);
        if (!is_string($file['bytes'] ?? null)) {
            throw new DomainException('The file could not be read safely.', 500);
        }
        return $file;
    });
    $pdo->commit();
    archive_send($archive, $args['format'], 'selected-files.' . $args['format']);
} catch (Throwable $e) {
    if ($pdo && $pdo->inTransaction()) $pdo->rollBack();
    archive_error($e);
} finally {
    if ($archive && is_resource($archive['stream'])) {
        fclose($archive['stream']);
    }
}
