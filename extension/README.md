# Pelican Panel for VS Code

Edit the files of your [Pelican](https://pelican.dev) game servers in VS Code, with the server console and power controls built in.

This extension works with the **VS Code** plugin for Pelican Panel: <https://github.com/olligatorugef/pelican_vscode>.

## How to use it

1. In the panel, open your server, go to **Files** and click **VS Code → Open in VS Code on my computer**.
2. Your browser asks to open VS Code: accept. VS Code asks to open the link: accept.
3. The server opens as a folder. Edit and save files as usual: every change goes through the panel.

## Features

- **Files**: open, edit, create, rename, move and delete files and folders. Large files and binary files work too.
- **Console**: `Pelican: Open server console` (`Ctrl+Alt+C`) shows the live console; type a command and press Enter.
- **Power**: click the server name in the status bar to start, stop, restart or kill the server.
- **Find a file**: `Pelican: Find a file by name` (`Ctrl+P`) searches the whole server.
- **Shell**: `Pelican: Open a shell in the server` (`Ctrl+Alt+S`) opens a terminal inside the server container, when the panel has the shell turned on. `Pelican: Copy SSH command` gives the command for any SSH client.
- **Live refresh**: files changed by the server show up by themselves.
- **Same permissions as the panel**: a subuser only sees and does what the server owner allowed.

## Security

The link from the panel gives VS Code access to **one server**, with **your** permissions, for a limited time (30 days by default). It is stored in VS Code's secret storage. Revoke it at any time from the panel (**Files → VS Code → Revoke VS Code access**) or with `Pelican: Forget this server's access`.

## License

MIT
