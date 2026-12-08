<?php
require_once __DIR__ . '/db.php';
/** Immutable, private chunk objects. Names never come from uploaded filenames. */
class FileObjects
{
    public const CHUNK_SIZE = 4194304;

    public static function customerKey(string $customer): string
    {
        return hash('sha256', $customer);
    }

    public static function directory(string $kind, string $customer, string $key): string
    {
        return self::directoryKey($kind, self::customerKey($customer), $key);
    }

    public static function directoryKey(string $kind, string $customerKey, string $key): string
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/D', $customerKey)) throw new LogicException('Invalid private customer key.');
        if (!in_array($kind, ['large-uploads', 'large-objects'], true) || !preg_match('/\A[0-9a-f]{32}\z/D', $key)) {
            throw new LogicException('Invalid private object identifier.');
        }
        $base = DATA_DIR . '/' . $kind;
        $path = $base . '/' . $customerKey . '/' . $key;
        foreach ([$base, dirname($path), $path] as $at) {
            if (is_link($at)) {
                throw new RuntimeException('Private object directories cannot be symbolic links.');
            }
        }
        return $path;
    }

    public static function makeDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException('Private storage is unavailable.');
        }
        chmod($path, 0700);
    }

    public static function lock(string $customer, string $key, int $mode = LOCK_EX)
    {
        return self::lockKey(self::customerKey($customer), $key, $mode);
    }

    public static function lockKey(string $customerKey, string $key, int $mode = LOCK_EX)
    {
        self::directoryKey('large-objects', $customerKey, $key);
        $directory = DATA_DIR . '/large-locks';
        if (is_link($directory)) {
            throw new RuntimeException('Private lock directory cannot be a symbolic link.');
        }
        self::makeDirectory($directory);
        $path = $directory . '/' . $customerKey . '-' . $key . '.lock';
        if (is_link($path)) {
            throw new RuntimeException('Invalid private lock.');
        }
        $handle = fopen($path, 'c+b');
        if (!$handle || !flock($handle, $mode)) {
            if ($handle) fclose($handle);
            throw new DomainException('The file is busy. Retry this operation.', 409);
        }
        chmod($path, 0600);
        return $handle;
    }

    public static function unlock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function part(string $directory, int $part): string
    {
        if ($part < 0 || $part >= 1280) throw new LogicException('Invalid object part.');
        $path = $directory . '/' . $part . '.part';
        if (is_link($path)) throw new RuntimeException('Invalid private object part.');
        return $path;
    }

    /** Caller holds the object lock while consuming these bounded pieces. */
    public static function pieces(array $file, int $offset, int $length): Generator
    {
        $directory = self::directory('large-objects', $file['customer_id'], $file['object_key']);
        while ($length > 0) {
            $part = intdiv($offset, self::CHUNK_SIZE);
            $within = $offset % self::CHUNK_SIZE;
            $handle = fopen(self::part($directory, $part), 'rb');
            if (!$handle || fseek($handle, $within) !== 0) {
                if ($handle) fclose($handle);
                throw new RuntimeException('The stored file could not be read.');
            }
            try {
                $remaining = min($length, self::CHUNK_SIZE - $within);
                while ($remaining > 0) {
                    $bytes = fread($handle, min(262144, $remaining));
                    if ($bytes === false || $bytes === '') throw new RuntimeException('Stored file ended unexpectedly.');
                    $count = strlen($bytes);
                    $remaining -= $count;
                    $length -= $count;
                    $offset += $count;
                    yield $bytes;
                }
            } finally {
                fclose($handle);
            }
        }
    }

    public static function bytes(array $file, int $limit): string
    {
        if ((int) $file['size'] > $limit) throw new DomainException('This operation exceeds its inline file limit. Download the file instead.', 413);
        if (empty($file['object_key'])) return $file['bytes'];
        $lock = self::lock($file['customer_id'], $file['object_key'], LOCK_SH);
        try {
            $bytes = '';
            foreach (self::pieces($file, 0, (int) $file['size']) as $piece) $bytes .= $piece;
            return $bytes;
        } finally {
            self::unlock($lock);
        }
    }

    /** Delete only generated direct children of an explicitly validated object directory. */
    public static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) return;
        if (is_link($directory)) throw new RuntimeException('Invalid private object directory.');
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) continue;
            if ($entry->isLink() || !$entry->isFile() || !preg_match('/\A(?:[0-9]+\.(?:part|lock)|tmp-(?:[0-9]+-)?[0-9a-f]+)\z/D', $entry->getFilename())) {
                throw new RuntimeException('Unexpected file in private object storage.');
            }
            if (!unlink($entry->getPathname())) throw new RuntimeException('Private object cleanup failed.');
        }
        if (!rmdir($directory)) throw new RuntimeException('Private object cleanup failed.');
    }

    public static function collect(PDO $pdo, string $customer, string $key): void
    {
        self::collectKey($pdo, self::customerKey($customer), $key);
    }

    public static function lease(array $file): string
    {
        $id = bin2hex(random_bytes(16));
        $directory = DATA_DIR . '/large-leases';
        if (is_link($directory)) throw new RuntimeException('Invalid stream lease directory.');
        self::makeDirectory($directory);
        $path = $directory . '/' . self::customerKey($file['customer_id']) . '-' . $file['object_key'] . '-' . $id . '.lease';
        $handle = fopen($path, 'xb');
        if (!$handle) throw new RuntimeException('Stream lease unavailable.');
        fclose($handle);
        chmod($path, 0600);
        return $id;
    }

    public static function collectKey(PDO $pdo, string $customerKey, string $key): void
    {
        // Never remove storage before an enclosing transaction can still roll back.
        if ($pdo->inTransaction()) return;
        $lock = self::lockKey($customerKey, $key, LOCK_EX);
        try {
            // Object identifiers are random; a reference in any account conservatively
            // retains an object even in the event of an identifier collision.
            $query = $pdo->prepare('SELECT COUNT(*) FROM files WHERE object_key=?');
            $query->execute([$key]);
            if ((int) $query->fetchColumn()) return;
            $query = $pdo->prepare("SELECT COUNT(*) FROM large_uploads WHERE id=? AND status IN ('open','publishing') AND expires>=?");
            $query->execute(['lu_' . $key, time()]);
            if ((int) $query->fetchColumn()) return;
            foreach (glob(DATA_DIR . '/large-leases/' . $customerKey . '-' . $key . '-*.lease') ?: [] as $lease) {
                if (is_link($lease) || !is_file($lease)) throw new RuntimeException('Invalid stream lease.');
                if (filemtime($lease) >= time() - 120) return;
                unlink($lease);
            }
            self::removeDirectory(self::directoryKey('large-objects', $customerKey, $key));
        } finally {
            self::unlock($lock);
        }
    }

    public static function collectCustomer(PDO $pdo, string $customer): bool
    {
        $clean = true;
        foreach (['large-uploads','large-objects'] as $kind) {
            $base = DATA_DIR . '/' . $kind . '/' . self::customerKey($customer);
            if (is_link($base)) { $clean = false; continue; }
            if (!is_dir($base)) continue;
            try {
                foreach (new DirectoryIterator($base) as $entry) {
                    if ($entry->isDot()) continue;
                    $key = $entry->getFilename();
                    if (!preg_match('/\A[0-9a-f]{32}\z/D', $key) || $entry->isLink() || !$entry->isDir()) {
                        $clean = false;
                        continue;
                    }
                    try {
                        $lock = self::lock($customer, $key, LOCK_EX | LOCK_NB);
                        try {
                            if ($kind === 'large-uploads') self::removeDirectory(self::directory($kind, $customer, $key));
                        } finally { self::unlock($lock); }
                        if ($kind === 'large-objects') self::collect($pdo, $customer, $key);
                        if (is_dir(self::directory($kind, $customer, $key))) $clean = false;
                    } catch (Throwable $error) { $clean = false; }
                }
            } catch (Throwable $error) { $clean = false; }
        }
        if (!$clean) error_log('BUBU account storage cleanup is pending; inspect private storage and rerun maintenance.');
        return $clean;
    }

    public static function collectExpiredLeases(PDO $pdo): void
    {
        $checked = 0;
        foreach (glob(DATA_DIR . '/large-leases/*.lease') ?: [] as $path) {
            if ($checked++ >= 32) break;
            if (is_link($path) || !is_file($path)
                || !preg_match('/\A([0-9a-f]{64})-([0-9a-f]{32})-[0-9a-f]{32}\.lease\z/D', basename($path), $match)) continue;
            if (filemtime($path) >= time() - 120) continue;
            unlink($path);
            self::collectKey($pdo, $match[1], $match[2]);
        }
    }
}
