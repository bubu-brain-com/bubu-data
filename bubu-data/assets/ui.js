(() => {
    'use strict';
    document.addEventListener(
        'submit',
        (event) => {
            const prompt = event.submitter?.dataset.confirm || event.target.dataset.confirm;
            if (prompt && !window.confirm(prompt)) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        },
        { capture: true },
    );
    document.querySelectorAll('table.data-table').forEach((table) => {
        if (table.classList.contains('repo-files-table')) return;
        table.querySelectorAll('th').forEach((th) => (th.scope = 'col'));
        if (!table.caption) {
            const c = table.createCaption();
            c.className = 'sr-only';
            c.textContent = document.querySelector('main h1')?.textContent || 'Overview';
        }
        if (table.id !== 'filesTable' && table.dataset.localSearch !== 'false') {
            const label = document.createElement('label');
            label.className = 'collection-search';
            label.textContent = 'Search this list';
            const input = document.createElement('input');
            input.type = 'search';
            input.placeholder = 'Search items…';
            label.append(input);
            table.before(label);
            const result = document.createElement('p');
            result.className = 'result-count';
            result.role = 'status';
            label.after(result);
            input.addEventListener('input', () => {
                const rows = Array.from(table.querySelectorAll('tbody tr')),
                    q = input.value.toLocaleLowerCase('en-US').trim();
                rows.forEach(
                    (row) => (row.hidden = !row.textContent.toLocaleLowerCase('en-US').includes(q)),
                );
                result.textContent = `${rows.filter((row) => !row.hidden).length} of ${rows.length} items`;
            });
        }
        const wrap = table.parentElement.classList.contains('table-scroll')
            ? table.parentElement
            : document.createElement('div');
        wrap.className = 'table-scroll';
        wrap.tabIndex = 0;
        wrap.setAttribute('role', 'region');
        wrap.setAttribute('aria-label', 'Table; scroll horizontally when needed');
        if (table.parentElement !== wrap) {
            table.before(wrap);
            wrap.append(table);
        }
    });
    document.querySelectorAll('[title].btn-icon').forEach((b) => {
        if (!b.hasAttribute('aria-label')) b.setAttribute('aria-label', b.title);
    });
    document.querySelectorAll('input[type="password"]').forEach((input, i) => {
        if (!input.id) input.id = `password-field-${i}`;
        const box = document.createElement('div');
        box.className = 'password-control';
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-secondary';
        button.textContent = 'Show';
        button.setAttribute('aria-controls', input.id);
        button.setAttribute('aria-pressed', 'false');
        button.setAttribute('aria-label', 'Show password');
        button.addEventListener('click', () => {
            const visible = input.type === 'password';
            input.type = visible ? 'text' : 'password';
            button.textContent = visible ? 'Hide' : 'Show';
            button.setAttribute('aria-pressed', String(visible));
            button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
        });
        input.before(box);
        box.append(input, button);
    });
    const notice = document.createElement('div');
    notice.className = 'alert offline-notice';
    notice.role = 'status';
    notice.hidden = navigator.onLine;
    notice.textContent = 'You are offline. Reconnect to save changes or upload files.';
    (document.querySelector('main') || document.querySelector('.auth-card'))?.prepend(notice);
    window.addEventListener('online', () => {
        notice.hidden = true;
    });
    window.addEventListener('offline', () => {
        notice.hidden = false;
    });
    const search = document.querySelector('.list-search'),
        sort = document.querySelector('.list-sort'),
        table = document.getElementById('filesTable');
    const recursive = document.getElementById('includeSubfolders');
    const stateKey =
        'bubu-explorer-' + (typeof VAULT_CUSTOMER !== 'undefined' ? VAULT_CUSTOMER : 'local');
    let saved = {};
    try {
        saved = JSON.parse(sessionStorage.getItem(stateKey) || '{}');
    } catch (_) {}
    const params = new URL(location.href).searchParams;
    if (search) search.value = params.get('q') ?? saved.q ?? '';
    if (sort) sort.value = params.get('sort') ?? saved.sort ?? 'name';
    function filter(persist = true) {
        if (!search) return;
        const rows = Array.from(table?.querySelectorAll('tbody tr') || []),
            query = search.value.trim().toLocaleLowerCase('en-US');
        let visible = 0;
        rows.forEach((row) => {
            row.hidden = !(row.dataset.search ?? row.textContent)
                .toLocaleLowerCase('en-US')
                .includes(query);
            if (!row.hidden) visible++;
        });
        rows.sort(
            (a, b) =>
                (a.dataset.browserKind !== b.dataset.browserKind
                    ? a.dataset.browserKind === 'folder'
                        ? -1
                        : 1
                    : 0) ||
                (sort.value === 'date'
                    ? Number(b.dataset.date) - Number(a.dataset.date)
                    : sort.value === 'size'
                      ? Number(b.dataset.size) - Number(a.dataset.size)
                      : (a.dataset.browserName || a.cells[0].textContent).localeCompare(
                            b.dataset.browserName || b.cells[0].textContent,
                            'en',
                            { numeric: true },
                        )),
        ).forEach((row) => table.tBodies[0].append(row));
        const count = document.querySelector('.result-count');
        if (count) count.textContent = `${visible} of ${rows.length} items`;
        const empty = document.querySelector('.filter-empty');
        if (empty) empty.hidden = visible !== 0 || rows.length === 0;
        if (persist) {
            try {
                sessionStorage.setItem(
                    stateKey,
                    JSON.stringify({ q: search.value, sort: sort.value }),
                );
            } catch (_) {}
            const url = new URL(location.href);
            url.searchParams.set(
                'folder',
                typeof VAULT_FOLDER !== 'undefined' ? VAULT_FOLDER : '/',
            );
            if (search.value) url.searchParams.set('q', search.value);
            else url.searchParams.delete('q');
            url.searchParams.set('sort', sort.value);
            history.replaceState(null, '', url);
        }
    }
    search?.addEventListener('input', () => filter());
    sort?.addEventListener('change', () => filter());
    recursive?.addEventListener('change', () => {
        const url = new URL(location.href);
        url.searchParams.set('all', recursive.checked ? '1' : '0');
        location.assign(url);
    });
    document.querySelector('.reset-filters')?.addEventListener('click', () => {
        search.value = '';
        sort.value = 'name';
        filter();
        if (recursive?.checked) {
            recursive.checked = false;
            const url = new URL(location.href);
            url.searchParams.set('all', '0');
            location.assign(url.href);
            return;
        }
        search.focus();
    });
    window.addEventListener('popstate', () => {
        const p = new URL(location.href).searchParams;
        if (search) search.value = p.get('q') || '';
        if (sort) sort.value = p.get('sort') || 'name';
        filter(false);
    });
    filter();
    // One responsive folder browser; preserve a user's choice until the layout changes.
    const folderBrowser = document.querySelector('.folder-browser');
    if (folderBrowser) {
        const wide = window.matchMedia('(min-width: 1001px)');
        folderBrowser.open = wide.matches;
        wide.addEventListener('change', (event) => {
            folderBrowser.open = event.matches;
        });
    }
    // Secondary actions use native disclosure, remain keyboard accessible, and share no mutation logic.
    document.querySelectorAll('.file-more').forEach((menu) =>
        menu.addEventListener('toggle', () => {
            if (menu.open)
                document.querySelectorAll('.file-more[open]').forEach((other) => {
                    if (other !== menu) other.open = false;
                });
        }),
    );
    document.addEventListener('click', (event) => {
        document.querySelectorAll('.file-more[open]').forEach((menu) => {
            if (!menu.contains(event.target)) menu.open = false;
        });
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || document.querySelector('.modal.show')) return;
        const menu = document.activeElement?.closest('.file-more[open]');
        if (menu) {
            menu.open = false;
            menu.querySelector('summary').focus();
            event.preventDefault();
        }
    });
    if ('serviceWorker' in navigator)
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('sw.js', { updateViaCache: 'none' }).catch(() => {});
        });
})();
