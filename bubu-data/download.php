<?php
/**
 * download.php — Signed-URL File-Download
 *
 * Two modes:
 * 1. ?id=FILE_ID — Direct download for signed-in accounts
 * 2. ?t=TOKEN — Signed download URL for agents; valid for one hour
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/security.php';

// Enforce HTTPS
enforce_ssl();

$file = null;

// Mode 1: Signed URL Token
if (isset($_GET['t'])) {
    $token = is_string($_GET['t']) ? $_GET['t'] : '';
    $result = Security::verify_signed_url($token);
    if ($result === false) {
        http_response_code(403);
        die('Invalid or expired download link.');
    }

    $fileId = $result['fileId'];
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM files WHERE id = ? AND name != ?');
    $stmt->execute([$fileId, '.folder']);
    $file = $stmt->fetch();

    if (!$file) {
        http_response_code(404);
        die('File not found.');
    }
    $base = Security::sanitize_path($result['agent']['folder']);
    $path = Security::sanitize_path($file['path']);
    if (
        $file['customer_id'] !== $result['customer'] ||
        $base === false ||
        $path === false ||
        !($base === '/' || $path === $base || str_starts_with($path, $base . '/'))
    ) {
        http_response_code(403);
        die('This file is outside the current access scope.');
    }
}

// Mode 2: signed-in account
elseif (isset($_GET['id'])) {
    Auth::startSession();
    if (!Auth::isLoggedIn()) {
        http_response_code(403);
        die('Sign in to continue.');
    }

    $fileId = $_GET['id'];
    $customerId = Auth::customerId();
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM files WHERE id = ? AND customer_id = ? AND name != ?');
    $stmt->execute([$fileId, $customerId, '.folder']);
    $file = $stmt->fetch();

    if (!$file) {
        http_response_code(404);
        die('File not found.');
    }
} else {
    http_response_code(400);
    die('No download parameter provided.');
}

require_once __DIR__ . '/lib/file-response.php';
file_response(empty($file['object_key']) ? $file['bytes'] : $file, $file['name']);
exit();
