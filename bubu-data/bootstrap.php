<?php
/** Resolve and load private installation configuration once, outside the webroot. */

require_once __DIR__ . '/lib/application.php';

if (file_exists(__DIR__ . '/../private/config.php')) {
    define('CONFIG_PATH', __DIR__ . '/../private/config.php');
    define('DATA_DIR', __DIR__ . '/../private/data');
} elseif (file_exists(__DIR__ . '/../config.php')) {
    // Supported pre-private/ layout; retained for existing installations.
    define('CONFIG_PATH', __DIR__ . '/../config.php');
    define('DATA_DIR', __DIR__ . '/../data');
} else {
    http_response_code(500);
    die('Configuration not found.');
}

require_once CONFIG_PATH;
require_once __DIR__ . '/lib/http-security.php';
