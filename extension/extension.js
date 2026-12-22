// Pelican Panel for VS Code.
// One plain CommonJS file that runs in desktop VS Code and in VS Code for the Web:
// it only uses fetch, TextEncoder and the VS Code API.
//
// A server is opened as a virtual folder:  pelican://<server short id>@<panel host>/
// Every file operation goes through the panel (https://<panel host>/api/vscode/...),
// with a token the panel created for this user and server.

const vscode = require('vscode');

const SCHEME = 'pelican';
const DIR_TTL = 3000; // ms a directory listing is reused for stat() calls

/** @type {vscode.ExtensionContext} */
let ctx;
/** @type {Map<string, Client>} */
const clients = new Map();
let statusItem;

// ---------------------------------------------------------------- client

class ApiError extends Error {
  constructor(status, message) {
    super(message);
    this.status = status;
  }
}

class Client {
  constructor(authority, token) {
    const at = authority.indexOf('@');
    this.authority = authority;
    this.server = authority.slice(0, at);
    this.host = authority.slice(at + 1);
    this.base = `https://${this.host}/api/vscode/servers/${encodeURIComponent(this.server)}`;
    this.token = token;
    this.dirs = new Map();
    this.seen = new Map(); // directory -> { sig, used } for the change poller
    this.info = null;
  }

  /** False when the user may only read files (no file.create permission). */
  canWrite() {
    const perms = (this.info && this.info.permissions) || [];
    return perms.includes('*') || perms.includes('file.create');
  }

  async request(method, path, { query, body, raw } = {}) {
    const url = new URL(this.base + path);
    for (const [k, v] of Object.entries(query || {})) url.searchParams.set(k, v);
    const headers = { Authorization: `Bearer ${this.token}`, Accept: 'application/json' };
    let payload;
    if (body instanceof Uint8Array) {
      headers['Content-Type'] = 'application/octet-stream';
      payload = body;
    } else if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      payload = JSON.stringify(body);
    }
    let res;
    try {
      res = await fetch(url, { method, headers, body: payload });
    } catch (e) {
      throw new ApiError(0, `The panel ${this.host} cannot be reached (${e.message}).`);
    }
    if (!res.ok) {
      let message = `${res.status} ${res.statusText}`;
      try {
        const data = await res.json();
        message = data.message || data.error || message;
      } catch (_) { /* not JSON */ }
      throw new ApiError(res.status, message);
    }
    if (raw) return new Uint8Array(await res.arrayBuffer());
    if (res.status === 204) return null;
    return res.json();
  }

  async getInfo(force = false) {
    if (!this.info || force) this.info = await this.request('GET', '/info');
    return this.info;
  }

  async list(dir) {
    const hit = this.dirs.get(dir);
    if (hit && Date.now() - hit.time < DIR_TTL) return hit.entries;
    const data = await this.request('GET', '/files/list', { query: { directory: dir } });
    this.dirs.set(dir, { time: Date.now(), entries: data.entries });
    const prev = this.seen.get(dir);
    this.seen.set(dir, { sig: signature(data.entries), entries: data.entries, used: Date.now(), polled: prev ? prev.polled : 0 });
    return data.entries;
  }

  forget(dir) {
    if (dir === undefined) this.dirs.clear();
    else this.dirs.delete(dir);
  }
}

function signature(entries) {
  return entries.map((e) => `${e.name}|${e.directory ? 'd' : 'f'}|${e.size}|${e.modified}`).sort().join('\n');
}

function joinPath(dir, name) {
  return (dir === '/' ? '' : dir) + '/' + name;
}

function parentOf(path) {
  const i = path.replace(/\/+$/, '').lastIndexOf('/');
  return i <= 0 ? '/' : path.slice(0, i);
}

function nameOf(path) {
  return path.replace(/\/+$/, '').split('/').pop();
}

function normalize(path) {
  const p = '/' + path.split('/').filter(Boolean).join('/');
  return p;
}

async function tokenFor(authority) {
  const stored = await ctx.secrets.get(`pelican:${authority}`);
  if (stored) return stored;
  const web = vscode.workspace.getConfiguration('pelican').get('webTokens') || {};
  return web[authority] || null;
}

async function clientFor(uri) {
  const authority = uri.authority;
  let client = clients.get(authority);
  if (client) return client;
  const token = await tokenFor(authority);
  if (!token) {
    throw vscode.FileSystemError.NoPermissions('No access to this server yet: open it again from the panel ("Open in VS Code").');
  }
  client = new Client(authority, token);
  clients.set(authority, client);
  return client;
}

function toFsError(e, uri) {
  if (e instanceof vscode.FileSystemError) return e;
  if (e instanceof ApiError) {
    if (e.status === 404) return vscode.FileSystemError.FileNotFound(uri);
    if (e.status === 401) {
      clients.delete(uri.authority);
      return vscode.FileSystemError.NoPermissions('This access has expired or was revoked. Open the server again from the panel.');
    }
    if (e.status === 403) return vscode.FileSystemError.NoPermissions(e.message);
    if (e.status === 409) return vscode.FileSystemError.Unavailable(e.message);
    return vscode.FileSystemError.Unavailable(e.message);
  }
  return vscode.FileSystemError.Unavailable(String(e && e.message || e));
}

// ---------------------------------------------------------------- file system

class PelicanFS {
  constructor() {
    this._emitter = new vscode.EventEmitter();
    this.onDidChangeFile = this._emitter.event;
  }

  watch() {
    return new vscode.Disposable(() => {});
  }

  async stat(uri) {
    const path = normalize(uri.path);
    try {
      const client = await clientFor(uri);
      if (path === '/') return { type: vscode.FileType.Directory, ctime: 0, mtime: 0, size: 0 };
      const entries = await client.list(parentOf(path));
      const entry = entries.find((e) => e.name === nameOf(path));
      if (!entry) throw vscode.FileSystemError.FileNotFound(uri);
      const mtime = entry.modified ? Date.parse(entry.modified) || 0 : 0;
      const stat = {
        type: entry.directory ? vscode.FileType.Directory : vscode.FileType.File,
        ctime: mtime,
        mtime,
        size: entry.size || 0,
      };
      await client.getInfo().catch(() => null);
      if (!client.canWrite()) stat.permissions = vscode.FilePermission.Readonly;
      return stat;
    } catch (e) {
      throw toFsError(e, uri);
    }
  }

  async readDirectory(uri) {
    try {
      const client = await clientFor(uri);
      const entries = await client.list(normalize(uri.path));
      return entries.map((e) => [e.name, e.directory ? vscode.FileType.Directory : vscode.FileType.File]);
    } catch (e) {
      throw toFsError(e, uri);
    }
  }

  async readFile(uri) {
    try {
      const client = await clientFor(uri);
      return await client.request('GET', '/files/read', { query: { path: normalize(uri.path) }, raw: true });
    } catch (e) {
      throw toFsError(e, uri);
    }
  }

  async writeFile(uri, content, options) {
    const path = normalize(uri.path);
    let exists = true;
    try {
      await this.stat(uri);
    } catch (_) {
      exists = false;
    }
    if (!exists && !options.create) throw vscode.FileSystemError.FileNotFound(uri);
    if (exists && options.create && !options.overwrite) throw vscode.FileSystemError.FileExists(uri);
    try {
      const client = await clientFor(uri);
      await client.request('POST', '/files/write', { query: { path }, body: content });
      client.forget(parentOf(path));
    } catch (e) {
      throw toFsError(e, uri);
    }
    this._emitter.fire([{ type: exists ? vscode.FileChangeType.Changed : vscode.FileChangeType.Created, uri }]);
  }

  async createDirectory(uri) {
    const path = normalize(uri.path);
    try {
      const client = await clientFor(uri);
      await client.request('POST', '/files/mkdir', { body: { path } });
      client.forget(parentOf(path));
    } catch (e) {
      throw toFsError(e, uri);
    }
    this._emitter.fire([{ type: vscode.FileChangeType.Created, uri }]);
  }

  async delete(uri) {
    const path = normalize(uri.path);
    try {
      const client = await clientFor(uri);
      await client.request('POST', '/files/delete', { body: { paths: [path] } });
      client.forget(parentOf(path));
      client.forget(path);
    } catch (e) {
      throw toFsError(e, uri);
    }
    this._emitter.fire([{ type: vscode.FileChangeType.Deleted, uri }]);
  }

  async rename(oldUri, newUri, options) {
    if (oldUri.authority !== newUri.authority) {
      throw vscode.FileSystemError.Unavailable('Files can only be moved inside the same server.');
    }
    const from = normalize(oldUri.path);
    const to = normalize(newUri.path);
    if (!options.overwrite) {
      let exists = true;
      try {
        await this.stat(newUri);
      } catch (_) {
        exists = false;
      }
      if (exists) throw vscode.FileSystemError.FileExists(newUri);
    }
    try {
      const client = await clientFor(oldUri);
      await client.request('POST', '/files/move', { body: { from, to } });
      client.forget(parentOf(from));
      client.forget(parentOf(to));
      client.forget(from);
    } catch (e) {
      throw toFsError(e, oldUri);
    }
    this._emitter.fire([
      { type: vscode.FileChangeType.Deleted, uri: oldUri },
      { type: vscode.FileChangeType.Created, uri: newUri },
    ]);
  }

  /**
   * The panel cannot push file changes, so folders seen recently are listed again every few
   * seconds while VS Code has focus. Files the server changed then refresh in the explorer and
   * in editors that have no unsaved changes.
   */
  startPolling(seconds) {
    const tick = async () => {
      if (vscode.window.state && vscode.window.state.focused === false) return;
      for (const client of clients.values()) {
        const now = Date.now();
        const dirs = [...client.seen.entries()]
          .filter(([, v]) => now - v.used < 10 * 60 * 1000)
          .sort((a, b) => a[1].polled - b[1].polled)
          .slice(0, 6);
        for (const [dir, before] of dirs) {
          let entries;
          try {
            client.forget(dir);
            const data = await client.request('GET', '/files/list', { query: { directory: dir } });
            entries = data.entries;
          } catch (_) {
            continue;
          }
          const sig = signature(entries);
          client.seen.set(dir, { sig, entries, used: before.used, polled: Date.now() });
          client.dirs.set(dir, { time: Date.now(), entries });
          if (sig === before.sig) continue;
          const old = new Map((before.entries || []).map((e) => [e.name, e]));
          const events = [];
          const uri = (path) => vscode.Uri.from({ scheme: SCHEME, authority: client.authority, path });
          for (const e of entries) {
            const o = old.get(e.name);
            if (!o) events.push({ type: vscode.FileChangeType.Created, uri: uri(joinPath(dir, e.name)) });
            else if (!e.directory && (o.size !== e.size || o.modified !== e.modified)) events.push({ type: vscode.FileChangeType.Changed, uri: uri(joinPath(dir, e.name)) });
            old.delete(e.name);
          }
          for (const name of old.keys()) events.push({ type: vscode.FileChangeType.Deleted, uri: uri(joinPath(dir, name)) });
          events.push({ type: vscode.FileChangeType.Changed, uri: uri(dir) });
          this._emitter.fire(events);
        }
      }
    };
    const timer = setInterval(() => tick().catch(() => {}), Math.max(3, seconds) * 1000);
    return new vscode.Disposable(() => clearInterval(timer));
  }

  refresh(authority) {
    const client = clients.get(authority);
    if (client) client.forget();
    const root = vscode.Uri.from({ scheme: SCHEME, authority, path: '/' });
    this._emitter.fire([{ type: vscode.FileChangeType.Changed, uri: root }]);
  }
}

// ---------------------------------------------------------------- console

const ANSI_RESET = '\x1b[0m';

function openConsole(client, name) {
  const terminal = vscode.window.createTerminal({ name: `Console: ${name}`, pty: consolePty(client, name), iconPath: new vscode.ThemeIcon('server-process') });
  terminal.show();
  return terminal;
}

function consolePty(client, name) {
  const writeEmitter = new vscode.EventEmitter();
  let timer;
  let last = [];
  let input = '';
  let closed = false;

  const write = (text) => writeEmitter.fire(text);

  const poll = async () => {
    if (closed) return;
    try {
      const data = await client.request('GET', '/console', { query: { lines: 200 } });
      const lines = data.lines || [];
      // Print only the lines after the last ones already shown.
      let start = 0;
      if (last.length) {
        const tail = last.slice(-3).join('\n');
        for (let i = lines.length - 1; i >= 0; i--) {
          if (lines.slice(Math.max(0, i - 2), i + 1).join('\n') === tail) {
            start = i + 1;
            break;
          }
        }
      }
      const fresh = lines.slice(start);
      if (fresh.length) {
        if (input) write('\r\x1b[2K');
        write(fresh.map((l) => l.replace(/\r?\n/g, '') + ANSI_RESET).join('\r\n') + '\r\n');
        if (input) write(`\x1b[36m> \x1b[0m${input}`);
      }
      last = lines;
    } catch (e) {
      write(`\r\n\x1b[31m[console] ${e.message}\x1b[0m\r\n`);
      if (e.status === 401 || e.status === 403) return;
    }
    const seconds = vscode.workspace.getConfiguration('pelican').get('consolePollSeconds') || 2;
    timer = setTimeout(poll, seconds * 1000);
  };

  const pty = {
    onDidWrite: writeEmitter.event,
    open: () => {
      write(`\x1b[36m● ${name}\x1b[0m: console of the server. Type a command and press Enter.\r\n`);
      poll();
    },
    close: () => {
      closed = true;
      clearTimeout(timer);
    },
    handleInput: async (data) => {
      if (data === '\r') {
        const command = input.trim();
        input = '';
        write('\r\n');
        if (!command) return;
        try {
          await client.request('POST', '/command', { body: { command } });
          clearTimeout(timer);
          setTimeout(poll, 400);
        } catch (e) {
          write(`\x1b[31m[console] ${e.message}\x1b[0m\r\n`);
        }
      } else if (data === '\x7f') {
        if (input.length) {
          input = input.slice(0, -1);
          write('\b \b');
        }
      } else if (data === '\x03') {
        input = '';
        write('^C\r\n');
      } else if (data >= ' ' || data.length > 1) {
        const text = data.replace(/[\r\n]+/g, ' ');
        input += text;
        write(text);
      }
    },
  };

  return pty;
}

// ---------------------------------------------------------------- shell (SSH agent)

function shellPty(client, name) {
  const writeEmitter = new vscode.EventEmitter();
  const closeEmitter = new vscode.EventEmitter();
  const decoder = new TextDecoder();
  let ws = null;
  let size = { columns: 120, rows: 30 };
  const write = (t) => writeEmitter.fire(t);
  const send = (msg) => ws && ws.readyState === 1 && ws.send(JSON.stringify(msg));

  return {
    onDidWrite: writeEmitter.event,
    onDidClose: closeEmitter.event,
    open: async (dims) => {
      if (dims) size = dims;
      if (typeof WebSocket !== 'function') {
        write('\x1b[31mThis version of VS Code cannot open WebSockets. Update VS Code, or use the SSH command (Pelican: Copy SSH command).\x1b[0m\r\n');
        return;
      }
      write(`\x1b[36m\u25cf ${name}\x1b[0m: shell inside the server container. Type "exit" to close it.\r\n`);
      let ticket;
      try {
        ticket = await client.request('POST', '/shell');
      } catch (e) {
        write(`\x1b[31m${e.message}\x1b[0m\r\n`);
        return;
      }
      const url = `${ticket.url}?ticket=${encodeURIComponent(ticket.ticket)}&cols=${size.columns}&rows=${size.rows}`;
      ws = new WebSocket(url);
      ws.binaryType = 'arraybuffer';
      ws.onmessage = (ev) => {
        if (typeof ev.data === 'string') {
          let msg;
          try {
            msg = JSON.parse(ev.data);
          } catch (_) {
            return write(ev.data);
          }
          if (msg.type === 'error') write(`\x1b[31m${msg.message}\x1b[0m\r\n`);
          if (msg.type === 'exit') write(`\r\n\x1b[90m[shell closed, exit code ${msg.code}]\x1b[0m\r\n`);
          return;
        }
        write(decoder.decode(new Uint8Array(ev.data), { stream: true }));
      };
      ws.onerror = () => write(`\r\n\x1b[31mThe shell agent on ${ticket.url.replace(/^wss?:\/\//, '').replace(/\/shell$/, '')} cannot be reached. Is it installed on this node, and is the port open?\x1b[0m\r\n`);
      ws.onclose = (ev) => {
        if (ev.code === 1000) setTimeout(() => closeEmitter.fire(), 800);
      };
    },
    close: () => ws && ws.close(),
    handleInput: (data) => send({ type: 'input', data }),
    setDimensions: (dims) => {
      size = dims;
      send({ type: 'resize', cols: dims.columns, rows: dims.rows });
    },
  };
}

// ---------------------------------------------------------------- helpers

function currentAuthority() {
  const editor = vscode.window.activeTextEditor;
  if (editor && editor.document.uri.scheme === SCHEME) return editor.document.uri.authority;
  const folder = (vscode.workspace.workspaceFolders || []).find((f) => f.uri.scheme === SCHEME);
  return folder ? folder.uri.authority : null;
}

async function currentClient() {
  const authority = currentAuthority();
  if (!authority) {
    vscode.window.showWarningMessage('Open a server from the Pelican panel first ("Open in VS Code").');
    return null;
  }
  return clientFor(vscode.Uri.from({ scheme: SCHEME, authority, path: '/' }));
}

async function refreshStatus() {
  const authority = currentAuthority();
  vscode.commands.executeCommand('setContext', 'pelican.connected', !!authority);
  if (!authority) {
    statusItem.hide();
    return;
  }
  try {
    const client = await clientFor(vscode.Uri.from({ scheme: SCHEME, authority, path: '/' }));
    const info = await client.getInfo();
    const res = await client.request('GET', '/resources').catch(() => null);
    const state = res ? res.state : 'unknown';
    const icon = { running: '$(pass-filled)', starting: '$(loading~spin)', stopping: '$(loading~spin)', offline: '$(circle-slash)' }[state] || '$(server)';
    statusItem.text = `${icon} ${info.name}`;
    statusItem.tooltip = res
      ? `${info.name} · ${state}\nCPU ${res.cpu}% · RAM ${res.memory_mb} MB${res.memory_limit_mb ? ' / ' + res.memory_limit_mb + ' MB' : ''}\nClick to start, stop or restart`
      : info.name;
    statusItem.show();
  } catch (_) {
    statusItem.hide();
  }
}

// ---------------------------------------------------------------- activation

function activate(context) {
  ctx = context;
  const fs = new PelicanFS();

  context.subscriptions.push(
    vscode.workspace.registerFileSystemProvider(SCHEME, fs, { isCaseSensitive: true }),

    vscode.window.registerUriHandler({
      // vscode://xolli.pelican-remote/open?panel=https://panel.example.com&server=abcd1234&token=...
      handleUri: async (uri) => {
        const params = new URLSearchParams(uri.query);
        const panel = params.get('panel');
        const server = params.get('server');
        const token = params.get('token');
        if (uri.path !== '/open' || !panel || !server || !token) {
          vscode.window.showErrorMessage('Invalid Pelican link.');
          return;
        }
        const host = new URL(panel).host;
        const authority = `${server}@${host}`;
        await context.secrets.store(`pelican:${authority}`, token);
        clients.delete(authority);
        const client = await clientFor(vscode.Uri.from({ scheme: SCHEME, authority, path: '/' }));
        let name = server;
        try {
          name = (await client.getInfo(true)).name;
        } catch (e) {
          vscode.window.showErrorMessage(`Pelican: ${e.message}`);
          return;
        }
        const root = vscode.Uri.from({ scheme: SCHEME, authority, path: '/' });
        const already = (vscode.workspace.workspaceFolders || []).some((f) => f.uri.toString() === root.toString());
        if (already) {
          fs.refresh(authority);
          vscode.window.showInformationMessage(`Pelican: ${name} is already open.`);
          return;
        }
        await vscode.commands.executeCommand('vscode.openFolder', root, { forceNewWindow: !!vscode.workspace.workspaceFolders });
      },
    }),

    vscode.commands.registerCommand('pelican.console', async () => {
      const client = await currentClient();
      if (!client) return;
      const info = await client.getInfo();
      openConsole(client, info.name);
    }),

    vscode.commands.registerCommand('pelican.shell', async () => {
      const client = await currentClient();
      if (!client) return;
      const info = await client.getInfo(true);
      if (!info.ssh) {
        vscode.window.showWarningMessage('Pelican: the shell is turned off on this panel, or your account lacks the console or SFTP permission.');
        return;
      }
      const terminal = vscode.window.createTerminal({ name: `Shell: ${info.name}`, pty: shellPty(client, info.name), iconPath: new vscode.ThemeIcon('terminal-bash') });
      terminal.show();
    }),

    vscode.window.registerTerminalProfileProvider('pelican.shell', {
      provideTerminalProfile: async () => {
        const client = await currentClient();
        if (!client) throw new Error('Open a Pelican server first.');
        const info = await client.getInfo(true);
        if (!info.ssh) throw new Error('The shell is turned off, or you lack the console or SFTP permission.');
        return new vscode.TerminalProfile({ name: `Shell: ${info.name}`, pty: shellPty(client, info.name), iconPath: new vscode.ThemeIcon('terminal-bash') });
      },
    }),

    vscode.window.registerTerminalProfileProvider('pelican.console', {
      provideTerminalProfile: async () => {
        const client = await currentClient();
        if (!client) throw new Error('Open a Pelican server first.');
        const info = await client.getInfo();
        return new vscode.TerminalProfile({ name: `Console: ${info.name}`, pty: consolePty(client, info.name), iconPath: new vscode.ThemeIcon('server-process') });
      },
    }),

    vscode.commands.registerCommand('pelican.copySsh', async () => {
      const client = await currentClient();
      if (!client) return;
      const info = await client.getInfo(true);
      if (!info.ssh) {
        vscode.window.showWarningMessage('Pelican: SSH is turned off on this panel, or your account lacks the console or SFTP permission.');
        return;
      }
      const command = `ssh ${info.ssh.username}@${info.ssh.host} -p ${info.ssh.port}`;
      await vscode.env.clipboard.writeText(command);
      vscode.window.showInformationMessage(`Copied: ${command} (log in with your panel password or an SSH key from your panel account).`);
    }),

    vscode.commands.registerCommand('pelican.power', async () => {
      const client = await currentClient();
      if (!client) return;
      const info = await client.getInfo();
      const pick = await vscode.window.showQuickPick(
        [
          { label: '$(debug-start) Start', signal: 'start' },
          { label: '$(debug-restart) Restart', signal: 'restart' },
          { label: '$(debug-stop) Stop', signal: 'stop' },
          { label: '$(close) Kill', signal: 'kill', description: 'Force stop, unsaved data may be lost' },
        ],
        { placeHolder: `${info.name}: power action` },
      );
      if (!pick) return;
      try {
        await client.request('POST', '/power', { body: { signal: pick.signal } });
        vscode.window.setStatusBarMessage(`Pelican: ${pick.signal} sent to ${info.name}`, 4000);
        setTimeout(refreshStatus, 2500);
      } catch (e) {
        vscode.window.showErrorMessage(`Pelican: ${e.message}`);
      }
    }),

    vscode.commands.registerCommand('pelican.findFile', async () => {
      const client = await currentClient();
      if (!client) return;
      const query = await vscode.window.showInputBox({ prompt: 'Part of the file name (3 characters or more)', placeHolder: 'server.properties' });
      if (!query || query.length < 3) return;
      try {
        const data = await client.request('GET', '/files/search', { query: { q: query } });
        if (!data.results.length) {
          vscode.window.showInformationMessage(`Pelican: no file matches "${query}".`);
          return;
        }
        const pick = await vscode.window.showQuickPick(
          data.results.map((r) => ({ label: `$(${r.directory ? 'folder' : 'file'}) ${nameOf(r.path)}`, description: r.path, path: r.path, directory: r.directory })),
          { placeHolder: `${data.results.length} result(s)`, matchOnDescription: true },
        );
        if (!pick) return;
        const target = vscode.Uri.from({ scheme: SCHEME, authority: client.authority, path: pick.path });
        if (pick.directory) await vscode.commands.executeCommand('revealInExplorer', target);
        else await vscode.window.showTextDocument(target);
      } catch (e) {
        vscode.window.showErrorMessage(`Pelican: ${e.message}`);
      }
    }),

    vscode.commands.registerCommand('pelican.refresh', () => {
      const authority = currentAuthority();
      if (authority) fs.refresh(authority);
    }),

    vscode.commands.registerCommand('pelican.openInPanel', async () => {
      const client = await currentClient();
      if (!client) return;
      const info = await client.getInfo();
      vscode.env.openExternal(vscode.Uri.parse(info.panel_url));
    }),

    vscode.commands.registerCommand('pelican.signOut', async () => {
      const authority = currentAuthority();
      if (!authority) return;
      await context.secrets.delete(`pelican:${authority}`);
      clients.delete(authority);
      vscode.window.showInformationMessage('Pelican: access forgotten on this computer. Revoke it in the panel too if you want.');
    }),
  );

  context.subscriptions.push(fs.startPolling(vscode.workspace.getConfiguration('pelican').get('refreshSeconds') || 10));

  statusItem = vscode.window.createStatusBarItem(vscode.StatusBarAlignment.Left, 100);
  statusItem.command = 'pelican.power';
  context.subscriptions.push(statusItem);
  context.subscriptions.push(vscode.workspace.onDidChangeWorkspaceFolders(refreshStatus));
  const interval = setInterval(refreshStatus, 15000);
  context.subscriptions.push({ dispose: () => clearInterval(interval) });
  refreshStatus().then(() => {
    if (currentAuthority() && vscode.workspace.getConfiguration('pelican').get('openConsoleOnStart')) {
      vscode.commands.executeCommand('pelican.console');
    }
  });
}

function deactivate() {}

module.exports = { activate, deactivate };
