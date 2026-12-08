<?php
/** Additive, idempotent schema. OAuth remains migration 4; files capability is 5. */
function db_migrate_v6(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        $columns = $pdo->query('PRAGMA table_info(agent_tokens)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('can_repo_create', $columns, true)) {
            $pdo->exec(
                'ALTER TABLE agent_tokens ADD COLUMN can_repo_create INTEGER NOT NULL DEFAULT 0',
            );
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS repositories (
            id TEXT PRIMARY KEY, customer_id TEXT NOT NULL, name TEXT NOT NULL,
            scope_path TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
            required_approvals INTEGER NOT NULL DEFAULT 0, archived INTEGER NOT NULL DEFAULT 0,
            created INTEGER NOT NULL, UNIQUE(customer_id,name),
            FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_objects (
            repo_id TEXT NOT NULL, hash TEXT NOT NULL, size INTEGER NOT NULL, bytes BLOB NOT NULL, refs INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY(repo_id,hash), FOREIGN KEY(repo_id) REFERENCES repositories(id) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_commits (
            repo_id TEXT NOT NULL,id TEXT NOT NULL,parents TEXT NOT NULL,manifest TEXT NOT NULL,
            author_name TEXT NOT NULL,author_email TEXT NOT NULL,actor TEXT NOT NULL,
            message TEXT NOT NULL,created INTEGER NOT NULL,PRIMARY KEY(repo_id,id),
            FOREIGN KEY(repo_id) REFERENCES repositories(id) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_branches (
            repo_id TEXT NOT NULL,name TEXT NOT NULL,head TEXT NOT NULL,protected INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY(repo_id,name),FOREIGN KEY(repo_id,head) REFERENCES repo_commits(repo_id,id) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_tags (
            repo_id TEXT NOT NULL,name TEXT NOT NULL,commit_id TEXT NOT NULL,created INTEGER NOT NULL,
            PRIMARY KEY(repo_id,name),FOREIGN KEY(repo_id,commit_id) REFERENCES repo_commits(repo_id,id) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_grants (
            repo_id TEXT NOT NULL,agent_id TEXT NOT NULL,can_read INTEGER NOT NULL DEFAULT 1,
            can_write INTEGER NOT NULL DEFAULT 0,can_commit INTEGER NOT NULL DEFAULT 0,
            can_branch INTEGER NOT NULL DEFAULT 0,can_merge INTEGER NOT NULL DEFAULT 0,can_manage INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY(repo_id,agent_id),FOREIGN KEY(repo_id) REFERENCES repositories(id) ON DELETE CASCADE,
            FOREIGN KEY(agent_id) REFERENCES agent_tokens(id) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_workspaces (
            id TEXT PRIMARY KEY,repo_id TEXT NOT NULL,actor TEXT NOT NULL,branch TEXT NOT NULL,
            base_head TEXT NOT NULL,manifest TEXT NOT NULL,version INTEGER NOT NULL DEFAULT 1,
            created INTEGER NOT NULL,updated INTEGER NOT NULL,
            FOREIGN KEY(repo_id,branch) REFERENCES repo_branches(repo_id,name) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_requests (
            id TEXT PRIMARY KEY,repo_id TEXT NOT NULL,source TEXT NOT NULL,target TEXT NOT NULL,
            source_head TEXT NOT NULL,target_head TEXT NOT NULL,title TEXT NOT NULL,body TEXT NOT NULL,
            author TEXT NOT NULL,status TEXT NOT NULL DEFAULT 'open',merge_commit TEXT,created INTEGER NOT NULL,
            FOREIGN KEY(repo_id,source) REFERENCES repo_branches(repo_id,name) ON DELETE CASCADE,
            FOREIGN KEY(repo_id,target) REFERENCES repo_branches(repo_id,name) ON DELETE CASCADE)");
        $pdo->exec("CREATE TABLE IF NOT EXISTS repo_reviews (
            id INTEGER PRIMARY KEY AUTOINCREMENT,repo_id TEXT NOT NULL,request_id TEXT NOT NULL,
            actor TEXT NOT NULL,vote TEXT NOT NULL,body TEXT NOT NULL,source_head TEXT NOT NULL,target_head TEXT NOT NULL,created INTEGER NOT NULL,
            FOREIGN KEY(request_id) REFERENCES repo_requests(id) ON DELETE CASCADE)");
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_repo_objects_refs ON repo_objects(repo_id,refs)',
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_repo_customers ON repositories(customer_id)');
        $pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_repo_ws_actor ON repo_workspaces(repo_id,actor)',
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_repo_requests ON repo_requests(repo_id,status)');
        $pdo->exec(
            "INSERT OR IGNORE INTO schema_version(version,applied) VALUES(6,strftime('%s','now'))",
        );
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}
