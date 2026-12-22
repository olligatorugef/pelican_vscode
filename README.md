<p align="center"><img src="extension/icon.png" width="96" alt=""></p>

<h1 align="center">VS Code for Pelican Panel</h1>

<p align="center">Edit your game server files in <b>VS Code</b>, in the browser or on your own computer.<br>The server console and power controls are built in, and every subuser permission is respected.</p>

<p align="center"><a href="README.fr.md">Français</a> · <a href="https://github.com/olligatorugef/pelican_vscode/releases">Releases</a> · MIT</p>

---

## What it does

A **VS Code** menu appears on the **Files** page of every server:

| | |
|---|---|
| **Open VS Code in the browser** | Full VS Code (the open-source Code - OSS build) served by your panel. Nothing to install for your users. Themes and language extensions from [Open VSX](https://open-vsx.org). |
| **Open in VS Code on my computer** | Opens the server as a folder in the user's own VS Code (also VS Code Insiders, Cursor and VSCodium) with the free **Pelican Panel** extension. |
| **Revoke VS Code access** | Cuts every VS Code window opened on this server, at once. |

In both VS Codes:

- **Files**: open, edit, save, create, rename, move and delete files and folders.
- **Console**: live server console in the terminal panel; type a command and press Enter (`Ctrl+Alt+C`).
- **Power**: the server name and state in the status bar; click it to start, stop, restart or kill.
- **Find a file**: search the whole server by name (`Ctrl+P`).

## Security

- Everything goes through the panel API, with the **user's own permissions** (`file.read`, `file.update`, `control.console`...). A subuser without `file.read` does not even see the button.
- VS Code gets a **token for one server only**, never the user's session. It lasts 12 hours in the browser and 30 days on a computer (both configurable). Only a SHA-256 hash is stored.
- Every change is written to the server's **activity log**, marked `via: vscode`.
- Users revoke their access from the Files page. Expired tokens are cleaned up every day.

## Install

1. Install the plugin from the Pelican plugin page (or copy this folder to `plugins/vscode` and run `php artisan p:plugin:install vscode`).
2. **VS Code in the browser**: open the plugin settings, turn on **Install or update VS Code for the Web** and save. Or run:
   ```bash
   php artisan vscode:install-web
   ```
   This downloads about 65 MB (Code - OSS built by this repository's GitHub Actions workflow) to `storage/app/vscode-web`.
3. **VS Code on the computer**: users install the **Pelican Panel** extension (`xolli.pelican-remote`) once, or drag `pelican-remote.vsix` from the [releases](https://github.com/olligatorugef/pelican_vscode/releases) into VS Code.

### Settings

| Setting | Default | `.env` |
|---|---|---|
| VS Code in the browser | on | `VSCODE_WEB_ENABLED` |
| VS Code on the computer | on | `VSCODE_DESKTOP_ENABLED` |
| Open VSX extension marketplace | on | `VSCODE_OPEN_VSX` |
| Browser access lifetime | 12 hours | `VSCODE_WEB_TOKEN_HOURS` |
| Computer access lifetime | 30 days | `VSCODE_DESKTOP_TOKEN_DAYS` |
| Largest file VS Code can open | 50 MB | `VSCODE_MAX_FILE_SIZE` |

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

## SSH

A real shell inside the server container needs an agent on each Wings node, because Wings does not offer one. It is not part of this version. Pelican's built-in **SFTP** still works with any SFTP client.

## Build VS Code for the Web yourself

Run the **Build VS Code for the Web** workflow (Actions tab) with a VS Code version. It builds `microsoft/vscode` (`gulp vscode-web-min`) and attaches `vscode-web-<version>.tar.gz` to a release. Point `VSCODE_WEB_DOWNLOAD` to your own fork if you want.

## License

MIT © X_olli. VS Code for the Web is built from [Code - OSS](https://github.com/microsoft/vscode) (MIT). "Visual Studio Code" is a trademark of Microsoft; this project is not affiliated with Microsoft.
