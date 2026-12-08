(() => {
    'use strict';
    const make = (tag, text, className) => {
        const n = document.createElement(tag);
        if (text !== undefined) n.textContent = text;
        if (className) n.className = className;
        return n;
    };
    function tree(host, nodes, current, activate, expanded = new Set()) {
        const focused = host.querySelector('[role=treeitem]:focus')?.dataset.path;
        host.replaceChildren();
        host.role = 'tree';
        host.setAttribute('aria-label', 'Folder');
        const byPath = new Map(nodes.map((n) => [n.path, n]));
        const children = new Map();
        for (const n of nodes) {
            const parent = n.parent ?? null;
            if (!children.has(parent)) children.set(parent, []);
            children.get(parent).push(n);
        }
        for (const group of children.values())
            group.sort((a, b) => a.label.localeCompare(b.label, 'en', { numeric: true }));
        for (
            let n = byPath.get(current), seen = new Set();
            n && !seen.has(n.path);
            n = byPath.get(n.parent)
        ) {
            seen.add(n.path);
            if (n.parent !== null) expanded.add(n.parent);
        }
        function build(parent, container) {
            for (const node of children.get(parent) || []) {
                const item = make('div');
                item.role = 'treeitem';
                item.dataset.path = node.path;
                item.tabIndex = node.path === current ? 0 : -1;
                item.setAttribute('aria-selected', String(node.path === current));
                item.title = node.path || '/';
                const line = make('div', undefined, 'browser-tree-line'),
                    nested = children.has(node.path),
                    toggle = make('button', nested ? '›' : '', 'browser-tree-toggle');
                toggle.type = 'button';
                toggle.tabIndex = -1;
                toggle.setAttribute('aria-label', node.label + ' expand or collapse');
                toggle.disabled = !nested;
                const label = make('span', node.label, 'browser-tree-label');
                line.append(toggle, make('span', '▱', 'browser-folder-icon'), label);
                item.setAttribute('aria-label', node.label);
                item.append(line);
                container.append(item);
                if (nested) {
                    const group = make('div');
                    group.role = 'group';
                    group.hidden = !expanded.has(node.path);
                    item.setAttribute('aria-expanded', String(!group.hidden));
                    item.append(group);
                    build(node.path, group);
                }
                toggle.addEventListener('click', (e) => {
                    e.stopPropagation();
                    expand(item, item.getAttribute('aria-expanded') !== 'true');
                    focus(item);
                });
                line.addEventListener('click', () => {
                    focus(item);
                    activate(node.path);
                });
            }
        }
        function expand(item, value) {
            const group = [...item.children].find((n) => n.role === 'group');
            if (!group) return;
            group.hidden = !value;
            item.setAttribute('aria-expanded', String(value));
            if (value) expanded.add(item.dataset.path);
            else expanded.delete(item.dataset.path);
        }
        function visible() {
            return [...host.querySelectorAll('[role=treeitem]')].filter(
                (n) => !n.closest('[hidden]'),
            );
        }
        function focus(item) {
            for (const n of host.querySelectorAll('[role=treeitem]'))
                n.tabIndex = n === item ? 0 : -1;
            item.focus();
        }
        build(null, host);
        if (!host.querySelector('[tabindex="0"]'))
            host.querySelector('[role=treeitem]')?.setAttribute('tabindex', '0');
        if (focused !== undefined)
            for (const item of visible()) if (item.dataset.path === focused) focus(item);
        host.onkeydown = (e) => {
            const item = e.target.closest('[role=treeitem]');
            if (!item) return;
            const rows = visible(),
                index = rows.indexOf(item);
            let target;
            if (e.key === 'ArrowDown') target = rows[Math.min(rows.length - 1, index + 1)];
            else if (e.key === 'ArrowUp') target = rows[Math.max(0, index - 1)];
            else if (e.key === 'Home') target = rows[0];
            else if (e.key === 'End') target = rows.at(-1);
            else if (e.key === 'ArrowRight') {
                if (item.getAttribute('aria-expanded') === 'false') expand(item, true);
                else target = item.querySelector('[role=group] > [role=treeitem]');
            } else if (e.key === 'ArrowLeft') {
                if (item.getAttribute('aria-expanded') === 'true') expand(item, false);
                else target = item.parentElement.closest('[role=treeitem]');
            } else if (e.key === 'Enter' || e.key === ' ') {
                activate(item.dataset.path);
            } else if (e.key.length === 1 && !e.ctrlKey && !e.metaKey) {
                const after = [...rows.slice(index + 1), ...rows.slice(0, index + 1)];
                target = after.find((n) =>
                    n
                        .getAttribute('aria-label')
                        .toLocaleLowerCase('en-US')
                        .startsWith(e.key.toLocaleLowerCase('en-US')),
                );
            } else return;
            e.preventDefault();
            if (target) focus(target);
        };
        return expanded;
    }
    // Content-Length describes transport encoding, not necessarily the decoded archive.
    async function readArchive(response) {
        const raw = response.headers.get('X-Archive-Bytes');
        if (
            typeof raw !== 'string' ||
            !/^\d+$/.test(raw) ||
            !Number.isSafeInteger(Number(raw)) ||
            Number(raw) <= 0
        )
            throw Error('The server returned an invalid archive size. Contact your administrator.');
        const blob = await response.blob();
        if (blob.size !== Number(raw))
            throw Error('The archive transfer was incomplete. Try again.');
        return blob;
    }
    window.BubuFileBrowser = { tree, readArchive };
    const vault = document.querySelector('[data-vault-browser]');
    if (!vault) return;
    let archiveController = null;
    const key = 'bubu-browser-selection-' + VAULT_CUSTOMER;
    let selected = new Set();
    try {
        selected = new Set(
            JSON.parse(sessionStorage.getItem(key) || '[]').filter((p) => typeof p === 'string'),
        );
    } catch (_) {}
    const rows = () => [...vault.querySelectorAll('#filesTable tbody tr[data-browser-path]')];
    let inspected = null,
        anchor = null;
    const count = document.getElementById('vaultSelectionCount'),
        all = document.getElementById('vaultSelectVisible');
    function update() {
        for (const row of rows()) {
            const on = selected.has(row.dataset.browserPath);
            row.classList.toggle('is-selected', on);
            row.querySelector('[data-vault-select]').checked = on;
        }
        const shown = rows().filter((r) => !r.hidden),
            number = shown.filter((r) => selected.has(r.dataset.browserPath)).length;
        all.checked = shown.length > 0 && number === shown.length;
        all.indeterminate = number > 0 && number < shown.length;
        all.disabled = !shown.length;
        const outside = [...selected].filter(
            (p) => !shown.some((r) => r.dataset.browserPath === p),
        ).length;
        count.textContent =
            selected.size + ' selected' + (outside ? ' · ' + outside + ' outside this view' : '');
        const list = document.getElementById('vaultSelectionPaths');
        if (list) list.replaceChildren(...[...selected].sort().map((p) => make('li', p)));
        const detail = document.getElementById('vaultSelectionDetails');
        if (detail) detail.hidden = !selected.size;
        document.getElementById('vaultDownloadSelection').disabled =
            !selected.size || !!archiveController;
        document.getElementById('vaultClearSelection').disabled = !selected.size;
        try {
            sessionStorage.setItem(key, JSON.stringify([...selected]));
        } catch (_) {}
        const bar = document.getElementById('vaultSelectionBar');
        if (bar) bar.hidden = selected.size === 0 && !archiveController;
        if (inspected) inspect(inspected);
    }
    function inspect(row) {
        inspected = row;
        const host = document.getElementById('vaultInspectorContent');
        host.replaceChildren(
            make('h3', row.dataset.browserName),
            make('p', row.dataset.browserKind === 'folder' ? 'Folder' : 'File', 'browser-type'),
            make('code', row.dataset.browserPath),
        );
        const details = make('dl');
        for (const [label, value] of [
            ['Size', row.dataset.browserSize || '—'],
            ['Type', row.dataset.browserType || 'Folder'],
            ['Added', row.dataset.browserDate || '—'],
        ]) {
            details.append(make('dt', label), make('dd', value));
        }
        host.append(details);
        if (selected.size > 1) {
            host.prepend(
                make(
                    'p',
                    selected.size +
                        ' selected paths. Details show the focused item. Review all selected paths in the selection summary.',
                ),
            );
        }
        document.getElementById('vaultOpenInspected').disabled = false;
    }
    for (const row of rows()) {
        row.tabIndex = 0;
        row.addEventListener('click', (e) => {
            inspect(row);
            if (e.target.closest('a,button,input,summary,details')) return;
            const path = row.dataset.browserPath;
            if (e.shiftKey && anchor) {
                const shown = rows().filter((r) => !r.hidden),
                    a = shown.indexOf(anchor),
                    b = shown.indexOf(row);
                for (const item of shown.slice(Math.min(a, b), Math.max(a, b) + 1))
                    selected.add(item.dataset.browserPath);
            } else if (e.ctrlKey || e.metaKey) {
                if (selected.has(path)) selected.delete(path);
                else selected.add(path);
            } else {
                selected.clear();
                selected.add(path);
            }
            anchor = row;
            update();
        });
        row.addEventListener('dblclick', (e) => {
            if (!e.target.closest('button,input,summary,details')) open(row);
        });
        row.addEventListener('keydown', (e) => {
            if (e.target !== row) return;
            const shown = rows().filter((r) => !r.hidden),
                i = shown.indexOf(row);
            if (e.key === 'Enter') {
                e.preventDefault();
                open(row);
            } else if (e.key === ' ') {
                e.preventDefault();
                const input = row.querySelector('[data-vault-select]');
                input.click();
            } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                shown[
                    Math.max(0, Math.min(shown.length - 1, i + (e.key === 'ArrowDown' ? 1 : -1)))
                ]?.focus();
            }
        });
        row.addEventListener('focus', () => inspect(row));
    }
    function open(row) {
        const target = row.querySelector(
            '.folder-open,.btn-preview,.btn-image-preview,.browser-file-open',
        );
        target?.click();
    }
    document.getElementById('vaultOpenInspected').onclick = () => {
        if (inspected) open(inspected);
    };
    vault.addEventListener('change', (e) => {
        if (e.target.matches('[data-vault-select]')) {
            if (e.target.checked) selected.add(e.target.dataset.vaultSelect);
            else selected.delete(e.target.dataset.vaultSelect);
            update();
        } else if (e.target === all) {
            for (const row of rows().filter((r) => !r.hidden)) {
                if (all.checked) selected.add(row.dataset.browserPath);
                else selected.delete(row.dataset.browserPath);
            }
            update();
        }
    });
    document.getElementById('vaultClearSelection').onclick = () => {
        selected.clear();
        update();
    };
    vault.addEventListener('keydown', (e) => {
        if (
            (e.ctrlKey || e.metaKey) &&
            e.key.toLowerCase() === 'a' &&
            !e.target.matches('input,textarea,select')
        ) {
            e.preventDefault();
            for (const row of rows().filter((r) => !r.hidden))
                selected.add(row.dataset.browserPath);
            update();
        }
    });
    for (const input of vault.querySelectorAll('.list-search,.list-sort')) {
        input.addEventListener('input', update);
        input.addEventListener('change', update);
    }
    vault.querySelector('.reset-filters')?.addEventListener('click', update);
    document.getElementById('vaultPathForm').onsubmit = (e) => {
        e.preventDefault();
        go(document.getElementById('vaultPath').value);
    };
    function go(path) {
        const url = new URL(location.href);
        url.searchParams.set('folder', path);
        url.searchParams.set('all', '0');
        url.searchParams.delete('q');
        location.assign(url.href);
    }
    const treeHost = document.getElementById('folderTreeEntries'),
        links = [...treeHost.querySelectorAll('[data-folder-entry]')];
    const nodes = [
        { path: '/', parent: null, label: 'All files' },
        ...links.map((n) => ({
            path: n.dataset.folderEntry,
            parent: n.dataset.folderEntry.slice(0, n.dataset.folderEntry.lastIndexOf('/')) || '/',
            label: n.textContent.trim(),
        })),
    ];
    tree(treeHost, nodes, VAULT_FOLDER, go, new Set(['/']));
    const search = document.getElementById('folderTreeSearch');
    search.oninput = () => {
        const q = search.value.toLocaleLowerCase('en-US');
        for (const item of treeHost.querySelectorAll('[role=treeitem]')) {
            const match =
                !q ||
                item.dataset.path.toLocaleLowerCase('en-US').includes(q) ||
                [...item.querySelectorAll('[role=treeitem]')].some((n) =>
                    n.dataset.path.toLocaleLowerCase('en-US').includes(q),
                );
            item.hidden = !match;
            if (q) {
                const group = [...item.children].find((n) => n.role === 'group');
                if (group) {
                    group.hidden = false;
                    item.setAttribute('aria-expanded', 'true');
                }
            }
        }
        document.getElementById('folderTreeEmpty').hidden = [
            ...treeHost.querySelectorAll('[role=treeitem]'),
        ].some((n) => !n.hidden);
    };
    document
        .querySelectorAll('[data-browser-back]')
        .forEach((b) => (b.onclick = () => history.back()));
    document
        .querySelectorAll('[data-browser-forward]')
        .forEach((b) => (b.onclick = () => history.forward()));
    document.querySelectorAll('[data-browser-inspector]').forEach(
        (b) =>
            (b.onclick = () => {
                const panel = document.getElementById(b.dataset.browserInspector);
                panel.hidden = !panel.hidden;
                b.setAttribute('aria-expanded', String(!panel.hidden));
            }),
    );
    document
        .getElementById('vaultCancelDownload')
        ?.addEventListener('click', () => archiveController?.abort());
    document.getElementById('vaultDownloadSelection').onclick = async () => {
        if (!selected.size || archiveController) return;
        const button = document.getElementById('vaultDownloadSelection');
        button.disabled = true;
        const status = document.getElementById('vaultDownloadStatus');
        status.textContent =
            'Preparing archive: ' + selected.size + ' selected paths, including subfolders…';
        document.getElementById('vaultCancelDownload').hidden = false;
        const format = document.getElementById('vaultArchiveFormat').value,
            controller = new AbortController(),
            timer = setTimeout(() => controller.abort(), 180000);
        archiveController = controller;
        const body = new FormData();
        body.set('csrf_token', CSRF_TOKEN);
        body.set('payload', JSON.stringify({ paths: [...selected], format }));
        try {
            const response = await fetch('vault-archive.php', {
                method: 'POST',
                credentials: 'same-origin',
                body,
                signal: controller.signal,
            });
            if (!response.ok) {
                let error;
                try {
                    error = (await response.json()).error;
                } catch (_) {}
                throw Error(error || 'The download failed.');
            }
            const type = response.headers.get('Content-Type') || '';
            if (!type.startsWith(format === 'zip' ? 'application/zip' : 'application/x-tar'))
                throw Error('Unexpected response. Sign in again.');
            const blob = await readArchive(response);
            const url = URL.createObjectURL(blob),
                a = make('a');
            a.href = url;
            a.download = 'selected-files.' + format;
            document.body.append(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 60000);
            status.textContent = 'Download started. Check your browser for the saved file.';
        } catch (e) {
            status.textContent =
                e.name === 'AbortError'
                    ? 'Download cancelled or timed out. Your selection is unchanged.'
                    : e.message;
        } finally {
            clearTimeout(timer);
            archiveController = null;
            document.getElementById('vaultCancelDownload').hidden = true;
            update();
        }
    };
    update();
})();
