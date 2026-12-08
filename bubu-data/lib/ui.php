<?php
function ui_icon(string $name): string
{
    $allowed = [
        'file',
        'folder',
        'agents',
        'user',
        'logout',
        'upload',
        'download',
        'edit',
        'trash',
        'link',
        'shield',
        'lock',
        'plus',
        'search',
        'close',
        'check-circle',
        'warning',
        'copy',
        'chevron-right',
    ];
    if (!in_array($name, $allowed, true)) {
        $name = 'file';
    }
    return '<svg class="ui-icon" aria-hidden="true" focusable="false"><use href="assets/brand/icons/sprite.svg#bubu-' .
        $name .
        '"></use></svg>';
}
function ui_file_icon(string $filename): string
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($ext === 'jpeg') {
        $ext = 'jpg';
    }
    if (
        !in_array(
            $ext,
            ['jpg', 'png', 'pdf', 'docx', 'xlsx', 'txt', 'csv', 'json', 'md', 'zip'],
            true,
        )
    ) {
        return ui_icon('file');
    }
    return '<img class="filetype-icon" src="assets/brand/filetypes/' .
        $ext .
        '.svg" alt="" width="24" height="24">';
}

/** Bind browser caches to actual public asset bytes, independent of release labels. */
function ui_asset(string $path): string
{
    static $versions = [];
    if (!preg_match('~^assets/[A-Za-z0-9_./-]+$~D', $path) || str_contains($path, '..')) {
        throw new InvalidArgumentException('Invalid public asset path.');
    }
    if (!isset($versions[$path])) {
        $file = realpath(__DIR__ . '/../' . $path);
        $assets = realpath(__DIR__ . '/../assets');
        if (
            $file === false ||
            $assets === false ||
            !str_starts_with($file, $assets . DIRECTORY_SEPARATOR) ||
            !is_file($file)
        ) {
            throw new RuntimeException('Public asset is missing.');
        }
        $versions[$path] = substr(hash_file('sha256', $file), 0, 16);
    }
    return $path . '?v=' . $versions[$path];
}

/** One stylesheet owns tokens, components and responsive states. */
function ui_styles(): void
{
    echo '<link rel="stylesheet" href="' . Security::e(ui_asset('assets/style.css')) . '">' . "\n";
}

function ui_format_size(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KiB';
    }
    if ($bytes < 1073741824) {
        return round($bytes / 1048576, 1) . ' MiB';
    }
    return round($bytes / 1073741824, 2) . ' GiB';
}

function ui_explorer_url(string $path, string $tab = 'files'): string
{
    return 'dashboard.php?' . http_build_query(['tab' => $tab, 'folder' => $path]);
}

/** Shared navigation and surface for account, access and help sections. */
function ui_workspace_start(string $tab): void
{
    $sections = [
        'agents' => ['agent-access' => 'Access', 'agent-connection' => 'Connect a client'],
        'account' => [
            'account-storage' => 'Storage',
            'account-password' => 'Password',
            'account-2fa' => 'Two-factor authentication',
            'account-audit' => 'Activity',
        ],
        'help' => [
            'help-files' => 'Files',
            'help-repositories' => 'Projects',
            'help-export' => 'Downloads',
            'help-agents' => 'Agents',
            'help-account' => 'Account',
        ],
    ];
    echo '<div class="settings-workspace"><div class="workspace-navigation"><nav aria-label="On this page">';
    foreach ($sections[$tab] as $id => $label) {
        echo '<a href="#' . Security::e($id) . '">' . Security::e($label) . '</a>';
    }
    echo '</nav></div><div class="workspace-sections">';
}
function ui_workspace_end(): void
{
    echo '</div></div>';
}

/** Load each controller only in the area that owns its UI. */
function ui_scripts(string $tab): void
{
    $scripts = [];
    if (in_array($tab, ['files', 'folders', 'agents', 'account'], true)) {
        $scripts[] = 'app';
    }
    $scripts[] = 'ui';
    if (in_array($tab, ['files', 'folders', 'repositories'], true)) {
        $scripts[] = 'desktop-browser';
    }
    if ($tab === 'repositories') {
        $scripts[] = 'repository';
    }
    foreach ($scripts as $name) {
        echo '<script src="' .
            Security::e(ui_asset('assets/' . $name . '.js')) .
            '" defer></script>' .
            "\n";
    }
}
