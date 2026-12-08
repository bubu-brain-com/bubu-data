const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const http = require('node:http');
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const { Writable } = require('node:stream');
const C = 4194304,
    MAX = 5368709120;
const results = [];
(async () => {
    const { streamObjectResponse } = await import('../runtime/stream-object.mjs');
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'bubu-stream-'));
    const customer = 'a'.repeat(64),
        object = 'b'.repeat(32),
        big = 'c'.repeat(32);
    const dir = path.join(root, 'data/large-objects', customer, object);
    const bigDir = path.join(root, 'data/large-objects', customer, big);
    fs.mkdirSync(dir, { recursive: true });
    fs.mkdirSync(bigDir, { recursive: true });
    const leaseDir = path.join(root, 'data', 'large-leases');
    fs.mkdirSync(leaseDir);
    const first = Buffer.alloc(C, 0x97),
        last = Buffer.from('English tail.');
    fs.writeFileSync(path.join(dir, '0.part'), first);
    fs.writeFileSync(path.join(dir, '1.part'), last);
    fs.writeFileSync(path.join(bigDir, '1279.part'), Buffer.alloc(C, 0x3c));
    const size = C + last.length;
    function descriptor(offset = 0, length = size, total = size, key = object) {
        const status = offset === 0 && length === total ? 200 : 206;
        const headers = {
            'content-type': 'application/octet-stream',
            'content-disposition': 'attachment; filename="test.bin"',
            'content-length': String(length),
            'accept-ranges': 'bytes',
        };
        if (status === 206)
            headers['content-range'] = `bytes ${offset}-${offset + length - 1}/${total}`;
        return {
            kind: 'bubu-object-v1',
            customer_key: customer,
            object_key: key,
            lease_id: 'e'.repeat(32),
            lease_ttl: 120,
            chunk_size: C,
            size: total,
            offset,
            length,
            status,
            headers,
        };
    }
    const routes = {
        '/full': descriptor(),
        '/cross': descriptor(C - 5, 13),
        '/big-range': descriptor(MAX - 100, 100, MAX, big),
        '/invalid': { ...descriptor(), object_key: '../outside' },
        '/bad-range': { ...descriptor(), offset: MAX },
        '/symbolic': descriptor(0, C),
    };
    const server = http.createServer(async (req, res) => {
        try {
            const d = routes[req.url];
            if (/^[a-f0-9]{64}$/.test(d.customer_key) && /^[a-f0-9]{32}$/.test(d.object_key))
                fs.writeFileSync(
                    path.join(leaseDir, `${d.customer_key}-${d.object_key}-${d.lease_id}.lease`),
                    '',
                );
            await streamObjectResponse(routes[req.url], res, root, req.method);
        } catch (_) {
            if (!res.headersSent) {
                res.writeHead(500);
                res.end('Invalid object');
            } else res.destroy();
        }
    });
    try {
        await new Promise((resolve, reject) => {
            server.once('error', reject);
            server.listen(0, '127.0.0.1', resolve);
        });
        const base = `http://127.0.0.1:${server.address().port}`;
        async function get(url, method = 'GET') {
            return new Promise((resolve, reject) => {
                const request = http.request(base + url, { method }, (response) => {
                    const chunks = [];
                    response.on('data', (chunk) => chunks.push(chunk));
                    response.on('end', () =>
                        resolve({
                            status: response.statusCode,
                            headers: response.headers,
                            bytes: Buffer.concat(chunks),
                        }),
                    );
                    response.on('error', reject);
                });
                request.on('error', reject);
                request.end();
            });
        }
        async function check(test, fn) {
            await fn();
            results.push({ test, status: 'pass' });
        }
        await check(
            'Private object reaches real HTTP response with exact bytes and SHA256',
            async () => {
                const r = await get('/full');
                assert.equal(r.status, 200);
                assert.deepEqual(r.bytes, Buffer.concat([first, last]));
                assert.equal(
                    crypto.createHash('sha256').update(r.bytes).digest('hex'),
                    crypto
                        .createHash('sha256')
                        .update(Buffer.concat([first, last]))
                        .digest('hex'),
                );
            },
        );
        await check(
            'Range crossing a chunk boundary returns exact bytes and Content-Range',
            async () => {
                const r = await get('/cross');
                assert.equal(r.status, 206);
                assert.equal(r.headers['content-range'], `bytes ${C - 5}-${C + 7}/${size}`);
                assert.deepEqual(
                    r.bytes,
                    Buffer.concat([first.subarray(C - 5), last.subarray(0, 8)]),
                );
            },
        );
        await check(
            '5 GiB logical offset remains exact without allocating a multi-GB fixture',
            async () => {
                const r = await get('/big-range');
                assert.equal(r.status, 206);
                assert.equal(r.headers['content-range'], `bytes ${MAX - 100}-${MAX - 1}/${MAX}`);
                assert.deepEqual(r.bytes, Buffer.alloc(100, 0x3c));
            },
        );
        await check('HEAD retains full length and sends no file body', async () => {
            const r = await get('/full', 'HEAD');
            assert.equal(r.status, 200);
            assert.equal(r.headers['content-length'], String(size));
            assert.equal(r.bytes.length, 0);
        });
        await check(
            'Unsafe storage identifiers and inconsistent ranges fail before streaming',
            async () => {
                assert.equal((await get('/invalid')).status, 500);
                assert.equal((await get('/bad-range')).status, 500);
            },
        );
        await check('Symbolic-link chunks are refused', async () => {
            const alias = 'd'.repeat(32),
                aliasDir = path.join(root, 'data/large-objects', customer, alias);
            fs.mkdirSync(aliasDir);
            fs.symlinkSync(path.join(dir, '0.part'), path.join(aliasDir, '0.part'));
            routes['/symbolic'] = descriptor(0, C, C, alias);
            assert.equal((await get('/symbolic')).status, 500);
        });
        await check('Disconnect releases exactly the active stream lease', async () => {
            const d = descriptor();
            const lease = path.join(
                leaseDir,
                `${d.customer_key}-${d.object_key}-${d.lease_id}.lease`,
            );
            fs.writeFileSync(lease, '');
            let sawLiveLease = false;
            const sink = new Writable({
                highWaterMark: 1,
                write(_chunk, _encoding, done) {
                    sawLiveLease = fs.existsSync(lease);
                    this.destroy(Error('Synthetic client disconnected'));
                    done();
                },
            });
            sink.writeHead = () => {};
            await assert.rejects(streamObjectResponse(d, sink, root), /disconnected|premature/i);
            assert(sawLiveLease);
            assert.equal(fs.existsSync(lease), false);
        });
        await check('A symlink lease is rejected without touching its target', async () => {
            const d = descriptor();
            const lease = path.join(
                leaseDir,
                `${d.customer_key}-${d.object_key}-${d.lease_id}.lease`,
            );
            const target = path.join(root, 'outside-lease.txt');
            fs.writeFileSync(target, 'UNCHANGED');
            fs.symlinkSync(target, lease);
            const sink = new Writable({
                write(_chunk, _encoding, done) {
                    done();
                },
            });
            sink.writeHead = () => {
                throw Error('Headers must not be sent');
            };
            await assert.rejects(streamObjectResponse(d, sink, root), /Invalid stream lease/);
            assert.equal(fs.readFileSync(target, 'utf8'), 'UNCHANGED');
            fs.unlinkSync(lease);
        });
        if (process.argv.includes('--slow-lease'))
            await check(
                'Lease heartbeat advances while the main Node thread is blocked for 35 seconds',
                async () => {
                    const d = descriptor();
                    const lease = path.join(
                        leaseDir,
                        `${d.customer_key}-${d.object_key}-${d.lease_id}.lease`,
                    );
                    fs.writeFileSync(lease, '');
                    let advanced = false;
                    const sink = new Writable({
                        highWaterMark: 1,
                        write(_chunk, _encoding, done) {
                            const before = fs.statSync(lease).mtimeMs;
                            Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 35000);
                            advanced = fs.statSync(lease).mtimeMs > before + 20000;
                            this.destroy(Error('Synthetic client disconnected'));
                            done();
                        },
                    });
                    sink.writeHead = () => {};
                    await assert.rejects(
                        streamObjectResponse(d, sink, root),
                        /disconnected|premature/i,
                    );
                    assert(advanced, 'Independent heartbeat must outlive a blocked main thread');
                    assert.equal(fs.existsSync(lease), false);
                },
            );
        fs.writeFileSync(
            'qa-stream-object.json',
            JSON.stringify(
                {
                    scope: 'Local Node real-HTTP object/range tests; the 5 GiB case uses only its final range, not a full Linux transfer.',
                    results,
                },
                null,
                2,
            ),
        );
        console.log(JSON.stringify(results));
    } finally {
        await new Promise((resolve) => server.close(resolve));
        fs.rmSync(root, { recursive: true, force: true });
    }
})().catch((error) => {
    console.error(error.stack);
    process.exitCode = 1;
});
