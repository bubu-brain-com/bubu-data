<?php
$textExtensions = [
    'txt',
    'md',
    'csv',
    'json',
    'xml',
    'yaml',
    'yml',
    'log',
    'ini',
    'conf',
    'toml',
    'php',
    'js',
    'ts',
    'tsx',
    'jsx',
    'css',
    'html',
    'htm',
    'svg',
    'sql',
    'sh',
    'py',
    'rb',
    'rs',
    'go',
    'c',
    'h',
    'cpp',
    'gitignore',
    'env',
];
$imageMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];
?>
<div class="tab-content browser-file-content">
  <div class="browser-commandbar" aria-label="File actions">
    <details class="browser-new upload-menu">
      <summary class="btn btn-primary"><?= ui_icon(
          'upload',
      ) ?>Upload <span aria-hidden="true">⌄</span></summary>
      <div>
        <button type="button" id="uploadZone" class="btn btn-secondary" aria-describedby="uploadHint">Files</button>
        <button type="button" id="uploadDirectoryBtn" class="btn btn-secondary">Folder</button>
      </div>
    </details>
    <input type="file" id="fileInput" multiple hidden>
    <input type="file" id="directoryInput" webkitdirectory multiple hidden>
    <details class="browser-new">
      <summary class="btn btn-secondary">New <span aria-hidden="true">⌄</span></summary>
      <div>
        <button type="button" id="newTextBtn" class="btn btn-secondary">Text or code file</button>
        <form id="createFolderForm">
          <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
          <input type="hidden" name="action" value="create_folder">
          <input type="hidden" name="parent" value="<?= Security::e($currentFolder) ?>">
          <label>New folder name<input name="folder_name" placeholder="Folder name" required maxlength="100"></label>
          <button class="btn btn-secondary" type="submit">Create folder</button>
        </form>
      </div>
    </details>
    <button type="button" class="btn btn-secondary browser-details-toggle" data-browser-inspector="vaultInspector" aria-expanded="false">Details</button>
  </div>
  <div class="upload-destination">
    <label for="uploadFolder">Upload to</label>
    <select id="uploadFolder" aria-describedby="uploadHint">
      <option value="/" <?= $currentFolder === '/' ? 'selected' : '' ?>>All files /</option>
      <?php foreach ($folders as $folder): ?><option value="<?= Security::e(
    $folder['path'],
) ?>" <?= $currentFolder === $folder['path'] ? 'selected' : '' ?>><?= Security::e(
    $folder['path'],
) ?></option><?php endforeach; ?>
    </select>
    <span id="uploadHint">Up to 5 GiB per file, within your storage allowance. Existing files are kept.</span>
  </div>
  <div class="browser-searchbar list-toolbar" role="search" aria-label="Filter files">
    <label>Search files<input class="list-search" type="search" placeholder="Name, folder or file type" aria-controls="filesTable"></label>
    <label>Sort by<select class="list-sort"><option value="name">Name</option><option value="date">Newest first</option><option value="size">Largest first</option></select></label>
    <label class="recursive-option"><input id="includeSubfolders" type="checkbox" <?= $showAll
        ? 'checked'
        : '' ?>>Include subfolders</label>
    <button class="btn btn-secondary reset-filters" type="button">Reset</button>
  </div>
  <div id="vaultSelectionBar" class="browser-selectionbar" hidden>
    <span id="vaultSelectionCount" role="status">0 selected</span>
    <button id="vaultClearSelection" type="button" class="btn btn-secondary" disabled>Clear</button>
    <label class="sr-only" for="vaultArchiveFormat">Download format</label>
    <select id="vaultArchiveFormat"><option value="zip">ZIP</option><option value="tar">TAR</option></select>
    <button id="vaultDownloadSelection" type="button" class="btn btn-primary" disabled>Download selection</button>
    <button id="vaultCancelDownload" class="btn btn-secondary" type="button" hidden>Cancel download</button>
    <span id="vaultDownloadStatus" role="status"></span>
  </div>
  <details id="vaultSelectionDetails" class="context-help" hidden><summary>Review selected paths</summary><ul id="vaultSelectionPaths"></ul></details>
  <div id="uploadProgress" aria-live="polite"></div>
  <p class="result-count" role="status"></p>
  <p class="filter-empty" hidden>No files or folders match your search.</p>
  <div class="browser-content-columns">
    <div class="file-list" id="fileList">
      <div class="table-scroll">
        <table class="data-table browser-table" id="filesTable">
          <thead><tr><th scope="col"><input id="vaultSelectVisible" type="checkbox" aria-label="Select visible items"></th><th scope="col">Name</th><th scope="col">Type</th><th scope="col">Size</th><th scope="col">Added</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
          <tbody>
          <?php foreach ($childFolders as $folder): ?>
            <tr data-browser-path="<?= Security::e(
                $folder['path'],
            ) ?>" data-browser-name="<?= Security::e(
    $folder['name'],
) ?>" data-browser-kind="folder" data-search="<?= Security::e(
    $folder['name'] . ' ' . $folder['path'],
) ?>" data-date="0" data-size="0">
              <td><input type="checkbox" data-vault-select="<?= Security::e(
                  $folder['path'],
              ) ?>" aria-label="Select <?= Security::e($folder['name']) ?>"></td>
              <td class="filename"><a class="folder-open" href="<?= Security::e(
                  ui_explorer_url($folder['path'], $tab),
              ) ?>"><?= ui_icon('folder') ?><span><?= Security::e(
    $folder['name'],
) ?></span></a></td>
              <td>Folder</td><td>—</td><td>—</td>
              <td class="actions"><details class="file-more"><summary aria-label="Actions for <?= Security::e(
                  $folder['name'],
              ) ?>">•••</summary><div class="file-more-actions">
                <button class="btn btn-secondary btn-rename" data-folder-path="<?= Security::e(
                    $folder['path'],
                ) ?>" data-folder-name="<?= Security::e($folder['name']) ?>">Rename</button>
                <button class="btn btn-secondary btn-move-folder" data-folder-path="<?= Security::e(
                    $folder['path'],
                ) ?>">Move</button>
                <button class="btn btn-secondary btn-delete" data-folder-path="<?= Security::e(
                    $folder['path'],
                ) ?>" data-folder-name="<?= Security::e($folder['name']) ?>">Delete</button>
              </div></details></td>
            </tr>
          <?php endforeach; ?>
          <?php foreach ($visibleFiles as $file):
              $filePath = ($file['path'] === '/' ? '' : $file['path']) . '/' . $file['name']; ?>
            <tr data-browser-path="<?= Security::e(
                $filePath,
            ) ?>" data-browser-name="<?= Security::e(
    $file['name'],
) ?>" data-browser-kind="file" data-browser-size="<?= ui_format_size(
    (int) $file['size'],
) ?>" data-browser-type="<?= Security::e($file['mime']) ?>" data-browser-date="<?= date(
    'M j, Y H:i',
    (int) $file['created'],
) ?>" data-search="<?= Security::e(
    $file['name'] . ' ' . $file['path'] . ' ' . $file['mime'],
) ?>" data-folder="<?= Security::e($file['path']) ?>" data-date="<?= (int) $file[
    'created'
] ?>" data-size="<?= (int) $file['size'] ?>">
              <td><input type="checkbox" data-vault-select="<?= Security::e(
                  $filePath,
              ) ?>" aria-label="Select <?= Security::e($file['name']) ?>"></td>
              <td class="filename"><?= ui_file_icon($file['name']) ?>
                <?php if (
                    (int) $file['size'] <= 5242880 && in_array($file['mime'], $imageMimes, true)
                ): ?><button class="btn-image-preview browser-file-open" data-file-id="<?= Security::e(
    $file['id'],
) ?>" data-file-name="<?= Security::e($file['name']) ?>" title="Preview image"><?= Security::e(
    $file['name'],
) ?></button>
                <?php elseif (
                    (int) $file['size'] <= 1048576 &&
                    (in_array(
                        strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)),
                        $textExtensions,
                        true,
                    ) ||
                        $file['mime'] === 'text/plain')
                ): ?><button class="btn-preview browser-file-open" data-file-id="<?= Security::e(
    $file['id'],
) ?>"><?= Security::e($file['name']) ?></button>
                <?php else: ?><a class="browser-file-open" title="Download file" href="download.php?id=<?= Security::e(
    $file['id'],
) ?>"><?= Security::e($file['name']) ?></a><?php endif; ?>
                <?php if ($showAll): ?><small><?= Security::e(
    $file['path'],
) ?></small><?php endif; ?>
              </td>
              <td class="file-mime"><?= Security::e(
                  strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION)) ?: 'File',
              ) ?></td>
              <td><?= ui_format_size((int) $file['size']) ?></td><td><?= date(
    'M j, Y H:i',
    (int) $file['created'],
) ?></td>
              <td class="actions"><details class="file-more"><summary aria-label="Actions for <?= Security::e(
                  $file['name'],
              ) ?>">•••</summary><div class="file-more-actions">
                <a class="btn btn-secondary" href="download.php?id=<?= Security::e(
                    $file['id'],
                ) ?>">Download</a>
                <button class="btn btn-secondary btn-copy-file" data-file-id="<?= Security::e(
                    $file['id'],
                ) ?>" data-file-name="<?= Security::e($file['name']) ?>">Copy</button>
                <button class="btn btn-secondary btn-rename-file" data-file-id="<?= Security::e(
                    $file['id'],
                ) ?>" data-file-name="<?= Security::e($file['name']) ?>">Rename</button>
                <button class="btn btn-secondary btn-move" data-file-id="<?= Security::e(
                    $file['id'],
                ) ?>" data-file-name="<?= Security::e(
    $file['name'],
) ?>" data-file-folder="<?= Security::e($file['path']) ?>">Move</button>
                <button class="btn btn-secondary btn-delete" data-file-id="<?= Security::e(
                    $file['id'],
                ) ?>" data-file-name="<?= Security::e($file['name']) ?>">Delete</button>
              </div></details></td>
            </tr>
          <?php
          endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if (
          !$childFolders &&
          !$visibleFiles
      ): ?><div class="empty-state"><h3>This folder is empty</h3><p>Upload files or create a folder to get started.</p></div><?php endif; ?>
    </div>
    <aside id="vaultInspector" class="browser-inspector" aria-label="Item details" hidden>
      <div id="vaultInspectorContent"><h3>Details</h3><p>Select an item to see its details.</p></div>
      <button id="vaultOpenInspected" type="button" class="btn btn-secondary" disabled>Open</button>
    </aside>
  </div>
  <footer class="browser-statusbar"><span><?= count($childFolders) ?> <?= count($childFolders) === 1
     ? 'folder'
     : 'folders' ?> · <?= count($visibleFiles) ?> <?= count($visibleFiles) === 1
     ? 'file'
     : 'files' ?></span><a href="dashboard.php?tab=help#help-files">File help</a></footer>
</div>
