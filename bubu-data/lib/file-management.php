<?php
/** Customer-scoped virtual filesystem. No uploaded content is executed or extracted. */
trait FileManagement
{
    public function fmPath(string $path): string
    {
        $clean = Security::sanitize_path($path);
        if ($clean === false) {
            throw new DomainException('Invalid path.');
        }
        return $clean;
    }
    public function fmInside(string $path, string $base): bool
    {
        return $base === '/' || $path === $base || str_starts_with($path, $base . '/');
    }
    public function fmNameValid(string $name): bool
    {
        return mb_check_encoding($name, 'UTF-8') &&
            $name !== '' &&
            !in_array($name, ['.', '..', '.folder'], true) &&
            mb_strlen($name) <= 255 &&
            !preg_match('~[/\\\\\x00-\x1f\x7f]~u', $name);
    }
    public function fmPermission(array $agent, string $permission): void
    {
        if (empty($agent[$permission])) {
            throw new DomainException('Missing permission: ' . $permission);
        }
    }
    public function fmAgentPath(array $agent, string $relative, bool $allowRoot = true): string
    {
        $base = $this->fmPath($agent['folder']);
        if ($relative === '' || $relative === '/') {
            if (!$allowRoot) {
                throw new DomainException('A relative file path is required.');
            }
            return $base;
        }
        if (str_starts_with($relative, '/') || str_contains($relative, '\\')) {
            throw new DomainException(
                'Only relative paths inside the assigned agent folder are allowed.',
            );
        }
        $full = $this->fmPath(($base === '/' ? '' : $base) . '/' . $relative);
        if (!$this->fmInside($full, $base) || (!$allowRoot && $full === $base)) {
            throw new DomainException('Path is outside the granted scope.');
        }
        return $full;
    }
    public function fmAllFolders(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT DISTINCT path FROM files WHERE customer_id = ? UNION SELECT folder FROM agent_tokens WHERE customer_id = ?',
        );
        $stmt->execute([$this->customerId, $this->customerId]);
        $paths = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $path) {
            $path = $this->fmPath($path);
            while ($path !== '/') {
                $paths[$path] = ['path' => $path, 'name' => basename($path)];
                $path = Security::parent_path($path);
            }
        }
        ksort($paths, SORT_NATURAL);
        return array_values($paths);
    }
    public function fmFolderExists(string $path): bool
    {
        $path = $this->fmPath($path);
        return $path === '/' || in_array($path, array_column($this->fmAllFolders(), 'path'), true);
    }
    public function fmFolders(string $parent = '/'): array
    {
        $parent = $this->fmPath($parent);
        return array_values(
            array_filter(
                $this->fmAllFolders(),
                fn($f) => Security::parent_path($f['path']) === $parent,
            ),
        );
    }
    public function fmFind(string $folder, string $name): array|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM files WHERE customer_id=? AND path=? AND name=? AND name!=? ORDER BY created DESC, id ASC LIMIT 2',
        );
        $stmt->execute([$this->customerId, $folder, $name, '.folder']);
        $rows = $stmt->fetchAll();
        if (count($rows) > 1) {
            throw new DomainException(
                'Ambiguous file path. Resolve duplicate names in the interface first.',
            );
        }
        return $rows[0] ?? false;
    }
    public function fmCreateFolder(string $parent, string $name): array|false
    {
        $parent = $this->fmPath($parent);
        if (!$this->fmNameValid($name) || !$this->fmFolderExists($parent)) {
            throw new DomainException('Invalid name or parent folder is missing.');
        }
        $path = ($parent === '/' ? '' : $parent) . '/' . $name;
        if ($this->fmFolderExists($path) || $this->fmFind($parent, $name)) {
            throw new DomainException('Destination name already exists.');
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO files(id,customer_id,path,name,mime,size,blob_hash,bytes,uploaded_by,created) VALUES(?,?,?,?,?,0,?,?,?,?)',
        );
        $stmt->execute([
            db_generate_id(),
            $this->customerId,
            $path,
            '.folder',
            'application/x-folder',
            hash('sha256', ''),
            '',
            'customer',
            time(),
        ]);
        return ['path' => $path, 'name' => $name];
    }
    /** Bound binary path ranges treat %, _ and Unicode names literally. */
    private function fmScopeRows(string $table, string $path, string $columns): array
    {
        $column = $table === 'agent_tokens' ? 'folder' : 'path';
        if (!in_array($table, ['files', 'agent_tokens'], true)) {
            throw new LogicException('Invalid scope table.');
        }
        $where = 'customer_id=?';
        $args = [$this->customerId];
        if ($path !== '/') {
            $where .= " AND ($column=? OR ($column>=? AND $column<?))";
            array_push($args, $path, $path . '/', $path . '0');
        }
        $stmt = $this->pdo->prepare("SELECT $columns FROM $table WHERE $where");
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    public function fmMoveFolder(string $source, string $destination): bool
    {
        $source = $this->fmPath($source);
        $destination = $this->fmPath($destination);
        if (
            $source === '/' ||
            !$this->fmFolderExists($source) ||
            $this->fmInside($destination, $source)
        ) {
            throw new DomainException('A folder cannot be moved into itself.');
        }
        if (
            !$this->fmNameValid(basename($destination)) ||
            !$this->fmFolderExists(Security::parent_path($destination)) ||
            $this->fmFolderExists($destination) ||
            $this->fmFind(Security::parent_path($destination), basename($destination))
        ) {
            throw new DomainException(
                'Destination already exists or destination folder is missing.',
            );
        }
        $this->pdo->beginTransaction();
        try {
            foreach (['files' => 'path', 'agent_tokens' => 'folder'] as $table => $column) {
                foreach ($this->fmScopeRows($table, $source, "id,$column") as $row) {
                    $new = $destination . substr($row[$column], strlen($source));
                    $update = $this->pdo->prepare(
                        "UPDATE $table SET $column=? WHERE id=? AND customer_id=?",
                    );
                    $update->execute([$new, $row['id'], $this->customerId]);
                }
            }
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
    public function fmDeleteFolder(string $path, bool $recursive = false): bool
    {
        $path = $this->fmPath($path);
        if ($path === '/' || !$this->fmFolderExists($path)) {
            throw new DomainException('Folder is missing or protected.');
        }
        foreach ($this->listAgents() as $agent) {
            if ($this->fmInside($agent['folder'], $path)) {
                throw new DomainException(
                    'The folder is assigned to an agent. Reassign or remove that access first.',
                );
            }
        }
        $ids = [];
        $objects = [];
        foreach ($this->fmScopeRows('files', $path, 'id,path,name,object_key') as $row) {
            if (!$recursive && ($row['path'] !== $path || $row['name'] !== '.folder')) {
                throw new DomainException(
                    'The folder is not empty. Recursive deletion must be selected explicitly.',
                );
            }
            $ids[] = $row['id'];
            if (!empty($row['object_key'])) $objects[$row['object_key']] = true;
        }
        $this->pdo->beginTransaction();
        try {
            $delete = $this->pdo->prepare('DELETE FROM files WHERE id=? AND customer_id=?');
            foreach ($ids as $id) {
                $delete->execute([$id, $this->customerId]);
            }
            $this->pdo->commit();
            foreach (array_keys($objects) as $key) FileObjects::collect($this->pdo, $this->customerId, $key);
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
    public function fmMoveFileId(string $id, string $folder, ?string $name = null): bool
    {
        $file = $this->getFile($id);
        if (!$file) {
            throw new DomainException('File not found.');
        }
        $folder = $this->fmPath($folder);
        $name = $name ?? $file['name'];
        if (!$this->fmFolderExists($folder) || !$this->fmNameValid($name)) {
            throw new DomainException('Invalid destination name or destination folder is missing.');
        }
        if ($file['path'] === $folder && $file['name'] === $name) {
            return true;
        }
        if (
            $this->fmFind($folder, $name) ||
            $this->fmFolderExists(($folder === '/' ? '' : $folder) . '/' . $name)
        ) {
            throw new DomainException('Destination name already exists.');
        }
        $stmt = $this->pdo->prepare('UPDATE files SET path=?,name=? WHERE id=? AND customer_id=?');
        return $stmt->execute([$folder, $name, $id, $this->customerId]);
    }
    public function fmWrite(
        string $full,
        string $data,
        string $by,
        bool $overwrite = false,
        ?string $expectedHash = null,
    ): array {
        $folder = Security::parent_path($full);
        $name = basename($full);
        $ownsTransaction = !$this->pdo->inTransaction();
        if ($ownsTransaction) $this->pdo->beginTransaction();
        try {
            db_lock_quota($this->pdo, $this->customerId);
            $existing = $this->fmFind($folder, $name);
            if (
                $expectedHash !== null &&
                (!$existing || !hash_equals($existing['blob_hash'], $expectedHash))
            ) {
                throw new DomainException(
                    'The file has changed since it was opened. Open it again.',
                    409,
                );
            }
            if ($existing && !$overwrite) {
                throw new DomainException('The file already exists. overwrite=true is required.');
            }
            if ($existing) {
                $this->deleteFile($existing['id']);
            }
            $result = $this->storeSmallFile($folder, $name, $data, $by);
            if (!$result) {
                throw new DomainException('Upload failed.');
            }
            if ($ownsTransaction) $this->pdo->commit();
            if ($ownsTransaction && $existing && !empty($existing['object_key'])) FileObjects::collect($this->pdo, $this->customerId, $existing['object_key']);
            return $result;
        } catch (Throwable $e) {
            if ($ownsTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
    public function fmAgentCall(array $agent, string $tool, array $args): array
    {
        $base = $this->fmPath($agent['folder']);
        $relative = $args['path'] ?? '/';
        $full = $this->fmAgentPath($agent, $relative);
        if (in_array($tool, ['folders_list', 'files_stat', 'files_read_text'], true)) {
            $this->fmPermission($agent, 'can_read');
        } elseif (in_array($tool, ['files_delete', 'folders_delete'], true)) {
            $this->fmPermission($agent, 'can_delete');
        } else {
            $this->fmPermission($agent, 'can_write');
            if (in_array($tool, ['folders_create', 'folders_move', 'files_move'], true)) {
                $this->fmPermission($agent, 'can_manage');
            }
        }
        if ($tool === 'folders_list') {
            if (!$this->fmFolderExists($full)) {
                throw new DomainException('Folder not found.');
            }
            $folders = $this->fmFolders($full);
            foreach ($folders as &$f) {
                $f['relative_path'] = ltrim(
                    substr($f['path'], $base === '/' ? 0 : strlen($base)),
                    '/',
                );
            }
            unset($f);
            return ['folder' => $full, 'folders' => $folders];
        }
        if ($tool === 'folders_create') {
            if ($full === $base) {
                throw new DomainException('The assigned agent root folder is protected.');
            }
            if (!empty($args['recursive'])) {
                $tail = ltrim(substr($full, $base === '/' ? 0 : strlen($base)), '/');
                $at = $base;
                foreach (explode('/', $tail) as $part) {
                    $next = ($at === '/' ? '' : $at) . '/' . $part;
                    if (!$this->fmFolderExists($next)) {
                        $this->fmCreateFolder($at, $part);
                    }
                    $at = $next;
                }
                return ['ok' => true, 'path' => $full];
            }
            return [
                'ok' => true,
                'folder' => $this->fmCreateFolder(Security::parent_path($full), basename($full)),
            ];
        }
        if ($tool === 'folders_delete') {
            if ($full === $base) {
                throw new DomainException('The assigned agent root folder is protected.');
            }
            $this->fmDeleteFolder($full, !empty($args['recursive']));
            return ['ok' => true];
        }
        if ($tool === 'folders_move') {
            if ($full === $base) {
                throw new DomainException('The assigned agent root folder is protected.');
            }
            $dest = $this->fmAgentPath($agent, $args['destination'] ?? '', false);
            $this->fmMoveFolder($full, $dest);
            return ['ok' => true, 'path' => $dest];
        }
        if ($full === $base) {
            if ($tool === 'files_stat') {
                return [
                    'type' => 'folder',
                    'path' => $relative,
                    'permissions' => array_intersect_key(
                        $agent,
                        array_flip(['can_read', 'can_write', 'can_delete', 'can_manage']),
                    ),
                ];
            }
            throw new DomainException('A file path is required.');
        }
        if ($tool === 'files_stat' && $this->fmFolderExists($full)) {
            return ['type' => 'folder', 'path' => $relative];
        }
        $file = $this->fmFind(Security::parent_path($full), basename($full));
        if ($tool === 'files_write_text') {
            if (
                !isset($args['content']) ||
                !is_string($args['content']) ||
                !mb_check_encoding($args['content'], 'UTF-8')
            ) {
                throw new DomainException('content must be UTF-8 text.');
            }
            if ($file && !empty($args['overwrite'])) {
                $this->fmPermission($agent, 'can_delete');
            }
            return ['ok' => true] +
                $this->fmWrite(
                    $full,
                    $args['content'],
                    'agent:' . $agent['name'],
                    !empty($args['overwrite']),
                    $args['expected_hash'] ?? null,
                );
        }
        if (!$file) {
            throw new DomainException('File not found.');
        }
        if ($tool === 'files_stat') {
            return [
                'type' => 'file',
                'path' => $relative,
                'name' => $file['name'],
                'mime' => $file['mime'],
                'size' => (int) $file['size'],
                'hash' => $file['blob_hash'],
            ];
        }
        if ($tool === 'files_read_text') {
            $contents = FileObjects::bytes($file, 1048576);
            if (
                str_contains($contents, "\0") ||
                !mb_check_encoding($contents, 'UTF-8')
            ) {
                throw new DomainException(
                    'Not UTF-8 text or larger than 1 MiB. Use files_read to download it.',
                );
            }
            return ['path' => $relative, 'text' => $contents, 'hash' => $file['blob_hash']];
        }
        if ($tool === 'files_delete') {
            return ['ok' => $this->deleteFile($file['id'])];
        }
        $dest = $this->fmAgentPath($agent, $args['destination'] ?? '', false);
        if ($tool === 'files_move') {
            $this->fmMoveFileId($file['id'], Security::parent_path($dest), basename($dest));
            return ['ok' => true, 'path' => $args['destination']];
        }
        if ($tool === 'files_copy') {
            $this->fmPermission($agent, 'can_read');
            return ['ok' => true] +
                $this->copyFile($file['id'], $dest, 'agent:' . $agent['name']);
        }
        throw new DomainException('Unknown file operation.');
    }
}
