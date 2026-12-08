<?php
/**
 * lib/vault.php — File operations: list, read, upload, and delete.
 * Small files use SQLite BLOBs; large files reference private immutable chunks.
 * Virtual folders use customer-scoped paths and explicit .folder placeholders.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/file-management.php';
require_once __DIR__ . '/repository-storage.php';
require_once __DIR__ . '/file-objects.php';

class Vault
{
    use FileManagement;

    private PDO $pdo;
    private string $customerId;

    public function __construct(string $customerId)
    {
        $this->pdo = db();
        $this->customerId = $customerId;
    }

    /**
     * Return all folders for the folder tree in the interface.
     */
    public function getAllFolders(): array
    {
        return $this->fmAllFolders();
    }

    /**
     * Create an explicit virtual folder entry.
     * Store the folder as an empty placeholder file.
     */
    public function createFolder(string $parent, string $name): array|false
    {
        return $this->fmCreateFolder($parent, $name);
    }

    public function renameFolder(string $oldPath, string $newName): bool
    {
        $parent = Security::parent_path($oldPath);
        return $this->fmMoveFolder($oldPath, ($parent === '/' ? '' : $parent) . '/' . $newName);
    }

    /**
     * Delete a folder recursively, including its files and subfolders.
     */
    public function deleteFolder(string $path): bool
    {
        return $this->fmDeleteFolder($path, true);
    }

    /**
     * List all customer files for the overview.
     */
    public function listAllFiles(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, path, name, mime, size, created, uploaded_by 
             FROM files 
             WHERE customer_id = ? AND name != ? 
             ORDER BY path ASC, name ASC',
        );
        $stmt->execute([$this->customerId, '.folder']);
        return $stmt->fetchAll();
    }

    public function uploadFile(
        string $folder,
        string $filename,
        string $data,
        string $uploadedBy = 'customer',
    ): array|false {
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            db_lock_quota($this->pdo, $this->customerId);
            $result = $this->storeSmallFile($folder, $filename, $data, $uploadedBy);
            if ($ownsTransaction) $this->pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    private function storeSmallFile(string $folder, string $filename, string $data, string $uploadedBy): array|false
    {
        $folder = Security::sanitize_path($folder);
        if ($folder === false) {
            return false;
        }

        $folder = rtrim($folder, '/');
        if ($folder === '') {
            $folder = '/';
        }

        if (!$this->fmFolderExists($folder)) {
            throw new DomainException('Destination folder does not exist.');
        }
        if (!$this->fmNameValid($filename)) {
            throw new DomainException('Invalid file name.');
        }
        if ($this->fmFolderExists(($folder === '/' ? '' : $folder) . '/' . $filename)) {
            throw new DomainException('A folder with this name already exists.');
        }
        if ($this->fmFind($folder, $filename)) {
            throw new DomainException(
                'The file already exists. Explicitly replace it or choose another name.',
            );
        }
        $size = strlen($data);
        if (!Security::check_size($size)) {
            throw new DomainException('File exceeds the configured size limit.');
        }

        $mime = Security::detect_mime($data);

        // Check the storage limit.
        $used = $this->getStorageUsed();
        $customer = $this->getCustomer();
        if ($used + $size > $customer['storage_limit']) {
            throw new DomainException('Storage limit reached.');
        }

        // Calculate the hash.
        $hash = hash('sha256', $data);

        $id = db_generate_id();
        $stmt = $this->pdo->prepare(
            'INSERT INTO files (id, customer_id, path, name, mime, size, blob_hash, bytes, uploaded_by, created) 
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
        );
        $stmt->execute([
            $id,
            $this->customerId,
            $folder,
            $filename,
            $mime,
            $size,
            $hash,
            $data,
            $uploadedBy,
            time(),
        ]);

        return [
            'id' => $id,
            'path' => $folder,
            'name' => $filename,
            'mime' => $mime,
            'size' => $size,
            'hash' => $hash,
        ];
    }

    public function getFile(string $fileId): array|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM files WHERE id = ? AND customer_id = ? AND name != ?',
        );
        $stmt->execute([$fileId, $this->customerId, '.folder']);
        $file = $stmt->fetch();
        if (!$file) {
            return false;
        }
        return $file;
    }

    /**
     * Delete a file.
     */
    public function deleteFile(string $fileId): bool
    {
        $file = $this->getFile($fileId);
        $stmt = $this->pdo->prepare(
            'DELETE FROM files WHERE id = ? AND customer_id = ? AND name != ?',
        );
        $result = $stmt->execute([$fileId, $this->customerId, '.folder']);
        if ($file && !empty($file['object_key'])) FileObjects::collect($this->pdo, $this->customerId, $file['object_key']);
        return $result;
    }

    /**
     * Calculate the total storage used by the customer.
     */
    public function getStorageUsed(): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(SUM(size), 0) as total FROM files WHERE customer_id = ? AND name != ?',
        );
        $stmt->execute([$this->customerId, '.folder']);
        $row = $stmt->fetch();
        return (int) $row['total'] + repository_storage_used($this->pdo, $this->customerId)
            + large_upload_reserved($this->pdo, $this->customerId)
            + upload_artifact_storage_used($this->pdo, $this->customerId);
    }

    public function copyFile(string $id, string $destination, string $by): array
    {
        $file = $this->getFile($id);
        if (!$file) throw new DomainException('File not found.', 404);
        if (empty($file['object_key'])) return $this->fmWrite($destination, $file['bytes'], $by);
        $this->pdo->beginTransaction();
        try {
            db_lock_quota($this->pdo, $this->customerId);
            $file = $this->getFile($id);
            if (!$file) throw new DomainException('File no longer exists.', 409);
            $destination = $this->fmPath($destination);
            $folder = Security::parent_path($destination);
            $name = basename($destination);
            if (!$this->fmNameValid($name) || !$this->fmFolderExists($folder)
                || $this->fmFind($folder, $name) || $this->fmFolderExists($destination)) {
                throw new DomainException('Invalid or occupied destination.', 409);
            }
            if ($this->getStorageUsed() + (int) $file['size'] > (int) $this->getCustomer()['storage_limit']) throw new DomainException('Storage quota exceeded.', 507);
            $newId = db_generate_id();
            $insert = $this->pdo->prepare("INSERT INTO files(id,customer_id,path,name,mime,size,blob_hash,bytes,uploaded_by,created,object_key) VALUES(?,?,?,?,?,?,?,'',?,?,?)");
            $insert->execute([$newId,$this->customerId,$folder,$name,$file['mime'],(int)$file['size'],$file['blob_hash'],$by,time(),$file['object_key']]);
            $this->pdo->commit();
            return ['id'=>$newId,'path'=>$folder,'name'=>$name,'mime'=>$file['mime'],'size'=>(int)$file['size'],'hash'=>$file['blob_hash']];
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
    }

    /**
     * Get the customer account creation time.
     */
    private function getCustomer(): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM customers WHERE id = ?');
        $stmt->execute([$this->customerId]);
        return $stmt->fetch();
    }

    private function getFolderPlaceholder(string $path): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM files WHERE customer_id = ? AND path = ? AND name = ?',
        );
        $stmt->execute([$this->customerId, $path, '.folder']);
        return (bool) $stmt->fetch();
    }

    public function createAgent(
        string $name,
        string $folder,
        bool $canRead,
        bool $canWrite,
        bool $canDelete,
        bool $canManage = false,
        bool $canRepoCreate = false,
    ): array|false {
        // Check the number of agents.
        $stmt = $this->pdo->prepare('SELECT COUNT(*) as c FROM agent_tokens WHERE customer_id = ?');
        $stmt->execute([$this->customerId]);
        $count = (int) $stmt->fetch()['c'];
        if ($count >= MAX_AGENTS) {
            return false;
        }

        $folder = Security::sanitize_path($folder);
        if ($folder === false) {
            return false;
        }
        $folder = rtrim($folder, '/');
        if ($folder === '') {
            $folder = '/';
        }

        // The folder must exist.
        if (!$this->getFolderPlaceholder($folder) && $folder !== '/') {
            // Create the folder automatically if it does not exist.
            $this->createFolder(
                Security::parent_path($folder) === '.' ? '/' : Security::parent_path($folder),
                basename($folder),
            );
        }

        $name = trim($name);
        if ($name === '') {
            return false;
        }

        $token = Security::generate_token();
        $tokenHash = Security::hash_token($token);
        $id = db_generate_id();

        $stmt = $this->pdo->prepare(
            'INSERT INTO agent_tokens (id, customer_id, name, token_hash, folder, can_read, can_write, can_delete, can_manage, can_repo_create, created, last_used) 
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL)',
        );
        $stmt->execute([
            $id,
            $this->customerId,
            $name,
            $tokenHash,
            $folder,
            $canRead ? 1 : 0,
            $canWrite ? 1 : 0,
            $canDelete ? 1 : 0,
            $canManage ? 1 : 0,
            $canRepoCreate ? 1 : 0,
            time(),
        ]);

        return [
            'id' => $id,
            'name' => $name,
            'folder' => $folder,
            'token' => $token, // Return the plaintext token only once.
            'can_read' => $canRead,
            'can_write' => $canWrite,
            'can_delete' => $canDelete,
            'can_manage' => $canManage,
            'can_repo_create' => $canRepoCreate,
        ];
    }

    public function updateAgent(
        string $agentId,
        string $name,
        string $folder,
        bool $canRead,
        bool $canWrite,
        bool $canDelete,
        bool $canManage = false,
        bool $canRepoCreate = false,
    ): bool {
        $folder = Security::sanitize_path($folder);
        if ($folder === false) {
            return false;
        }
        $folder = rtrim($folder, '/');
        if ($folder === '') {
            $folder = '/';
        }

        $stmt = $this->pdo->prepare(
            'UPDATE agent_tokens SET name = ?, folder = ?, can_read = ?, can_write = ?, can_delete = ?, can_manage = ?, can_repo_create = ? WHERE id = ? AND customer_id = ?',
        );
        return $stmt->execute([
            trim($name),
            $folder,
            $canRead ? 1 : 0,
            $canWrite ? 1 : 0,
            $canDelete ? 1 : 0,
            $canManage ? 1 : 0,
            $canRepoCreate ? 1 : 0,
            $agentId,
            $this->customerId,
        ]);
    }

    public function deleteAgent(string $agentId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM agent_tokens WHERE id = ? AND customer_id = ?');
        return $stmt->execute([$agentId, $this->customerId]);
    }

    public function listAgents(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, folder, can_read, can_write, can_delete, can_manage, can_repo_create, created, last_used 
             FROM agent_tokens WHERE customer_id = ? ORDER BY created DESC',
        );
        $stmt->execute([$this->customerId]);
        return $stmt->fetchAll();
    }

    public function getAgent(string $agentId): array|false
    {
        $stmt = $this->pdo->prepare('SELECT * FROM agent_tokens WHERE id = ? AND customer_id = ?');
        $stmt->execute([$agentId, $this->customerId]);
        $agent = $stmt->fetch();
        return $agent ?: false;
    }

    /**
     * Upload a file to the assigned agent folder for MCP.
     * Accept subfolders in filename, for example "2026/invoice.pdf".
     */
    public function agentUploadFile(array $agent, string $filename, string $data): array|false
    {
        $this->fmPermission($agent, 'can_write');
        $full = $this->fmAgentPath($agent, $filename, false);
        return $this->uploadFile(
            Security::parent_path($full),
            basename($full),
            $data,
            'agent:' . $agent['name'],
        );
    }

    /**
     * List files in the assigned agent folder for MCP.
     * Include descendants inside the assigned folder.
     */
    public function agentListFiles(array $agent): array
    {
        $this->fmPermission($agent, 'can_read');
        return array_values(
            array_filter(
                $this->fmScopeRows(
                    'files',
                    $this->fmPath($agent['folder']),
                    'name,path,mime,size,created',
                ),
                fn($file) => $file['name'] !== '.folder',
            ),
        );
    }

    /**
     * Read a file for an agent using an MCP signed URL.
     * Search the assigned folder and its descendants.
     */
    public function agentReadFile(array $agent, string $filename): array|false
    {
        $this->fmPermission($agent, 'can_read');
        $full = $this->fmAgentPath($agent, $filename, false);
        $file = $this->fmFind(Security::parent_path($full), basename($full));
        if (!$file) {
            return false;
        }
        $expires = time() + 3600;
        return [
            'url' =>
                BubuApplication::url() .
                '/download.php?t=' .
                urlencode(Security::make_signed_url($file['id'], $expires, $agent)),
            'mime' => $file['mime'],
            'size' => (int) $file['size'],
            'expires' => $expires,
        ];
    }
}
