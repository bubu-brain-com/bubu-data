const fs = require('node:fs');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const { Window } = require('happy-dom');
const CHUNK = 4194304,
    MAX = 5368709120;
const results = [];
const hash = (bytes) => crypto.createHash('sha256').update(bytes).digest('hex');
const wait = async (predicate) => {
    for (let i = 0; i < 500; i++) {
        if (predicate()) return;
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
    throw Error('UI did not reach expected state');
};
function fixture(options = {}) {
    const w = new Window({
        url: 'https://example.test/dashboard.php?tab=files',
        settings: {
            enableJavaScriptEvaluation: false,
            disableCSSFileLoading: true,
            disableJavaScriptFileLoading: true,
        },
    });
    w.document.write(fs.readFileSync('tests/rendered/files.html', 'utf8'));
    w.document.querySelectorAll('script, link').forEach(node => node.remove());
    Object.defineProperty(w, 'crypto', { value: crypto.webcrypto });
    w.HTMLElement.prototype.getClientRects = () => [{ width: 100, height: 44 }];
    const state = {
        parts: new Map(),
        putCalls: [],
        starts: 0,
        completes: 0,
        complete: false,
        deleted: false,
        held: false,
        slices: [],
        urls: [],
    };
    const source = Buffer.alloc(CHUNK * 2 + 17, 0x97);
    source.write('Synthetic English upload fixture');
    const file = new File([source], 'media.bin', { lastModified: 1 });
    file.arrayBuffer = () => {
        throw Error('Whole-file allocation is forbidden');
    };
    const originalSlice = file.slice.bind(file);
    file.slice = (start, end) => {
        state.slices.push(end - start);
        return originalSlice(start, end);
    };
    const parts = () =>
        [...state.parts].map(([part, bytes]) => ({
            part,
            size: bytes.length,
            sha256: options.badSavedHash ? '0'.repeat(64) : hash(bytes),
        }));
    const savedFile = () => ({
        id: 'file',
        name: file.name,
        size: file.size,
        hash: hash(Buffer.concat([...state.parts.values()])),
    });
    async function route(method, url, body, headers) {
        assert.equal(url.origin, 'https://example.test');
        state.urls.push(url.href);
        if (url.pathname === '/api.php') {
            const form = typeof body === 'string' ? new URLSearchParams(body) : body;
            assert.equal(form.get('csrf_token'), 'synthetic');
            if (form.get('action') === 'upload_capabilities')
                return { ok: true, max_size: MAX, chunk_size: CHUNK, inline_max_size: 5242880 };
            if (form.get('action') === 'upload_start') {
                state.starts++;
                assert.equal(Number(form.get('size')), file.size);
                return {
                    ok: true,
                    upload: {
                        protocol: 'chunks-v1',
                        artifact_id: 'lu_test',
                        upload_url: 'https://uploads.example.test:8443/large-upload.php?t=synthetic',
                        size: file.size,
                        chunk_size: CHUNK,
                        max_size: MAX,
                    },
                };
            }
            throw Error('Unexpected API action');
        }
        assert.equal(url.pathname, '/large-upload.php');
        if (method === 'GET')
            return {
                ok: true,
                protocol: 'chunks-v1',
                artifact_id: 'lu_test',
                size: file.size,
                chunk_size: CHUNK,
                max_size: MAX,
                status: state.complete ? 'complete' : 'open',
                parts: parts(),
                file: state.complete ? savedFile() : null,
            };
        if (method === 'PUT') {
            if (options.throttleFirst && !state.throttled) {
                state.throttled = true;
                state.throttledAt = Date.now();
                return { statusCode: 429, retryAfter: '1', error: 'Retry after one second.' };
            }
            if (options.throttleFirst) assert(Date.now() - state.throttledAt >= 950);
            const part = Number(url.searchParams.get('part'));
            const data = Buffer.from(await body.arrayBuffer());
            assert(data.length <= CHUNK);
            assert.equal(headers['x-chunk-sha256'], hash(data));
            state.putCalls.push(part);
            state.parts.set(part, data);
            if (options.holdFirst && !state.held) {
                state.held = true;
                return { hold: true };
            }
            return { statusCode: 204 };
        }
        if (method === 'POST') {
            assert.equal(JSON.parse(body).action, 'complete');
            state.completes++;
            assert.deepEqual(Buffer.concat([...state.parts.values()]), source);
            state.complete = true;
            return options.loseComplete ? { lost: true } : { ok: true, file: savedFile() };
        }
        if (method === 'DELETE') {
            state.parts.clear();
            state.deleted = true;
            return { ok: true };
        }
        throw Error('Unexpected request method');
    }
    w.XMLHttpRequest = class {
        constructor() {
            this.upload = {};
            this.headers = {};
            this.aborted = false;
        }
        open(method, url) {
            this.method = method;
            this.url = new URL(url, w.location.href);
        }
        setRequestHeader(name, value) {
            this.headers[name.toLowerCase()] = value;
        }
        getResponseHeader(name) {
            return name.toLowerCase() === 'retry-after' ? this.retryAfter : null;
        }
        send(body) {
            route(this.method, this.url, body, this.headers)
                .then((reply) => {
                    if (this.aborted || reply.hold) return;
                    if (reply.lost) {
                        this.onerror();
                        return;
                    }
                    this.retryAfter = reply.retryAfter || null;
                    this.status = reply.statusCode || 200;
                    this.responseText = this.status === 204 ? '' : JSON.stringify(reply);
                    this.onload();
                })
                .catch((error) => {
                    state.error = error;
                    this.onerror?.();
                });
        }
        abort() {
            this.aborted = true;
            this.onabort?.();
        }
    };
    w.eval(
        'const CSRF_TOKEN="synthetic",API_URL="api.php",VAULT_CUSTOMER="qa-large",MAX_UPLOAD_BYTES=5242880;' +
            fs.readFileSync('bubu-data/assets/app.js', 'utf8'),
    );
    const input = w.document.getElementById('fileInput');
    function select(selected = file) {
        Object.defineProperty(input, 'files', { value: [selected], configurable: true });
        input.dispatchEvent(new w.Event('change'));
    }
    const button = (name) =>
        [...w.document.querySelectorAll('button')].find((b) => b.textContent === name);
    return { w, state, file, select, button };
}
async function check(test, fn) {
    await fn();
    results.push({ test, status: 'pass' });
}
(async () => {
    await check(
        'Browser uploads beyond legacy limit with bounded slices, hashes and same-origin requests',
        async () => {
            const f = fixture();
            try {
                f.select();
                await wait(() => f.w.document.body.textContent.includes('Uploaded.'));
                assert.equal(f.state.error, undefined);
                assert.deepEqual(f.state.putCalls, [0, 1, 2]);
                assert(f.state.slices.every((size) => size <= CHUNK));
                assert.equal(f.state.completes, 1);
            } finally {
                f.w.close();
            }
        },
    );
    await check(
        'Pause and retry verify existing chunks without starting or uploading them again',
        async () => {
            const f = fixture({ holdFirst: true });
            try {
                f.select();
                await wait(() => f.state.held);
                f.button('Pause').click();
                await wait(() => f.button('Retry upload'));
                f.button('Retry upload').click();
                await wait(() => f.w.document.body.textContent.includes('Uploaded.'));
                assert.equal(f.state.error, undefined);
                assert.equal(f.state.starts, 1);
                assert.deepEqual(f.state.putCalls, [0, 1, 2]);
            } finally {
                f.w.close();
            }
        },
    );
    await check(
        'A mismatching resumed file is refused and an unfinished upload can be discarded',
        async () => {
            const f = fixture({ holdFirst: true, badSavedHash: true });
            try {
                f.select();
                await wait(() => f.state.held);
                f.button('Pause').click();
                await wait(() => f.button('Retry upload'));
                f.button('Retry upload').click();
                await wait(() =>
                    f.w.document.body.textContent.includes('differs from the paused upload'),
                );
                assert.deepEqual(f.state.putCalls, [0]);
                f.button('Discard upload').click();
                await wait(() => f.state.deleted);
                assert.equal(f.state.complete, false);
            } finally {
                f.w.close();
            }
        },
    );
    await check(
        'Lost completion acknowledgment resolves from status without a duplicate save',
        async () => {
            const f = fixture({ loseComplete: true });
            try {
                f.select();
                await wait(() => f.w.document.body.textContent.includes('Uploaded.'));
                assert.equal(f.state.completes, 1);
                assert.equal(f.state.starts, 1);
            } finally {
                f.w.close();
            }
        },
    );
    await check('HTTP 429 waits for Retry-After before continuing the same upload', async () => {
        const f = fixture({ throttleFirst: true });
        try {
            f.select();
            await wait(() => f.w.document.body.textContent.includes('Uploaded.'));
            assert.equal(f.state.error, undefined);
            assert.equal(f.state.starts, 1);
            assert.deepEqual(f.state.putCalls, [0, 1, 2]);
        } finally { f.w.close(); }
    });
    await check('Pausing a throttled upload cancels its pending automatic retry', async () => {
        const f = fixture({ throttleFirst: true });
        try {
            f.select();
            await wait(() => f.state.throttled);
            f.button('Pause').click();
            await wait(() => f.button('Retry upload'));
            await new Promise(resolve => setTimeout(resolve, 1150));
            assert.deepEqual(f.state.putCalls, []);
            assert.equal(f.state.complete, false);
        } finally { f.w.close(); }
    });
    await check('A file beyond 5 GiB is refused before a reservation or data request', async () => {
        const f = fixture();
        try {
            f.select({ name: 'oversize.bin', size: MAX + 1, lastModified: 1 });
            await wait(() =>
                f.w.document.body.textContent.includes('exceeds the configured size limit'),
            );
            assert.equal(f.state.starts, 0);
            assert.equal(f.state.putCalls.length, 0);
        } finally {
            f.w.close();
        }
    });
    fs.writeFileSync(
        'qa-large-upload-ui.json',
        JSON.stringify(
            {
                scope: 'Browser protocol/DOM tests with a simulated backend; not Linux or 5 GiB transfer evidence.',
                results,
            },
            null,
            2,
        ),
    );
    console.log(JSON.stringify(results));
})().catch((error) => {
    console.error(error.stack);
    process.exitCode = 1;
});
