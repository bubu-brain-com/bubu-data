<?php
/** Bounded, disk-backed ZIP and POSIX TAR snapshots. Repository bytes remain inert. */
final class RepositoryArchive
{
    public const MAX_BYTES = 536870912;

    public static function validateArguments(array $args): void
    {
        $allowed = [
            'repo_id',
            'commit_id',
            'workspace_id',
            'expected_version',
            'paths',
            'all',
            'format',
        ];
        foreach ($args as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                throw new DomainException('Unknown export parameter.', 400);
            }
        }
        foreach (['repo_id', 'commit_id', 'workspace_id'] as $key) {
            if (
                isset($args[$key]) &&
                (!is_string($args[$key]) || !preg_match('/^[a-f0-9]{32,64}$/D', $args[$key]))
            ) {
                throw new DomainException('Invalid export reference.', 400);
            }
        }
        if (
            !isset($args['repo_id']) ||
            isset($args['commit_id']) === isset($args['workspace_id'])
        ) {
            throw new DomainException('Select exactly one commit or workspace.', 400);
        }
        if (
            isset($args['workspace_id']) &&
            (!isset($args['expected_version']) ||
                !is_int($args['expected_version']) ||
                $args['expected_version'] < 1)
        ) {
            throw new DomainException('Workspace version is missing.', 400);
        }
        if (isset($args['expected_version']) && !isset($args['workspace_id'])) {
            throw new DomainException('Specify a version only for a workspace.', 400);
        }
        self::validateSelection(array_intersect_key($args, array_flip(['format', 'paths', 'all'])));
    }

    public static function validateSelection(array $args): void
    {
        foreach ($args as $key => $value) {
            if (!in_array($key, ['format', 'paths', 'all'], true)) {
                throw new DomainException('Unknown selection parameter.', 400);
            }
        }
        if (!in_array($args['format'] ?? null, ['zip', 'tar'], true)) {
            throw new DomainException('Only ZIP and TAR are supported.', 400);
        }
        if (isset($args['all']) && !is_bool($args['all'])) {
            throw new DomainException('Invalid full selection.', 400);
        }
        if (
            isset($args['paths']) &&
            (!is_array($args['paths']) ||
                !array_is_list($args['paths']) ||
                count($args['paths']) > 2000)
        ) {
            throw new DomainException('Invalid file selection.', 400);
        }
        foreach ($args['paths'] ?? [] as $path) {
            if (!is_string($path)) {
                throw new DomainException('Invalid selected path.', 400);
            }
        }
        if (!empty($args['all']) && !empty($args['paths'])) {
            throw new DomainException(
                'Do not combine a full selection with individual paths.',
                400,
            );
        }
        if (empty($args['all']) && empty($args['paths'])) {
            throw new DomainException('Select at least one file or folder.', 400);
        }
    }

    public static function safePath(string $path): void
    {
        if (
            $path === '' ||
            strlen($path) > 1024 ||
            !mb_check_encoding($path, 'UTF-8') ||
            preg_match('~[\\\\:\x00-\x1f\x7f]~u', $path) ||
            str_starts_with($path, '/') ||
            str_ends_with($path, '/')
        ) {
            throw new DomainException('Unsafe archive path.', 400);
        }
        foreach (explode('/', $path) as $part) {
            if (
                in_array($part, ['', '.', '..'], true) ||
                strtolower($part) === '.git' ||
                strlen($part) > 255 ||
                preg_match('/[. ]$/D', $part) ||
                preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/iD', $part)
            ) {
                throw new DomainException('Nonportable archive path: ' . $path, 400);
            }
        }
    }

    private static function put($stream, string $bytes): void
    {
        $offset = 0;
        $size = strlen($bytes);
        while ($offset < $size) {
            $written = fwrite($stream, substr($bytes, $offset, 1048576));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Archive write failed.');
            }
            $offset += $written;
        }
    }

    private static function tarHeader(
        string $name,
        int $size,
        int $mode,
        string $type = '0',
    ): string {
        $prefix = '';
        if (strlen($name) > 100) {
            $found = false;
            for ($i = strlen($name) - 1; $i >= 0; $i--) {
                if ($name[$i] === '/' && $i <= 155 && strlen($name) - $i - 1 <= 100) {
                    $prefix = substr($name, 0, $i);
                    $name = substr($name, $i + 1);
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                throw new RuntimeException('TAR name requires PAX.');
            }
        }
        $header =
            str_pad($name, 100, "\0") .
            sprintf('%07o', $mode) .
            "\0" .
            str_repeat("0000000\0", 2) .
            sprintf('%011o', $size) .
            "\0" .
            str_repeat('0', 11) .
            "\0" .
            str_repeat(' ', 8) .
            $type .
            str_repeat("\0", 100) .
            "ustar\0" .
            '00' .
            str_repeat("\0", 32 + 32 + 8 + 8) .
            str_pad($prefix, 155, "\0") .
            str_repeat("\0", 12);
        $sum = array_sum(unpack('C*', $header));
        return substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
    }

    private static function paxRecord(string $key, string $value): string
    {
        $payload = $key . '=' . $value . "\n";
        $length = strlen($payload) + 3;
        while (($next = strlen((string) $length) + 1 + strlen($payload)) !== $length) {
            $length = $next;
        }
        return $length . ' ' . $payload;
    }

    public static function build(string $format, array $tree, callable $read): array
    {
        foreach ($tree as $path => $entry) {
            $parent = dirname((string) $path);
            while ($parent !== '.') {
                if (isset($tree[$parent]) && empty($tree[$parent]['directory'])) {
                    throw new DomainException('A file and a folder conflict in the archive.', 400);
                }
                $parent = dirname($parent);
            }
        }
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('Temporary archive unavailable.');
        }
        $central = '';
        $total = 0;
        $index = 0;
        try {
            foreach ($tree as $path => $entry) {
                $path = (string) $path;
                self::safePath($path);
                $directory = !empty($entry['directory']);
                if ($directory) {
                    $path .= '/';
                }
                $object = $directory ? ['bytes' => ''] : $read($entry);
                $bytes = $object['bytes'];
                $size = strlen($bytes);
                $total += $size;
                if ($total > self::MAX_BYTES) {
                    throw new DomainException(
                        'Selection exceeds 512 MiB. Split it into smaller selections.',
                        413,
                    );
                }
                // Links are exported as ordinary files containing their stored target, never as extractable symlinks.
                $mode = $directory || $entry['mode'] === '100755' ? 0755 : 0644;
                if ($format === 'zip') {
                    $offset = ftell($stream);
                    $crc = crc32($bytes);
                    $nameLength = strlen($path);
                    self::put(
                        $stream,
                        pack(
                            'VvvvvvVVVvv',
                            0x04034b50,
                            20,
                            0x0800,
                            0,
                            0,
                            33,
                            $crc,
                            $size,
                            $size,
                            $nameLength,
                            0,
                        ) . $path,
                    );
                    self::put($stream, $bytes);
                    $central .=
                        pack(
                            'VvvvvvvVVVvvvvvVV',
                            0x02014b50,
                            0x0314,
                            20,
                            0x0800,
                            0,
                            0,
                            33,
                            $crc,
                            $size,
                            $size,
                            $nameLength,
                            0,
                            0,
                            0,
                            0,
                            ((($directory ? 0040000 : 0100000) | $mode) << 16) |
                                ($directory ? 0x10 : 0),
                            $offset,
                        ) . $path;
                } else {
                    $name = $path;
                    if (strlen($path) > 100 || preg_match('/[^\x20-\x7e]/', $path)) {
                        $pax = self::paxRecord('path', $path);
                        self::put(
                            $stream,
                            self::tarHeader('PaxHeaders/' . ($index + 1), strlen($pax), 0644, 'x') .
                                $pax .
                                str_repeat("\0", (512 - (strlen($pax) % 512)) % 512),
                        );
                        $name = 'entry-' . ($index + 1);
                    }
                    self::put(
                        $stream,
                        self::tarHeader($name, $size, $mode, $directory ? '5' : '0'),
                    );
                    self::put($stream, $bytes);
                    self::put($stream, str_repeat("\0", (512 - ($size % 512)) % 512));
                }
                unset($object, $bytes);
                $index++;
            }
            if ($format === 'zip') {
                $offset = ftell($stream);
                self::put(
                    $stream,
                    $central .
                        pack(
                            'VvvvvVVv',
                            0x06054b50,
                            0,
                            0,
                            $index,
                            $index,
                            strlen($central),
                            $offset,
                            0,
                        ),
                );
            } else {
                self::put($stream, str_repeat("\0", 1024));
            }
            $size = ftell($stream);
            rewind($stream);
            return ['stream' => $stream, 'size' => $size, 'files' => $index];
        } catch (Throwable $e) {
            fclose($stream);
            throw $e;
        }
    }
}
