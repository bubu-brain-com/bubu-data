// Serve the PHP application with persistent WASM state.
import fs from 'node:fs';
import path from 'node:path';
import http from 'node:http';
import https from 'node:https';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { PHP, PHPRequestHandler, setPhpIniEntries } from '@php-wasm/universal';
import { loadNodeRuntime, createNodeFsMountHandler } from '@php-wasm/node';
import { streamObjectResponse } from './stream-object.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const priv = path.join(root, 'private');
const cfg = JSON.parse(fs.readFileSync(path.join(priv, 'host.json'), 'utf8'));
const source = path.join(root, 'bubu-data');
for (const name of ['config.php', 'data/vault.db']) {
    if (!fs.existsSync(path.join(priv, name)))
        throw new Error('Existing private DATA configuration and database required');
}
fs.mkdirSync(path.join(priv, 'sessions'), { recursive: true, mode: 0o700 });
const php = new PHP(
    await loadNodeRuntime('8.3', { emscriptenOptions: { processId: process.pid } }),
);
php.defineConstant('BUBU_DATA_STREAM_DESCRIPTOR', true);
// Explicit process-environment bridge for the env-backed private PHP template.
// Do not forward arbitrary process variables or values from request headers.
for (const name of [
    'BUBU_DATA_DOMAIN',
    'BUBU_DATA_URL',
    'BUBU_DATA_APP_SECRET',
    'BUBU_DATA_ADMIN_PASSWORD_HASH',
]) {
    if (process.env[name] !== undefined) php.defineConstant(name, process.env[name]);
}
await php.mount('/app/bubu-data', createNodeFsMountHandler(source));
await php.mount('/app/private', createNodeFsMountHandler(priv));
await setPhpIniEntries(php, {
    'session.save_path': '/app/private/sessions',
    upload_max_filesize: '5M',
    post_max_size: '8M',
    memory_limit: '128M',
    max_execution_time: '30',
    display_errors: '0',
    log_errors: '1',
    error_log: '/app/private/php-errors.log',
    expose_php: '0',
});
const lanUrl = `https://${cfg.lanHost}:${cfg.lanPort}`;
const localUrl = `http://localhost:${cfg.localPort}`;
const handlers = {
    lan: new PHPRequestHandler({
        php,
        documentRoot: '/app/bubu-data',
        absoluteUrl: lanUrl,
        cookieStore: false,
    }),
    local: new PHPRequestHandler({
        php,
        documentRoot: '/app/bubu-data',
        absoluteUrl: localUrl,
        cookieStore: false,
    }),
};
const paths = new Set([
    '/',
    '/admin.php',
    '/index.php',
    '/dashboard.php',
    '/api.php',
    '/mcp.php',
    '/download.php',
    '/large-upload.php',
    '/repository-download.php',
    '/vault-archive.php',
    '/repository-archive.php',
    '/audit-download.php',
    '/upload.php',
    '/manifest.json',
    '/sw.js',
]);
let queue = Promise.resolve(),
    stopping = false,
    bufferedBodies = 0,
    activeDownloads = 0;
function route(kind) {
    return async (req, res) => {
        const peers = kind === 'local' ? ['127.0.0.1', '::1'] : cfg.allowedPeers;
        const hosts =
            kind === 'local'
                ? [`localhost:${cfg.localPort}`, `127.0.0.1:${cfg.localPort}`]
                : [`${cfg.lanHost}:${cfg.lanPort}`];
        if (!peers.includes(req.socket.remoteAddress) || !hosts.includes(req.headers.host)) {
            res.writeHead(403);
            res.end();
            return;
        }
        if (stopping) {
            res.writeHead(503);
            res.end();
            return;
        }
        if (!['GET', 'HEAD', 'POST', 'PUT', 'DELETE'].includes(req.method)) {
            res.writeHead(405, { Allow: 'GET, HEAD, POST, PUT, DELETE' });
            res.end();
            return;
        }
        let url, pathname;
        try {
            url = new URL(req.url, 'http://local');
            pathname = decodeURIComponent(url.pathname);
        } catch {
            res.writeHead(400);
            res.end();
            return;
        }
        if (
            (req.method === 'PUT' && !['/upload.php', '/large-upload.php'].includes(pathname)) ||
            (req.method === 'DELETE' && pathname !== '/large-upload.php')
        ) {
            res.writeHead(405, { Allow: 'GET, HEAD, POST' });
            res.end();
            return;
        }
        if (pathname === '/healthz') {
            if (!['GET', 'HEAD'].includes(req.method)) {
                res.writeHead(405, { Allow: 'GET, HEAD' });
                res.end();
                return;
            }
            res.writeHead(200, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
            res.end(JSON.stringify({ ready: true, service: 'bubu-data', pid: process.pid }));
            return;
        }
        if (
            pathname.includes('..') ||
            pathname.includes('\\') ||
            pathname.includes('\0') ||
            pathname.split('/').some((s) => s.startsWith('.')) ||
            (!pathname.startsWith('/assets/') && !paths.has(pathname))
        ) {
            res.writeHead(404);
            res.end();
            return;
        }
        const downloadRequest = pathname === '/download.php' && req.method === 'GET';
        if (downloadRequest && activeDownloads >= 4) {
            res.writeHead(503, { 'Retry-After': '1' });
            res.end('Too many downloads. Retry shortly.');
            return;
        }
        const bodyRequest =
            !['GET', 'HEAD'].includes(req.method) ||
            Number(req.headers['content-length'] || 0) > 0 ||
            !!req.headers['transfer-encoding'];
        if (
            bodyRequest &&
            (bufferedBodies >= 4 || Number(req.headers['content-length'] || 0) > 8388608)
        ) {
            res.writeHead(bufferedBodies >= 4 ? 503 : 413, {
                'Retry-After': '1',
                Connection: 'close',
            });
            res.end();
            return;
        }
        if (bodyRequest) bufferedBodies++;
        if (downloadRequest) activeDownloads++;
        try {
            const parts = [];
            let n = 0;
            try {
                for await (const b of req) {
                    n += b.length;
                    if (n > 8388608) {
                        res.writeHead(413, { Connection: 'close' });
                        res.end();
                        return;
                    }
                    parts.push(b);
                }
            } catch {
                res.destroy();
                return;
            }
            const job = async () => {
                try {
                    const headers = Object.fromEntries(
                        Object.entries(req.headers).filter(
                            ([k]) =>
                                ![
                                    'host',
                                    'connection',
                                    'content-length',
                                    'x-forwarded-proto',
                                    'x-forwarded-host',
                                ].includes(k),
                        ),
                    );
                    headers['content-length'] = String(n);
                    return await handlers[kind].request({
                        url: url.pathname + url.search,
                        method: req.method,
                        headers,
                        body: parts.length ? new Uint8Array(Buffer.concat(parts)) : undefined,
                    });
                } catch (e) {
                    throw e;
                }
            };
            const pending = queue.then(job, job);
            queue = pending.then(
                () => {},
                () => {},
            );
            const r = await pending;
            const contentType =
                Object.entries(r.headers).find(
                    ([k]) => k.toLowerCase() === 'content-type',
                )?.[1]?.[0] || '';
            if (contentType.split(';')[0].trim() === 'application/vnd.bubu.stream+json') {
                if (pathname !== '/download.php' || r.bytes.length > 1048576)
                    throw Error('Invalid internal stream response');
                const descriptor = JSON.parse(r.text);
                try {
                    await streamObjectResponse(descriptor, res, priv, req.method);
                } finally {
                    if (
                        typeof descriptor.customer_key === 'string' &&
                        typeof descriptor.object_key === 'string' &&
                        /^[a-f0-9]{64}$/.test(descriptor.customer_key) &&
                        /^[a-f0-9]{32}$/.test(descriptor.object_key)
                    ) {
                        const collect = async () => {
                            const result = await php.run({
                                code: `<?php
require_once '/app/bubu-data/bootstrap.php';
require_once '/app/bubu-data/lib/file-objects.php';
FileObjects::collectKey(db(), '${descriptor.customer_key}', '${descriptor.object_key}');`,
                            });
                            if (result.errors || result.exitCode)
                                throw Error('Object collection failed');
                        };
                        queue = queue.then(collect, collect).catch(() => {
                            console.error(
                                JSON.stringify({
                                    at: new Date().toISOString(),
                                    kind: 'object_collection_failed',
                                }),
                            );
                        });
                    }
                }
            } else {
                const responseHeaders = {};
                for (const [k, v] of Object.entries(r.headers))
                    if (!['transfer-encoding', 'connection'].includes(k.toLowerCase()))
                        responseHeaders[k] = v;
                res.writeHead(r.httpStatusCode, responseHeaders);
                res.end(Buffer.from(r.bytes));
            }
        } catch (e) {
            console.error(
                JSON.stringify({
                    at: new Date().toISOString(),
                    kind: 'request_failed',
                    error: e.name,
                }),
            );
            if (!res.headersSent) {
                res.writeHead(500);
                res.end('DATA request failed');
            } else res.destroy();
        } finally {
            if (bodyRequest) bufferedBodies--;
            if (downloadRequest) activeDownloads--;
        }
    };
}
function tlsMaterial() {
    return { key: fs.readFileSync(cfg.tlsKey), cert: fs.readFileSync(cfg.tlsCertificate) };
}
let material = tlsMaterial(),
    fingerprint = crypto.createHash('sha256').update(material.cert).digest('hex');
const lan = https.createServer({ ...material, minVersion: 'TLSv1.2' }, route('lan'));
const local = http.createServer(route('local'));
for (const server of [lan, local]) {
    server.requestTimeout = 45000;
    server.headersTimeout = 15000;
    server.keepAliveTimeout = 5000;
}
const reload = setInterval(() => {
    try {
        const next = tlsMaterial(),
            digest = crypto.createHash('sha256').update(next.cert).digest('hex');
        if (digest !== fingerprint) {
            lan.setSecureContext(next);
            fingerprint = digest;
            console.log(JSON.stringify({ at: new Date().toISOString(), kind: 'tls_reloaded' }));
        }
    } catch (e) {
        console.error(
            JSON.stringify({
                at: new Date().toISOString(),
                kind: 'tls_reload_failed',
                error: e.name,
            }),
        );
    }
}, 10000);
async function listen(server, port, host) {
    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(port, host, resolve);
    });
}
await listen(lan, cfg.lanPort, cfg.lanHost);
await listen(local, cfg.localPort, '127.0.0.1');
console.log(JSON.stringify({ ready: true, pid: process.pid, service: 'bubu-data', php: '8.3' }));
async function shutdown(signal) {
    if (stopping) return;
    stopping = true;
    clearInterval(reload);
    const deadline = setTimeout(() => process.exit(1), 15000);
    deadline.unref();
    await Promise.all([lan, local].map((s) => new Promise((r) => s.close(r))));
    await queue;
    try {
        await php.run({
            code: "<?php require_once '/app/bubu-data/bootstrap.php';require_once '/app/bubu-data/lib/db.php';db()->exec('PRAGMA wal_checkpoint(TRUNCATE)');",
        });
    } catch {}
    console.log(JSON.stringify({ at: new Date().toISOString(), kind: 'stopped', signal }));
    process.exit(0);
}
process.on('SIGTERM', () => void shutdown('SIGTERM'));
process.on('SIGINT', () => void shutdown('SIGINT'));
