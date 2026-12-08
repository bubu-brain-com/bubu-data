import fs from 'node:fs';
import path from 'node:path';
import { Readable } from 'node:stream';
import { Worker } from 'node:worker_threads';
import { pipeline } from 'node:stream/promises';

const CHUNK = 4194304;
const MAX_FILE = 5368709120;
const allowedHeaders = new Set([
    'content-type',
    'content-disposition',
    'content-length',
    'content-range',
    'cache-control',
    'content-security-policy',
    'x-content-type-options',
    'accept-ranges',
    'etag',
    'last-modified',
]);

function regularDirectory(directory) {
    const stat = fs.lstatSync(directory);
    if (!stat.isDirectory() || stat.isSymbolicLink()) throw new Error('Invalid object directory');
}

/** Consume only a descriptor produced after PHP authorization, never client input. */
export async function streamObjectResponse(descriptor, response, privateDirectory, method = 'GET') {
    const d = descriptor;
    if (
        d.kind !== 'bubu-object-v1' ||
        typeof d.customer_key !== 'string' ||
        typeof d.object_key !== 'string' ||
        typeof d.lease_id !== 'string' ||
        !/^[a-f0-9]{32}$/.test(d.lease_id) ||
        d.lease_ttl !== 120 ||
        !/^[a-f0-9]{64}$/.test(d.customer_key) ||
        !/^[a-f0-9]{32}$/.test(d.object_key) ||
        d.chunk_size !== CHUNK ||
        !Number.isSafeInteger(d.size) ||
        d.size < 1 ||
        d.size > MAX_FILE ||
        !Number.isSafeInteger(d.offset) ||
        d.offset < 0 ||
        !Number.isSafeInteger(d.length) ||
        d.length < 0 ||
        d.offset + d.length > d.size ||
        ![200, 206].includes(d.status) ||
        !['GET', 'HEAD'].includes(method) ||
        !d.headers ||
        typeof d.headers !== 'object' ||
        Array.isArray(d.headers)
    )
        throw new Error('Invalid authorized object descriptor');
    const headers = {};
    for (const [name, value] of Object.entries(d.headers)) {
        const key = name.toLowerCase();
        if (!allowedHeaders.has(key)) continue;
        const values = Array.isArray(value) ? value : [value];
        if (values.length !== 1 || typeof values[0] !== 'string' || /[\r\n]/.test(values[0]))
            throw new Error('Invalid object response header');
        headers[key] = values[0];
    }
    if (
        headers['content-length'] !== String(d.length) ||
        headers['content-type'] !== 'application/octet-stream' ||
        !headers['content-disposition']?.startsWith('attachment;') ||
        (d.status === 200 && (d.offset !== 0 || d.length !== d.size)) ||
        (d.status === 206 &&
            (d.length < 1 ||
                headers['content-range'] !==
                    `bytes ${d.offset}-${d.offset + d.length - 1}/${d.size}`))
    )
        throw new Error('Inconsistent authorized object range');
    headers['x-content-type-options'] = 'nosniff';
    headers['content-security-policy'] = "sandbox; default-src 'none'";
    headers['cache-control'] = 'private, no-store';
    headers['accept-ranges'] = 'bytes';
    const root = fs.realpathSync(privateDirectory);
    let directory = root;
    for (const segment of ['data', 'large-objects', d.customer_key, d.object_key]) {
        directory = path.join(directory, segment);
        regularDirectory(directory);
    }
    const leaseDirectory = path.join(root, 'data', 'large-leases');
    regularDirectory(leaseDirectory);
    const leasePath = path.join(
        leaseDirectory,
        `${d.customer_key}-${d.object_key}-${d.lease_id}.lease`,
    );
    const leaseStat = fs.lstatSync(leasePath, { bigint: true });
    if (!leaseStat.isFile() || leaseStat.isSymbolicLink()) throw new Error('Invalid stream lease');
    const leaseFd = fs.openSync(leasePath, fs.constants.O_RDWR | (fs.constants.O_NOFOLLOW || 0));
    let heartbeat,
        stoppingHeartbeat = false;
    try {
        const openedLease = fs.fstatSync(leaseFd, { bigint: true });
        if (
            !openedLease.isFile() ||
            openedLease.ino !== leaseStat.ino ||
            openedLease.dev !== leaseStat.dev
        )
            throw new Error('Stream lease changed');
        heartbeat = new Worker(new URL('./lease-heartbeat.mjs', import.meta.url), {
            workerData: { fd: leaseFd },
        });
        await new Promise((resolve, reject) => {
            let ready = false;
            function fail() {
                if (stoppingHeartbeat) return;
                const error = new Error('Stream lease heartbeat stopped');
                if (!ready) reject(error);
                else response.destroy(error);
            }
            heartbeat.on('message', (message) => {
                if (message.error) fail();
                else if (message.ready) {
                    ready = true;
                    resolve();
                }
            });
            heartbeat.on('error', fail);
            heartbeat.on('exit', fail);
        });
        const first = Math.floor(d.offset / CHUNK);
        const last = Math.floor((d.offset + d.length - 1) / CHUNK);
        const parts = [];
        for (let part = first; part <= last; part++) {
            const filename = path.join(directory, part + '.part');
            const stat = fs.lstatSync(filename);
            const expected = Math.min(CHUNK, d.size - part * CHUNK);
            if (!stat.isFile() || stat.isSymbolicLink() || stat.size !== expected)
                throw new Error('Incomplete private object');
            parts.push({ filename, size: expected, part });
        }
        response.writeHead(d.status, headers);
        if (method === 'HEAD') {
            response.end();
            return;
        }
        async function* bytes() {
            for (const { filename, size, part } of parts) {
                const fd = fs.openSync(
                    filename,
                    fs.constants.O_RDONLY | (fs.constants.O_NOFOLLOW || 0),
                );
                let stream;
                try {
                    const stat = fs.fstatSync(fd);
                    if (!stat.isFile() || stat.size !== size)
                        throw new Error('Private object changed');
                    const start = Math.max(0, d.offset - part * CHUNK);
                    const end = Math.min(size - 1, d.offset + d.length - 1 - part * CHUNK);
                    stream = fs.createReadStream(filename, {
                        fd,
                        autoClose: true,
                        start,
                        end,
                        highWaterMark: 65536,
                    });
                    for await (const chunk of stream) yield chunk;
                } finally {
                    if (!stream) fs.closeSync(fd);
                    else stream.destroy();
                }
            }
        }
        await pipeline(
            Readable.from(bytes(), { objectMode: false, highWaterMark: 65536 }),
            response,
        );
    } finally {
        stoppingHeartbeat = true;
        if (heartbeat) await heartbeat.terminate();
        fs.closeSync(leaseFd);
        try {
            const current = fs.lstatSync(leasePath, { bigint: true });
            if (
                current.isFile() &&
                !current.isSymbolicLink() &&
                current.ino === leaseStat.ino &&
                current.dev === leaseStat.dev
            )
                fs.unlinkSync(leasePath);
        } catch (error) {
            if (error.code !== 'ENOENT') throw error;
        }
    }
}
