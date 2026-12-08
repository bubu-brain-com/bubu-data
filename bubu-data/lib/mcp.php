<?php
/**
 * lib/mcp.php — JSON-RPC 2.0 MCP protocol handler.
 * Implements the MCP 2025-06-18 specification using Streamable HTTP.
 * Tool contracts are maintained by fileManagementTools() and RepositoryTools.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/vault.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/repository.php';
require_once __DIR__ . '/repository-tools.php';
require_once __DIR__ . '/mcp-tool-metadata.php';

class MCPHandler
{
    private ?array $agent = null;

    /**
     * Stateless Streamable HTTP. Server-initiated SSE and sessions are not offered.
     */
    private string $protocolVersion = BubuApplication::MCP_PROTOCOL;

    public function handle(): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'POST';
        if (!in_array($method, ['POST', 'GET', 'DELETE'], true)) {
            $this->methodNotAllowed();
            return;
        }
        if (!$this->authenticate()) {
            return;
        }
        // This endpoint is stateless Streamable HTTP. It does not advertise legacy SSE.
        if ($method !== 'POST') {
            $this->methodNotAllowed();
            return;
        }
        $version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '';
        if ($version !== '' && !in_array($version, BubuApplication::MCP_PROTOCOLS, true)) {
            $this->transportError(400, -32600, 'Unsupported MCP-Protocol-Version');
            return;
        }
        $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
        if ($contentType !== 'application/json') {
            $this->transportError(415, -32600, 'Content-Type must be application/json');
            return;
        }
        $bodyLimit = max(8388608, (int) ceil((MAX_FILE_SIZE * 4) / 3) + 1048576);
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $bodyLimit) {
            $this->transportError(413, -32600, 'MCP request exceeds configured body limit');
            return;
        }
        $raw = file_get_contents('php://input', false, null, 0, $bodyLimit + 1);
        if (strlen($raw) > $bodyLimit) {
            $this->transportError(413, -32600, 'MCP request exceeds configured body limit');
            return;
        }
        try {
            $request = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $this->transportError(400, -32700, 'Parse error');
            return;
        }
        if (
            !is_array($request) ||
            !str_starts_with(ltrim($raw), '{') ||
            ($request['jsonrpc'] ?? '') !== '2.0'
        ) {
            $this->transportError(400, -32600, 'Expected one JSON-RPC 2.0 object');
            return;
        }
        $hasId = array_key_exists('id', $request);
        if ($hasId && !is_string($request['id']) && !is_int($request['id'])) {
            $this->transportError(400, -32600, 'Invalid request id');
            return;
        }
        if (!isset($request['method'])) {
            if (
                $hasId &&
                (array_key_exists('result', $request) xor array_key_exists('error', $request))
            ) {
                http_response_code(202);
                return;
            }
            $this->transportError(400, -32600, 'Missing method');
            return;
        }
        if (
            !is_string($request['method']) ||
            (isset($request['params']) && !is_array($request['params']))
        ) {
            $this->transportError(400, -32600, 'Invalid method or params');
            return;
        }
        if (!$hasId) {
            // Notifications have no response and must not invoke a state-changing tool.
            http_response_code(202);
            return;
        }
        try {
            $this->handleSingle($request);
        } catch (DomainException $e) {
            $this->sendResponse(
                [
                    'result' => self::textResult(['error' => $e->getMessage(), 'code' => $e->getCode()],
                                    JSON_UNESCAPED_UNICODE, true),
                ],
                $request['id'],
            );
        } catch (Throwable $e) {
            error_log(
                'BUBU MCP internal error: ' .
                    get_class($e) .
                    ' at ' .
                    basename($e->getFile()) .
                    ':' .
                    $e->getLine(),
            );
            $this->transportError(500, -32603, 'Internal error; retry reads and reconcile writes.');
        }
    }

    private function authenticate(): bool
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (!preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches)) {
            $this->authError(false);
            return false;
        }
        $hash = Security::hash_token($matches[1]);
        $pdo = db();
        require_once __DIR__ . '/credentials.php';
        $agent = agent_for_credential($pdo, $hash);
        if (!$agent) {
            $this->authError(true);
            return false;
        }
        $stmt = $pdo->prepare('UPDATE agent_tokens SET last_used = ? WHERE id = ?');
        $stmt->execute([time(), $agent['id']]);
        if (!Security::mcp_rate_limit('mcp-agent:' . $agent['id'], 120, 60)) {
            Security::rate_limit_headers(60);
            $this->transportError(429, -32002, 'Rate limit exceeded');
            return false;
        }
        $agent['_credential_hash'] = $hash;
        $this->agent = $agent;
        return true;
    }

    private function safeSourceUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (
            !$parts ||
            ($parts['scheme'] ?? '') !== 'https' ||
            isset($parts['user']) ||
            isset($parts['pass']) ||
            (isset($parts['port']) && $parts['port'] !== 443)
        ) {
            return false;
        }
        $host = trim($parts['host'] ?? '', '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            $ips = [];
            foreach ($records ?: [] as $r) {
                $ips[] = $r['ip'] ?? ($r['ipv6'] ?? '');
            }
        }
        if (!$ips) {
            return false;
        }
        foreach ($ips as $ip) {
            if (
                !filter_var(
                    $ip,
                    FILTER_VALIDATE_IP,
                    FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
                )
            ) {
                return false;
            }
        }
        // Resolve once and pin the connection with cURL when available; fallback fetch is disabled.
        return function_exists('curl_init');
    }
    private function fileManagementTools(): array
    {
        $tools = [];
        $specs = [
            'folders_list' => [
                'List immediate child folders. Requires read permission.',
                false,
                false,
            ],
            'folders_create' => [
                'Create folder inside assigned root. Requires write + manage. recursive creates missing parents.',
                true,
                false,
            ],
            'folders_move' => [
                'Move or rename folder inside root. Cannot move the assigned root or merge into existing folders. Requires write + manage.',
                true,
                true,
            ],
            'folders_delete' => [
                'Delete folder. Non-empty requires recursive=true. Assigned agent roots are protected. Requires delete.',
                true,
                false,
            ],
            'files_stat' => [
                'Get metadata and hash, or root permissions. Requires read.',
                true,
                false,
            ],
            'files_read_text' => [
                'Read UTF-8 file content up to 1 MiB. Use files_read for binary/large files. Requires read.',
                true,
                false,
            ],
            'files_write_text' => [
                'Create or replace UTF-8 coding/text files. overwrite=true requires write + delete.',
                true,
                false,
            ],
            'files_move' => [
                'Move or rename a file without overwriting. Requires write + manage.',
                true,
                true,
            ],
            'files_copy' => ['Copy a file without overwriting. Requires read + write.', true, true],
            'files_delete' => [
                'Permanently delete one file by exact relative path. Requires delete.',
                true,
                false,
            ],
        ];
        foreach ($specs as $name => [$description, $required, $destination]) {
            $props = [
                'path' => [
                    'type' => 'string',
                    'description' =>
                        'Exact relative path inside assigned root; / means root for listing/stat.',
                ],
            ];
            $req = $required ? ['path'] : [];
            if ($destination) {
                $props['destination'] = [
                    'type' => 'string',
                    'description' => 'New complete relative path including new name.',
                ];
                $req[] = 'destination';
            }
            if (in_array($name, ['folders_create', 'folders_delete'], true)) {
                $props['recursive'] = ['type' => 'boolean', 'default' => false];
            }
            if ($name === 'files_write_text') {
                $props['content'] = ['type' => 'string'];
                $props['expected_hash'] = [
                    'type' => 'string',
                    'description' => 'Optional SHA-256 from files_read_text; reject if changed.',
                ];
                $props['overwrite'] = ['type' => 'boolean', 'default' => false];
                $req[] = 'content';
            }
            $tools[] = [
                'name' => $name,
                'description' => $description,
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => $props,
                    'required' => $req,
                    'additionalProperties' => false,
                ],
            ];
        }
        return $tools;
    }

    private function authError(bool $invalid): void
    {
        $challenge =
            'Bearer resource_metadata="' .
            BubuApplication::url() .
            '/.well-known/oauth-protected-resource/mcp.php"';
        if ($invalid) {
            $challenge .= ', error="invalid_token"';
        }
        header('WWW-Authenticate: ' . $challenge);
        $this->transportError(
            401,
            -32001,
            $invalid ? 'Invalid or expired token' : 'Bearer authentication required',
        );
    }

    private function methodNotAllowed(): void
    {
        header('Allow: POST, OPTIONS');
        http_response_code(405);
    }

    private function transportError(int $status, int $code, string $message): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]],
            JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Process one request.
     */
    private function handleSingle(array $request): void
    {
        $id = $request['id'] ?? null;
        $method = $request['method'] ?? '';
        $params = $request['params'] ?? [];

        // Validate the JSON-RPC 2.0 format.
        if (!isset($request['jsonrpc']) || $request['jsonrpc'] !== '2.0') {
            $this->errorResponse(-32600, 'Invalid Request: jsonrpc must be "2.0"', $id);
            return;
        }

        switch ($method) {
            case 'initialize':
                $this->handleInitialize($id, $params);
                break;
            case 'tools/list':
                $this->handleToolsList($id);
                break;
            case 'tools/call':
                $this->handleToolsCall($id, $params);
                break;
            case 'ping':
                $this->sendResponse(['result' => new stdClass()], $id);
                break;
            default:
                $this->errorResponse(-32601, 'Method not found: ' . $method, $id);
        }
    }

    /**
     * initialize
     */
    private function handleInitialize($id, array $params): void
    {
        $requested = $params['protocolVersion'] ?? '';
        $this->protocolVersion = in_array($requested, BubuApplication::MCP_PROTOCOLS, true)
            ? $requested
            : BubuApplication::MCP_PROTOCOL;
        header('MCP-Protocol-Version: ' . $this->protocolVersion);
        $this->sendResponse(
            [
                'result' => [
                    'protocolVersion' => $this->protocolVersion,
                    'serverInfo' => [
                        'name' => 'bubu-data',
                        'version' => BubuApplication::VERSION,
                        'publisher' => 'swarmworx.com',
                        'url' => BubuApplication::url(),
                    ],
                    'capabilities' => [
                        'tools' => [
                            'listChanged' => false,
                        ],
                    ],
                ],
            ],
            $id,
        );
    }

    /**
     * tools/list
     */
    private function toolSchemas(): array
    {
        $tools = array_merge(RepositoryTools::schemas(true), $this->fileManagementTools(), [
            [
                'name' => 'files_list',
                'description' => 'List all files in the agent\'s assigned folder.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'folder' => [
                            'type' => 'string',
                            'description' =>
                                'Relative folder inside the assigned root; / means assigned root. Listing includes descendants.',
                            'default' => '/',
                        ],
                    ],
                    'required' => [],
                ],
            ],
            [
                'name' => 'files_read',
                'description' =>
                    'Get a signed download URL for a file in the agent\'s folder. URL is valid for 1 hour.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'File name (e.g. "invoice.pdf")',
                        ],
                    ],
                    'required' => ['path'],
                ],
            ],
            [
                'name' => 'files_upload',
                'description' =>
                    'Upload a file to the agent\'s folder. File content must be base64-encoded.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'folder' => [
                            'type' => 'string',
                            'description' => 'Folder path (always "/" for agent)',
                            'default' => '/',
                        ],
                        'name' => [
                            'type' => 'string',
                            'description' => 'File name (e.g. "report.pdf")',
                        ],
                        'overwrite' => [
                            'type' => 'boolean',
                            'default' => false,
                            'description' =>
                                'Explicitly replace an existing file; requires write and delete permission.',
                        ],
                        'bytes' => [
                            'type' => 'string',
                            'description' => 'File content as base64-encoded string',
                        ],
                    ],
                    'required' => ['name', 'bytes'],
                ],
            ],
            [
                'name' => 'files_upload_url',
                'description' =>
                    'Upload a file to the agent folder by providing a URL. The server fetches the file from the URL and stores it. Use this instead of files_upload when you have a file URL. Max ' .
                    MAX_FILE_SIZE / 1048576 .
                    ' MiB.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'description' => 'File name for storage (e.g. "image.png")',
                        ],
                        'url' => [
                            'type' => 'string',
                            'description' =>
                                'Public HTTPS source URL without redirects or credentials; requires server cURL and public IPv4.',
                        ],
                    ],
                    'required' => ['name', 'url'],
                ],
            ],
            [
                'name' => 'files_upload_session',
                'description' =>
                    'Create a signed upload session, up to 5 GiB. Up to 5 MiB uses one PUT. Larger responses declare chunks-v1: PUT each 4 MiB part to upload_url&part=N with X-Chunk-SHA256, then finalize. GET upload_url resumes a chunk session. No whole-file Base64.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'description' => 'File name (e.g. "report.pdf")',
                        ],
                        'size' => ['type' => 'integer', 'description' => 'File size in bytes'],
                        'mime' => [
                            'type' => 'string',
                            'description' => 'MIME type (e.g. application/pdf)',
                            'default' => 'application/octet-stream',
                        ],
                    ],
                    'required' => ['name', 'size'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'files_upload_finalize',
                'description' =>
                    'Finalize a side-channel upload. Verify that the file was uploaded correctly and store it in the Vault.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'artifact_id' => [
                            'type' => 'string',
                            'description' => 'Artifact ID returned by files_upload_session',
                        ],
                        'sha256' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$', 'description' => 'Optional expected whole-file SHA-256 for a signed or chunked upload.'],
                    ],
                    'required' => ['artifact_id'],
                    'additionalProperties' => false,
                ],
            ],
        ]);
        return array_map([MCPToolMetadata::class, 'decorate'], $tools);
    }

    private function handleToolsList($id): void
    {
        $this->sendResponse(['result' => ['tools' => $this->toolSchemas()]], $id);
    }

    /**
     * tools/call
     */
    private function handleToolsCall($id, array $params): void
    {
        $toolName = $params['name'] ?? '';
        $args = $params['arguments'] ?? [];
        if (!is_string($toolName) || !is_array($args)) {
            $this->errorResponse(-32602, 'Invalid tool name or arguments', $id);
            return;
        }

        if (str_starts_with($toolName, 'repo_')) {
            $result = (new RepositoryService($this->agent['customer_id'], $this->agent))->call(
                $toolName,
                $args,
            );
            $this->sendResponse(
                [
                    'result' => self::textResult($result,
                                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ],
                $id,
            );
            return;
        }
        foreach ($this->toolSchemas() as $schema) {
            if ($schema['name'] === $toolName) {
                try {
                    RepositoryTools::validateArguments($args, $schema['inputSchema']);
                } catch (DomainException $error) {
                    $this->errorResponse(-32602, $error->getMessage(), $id);
                    return;
                }
                break;
            }
        }
        $vault = new Vault($this->agent['customer_id']);

        if (in_array($toolName, array_column($this->fileManagementTools(), 'name'), true)) {
            $result = $vault->fmAgentCall($this->agent, $toolName, $args);
            Audit::log(
                $this->agent['customer_id'],
                $this->agent['id'],
                'mcp:' . $toolName,
                $args['path'] ?? '/',
            );
            $this->sendResponse(
                [
                    'result' => self::textResult($result,
                                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                $id,
            );
            return;
        }
        switch ($toolName) {
            case 'files_list':
                $this->handleFilesList($id, $vault, $args);
                break;
            case 'files_read':
                $this->handleFilesRead($id, $vault, $args);
                break;
            case 'files_upload':
                $this->handleFilesUpload($id, $vault, $args);
                break;
            case 'files_upload_url':
                $this->handleFilesUploadUrl($id, $vault, $args);
                break;
            case 'files_upload_session':
                $this->handleFilesUploadSession($id, $vault, $args);
                break;
            case 'files_upload_finalize':
                $this->handleFilesUploadFinalize($id, $vault, $args);
                break;
            default:
                $this->errorResponse(-32601, 'Tool not found: ' . $toolName, $id);
        }
    }

    /**
     * files_list
     */
    private function handleFilesList($id, Vault $vault, array $args): void
    {
        $files = $vault->agentListFiles($this->agent);
        if (isset($args['folder'])) {
            $selected = $vault->fmAgentPath($this->agent, $args['folder']);
            $files = array_values(
                array_filter($files, fn($f) => $vault->fmInside($f['path'], $selected)),
            );
        }

        Audit::log(
            $this->agent['customer_id'],
            $this->agent['id'],
            'mcp:files_list',
            $this->agent['folder'],
        );

        $this->sendResponse(
            [
                'result' => self::textResult([
                                    'folder' => $this->agent['folder'],
                                    'files' => $files,
                                    'count' => count($files),
                                ],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ],
            $id,
        );
    }

    /**
     * files_read
     */
    private function handleFilesRead($id, Vault $vault, array $args): void
    {
        $path = $args['path'] ?? '';
        if ($path === '') {
            $this->errorResponse(-32602, 'Missing required parameter: path', $id);
            return;
        }

        $result = $vault->agentReadFile($this->agent, $path);

        if ($result === false) {
            $this->sendResponse(
                [
                    'result' => self::textResult(['error' => 'File not found or no read permission'],
                                    JSON_PRETTY_PRINT, true),
                ],
                $id,
            );
            return;
        }

        Audit::log($this->agent['customer_id'], $this->agent['id'], 'mcp:files_read', $path);

        $this->sendResponse(
            [
                'result' => self::textResult($result,
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ],
            $id,
        );
    }

    /**
     * files_upload
     */
    private function handleFilesUpload($id, Vault $vault, array $args): void
    {
        $name = $args['name'] ?? '';
        $bytes = $args['bytes'] ?? '';

        if ($name === '' || !array_key_exists('bytes', $args)) {
            $this->errorResponse(-32602, 'Missing required parameters: name and bytes', $id);
            return;
        }

        // Reject oversized encoded input before allocating its decoded copy.
        if (!is_string($bytes) || strlen($bytes) > 4 * (int) ceil(MAX_FILE_SIZE / 3)) {
            throw new DomainException('File exceeds configured size limit.', 413);
        }
        $data = base64_decode($bytes, true);
        if ($data === false) {
            $this->errorResponse(-32602, 'Invalid base64 encoding', $id);
            return;
        }

        $vault->fmPermission($this->agent, 'can_write');
        if (!empty($args['overwrite'])) {
            $vault->fmPermission($this->agent, 'can_delete');
        }
        $result = $vault->fmWrite(
            $vault->fmAgentPath($this->agent, $name, false),
            $data,
            'agent:' . $this->agent['name'],
            !empty($args['overwrite']),
        );

        if ($result === false) {
            $reason =
                'Upload failed (check permissions, file size, destination, and storage limit)';
            if (!$this->agent['can_write']) {
                $reason = 'Agent does not have write permission';
            }
            $this->sendResponse(
                [
                    'result' => self::textResult(['error' => $reason], JSON_PRETTY_PRINT, true),
                ],
                $id,
            );
            return;
        }

        Audit::log($this->agent['customer_id'], $this->agent['id'], 'mcp:files_upload', $name);

        $this->sendResponse(
            [
                'result' => self::textResult([
                                    'ok' => true,
                                    'hash' => $result['hash'],
                                    'size' => $result['size'],
                                    'name' => $result['name'],
                                    'mime' => $result['mime'],
                                ],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ],
            $id,
        );
    }

    /**
     * files_upload_url: upload a file from a URL.
     */
    private function handleFilesUploadUrl($id, Vault $vault, array $args): void
    {
        $name = $args['name'] ?? '';
        $url = $args['url'] ?? '';

        if ($name === '' || $url === '') {
            $this->errorResponse(-32602, 'Missing required parameters: name and url', $id);
            return;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            $this->errorResponse(-32602, 'Invalid URL', $id);
            return;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if ($scheme !== 'https') {
            $this->errorResponse(-32602, 'Only HTTPS source URLs are allowed', $id);
            return;
        }

        $vault->fmPermission($this->agent, 'can_write');
        if (!$this->safeSourceUrl($url)) {
            throw new DomainException('URL must be a public HTTPS address without credentials.');
        }
        $host = parse_url($url, PHP_URL_HOST);
        $ip = gethostbyname($host);
        if (
            !filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            )
        ) {
            throw new DomainException('No public IPv4 source address is available.');
        }
        if (!function_exists('curl_init')) {
            throw new DomainException('URL upload requires PHP cURL.');
        }
        $temp = tmpfile();
        if ($temp === false) {
            throw new RuntimeException('Temporary file is unavailable.');
        }
        $ch = curl_init($url);
        $received = 0;
        $tooLarge = false;
        try {
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 1800,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_RESOLVE => [$host . ':443:' . $ip],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (
                    $temp,
                    &$received,
                    &$tooLarge,
                ) {
                    $length = strlen($chunk);
                    if ($received + $length > MAX_FILE_SIZE) {
                        $tooLarge = true;
                        return 0;
                    }
                    $written = fwrite($temp, $chunk);
                    if ($written !== $length) {
                        return 0;
                    }
                    $received += $length;
                    return $length;
                },
            ]);
            $ok = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($tooLarge) {
                throw new DomainException(
                    'File exceeds configured size limit (' . MAX_FILE_SIZE / 1048576 . ' MiB).',
                    413,
                );
            }
            if ($ok === false || $status < 200 || $status >= 300) {
                throw new DomainException('Could not fetch URL.');
            }
            rewind($temp);
            $data = stream_get_contents($temp, MAX_FILE_SIZE + 1);
            if ($data === false || strlen($data) !== $received) {
                throw new RuntimeException('Temporary file could not be read completely.');
            }
        } finally {
            curl_close($ch);
            fclose($temp);
        }

        $result = $vault->agentUploadFile($this->agent, $name, $data);

        if ($result === false) {
            $reason =
                'Upload failed (check permissions, file size, destination, and storage limit)';
            if (!$this->agent['can_write']) {
                $reason = 'Agent does not have write permission';
            }
            $this->sendResponse(
                [
                    'result' => self::textResult(['error' => $reason], JSON_PRETTY_PRINT, true),
                ],
                $id,
            );
            return;
        }

        Audit::log($this->agent['customer_id'], $this->agent['id'], 'mcp:files_upload_url', $name);

        $this->sendResponse(
            [
                'result' => self::textResult([
                                    'ok' => true,
                                    'hash' => $result['hash'],
                                    'size' => $result['size'],
                                    'name' => $result['name'],
                                    'mime' => $result['mime'],
                                    'source' => 'url',
                                ],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ],
            $id,
        );
    }

    /**
     * files_upload_session
     */
    private function handleFilesUploadSession($id, Vault $vault, array $args): void
    {
        $name = $args['name'] ?? '';
        $size = $args['size'] ?? 0;
        $mime = $args['mime'] ?? 'application/octet-stream';

        if (
            !is_string($name) ||
            $name === '' ||
            !is_int($size) ||
            $size <= 0 ||
            !is_string($mime) ||
            strlen($mime) > 255 ||
            preg_match('/[\x00-\x1f\x7f]/', $mime) ||
            array_diff(array_keys($args), ['name', 'size', 'mime'])
        ) {
            $this->errorResponse(
                -32602,
                'Missing or invalid parameters: name (string) and size (int > 0)',
                $id,
            );
            return;
        }

        try {
            $vault->fmPermission($this->agent, 'can_write');
            $full = $vault->fmAgentPath($this->agent, $name, false);
            if (
                str_ends_with($name, '/') ||
                !$vault->fmNameValid(basename($full)) ||
                !$vault->fmFolderExists(dirname($full))
            ) {
                throw new DomainException('Invalid file name or destination folder is missing.');
            }
        } catch (DomainException $e) {
            $this->sendResponse(
                [
                    'result' => self::textResult(['error' => $e->getMessage()], 0, true),
                ],
                $id,
            );
            return;
        }

        if ($size > min(MAX_FILE_SIZE, 5242880)) {
            require_once __DIR__ . '/large-uploads.php';
            $this->largeUploadCall($id, fn() => (new LargeUploads($this->agent['customer_id'], $this->agent))->start(dirname($full), basename($full), $size, $mime));
            return;
        }
        if ($size > MAX_FILE_SIZE) {
            $this->sendResponse(
                [
                    'result' => self::textResult([
                                    'error' =>
                                        'File exceeds the configured limit (' .
                                        MAX_FILE_SIZE / 1048576 .
                                        ' MiB)',
                                ], 0, true),
                ],
                $id,
            );
            return;
        }

        $pdo = db();
        require_once __DIR__ . '/upload-schema.php';
        cleanup_upload_artifacts($pdo);

        $artifactId = 'ul_' . db_generate_id();
        $expires = time() + 900;
        $token = Security::make_upload_url(
            $artifactId,
            $expires,
            $this->agent,
            $name,
            $size,
            $mime,
        );
        $uploadUrl = BubuApplication::url() . '/upload.php?t=' . urlencode($token);

        Audit::log(
            $this->agent['customer_id'],
            $this->agent['id'],
            'mcp:files_upload_session',
            $name,
        );

        $this->sendResponse(
            [
                'result' => self::textResult([
                                    'upload_url' => $uploadUrl,
                                    'artifact_id' => $artifactId,
                                    'expires' => $expires,
                                    'max_size' => MAX_FILE_SIZE,
                                ],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ],
            $id,
        );
    }

    /**
     * files_upload_finalize
     */
    private function handleFilesUploadFinalize($id, Vault $vault, array $args): void
    {
        $artifactId = $args['artifact_id'] ?? '';
        if (
            !is_string($artifactId) ||
            $artifactId === '' ||
            strlen($artifactId) > 128 ||
            array_diff(array_keys($args), ['artifact_id', 'sha256']) ||
            (isset($args['sha256']) && (!is_string($args['sha256']) || !preg_match('/\A[0-9a-f]{64}\z/D', $args['sha256'])))
        ) {
            $this->errorResponse(-32602, 'Missing or invalid parameter: artifact_id', $id);
            return;
        }

        if (str_starts_with($artifactId, 'lu_')) {
            require_once __DIR__ . '/large-uploads.php';
            $this->largeUploadCall($id, fn() => (new LargeUploads($this->agent['customer_id'], $this->agent))->complete($artifactId, $args['sha256'] ?? null));
            return;
        }

        $pdo = db();
        try {
            $pdo->beginTransaction();
            db_lock_quota($pdo, $this->agent['customer_id']);
            require_once __DIR__ . '/credentials.php';
            $live = agent_for_credential($pdo, $this->agent['_credential_hash'] ?? $this->agent['token_hash'],
                $this->agent['id'], $this->agent['customer_id']);
            if (!$live || empty($live['can_write'])) throw new DomainException('No write permission', 403);
            $stmt = $pdo->prepare('SELECT * FROM upload_artifacts WHERE id=? AND agent_id=? AND customer_id=? AND size>0 AND expires>=?');
            $stmt->execute([$artifactId, $live['id'], $live['customer_id'], time()]);
            $artifact = $stmt->fetch();
            if (!$artifact) throw new DomainException('Upload artifact was not found or has expired', 404);
            if (isset($args['sha256']) && !hash_equals($args['sha256'], hash('sha256', $artifact['bytes']))) {
                throw new DomainException('The full file SHA-256 does not match.', 409);
            }
            $destination = $vault->fmAgentPath($live, $artifact['name'], false);
            // Move the existing quota charge to the saved file in the same transaction.
            // Rollback restores the body on any validation, quota, or write failure.
            $pdo->prepare("UPDATE upload_artifacts SET size=0, bytes='' WHERE id=?")->execute([$artifactId]);
            $result = $vault->fmWrite($destination, $artifact['bytes'], 'agent:' . $live['name'], false);
            Audit::log($live['customer_id'], $live['id'], 'mcp:files_upload_finalize', $artifact['name']);
            $pdo->commit();
        } catch (DomainException $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $this->sendResponse(['result' => self::textResult([
                'error' => $error->getMessage(), 'code' => $error->getCode() ?: 400,
            ], 0, true)], $id);
            return;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        $this->sendResponse(
            [
                'result' => self::textResult([
                                    'ok' => true,
                                    'hash' => $result['hash'],
                                    'size' => $result['size'],
                                    'name' => $result['name'],
                                    'mime' => $result['mime'],
                                ],
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ],
            $id,
        );
    }

    private function largeUploadCall($id, callable $operation): void
    {
        try {
            $result = $operation();
            $response = self::textResult($result);
        } catch (DomainException $error) {
            $response = self::textResult(['error' => $error->getMessage(), 'code' => $error->getCode() ?: 400], 0, true);
        }
        $this->sendResponse(['result' => $response], $id);
    }

    private static function textResult(mixed $data, int $flags = 0, bool $isError = false): array
    {
        $result = ['content' => [['type' => 'text', 'text' => json_encode($data, $flags)]]];
        if ($isError) {
            $result['isError'] = true;
        } else {
            $result['structuredContent'] = (object) $data;
        }
        return $result;
    }

    private function sendResponse(array $data, $id): void
    {
        http_response_code(200);
        header_remove('WWW-Authenticate');
        header('Content-Type: application/json');
        $response = array_merge(
            [
                'jsonrpc' => '2.0',
                'id' => $id,
            ],
            $data,
        );
        echo json_encode($response, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Send an error response.
     */
    private function errorResponse(int $code, string $message, $id): void
    {
        header('Content-Type: application/json');
        http_response_code(200); // JSON-RPC errors use HTTP 200 here.
        echo json_encode(
            [
                'jsonrpc' => '2.0',
                'id' => $id,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                ],
            ],
            JSON_UNESCAPED_SLASHES,
        );
    }
}
