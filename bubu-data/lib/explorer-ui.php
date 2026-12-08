<?php
// All folder and file values are scoped to the signed-in customer.
?>
<?php if ($folderMissing): ?>
<div class="alert alert-error" role="alert">That folder no longer exists. You are viewing all files.</div>
<?php endif; ?>
<div class="explorer-workspace" data-vault-browser>
  <details class="folder-browser" open>
    <summary>Folders</summary>
    <aside class="folder-tree" aria-label="Browse folders">
      <label class="folder-search-label">Find a folder
        <input id="folderTreeSearch" type="search" placeholder="Name or path" aria-controls="folderTreeEntries">
      </label>
      <div id="folderTreeEntries">
        <a href="<?= Security::e(ui_explorer_url('/', $tab)) ?>" <?= $currentFolder === '/'
    ? 'aria-current="location"'
    : '' ?>><?= ui_icon('folder') ?>All files</a>
        <?php foreach ($folders as $tree): ?>
        <a data-folder-entry="<?= Security::e($tree['path']) ?>" href="<?= Security::e(
    ui_explorer_url($tree['path'], $tab),
) ?>" <?= $tree['path'] === $currentFolder ? 'aria-current="location"' : '' ?>><?= ui_icon(
    'folder',
) ?><span><?= Security::e($tree['name']) ?></span></a>
        <?php endforeach; ?>
      </div>
      <p id="folderTreeEmpty" hidden>No matching folders.</p>
    </aside>
  </details>
  <section class="explorer-main" aria-label="Files">
    <div class="browser-addressbar">
      <?php if ($currentFolder !== '/'): ?><a class="btn-icon" href="<?= Security::e(
    ui_explorer_url(dirname($currentFolder), $tab),
) ?>" aria-label="Parent folder" title="Parent folder">↑</a><?php endif; ?>
      <nav class="breadcrumbs" aria-label="Current folder">
        <a href="<?= Security::e(ui_explorer_url('/', $tab)) ?>" <?= $currentFolder === '/'
    ? 'aria-current="location"'
    : '' ?>>All files</a>
        <?php
        $crumb = '';
        foreach (explode('/', trim($currentFolder, '/')) as $part):

            if ($part === '') {
                continue;
            }
            $crumb .= '/' . $part;
            ?>
        <span aria-hidden="true">/</span><a href="<?= Security::e(
            ui_explorer_url($crumb, $tab),
        ) ?>" <?= $crumb === $currentFolder ? 'aria-current="location"' : '' ?>><?= Security::e(
    $part,
) ?></a>
        <?php
        endforeach;
        ?>
      </nav>
    </div>
    <details class="browser-path-details">
      <summary>Go to folder</summary>
      <form id="vaultPathForm" class="browser-path-form">
        <label class="sr-only" for="vaultPath">Folder path</label>
        <input id="vaultPath" value="<?= Security::e(
            $currentFolder,
        ) ?>" autocomplete="off" spellcheck="false">
        <button class="btn btn-secondary" type="submit">Go</button>
      </form>
    </details>
    <?php include __DIR__ . '/file-browser-ui.php'; ?>
  </section>
</div>
