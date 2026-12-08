<section class="help-grid">
  <article class="account-section" id="help-files">
    <h2>Files and folders</h2>
    <p><a href="<?= Security::e(
        ui_explorer_url($currentFolder),
    ) ?>">Open Files</a>. Choose a folder on the left. The path above the file list shows your current location.</p>
    <details><summary>Upload files or a folder</summary><p>Check <strong>Upload to</strong>, then choose <strong>Upload → Files</strong> or <strong>Upload → Folder</strong>. Folder uploads preserve their subfolders. Each file may be up to 5 GiB, within your storage allowance. Existing files are kept; a conflicting upload shows an error.</p><p>Use <strong>Pause</strong> to stop an upload. Select the same file or choose <strong>Retry upload</strong> to continue. Keep the same browser tab for automatic resume information. Already received data is checked against the selected file. <strong>Discard upload</strong> removes an unfinished upload without deleting saved files.</p></details>
    <details><summary>Preview, edit or download</summary><p>Open a filename to preview a supported image up to 5 MiB or edit a UTF-8 text or code file up to 1 MiB. Larger files download to your browser. The editor checks whether a file has changed before saving it. Uploaded code is stored as data and is never executed.</p><p>Use the row’s Actions menu to download, rename, copy, move or delete an item. Use <strong>New</strong> to create a folder or text file.</p></details>
    <details><summary>Search and select</summary><p>Search applies to the current folder. Enable <strong>Include subfolders</strong> to search below it. Use checkboxes to select items. Selected paths stay selected while you navigate; the selection summary identifies items outside the current view. <strong>Clear</strong> removes the full selection.</p></details>
    <details><summary>Keyboard navigation</summary><p>Tab moves between controls. In the folder tree, use arrow keys, Home and End; Enter opens a folder. In the file list, arrow keys move focus, Space toggles selection and Enter opens an item. Control+A or Command+A selects the visible items when focus is in the file list. Escape closes a menu or dialog.</p></details>
  </article>
  <article class="account-section" id="help-repositories">
    <h2>Versioned projects</h2>
    <p><a href="dashboard.php?tab=repositories">Open Projects</a> to work with versioned copies of files. Ordinary Files and Projects are separate stores. Project file uploads retain their separate 5 MiB limit.</p>
    <ol class="step-list"><li>Choose or create a project.</li><li>Create a working branch if the current branch is protected, then open a workspace.</li><li>Edit or upload files. Review the Changes view and save a commit.</li><li>Open a change request to review and merge the saved changes into the target branch.</li></ol>
    <details><summary>Branch, workspace and commit</summary><dl><dt>Branch</dt><dd>A named line of development.</dd><dt>Workspace</dt><dd>Your private, uncommitted changes on a branch.</dd><dt>Commit</dt><dd>An immutable saved version with a message and parent versions.</dd><dt>Change request</dt><dd>A review of specific source and target versions before merging.</dd></dl><p>A protected branch accepts changes through merges. The required number of independent approvals is set in project Settings; the request author’s own approval does not count.</p></details>
    <details><summary>Import files and restore an earlier version</summary><p><strong>Import from Files</strong> copies the assigned folder into the current workspace once. It does not create automatic synchronization.</p><p>History shows saved versions. Restoring a version stages its contents as a new workspace change; commit it to save a new version. Existing history is preserved.</p></details>
    <details><summary>Resolve conflicts</summary><p>A conflict means a version changed or two edits overlap. Refresh the current state and choose the source, target or deletion for each conflicting path. Check the result before merging. Existing files are not silently overwritten.</p></details>
  </article>
  <article class="account-section" id="help-export">
    <h2>Downloads and exports</h2>
    <p>Select files or folders, review the selected paths, choose ZIP or TAR and download. A selected folder includes its subfolders. Archives have a separate size limit; download large files individually.</p>
    <details><summary>Current files or full version history?</summary><p>ZIP and TAR contain the selected file contents and folder structure. Project archives use the displayed commit or workspace version. Symbolic links are exported as ordinary text files containing their stored target.</p><p><strong>Export Git history</strong> produces a Git fast-import stream containing versions, branches and tags. It is intended for import into Git, not for opening as a ZIP archive.</p></details>
    <details><summary>Interrupted downloads</summary><p>While an archive is being prepared, wait or cancel it. “Download started” means the file was handed to your browser; check the browser to confirm it was saved. If a download fails, sign in again if required or try a smaller selection. Your selection is retained.</p></details>
  </article>
  <article class="account-section" id="help-agents">
    <h2>Agents and client connections</h2>
    <p><a href="dashboard.php?tab=agents#agent-connection">Open the connection guide</a> to create an agent and connect an MCP client.</p>
    <details><summary>Choose permissions</summary><p>Read lists and retrieves files. Write creates new files. Manage together with Write organizes files and folders. Replacing an existing file also requires Delete. Project access is granted separately and includes the project’s version history.</p></details>
    <details><summary>Lost tokens and revoked access</summary><p>Tokens are shown only when created. If one is lost, create a replacement agent, reconnect your client and remove the old agent after confirming the replacement. Never put tokens in public files or chat messages.</p></details>
  </article>
  <article class="account-section" id="help-account">
    <h2>Account and activity</h2>
    <p><a href="dashboard.php?tab=account">Open Settings</a> for storage, password, two-factor authentication and activity. Filter activity by action or date and export matching entries as CSV.</p>
    <details><summary>Problems signing in</summary><p>Use the option to return to sign-in if you started with the wrong account. If you have lost your authenticator, contact your administrator. They must verify your identity before resetting access.</p></details>
    <details><summary>An action timed out</summary><p>Refresh the file or project state before repeating a change. The server may have completed it even if the response did not arrive. A conflict protects existing data from accidental overwrites.</p></details>
  </article>
</section>
