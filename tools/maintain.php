<?php
/** Run with the same private configuration and service identity as the application. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$limit = 100;
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--help') {
        echo "Usage: php tools/maintain.php [--limit=1..1000]\n";
        exit(0);
    }
    if (!preg_match('/\A--limit=([1-9][0-9]{0,3})\z/D', $argument, $match) || (int) $match[1] > 1000) {
        fwrite(STDERR, "Invalid maintenance argument. Use --help.\n");
        exit(2);
    }
    $limit = (int) $match[1];
}
require_once __DIR__ . '/../bubu-data/bootstrap.php';
require_once __DIR__ . '/../bubu-data/lib/large-uploads.php';
try {
    $receipt = LargeUploads::maintain(db(), $limit);
    echo json_encode($receipt, JSON_UNESCAPED_SLASHES) . "\n";
    exit($receipt['accounts_pending'] || $receipt['expired_uploads_pending'] ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, 'Maintenance failed: ' . get_class($error) . ". Inspect private storage and retry.\n");
    exit(1);
}
