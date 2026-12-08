(() => {
    'use strict';
    const root = document.getElementById('repositoryApp');
    if (!root) return;
    const $ = (id) => document.getElementById(id),
        boot = REPO_BOOTSTRAP,
        rights = ['read', 'write', 'commit', 'branch', 'merge', 'manage'];
    const params = new URL(location.href).searchParams;
    const state = {
        repos: boot.repositories,
        repo: params.get('repo') || '',
        branch: params.get('branch') || 'main',
        commit: params.get('commit') || '',
        workspace: params.get('workspace') || '',
        view: params.get('repo_view') || 'files',
        prefix: params.get('prefix') || '',
        branches: [],
        tags: [],
        files: [],
        selected: new Set(),
        visibleFiles: [],
        commitId: null,
        fileVersion: null,
        selectionContext: '',
        past: [],
        future: [],
        expanded: new Set(['']),
        ws: null,
        request: null,
        editorVersion: null,
        editorOriginal: null,
        dirty: false,
    };
    let busy = false,
        archiveController = null,
        historyOffset = 0,
        historyStart = null;
    const draftFormIds = ['repoSettingsForm', 'repoGrantForm', 'repoCommitForm', 'repoRequestForm'];
    const hasInlineDrafts = () => draftFormIds.some((id) => $(id).dataset.dirty === 'true');
    function discardProjectDrafts() {
        if (!hasInlineDrafts()) return true;
        if (!confirm('Discard unsaved project form changes before switching projects?'))
            return false;
        for (const id of draftFormIds) {
            $(id).reset();
            $(id).dataset.dirty = 'false';
        }
        return true;
    }
    function el(tag, text, className) {
        const n = document.createElement(tag);
        if (text !== undefined && text !== null) n.textContent = String(text);
        if (className) n.className = className;
        return n;
    }
    function button(text, action, data = {}) {
        const b = el('button', text, 'btn btn-secondary');
        b.type = 'button';
        b.dataset.repoAction = action;
        Object.assign(b.dataset, data);
        return b;
    }
    function message(text, error = false) {
        const n = el('div', text, 'alert ' + (error ? 'alert-error' : 'alert-success'));
        n.role = error ? 'alert' : 'status';
        let host = $('repoFeedback');
        const dialog = document.querySelector('.repo-dialog[open]');
        if (dialog) {
            host = dialog.querySelector('.repo-dialog-feedback');
            if (!host) {
                host = el('div', null, 'repo-dialog-feedback');
                dialog.prepend(host);
            }
        }
        host.replaceChildren(n);
        n.tabIndex = -1;
        if (error) n.focus();
    }
    function syncURL() {
        const url = new URL(location.href);
        url.searchParams.set('tab', 'repositories');
        for (const key of ['repo', 'branch', 'workspace', 'commit', 'prefix']) {
            if (state[key]) url.searchParams.set(key, state[key]);
            else url.searchParams.delete(key);
        }
        url.searchParams.set('repo_view', state.view);
        history.replaceState(null, '', url);
    }
    async function api(name, args = {}) {
        const data = new FormData();
        data.set('csrf_token', CSRF_TOKEN);
        data.set('action', name);
        data.set('payload', JSON.stringify(args));
        const controller = new AbortController(),
            timer = setTimeout(() => controller.abort(), 1800000);
        try {
            const res = await fetch(API_URL, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                body: data,
                signal: controller.signal,
            });
            let out;
            try {
                out = await res.json();
            } catch (_) {
                throw Error(
                    'The server response was incomplete. Check the saved state before repeating a change.',
                );
            }
            if (!res.ok || !out.ok) throw Error(out.error || 'The action failed.');
            return out.result;
        } catch (e) {
            if (e.name === 'AbortError')
                throw Error('The request timed out. Check the saved state before trying again.');
            throw e;
        } finally {
            clearTimeout(timer);
        }
    }
    const args = (extra = {}) => ({ repo_id: state.repo, ...extra });
    const selection = () =>
        state.commit
            ? { commit_id: state.commit }
            : state.workspace
              ? { workspace_id: state.workspace }
              : { branch: state.branch };
    const current = () => state.repos.find((r) => r.id === state.repo);
    function open(id) {
        const d = $(id);
        if (typeof d.showModal === 'function') d.showModal();
        else d.setAttribute('open', '');
        (d.querySelector('input:not([type=hidden]),textarea,button') || d).focus();
    }
    function close(d) {
        if (busy && d.dataset.userClosing === 'true') return;
        if (
            d.id === 'repoEditorDialog' &&
            state.dirty &&
            !confirm('Discard unsaved editor changes?')
        )
            return;
        if (typeof d.close === 'function') d.close();
        else d.removeAttribute('open');
        if (d.id === 'repoEditorDialog') state.dirty = false;
    }
    document.querySelectorAll('[data-repo-close]').forEach((b) =>
        b.addEventListener('click', () => {
            if (!busy) close(b.closest('dialog'));
        }),
    );
    $('repoEditorDialog').addEventListener('cancel', (e) => {
        if (busy) {
            e.preventDefault();
            return;
        }
        if (state.dirty && !confirm('Discard unsaved editor changes?')) e.preventDefault();
        else state.dirty = false;
    });
    window.addEventListener('beforeunload', (e) => {
        if (state.dirty || busy || hasInlineDrafts()) {
            e.preventDefault();
            e.returnValue = '';
        }
    });
    async function run(fn) {
        if (busy) return;
        const previousFocus = document.activeElement;
        busy = true;
        root.setAttribute('aria-busy', 'true');
        const controls = [
            ...document.querySelectorAll(
                '#repositoryApp button:not(:disabled),#repositoryApp input:not(:disabled),#repositoryApp select:not(:disabled),#repositoryApp textarea:not(:disabled),.repo-dialog[open] button:not(:disabled),.repo-dialog[open] input:not(:disabled),.repo-dialog[open] textarea:not(:disabled),.repo-dialog[open] select:not(:disabled)',
            ),
        ];
        controls.filter((n) => n.id !== 'repoCancelDownload').forEach((n) => (n.disabled = true));
        try {
            await fn();
        } catch (e) {
            message(e.message, true);
        } finally {
            controls.forEach((n) => (n.disabled = false));
            busy = false;
            root.setAttribute('aria-busy', 'false');
            updateSelection();
            updateWriteState();
            if (
                document.activeElement === document.body &&
                previousFocus?.isConnected &&
                !previousFocus.disabled &&
                previousFocus.getClientRects().length
            )
                previousFocus.focus();
        }
    }
    function option(value, text, selected = false) {
        const o = el('option', text);
        o.value = value;
        o.selected = selected;
        return o;
    }
    function renderRepos() {
        $('repoProjectSelect').replaceChildren(
            option('', 'Choose a project'),
            ...state.repos.map((r) =>
                option(
                    r.id,
                    r.name + (Number(r.archived) ? ' · Archived' : ''),
                    r.id === state.repo,
                ),
            ),
        );
        $('repoWelcomeHint').textContent = state.repos.length
            ? 'Choose a project to browse its files and versions.'
            : 'Create your first project using New project.';
    }
    async function refreshRepos() {
        state.repos = (await api('repo_list')).repositories;
        renderRepos();
    }
    async function loadRepo() {
        if (!current()) {
            state.repo = '';
            state.workspace = '';
            state.commit = '';
            $('repoWelcome').hidden = false;
            $('repoDetail').hidden = true;
            renderRepos();
            syncURL();
            return;
        }
        $('repoWelcome').hidden = true;
        $('repoDetail').hidden = false;
        const r = current();
        $('repoName').textContent = r.name;
        $('repoDescription').textContent = r.description;
        $('repoIdentity').textContent = 'Project ID: ' + r.id;
        $('repoScope').textContent = r.scope_path;
        const refs = await api('repo_branches', args());
        state.branches = refs.branches;
        state.tags = refs.tags;
        if (!state.branches.some((b) => b.name === state.branch)) state.branch = 'main';
        $('repoBranch').replaceChildren(
            ...state.branches.map((b) => option(b.name, b.name, b.name === state.branch)),
        );
        for (const select of $('repoRequestForm').dataset.dirty === 'true'
            ? []
            : $('repoRequestForm').querySelectorAll('select'))
            select.replaceChildren(
                ...state.branches.map((b) =>
                    option(
                        b.name,
                        b.name,
                        b.name === (select.name === 'target' ? 'main' : state.branch),
                    ),
                ),
            );
        const list = (await api('repo_workspaces', args())).workspaces;
        state.ws = null;
        if (state.commit) state.workspace = '';
        if (state.workspace) {
            const w = list.find((w) => w.id === state.workspace && w.branch === state.branch);
            if (!w) state.workspace = '';
        }
        $('repoWorkspace').replaceChildren(
            option('', 'Saved version', !state.workspace),
            ...list
                .filter((w) => w.branch === state.branch)
                .map((w) =>
                    option(w.id, w.id.slice(0, 8) + ' · v' + w.version, w.id === state.workspace),
                ),
        );
        if (state.workspace)
            state.ws = await api('repo_status', args({ workspace_id: state.workspace }));
        const b = state.branches.find((b) => b.name === state.branch);
        const approvals = Number(r.required_approvals || 0);
        $('repoProtection').textContent = Number(b.protected)
            ? 'Protected · ' +
              (approvals
                  ? approvals +
                    ' independent ' +
                    (approvals === 1 ? 'approval' : 'approvals') +
                    ' required'
                  : 'no approval requirement')
            : 'Working branch';
        $('repoHead').textContent =
            'Version ' +
            b.head.slice(0, 12) +
            (state.ws ? ' · Workspace v' + state.ws.workspace_version : ' · saved version');
        $('repoHead').title = b.head;
        $('repoHistoricalContext').hidden = !state.commit;
        $('repoHistoricalVersion').textContent = state.commit;
        if (state.commit) {
            $('repoProtection').textContent = 'Historical version · read-only';
            $('repoHead').textContent = 'Viewing saved version ' + state.commit.slice(0, 12);
            $('repoHead').title = state.commit;
        }
        $('repoVaultLink').href =
            'dashboard.php?tab=files&folder=' + encodeURIComponent(r.scope_path);
        $('repoVaultLink').textContent = 'Files: ' + r.scope_path;
        const listing = await api('repo_files', args(selection()));
        state.files = listing.files;
        state.commitId = listing.commit_id;
        state.fileVersion = listing.workspace_version;
        const context = [state.repo, state.branch, state.workspace, state.commit].join('|');
        if (state.selectionContext !== context) {
            state.selected.clear();
            state.past = [];
            state.future = [];
            state.expanded = new Set(['']);
        }
        state.selectionContext = context;
        const present = new Set(state.files.map((f) => f.path));
        for (const path of state.selected) if (!present.has(path)) state.selected.delete(path);
        renderRepos();
        renderFiles();
        await showView(state.view);
        syncURL();
    }
    function filesForPath(path) {
        return state.files.filter((f) => f.path === path || f.path.startsWith(path + '/'));
    }
    function updateSelection() {
        for (const row of $('repoFiles').querySelectorAll('tr[data-repo-path]'))
            row.classList.toggle(
                'is-selected',
                filesForPath(row.dataset.repoPath).some((f) => state.selected.has(f.path)),
            );
        for (const name of ['back', 'forward', 'up']) {
            const b = root.querySelector('[data-repo-action="' + name + '"]');
            if (b)
                b.disabled =
                    busy ||
                    (name === 'back'
                        ? !state.past.length
                        : name === 'forward'
                          ? !state.future.length
                          : !state.prefix);
        }

        for (const input of document.querySelectorAll('[data-repo-select]')) {
            const files = filesForPath(input.dataset.repoSelect),
                count = files.filter((f) => state.selected.has(f.path)).length;
            input.checked = files.length > 0 && count === files.length;
            input.indeterminate = count > 0 && count < files.length;
        }
        const all = $('repoSelectVisible'),
            count = state.visibleFiles.filter((f) => state.selected.has(f.path)).length;
        all.checked = state.visibleFiles.length > 0 && count === state.visibleFiles.length;
        all.indeterminate = count > 0 && count < state.visibleFiles.length;
        all.disabled = busy || !state.visibleFiles.length;
        const outside = [...state.selected].filter(
                (p) => !state.visibleFiles.some((f) => f.path === p),
            ).length,
            total = state.files
                .filter((f) => state.selected.has(f.path))
                .reduce((n, f) => n + f.size, 0);
        $('repoSelectionCount').textContent =
            state.selected.size +
            ' of ' +
            state.files.length +
            ' files selected' +
            (outside ? ' · ' + outside + ' outside this view' : '') +
            ' · ' +
            formatBytes(total);
        $('repoSelectionPaths').replaceChildren(
            ...[...state.selected].sort().map((p) => el('li', p)),
        );
        $('repoSelectionDetails').hidden = !state.selected.size;
        for (const b of document.querySelectorAll(
            '[data-repo-action="archive-selection"],[data-repo-action="clear-selection"]',
        ))
            b.disabled = busy || !state.selected.size;
        if ($('repoSelectionBar')) $('repoSelectionBar').hidden = !state.selected.size;
        if (state.inspectedPath) inspect(state.inspectedPath);
    }
    function formatBytes(bytes) {
        return bytes < 1024
            ? bytes + ' B'
            : bytes < 1048576
              ? (bytes / 1024).toFixed(1) + ' KiB'
              : (bytes / 1048576).toFixed(1) + ' MiB';
    }
    function updateWriteState() {
        const b = state.branches.find((b) => b.name === state.branch),
            locked = !!state.commit || !!Number(current()?.archived) || !!Number(b?.protected);
        const hint = $('repoWorkHint');
        if (hint)
            hint.textContent = state.commit
                ? 'Historical version. Return to the branch or create a working branch from this version.'
                : Number(current()?.archived)
                  ? 'Archived project. Files are read-only.'
                  : Number(b?.protected)
                    ? 'Protected branch. Create a working branch to edit files.'
                    : state.workspace
                      ? 'Edits are staged in your workspace. Save a version to add them to history.'
                      : 'Working branch. Editing opens your own workspace.';
        for (const action of [
            'new-file',
            'new-folder',
            'import',
            'checkout',
            'move',
            'copy',
            'delete',
            'restore',
        ]) {
            for (const n of root.querySelectorAll('[data-repo-action="' + action + '"]')) {
                n.disabled = busy || locked;
                n.title = locked ? 'Create a working branch first.' : '';
            }
        }
        $('repoUpload').disabled = busy || locked;
        if ($('repoUploadBtn')) $('repoUploadBtn').disabled = busy || locked;
        for (const action of ['diff', 'rebase', 'discard']) {
            const control = root.querySelector('[data-repo-action="' + action + '"]');
            if (control) {
                control.disabled = busy || !state.workspace;
                control.title = state.workspace ? '' : 'Open a workspace first.';
            }
        }
        $('repoWorkspace').disabled = busy || !!state.commit;
        const checkout = root.querySelector('[data-repo-action="checkout"]');
        if (checkout && state.workspace) {
            checkout.disabled = true;
            checkout.textContent = 'Workspace open';
        } else if (checkout) checkout.textContent = 'Start editing';
        const mergeButton = document.querySelector('[data-repo-action="merge"]');
        if (mergeButton)
            mergeButton.disabled =
                busy ||
                !state.request ||
                state.request.status !== 'open' ||
                state.requestOutdated ||
                !state.mergePreview ||
                !!Number(current()?.archived);
        for (const name of ['preview-merge', 'refresh-request', 'close-request']) {
            const control = document.querySelector('[data-repo-action="' + name + '"]');
            if (control)
                control.disabled = busy || !state.request || state.request.status !== 'open';
        }
        for (const control of $('repoReviewForm').querySelectorAll('input,select,textarea,button'))
            control.disabled = busy || !!state.requestOutdated;
        for (const branchButton of root.querySelectorAll(
            '[data-repo-action="branch"],[data-repo-action="tag"]',
        ))
            branchButton.disabled = busy || !!Number(current()?.archived);
        const save = $('repoEditorForm').querySelector('[type=submit]');
        save.disabled = busy || locked;
        const protect = root.querySelector('[data-repo-action="protect"]');
        if (protect)
            protect.textContent = Number(b?.protected)
                ? 'Remove branch protection'
                : 'Protect this branch';
    }
    function checkboxCell(path) {
        const cell = el('td'),
            input = el('input');
        input.type = 'checkbox';
        input.dataset.repoSelect = path;
        input.setAttribute('aria-label', 'Select ' + path);
        cell.append(input);
        return cell;
    }
    function renderFiles() {
        $('repoLocation').value = '/' + state.prefix;
        if (window.BubuFileBrowser) {
            const paths = new Set(['']);
            for (const f of state.files) {
                const parts = f.path.split('/');
                parts.pop();
                while (parts.length) {
                    paths.add(parts.join('/'));
                    parts.pop();
                }
            }
            const nodes = [...paths].map((path) => ({
                path,
                parent:
                    path === ''
                        ? null
                        : path.includes('/')
                          ? path.slice(0, path.lastIndexOf('/'))
                          : '',
                label: path ? path.split('/').at(-1) : 'All project files',
            }));
            window.BubuFileBrowser.tree(
                $('repoFolderTree'),
                nodes,
                state.prefix,
                (path) => run(() => navigate(path)),
                state.expanded,
            );
        }

        const crumbs = $('repoBreadcrumbs');
        crumbs.replaceChildren(button('/', 'path', { path: '' }));
        let path = '';
        for (const part of state.prefix.split('/').filter(Boolean)) {
            path = path ? path + '/' + part : part;
            crumbs.append(el('span', '/'), button(part, 'path', { path }));
        }
        const body = $('repoFiles');
        body.replaceChildren();
        const search = $('repoFileSearch').value.toLocaleLowerCase('en-US'),
            folders = new Set();
        let shown = 0;
        state.visibleFiles = state.files.filter(
            (f) =>
                (!state.prefix || f.path.startsWith(state.prefix + '/')) &&
                (!search || f.path.toLocaleLowerCase('en-US').includes(search)),
        );
        const sort = $('repoSort').value,
            ordered = [...state.files].sort(
                (a, b) =>
                    (sort === 'size'
                        ? b.size - a.size
                        : sort === 'type'
                          ? a.path.split('.').at(-1).localeCompare(b.path.split('.').at(-1))
                          : 0) || a.path.localeCompare(b.path, 'en', { numeric: true }),
            );
        for (const f of ordered) {
            if (search && !f.path.toLocaleLowerCase('en-US').includes(search)) continue;
            if (state.prefix && !f.path.startsWith(state.prefix + '/')) continue;
            const rest = state.prefix ? f.path.slice(state.prefix.length + 1) : f.path;
            if (!search && rest.includes('/')) {
                const first = rest.split('/')[0];
                folders.add(state.prefix ? state.prefix + '/' + first : first);
                continue;
            }
            const tr = el('tr'),
                name = el('td'),
                size = el('td', f.size + ' B'),
                mode = el('td', f.mode),
                actions = el('td', null, 'actions');
            name.append(button(search ? f.path : rest, 'edit', { path: f.path }));
            const menu = el('details', null, 'file-more'),
                summary = el('summary', '•••'),
                menuActions = el('div', null, 'file-more-actions');
            summary.setAttribute('aria-label', 'Actions for ' + f.path);
            menuActions.append(
                button('Open', 'edit', { path: f.path }),
                button('Download', 'download', { path: f.path }),
                button('Move', 'move', { path: f.path }),
                button('Copy', 'copy', { path: f.path }),
                button('Delete', 'delete', { path: f.path }),
            );
            menu.append(summary, menuActions);
            actions.append(menu);
            tr.dataset.repoPath = f.path;
            tr.tabIndex = 0;
            tr.append(checkboxCell(f.path), name, size, mode, actions);
            body.append(tr);
            shown++;
        }
        for (const folder of [...folders].sort().reverse()) {
            const tr = el('tr'),
                td = el('td'),
                actions = el('td', null, 'actions');
            td.append(button('📁 ' + folder.split('/').at(-1), 'path', { path: folder }));
            const menu = el('details', null, 'file-more'),
                summary = el('summary', '•••'),
                menuActions = el('div', null, 'file-more-actions');
            summary.setAttribute('aria-label', 'Actions for ' + folder);
            menuActions.append(
                button('Move', 'move', { path: folder }),
                button('Copy', 'copy', { path: folder }),
                button('Delete', 'delete', { path: folder, folder: 'true' }),
            );
            menu.append(summary, menuActions);
            actions.append(menu);
            tr.dataset.repoPath = folder;
            tr.tabIndex = 0;
            tr.append(
                checkboxCell(folder),
                td,
                el('td', filesForPath(folder).length + ' files'),
                el('td', '—'),
                actions,
            );
            body.prepend(tr);
        }
        if (!shown && !folders.size) {
            const tr = el('tr'),
                td = el('td', search ? 'No matching files.' : 'This project folder is empty.');
            td.colSpan = 5;
            tr.append(td);
            body.append(tr);
        }
        updateSelection();
    }
    function renderDiff(host, changes) {
        host.replaceChildren();
        if (!changes.length) {
            host.append(el('p', 'No changes.'));
            return;
        }
        for (const c of changes) {
            const box = el('article', null, 'repo-diff-item');
            box.append(el('h3', c.status + ' · ' + c.path));
            if (c.binary) box.append(el('p', 'Binary file. Compare the object hashes below.'));
            else {
                const before = (c.old_text ?? '').split('\n'),
                    after = (c.new_text ?? '').split('\n');
                let first = 0,
                    lastOld = before.length,
                    lastNew = after.length;
                while (first < lastOld && first < lastNew && before[first] === after[first])
                    first++;
                while (
                    lastOld > first &&
                    lastNew > first &&
                    before[lastOld - 1] === after[lastNew - 1]
                ) {
                    lastOld--;
                    lastNew--;
                }
                box.append(
                    el(
                        'p',
                        lastOld -
                            first +
                            ' removed, ' +
                            (lastNew - first) +
                            ' added lines in the changed section.',
                    ),
                );
                const diff = el('pre', null, 'line-diff');
                let shown = 0;
                for (const [lines, end, kind] of [
                    [before, lastOld, 'removed'],
                    [after, lastNew, 'added'],
                ])
                    for (let i = first; i < end && shown < 800; i++, shown++)
                        diff.append(
                            el(
                                'span',
                                (kind === 'added' ? '+ ' : '− ') + (i + 1) + ': ' + lines[i] + '\n',
                                kind,
                            ),
                        );
                box.append(diff);
                if (lastOld - first + lastNew - first > 800)
                    box.append(
                        el(
                            'p',
                            'The line summary is limited to 800 lines. Available before and after previews are below.',
                        ),
                    );
                const raw = el('details'),
                    summary = el('summary', 'Before, after and technical details'),
                    columns = el('div', null, 'repo-diff-columns');
                raw.append(summary);
                for (const [key, label] of [
                    ['old', 'Before'],
                    ['new', 'After'],
                ]) {
                    const panel = el('div');
                    panel.append(
                        el('strong', label),
                        el('pre', c[key + '_text'] ?? 'No preview included.'),
                    );
                    if (c[key + '_truncated'])
                        panel.append(
                            el(
                                'p',
                                'The preview is truncated. Download the original for the full content.',
                            ),
                        );
                    columns.append(panel);
                }
                raw.append(columns);
                box.append(raw);
            }
            box.append(
                el(
                    'small',
                    'Before: ' + (c.before?.hash || '—') + ' · After: ' + (c.after?.hash || '—'),
                ),
            );
            host.append(box);
        }
    }
    async function loadHistory(append = false) {
        if (!append) {
            historyOffset = 0;
            historyStart = state.branches.find((b) => b.name === state.branch)?.head;
            $('repoHistory').replaceChildren();
        }
        const log = await api(
            'repo_log',
            args({ commit_id: historyStart, limit: 50, offset: historyOffset }),
        );
        for (const c of log.commits) {
            const item = el('article', null, 'repo-history-item');
            item.append(
                el('h3', c.message),
                el(
                    'p',
                    actorLabel(c.actor) +
                        ' · ' +
                        new Date(c.created * 1000).toLocaleString('en-US'),
                ),
                el('small', 'Supplied author: ' + c.author_name),
                el('code', c.id),
                el('p', 'Parents: ' + (c.parents.join(', ') || 'Initial version')),
                button('Browse version', 'browse-version', { commit: c.id }),
                button('Compare with branch', 'compare', { commit: c.id }),
                button('New branch here', 'branch', { commit: c.id }),
                button('Tag this version', 'tag', { commit: c.id }),
                button('Restore into workspace', 'restore', { commit: c.id }),
            );
            $('repoHistory').append(item);
        }
        historyOffset = log.next_offset ?? historyOffset + log.commits.length;
        $('repoHistoryMore').hidden = !log.has_more;
    }

    async function showView(view) {
        const allowed = ['files', 'changes', 'history', 'requests', 'access', 'settings'];
        state.view = allowed.includes(view) ? view : 'files';
        document
            .querySelectorAll('[data-repo-panel]')
            .forEach((p) => (p.hidden = p.dataset.repoPanel !== state.view));
        document.querySelectorAll('[data-repo-view]').forEach((b) => {
            const active = b.dataset.repoView === state.view;
            b.setAttribute('aria-selected', String(active));
            b.tabIndex = active ? 0 : -1;
        });
        syncURL();
        if (state.view === 'changes') {
            const host = $('repoWorkspaceStatus');
            host.replaceChildren();
            $('repoCommitForm').hidden = !state.ws;
            if (!state.ws) {
                host.append(
                    el('p', 'Start editing a working branch to see your pending changes here.'),
                );
                $('repoChanges').replaceChildren();
                return;
            }
            host.append(el('p', 'Based on ' + state.ws.base_head));
            if (state.ws.base_head !== state.ws.current_head)
                host.append(
                    el(
                        'p',
                        'This branch has newer changes. Update your workspace before saving a version.',
                        'alert alert-error',
                    ),
                );
            $('repoChanges').replaceChildren(
                ...state.ws.changes.map((c) => el('p', c.status + ' · ' + c.path)),
            );
        }
        if (state.view === 'history') {
            await loadHistory();
            $('repoTags').replaceChildren(
                el(
                    'p',
                    'Tags: ' +
                        (state.tags
                            .map((t) => t.name + ' → ' + t.commit_id.slice(0, 10))
                            .join(' · ') || 'No tags'),
                ),
            );
        }
        if (state.view === 'requests') {
            const list = (await api('repo_requests', args())).requests;
            $('repoRequests').replaceChildren();
            for (const r of list) {
                const item = el('article', null, 'repo-history-item');
                item.append(
                    button(r.title + ' · ' + r.status, 'request', { id: r.id }),
                    el('p', r.source + ' → ' + r.target),
                );
                $('repoRequests').append(item);
            }
            if (!list.length) $('repoRequests').append(el('p', 'No change requests yet.'));
        }
        if (state.view === 'access') {
            const grants = (await api('repo_grants', args())).grants;
            const select = $('repoGrantForm').elements.agent_id,
                old = select.value || params.get('agent') || '';
            select.replaceChildren(
                ...boot.agents.map((a) => option(a.id, a.name + ' · ' + a.folder, a.id === old)),
            );
            $('repoGrants').replaceChildren();
            for (const g of grants)
                $('repoGrants').append(
                    el(
                        'p',
                        g.name +
                            ': ' +
                            (rights.filter((k) => Number(g['can_' + k])).join(', ') || 'No access'),
                    ),
                );
            if (!grants.length)
                $('repoGrants').append(el('p', 'No agents currently have project access.'));
            if ($('repoGrantForm').dataset.dirty !== 'true') selectGrant(grants);
        }
        if (state.view === 'settings') {
            const f = $('repoSettingsForm'),
                r = current();
            if (f.dataset.dirty === 'true') return;
            f.elements.name.value = r.name;
            f.elements.description.value = r.description;
            f.elements.required_approvals.value = r.required_approvals;
            f.elements.archived.checked = !!Number(r.archived);
        }
    }
    function selectGrant(grants) {
        const f = $('repoGrantForm'),
            g = grants.find((g) => g.agent_id === f.elements.agent_id.value);
        for (const k of rights) f.elements[k].checked = g ? !!Number(g['can_' + k]) : k === 'read';
        f.dataset.grants = JSON.stringify(grants);
        f.dataset.agent = f.elements.agent_id.value;
    }
    function referenceDialog(kind, commit) {
        const form = $('repoReferenceForm');
        form.reset();
        form.elements.kind.value = kind;
        form.elements.commit_id.value = commit;
        $('repoReferenceTitle').textContent = kind === 'branch' ? 'New working branch' : 'New tag';
        $('repoReferenceSource').textContent = commit;
        $('repoReferenceHint').textContent =
            kind === 'branch'
                ? 'The new branch starts from this saved version. Your current workspace is kept.'
                : 'A tag is an immutable name for this saved version.';
        $('repoReferenceSubmit').textContent = kind === 'branch' ? 'Create branch' : 'Create tag';
        open('repoReferenceDialog');
    }
    async function pathDialog(op, path = '') {
        const workspace = await ensureWorkspace(),
            form = $('repoPathOperationForm');
        form.reset();
        form.elements.op.value = op;
        form.elements.source.value = path;
        form.elements.destination.value =
            op === 'new-folder'
                ? state.prefix
                    ? state.prefix + '/'
                    : ''
                : op === 'copy'
                  ? path + '-copy'
                  : path;
        state.pathVersion = workspace.workspace_version;
        $('repoPathTitle').textContent =
            op === 'new-folder'
                ? 'New folder'
                : op === 'copy'
                  ? 'Copy project path'
                  : 'Move project path';
        $('repoPathSource').textContent = path
            ? 'Current path: ' + path
            : 'Create a folder in this workspace.';
        $('repoPathHint').textContent =
            op === 'new-folder'
                ? 'An empty .gitkeep file keeps the folder in version history.'
                : 'Use a project-relative path. Existing destinations will not be overwritten.';
        $('repoPathSubmit').textContent =
            op === 'new-folder' ? 'Create folder' : op === 'copy' ? 'Copy' : 'Move';
        open('repoPathDialog');
    }
    function actorLabel(actor) {
        if (actor === 'customer:' + VAULT_CUSTOMER) return 'Account owner';
        if (actor?.startsWith('agent:')) {
            const agent = boot.agents.find((a) => a.id === actor.slice(6));
            return agent ? agent.name + ' (agent)' : 'Former agent · ' + actor.slice(6, 14);
        }
        return actor || 'Unknown identity';
    }
    async function ensureWorkspace() {
        if (!current()) throw Error('Choose a project first.');
        if (state.commit)
            throw Error(
                'Historical versions are read-only. Return to the branch or create a working branch.',
            );
        if (Number(current().archived)) throw Error('This project is archived.');
        const b = state.branches.find((b) => b.name === state.branch);
        if (Number(b.protected))
            throw Error('This branch is protected. Create a working branch first.');
        if (!state.workspace) {
            const w = await api('repo_checkout', args({ branch: state.branch }));
            state.workspace = w.workspace_id;
            await loadRepo();
        }
        if (!state.ws) throw Error('The workspace is unavailable.');
        return state.ws;
    }
    async function apply(changes, expected) {
        const w = await ensureWorkspace();
        await api(
            'repo_apply_changes',
            args({
                workspace_id: state.workspace,
                expected_version: expected ?? w.workspace_version,
                changes,
            }),
        );
        await loadRepo();
        message('Change staged in your workspace. Save a version to add it to history.');
    }
    async function edit(path = '') {
        const f = $('repoEditorForm');
        f.reset();
        state.editorOriginal = null;
        state.editorVersion = state.ws?.workspace_version ?? null;
        f.elements.path.value = path || (state.prefix ? state.prefix + '/' : '') + '';
        f.elements.path.readOnly = !!path;
        const locked =
            !!state.commit ||
            !!Number(current()?.archived) ||
            !!Number(state.branches.find((b) => b.name === state.branch)?.protected);
        f.elements.content.readOnly = locked;
        f.querySelector('[type=submit]').disabled = locked;
        if (path) {
            const entry = state.files.find((f) => f.path === path),
                ext = path.split('.').at(-1).toLowerCase();
            if (
                entry &&
                (entry.size > 1048576 ||
                    [
                        'png',
                        'jpg',
                        'jpeg',
                        'gif',
                        'webp',
                        'avif',
                        'pdf',
                        'zip',
                        'tar',
                        'gz',
                        'xlsx',
                        'docx',
                        'bin',
                        'mp4',
                        'mp3',
                    ].includes(ext))
            ) {
                const link = await api('repo_download', args({ ...selection(), path }));
                download(link.url);
                message('This file cannot be shown in the text editor. Download started.');
                return;
            }
            const file = await api('repo_read_file', args({ ...selection(), path }));
            f.elements.content.value = file.content;
            f.elements.mode.value = file.mode;
            state.editorOriginal = path;
            state.editorVersion = file.workspace_version;
        }
        $('repoEditorTitle').textContent = path || 'New project file';
        $('repoEditorHint').textContent = locked
            ? 'Read-only version. Create a working branch to edit this file.'
            : state.workspace
              ? 'Edits are staged in your own workspace before you save a version.'
              : 'Saving opens your own workspace on this working branch.';
        state.dirty = false;
        open('repoEditorDialog');
    }
    async function showRequest(id) {
        const data = await api('repo_request_get', args({ request_id: id }));
        state.request = data.request;
        state.requestOutdated = data.outdated;
        state.mergePreview = null;
        const host = $('repoRequestDetail');
        host.replaceChildren(
            el(
                'p',
                data.request.source + ' → ' + data.request.target + ' · ' + data.request.status,
            ),
            el('p', 'Opened by ' + actorLabel(data.request.author)),
            el('p', data.request.body),
        );
        if (data.outdated)
            host.append(
                el(
                    'p',
                    'This request is out of date. Refresh it and review the current changes.',
                    'alert alert-error',
                ),
            );
        host.append(
            el(
                'p',
                'Required independent approvals: ' +
                    Number(current().required_approvals || 0) +
                    '. The server checks current reviewer access and approvals when merging.',
            ),
        );
        const versionDetails = el('details');
        versionDetails.append(
            el('summary', 'Pinned versions'),
            el(
                'code',
                'Source ' + data.request.source_head + ' · Target ' + data.request.target_head,
            ),
        );
        host.append(versionDetails);
        const diff = el('div');
        renderDiff(diff, data.changes);
        host.append(diff);
        for (const review of data.reviews) {
            const currentHeads =
                review.source_head === data.request.source_head &&
                review.target_head === data.request.target_head;
            host.append(
                el(
                    'p',
                    actorLabel(review.actor) +
                        ' · ' +
                        review.vote +
                        ' · ' +
                        (currentHeads ? 'Pinned versions' : 'Earlier versions') +
                        ' · ' +
                        review.body,
                ),
            );
        }
        $('repoRequestTitle').textContent = data.request.title;
        $('repoMergeConflicts').replaceChildren();
        $('repoMergePlan').replaceChildren();
        $('repoReviewForm').hidden = data.request.status !== 'open';
        for (const input of $('repoReviewForm').querySelectorAll('input,textarea,select,button'))
            input.disabled = data.outdated;
        if (!$('repoRequestDialog').open) open('repoRequestDialog');
        if (data.request.status !== 'open') {
            $('repoMergePlan').append(el('p', 'This request is ' + data.request.status + '.'));
            return;
        }
        if (data.outdated) return;
        const plan = await api('repo_merge_preview', args({ request_id: id }));
        state.mergePreview = plan;
        $('repoMergePlan').append(
            el('h3', 'Merge preview'),
            el(
                'p',
                plan.conflicts.length
                    ? 'Resolve ' + plan.conflicts.length + ' conflicting paths before merging.'
                    : 'No file conflicts in these pinned versions. Approval requirements still apply.',
            ),
            el('small', 'Common ancestor: ' + plan.base),
        );
        if (plan.conflicts.length)
            conflictChoices(
                $('repoMergeConflicts'),
                plan.conflicts,
                'Source branch',
                'Target branch',
                {
                    source: { commit_id: plan.source_head },
                    target: { commit_id: plan.target_head },
                },
            );
    }
    function conflictChoices(
        host,
        conflicts,
        labelSource = 'Source',
        labelTarget = 'Target',
        context = null,
    ) {
        host.replaceChildren(el('h3', 'Resolve each conflict'));
        for (const conflict of conflicts) {
            const card = el('section', null, 'repo-history-item'),
                label = el('label', conflict.path),
                select = el('select');
            select.dataset.conflictPath = conflict.path;
            select.required = true;
            select.append(
                option('', 'Choose a resolution'),
                option('source', labelSource),
                option('target', labelTarget),
                option('delete', 'Delete file'),
            );
            label.append(select);
            card.append(label);
            if (conflict.structural)
                card.append(
                    el('p', 'File/folder conflict. Resolve the related paths consistently.'),
                );
            if (context) {
                const details = el('details'),
                    load = el('button', 'Load version previews', 'btn btn-secondary'),
                    preview = el('div', null, 'repo-diff-columns');
                load.type = 'button';
                details.append(el('summary', 'Compare the conflicting versions'), load, preview);
                load.addEventListener('click', () =>
                    run(async () => {
                        preview.replaceChildren();
                        for (const [side, title] of [
                            ['source', labelSource],
                            ['target', labelTarget],
                        ]) {
                            const panel = el('div');
                            panel.append(el('h4', title));
                            preview.append(panel);
                            if (!conflict[side]) {
                                panel.append(el('p', 'Not present in this version.'));
                                continue;
                            }
                            panel.append(el('small', 'SHA-256: ' + conflict[side].hash));
                            try {
                                const file = await api(
                                    'repo_read_file',
                                    args({ ...context[side], path: conflict.path }),
                                );
                                panel.append(el('pre', file.content));
                            } catch (error) {
                                panel.append(el('p', error.message));
                                const downloadButton = el(
                                    'button',
                                    'Download this version',
                                    'btn btn-secondary',
                                );
                                downloadButton.type = 'button';
                                downloadButton.addEventListener('click', () =>
                                    run(async () => {
                                        const file = await api(
                                            'repo_download',
                                            args({ ...context[side], path: conflict.path }),
                                        );
                                        download(file.url);
                                    }),
                                );
                                panel.append(downloadButton);
                            }
                        }
                    }),
                );
                card.append(details);
            }
            host.append(card);
        }
        host.append(
            el(
                'p',
                'Choosing a version does not modify data until you apply the resolutions. To combine both versions, edit the working branch, save a version and refresh the request.',
            ),
        );
    }
    function getResolutions(host) {
        const out = Object.create(null);
        for (const select of host.querySelectorAll('[data-conflict-path]')) {
            if (!select.value) throw Error('Choose a resolution for every conflict.');
            out[select.dataset.conflictPath] = select.value;
        }
        return out;
    }
    function download(url, filename = '') {
        const a = el('a');
        a.href = url;
        a.rel = 'noopener';
        if (filename) a.download = filename;
        document.body.append(a);
        a.click();
        a.remove();
    }
    async function archive(all) {
        if (!state.commitId) throw Error('Refresh the file list first.');
        const format = $('repoArchiveFormat').value,
            payload = args({
                format,
                ...(state.workspace
                    ? { workspace_id: state.workspace, expected_version: state.fileVersion }
                    : { commit_id: state.commitId }),
                ...(all ? { all: true } : { paths: [...state.selected] }),
            });
        if (!all && !state.selected.size) throw Error('Select files or folders first.');
        const selectedFiles = all
            ? state.files
            : state.files.filter((f) => state.selected.has(f.path));
        message(
            'Preparing archive: ' +
                selectedFiles.length +
                ' files · ' +
                formatBytes(selectedFiles.reduce((n, f) => n + f.size, 0)) +
                ' …',
        );
        $('repoCancelDownload').hidden = false;
        $('repoCancelDownload').disabled = false;
        const data = new FormData();
        data.set('csrf_token', CSRF_TOKEN);
        data.set('payload', JSON.stringify(payload));
        const controller = new AbortController(),
            timer = setTimeout(() => controller.abort(), 180000);
        archiveController = controller;
        try {
            const response = await fetch('repository-archive.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: format === 'zip' ? 'application/zip' : 'application/x-tar' },
                body: data,
                signal: controller.signal,
            });
            if (!response.ok) {
                let error;
                try {
                    error = (await response.json()).error;
                } catch (_) {}
                throw Error(error || 'The archive could not be created.');
            }
            if (
                !(response.headers.get('Content-Type') || '').startsWith(
                    format === 'zip' ? 'application/zip' : 'application/x-tar',
                )
            )
                throw Error('Unexpected server response. Sign in again and refresh the file list.');
            const blob = await window.BubuFileBrowser.readArchive(response);
            const url = URL.createObjectURL(blob);
            download(url, 'repository-' + (all ? 'all' : 'selection') + '.' + format);
            setTimeout(() => URL.revokeObjectURL(url), 60000);
            message(
                'Archive with ' +
                    response.headers.get('X-Archive-Files') +
                    ' files ready. Check your browser for the saved file.',
            );
        } catch (e) {
            if (e.name === 'AbortError')
                throw Error('Download cancelled or timed out. Your selection is unchanged.');
            throw e;
        } finally {
            clearTimeout(timer);
            archiveController = null;
            $('repoCancelDownload').hidden = true;
        }
    }
    function navigate(path, record = true) {
        path = path.replace(/^\/+|\/+$/g, '');
        if (path && !state.files.some((f) => f.path.startsWith(path + '/')))
            throw Error('This folder does not exist in the selected version.');
        if (path !== state.prefix && record) {
            state.past.push(state.prefix);
            state.future = [];
        }
        state.prefix = path;
        renderFiles();
        syncURL();
    }
    function inspect(path) {
        state.inspectedPath = path;
        const file = state.files.find((f) => f.path === path),
            host = $('repoInspectorContent');
        host.replaceChildren(
            el('h3', path.split('/').at(-1)),
            el('p', file ? 'File' : 'Folder'),
            el('code', '/' + path),
        );
        if (state.selected.size > 1) {
            host.append(
                el(
                    'p',
                    state.selected.size +
                        ' files selected. Review their full paths in the selection summary.',
                ),
            );
        }
        if (file) {
            const list = el('dl');
            for (const [label, value] of [
                ['Size', file.size + ' Bytes'],
                ['File mode', file.mode],
                ['SHA-256', file.hash],
            ])
                list.append(el('dt', label), el('dd', value));
            host.append(list, button('Open', 'edit', { path }));
        } else host.append(el('p', filesForPath(path).length + ' files in this folder'));
    }
    $('repoCancelDownload').addEventListener('click', () => archiveController?.abort());
    const actions = {
        details: async (b) => {
            const panel = $('repoInspector');
            panel.hidden = !panel.hidden;
            b.setAttribute('aria-expanded', String(!panel.hidden));
        },
        'history-more': async () => loadHistory(true),
        'refresh-workspace': async () => loadRepo(),
        'browse-version': async (b) => {
            state.commit = b.dataset.commit;
            state.workspace = '';
            state.prefix = '';
            state.view = 'files';
            await loadRepo();
        },
        'return-to-branch': async () => {
            state.commit = '';
            state.workspace = '';
            state.prefix = '';
            await loadRepo();
        },
        'preview-merge': async () => showRequest(state.request.id),
        back: async () => {
            if (state.past.length) {
                state.future.push(state.prefix);
                navigate(state.past.pop(), false);
            }
        },
        forward: async () => {
            if (state.future.length) {
                state.past.push(state.prefix);
                navigate(state.future.pop(), false);
            }
        },
        up: async () =>
            navigate(
                state.prefix.includes('/')
                    ? state.prefix.slice(0, state.prefix.lastIndexOf('/'))
                    : '',
            ),
        'select-all': async () => {
            for (const f of state.files) state.selected.add(f.path);
            updateSelection();
        },
        'clear-selection': async () => {
            state.selected.clear();
            updateSelection();
        },
        'archive-selection': async () => archive(false),
        'archive-all': async () => archive(true),
        create: async () => open('repoCreateDialog'),
        select: async (b) => {
            if (b.dataset.id !== state.repo && !discardProjectDrafts()) {
                $('repoProjectSelect').value = state.repo;
                return;
            }
            state.commit = '';
            state.repo = b.dataset.id;
            state.branch = 'main';
            state.workspace = '';
            state.prefix = '';
            await loadRepo();
        },
        path: async (b) => navigate(b.dataset.path),
        branch: async (b) =>
            referenceDialog(
                'branch',
                b?.dataset.commit ||
                    state.commit ||
                    state.branches.find((x) => x.name === state.branch).head,
            ),
        checkout: async () => {
            await ensureWorkspace();
            message('Workspace opened.');
        },
        'new-file': async () => {
            await ensureWorkspace();
            await edit();
        },
        'new-folder': async () => pathDialog('new-folder'),
        edit: async (b) => edit(b.dataset.path),
        download: async (b) => {
            const out = await api('repo_download', args({ ...selection(), path: b.dataset.path }));
            download(out.url);
        },
        move: async (b) => pathDialog('move', b.dataset.path),
        copy: async (b) => pathDialog('copy', b.dataset.path),
        delete: async (b) => {
            if (
                !confirm(
                    '„' +
                        b.dataset.path +
                        '“' +
                        (b.dataset.folder ? ' and all files inside it' : '') +
                        ' from your workspace?',
                )
            )
                return;
            await apply([{ op: 'delete', path: b.dataset.path, recursive: !!b.dataset.folder }]);
        },
        diff: async () => {
            if (!state.workspace) throw Error('Open a workspace first.');
            const d = await api('repo_diff', args({ workspace_id: state.workspace }));
            renderDiff($('repoDiffContent'), d.changes);
            open('repoDiffDialog');
        },
        compare: async (b) => {
            const head = state.branches.find((x) => x.name === state.branch).head;
            const d = await api(
                'repo_diff',
                args({ from_commit: b.dataset.commit, to_commit: head }),
            );
            renderDiff($('repoDiffContent'), d.changes);
            open('repoDiffDialog');
        },
        restore: async (b) => {
            if (
                !confirm(
                    'Restore this earlier version into your workspace? It will replace your current pending changes.',
                )
            )
                return;
            const w = await ensureWorkspace();
            await api(
                'repo_restore',
                args({
                    workspace_id: state.workspace,
                    expected_version: w.workspace_version,
                    commit_id: b.dataset.commit,
                }),
            );
            await loadRepo();
            message('Earlier version staged. Save it as a new version to add it to history.');
        },
        tag: async (b) =>
            referenceDialog(
                'tag',
                b?.dataset.commit ||
                    state.commit ||
                    state.branches.find((x) => x.name === state.branch).head,
            ),
        discard: async () => {
            if (!state.ws) throw Error('Choose a workspace first.');
            if (!confirm('Discard this workspace and all its pending changes?')) return;
            await api(
                'repo_workspace_discard',
                args({
                    workspace_id: state.workspace,
                    expected_version: state.ws.workspace_version,
                }),
            );
            state.workspace = '';
            await loadRepo();
            message('Workspace discarded.');
        },
        rebase: async () => {
            if (!state.ws) throw Error('Choose a workspace first.');
            const latest = await api('repo_status', args({ workspace_id: state.workspace }));
            if (latest.workspace_version !== state.ws.workspace_version)
                throw Error('This workspace changed in another view. Refresh it before updating.');
            state.rebaseArgs = {
                workspace_id: state.workspace,
                expected_version: state.ws.workspace_version,
                expected_head: latest.current_head,
            };
            const result = await api('repo_rebase', args(state.rebaseArgs));
            if (!result.rebased) {
                conflictChoices(
                    $('repoRebaseConflicts'),
                    result.conflicts,
                    'Your workspace',
                    'Current branch',
                    {
                        source: { workspace_id: state.rebaseArgs.workspace_id },
                        target: { commit_id: state.rebaseArgs.expected_head },
                    },
                );
                open('repoRebaseDialog');
                return;
            }
            await loadRepo();
            message('Workspace updated from the branch.');
        },
        import: async () => {
            const w = await ensureWorkspace();
            if (
                !confirm(
                    'Import files from ' +
                        current().scope_path +
                        '? Existing destination paths will not be overwritten.',
                )
            )
                return;
            await api(
                'repo_import_vault',
                args({
                    workspace_id: state.workspace,
                    expected_version: w.workspace_version,
                    prefix: state.prefix,
                }),
            );
            await loadRepo();
            message('Files imported into your workspace.');
        },
        export: async () => {
            const result = await api('repo_export', args());
            download(result.url);
        },
        request: async (b) => showRequest(b.dataset.id),
        'refresh-request': async () => {
            if (
                !confirm(
                    'Refresh the pinned versions? Reviews on changed versions will no longer count.',
                )
            )
                return;
            await api('repo_request_refresh', args({ request_id: state.request.id }));
            await showRequest(state.request.id);
            message(
                'Request refreshed. Previous reviews apply only when both versions remain unchanged.',
            );
        },
        'close-request': async () => {
            if (!confirm('Close this change request without merging?')) return;
            await api('repo_request_close', args({ request_id: state.request.id }));
            close($('repoRequestDialog'));
            await showView('requests');
            message('Request closed.');
        },
        merge: async () => {
            const r = state.request;
            if (!r) throw Error('Choose a change request first.');
            if (state.requestOutdated || !state.mergePreview)
                throw Error('Refresh this request and review the merge preview first.');
            const host = $('repoMergeConflicts');
            const resolutions = getResolutions(host);
            if (!confirm('Merge the displayed source and target versions now?')) return;
            const out = await api(
                'repo_merge',
                args({
                    request_id: r.id,
                    expected_source: r.source_head,
                    expected_target: r.target_head,
                    resolutions,
                }),
            );
            if (!out.merged) {
                conflictChoices(host, out.conflicts, 'Source branch', 'Target branch', {
                    source: { commit_id: r.source_head },
                    target: { commit_id: r.target_head },
                });
                message('Conflicts found. Resolve each conflict, then merge again.', true);
                return;
            }
            close($('repoRequestDialog'));
            await loadRepo();
            message('Changes merged: ' + out.commit.id);
        },
        protect: async () => {
            const b = state.branches.find((b) => b.name === state.branch);
            if (
                !confirm(
                    'Branch protection for ' +
                        b.name +
                        ' ' +
                        (Number(b.protected) ? 'remove' : 'enable') +
                        '?',
                )
            )
                return;
            await api(
                'repo_branch_protect',
                args({ branch: b.name, protected: !Number(b.protected) }),
            );
            await loadRepo();
            message('Branch protection updated.');
        },
        'delete-repository': async () => {
            if (!Number(current().archived)) throw Error('Archive the project first.');
            $('repoDeleteForm').reset();
            $('repoDeleteName').textContent = current().name;
            open('repoDeleteDialog');
        },
        revoke: async () => {
            const id = $('repoGrantForm').elements.agent_id.value;
            if (!id) throw Error('Choose an agent first.');
            if (!confirm('Revoke this agent’s access to the project?')) return;
            await api('repo_grant', args({ agent_id: id, permissions: {} }));
            await showView('access');
            message('Agent access revoked.');
        },
    };
    document.addEventListener('click', (e) => {
        const b = e.target.closest('[data-repo-action]');
        if (b && (root.contains(b) || b.closest('.repo-dialog'))) {
            run(async () => {
                const name = b.dataset.repoAction;
                if (!Object.hasOwn(actions, name) || typeof actions[name] !== 'function')
                    throw Error('This project action is unavailable. Reload the page.');
                await actions[name](b);
            });
        }
        const view = e.target.closest('[data-repo-view]');
        if (view) run(() => showView(view.dataset.repoView));
    });
    root.addEventListener('change', (e) => {
        const input = e.target;
        if (input.matches('[data-repo-select]')) {
            for (const f of filesForPath(input.dataset.repoSelect)) {
                if (input.checked) state.selected.add(f.path);
                else state.selected.delete(f.path);
            }
            updateSelection();
        } else if (input.id === 'repoSelectVisible') {
            for (const f of state.visibleFiles) {
                if (input.checked) state.selected.add(f.path);
                else state.selected.delete(f.path);
            }
            updateSelection();
        }
    });
    $('repoProjectSelect').addEventListener('change', () =>
        run(() => actions.select({ dataset: { id: $('repoProjectSelect').value } })),
    );
    $('repoSort').addEventListener('change', renderFiles);
    $('repoPathForm').addEventListener('submit', (e) => {
        e.preventDefault();
        run(() => navigate($('repoLocation').value));
    });
    $('repoFiles').addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-repo-path]');
        if (!row) return;
        inspect(row.dataset.repoPath);
        if (!e.target.closest('input,button,a,summary,details')) {
            if (!e.ctrlKey && !e.metaKey) state.selected.clear();
            for (const f of filesForPath(row.dataset.repoPath)) {
                if (e.ctrlKey && state.selected.has(f.path)) state.selected.delete(f.path);
                else state.selected.add(f.path);
            }
            updateSelection();
        }
    });
    $('repoFiles').addEventListener('keydown', (e) => {
        const row = e.target.closest('tr[data-repo-path]');
        if (!row || e.target !== row) return;
        const rows = [...$('repoFiles').querySelectorAll('tr[data-repo-path]')],
            index = rows.indexOf(row);
        if (e.key === 'Enter') {
            e.preventDefault();
            run(() =>
                state.files.some((f) => f.path === row.dataset.repoPath)
                    ? edit(row.dataset.repoPath)
                    : navigate(row.dataset.repoPath),
            );
        } else if (e.key === ' ') {
            e.preventDefault();
            row.querySelector('input').click();
        } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            e.preventDefault();
            rows[
                Math.max(0, Math.min(rows.length - 1, index + (e.key === 'ArrowDown' ? 1 : -1)))
            ]?.focus();
        }
    });
    root.addEventListener('keydown', (e) => {
        if (
            (e.ctrlKey || e.metaKey) &&
            e.key.toLowerCase() === 'a' &&
            !e.target.matches('input,textarea,select')
        ) {
            e.preventDefault();
            for (const f of state.visibleFiles) state.selected.add(f.path);
            updateSelection();
        }
    });
    $('repoFileSearch').addEventListener('input', renderFiles);
    $('repoBranch').addEventListener('change', () =>
        run(async () => {
            state.branch = $('repoBranch').value;
            state.commit = '';
            state.workspace = '';
            state.prefix = '';
            await loadRepo();
        }),
    );
    $('repoWorkspace').addEventListener('change', () =>
        run(async () => {
            state.workspace = $('repoWorkspace').value;
            state.commit = '';
            await loadRepo();
        }),
    );
    $('repoGrantForm').elements.agent_id.addEventListener('change', () => {
        const form = $('repoGrantForm');
        if (
            form.dataset.dirty === 'true' &&
            !confirm('Discard unsaved permission changes for the previous agent?')
        ) {
            form.elements.agent_id.value = form.dataset.agent || '';
            return;
        }
        form.dataset.dirty = 'false';
        selectGrant(JSON.parse(form.dataset.grants || '[]'));
    });
    $('repoEditorForm').addEventListener('input', () => (state.dirty = true));
    function form(id, fn) {
        const control = $(id);
        if (draftFormIds.includes(id))
            control.addEventListener('input', (event) => {
                if (id === 'repoGrantForm' && event.target.name === 'agent_id') return;
                control.dataset.dirty = 'true';
            });
        control.addEventListener('submit', (event) => {
            event.preventDefault();
            run(async () => {
                await fn(control);
                control.dataset.dirty = 'false';
            });
        });
    }
    form('repoReferenceForm', async (form) => {
        const kind = form.elements.kind.value,
            commit = form.elements.commit_id.value,
            name = form.elements.name.value;
        if (kind === 'branch') {
            await api('repo_branch_create', args({ name, commit_id: commit }));
            close($('repoReferenceDialog'));
            state.branch = name;
            state.commit = '';
            state.workspace = '';
            state.prefix = '';
            await loadRepo();
            await ensureWorkspace();
            message('Working branch created from the selected version.');
        } else {
            await api('repo_tag', args({ name, commit_id: commit }));
            close($('repoReferenceDialog'));
            await loadRepo();
            message('Tag created.');
        }
    });
    form('repoPathOperationForm', async (form) => {
        const op = form.elements.op.value,
            destination = form.elements.destination.value;
        const changes =
            op === 'new-folder'
                ? [{ op: 'put', path: destination.replace(/\/$/, '') + '/.gitkeep', content: '' }]
                : [{ op, path: form.elements.source.value, destination }];
        await apply(changes, state.pathVersion);
        close($('repoPathDialog'));
        message(
            op === 'new-folder'
                ? 'Folder created in your workspace.'
                : 'Path change saved to your workspace.',
        );
    });
    form('repoRebaseForm', async () => {
        const result = await api(
            'repo_rebase',
            args({ ...state.rebaseArgs, resolutions: getResolutions($('repoRebaseConflicts')) }),
        );
        if (!result.rebased) {
            conflictChoices(
                $('repoRebaseConflicts'),
                result.conflicts,
                'Your workspace',
                'Current branch',
                {
                    source: { workspace_id: state.rebaseArgs.workspace_id },
                    target: { commit_id: state.rebaseArgs.expected_head },
                },
            );
            message('Resolve the remaining structural conflicts.', true);
            return;
        }
        close($('repoRebaseDialog'));
        await loadRepo();
        message('Workspace updated from the branch.');
    });
    form('repoDeleteForm', async (form) => {
        await api('repo_delete', args({ confirm_name: form.elements.confirm_name.value }));
        close($('repoDeleteDialog'));
        state.repo = '';
        state.commit = '';
        state.workspace = '';
        state.branch = 'main';
        state.prefix = '';
        await refreshRepos();
        await loadRepo();
        message('Project permanently deleted.');
    });
    form('repoCreateForm', async (f) => {
        const result = await api('repo_create', {
            name: f.elements.name.value,
            description: f.elements.description.value,
            scope_path: f.elements.scope_path.value,
        });
        close($('repoCreateDialog'));
        f.reset();
        await refreshRepos();
        state.repo = result.repository.id;
        state.branch = 'main';
        state.workspace = '';
        state.prefix = '';
        await loadRepo();
        message('Project created. Create a working branch to start editing.');
    });
    form('repoEditorForm', async (f) => {
        if (new Blob([f.elements.content.value]).size > 1048576)
            throw Error('The text editor supports up to 1 MiB. Upload larger files instead.');
        const w = await ensureWorkspace();
        if (state.editorVersion !== null && state.editorVersion !== w.workspace_version)
            throw Error('This workspace has changed. Copy your draft before reopening the file.');
        await apply(
            [
                {
                    op: 'put',
                    path: f.elements.path.value,
                    content: f.elements.content.value,
                    mode: f.elements.mode.value,
                },
            ],
            state.editorVersion ?? w.workspace_version,
        );
        state.dirty = false;
        close($('repoEditorDialog'));
        message('File saved to your workspace. Save a version to add it to history.');
    });
    form('repoCommitForm', async (f) => {
        if (!state.ws) throw Error('Choose a workspace first.');
        const out = await api(
            'repo_commit',
            args({
                workspace_id: state.workspace,
                expected_version: state.ws.workspace_version,
                expected_head: state.ws.base_head,
                message: f.elements.message.value,
            }),
        );
        f.reset();
        await loadRepo();
        message('Version saved: ' + out.commit.id);
    });
    form('repoRequestForm', async (f) => {
        if (f.elements.source.value === f.elements.target.value)
            throw Error('Choose different source and target branches.');
        const out = await api(
            'repo_request_create',
            args({
                source: f.elements.source.value,
                target: f.elements.target.value,
                title: f.elements.title.value,
                body: f.elements.body.value,
            }),
        );
        f.elements.title.value = '';
        f.elements.body.value = '';
        await showView('requests');
        await showRequest(out.request.id);
        message('Change request opened.');
    });
    form('repoReviewForm', async (f) => {
        const r = state.request;
        await api(
            'repo_review',
            args({
                request_id: r.id,
                expected_source: r.source_head,
                expected_target: r.target_head,
                vote: f.elements.vote.value,
                body: f.elements.body.value,
            }),
        );
        f.elements.body.value = '';
        await showRequest(r.id);
        message('Review saved.');
    });
    form('repoGrantForm', async (f) => {
        const permissions = {};
        for (const k of rights) permissions[k] = f.elements[k].checked;
        await api('repo_grant', args({ agent_id: f.elements.agent_id.value, permissions }));
        await showView('access');
        message('Project permissions saved.');
    });
    form('repoSettingsForm', async (f) => {
        await api(
            'repo_settings',
            args({
                name: f.elements.name.value,
                description: f.elements.description.value,
                archived: f.elements.archived.checked,
                required_approvals: Number(f.elements.required_approvals.value),
            }),
        );
        await refreshRepos();
        await loadRepo();
        message('Settings saved.');
    });
    $('repoUploadBtn').addEventListener('click', () => $('repoUpload').click());
    $('repoUpload').addEventListener('change', () =>
        run(async () => {
            const file = $('repoUpload').files[0];
            if (!file) return;
            try {
                if (file.size > boot.max_file_size)
                    throw Error('The file exceeds the configured size limit.');
                await ensureWorkspace();
                const path = (state.prefix ? state.prefix + '/' : '') + file.name;
                if (
                    state.files.some((f) => f.path === path) &&
                    !confirm('Replace the existing file ' + path + ' in your workspace?')
                )
                    return;
                const base64 = await new Promise((resolve, reject) => {
                    const reader = new FileReader();
                    reader.onload = () => resolve(String(reader.result).split(',')[1]);
                    reader.onerror = () => reject(Error('The file could not be read.'));
                    reader.readAsDataURL(file);
                });
                await apply([{ op: 'put', path, content: base64, encoding: 'base64' }]);
            } finally {
                $('repoUpload').value = '';
            }
        }),
    );

    root.querySelector('.repo-tabs').addEventListener('keydown', (event) => {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        const tabs = [...root.querySelectorAll('[data-repo-view]')],
            current = tabs.indexOf(event.target);
        if (current < 0) return;
        event.preventDefault();
        const next =
            event.key === 'Home'
                ? 0
                : event.key === 'End'
                  ? tabs.length - 1
                  : (current + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;
        tabs[next].focus();
        run(() => showView(tabs[next].dataset.repoView));
    });
    window.addEventListener('popstate', () => location.reload());
    renderRepos();
    run(loadRepo);
})();
