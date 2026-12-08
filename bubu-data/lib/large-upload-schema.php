<?php
/** Metadata only: file bodies remain outside SQLite and the web document root. */
function db_migrate_v8(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        $columns = $pdo->query('PRAGMA table_info(files)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('object_key', $columns, true)) {
            $pdo->exec('ALTER TABLE files ADD COLUMN object_key TEXT');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_files_object ON files(customer_id,object_key)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS large_uploads (
            id TEXT PRIMARY KEY, customer_id TEXT NOT NULL REFERENCES customers(id) ON DELETE CASCADE,
            agent_id TEXT, credential_hash TEXT, folder TEXT NOT NULL, name TEXT NOT NULL,
            mime TEXT NOT NULL, expected_size INTEGER NOT NULL, chunk_size INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'open', created INTEGER NOT NULL, expires INTEGER NOT NULL,
            file_id TEXT, sha256 TEXT
        )");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_large_upload_customer ON large_uploads(customer_id,status,expires)');
        $pdo->exec("CREATE TABLE IF NOT EXISTS large_upload_parts (
            upload_id TEXT NOT NULL REFERENCES large_uploads(id) ON DELETE CASCADE,
            part INTEGER NOT NULL, size INTEGER NOT NULL, sha256 TEXT NOT NULL,
            PRIMARY KEY(upload_id,part)
        )");
        $pdo->exec("INSERT OR IGNORE INTO schema_version(version,applied) VALUES(8,strftime('%s','now'))");
        $pdo->commit();
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}

function large_upload_reserved(PDO $pdo, string $customer, ?string $except = null): int
{
    $query = $pdo->prepare("SELECT COALESCE(SUM(expected_size),0) FROM large_uploads
        WHERE customer_id=? AND status='open' AND expires>=? AND id!=?");
    $query->execute([$customer, time(), $except ?? '']);
    return (int) $query->fetchColumn();
}
