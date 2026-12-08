<?php
require_once __DIR__ . '/vault.php';
require_once __DIR__ . '/credentials.php';
require_once __DIR__ . '/file-objects.php';
require_once __DIR__ . '/audit.php';

/** Resumable, scoped uploads with bounded bodies and atomic metadata publication. */
class LargeUploads
{
    public const MAX_SIZE = 5368709120;
    private PDO $pdo;

    public function __construct(private string $customer, private ?array $agent = null)
    {
        $this->pdo = db();
        if (PHP_INT_SIZE < 8) throw new DomainException('Large files require a 64-bit PHP runtime.', 503);
    }

    public static function capabilities(): array
    {
        return ['max_size' => self::MAX_SIZE, 'chunk_size' => FileObjects::CHUNK_SIZE,
            'inline_max_size' => min(MAX_FILE_SIZE, 5242880)];
    }

    private function query(string $sql, array $parameters = []): PDOStatement
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($parameters);
        return $query;
    }

    private function active(): array
    {
        $customer = $this->query('SELECT * FROM customers WHERE id=?', [$this->customer])->fetch();
        if (!$customer || (int) $customer['activated'] !== 1) throw new DomainException('Account is not active.', 403);
        return $customer;
    }

    private function authorize(?array $upload = null): void
    {
        $this->active();
        if ($this->agent !== null) {
            $live = agent_for_credential($this->pdo, $this->agent['_credential_hash'] ?? '',
                $this->agent['id'], $this->customer);
            if (!$live || empty($live['can_write'])) throw new DomainException('Upload permission is no longer available.', 403);
            $this->agent = $live;
        }
        if ($upload !== null) {
            if (($upload['agent_id'] ?? null) !== ($this->agent['id'] ?? null)
                || ($upload['credential_hash'] ?? null) !== ($this->agent['_credential_hash'] ?? null)) {
                throw new DomainException('This upload belongs to a different identity.', 403);
            }
            if ($this->agent !== null) {
                $vault = new Vault($this->customer);
                $base = $vault->fmPath($this->agent['folder']);
                if (!$vault->fmInside($upload['folder'], $base)) throw new DomainException('Upload is outside the current folder scope.', 403);
            }
        }
    }

    private function upload(string $id): array
    {
        if (!preg_match('/\Alu_[0-9a-f]{32}\z/D', $id)) throw new DomainException('Upload not found.', 404);
        $upload = $this->query('SELECT * FROM large_uploads WHERE id=? AND customer_id=?', [$id, $this->customer])->fetch();
        if (!$upload) throw new DomainException('Upload not found.', 404);
        $this->authorize($upload);
        if ((int) $upload['expires'] < time()) throw new DomainException('The upload has expired.', 410);
        return $upload;
    }

    private function key(array $upload): string
    {
        return substr($upload['id'], 3);
    }

    private function directory(array $upload): string
    {
        $temporary = FileObjects::directory('large-uploads', $this->customer, $this->key($upload));
        $published = FileObjects::directory('large-objects', $this->customer, $this->key($upload));
        return is_dir($temporary) || !is_dir($published) ? $temporary : $published;
    }

    private function token(array $upload): string
    {
        $data = ['u' => $upload['id'], 'c' => $this->customer, 'a' => $upload['agent_id'],
            'h' => $upload['credential_hash'], 'e' => (int) $upload['expires']];
        $encoded = rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return $encoded . '.' . hash_hmac('sha256', "bubu-large-upload-v1\n" . $encoded, APP_SECRET);
    }

    public static function fromToken(string $token): array
    {
        if (strlen($token) > 4096 || !preg_match('/\A([A-Za-z0-9_-]+)\.([0-9a-f]{64})\z/D', $token, $match)
            || !hash_equals(hash_hmac('sha256', "bubu-large-upload-v1\n" . $match[1], APP_SECRET), $match[2])) {
            throw new DomainException('Invalid upload capability.', 403);
        }
        $decoded = base64_decode(strtr($match[1], '-_', '+/'), true);
        try { $data = json_decode($decoded === false ? '' : $decoded, true, 8, JSON_THROW_ON_ERROR); }
        catch (JsonException $error) { throw new DomainException('Invalid upload capability.', 403); }
        if (!is_array($data) || !is_string($data['u'] ?? null) || !is_string($data['c'] ?? null)
            || !is_int($data['e'] ?? null) || !array_key_exists('a', $data) || !array_key_exists('h', $data)) {
            throw new DomainException('Invalid upload capability.', 403);
        }
        if ($data['e'] < time()) throw new DomainException('The upload has expired.', 410);
        $agent = null;
        if ($data['a'] !== null) {
            if (!is_string($data['a']) || !is_string($data['h'])) throw new DomainException('Invalid upload identity.', 403);
            $agent = agent_for_credential(db(), $data['h'], $data['a'], $data['c']);
            if (!$agent) throw new DomainException('Upload credential is no longer valid.', 403);
        } elseif ($data['h'] !== null) {
            throw new DomainException('Invalid upload identity.', 403);
        }
        $service = new self($data['c'], $agent);
        $upload = $service->upload($data['u']);
        if ((int) $upload['expires'] !== $data['e']) throw new DomainException('Invalid upload expiry.', 403);
        return [$service, $data['u']];
    }

    public function cleanup(): void
    {
        $this->authorize();
        self::cleanupExpired($this->pdo, 32, $this->customer);
    }

    /** Trusted maintenance also covers inactive accounts without client activity. */
    public static function cleanupExpired(PDO $pdo, int $limit = 32, ?string $customer = null): int
    {
        if ($limit < 1 || $limit > 1000) throw new InvalidArgumentException('Invalid cleanup batch size.');
        FileObjects::collectExpiredLeases($pdo);
        $query = $pdo->prepare('SELECT * FROM large_uploads WHERE expires<?' . ($customer === null ? '' : ' AND customer_id=?') . ' ORDER BY expires,id LIMIT ' . $limit);
        $query->execute($customer === null ? [time()] : [time(), $customer]);
        $removed = 0;
        foreach ($query->fetchAll() as $upload) {
            $key = substr($upload['id'], 3);
            try { $lock = FileObjects::lock($upload['customer_id'], $key, LOCK_EX | LOCK_NB); }
            catch (DomainException $busy) { continue; }
            try {
                FileObjects::removeDirectory(FileObjects::directory('large-uploads', $upload['customer_id'], $key));
                $delete = $pdo->prepare('DELETE FROM large_uploads WHERE id=? AND expires<?');
                $delete->execute([$upload['id'], time()]);
                $removed += $delete->rowCount();
            } finally { FileObjects::unlock($lock); }
            FileObjects::collect($pdo, $upload['customer_id'], $key);
        }
        return $removed;
    }

    public static function maintain(PDO $pdo, int $limit = 100): array
    {
        $expired = self::cleanupExpired($pdo, $limit);
        $query = $pdo->query('SELECT customer_id FROM file_cleanup_queue ORDER BY created,customer_id LIMIT ' . $limit);
        $cleaned = 0;
        foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $customer) {
            if (FileObjects::collectCustomer($pdo, $customer)) {
                $pdo->prepare('DELETE FROM file_cleanup_queue WHERE customer_id=?')->execute([$customer]);
                $cleaned++;
            }
        }
        return ['expired_uploads_removed' => $expired, 'accounts_cleaned' => $cleaned,
            'accounts_pending' => (int) $pdo->query('SELECT COUNT(*) FROM file_cleanup_queue')->fetchColumn(),
            'expired_uploads_pending' => (int) $pdo->query('SELECT COUNT(*) FROM large_uploads WHERE expires<' . time())->fetchColumn()];
    }

    private function budget(string $operation, int $maximum): void
    {
        if (!Security::mcp_rate_limit('large-upload:' . $this->customer . ':' . $operation, $maximum, 60)) {
            throw new DomainException('Upload request limit reached. Retry after 60 seconds.', 429);
        }
    }

    private function destination(array $upload, Vault $vault): void
    {
        if (!$vault->fmFolderExists($upload['folder']) || $vault->fmFind($upload['folder'], $upload['name'])
            || $vault->fmFolderExists(($upload['folder'] === '/' ? '' : $upload['folder']) . '/' . $upload['name'])) {
            throw new DomainException('Destination changed or already exists.', 409);
        }
    }

    public function start(string $folder, string $name, int $size, string $mime, ?string $relativePath = null): array
    {
        $this->authorize();
        if ($size < 1 || $size > self::MAX_SIZE) throw new DomainException('Files must be between 1 byte and 5 GiB.', 413);
        if (strlen($mime) > 255 || preg_match('/[\x00-\x1f\x7f]/', $mime)) throw new DomainException('Invalid media type.', 400);
        $vault = new Vault($this->customer);
        $folder = $vault->fmPath($folder);
        if (!$vault->fmNameValid($name) || !$vault->fmFolderExists($folder)) throw new DomainException('Invalid filename or destination folder.', 400);
        if ($this->agent !== null && !$vault->fmInside($folder, $vault->fmPath($this->agent['folder']))) throw new DomainException('Upload is outside the assigned folder.', 403);
        $subfolders = [];
        if ($relativePath !== null) {
            if (str_starts_with($relativePath, '/') || str_contains($relativePath, '\\')) throw new DomainException('Invalid relative upload path.', 400);
            $subfolders = explode('/', $relativePath);
            foreach ($subfolders as $part) if (!$vault->fmNameValid($part)) throw new DomainException('Invalid relative upload path.', 400);
            if (array_pop($subfolders) !== $name) throw new DomainException('The filename does not match the upload path.', 400);
        }
        $this->cleanup();
        $id = 'lu_' . bin2hex(random_bytes(16));
        $this->pdo->beginTransaction();
        try {
            db_lock_quota($this->pdo, $this->customer);
            $this->authorize();
            if (!$vault->fmFolderExists($folder)) throw new DomainException('Destination folder is missing.', 409);
            foreach ($subfolders as $part) {
                $next = ($folder === '/' ? '' : $folder) . '/' . $part;
                if (!$vault->fmFolderExists($next)) $vault->createFolder($folder, $part);
                $folder = $next;
            }
            if ($vault->fmFind($folder, $name) || $vault->fmFolderExists(($folder === '/' ? '' : $folder) . '/' . $name)) {
                throw new DomainException('The destination already exists.', 409);
            }
            $pending = $this->query("SELECT * FROM large_uploads WHERE customer_id=? AND folder=? AND name=? AND status='open' AND expires>=?", [$this->customer, $folder, $name, time()])->fetch();
            if ($pending) {
                // Recover a lost start acknowledgement without another reservation
                // or disclosure of another actor's capability.
                if (($pending['agent_id'] ?? null) !== ($this->agent['id'] ?? null)
                    || ($pending['credential_hash'] ?? null) !== ($this->agent['_credential_hash'] ?? null)
                    || (int) $pending['expected_size'] !== $size
                    || $pending['mime'] !== ($mime ?: 'application/octet-stream')) {
                    throw new DomainException('The destination is reserved by a different upload.', 409);
                }
                $id = $pending['id'];
            } else {
                if ((int) $this->query("SELECT COUNT(*) FROM large_uploads WHERE customer_id=? AND status='open' AND expires>=?", [$this->customer, time()])->fetchColumn() >= 8) {
                    throw new DomainException('Finish or cancel an existing upload first.', 409);
                }
                if ($vault->getStorageUsed() + $size > (int) $this->active()['storage_limit']) throw new DomainException('Storage quota exceeded.', 507);
                $this->query('INSERT INTO large_uploads(id,customer_id,agent_id,credential_hash,folder,name,mime,expected_size,chunk_size,status,created,expires) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$id, $this->customer, $this->agent['id'] ?? null, $this->agent['_credential_hash'] ?? null, $folder, $name, $mime ?: 'application/octet-stream', $size, FileObjects::CHUNK_SIZE, 'open', time(), time()+86400]);
            }
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
        return $this->status($id);
    }

    private function receipt(array $upload): ?array
    {
        if ($upload['status'] !== 'complete') return null;
        $file = (new Vault($this->customer))->getFile($upload['file_id']);
        if (!$file || ($this->agent !== null && !(new Vault($this->customer))->fmInside($file['path'], $this->agent['folder']))) {
            throw new DomainException('The completed file is no longer available in this scope.', 404);
        }
        return ['id' => $file['id'], 'name' => $file['name'], 'path' => $file['path'], 'size' => (int) $file['size'], 'hash' => $file['blob_hash'], 'mime' => $file['mime']];
    }

    public function status(string $id): array
    {
        $upload = $this->upload($id);
        $this->budget('status', 240);
        $parts = $this->query('SELECT part,size,sha256 FROM large_upload_parts WHERE upload_id=? ORDER BY part', [$id])->fetchAll();
        if ($upload['status'] === 'open') {
            $directory = $this->directory($upload);
            $parts = array_values(array_filter($parts, static function ($part) use ($directory) {
                $path = FileObjects::part($directory, (int) $part['part']);
                clearstatcache(true, $path);
                return is_file($path) && filesize($path) === (int) $part['size'];
            }));
        }
        foreach ($parts as &$part) { $part['part'] = (int) $part['part']; $part['size'] = (int) $part['size']; }
        unset($part);
        return ['ok' => true, 'protocol' => 'chunks-v1', 'artifact_id' => $id,
            'upload_url' => BubuApplication::url() . '/large-upload.php?t=' . rawurlencode($this->token($upload)),
            'size' => (int) $upload['expected_size'], 'chunk_size' => FileObjects::CHUNK_SIZE,
            'max_size' => self::MAX_SIZE, 'expires' => (int) $upload['expires'], 'status' => $upload['status'],
            'parts' => $parts, 'file' => $this->receipt($upload)];
    }

    public function put(string $id, int $part, int $length, string $digest, $input): void
    {
        $upload = $this->upload($id);
        $this->budget('put', 512);
        $key = $this->key($upload);
        $lock = FileObjects::lock($this->customer, $key, LOCK_SH);
        $partLock = null;
        $temporary = null;
        $body = null;
        try {
            $upload = $this->upload($id);
            if ($upload['status'] !== 'open') throw new DomainException('The upload is already complete.', 409);
            $count = (int) ceil((int) $upload['expected_size'] / FileObjects::CHUNK_SIZE);
            if ($part < 0 || $part >= $count) throw new DomainException('Invalid chunk index.', 400);
            $expected = min(FileObjects::CHUNK_SIZE, (int) $upload['expected_size'] - $part * FileObjects::CHUNK_SIZE);
            if ($length !== $expected) throw new DomainException('Chunk length does not match the session.', 413);
            if (!preg_match('/\A[0-9a-f]{64}\z/D', $digest)) throw new DomainException('A chunk SHA-256 is required.', 400);
            // At most one bounded 4 MiB chunk is buffered; rejected bytes never reach private object storage.
            $body = fopen('php://temp/maxmemory:' . (FileObjects::CHUNK_SIZE + 1), 'w+b');
            if (!$body) throw new RuntimeException('Chunk buffer unavailable.');
            $hash = hash_init('sha256');
            $bytes = 0;
            while (!feof($input)) {
                $buffer = fread($input, min(262144, $expected + 1 - $bytes));
                if ($buffer === false) throw new DomainException('Chunk transfer interrupted.', 400);
                if ($buffer === '') break;
                $bytes += strlen($buffer);
                if ($bytes > $expected) throw new DomainException('Chunk body is too large.', 413);
                hash_update($hash, $buffer);
                if (fwrite($body, $buffer) !== strlen($buffer)) throw new RuntimeException('Chunk buffer failed.');
            }
            if ($bytes !== $expected) throw new DomainException('Chunk transfer interrupted.', 400);
            $actual = hash_final($hash);
            if (!hash_equals($digest, $actual)) throw new DomainException('Chunk checksum does not match.', 409);
            $directory = $this->directory($upload);
            FileObjects::makeDirectory($directory);
            $lockPath = $directory . '/' . $part . '.lock';
            if (is_link($lockPath)) throw new RuntimeException('Invalid chunk lock.');
            $partLock = fopen($lockPath, 'c+b');
            if (!$partLock || !flock($partLock, LOCK_EX)) throw new DomainException('Chunk is busy.', 409);
            chmod($lockPath, 0600);
            foreach (glob($directory . '/tmp-' . $part . '-*') ?: [] as $abandoned) {
                if (is_link($abandoned) || !is_file($abandoned)) throw new RuntimeException('Invalid abandoned chunk.');
                if (!unlink($abandoned)) throw new RuntimeException('Abandoned chunk cleanup failed.');
            }
            $temporary = $directory . '/tmp-' . $part . '-' . bin2hex(random_bytes(12));
            $output = fopen($temporary, 'xb');
            if (!$output) throw new RuntimeException('Private chunk storage unavailable.');
            chmod($temporary, 0600);
            try {
                rewind($body);
                if (stream_copy_to_stream($body, $output) !== $bytes || !fflush($output)) throw new RuntimeException('Chunk storage failed.');
                if (function_exists('fsync') && !fsync($output)) throw new RuntimeException('Chunk synchronization failed.');
            } finally { fclose($output); }
            $this->pdo->beginTransaction();
            try {
                $this->query('UPDATE large_uploads SET status=status WHERE id=?', [$id]);
                $upload = $this->upload($id);
                if ($upload['status'] !== 'open') throw new DomainException('Upload is already complete.', 409);
                $previous = $this->query('SELECT * FROM large_upload_parts WHERE upload_id=? AND part=?', [$id, $part])->fetch();
                if ($previous && (!hash_equals($previous['sha256'], $actual) || (int) $previous['size'] !== $bytes)) {
                    throw new DomainException('A different chunk already occupies this index.', 409);
                }
                // Identical retries repair interrupted filesystem publication as well as acknowledging bytes.
                $destination = FileObjects::part($directory, $part);
                if (file_exists($destination) && !unlink($destination)) throw new RuntimeException('Incomplete chunk cleanup failed.');
                if (!rename($temporary, $destination)) throw new RuntimeException('Chunk publication failed.');
                $temporary = null;
                if (!$previous) $this->query('INSERT INTO large_upload_parts(upload_id,part,size,sha256) VALUES(?,?,?,?)', [$id, $part, $bytes, $actual]);
                $this->pdo->commit();
            } catch (Throwable $error) {
                $this->pdo->rollBack();
                throw $error;
            }
        } finally {
            if (is_resource($body)) fclose($body);
            if ($temporary !== null && is_file($temporary)) unlink($temporary);
            FileObjects::unlock($partLock);
            FileObjects::unlock($lock);
        }
    }

    public function complete(string $id, ?string $expectedHash = null): array
    {
        if ($expectedHash !== null && !preg_match('/\A[0-9a-f]{64}\z/D', $expectedHash)) throw new DomainException('Invalid whole-file SHA-256.', 400);
        $upload = $this->upload($id);
        $key = $this->key($upload);
        $lock = FileObjects::lock($this->customer, $key, LOCK_EX);
        try {
            $upload = $this->upload($id);
            if ($upload['status'] === 'complete') {
                if ($expectedHash !== null && !hash_equals($upload['sha256'], $expectedHash)) throw new DomainException('Completed file checksum differs.', 409);
                return ['ok' => true, 'file' => $this->receipt($upload), 'sha256' => $upload['sha256']];
            }
            $parts = $this->query('SELECT * FROM large_upload_parts WHERE upload_id=? ORDER BY part', [$id])->fetchAll();
            $size = (int) $upload['expected_size'];
            $count = (int) ceil($size / FileObjects::CHUNK_SIZE);
            if (count($parts) !== $count) throw new DomainException('The upload is incomplete.', 409);
            $vault = new Vault($this->customer);
            $this->destination($upload, $vault);
            $this->budget('complete', 12);
            $this->budget('complete:' . $id, 3);
            set_time_limit(300);
            $directory = $this->directory($upload);
            $fullHash = hash_init('sha256');
            $small = $size <= min(MAX_FILE_SIZE, 5242880);
            $smallBytes = '';
            foreach ($parts as $index => $part) {
                $path = FileObjects::part($directory, $index);
                $expected = min(FileObjects::CHUNK_SIZE, $size - $index * FileObjects::CHUNK_SIZE);
                if ((int) $part['part'] !== $index || (int) $part['size'] !== $expected || !is_file($path) || filesize($path) !== $expected) {
                    throw new DomainException('A stored upload chunk is incomplete.', 409);
                }
                $handle = fopen($path, 'rb');
                if (!$handle) throw new RuntimeException('Chunk could not be read.');
                $partHash = hash_init('sha256');
                try {
                    while (!feof($handle)) {
                        $buffer = fread($handle, 262144);
                        if ($buffer === false) throw new RuntimeException('Chunk could not be read.');
                        hash_update($fullHash, $buffer);
                        hash_update($partHash, $buffer);
                        if ($small) $smallBytes .= $buffer;
                    }
                } finally { fclose($handle); }
                if (!hash_equals($part['sha256'], hash_final($partHash))) throw new DomainException('Stored chunk checksum differs.', 409);
            }
            $digest = hash_final($fullHash);
            if ($expectedHash !== null && !hash_equals($expectedHash, $digest)) throw new DomainException('Whole-file checksum differs.', 409);
            $vault = new Vault($this->customer);
            $this->pdo->beginTransaction();
            try {
                db_lock_quota($this->pdo, $this->customer);
                $upload = $this->upload($id);
                $this->destination($upload, $vault);
                // Exclude only this reservation; all other writes/reservations still count.
                $this->query("UPDATE large_uploads SET status='publishing' WHERE id=?", [$id]);
                if ($vault->getStorageUsed() + $size > (int) $this->active()['storage_limit']) throw new DomainException('Storage quota exceeded.', 507);
                if (!$small) {
                    $target = FileObjects::directory('large-objects', $this->customer, $key);
                    FileObjects::makeDirectory(dirname($target));
                    if ($directory !== $target && !rename($directory, $target)) throw new RuntimeException('Object publication failed.');
                }
                $fileId = db_generate_id();
                $this->query("INSERT INTO files(id,customer_id,path,name,mime,size,blob_hash,bytes,uploaded_by,created,object_key) VALUES(?,?,?,?,?,?,?,?,?,?,?)",
                    [$fileId, $this->customer, $upload['folder'], $upload['name'], $upload['mime'], $size, $digest,
                        $small ? $smallBytes : '', $this->agent === null ? 'customer' : 'agent:' . $this->agent['name'], time(), $small ? null : $key]);
                $this->query("UPDATE large_uploads SET status='complete',file_id=?,sha256=? WHERE id=?", [$fileId, $digest, $id]);
                Audit::log($this->customer, $this->agent['id'] ?? null, 'large_upload_complete', $upload['name']);
                $this->pdo->commit();
            } catch (Throwable $error) {
                $this->pdo->rollBack();
                throw $error;
            }
            if ($small) {
                try { FileObjects::removeDirectory($directory); }
                catch (RuntimeException $cleanupError) { error_log('BUBU completed upload awaits temporary chunk cleanup.'); }
            }
            $upload = $this->upload($id);
            return ['ok' => true, 'file' => $this->receipt($upload), 'sha256' => $digest];
        } finally { FileObjects::unlock($lock); }
    }

    public function cancel(string $id): void
    {
        $upload = $this->upload($id);
        $this->budget('cancel', 60);
        $lock = FileObjects::lock($this->customer, $this->key($upload), LOCK_EX);
        try {
            $upload = $this->upload($id);
            if ($upload['status'] === 'complete') throw new DomainException('A published file cannot be cancelled.', 409);
            FileObjects::removeDirectory(FileObjects::directory('large-uploads', $this->customer, $this->key($upload)));
            FileObjects::removeDirectory(FileObjects::directory('large-objects', $this->customer, $this->key($upload)));
            $this->query('DELETE FROM large_uploads WHERE id=? AND customer_id=?', [$id, $this->customer]);
        } finally { FileObjects::unlock($lock); }
    }
}
