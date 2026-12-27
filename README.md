<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/docs/cover.png" alt="VS Code for Pelican Panel"></p>

<h1 align="center">VS Code for Pelican Panel</h1>

<p align="center">Edit your game server files in <b>VS Code</b>, in the browser or on your own computer.<br>Console and power controls built in. Every subuser permission is respected.</p>

<p align="center"><a href="https://github.com/olligatorugef/pelican_vscode/blob/main/README.fr.md">Français</a> · <a href="https://github.com/olligatorugef/pelican_vscode/releases">Releases</a> · MIT</p>

---

<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/docs/screen-1.png" alt="VS Code in the browser"></p>
<p align="center"><img src="https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/docs/screen-2.png" alt="The VS Code menu and power controls"></p>

## What it does

A **VS Code** menu appears on the **Files** page of every server:

| | |
|---|---|
| **Open VS Code in the browser** | Full VS Code (the open-source Code - OSS build) served by your panel. Nothing to install for your users. Themes and language extensions from [Open VSX](https://open-vsx.org), only when a separate HTTPS domain is configured. |
| **Open in VS Code on my computer** | Opens the server as a folder in the user's own VS Code (also VS Code Insiders, Cursor and VSCodium) with the free **Pelican Panel** extension. |
| **Revoke VS Code access** | Cuts every VS Code window opened on this server, at once. |

In both VS Codes:

- **Files**: open, edit, save, create, rename, move and delete files and folders.
- **Console**: live server console in the terminal panel; type a command and press Enter (`Ctrl+Alt+C`).
- **Power**: the server name and state in the status bar; click it to start, stop, restart or kill.
- **Find a file**: search the whole server by name (`Ctrl+P`).
- **Live refresh**: files changed by the server show up in the explorer and in open editors.
- **Read-only** for users without the `file.create` permission.

## Security

- Everything goes through the panel API, with the **user's own permissions** (`file.read`, `file.update`, `control.console`...). A subuser without `file.read` does not even see the button.
- VS Code gets a **token for one server only**, never the user's session. It lasts 12 hours in the browser and 30 days on a computer (both configurable). Only a SHA-256 hash is stored.
- Every change is written to the server's **activity log**, marked `via: vscode`.
- Users revoke their access from the Files page. Expired tokens are cleaned up every day.

## Permissions and Pelican MCP

The plugin adds its own subuser permissions in **Server → Users**. They come on top of the panel's file, console and SFTP permissions, which still decide what can be read and changed. Server owners and admins always have them.

| Permission | Allows | Also needs |
| --- | --- | --- |
| `vscode.web` | VS Code in the browser | File: read |
| `vscode.desktop` | VS Code on the user's computer | File: read |

Taking a permission away also closes the VS Code windows already open with it. Existing subusers need these permissions before they can open VS Code.

With the [Pelican MCP](https://github.com/olligatorugef/pelican_mcp) plugin installed, AI assistants also get `vscode_links`: the browser and desktop links the user may use (scope `files:read`).

## Install

1. Install the plugin from the Pelican plugin page (or copy this folder to `plugins/vscode` and run `php artisan p:plugin:install vscode`).
2. **VS Code in the browser**: open the plugin settings, turn on **Install or update VS Code for the Web** and save. Or run:
   ```bash
   php artisan vscode:install-web
   ```
   The installer downloads the pinned `code-oss@1.151.1` npm package and verifies its committed SHA-512 integrity before extraction. Custom versions and download URLs are not accepted.
3. **VS Code on the computer**: users install the **Pelican Panel** extension (`xolli.pelican-remote`) once, or drag `pelican-remote.vsix` from the [releases](https://github.com/olligatorugef/pelican_vscode/releases) into VS Code.

### Settings

| Setting | Default | `.env` |
|---|---|---|
| VS Code in the browser | off by default; enable after installation | `VSCODE_WEB_ENABLED` |
| VS Code on the computer | on | `VSCODE_DESKTOP_ENABLED` |
| Open VSX extension marketplace | off until an isolated domain is configured | `VSCODE_OPEN_VSX` |
| Isolated web extension host | unset | `VSCODE_WEB_ENDPOINT_URL_TEMPLATE` |
| Browser access lifetime | 12 hours | `VSCODE_WEB_TOKEN_HOURS` |
| Computer access lifetime | 30 days | `VSCODE_DESKTOP_TOKEN_DAYS` |
| Largest file VS Code can open | 50 MB | `VSCODE_MAX_FILE_SIZE` |

### Turning on the extension marketplace

Marketplace extensions run code in the browser, so they never run on the panel's own domain. Open VSX stays off until a **separate domain** is set: not the panel's domain, and not another of its subdomains. Without it, extensions a browser kept from an earlier install are disabled too. Point a wildcard DNS record of that domain to the panel and serve only the VS Code files there:

```nginx
server {
    listen 443 ssl;
    server_name *.extensions.example.net;
    ssl_certificate     /etc/letsencrypt/live/extensions.example.net/fullchain.pem; # wildcard
    ssl_certificate_key /etc/letsencrypt/live/extensions.example.net/privkey.pem;

    root /var/www/pelican/storage/app/vscode-web/1.151.1;
    include mime.types;
    location /out/ {
        add_header Access-Control-Allow-Origin *;
        add_header X-Content-Type-Options nosniff;
    }
    location / { return 404; }
}
```

Then set `https://{{uuid}}.extensions.example.net` in the plugin settings and turn on Open VSX.

## How it works

```
Browser ──> panel /vscode/{server} ──> VS Code for the Web (static files served by the panel)
                                            │  built-in "Pelican Panel" extension
Desktop VS Code + extension ───────────────┤
                                            ▼
                         panel /api/vscode/servers/{server}/...  (bearer token, CORS)
                                            ▼
                                   Wings (files, console, power)
```

The VS Code extension in `extension/` is one plain JavaScript file. It runs both in the browser and in desktop VS Code, and only uses `fetch`.

## VS Code for the Web package

The installer accepts only the pinned npm package version and its SHA-512 integrity value committed in the plugin. Custom builds and download URLs are not supported in this release.

## License

MIT © X_olli. VS Code for the Web is built from [Code - OSS](https://github.com/microsoft/vscode) (MIT). "Visual Studio Code" is a trademark of Microsoft; this project is not affiliated with Microsoft.
