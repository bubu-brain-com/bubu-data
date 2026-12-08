<?php
/**
 * dashboard.php — File and project workspace
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lib/ui.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/lib/security.php';
require_once __DIR__ . '/lib/vault.php';
require_once __DIR__ . '/lib/audit.php';
require_once __DIR__ . '/lib/repository.php';
require_once __DIR__ . '/lib/repository-tools.php';

// Enforce HTTPS
enforce_ssl();

Auth::startSession();
header('Cache-Control: no-store, private');
Auth::requireLogin();

$customer = Auth::currentCustomer();
$vault = new Vault($customer['id']);
$csrfToken = Security::csrf_token();

// Tab handling
$tab = $_GET['tab'] ?? 'files';
$tabNames = [
    'repositories' => 'Projects',
    'files' => 'Files',
    'folders' => 'Folder',
    'agents' => 'Agents',
    'account' => 'Settings',
    'help' => 'Help',
];
if (!is_string($tab) || !isset($tabNames[$tab])) {
    $tab = 'files';
}
$tabHints = [
    'repositories' => 'Version project files and review changes from your team and agents.',
    'files' => 'Upload, organize and find your files.',
    'folders' => 'Organize folders and manage access.',
    'agents' => 'Choose what each agent can access and change.',
    'account' => 'Manage storage, account security and activity.',
    'help' => 'Get started and find answers.',
];

// Flash messages
$flash = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);

// Load account files and storage usage.
$files = $vault->listAllFiles();
$folders = $vault->getAllFolders();
$agents = $vault->listAgents();
$storageUsed = $vault->getStorageUsed();
$storageLimit = (int) $customer['storage_limit'];
$storagePercent = $storageLimit > 0 ? round(($storageUsed / $storageLimit) * 100, 1) : 0;
$mcpUrl = BubuApplication::url() . '/mcp.php';
$currentFolder =
    Security::sanitize_path($_GET['folder'] ?? ($_SESSION['vault_folder'] ?? '/')) ?: '/';
$folderMissing = !$vault->fmFolderExists($currentFolder);
if ($folderMissing) {
    $currentFolder = '/';
}
$_SESSION['vault_folder'] = $currentFolder;
$showAll = isset($_GET['all']) ? $_GET['all'] === '1' : $_SESSION['vault_recursive'] ?? false;
$_SESSION['vault_recursive'] = $showAll;
$visibleFiles = array_values(
    array_filter(
        $files,
        fn($f) => $showAll
            ? $vault->fmInside($f['path'], $currentFolder)
            : $f['path'] === $currentFolder,
    ),
);
$childFolders = $vault->fmFolders($currentFolder);
?>
<!DOCTYPE html>
<html lang="en-US">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= Security::e($tabNames[$tab]) ?> — BUBU DATA</title>
<?php ui_styles(); ?>
<meta name="theme-color" content="#020C16">
<link rel="manifest" href="manifest.json">
<link rel="apple-touch-icon" href="assets/brand/favicon/apple-touch-icon.png">
<link rel="icon" type="image/svg+xml" href="assets/brand/favicon/favicon.svg">
<link rel="icon" href="assets/brand/favicon/favicon.ico" sizes="any">
</head>
<body class="desktop-shell dashboard-page<?= in_array($tab, ['files', 'folders'], true)
    ? ' file-workspace'
    : '' ?>">
<a class="skip-link" href="#main-content">Skip to content</a>

<div class="dashboard-layout">
    <aside class="sidebar">
      <div class="sidebar-logo">
           <img src="assets/brand/logos/brand-mark-color.svg" alt="BUBU DATA" class="logo-img" width="40" height="36">
           <span>BUBU <em>DATA</em></span>
      </div>
        
        <nav class="sidebar-nav" aria-label="Main navigation">
<a href="<?= Security::e(ui_explorer_url($currentFolder, 'files')) ?>" class="nav-item <?= in_array(
    $tab,
    ['files', 'folders'],
    true,
)
    ? 'active'
    : '' ?>" <?= in_array($tab, ['files', 'folders'], true)
    ? 'aria-current="page"'
    : '' ?>><?= ui_icon('file') ?><span>Files</span></a>
<a href="dashboard.php?tab=repositories" class="nav-item <?= $tab === 'repositories'
    ? 'active'
    : '' ?>" <?= $tab === 'repositories' ? 'aria-current="page"' : '' ?>><?= ui_icon(
    'file',
) ?><span>Projects</span></a>
<a href="dashboard.php?tab=agents" class="nav-item <?= $tab === 'agents'
    ? 'active'
    : '' ?>" <?= $tab === 'agents' ? 'aria-current="page"' : '' ?>><?= ui_icon(
    'agents',
) ?><span>Agents</span></a>
<a href="dashboard.php?tab=account" class="nav-item <?= $tab === 'account'
    ? 'active'
    : '' ?>" <?= $tab === 'account' ? 'aria-current="page"' : '' ?>><?= ui_icon(
    'user',
) ?><span>Settings</span></a>
<a href="dashboard.php?tab=help" class="nav-item <?= $tab === 'help'
    ? 'active'
    : '' ?>" <?= $tab === 'help' ? 'aria-current="page"' : '' ?>><?= ui_icon(
    'shield',
) ?><span>Help</span></a>
</nav>
    </aside>

    <main class="main-content" id="main-content" tabindex="-1">
        <header class="content-header">
            <div><h1><?= Security::e(
                $tabNames[$tab],
            ) ?></h1><p class="section-hint"><?= Security::e($tabHints[$tab]) ?></p></div>
            <div class="header-right">
                <form method="post" action="index.php" class="logout-form"><input type="hidden" name="csrf_token" value="<?= $csrfToken ?>"><input type="hidden" name="action" value="logout"><button type="submit" class="btn-icon logout-button" aria-label="Sign out" title="Sign out"><?= ui_icon(
    'logout',
) ?></button></form><span class="user-email"><?= Security::e($customer['email']) ?></span>
            </div>
        </header>

<div id="notifications" aria-live="polite" aria-atomic="false"></div>
<?php if (!empty($flash['success'])): ?>
        <div role="status" class="alert alert-success"><?= Security::e($flash['success']) ?></div>
<?php endif; ?>
<?php if (!empty($flash['error'])): ?>
        <div role="alert" class="alert alert-error"><?= Security::e($flash['error']) ?></div>
<?php endif; ?>

<?php if (in_array($tab, ['files', 'folders'], true)): ?>
        <?php include __DIR__ . '/lib/explorer-ui.php'; ?>

<?php elseif ($tab === 'repositories'): ?>
<?php include __DIR__ . '/lib/repository-ui.php'; ?>
<?php elseif ($tab === 'agents'): ?>
<?php
ui_workspace_start('agents');
include __DIR__ . '/lib/agents-ui.php';
ui_workspace_end();
?>
<?php elseif ($tab === 'help'): ?>
<?php
ui_workspace_start('help');
include __DIR__ . '/lib/help-ui.php';
ui_workspace_end();
?>
<?php elseif ($tab === 'account'): ?>
<?php
ui_workspace_start('account');
include __DIR__ . '/lib/account-ui.php';
ui_workspace_end();
?>
<?php endif; ?>
    <footer class="service-footer">BUBU DATA <?= Security::e(
        BubuApplication::VERSION,
    ) ?> · Your file workspace <a href="dashboard.php?tab=help">Help</a></footer>
    </main>
</div>

<dialog class="modal" id="agentModal" aria-labelledby="agentModalTitle" tabindex="-1">
    <div class="modal-content">
        <button type="button" class="modal-close" id="agentModalClose" aria-label="Close dialog">&times;</button>
        <h2 id="agentModalTitle">New agent</h2>
        <form id="agentForm">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="create_agent">
            <input type="hidden" name="agent_id" value="">
            <div class="form-group">
                <label for="agent-name">Name</label>
                <input type="text" name="agent_name" required maxlength="50" placeholder="For example, Research assistant" id="agent-name">
            </div>
            <div class="form-group">
                <label for="agent-folder">Assigned folder</label>
                <select name="agent_folder" required id="agent-folder">
                    <option value="/" <?= $currentFolder === '/'
                        ? 'selected'
                        : '' ?>>/ (Root)</option>
<?php foreach ($folders as $f): ?>
                    <option value="<?= Security::e($f['path']) ?>" <?= $currentFolder === $f['path']
    ? 'selected'
    : '' ?>><?= Security::e($f['path']) ?></option>
<?php endforeach; ?>
                </select>
            </div>
            <div class="permission-presets"><span>Permission preset:</span><button type="button" class="btn btn-secondary" data-agent-profile="read">Read only</button><button type="button" class="btn btn-secondary" data-agent-profile="work">Create and organize</button><button type="button" class="btn btn-secondary" data-agent-profile="full">Full access</button></div>
            <p class="section-hint">Permissions apply only within the assigned folder and its subfolders. Changes to an existing agent take effect when you save.</p>
            <div class="form-group checkbox-group">
                <label><input type="checkbox" name="can_read" value="1" checked> Read</label>
                <label><input type="checkbox" name="can_write" value="1"> Create and upload files</label>
                <label><input type="checkbox" name="can_manage" value="1"> Create folders, move and rename files (also requires write)</label>
                <label><input type="checkbox" name="can_delete" value="1"> Delete</label>
                <label><input type="checkbox" name="can_repo_create" value="1"> Create projects within the assigned folder</label>
                <p>Grant access to existing projects separately in Projects → Agent access.</p>
            </div>
            <button type="submit" class="btn btn-primary btn-full">Save</button>
        </form>
        <div id="agentTokenDisplay" hidden class="token-display">
            <h3>Save your token</h3>
            <code class="token-value" id="tokenValue" tabindex="0"></code>
            <p>Copy this token now. It will not be shown again after you close this dialog.</p>
            <button type="button" class="btn btn-secondary" id="copyTokenBtn">Copy token</button><button type="button" class="btn btn-primary" id="tokenSavedBtn">I have saved my token</button>
        </div>
    </div>
</dialog>

<dialog class="modal" id="renameModal" aria-labelledby="renameTitle" tabindex="-1">
    <div class="modal-content">
        <button type="button" class="modal-close" id="renameModalClose" aria-label="Close dialog">&times;</button>
        <h2 id="renameTitle">Rename folder</h2>
        <form id="renameForm">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="rename_folder">
            <input type="hidden" name="old_path" value="">
            <div class="form-group">
                <label for="folder-new-name">New name</label>
                <input type="text" name="new_name" required maxlength="100" id="folder-new-name">
            </div>
            <button type="submit" class="btn btn-primary btn-full">Rename</button>
        </form>
    </div>
</dialog>

<dialog class="modal" id="moveModal" aria-labelledby="moveTitle" tabindex="-1">
    <div class="modal-content">
        <button type="button" class="modal-close" id="moveModalClose" aria-label="Close dialog">&times;</button>
        <h2 id="moveTitle">Move file</h2>
        <p id="moveText"></p>
        <form id="moveForm">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="move_file">
            <input type="hidden" name="file_id" value="">
            <div class="form-group">
                <label for="file-target-folder">Destination folder</label>
                <select name="target_folder" required id="file-target-folder">
                    <option value="/" <?= $currentFolder === '/'
                        ? 'selected'
                        : '' ?>>/ (Root)</option>
<?php foreach ($folders as $f): ?>
                    <option value="<?= Security::e($f['path']) ?>" <?= $currentFolder === $f['path']
    ? 'selected'
    : '' ?>><?= Security::e($f['path']) ?></option>
<?php endforeach; ?>
                </select>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" id="moveCancel">Cancel</button>
                <button type="submit" class="btn btn-primary">Move</button>
            </div>
        </form>
    </div>
</dialog>

<dialog class="modal" id="deleteModal" aria-labelledby="deleteTitle" tabindex="-1">
    <div class="modal-content">
        <button type="button" class="modal-close" id="deleteModalClose" aria-label="Close dialog">&times;</button>
        <h2 id="deleteTitle">Confirm deletion</h2>
        <p id="deleteText"></p>
        <form id="deleteForm">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="">
            <input type="hidden" name="file_id" value="">
            <input type="hidden" name="folder_path" value="">
            <input type="hidden" name="agent_id" value="">
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary" id="deleteCancel">Cancel</button>
                <button type="submit" class="btn btn-danger">Delete</button>
            </div>
        </form>
    </div>
</dialog>

<dialog class="modal" id="fileRenameModal" aria-labelledby="fileRenameTitle" tabindex="-1"><div class="modal-content"><button type="button" class="modal-close" aria-label="Close dialog">&times;</button><h2 id="fileRenameTitle">Rename file</h2><form id="fileRenameForm"><input type="hidden" name="csrf_token" value="<?= $csrfToken ?>"><input type="hidden" name="action" value="rename_file"><input type="hidden" name="file_id"><label>New filename<input name="new_name" maxlength="255" required></label><button class="btn btn-primary" type="submit">Rename</button></form></div></dialog>
<dialog class="modal" id="folderMoveModal" aria-labelledby="folderMoveTitle" tabindex="-1"><div class="modal-content"><button type="button" class="modal-close" aria-label="Close dialog">&times;</button><h2 id="folderMoveTitle">Move folder</h2><form id="folderMoveForm"><input type="hidden" name="csrf_token" value="<?= $csrfToken ?>"><input type="hidden" name="action" value="move_folder"><input type="hidden" name="source"><label>Full destination path<input name="destination" required placeholder="/Project/Archive"></label><p>Choose a new destination name inside an existing parent folder.</p><button class="btn btn-primary" type="submit">Move</button></form></div></dialog>
<dialog class="modal" id="textModal" aria-labelledby="textTitle" tabindex="-1">
    <div class="modal-content text-editor">
        <button type="button" class="modal-close" aria-label="Close dialog">&times;</button>
        <h2 id="textTitle">Text file</h2>
        <p>UTF-8 text up to 1 MiB. Code is displayed and saved as text only.</p>
        <form id="textForm" method="post" action="api.php">
            <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
            <input type="hidden" name="action" value="save_text_exact">
            <input type="hidden" name="file_id">
            <input type="hidden" name="expected_hash">
            <input type="hidden" name="folder" value="<?= Security::e($currentFolder) ?>">
            <label id="newTextName">Filename<input name="new_name" maxlength="255" placeholder="For example, README.md"></label>
            <label>File contents<textarea name="content" rows="20" spellcheck="false"></textarea></label>
            <label>Line endings<select name="line_endings"><option value="preserve">Preserve (new files: LF)</option><option value="lf">LF</option><option value="crlf">CRLF</option></select></label>
            <div class="modal-actions editor-actions">
                <button type="submit" class="btn btn-primary">Save changes</button>
            </div>
        </form>
    </div>
</dialog>
<script nonce="<?= htmlspecialchars(csp_nonce(), ENT_QUOTES, 'UTF-8') ?>">
const VAULT_CUSTOMER = <?= json_encode(
    $customer['id'],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
) ?>;
const VAULT_FOLDER = <?= json_encode(
    $currentFolder,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
) ?>;
const MAX_UPLOAD_BYTES = <?= (int) MAX_FILE_SIZE ?>;
const CSRF_TOKEN = '<?= $csrfToken ?>';
const API_URL = 'api.php';
const UPLOAD_FOLDER_OPTIONS = <?= json_encode(
    array_map(fn($f) => $f['path'], $folders),
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
) ?>;
</script>
<?php ui_scripts($tab); ?>
</body>
</html>
