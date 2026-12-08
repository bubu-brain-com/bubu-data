<?php
/** Logical bytes charged to the same customer quota as the Vault. */
function repository_storage_used(PDO $db, string $customer): int
{
    $total = 0;
    foreach (
        [
            'SELECT COALESCE(SUM(o.size),0) FROM repo_objects o JOIN repositories r ON r.id=o.repo_id WHERE r.customer_id=?',
            'SELECT COALESCE(SUM(LENGTH(CAST(c.manifest AS BLOB))+LENGTH(CAST(c.message AS BLOB))),0) FROM repo_commits c JOIN repositories r ON r.id=c.repo_id WHERE r.customer_id=?',
            'SELECT COALESCE(SUM(LENGTH(CAST(w.manifest AS BLOB))),0) FROM repo_workspaces w JOIN repositories r ON r.id=w.repo_id WHERE r.customer_id=?',
            'SELECT COALESCE(SUM(LENGTH(CAST(q.body AS BLOB))+LENGTH(CAST(q.title AS BLOB))),0) FROM repo_requests q JOIN repositories r ON r.id=q.repo_id WHERE r.customer_id=?',
            'SELECT COALESCE(SUM(LENGTH(CAST(v.body AS BLOB))),0) FROM repo_reviews v JOIN repositories r ON r.id=v.repo_id WHERE r.customer_id=?',
        ]
        as $sql
    ) {
        $stmt = $db->prepare($sql);
        $stmt->execute([$customer]);
        $total += (int) $stmt->fetchColumn();
    }
    return $total;
}
