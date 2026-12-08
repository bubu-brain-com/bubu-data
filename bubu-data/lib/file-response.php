<?php
/** Inert attachment responses, including one HTTP byte range for resumable downloads. */
function file_response(string|array $bytes, string $name): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $object = is_array($bytes) ? $bytes : null;
    $size = $object === null ? strlen($bytes) : (int) $object['size'];
    $start = 0;
    $end = $size - 1;
    header('Content-Type: application/octet-stream');
    $safe = preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $name);
    header(
        'Content-Disposition: attachment; filename="' .
            $safe .
            '"; filename*=UTF-8\'\'' .
            rawurlencode($name),
    );
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Accept-Ranges: bytes');
    // A stale If-Range must fall back to the complete representation.
    $range =
        $method === 'GET' && !isset($_SERVER['HTTP_IF_RANGE']) ? $_SERVER['HTTP_RANGE'] ?? '' : '';
    if ($range !== '') {
        if (
            !preg_match('/\Abytes=(\d*)-(\d*)\z/D', $range, $m) ||
            $size === 0 ||
            ($m[1] === '' && ($m[2] === '' || (int) $m[2] === 0))
        ) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            return;
        }
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
        } else {
            $start = (int) $m[1];
            if ($m[2] !== '') {
                $end = min($end, (int) $m[2]);
            }
        }
        if ($start >= $size || $end < $start) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            header('Content-Length: 0');
            return;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    $length = max(0, $end - $start + 1);
    header('Content-Length: ' . $length);
    if ($method === 'HEAD') {
        return;
    }
    if ($object !== null) {
        require_once __DIR__ . '/file-objects.php';
        $lock = FileObjects::lock($object['customer_id'], $object['object_key'], LOCK_SH);
        try {
            if (defined('BUBU_DATA_STREAM_DESCRIPTOR') && BUBU_DATA_STREAM_DESCRIPTOR === true) {
                $responseHeaders = [];
                foreach (headers_list() as $line) {
                    $pair = explode(':', $line, 2);
                    if (count($pair) === 2) {
                        $key = strtolower(trim($pair[0]));
                        $value = trim($pair[1]);
                        if (isset($responseHeaders[$key])) {
                            $responseHeaders[$key] = array_merge((array) $responseHeaders[$key], [$value]);
                        } else {
                            $responseHeaders[$key] = $value;
                        }
                    }
                }
                $descriptor = ['kind'=>'bubu-object-v1','customer_key'=>FileObjects::customerKey($object['customer_id']),
                    'object_key'=>$object['object_key'],'chunk_size'=>FileObjects::CHUNK_SIZE,'size'=>$size,
                    'offset'=>$start,'length'=>$length,'status'=>http_response_code() ?: 200,'headers'=>$responseHeaders,
                    'lease_id'=>FileObjects::lease($object),'lease_ttl'=>120];
                header_remove();
                http_response_code(200);
                header('Content-Type: application/vnd.bubu.stream+json');
                header('Cache-Control: no-store');
                echo json_encode($descriptor, JSON_THROW_ON_ERROR);
                return;
            }
            foreach (FileObjects::pieces($object, $start, $length) as $piece) {
                echo $piece;
                if (connection_aborted()) break;
            }
        } finally { FileObjects::unlock($lock); }
        return;
    }
    // Avoid a second file-sized substring allocation; storage still uses SQLite BLOBs.
    for ($at = $start; $at <= $end; $at += 1048576) {
        echo substr($bytes, $at, min(1048576, $end - $at + 1));
    }
}
