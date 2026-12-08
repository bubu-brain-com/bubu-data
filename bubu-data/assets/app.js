(() => {
    'use strict';
    const $ = (id) => document.getElementById(id);
    const notifications = $('notifications');
    const apiUrl = typeof API_URL !== 'undefined' ? API_URL : 'api.php';
    let activeModal = null,
        returnFocus = null,
        tokenPending = false,
        uploading = false,
        textOriginal = null;
    const focusables = (modal) =>
        [
            ...modal.querySelectorAll(
                'button:not(:disabled),a[href],input:not([type="hidden"]):not(:disabled),select:not(:disabled),textarea:not(:disabled),[tabindex="0"]',
            ),
        ].filter((el) => el.getClientRects().length);
    function notify(message, type = 'info', host = notifications) {
        const el = document.createElement('div');
        el.className = `alert alert-${type} form-feedback`;
        el.role = type === 'error' ? 'alert' : 'status';
        el.textContent = message;
        host?.append(el);
        return el;
    }
    function reload(message) {
        try {
            sessionStorage.setItem('bubu-feedback', message);
        } catch (_) {}
        location.reload();
    }
    try {
        const m = sessionStorage.getItem('bubu-feedback');
        if (m) {
            sessionStorage.removeItem('bubu-feedback');
            notify(m, 'success');
        }
    } catch (_) {}
    function openModal(modal) {
        if (!modal) return;
        modal.querySelectorAll('.form-feedback').forEach((el) => el.remove());
        returnFocus = document.activeElement;
        activeModal = modal;
        modal.classList.add('show');
        if (!modal.open) modal.showModal();
        document.body.classList.add('modal-open');
        requestAnimationFrame(() =>
            (modal.id === 'deleteModal'
                ? $('deleteCancel')
                : focusables(modal).find((el) => el.matches('input,select,textarea')) ||
                  focusables(modal)[0] ||
                  modal
            ).focus(),
        );
    }
    function closeModal() {
        if (!activeModal) return;
        if (
            activeModal.id === 'textModal' &&
            $('textForm').dataset.dirty === 'true' &&
            !window.confirm('Discard unsaved changes?')
        )
            return;
        if (
            tokenPending &&
            !window.confirm(
                'Have you saved this token? It will not be shown again after you close this dialog.',
            )
        )
            return;
        const created = tokenPending;
        tokenPending = false;
        const closing = activeModal;
        activeModal = null;
        closing.close();
        closing.classList.remove('show');
        document.body.classList.remove('modal-open');
        $('agentForm').hidden = false;
        $('agentTokenDisplay').hidden = true;
        $('tokenValue').textContent = '';
        returnFocus?.focus();
        if (created) reload('Agent created.');
    }
    document
        .querySelectorAll('.modal-close,#deleteCancel,#moveCancel')
        .forEach((b) => b.addEventListener('click', closeModal));
    document.querySelectorAll('.modal').forEach((m) => {
        m.addEventListener('click', (e) => {
            if (e.target === m) closeModal();
        });
        m.addEventListener('cancel', (e) => {
            e.preventDefault();
            closeModal();
        });
    });
    document.addEventListener('keydown', (e) => {
        if (!activeModal) return;
        if (e.key === 'Escape') {
            e.preventDefault();
            closeModal();
        }
        if (e.key === 'Tab') {
            const items = focusables(activeModal),
                first = items[0],
                last = items.at(-1);
            if (!items.length) {
                e.preventDefault();
                activeModal.focus();
            } else if (
                e.shiftKey &&
                (document.activeElement === first || document.activeElement === activeModal)
            ) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && document.activeElement === last) {
                e.preventDefault();
                first.focus();
            }
        }
    });
    document.addEventListener('focusin', (e) => {
        if (activeModal && !activeModal.contains(e.target))
            (focusables(activeModal)[0] || activeModal).focus();
    });
    async function api(formData) {
        if (!navigator.onLine) throw new Error('You are offline. Reconnect and try again.');
        const response = await fetch(apiUrl, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        let data;
        try {
            data = await response.json();
        } catch (_) {
            throw new Error(
                'The server response was incomplete. Reload the page and check whether the action completed before trying again.',
            );
        }
        if (!response.ok || !data.ok)
            throw new Error(
                response.status === 401
                    ? 'Your session has expired. Sign in again.'
                    : data.error || `The action failed (${response.status}).`,
            );
        return data;
    }
    async function submit(form, onSuccess, prepareData) {
        if (form.dataset.busy === 'true') return;
        form.dataset.busy = 'true';
        form.setAttribute('aria-busy', 'true');
        form.querySelectorAll('.form-feedback').forEach((e) => e.remove());
        const buttons = [...form.querySelectorAll('[type="submit"]')];
        buttons.forEach((b) => (b.disabled = true));
        try {
            const payload = new FormData(form);
            if (prepareData) prepareData(payload);
            const data = await api(payload);
            await onSuccess(data);
        } catch (error) {
            const el = notify(error.message, 'error', form);
            el.tabIndex = -1;
            el.focus();
        } finally {
            form.dataset.busy = 'false';
            form.removeAttribute('aria-busy');
            buttons.forEach((b) => (b.disabled = false));
        }
    }
    const agentForm = $('agentForm');
    $('newAgentBtn')?.addEventListener('click', () => {
        agentForm.reset();
        agentForm.hidden = false;
        agentForm.querySelector('[name="action"]').value = 'create_agent';
        agentForm.querySelector('[name="agent_id"]').value = '';
        $('agentModalTitle').textContent = 'New agent';
        $('agentTokenDisplay').hidden = true;
        agentForm.querySelectorAll('.form-feedback').forEach((e) => e.remove());
        openModal($('agentModal'));
    });
    document.querySelectorAll('.btn-edit-agent').forEach((button) =>
        button.addEventListener('click', async () => {
            button.disabled = true;
            const data = new FormData();
            data.set('csrf_token', CSRF_TOKEN);
            data.set('action', 'get_agent');
            data.set('agent_id', button.dataset.agentId);
            try {
                const result = await api(data),
                    a = result.agent;
                if (!a) throw new Error('The agent could not be loaded.');
                agentForm.reset();
                agentForm.hidden = false;
                agentForm.querySelectorAll('.form-feedback').forEach((e) => e.remove());
                for (const [field, value] of Object.entries({
                    action: 'update_agent',
                    agent_id: a.id,
                    agent_name: a.name,
                    agent_folder: a.folder,
                }))
                    agentForm.elements.namedItem(field).value = value;
                ['can_read', 'can_write', 'can_delete', 'can_manage', 'can_repo_create'].forEach(
                    (k) => (agentForm.elements.namedItem(k).checked = Number(a[k]) === 1),
                );
                $('agentModalTitle').textContent = 'Edit agent';
                openModal($('agentModal'));
                returnFocus = button;
            } catch (error) {
                notify(error.message, 'error');
            } finally {
                button.disabled = false;
            }
        }),
    );
    agentForm?.addEventListener('submit', (e) => {
        e.preventDefault();
        submit(agentForm, (data) => {
            if (data.agent?.token) {
                tokenPending = true;
                agentForm.hidden = true;
                $('agentTokenDisplay').hidden = false;
                $('tokenValue').textContent = data.agent.token;
                $('copyTokenBtn').focus();
            } else reload('Agent updated.');
        });
    });
    document.querySelectorAll('.btn-rename').forEach((button) =>
        button.addEventListener('click', () => {
            const f = $('renameForm');
            f.elements.old_path.value = button.dataset.folderPath;
            f.elements.new_name.value = button.dataset.folderName;
            openModal($('renameModal'));
        }),
    );
    document.querySelectorAll('.btn-move').forEach((button) =>
        button.addEventListener('click', () => {
            const f = $('moveForm');
            f.elements.file_id.value = button.dataset.fileId;
            f.elements.target_folder.value = button.dataset.fileFolder || '/';
            $('moveText').textContent =
                `Move “${button.dataset.fileName}”. Current folder: ${button.dataset.fileFolder || '/'}`;
            openModal($('moveModal'));
        }),
    );
    document.querySelectorAll('.btn-delete').forEach((button) =>
        button.addEventListener('click', () => {
            const form = $('deleteForm');
            ['file_id', 'folder_path', 'agent_id'].forEach(
                (k) => (form.elements.namedItem(k).value = ''),
            );
            if (button.dataset.agentId) {
                form.elements.action.value = 'delete_agent';
                form.elements.agent_id.value = button.dataset.agentId;
                $('deleteText').textContent =
                    `Permanently delete agent “${button.dataset.agentName}”? Connected clients will lose access.`;
            } else if (button.dataset.folderPath) {
                form.elements.action.value = 'delete_folder';
                form.elements.folder_path.value = button.dataset.folderPath;
                $('deleteText').textContent =
                    `Permanently delete folder “${button.dataset.folderName}” and all its contents? This cannot be undone.`;
            } else {
                form.elements.action.value = 'delete_file';
                form.elements.file_id.value = button.dataset.fileId;
                $('deleteText').textContent =
                    `Permanently delete file “${button.dataset.fileName}”? This cannot be undone.`;
            }
            openModal($('deleteModal'));
        }),
    );
    for (const [id, message] of [
        ['createFolderForm', 'Folder created.'],
        ['renameForm', 'Folder renamed.'],
        ['moveForm', 'File moved.'],
        ['deleteForm', 'Item deleted.'],
    ])
        $(id)?.addEventListener('submit', (e) => {
            e.preventDefault();
            submit($(id), () => reload(message));
        });
    document.querySelectorAll('.account-form').forEach((form) =>
        form.addEventListener('submit', (e) => {
            e.preventDefault();
            submit(form, (data) => {
                if (data.redirect) location.assign(data.redirect);
                else {
                    form.reset();
                    notify('Changes saved.', 'success', form);
                }
            });
        }),
    );
    async function copy(text, host = notifications) {
        try {
            if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(text);
            else throw new Error();
        } catch (_) {
            const input = document.createElement('textarea');
            input.value = text;
            input.className = 'clipboard-fallback';
            (activeModal || document.body).append(input);
            input.focus();
            input.select();
            const ok = typeof document.execCommand === 'function' && document.execCommand('copy');
            input.remove();
            if (!ok) {
                notify(
                    'Clipboard access is unavailable. Select the text and copy it manually.',
                    'error',
                    host,
                );
                return false;
            }
        }
        notify('Copied to clipboard.', 'success', host);
        return true;
    }
    $('copyTokenBtn')?.addEventListener('click', async () => {
        await copy($('tokenValue').textContent, $('agentTokenDisplay'));
        $('copyTokenBtn').focus();
    });
    $('tokenSavedBtn')?.addEventListener('click', () => {
        tokenPending = false;
        $('tokenValue').textContent = '';
        reload('Agent created.');
    });
    document
        .querySelectorAll('[data-copy-endpoint]')
        .forEach((button) =>
            button.addEventListener('click', () =>
                copy(document.querySelector('.mcp-url').textContent.trim()),
            ),
        );
    const uploadZone = $('uploadZone'),
        fileInput = $('fileInput'),
        directoryInput = $('directoryInput'),
        directoryButton = $('uploadDirectoryBtn');
    if (directoryInput && directoryButton) {
        directoryButton.hidden = !('webkitdirectory' in directoryInput);
        directoryButton.addEventListener('click', () => {
            if (!uploading) directoryInput.click();
        });
        directoryInput.addEventListener('change', () => uploadFiles(directoryInput.files));
    }
    if (uploadZone && fileInput) {
        uploadZone.addEventListener('click', (e) => {
            if (e.target !== fileInput && !uploading) fileInput.click();
        });
        uploadZone.addEventListener('keydown', (e) => {
            if (e.target === uploadZone && (e.key === 'Enter' || e.key === ' ')) {
                e.preventDefault();
                if (!uploading) fileInput.click();
            }
        });
        for (const name of ['dragover', 'dragleave', 'drop'])
            uploadZone.addEventListener(name, (e) => {
                e.preventDefault();
                uploadZone.classList.toggle('dragover', name === 'dragover');
                if (name === 'drop' && !uploading) uploadFiles(e.dataTransfer.files);
            });
        fileInput.addEventListener('change', () => uploadFiles(fileInput.files));
    }
    function sendSmallFile(file, folder, onProgress, control) {
        return new Promise((resolve, reject) => {
            const data = new FormData();
            data.set('csrf_token', CSRF_TOKEN);
            data.set('action', 'upload_file');
            data.set('folder', folder);
            data.set('file', file);
            if (file.webkitRelativePath) data.set('relative_path', file.webkitRelativePath);
            const xhr = new XMLHttpRequest();
            control.abort = () => xhr.abort();
            xhr.open('POST', apiUrl);
            xhr.timeout = 1800000;
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.upload.onprogress = (e) => {
                if (e.lengthComputable) onProgress(Math.round((e.loaded / e.total) * 100));
            };
            xhr.onload = () => {
                let result;
                try {
                    result = JSON.parse(xhr.responseText);
                } catch (_) {
                    reject(
                        new Error(
                            'The server response was unclear. Check the file list before uploading again.',
                        ),
                    );
                    return;
                }
                if (xhr.status >= 200 && xhr.status < 300 && result.ok) resolve(result);
                else
                    reject(
                        new Error(
                            xhr.status === 401
                                ? 'Your session expired. Sign in again.'
                                : result.error || 'The upload failed.',
                        ),
                    );
            };
            xhr.onerror = () =>
                reject(
                    new Error(
                        'The connection was interrupted. Check the file list before uploading again.',
                    ),
                );
            xhr.ontimeout = () =>
                reject(
                    new Error('The upload timed out. Check the file list before uploading again.'),
                );
            xhr.onabort = () => reject(new Error('Upload paused. Select the same file to resume.'));
            xhr.send(data);
        });
    }
    const pendingUploads = new Map();
    let capabilitiesPromise;
    function uploadKey(file, folder) {
        return (
            'bubu-upload-v1:' +
            JSON.stringify([
                typeof VAULT_CUSTOMER === 'string' ? VAULT_CUSTOMER : '',
                folder,
                file.webkitRelativePath || file.name,
                file.size,
                file.lastModified,
            ])
        );
    }
    function savedUpload(key, value) {
        if (arguments.length === 2) {
            if (value) pendingUploads.set(key, value);
            else pendingUploads.delete(key);
            try {
                if (value) sessionStorage.setItem(key, JSON.stringify(value));
                else sessionStorage.removeItem(key);
            } catch (_) {}
            return value;
        }
        if (pendingUploads.has(key)) return pendingUploads.get(key);
        try {
            const value = JSON.parse(sessionStorage.getItem(key));
            if (value && typeof value.url === 'string') return value;
        } catch (_) {}
        return null;
    }
    function uploadEndpoint(value) {
        const url = new URL(value, location.href);
        if (!['http:', 'https:'].includes(url.protocol) || url.pathname !== '/large-upload.php')
            throw new Error('The server returned an invalid upload address.');
        // Keep local and LAN interfaces on the same origin; the signed query is unchanged.
        return new URL(url.pathname + url.search, location.origin).href;
    }
    function uploadRequest(method, url, body, headers = {}, control = {}, rateRetries = 0) {
        return new Promise((resolve, reject) => {
            if (control.paused) {
                reject(new Error('Upload paused. Select the same file to resume.'));
                return;
            }
            const xhr = new XMLHttpRequest();
            let settled = false, timer;
            xhr.open(method, url);
            xhr.timeout = method === 'POST' && url.includes('/large-upload.php') ? 330000 : 180000;
            xhr.setRequestHeader('Accept', 'application/json');
            for (const [name, value] of Object.entries(headers)) xhr.setRequestHeader(name, value);
            control.abort = () => {
                clearTimeout(timer);
                xhr.abort();
                fail('Upload paused. Select the same file to resume.');
            };
            function fail(message, status = 0) {
                if (settled) return;
                settled = true;
                clearTimeout(timer);
                const error = new Error(message);
                error.status = status;
                reject(error);
            }
            xhr.onload = () => {
                if (settled) return;
                if (xhr.status === 429 && rateRetries < 3) {
                    const value = xhr.getResponseHeader('Retry-After') || '';
                    const seconds = /^[1-9][0-9]{0,3}$/.test(value) ? Math.min(Number(value), 3600) : 60;
                    const until = Date.now() + seconds * 1000;
                    function resume() {
                        if (settled) return;
                        if (control.paused) {
                            fail('Upload paused. Select the same file to resume.');
                            return;
                        }
                        const remaining = until - Date.now();
                        if (remaining > 0) timer = setTimeout(resume, Math.min(remaining, 250));
                        else {
                            settled = true;
                            uploadRequest(method, url, body, headers, control, rateRetries + 1).then(resolve, reject);
                        }
                    }
                    resume();
                    return;
                }
                let result = {};
                try {
                    if (xhr.responseText) result = JSON.parse(xhr.responseText);
                } catch (_) {
                    fail(
                        'The server response was unclear. Retry to check the saved upload.',
                        xhr.status,
                    );
                    return;
                }
                if (xhr.status >= 200 && xhr.status < 300 && (xhr.status === 204 || result.ok)) {
                    settled = true;
                    resolve(result);
                } else
                    fail(
                        xhr.status === 401
                            ? 'Your session expired. Sign in again.'
                            : result.error || 'The upload request failed.',
                        xhr.status,
                    );
            };
            xhr.onerror = () =>
                fail('The connection was interrupted. Select the same file to resume.');
            xhr.ontimeout = () => fail('The request timed out. Select the same file to resume.');
            xhr.onabort = () => fail('Upload paused. Select the same file to resume.');
            xhr.send(body ?? null);
        });
    }
    function uploadAction(action, values = {}, control = {}) {
        const data = new URLSearchParams({ action, csrf_token: CSRF_TOKEN });
        for (const [name, value] of Object.entries(values)) data.set(name, String(value));
        return uploadRequest(
            'POST',
            apiUrl,
            data.toString(),
            {
                'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
            },
            control,
        );
    }
    function uploadCapabilities() {
        if (!capabilitiesPromise)
            capabilitiesPromise = uploadAction('upload_capabilities')
                .then((c) => {
                    if (
                        !Number.isSafeInteger(c.max_size) ||
                        c.max_size < 1 ||
                        c.max_size > 5368709120 ||
                        c.chunk_size !== 4194304
                    )
                        throw new Error('The server returned invalid upload limits.');
                    return c;
                })
                .catch((error) => {
                    capabilitiesPromise = null;
                    throw error;
                });
        return capabilitiesPromise;
    }
    async function sendFile(file, folder, onProgress, control) {
        if (file.size === 0) return sendSmallFile(file, folder, onProgress, control);
        if (!globalThis.crypto?.subtle)
            throw new Error('Secure file uploads require HTTPS or localhost.');
        const key = uploadKey(file, folder);
        let session = savedUpload(key),
            state;
        if (session) {
            try {
                session.url = uploadEndpoint(session.url);
                state = await uploadRequest('GET', session.url, null, {}, control);
            } catch (error) {
                if (![404, 410].includes(error.status)) throw error;
                savedUpload(key, null);
                session = null;
            }
        }
        if (!session) {
            const fields = {
                parent: folder,
                name: file.name,
                size: file.size,
                mime: file.type || 'application/octet-stream',
            };
            if (file.webkitRelativePath) fields.relative_path = file.webkitRelativePath;
            const result = await uploadAction('upload_start', fields, control);
            const upload = result.upload;
            if (
                !upload ||
                upload.protocol !== 'chunks-v1' ||
                upload.size !== file.size ||
                upload.chunk_size !== 4194304 ||
                typeof upload.artifact_id !== 'string'
            )
                throw new Error('The server returned an invalid upload session.');
            session = { url: uploadEndpoint(upload.upload_url), id: upload.artifact_id };
            savedUpload(key, session);
            state = await uploadRequest('GET', session.url, null, {}, control);
        }
        function validateState(value) {
            if (
                value.protocol !== 'chunks-v1' ||
                value.artifact_id !== session.id ||
                value.size !== file.size ||
                value.chunk_size !== 4194304 ||
                !['open', 'complete'].includes(value.status) ||
                !Array.isArray(value.parts)
            )
                throw new Error('The saved upload does not match this file.');
            const parts = new Map(),
                count = Math.ceil(file.size / 4194304);
            for (const part of value.parts) {
                const expected = Math.min(4194304, file.size - part.part * 4194304);
                if (
                    !Number.isInteger(part.part) ||
                    part.part < 0 ||
                    part.part >= count ||
                    parts.has(part.part) ||
                    part.size !== expected ||
                    !/^[a-f0-9]{64}$/.test(part.sha256)
                )
                    throw new Error('The server returned invalid saved-file data.');
                parts.set(part.part, part);
            }
            return parts;
        }
        let parts = validateState(state),
            acknowledged = 0;
        for (let part = 0; part < Math.ceil(file.size / 4194304); part++) {
            if (control.paused) throw new Error('Upload paused. Select the same file to resume.');
            const blob = file.slice(part * 4194304, Math.min(file.size, (part + 1) * 4194304));
            const digest = new Uint8Array(
                await crypto.subtle.digest('SHA-256', await blob.arrayBuffer()),
            );
            const hash = [...digest].map((byte) => byte.toString(16).padStart(2, '0')).join('');
            if (parts.has(part) && parts.get(part).sha256 !== hash)
                throw new Error(
                    'This file differs from the paused upload. Choose the original file or discard the upload.',
                );
            if (!parts.has(part)) {
                const url = new URL(session.url);
                url.searchParams.set('part', String(part));
                for (let attempt = 0; ; attempt++) {
                    try {
                        await uploadRequest(
                            'PUT',
                            url.href,
                            blob,
                            {
                                'Content-Type': 'application/octet-stream',
                                'X-Chunk-SHA256': hash,
                            },
                            control,
                        );
                        break;
                    } catch (error) {
                        if (
                            control.paused ||
                            attempt >= 2 ||
                            (error.status &&
                                error.status < 500 &&
                                error.status !== 408)
                        )
                            throw error;
                        state = await uploadRequest('GET', session.url, null, {}, control);
                        parts = validateState(state);
                        if (parts.has(part)) {
                            if (parts.get(part).sha256 !== hash)
                                throw new Error('The saved upload differs from this file.');
                            break;
                        }
                    }
                }
            }
            acknowledged += blob.size;
            onProgress(Math.floor((acknowledged / file.size) * 100));
        }
        let result;
        if (state.status === 'complete') result = { ok: true, file: state.file };
        else {
            try {
                result = await uploadRequest(
                    'POST',
                    session.url,
                    JSON.stringify({ action: 'complete' }),
                    { 'Content-Type': 'application/json' },
                    control,
                );
            } catch (error) {
                if (control.paused) throw error;
                const check = await uploadRequest('GET', session.url, null, {}, control);
                validateState(check);
                if (check.status !== 'complete') throw error;
                result = { ok: true, file: check.file };
            }
        }
        if (
            !result.file ||
            result.file.size !== file.size ||
            !/^[a-f0-9]{64}$/.test(result.file.hash)
        )
            throw new Error('The server could not confirm the saved file. Retry to check it.');
        savedUpload(key, null);
        return result;
    }
    async function uploadFiles(list) {
        if (uploading || !list.length) return;
        if (!navigator.onLine) {
            notify('You are offline. Reconnect to upload files.', 'error');
            return;
        }
        document.querySelectorAll('.upload-menu[open]').forEach((menu) => (menu.open = false));
        uploading = true;
        if (directoryButton) directoryButton.disabled = true;
        uploadZone.setAttribute('aria-disabled', 'true');
        $('uploadFolder').disabled = true;
        const folder = $('uploadFolder').value,
            files = [...list],
            host = $('uploadProgress');
        let succeeded = 0;
        const summary = notify(
            `Uploading ${files.length} ${files.length === 1 ? 'file' : 'files'} to ${folder}.`,
            'info',
            host,
        );
        try {
            const capabilities = await uploadCapabilities();
            for (const file of files) {
                const item = document.createElement('div');
                item.className = 'alert alert-info upload-item';
                const label = document.createElement('span');
                label.className = 'upload-name';
                label.textContent = file.webkitRelativePath || file.name;
                const status = document.createElement('span');
                status.textContent = 'Waiting…';
                const progress = document.createElement('progress');
                progress.max = 100;
                progress.value = 0;
                progress.setAttribute('aria-label', `Upload ${file.name}`);
                const control = { paused: false, abort: null };
                const pause = document.createElement('button');
                pause.type = 'button';
                pause.className = 'btn btn-secondary';
                pause.textContent = 'Pause';
                pause.addEventListener('click', () => {
                    control.paused = true;
                    control.abort?.();
                    pause.disabled = true;
                });
                item.append(label, status, progress, pause);
                host.append(item);
                try {
                    if (file.size > capabilities.max_size)
                        throw new Error('The file exceeds the configured size limit.');
                    status.textContent = 'Uploading…';
                    await sendFile(
                        file,
                        folder,
                        (percent) => {
                            progress.value = percent;
                            status.textContent =
                                percent === 100 ? 'Checking file…' : `Uploading… ${percent}%`;
                        },
                        control,
                    );
                    succeeded++;
                    progress.value = 100;
                    status.textContent = 'Uploaded.';
                    item.className = 'alert alert-success upload-item';
                } catch (error) {
                    item.className = 'alert alert-error upload-item';
                    item.role = 'alert';
                    status.textContent = error.message;
                    progress.hidden = true;
                    const retry = document.createElement('button');
                    retry.type = 'button';
                    retry.className = 'btn btn-secondary';
                    retry.textContent = 'Retry upload';
                    retry.addEventListener('click', () => {
                        if (uploading) {
                            notify('Wait for the current uploads to finish.', 'info', host);
                            return;
                        }
                        item.remove();
                        uploadFiles([file]);
                    });
                    item.append(retry);
                    const key = uploadKey(file, folder);
                    if (savedUpload(key)) {
                        const discard = document.createElement('button');
                        discard.type = 'button';
                        discard.className = 'btn btn-secondary';
                        discard.textContent = 'Discard upload';
                        discard.addEventListener('click', async () => {
                            if (uploading) return;
                            discard.disabled = true;
                            try {
                                const pending = savedUpload(key);
                                if (pending)
                                    await uploadRequest('DELETE', uploadEndpoint(pending.url));
                                savedUpload(key, null);
                                retry.disabled = true;
                                status.textContent = 'Upload discarded. Saved files were kept.';
                            } catch (error) {
                                status.textContent = error.message;
                                discard.disabled = false;
                            }
                        });
                        item.append(discard);
                    }
                } finally {
                    pause.disabled = true;
                    control.abort = null;
                }
            }
        } catch (error) {
            notify(error.message, 'error', host);
        } finally {
            uploading = false;
            if (directoryButton) directoryButton.disabled = false;
            if (directoryInput) directoryInput.value = '';
            fileInput.value = '';
            uploadZone.removeAttribute('aria-disabled');
            $('uploadFolder').disabled = false;
            summary.textContent = `Upload complete: ${succeeded} of ${files.length} files uploaded.`;
            if (succeeded === files.length && succeeded > 0) {
                reload(`${succeeded} ${succeeded === 1 ? 'file' : 'files'} uploaded.`);
                return;
            }
            const refresh = document.createElement('button');
            refresh.type = 'button';
            refresh.className = 'btn btn-primary';
            refresh.textContent = 'Refresh files';
            refresh.addEventListener('click', () => {
                if (!uploading) reload('File list refreshed.');
            });
            summary.append(document.createElement('br'), refresh);
            summary.append(
                document.createTextNode(
                    ' Refresh to see uploaded files and current storage usage.',
                ),
            );
        }
    }
    document.querySelectorAll('[data-agent-profile]').forEach((b) =>
        b.addEventListener('click', () => {
            const profile = b.dataset.agentProfile;
            for (const key of [
                'can_read',
                'can_write',
                'can_manage',
                'can_delete',
                'can_repo_create',
            ])
                agentForm.elements.namedItem(key).checked =
                    key === 'can_read' ||
                    profile === 'full' ||
                    (profile === 'work' && key !== 'can_delete' && key !== 'can_repo_create');
        }),
    );
    document.querySelectorAll('.btn-rename-file,.btn-copy-file').forEach((b) =>
        b.addEventListener('click', () => {
            const f = $('fileRenameForm');
            f.elements.file_id.value = b.dataset.fileId;
            f.elements.new_name.value = b.classList.contains('btn-copy-file')
                ? 'Copy-' + b.dataset.fileName
                : b.dataset.fileName;
            f.elements.action.value = b.classList.contains('btn-copy-file')
                ? 'copy_file'
                : 'rename_file';
            $('fileRenameTitle').textContent = b.classList.contains('btn-copy-file')
                ? 'Copy file'
                : 'Rename file';
            f.querySelector('[type="submit"]').textContent = b.classList.contains('btn-copy-file')
                ? 'Copy'
                : 'Rename';
            openModal($('fileRenameModal'));
        }),
    );
    document.querySelectorAll('.btn-move-folder').forEach((b) =>
        b.addEventListener('click', () => {
            const f = $('folderMoveForm');
            f.elements.source.value = b.dataset.folderPath;
            f.elements.destination.value = b.dataset.folderPath;
            openModal($('folderMoveModal'));
        }),
    );
    for (const [id, message] of [
        ['fileRenameForm', 'File saved.'],
        ['folderMoveForm', 'Folder moved.'],
    ])
        $(id)?.addEventListener('submit', (e) => {
            e.preventDefault();
            submit($(id), () => reload(message));
        });
    document.querySelectorAll('.btn-image-preview').forEach((button) =>
        button.addEventListener('click', () => {
            let modal = $('imagePreviewModal');
            if (!modal) {
                modal = document.createElement('dialog');
                modal.id = 'imagePreviewModal';
                modal.className = 'modal';
                modal.setAttribute('aria-labelledby', 'imagePreviewTitle');
                modal.tabIndex = -1;
                const content = document.createElement('div');
                content.className = 'modal-content image-preview';
                const close = document.createElement('button');
                close.type = 'button';
                close.className = 'modal-close';
                close.setAttribute('aria-label', 'Close image preview');
                close.textContent = '×';
                close.onclick = closeModal;
                const title = document.createElement('h2');
                title.id = 'imagePreviewTitle';
                const image = document.createElement('img');
                image.id = 'imagePreviewImage';
                const link = document.createElement('a');
                link.id = 'imagePreviewDownload';
                link.className = 'btn btn-secondary';
                link.textContent = 'Download original';
                content.append(close, title, image, link);
                modal.append(content);
                modal.addEventListener('click', (e) => {
                    if (e.target === modal) closeModal();
                });
                modal.addEventListener('cancel', (e) => {
                    e.preventDefault();
                    closeModal();
                });
                document.body.append(modal);
            }
            $('imagePreviewTitle').textContent = button.dataset.fileName;
            $('imagePreviewImage').alt = button.dataset.fileName;
            $('imagePreviewImage').src =
                'download.php?id=' + encodeURIComponent(button.dataset.fileId);
            $('imagePreviewDownload').href = $('imagePreviewImage').src;
            openModal(modal);
        }),
    );
    document.querySelectorAll('.btn-preview').forEach((b) =>
        b.addEventListener('click', async () => {
            const data = new FormData();
            data.set('csrf_token', CSRF_TOKEN);
            data.set('action', 'read_text');
            data.set('file_id', b.dataset.fileId);
            b.disabled = true;
            try {
                const result = await api(data),
                    f = $('textForm');
                f.elements.file_id.value = b.dataset.fileId;
                f.elements.expected_hash.value = result.hash;
                f.elements.content.value = result.text;
                textOriginal = result.text;
                if (f.elements.line_endings) f.elements.line_endings.value = 'preserve';
                $('newTextName').hidden = true;
                f.dataset.dirty = 'false';
                $('textTitle').textContent = result.name;
                openModal($('textModal'));
                returnFocus = b;
            } catch (error) {
                const message = notify(error.message, 'error');
                const link = document.createElement('a');
                link.href = 'download.php?id=' + encodeURIComponent(b.dataset.fileId);
                link.textContent = ' Download file';
                message?.append(link);
            } finally {
                b.disabled = false;
            }
        }),
    );
    $('newTextBtn')?.addEventListener('click', () => {
        const f = $('textForm');
        f.reset();
        textOriginal = null;
        f.elements.file_id.value = '';
        f.elements.expected_hash.value = '';
        f.dataset.dirty = 'false';
        $('newTextName').hidden = false;
        $('textTitle').textContent = 'New text or code file';
        openModal($('textModal'));
    });
    $('textForm')?.elements.line_endings?.addEventListener('change', () => {
        $('textForm').dataset.dirty = 'true';
    });
    $('textForm')?.elements.content.addEventListener('input', () => {
        $('textForm').dataset.dirty = 'true';
    });
    $('textForm')?.addEventListener('submit', (e) => {
        e.preventDefault();
        const form = $('textForm');
        submit(
            form,
            () => {
                form.dataset.dirty = 'false';
                reload('File saved.');
            },
            (data) => {
                let value = form.elements.content.value;
                const mode = form.elements.line_endings?.value || 'preserve',
                    normalize = (text) => text.replace(/\r\n?|\n/g, '\n');
                if (mode === 'preserve' && textOriginal !== null) {
                    if (value === normalize(textOriginal)) value = textOriginal;
                    else {
                        const endings = [...new Set(textOriginal.match(/\r\n|\r|\n/g) || [])];
                        if (endings.length > 1)
                            throw Error(
                                'This file has mixed line endings. Choose LF or CRLF explicitly.',
                            );
                        value = value.replace(/\n/g, endings[0] || '\n');
                    }
                } else if (mode === 'crlf') value = normalize(value).replace(/\n/g, '\r\n');
                else value = normalize(value);
                data.set('action', 'save_text_exact');
                data.delete('content');
                data.delete('line_endings');
                data.set('content_json', JSON.stringify(value));
            },
        );
    });
    window.addEventListener('beforeunload', (e) => {
        if (uploading || tokenPending || $('textForm')?.dataset.dirty === 'true') {
            e.preventDefault();
            e.returnValue = '';
        }
    });
})();
