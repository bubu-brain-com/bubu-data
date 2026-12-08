<?php
/** Initialize only the new private instance made by mcp-stdio.py. */
if (PHP_SAPI !== 'cli' || PHP_VERSION_ID < 80300) {
    throw new RuntimeException('PHP CLI 8.3 or newer required');
}
foreach (['pdo_sqlite', 'openssl', 'fileinfo', 'mbstring', 'sodium', 'curl'] as $extension) {
    if (!extension_loaded($extension)) {
        throw new RuntimeException('Required PHP extension missing');
    }
}
$root = getenv('BUBU_MCP_SANDBOX_ROOT');
if (!$root || !is_dir($root . '/private/data')) {
    throw new RuntimeException('Private sandbox required');
}
$adminHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
putenv('BUBU_DATA_ADMIN_PASSWORD_HASH=' . $adminHash);
require $root . '/bubu-data/bootstrap.php';
require $root . '/bubu-data/lib/vault.php';
$pdo = db();
$customer = db_generate_id();
$statement = $pdo->prepare(
    'INSERT INTO customers(id,email,activated,storage_limit,created) VALUES(?,?,1,?,?)',
);
$statement->execute([$customer, 'sandbox@example.invalid', 67108864, time()]);
$vault = new Vault($customer);
$agent = $vault->createAgent('Isolated stdio sandbox', '/', true, true, true, true, true);
if (!$agent) {
    throw new RuntimeException('Could not initialize sandbox agent');
}
echo json_encode(['token' => $agent['token'], 'admin_hash' => $adminHash], JSON_THROW_ON_ERROR);
