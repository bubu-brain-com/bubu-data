<?php
/** Migration v7: upload_artifacts table for side-channel file uploads. */
function db_migrate_v7(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS upload_artifacts (
            id TEXT PRIMARY KEY,
            customer_id TEXT NOT NULL,
            agent_id TEXT NOT NULL,
            name TEXT NOT NULL,
            mime TEXT NOT NULL DEFAULT 'application/octet-stream',
            size INTEGER NOT NULL,
            bytes BLOB NOT NULL,
            created INTEGER NOT NULL,
            expires INTEGER NOT NULL
        )");
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_upload_artifacts_agent ON upload_artifacts(agent_id)',
        );
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_upload_artifacts_expires ON upload_artifacts(expires)',
        );
        $pdo->exec(
            "INSERT OR IGNORE INTO schema_version(version,applied) VALUES(7,strftime('%s','now'))",
        );
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
function cleanup_upload_artifacts(PDO $pdo): void
{
    $stmt = $pdo->prepare('DELETE FROM upload_artifacts WHERE expires < ?');
    $stmt->execute([time()]);
}

/** Count accepted, unexpired bodies until publication consumes their receipt. */
function upload_artifact_storage_used(PDO $pdo, string $customer): int
{
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(size),0) FROM upload_artifacts WHERE customer_id=? AND expires>=? AND size>0');
    $stmt->execute([$customer, time()]);
    return (int) $stmt->fetchColumn();
}
