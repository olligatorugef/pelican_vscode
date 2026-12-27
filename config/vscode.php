<?php

return [
    // VS Code in the browser (served by the panel, files go through the panel API).
    'web_enabled' => (bool) env('VSCODE_WEB_ENABLED', false),

    // "Open in VS Code" on the user's computer (needs the "Pelican Panel" extension).
    'desktop_enabled' => (bool) env('VSCODE_DESKTOP_ENABLED', true),

    // Lifetime of the access given to VS Code.
    'web_token_hours' => (int) env('VSCODE_WEB_TOKEN_HOURS', 12),
    'desktop_token_days' => (int) env('VSCODE_DESKTOP_TOKEN_DAYS', 30),

    // VS Code for the Web: only the pinned Code - OSS 1.151.1 package is supported.
    'web_package' => 'code-oss',
    'web_version' => '1.151.1',
    // SHA-512 of the package in the npm registry, checked before anything is extracted.
    'web_integrity' => 'sha512-B1nBpIy30huhYj3cQmQispFV1y5X2lZOMQ7LyHbZRVSsKMR4E18BiSgmL0PSXD5+EveCXImDstL8nfb39xpnyQ==',

    // Marketplace extensions require a separately hosted web endpoint.
    // Configure a dedicated HTTPS domain, separate from the panel's registered domain.
    'web_endpoint_url_template' => env('VSCODE_WEB_ENDPOINT_URL_TEMPLATE', ''),
    'open_vsx' => (bool) env('VSCODE_OPEN_VSX', false),

    // Largest file VS Code can open or save, in bytes.
    'max_file_size' => (int) env('VSCODE_MAX_FILE_SIZE', 50 * 1024 * 1024),

    // Links to install the desktop extension.
    'extension_id' => 'xolli.pelican-remote',
    'extension_vsix' => 'https://github.com/olligatorugef/pelican_vscode/releases/latest/download/pelican-remote.vsix',
];
