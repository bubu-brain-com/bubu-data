<?php
/**
 * lib/db.php — SQLite connection and schema migration.
 * Create a PDO connection to the SQLite database.
 * Initialize the schema on the first call.
 */

// Resolve the private configuration once, through the common bootstrap.
require_once __DIR__ . '/../bootstrap.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    // Use DATA_DIR when defined by bootstrap.php.
    // Otherwise use DB_PATH from the private configuration.
    if (defined('DATA_DIR') && is_dir(DATA_DIR)) {
        $dbPath = DATA_DIR . '/vault.db';
    } else {
        $dbPath = DB_PATH;
    }
    $dbDir = dirname($dbPath);

    // Ensure the directory exists.
    if (!is_dir($dbDir)) {
        @mkdir($dbDir, 0755, true);
    }

    // Open the database connection.
    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        die(
            'Database connection failed: ' . (DEBUG ? $e->getMessage() : 'Check the database path.')
        );
    }

    // Configure SQLite.
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    // Run schema migrations.
    db_migrate($pdo);
    $pdo->exec('CREATE TABLE IF NOT EXISTS file_cleanup_queue (customer_id TEXT PRIMARY KEY, created INTEGER NOT NULL)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_files_scope ON files(customer_id,path)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_agents_scope ON agent_tokens(customer_id,folder)');

    return $pdo;
}

function db_migrate(PDO $pdo): void
{
    // Create the version table if it does not exist.
    $pdo->exec("CREATE TABLE IF NOT EXISTS schema_version (
        version INTEGER PRIMARY KEY,
        applied INTEGER
    )");

    $version = 0;
    try {
        $stmt = $pdo->query('SELECT MAX(version) as v FROM schema_version');
        $row = $stmt->fetch();
        $version = (int) ($row['v'] ?? 0);
    } catch (PDOException $e) {
        $version = 0;
    }

    $pdo->exec('CREATE TABLE IF NOT EXISTS operator_audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        customer_id TEXT NOT NULL DEFAULT "",
        action TEXT NOT NULL,
        timestamp INTEGER NOT NULL
    )');
    $pdo->exec(
        'CREATE INDEX IF NOT EXISTS idx_operator_audit_time ON operator_audit_log(timestamp,id)',
    );
    if ($version < 1) {
        db_migrate_v1($pdo);
    }
    if ($version < 2) {
        db_migrate_v2($pdo);
    }
    if ($version < 3) {
        db_migrate_v3($pdo);
    }
    // Internal schema identifiers are not product releases and need not be consecutive.
    if ($version < 5) {
        db_migrate_v5($pdo);
    }
    if ($version < 6) {
        require_once __DIR__ . '/repository-schema.php';
        db_migrate_v6($pdo);
    }
    require_once __DIR__ . '/upload-schema.php';
    if ($version < 7) {
        db_migrate_v7($pdo);
    }
    require_once __DIR__ . '/large-upload-schema.php';
    if ($version < 8) {
        db_migrate_v8($pdo);
    }
}

function db_migrate_v1(PDO $pdo): void
{
    // Schema version 1: create all tables.
    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
        id TEXT PRIMARY KEY,
        email TEXT UNIQUE NOT NULL,
        password_hash TEXT,
        totp_secret TEXT,
        activated INTEGER DEFAULT 0,
        activation_key TEXT,
        storage_limit INTEGER DEFAULT 5368709120,
        plan TEXT DEFAULT 'business',
        created INTEGER
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS agent_tokens (
        id TEXT PRIMARY KEY,
        customer_id TEXT NOT NULL,
        name TEXT NOT NULL,
        token_hash TEXT NOT NULL,
        folder TEXT NOT NULL DEFAULT '/',
        can_read INTEGER DEFAULT 1,
        can_write INTEGER DEFAULT 0,
        can_delete INTEGER DEFAULT 0,
        created INTEGER,
        last_used INTEGER,
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS files (
        id TEXT PRIMARY KEY,
        customer_id TEXT NOT NULL,
        path TEXT NOT NULL,
        name TEXT NOT NULL,
        mime TEXT,
        size INTEGER,
        blob_hash TEXT,
        bytes BLOB,
        uploaded_by TEXT,
        created INTEGER,
        FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        customer_id TEXT,
        agent_id TEXT,
        action TEXT,
        path TEXT,
        timestamp INTEGER
    )");

    // Indexes.
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_files_customer ON files(customer_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_files_path ON files(customer_id, path)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tokens_customer ON agent_tokens(customer_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tokens_hash ON agent_tokens(token_hash)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_customer ON audit_log(customer_id)');

    $pdo->exec('INSERT INTO schema_version (version, applied) VALUES (1, ' . time() . ')');
}

function db_migrate_v2(PDO $pdo): void
{
    // Schema version 2: administrator 2FA table.
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_settings (
        id INTEGER PRIMARY KEY CHECK (id = 1),
        totp_secret TEXT,
        setup_complete INTEGER DEFAULT 0,
        created INTEGER
    )");

    $pdo->exec('INSERT INTO schema_version (version, applied) VALUES (2, ' . time() . ')');
}

function db_migrate_v3(PDO $pdo): void
{
    // Schema version 3: MCP rate-limit table.
    $pdo->exec("CREATE TABLE IF NOT EXISTS mcp_rate_limits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        ip TEXT NOT NULL,
        timestamp INTEGER NOT NULL
    )");

    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_rl_ip ON mcp_rate_limits(ip)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mcp_rl_ts ON mcp_rate_limits(timestamp)');

    $pdo->exec('INSERT INTO schema_version (version, applied) VALUES (3, ' . time() . ')');
}

function db_generate_id(): string
{
    return bin2hex(random_bytes(16));
}
function db_migrate_v5(PDO $pdo): void
{
    $columns = $pdo->query('PRAGMA table_info(agent_tokens)')->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('can_manage', $columns, true)) {
        $pdo->exec('ALTER TABLE agent_tokens ADD COLUMN can_manage INTEGER NOT NULL DEFAULT 0');
    }
    $pdo->exec(
        "INSERT OR IGNORE INTO schema_version(version,applied) VALUES(5,strftime('%s','now'))",
    );
}

/** Serialize quota reads and writes inside the caller's transaction. */
function db_lock_quota(PDO $pdo, string $customerId): void
{
    $pdo->prepare('UPDATE customers SET storage_limit=storage_limit WHERE id=?')->execute([$customerId]);
}
