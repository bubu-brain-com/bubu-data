<?php $repositoryBootstrap = [
    'repositories' => (new RepositoryService($customer['id']))->call('repo_list', [])[
        'repositories'
    ],
    'agents' => $agents,
    'folders' => $folders,
    'max_file_size' => (int) MAX_FILE_SIZE,
]; ?>
<div id="repositoryApp" class="repo-app" aria-busy="false">
  <aside class="repo-sidebar" aria-label="Choose a project">
    <label>Project<select id="repoProjectSelect"><option value="">Choose a project</option></select></label>
    <button type="button" class="btn btn-secondary btn-full" data-repo-action="create">New project</button>
    <div id="repoFolderTree" aria-label="Project folders"></div>
  </aside>
  <section class="repo-main" aria-label="Project workspace">
    <div id="repoFeedback" aria-live="polite"></div>
    <div id="repoWelcome" class="empty-state"><h2>Your versioned projects</h2><p id="repoWelcomeHint">Choose a project or create one to get started.</p><a href="dashboard.php?tab=help#help-repositories">How projects work</a></div>
    <div id="repoDetail" hidden>
      <header class="repo-detail-heading"><div><h2 id="repoName"></h2><p id="repoDescription" class="section-hint"></p></div></header>
      <div class="repo-toolbar project-context-toolbar">
        <label>Branch<select id="repoBranch"></select></label>
        <button type="button" class="btn btn-secondary" data-repo-action="branch">New branch</button>
        <label>Workspace<select id="repoWorkspace"><option value="">Browse saved version</option></select></label>
        <button type="button" class="btn btn-secondary" data-repo-action="checkout">Start editing</button><button type="button" class="btn btn-secondary" data-repo-action="refresh-workspace">Refresh</button>
      </div>
      <div id="repoHistoricalContext" class="alert alert-info" hidden><p>Viewing an immutable saved version: <code id="repoHistoricalVersion"></code></p><button type="button" class="btn btn-secondary" data-repo-action="return-to-branch">Return to branch</button></div><div class="repo-context"><span id="repoProtection" class="permission"></span><p id="repoWorkHint" role="status"></p><p id="repoHead" class="section-hint"></p></div>
      <nav class="repo-tabs" role="tablist" aria-label="Project sections">
        <?php foreach (
            [
                'files' => 'Files',
                'changes' => 'Changes',
                'history' => 'History',
                'requests' => 'Change requests',
                'access' => 'Agent access',
                'settings' => 'Settings',
            ]
            as $view => $label
        ): ?>
        <button type="button" role="tab" id="project-tab-<?= $view ?>" aria-controls="project-panel-<?= $view ?>" aria-selected="<?= $view ===
'files'
    ? 'true'
    : 'false' ?>" tabindex="<?= $view === 'files'
    ? '0'
    : '-1' ?>" data-repo-view="<?= $view ?>"><?= $label ?></button>
        <?php endforeach; ?>
      </nav>
      <section id="project-panel-files" data-repo-panel="files" role="tabpanel" aria-labelledby="project-tab-files">
        <div class="browser-addressbar"><button class="btn-icon" type="button" data-repo-action="up" aria-label="Parent folder" title="Parent folder">↑</button><nav id="repoBreadcrumbs" class="breadcrumbs" aria-label="Project folder"></nav></div>
        <details class="browser-path-details"><summary>Go to folder</summary><form id="repoPathForm" class="browser-path-form"><label class="sr-only" for="repoLocation">Project folder path</label><input id="repoLocation" placeholder="/" autocomplete="off" spellcheck="false"><button class="btn btn-secondary" type="submit">Go</button></form></details>
        <div class="repo-toolbar">
          <button type="button" class="btn btn-primary" data-repo-action="new-file">New file</button>
          <button type="button" class="btn btn-secondary" data-repo-action="new-folder">New folder</button>
          <button type="button" class="btn btn-secondary" id="repoUploadBtn">Upload file</button><input id="repoUpload" type="file" hidden>
          <details class="browser-new"><summary class="btn btn-secondary">Download <span aria-hidden="true">⌄</span></summary><div>
            <label>Format<select id="repoArchiveFormat"><option value="zip">ZIP</option><option value="tar">TAR</option></select></label>
            <button type="button" class="btn btn-secondary" data-repo-action="archive-all">All files in this version</button>
            <button type="button" class="btn btn-secondary" data-repo-action="archive-selection" disabled>Selected files</button>
          </div></details>
          <details class="browser-new"><summary class="btn btn-secondary">More <span aria-hidden="true">⌄</span></summary><div>
            <button type="button" class="btn btn-secondary" data-repo-action="import">Import from Files</button>
            <a id="repoVaultLink" class="btn btn-secondary" href="dashboard.php?tab=files">Open source folder</a>
            <button type="button" class="btn btn-secondary" data-repo-action="export">Export Git history</button>
          </div></details>
          <button type="button" class="btn btn-secondary" data-repo-action="details" aria-expanded="false">Details</button>
        </div>
        <div id="repoSelectionBar" class="repo-selection-toolbar" hidden><span id="repoSelectionCount" role="status" aria-live="polite">0 selected</span><button type="button" class="btn btn-secondary" data-repo-action="clear-selection" disabled>Clear</button></div>
        <button id="repoCancelDownload" type="button" class="btn btn-secondary" hidden>Cancel download</button>
        <details id="repoSelectionDetails" class="context-help" hidden><summary>Review selected paths</summary><ul id="repoSelectionPaths"></ul></details>
        <div class="repo-searchbar"><label>Search files<input type="search" id="repoFileSearch" placeholder="Filename or folder"></label><label>Sort by<select id="repoSort"><option value="name">Name</option><option value="size">Largest first</option><option value="type">File type</option></select></label></div>
        <div class="browser-content-columns"><div class="table-scroll"><table class="data-table repo-files-table"><thead><tr><th scope="col"><input type="checkbox" id="repoSelectVisible" aria-label="Select visible files"></th><th scope="col">Name</th><th scope="col">Size</th><th scope="col">Mode</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead><tbody id="repoFiles"></tbody></table></div><aside class="browser-inspector" id="repoInspector" aria-label="Project item details" hidden><div id="repoInspectorContent"><h3>Details</h3><p>Select an item to see its details.</p></div></aside></div>
      </section>
      <section id="project-panel-changes" data-repo-panel="changes" role="tabpanel" aria-labelledby="project-tab-changes" hidden>
        <div id="repoWorkspaceStatus"></div>
        <div class="repo-toolbar"><button type="button" class="btn btn-secondary" data-repo-action="diff">Compare changes</button><button type="button" class="btn btn-secondary" data-repo-action="rebase">Update from branch</button><button type="button" class="btn btn-danger" data-repo-action="discard">Discard workspace</button></div>
        <form id="repoCommitForm"><label>Version message<textarea name="message" rows="2" maxlength="4000" required placeholder="Describe what changed"></textarea></label><p class="field-hint">Save your workspace changes as a new version (commit) on this branch.</p><button type="submit" class="btn btn-primary">Save version</button></form><div id="repoChanges"></div>
      </section>
      <section id="project-panel-history" data-repo-panel="history" role="tabpanel" aria-labelledby="project-tab-history" hidden><div class="repo-toolbar"><button type="button" class="btn btn-secondary" data-repo-action="tag">Add tag</button></div><div id="repoTags"></div><div id="repoHistory"></div><button type="button" id="repoHistoryMore" class="btn btn-secondary" data-repo-action="history-more" hidden>Load earlier versions</button></section>
      <section id="project-panel-requests" data-repo-panel="requests" role="tabpanel" aria-labelledby="project-tab-requests" hidden>
        <details class="request-create"><summary class="btn btn-primary">New change request</summary>
          <form id="repoRequestForm" class="repo-request-form"><h3>Request a review</h3><p class="field-hint">This request uses saved branch versions. Pending workspace edits are not included.</p><label>Source branch<select name="source"></select></label><label>Target branch<select name="target"></select></label><label>Title<input name="title" maxlength="200" required></label><label>Description<textarea name="body" rows="2" maxlength="4000"></textarea></label><button class="btn btn-primary" type="submit">Create change request</button></form>
        </details><div id="repoRequests"></div>
      </section>
      <section id="project-panel-access" data-repo-panel="access" role="tabpanel" aria-labelledby="project-tab-access" hidden><h3>Agent access</h3><p class="section-hint">Choose an agent and grant only the project permissions it needs. A grant covers this project’s full version history and must be within the agent’s assigned folder.</p><form id="repoGrantForm"><label>Agent<select name="agent_id" required></select></label><div class="repo-rights"><?php foreach (
          [
              'read' => 'Read',
              'write' => 'Edit files',
              'commit' => 'Save versions',
              'branch' => 'Branches and tags',
              'merge' => 'Merge',
              'manage' => 'Manage project',
          ]
          as $key => $label
      ): ?><label><input type="checkbox" name="<?= $key ?>" <?= $key === 'read'
    ? 'checked'
    : '' ?>><?= $label ?></label><?php endforeach; ?></div><div class="form-actions"><button type="submit" class="btn btn-primary">Save permissions</button><button type="button" class="btn btn-danger" data-repo-action="revoke">Revoke access</button></div></form><div id="repoGrants"></div></section>
      <section id="project-panel-settings" data-repo-panel="settings" role="tabpanel" aria-labelledby="project-tab-settings" hidden>
        <form id="repoSettingsForm"><label>Project name<input name="name" maxlength="100" required></label><label>Description<textarea name="description" rows="3" maxlength="4000"></textarea></label><p>Source folder: <code id="repoScope"></code></p><label>Independent approvals required before merge<input name="required_approvals" type="number" min="0" max="5" required aria-describedby="project-approval-hint"></label><p id="project-approval-hint" class="field-hint">Set at least 1 to require an independent review. A value of 0 permits merging without approval.</p><label class="repo-check"><input name="archived" type="checkbox">Archived (read-only)</label><button type="submit" class="btn btn-primary">Save settings</button></form>
        <hr><h3>Branch protection</h3><p>Protected branches accept changes through merges. The approval requirement above is a separate setting.</p><button type="button" class="btn btn-secondary" data-repo-action="protect">Change branch protection</button>
        <hr><details class="context-help"><summary>Project details</summary><code id="repoIdentity"></code></details>
        <div class="danger-zone account-section"><h3>Delete project</h3><p>Only archived projects can be deleted. Deletion permanently removes every version, workspace and access grant.</p><button type="button" class="btn btn-danger" data-repo-action="delete-repository">Delete archived project</button></div>
      </section>
    </div>
  </section>
</div>
<dialog id="repoCreateDialog" class="repo-dialog" aria-labelledby="repoCreateTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoCreateTitle">New project</h2><form id="repoCreateForm"><label>Name<input name="name" maxlength="100" required></label><label>Description<textarea name="description" rows="3" maxlength="4000"></textarea></label><label>Source folder<select name="scope_path"><option value="/">All files /</option><?php foreach (
    $folders
    as $folder
): ?><option value="<?= Security::e($folder['path']) ?>"><?= Security::e(
    $folder['path'],
) ?></option><?php endforeach; ?></select></label><p class="field-hint">This folder defines the project’s scope for agent access. Files are imported explicitly; they do not sync automatically.</p><div class="modal-actions"><button type="button" class="btn btn-secondary" data-repo-close>Cancel</button><button class="btn btn-primary" type="submit">Create project</button></div></form></dialog>
<dialog id="repoEditorDialog" class="repo-dialog repo-wide" aria-labelledby="repoEditorTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoEditorTitle">Project file</h2><form id="repoEditorForm"><label>File path<input name="path" maxlength="1024" required placeholder="src/main.php"></label><details><summary>File mode</summary><label>Stored file mode<select name="mode"><option value="100644">Regular file</option><option value="100755">Executable flag (metadata only)</option><option value="120000">Symbolic link target (stored text)</option></select></label></details><label>UTF-8 content<textarea name="content" rows="20" spellcheck="false"></textarea></label><p id="repoEditorHint" class="field-hint"></p><div class="modal-actions"><button type="button" class="btn btn-secondary" data-repo-close>Cancel</button><button class="btn btn-primary" type="submit">Save to workspace</button></div></form></dialog>
<dialog id="repoDiffDialog" class="repo-dialog repo-wide" aria-labelledby="repoDiffTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoDiffTitle">Compare changes</h2><div id="repoDiffContent"></div><div class="modal-actions"><button type="button" class="btn btn-secondary" data-repo-close>Close</button></div></dialog>
<dialog id="repoRequestDialog" class="repo-dialog repo-wide" aria-labelledby="repoRequestTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoRequestTitle">Change request</h2><div id="repoRequestDetail"></div><form id="repoReviewForm"><label>Review<select name="vote"><option value="comment">Comment</option><option value="approve">Approve</option><option value="changes">Request changes</option></select></label><label>Message<textarea name="body" rows="2" maxlength="4000"></textarea></label><button type="submit" class="btn btn-secondary">Save review</button></form><div class="repo-toolbar"><button type="button" class="btn btn-secondary" data-repo-action="refresh-request">Refresh versions</button><button type="button" class="btn btn-secondary" data-repo-action="preview-merge">Preview merge</button><button type="button" class="btn btn-primary" data-repo-action="merge">Merge reviewed versions</button><button type="button" class="btn btn-danger" data-repo-action="close-request">Close request</button><button type="button" class="btn btn-secondary" data-repo-close>Close dialog</button></div><section id="repoMergePlan" aria-label="Merge preview"></section><div id="repoMergeConflicts"></div></dialog>
<dialog id="repoReferenceDialog" class="repo-dialog" aria-labelledby="repoReferenceTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoReferenceTitle">New reference</h2><form id="repoReferenceForm"><input type="hidden" name="kind"><input type="hidden" name="commit_id"><p>Starting version: <code id="repoReferenceSource"></code></p><label>Name<input name="name" maxlength="100" required autocomplete="off" spellcheck="false"></label><p class="field-hint" id="repoReferenceHint"></p><div class="modal-actions"><button type="button" class="btn btn-secondary" data-repo-close>Cancel</button><button type="submit" class="btn btn-primary" id="repoReferenceSubmit">Create</button></div></form></dialog>
<dialog id="repoPathDialog" class="repo-dialog" aria-labelledby="repoPathTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoPathTitle">Project path</h2><form id="repoPathOperationForm"><input type="hidden" name="op"><input type="hidden" name="source"><p id="repoPathSource"></p><label>Destination path<input name="destination" maxlength="1024" required autocomplete="off" spellcheck="false"></label><p id="repoPathHint" class="field-hint"></p><div class="modal-actions"><button type="button" class="btn btn-secondary" data-repo-close>Cancel</button><button type="submit" class="btn btn-primary" id="repoPathSubmit">Save</button></div></form></dialog>
<dialog id="repoRebaseDialog" class="repo-dialog repo-wide" aria-labelledby="repoRebaseTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoRebaseTitle">Update workspace from branch</h2><p>Choose what to keep for each conflicting path. Cancelling leaves your workspace unchanged.</p><form id="repoRebaseForm"><div id="repoRebaseConflicts"></div><div class="modal-actions"><button type="button" class="btn btn-secondary" data-repo-close>Cancel</button><button type="submit" class="btn btn-primary">Apply resolutions</button></div></form></dialog>
<dialog id="repoDeleteDialog" class="repo-dialog" aria-labelledby="repoDeleteTitle"><button type="button" class="repo-dialog-close" data-repo-close aria-label="Close dialog">×</button><h2 id="repoDeleteTitle">Permanently delete project</h2><p>This removes every version, workspace and grant. This cannot be undone.</p><p>Type the exact project name: <strong id="repoDeleteName"></strong></p><form id="repoDeleteForm"><label>Project name<input name="confirm_name" maxlength="100" required autocomplete="off"></label><div class="modal-actions"><button type="button" class="btn btn-secondary" data-repo-close>Cancel</button><button type="submit" class="btn btn-danger">Delete project permanently</button></div></form></dialog>
<script nonce="<?= htmlspecialchars(
    csp_nonce(),
    ENT_QUOTES,
    'UTF-8',
) ?>">const REPO_BOOTSTRAP=<?= json_encode(
    $repositoryBootstrap,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE,
) ?>;</script>
