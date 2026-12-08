import fs from 'node:fs';
import { parentPort, workerData } from 'node:worker_threads';

// The parent keeps this descriptor open until this worker has terminated.
// A separate thread keeps a live download protected during synchronous PHP/WASM work.
function touch() {
    const now = Date.now() / 1000;
    fs.futimesSync(workerData.fd, now, now);
}
touch();
const timer = setInterval(() => {
    try {
        touch();
    } catch (_) {
        clearInterval(timer);
        parentPort.postMessage({ error: true });
    }
}, 30000);
parentPort.postMessage({ ready: true });
