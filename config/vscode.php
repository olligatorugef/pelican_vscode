<?php

return [
    // VS Code in the browser (served by the panel, files go through the panel API).
    'web_enabled' => (bool) env('VSCODE_WEB_ENABLED', true),

    // "Open in VS Code" on the user's computer (needs the "Pelican Panel" extension).
    'desktop_enabled' => (bool) env('VSCODE_DESKTOP_ENABLED', true),

    // Lifetime of the access given to VS Code.
    'web_token_hours' => (int) env('VSCODE_WEB_TOKEN_HOURS', 12),
    'desktop_token_days' => (int) env('VSCODE_DESKTOP_TOKEN_DAYS', 30),

    // VS Code for the Web build (Code - OSS, MIT) downloaded by `php artisan vscode:install-web`.
    'web_version' => env('VSCODE_WEB_VERSION', '1.151.1'),
    'web_download' => env('VSCODE_WEB_DOWNLOAD', 'https://github.com/olligatorugef/pelican_vscode/releases/download/vscode-web-%1$s/vscode-web-%1$s.tar.gz'),

    // Extension marketplace used by VS Code in the browser. Open VSX is free and open: https://open-vsx.org
    'open_vsx' => (bool) env('VSCODE_OPEN_VSX', true),

    // Shell inside the server container (SSH and VS Code terminal). Needs the agent on each Wings node:
    // https://github.com/olligatorugef/pelican_vscode#ssh
    'ssh_enabled' => (bool) env('VSCODE_SSH_ENABLED', false),
    'ssh_port' => (int) env('VSCODE_SSH_PORT', 2222),

    // Largest file VS Code can open or save, in bytes.
    'max_file_size' => (int) env('VSCODE_MAX_FILE_SIZE', 50 * 1024 * 1024),

    // Links to install the desktop extension.
    'extension_id' => 'xolli.pelican-remote',
    'extension_vsix' => 'https://github.com/olligatorugef/pelican_vscode/releases/latest/download/pelican-remote.vsix',
];
