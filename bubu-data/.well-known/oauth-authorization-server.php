<?php
require_once __DIR__ . '/../lib/oauth-metadata.php';
header('Content-Type: application/json');
header('Cache-Control: public, max-age=3600');
echo json_encode(oauth_server_metadata(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
