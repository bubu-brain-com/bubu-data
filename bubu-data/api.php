<?php
/**
 * api.php — AJAX-Endpoints (Folder CRUD, File-Upload, Agent-CRUD, etc.)
 *
 * All POST requests require a CSRF token.
 * Responses are JSON.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/vault.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/repository.php';
require_once __DIR__ . '/lib/large-uploads.php';

// Enforce HTTPS
enforce_ssl();

Auth::startSession();
header('Cache-Control: no-store, private');

// POST requests only
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Security::json_response(['error' => 'Method not allowed'], 405);
}

// PHP empties multipart fields when post_max_size is exceeded. Report the cause.
if (
    $_SERVER['REQUEST_METHOD'] === 'POST' &&
    empty($_POST) &&
    (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0
) {
    Security::json_response(
        [
            'error' =>
                'The upload request could not be processed. Check the PHP and proxy request-size limits.',
        ],
        413,
    );
}

// Validate the CSRF token
if (!Security::csrf_check()) {
    Security::json_response(['error' => 'Invalid CSRF token'], 403);
}

// Require sign-in
if (!Auth::isLoggedIn()) {
    Security::json_response(['error' => 'Not authenticated'], 401);
}

$customer = Auth::currentCustomer();
if (!$customer || $customer['activated'] != 1) {
    Security::json_response(['error' => 'Account not active'], 403);
}

$vault = new Vault($customer['id']);
$action = $_POST['action'] ?? '';

try {
    if (!is_string($action)) {
        throw new DomainException('Invalid action.');
    }
    foreach ($_POST as $key => $value) {
        if (!is_string($value)) {
            throw new DomainException('Invalid form field: ' . $key, 400);
        }
    }
    if (str_starts_with($action, 'repo_')) {
        if (!is_string($_POST['payload'] ?? '')) {
            throw new DomainException('Invalid project parameters.');
        }
        if (
            strlen($_POST['payload'] ?? '') >
            max(8388608, (int) ceil((MAX_FILE_SIZE * 4) / 3) + 1048576)
        ) {
            throw new DomainException('The project request exceeds the size limit.', 413);
        }
        try {
            $args = json_decode($_POST['payload'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new DomainException('Invalid project JSON.');
        }
        if (!is_array($args)) {
            throw new DomainException('Invalid project parameters.');
        }
        $result = (new RepositoryService($customer['id']))->call($action, $args);
        Security::json_response(['ok' => true, 'result' => $result]);
    }
    switch ($action) {
        case 'upload_capabilities':
            Security::json_response(['ok' => true] + LargeUploads::capabilities());
            break;
        case 'upload_start':
            $size = $_POST['size'] ?? '';
            if (!preg_match('/\A[1-9][0-9]{0,10}\z/D', $size)) throw new DomainException('Invalid file size.', 400);
            $upload = (new LargeUploads($customer['id']))->start($_POST['parent'] ?? '/', $_POST['name'] ?? '', (int) $size, $_POST['mime'] ?? 'application/octet-stream', $_POST['relative_path'] ?? null);
            Security::json_response(['ok' => true, 'upload' => $upload]);
            break;
        case 'create_folder':
            $parent = $_POST['parent'] ?? '/';
            $name = trim($_POST['folder_name'] ?? '');
            $result = $vault->createFolder($parent, $name);
            if ($result === false) {
                Security::json_response(
                    [
                        'error' =>
                            'The folder could not be created. Check its name and whether it already exists.',
                    ],
                    400,
                );
            }
            Audit::log($customer['id'], null, 'folder_create', $result['path']);
            Security::json_response(['ok' => true, 'folder' => $result]);
            break;

        case 'rename_folder':
            $oldPath = $_POST['old_path'] ?? '';
            $newName = trim($_POST['new_name'] ?? '');
            $result = $vault->renameFolder($oldPath, $newName);
            if (!$result) {
                Security::json_response(['error' => 'Rename failed'], 400);
            }
            Audit::log($customer['id'], null, 'folder_rename', $oldPath . ' → ' . $newName);
            Security::json_response(['ok' => true]);
            break;

        case 'delete_folder':
            $folderPath = $_POST['folder_path'] ?? '';
            $result = $vault->deleteFolder($folderPath);
            if (!$result) {
                Security::json_response(['error' => 'The item could not be deleted'], 400);
            }
            Audit::log($customer['id'], null, 'folder_delete', $folderPath);
            Security::json_response(['ok' => true]);
            break;

        case 'move_folder':
            $vault->fmMoveFolder($_POST['source'] ?? '', $_POST['destination'] ?? '');
            Audit::log($customer['id'], null, 'folder_move', $_POST['source'] ?? '');
            Security::json_response(['ok' => true]);
            break;
        case 'copy_file':
            $file = $vault->getFile($_POST['file_id'] ?? '');
            if (!$file) {
                Security::json_response(['error' => 'File not found.'], 404);
            }
            $name = $_POST['new_name'] ?? '';
            if (!$vault->fmNameValid($name)) {
                Security::json_response(['error' => 'Invalid filename.'], 400);
            }
            $result = $vault->copyFile(
                $file['id'],
                ($file['path'] === '/' ? '' : $file['path']) . '/' . $name,
                'customer',
            );
            Audit::log($customer['id'], null, 'file_copy', $name);
            Security::json_response(['ok' => true, 'file' => $result]);
            break;
        case 'rename_file':
            $file = $vault->getFile($_POST['file_id'] ?? '');
            if (!$file) {
                Security::json_response(['error' => 'File not found.'], 404);
            }
            $vault->fmMoveFileId($file['id'], $file['path'], $_POST['new_name'] ?? '');
            Audit::log($customer['id'], null, 'file_rename', $file['name']);
            Security::json_response(['ok' => true]);
            break;
        case 'read_text':
            $file = $vault->getFile($_POST['file_id'] ?? '');
            if (!$file) {
                Security::json_response(['error' => 'File not found.'], 404);
            }
            if ((int) $file['size'] > 1048576) throw new DomainException('The editor supports files up to 1 MiB. Download this file instead.', 413);
            $file['bytes'] = FileObjects::bytes($file, 1048576);
            if (
                strlen($file['bytes']) > 1048576 ||
                str_contains($file['bytes'], "\0") ||
                !mb_check_encoding($file['bytes'], 'UTF-8')
            ) {
                Security::json_response(
                    [
                        'error' =>
                            'The editor supports UTF-8 files up to 1 MiB. Download this file instead.',
                    ],
                    400,
                );
            }
            Security::json_response([
                'ok' => true,
                'text' => $file['bytes'],
                'hash' => $file['blob_hash'],
                'name' => $file['name'],
            ]);
            break;
        case 'save_text_exact':
            // JSON escapes line endings before multipart normalization. The distinct action
            // fails closed against an old API during an incomplete FTP upload.
            $encoded = $_POST['content_json'] ?? null;
            if (
                !is_string($encoded) ||
                strlen($encoded) > 6291458 ||
                array_key_exists('content', $_POST)
            ) {
                Security::json_response(['error' => 'Invalid text payload.'], 400);
            }
            try {
                $decoded = json_decode($encoded, true, 2, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                Security::json_response(['error' => 'Invalid text payload.'], 400);
            }
            if (!is_string($decoded)) {
                Security::json_response(['error' => 'Text content must be a string.'], 400);
            }
            $_POST['content'] = $decoded;
        // Fall through: same permission, hash, UTF-8 and size checks as legacy clients.
        case 'save_text':
            if (empty($_POST['file_id'])) {
                $name = $_POST['new_name'] ?? '';
                $folder = $vault->fmPath($_POST['folder'] ?? '/');
                $text = $_POST['content'] ?? '';
                if (
                    !$vault->fmNameValid($name) ||
                    strlen($text) > 1048576 ||
                    str_contains($text, "\0") ||
                    !mb_check_encoding($text, 'UTF-8')
                ) {
                    Security::json_response(
                        ['error' => 'Check the filename and keep text content within 1 MiB.'],
                        400,
                    );
                }
                $result = $vault->fmWrite(
                    ($folder === '/' ? '' : $folder) . '/' . $name,
                    $text,
                    'customer',
                );
                Audit::log($customer['id'], null, 'file_create', $name);
                Security::json_response(['ok' => true, 'file' => $result]);
            }
            $file = $vault->getFile($_POST['file_id'] ?? '');
            if (!$file) {
                Security::json_response(['error' => 'File not found.'], 404);
            }
            if (!hash_equals($file['blob_hash'], $_POST['expected_hash'] ?? '')) {
                Security::json_response(
                    ['error' => 'This file changed after you opened it. Reopen it before saving.'],
                    409,
                );
            }
            $text = $_POST['content'] ?? '';
            if (
                strlen($text) > 1048576 ||
                str_contains($text, "\0") ||
                !mb_check_encoding($text, 'UTF-8')
            ) {
                Security::json_response(
                    ['error' => 'Only UTF-8 text up to 1 MiB is supported.'],
                    400,
                );
            }
            $result = $vault->fmWrite(
                ($file['path'] === '/' ? '' : $file['path']) . '/' . $file['name'],
                $text,
                'customer',
                true,
                $_POST['expected_hash'] ?? null,
            );
            Audit::log($customer['id'], null, 'file_edit', $file['name']);
            Security::json_response(['ok' => true, 'file' => $result]);
            break;

        case 'upload_file':
            $folder = $_POST['folder'] ?? '/';
            if (!isset($_FILES['file'])) {
                Security::json_response(['error' => 'No file was uploaded'], 400);
            }

            $file = $_FILES['file'];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errors = [
                    UPLOAD_ERR_INI_SIZE => 'The file exceeds the PHP upload limit',
                    UPLOAD_ERR_FORM_SIZE => 'The file exceeds the size limit',
                    UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded',
                    UPLOAD_ERR_NO_FILE => 'No file was provided',
                    UPLOAD_ERR_NO_TMP_DIR => 'Temporary directory unavailable',
                    UPLOAD_ERR_CANT_WRITE => 'The file could not be written',
                ];
                Security::json_response(
                    ['error' => $errors[$file['error']] ?? 'Upload failed'],
                    400,
                );
            }

            if ($file['size'] > MAX_FILE_SIZE) {
                Security::json_response(
                    [
                        'error' =>
                            'The file exceeds the maximum size (' .
                            MAX_FILE_SIZE / 1048576 .
                            ' MiB)',
                    ],
                    400,
                );
            }

            $data = file_get_contents($file['tmp_name'], false, null, 0, MAX_FILE_SIZE + 1);
            if ($data === false) {
                Security::json_response(['error' => 'The file could not be read'], 400);
            }

            // Directory picker paths are untrusted input, confined to the selected folder.
            $relative = $_POST['relative_path'] ?? $file['name'];
            if (
                !is_string($relative) ||
                str_starts_with($relative, '/') ||
                str_contains($relative, '\\')
            ) {
                throw new DomainException('Invalid relative upload path.');
            }
            $parts = explode('/', $relative);
            foreach ($parts as $part) {
                if (!$vault->fmNameValid($part)) {
                    throw new DomainException('Invalid relative upload path.');
                }
            }
            if (array_pop($parts) !== $file['name']) {
                throw new DomainException('The filename does not match the upload path.');
            }
            $folder = $vault->fmPath($folder);
            if (!$vault->fmFolderExists($folder)) {
                throw new DomainException('Destination folder is missing.');
            }
            $pdo = db();
            $pdo->beginTransaction();
            try {
                foreach ($parts as $part) {
                    $next = ($folder === '/' ? '' : $folder) . '/' . $part;
                    if (!$vault->fmFolderExists($next)) {
                        $vault->createFolder($folder, $part);
                    }
                    $folder = $next;
                }
                $result = $vault->uploadFile($folder, $file['name'], $data, 'customer');
                if (!$result) {
                    throw new DomainException('Upload failed.');
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            if ($result === false) {
                Security::json_response(
                    [
                        'error' =>
                            'Upload rejected. Check the filename, file size and available storage.',
                    ],
                    400,
                );
            }

            Audit::log(
                $customer['id'],
                null,
                'file_upload',
                $result['path'] . '/' . $result['name'],
            );
            Security::json_response(['ok' => true, 'file' => $result]);
            break;

        case 'delete_file':
            $fileId = $_POST['file_id'] ?? '';
            $result = $vault->deleteFile($fileId);
            if (!$result) {
                Security::json_response(['error' => 'The item could not be deleted'], 400);
            }
            Audit::log($customer['id'], null, 'file_delete', $fileId);
            Security::json_response(['ok' => true]);
            break;

        case 'move_file':
            $fileId = $_POST['file_id'] ?? '';
            $targetFolder = $_POST['target_folder'] ?? '/';
            if (empty($fileId)) {
                Security::json_response(['error' => 'No file was specified'], 400);
            }
            $result = $vault->fmMoveFileId($fileId, $targetFolder);
            if (!$result) {
                Security::json_response(['error' => 'Move failed'], 400);
            }
            Audit::log($customer['id'], null, 'file_move', $targetFolder);
            Security::json_response(['ok' => true]);
            break;

        case 'create_agent':
            $name = trim($_POST['agent_name'] ?? '');
            $folder = $_POST['agent_folder'] ?? '/';
            $canRead = isset($_POST['can_read']);
            $canWrite = isset($_POST['can_write']);
            $canDelete = isset($_POST['can_delete']);

            $result = $vault->createAgent(
                $name,
                $folder,
                $canRead,
                $canWrite,
                $canDelete,
                isset($_POST['can_manage']),
                isset($_POST['can_repo_create']),
            );
            if ($result === false) {
                Security::json_response(
                    [
                        'error' =>
                            'The agent could not be created. Check the settings and account agent limit.',
                    ],
                    400,
                );
            }

            Audit::log($customer['id'], null, 'agent_create', $result['name']);
            Security::json_response(['ok' => true, 'agent' => $result]);
            break;

        case 'update_agent':
            $agentId = $_POST['agent_id'] ?? '';
            $name = trim($_POST['agent_name'] ?? '');
            $folder = $_POST['agent_folder'] ?? '/';
            $canRead = isset($_POST['can_read']);
            $canWrite = isset($_POST['can_write']);
            $canDelete = isset($_POST['can_delete']);

            $result = $vault->updateAgent(
                $agentId,
                $name,
                $folder,
                $canRead,
                $canWrite,
                $canDelete,
                isset($_POST['can_manage']),
                isset($_POST['can_repo_create']),
            );
            if (!$result) {
                Security::json_response(['error' => 'Update failed'], 400);
            }
            Audit::log($customer['id'], null, 'agent_update', $name);
            Security::json_response(['ok' => true]);
            break;

        case 'delete_agent':
            $agentId = $_POST['agent_id'] ?? '';
            $agentName = '(unknown)';
            $agent = $vault->getAgent($agentId);
            if (is_array($agent)) {
                $agentName = $agent['name'] ?? $agentId;
            }
            $result = $vault->deleteAgent($agentId);
            if (!$result) {
                Security::json_response(['error' => 'The item could not be deleted'], 400);
            }
            Audit::log($customer['id'], null, 'agent_delete', $agentName);
            Security::json_response(['ok' => true]);
            break;

        case 'get_agent':
            $agentId = $_POST['agent_id'] ?? '';
            $agent = $vault->getAgent($agentId);
            if (!$agent) {
                Security::json_response(['error' => 'Agent not found'], 404);
            }
            // Do not return the token hash
            unset($agent['token_hash']);
            Security::json_response(['ok' => true, 'agent' => $agent]);
            break;

        case 'change_password':
            $oldPassword = $_POST['old_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            if (strlen($newPassword) < 8) {
                Security::json_response(
                    ['error' => 'The new password must contain at least eight characters'],
                    400,
                );
            }
            $result = Auth::changePassword($oldPassword, $newPassword);
            if (!$result) {
                Security::json_response(['error' => 'Incorrect current password'], 400);
            }
            Audit::log($customer['id'], null, 'password_change', '');
            Security::json_response(['ok' => true]);
            break;

        case 'reset_2fa':
            $password = $_POST['password'] ?? '';
            $result = Auth::reset2FA($password);
            if ($result === false) {
                Security::json_response(['error' => 'Incorrect password'], 400);
            }
            Audit::log($customer['id'], null, '2fa_reset', '');
            Security::json_response([
                'ok' => true,
                'secret' => $result['secret'],
                'redirect' => 'index.php',
            ]);
            break;

        default:
            Security::json_response(['error' => 'Unknown action: ' . $action], 400);
    }
} catch (DomainException $e) {
    Security::json_response(
        ['error' => $e->getMessage()],
        in_array($e->getCode(), [400, 403, 404, 409, 413, 503, 507], true) ? $e->getCode() : 400,
    );
} catch (JsonException $e) {
    Security::json_response(['error' => 'Invalid JSON.'], 400);
} catch (Throwable $e) {
    error_log(
        'BUBU API internal error: ' .
            get_class($e) .
            ' at ' .
            basename($e->getFile()) .
            ':' .
            $e->getLine(),
    );
    Security::json_response(
        [
            'error' =>
                'An internal error occurred. You may retry a read. Check the current state before repeating a change.',
        ],
        500,
    );
}
