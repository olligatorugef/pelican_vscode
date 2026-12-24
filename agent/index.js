#!/usr/bin/env node
// Pelican VS Code SSH agent.
//
// Runs on a Wings node and gives a shell inside a server's container:
//   - SSH:  ssh <panel user>.<server id>@<node> -p 2222   (same logins as SFTP: panel password or account SSH key)
//   - Web:  wss://<node>:2222/shell?ticket=...             (VS Code in the browser and on the computer)
// Both run on the same port. Logins are checked by the panel; the shell runs as the
// container's own unprivileged user, inside the container, like the server itself.
'use strict';

const crypto = require('crypto');
const fs = require('fs');
const http = require('http');
const https = require('https');
const net = require('net');
const path = require('path');
const tls = require('tls');
const { Server: SshServer, utils: sshUtils } = require('ssh2');
const { WebSocketServer } = require('ws');
const YAML = require('yaml');

const WINGS_CONFIG = process.env.WINGS_CONFIG || '/etc/pelican/config.yml';
const PORT = Number(process.env.PORT || 2222);
const STATE_DIR = process.env.STATE_DIR || '/var/lib/pelican-vscode-ssh';
const DOCKER_SOCKET = process.env.DOCKER_SOCKET || '/var/run/docker.sock';
const MAX_SESSIONS_PER_SERVER = Number(process.env.MAX_SESSIONS_PER_SERVER || 8);
const IDLE_TIMEOUT_MS = Number(process.env.IDLE_TIMEOUT_MINUTES || 60) * 60 * 1000;

const SHELL_CMD = ['/bin/sh', '-c', 'cd /home/container 2>/dev/null; if command -v bash >/dev/null 2>&1; then exec bash -l; else exec sh -l; fi'];

const log = (...args) => console.log(new Date().toISOString(), ...args);

// ------------------------------------------------------------------ config

function loadWings() {
  const cfg = YAML.parse(fs.readFileSync(WINGS_CONFIG, 'utf8'));
  const user = (cfg.system && cfg.system.user) || {};
  return {
    remote: String(cfg.remote || '').replace(/\/+$/, ''),
    tokenId: cfg.token_id,
    token: cfg.token,
    ssl: cfg.api && cfg.api.ssl && cfg.api.ssl.enabled ? { cert: cfg.api.ssl.cert, key: cfg.api.ssl.key } : null,
    // Never run the shell as root: use the same user Wings gives the server.
    uid: user.rootless && user.rootless.enabled ? user.rootless.container_uid : user.uid,
    gid: user.rootless && user.rootless.enabled ? user.rootless.container_gid : user.gid,
  };
}

let wings = loadWings();
if (!wings.remote || !wings.token || !wings.tokenId) throw new Error(`Missing remote/token in ${WINGS_CONFIG}`);
if (!wings.uid) throw new Error('Refusing to start: the container user would be root.');

function hostKeys() {
  fs.mkdirSync(STATE_DIR, { recursive: true, mode: 0o700 });
  const file = path.join(STATE_DIR, 'ssh_host_rsa_key');
  if (!fs.existsSync(file)) {
    const { privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 3072 });
    fs.writeFileSync(file, privateKey.export({ type: 'pkcs1', format: 'pem' }), { mode: 0o600 });
  }
  return [fs.readFileSync(file)];
}

// ------------------------------------------------------------------ panel

async function panelAuth(type, username, secret, ip) {
  const res = await fetch(`${wings.remote}/api/remote/sftp/auth`, {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${wings.tokenId}.${wings.token}`,
      Accept: 'application/vnd.pterodactyl.v1+json',
      'Content-Type': 'application/json',
      'User-Agent': 'pelican-vscode-ssh',
    },
    body: JSON.stringify({ type, username, password: secret, ip }),
  });
  if (res.status !== 200) return null;
  const data = await res.json();
  const perms = data.permissions || [];
  // Console access and the plugin's own "vscode.ssh" subuser permission are both needed.
  const allowed = perms.includes('*') || (perms.includes('control.console') && perms.includes('vscode.ssh'));
  return allowed ? { server: data.server, user: data.user, username } : { denied: true };
}

/** Tickets made by the panel for VS Code: HS256 JWT signed with the node token. */
const usedTickets = new Map();
function verifyTicket(ticket) {
  const parts = String(ticket || '').split('.');
  if (parts.length !== 3) return null;
  const expected = crypto.createHmac('sha256', wings.token).update(`${parts[0]}.${parts[1]}`).digest();
  const given = Buffer.from(parts[2], 'base64url');
  if (given.length !== expected.length || !crypto.timingSafeEqual(given, expected)) return null;
  let claims;
  try {
    claims = JSON.parse(Buffer.from(parts[1], 'base64url').toString('utf8'));
  } catch (_) {
    return null;
  }
  const now = Math.floor(Date.now() / 1000);
  if (claims.aud !== 'pelican-vscode-shell' || !claims.server_uuid || !claims.jti || !(claims.exp > now)) return null;
  if (usedTickets.has(claims.jti)) return null;
  usedTickets.set(claims.jti, claims.exp);
  for (const [jti, exp] of usedTickets) if (exp < now) usedTickets.delete(jti);
  return claims;
}

// ------------------------------------------------------------------ docker

function docker(method, urlPath, body) {
  return new Promise((resolve, reject) => {
    const payload = body ? JSON.stringify(body) : null;
    const req = http.request({ socketPath: DOCKER_SOCKET, method, path: urlPath, headers: payload ? { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(payload) } : {} }, (res) => {
      let data = '';
      res.on('data', (c) => (data += c));
      res.on('end', () => resolve({ status: res.statusCode, body: data ? safeJson(data) : null }));
    });
    req.on('error', reject);
    if (payload) req.write(payload);
    req.end();
  });
}

function safeJson(s) {
  try {
    return JSON.parse(s);
  } catch (_) {
    return s;
  }
}

const sessions = new Map(); // server uuid -> count

/**
 * Start a process in the server's container. Returns a duplex socket plus resize/close helpers.
 * The container id is the server uuid (that is how Wings names containers).
 */
async function containerExec(serverUuid, { cmd, tty, cols, rows, term }) {
  if (!/^[0-9a-f-]{36}$/.test(serverUuid)) throw new Error('Invalid server.');
  const inspect = await docker('GET', `/containers/${serverUuid}/json`);
  if (inspect.status === 404) throw new Error('This server has no container on this node yet.');
  if (!inspect.body || !inspect.body.State || !inspect.body.State.Running) throw new Error('The server is offline: start it first, then open the shell again.');
  if ((sessions.get(serverUuid) || 0) >= MAX_SESSIONS_PER_SERVER) throw new Error('Too many shells are open on this server.');

  const created = await docker('POST', `/containers/${serverUuid}/exec`, {
    AttachStdin: true,
    AttachStdout: true,
    AttachStderr: true,
    Tty: !!tty,
    User: `${wings.uid}:${wings.gid}`,
    WorkingDir: '/home/container',
    Env: [`TERM=${term || 'xterm-256color'}`, 'HOME=/home/container', 'USER=container', 'LANG=C.UTF-8'],
    Cmd: cmd,
  });
  if (created.status !== 201) throw new Error(`Docker refused the shell (${created.status}).`);
  const execId = created.body.Id;

  const socket = await new Promise((resolve, reject) => {
    const payload = JSON.stringify({ Detach: false, Tty: !!tty });
    const req = http.request({
      socketPath: DOCKER_SOCKET,
      method: 'POST',
      path: `/exec/${execId}/start`,
      headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(payload), Connection: 'Upgrade', Upgrade: 'tcp' },
    });
    req.on('upgrade', (res, sock, head) => {
      if (head && head.length) sock.unshift(head);
      resolve(sock);
    });
    req.on('response', (res) => reject(new Error(`Docker did not start the shell (${res.statusCode}).`)));
    req.on('error', reject);
    req.end(payload);
  });

  sessions.set(serverUuid, (sessions.get(serverUuid) || 0) + 1);
  let closed = false;
  const done = () => {
    if (closed) return;
    closed = true;
    sessions.set(serverUuid, Math.max(0, (sessions.get(serverUuid) || 1) - 1));
  };
  socket.on('close', done);

  const resize = (c, r) => {
    if (!tty || !c || !r) return;
    docker('POST', `/exec/${execId}/resize?h=${Math.floor(r)}&w=${Math.floor(c)}`).catch(() => {});
  };
  if (tty) setTimeout(() => resize(cols, rows), 50);

  const exitCode = async () => {
    const r = await docker('GET', `/exec/${execId}/json`).catch(() => null);
    return r && r.body && typeof r.body.ExitCode === 'number' ? r.body.ExitCode : 0;
  };

  return { socket, resize, exitCode, close: () => socket.destroy() };
}

/** Docker multiplexes stdout/stderr when there is no TTY: 8 byte headers before each frame. */
function demux(onOut, onErr) {
  let buf = Buffer.alloc(0);
  return (chunk) => {
    buf = Buffer.concat([buf, chunk]);
    while (buf.length >= 8) {
      const len = buf.readUInt32BE(4);
      if (buf.length < 8 + len) break;
      const frame = buf.subarray(8, 8 + len);
      (buf[0] === 2 ? onErr : onOut)(frame);
      buf = buf.subarray(8 + len);
    }
  };
}

// ------------------------------------------------------------------ SSH

// The SSH server listens on localhost only; the public port relays SSH connections to it.
const realIps = new Map(); // local port of the relay connection -> client IP
const sshServer = new SshServer({ hostKeys: hostKeys(), ident: 'Pelican' }, (client, info) => {
  const ip = realIps.get(info && info.port) || (info && info.ip) || 'unknown';
  let account = null;

  client.on('authentication', async (ctx) => {
    try {
      if (ctx.method === 'password') {
        const result = await panelAuth('password', ctx.username, ctx.password, ip);
        if (result && result.denied) {
          log(`denied ${ctx.username} from ${ip}: no console permission`);
          return ctx.reject(['password', 'publickey']);
        }
        if (result) {
          account = result;
          return ctx.accept();
        }
        return ctx.reject(['password', 'publickey']);
      }
      if (ctx.method === 'publickey') {
        const key = sshUtils.parseKey(ctx.key.data);
        if (!key || key instanceof Error) return ctx.reject();
        const openssh = `${key.type} ${ctx.key.data.toString('base64')}`;
        if (!ctx.signature) {
          // Only a question ("would this key do?"): checking it with the panel happens once signed.
          return ctx.accept();
        }
        if (key.verify(ctx.blob, ctx.signature, ctx.hashAlgo) !== true) return ctx.reject();
        const result = await panelAuth('public_key', ctx.username, openssh, ip);
        if (result && !result.denied) {
          account = result;
          return ctx.accept();
        }
        return ctx.reject();
      }
      return ctx.reject(['password', 'publickey']);
    } catch (e) {
      log('auth error', e.message);
      return ctx.reject();
    }
  });

  client.on('ready', () => {
    log(`ssh login ${account.username} from ${ip}`);
    client.on('session', (accept) => {
      const session = accept();
      let ptyInfo = null;
      let running = null;

      session.on('pty', (acc, rej, i) => {
        ptyInfo = i;
        acc && acc();
      });
      session.on('window-change', (acc, rej, i) => {
        if (ptyInfo) Object.assign(ptyInfo, i);
        if (running) running.resize(i.cols, i.rows);
        acc && acc();
      });
      session.on('env', (acc) => acc && acc());

      const start = async (acc, cmd) => {
        const stream = acc();
        try {
          running = await containerExec(account.server, {
            cmd,
            tty: !!ptyInfo,
            cols: ptyInfo && ptyInfo.cols,
            rows: ptyInfo && ptyInfo.rows,
            term: ptyInfo && ptyInfo.term,
          });
        } catch (e) {
          stream.stderr.write(`${e.message}\r\n`);
          stream.exit(1);
          return stream.end();
        }
        const { socket } = running;
        if (ptyInfo) socket.on('data', (d) => stream.write(d));
        else socket.on('data', demux((d) => stream.write(d), (d) => stream.stderr.write(d)));
        stream.on('data', (d) => socket.write(d));
        stream.on('eof', () => socket.end());
        stream.on('close', () => socket.destroy());
        socket.on('close', async () => {
          try {
            stream.exit(await running.exitCode());
          } catch (_) { /* closed */ }
          stream.end();
        });
      };

      session.on('shell', (acc) => start(acc, SHELL_CMD));
      session.on('exec', (acc, rej, i) => start(acc, ['/bin/sh', '-c', i.command]));
      session.on('subsystem', (acc, rej, i) => {
        // SFTP stays with Wings (port 2022).
        rej && rej();
      });
    });
  });

  client.on('error', () => {});
  if (IDLE_TIMEOUT_MS > 0) {
    const sock = client._sock;
    if (sock && sock.setTimeout) sock.setTimeout(IDLE_TIMEOUT_MS, () => client.end());
  }
});

// ------------------------------------------------------------------ WebSocket (VS Code)

const wss = new WebSocketServer({ noServer: true, maxPayload: 1024 * 1024 });

function handleUpgrade(req, socket, head) {
  const url = new URL(req.url, 'https://agent');
  if (url.pathname !== '/shell') return socket.destroy();
  const claims = verifyTicket(url.searchParams.get('ticket'));
  if (!claims) {
    socket.write('HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n');
    return socket.destroy();
  }
  const ip = realIps.get(req.socket.remotePort) || req.socket.remoteAddress;
  wss.handleUpgrade(req, socket, head, (ws) => webShell(ws, claims, ip, url));
}

async function webShell(ws, claims, ip, url) {
  const cols = Number(url.searchParams.get('cols')) || 120;
  const rows = Number(url.searchParams.get('rows')) || 30;
  log(`web shell ${claims.username || claims.user_uuid} on ${claims.server_uuid} from ${ip}`);
  let running;
  try {
    running = await containerExec(claims.server_uuid, { cmd: SHELL_CMD, tty: true, cols, rows });
  } catch (e) {
    ws.send(JSON.stringify({ type: 'error', message: e.message }));
    return ws.close(1011, 'shell');
  }
  const { socket } = running;
  let idle;
  const touch = () => {
    clearTimeout(idle);
    if (IDLE_TIMEOUT_MS > 0) idle = setTimeout(() => ws.close(1000, 'idle'), IDLE_TIMEOUT_MS);
  };
  touch();
  socket.on('data', (d) => ws.readyState === 1 && ws.send(d));
  socket.on('close', async () => {
    const code = await running.exitCode();
    if (ws.readyState === 1) {
      ws.send(JSON.stringify({ type: 'exit', code }));
      ws.close(1000, 'exit');
    }
  });
  ws.on('message', (data, isBinary) => {
    touch();
    if (isBinary) return socket.write(data);
    let msg;
    try {
      msg = JSON.parse(data.toString('utf8'));
    } catch (_) {
      return;
    }
    if (msg.type === 'input' && typeof msg.data === 'string') socket.write(msg.data);
    else if (msg.type === 'resize') running.resize(msg.cols, msg.rows);
  });
  ws.on('close', () => {
    clearTimeout(idle);
    socket.destroy();
  });
  // Keep proxies from closing quiet connections.
  const ping = setInterval(() => ws.readyState === 1 && ws.ping(), 25000);
  ws.on('close', () => clearInterval(ping));
}

function httpHandler(req, res) {
  res.writeHead(req.url === '/health' ? 200 : 404, { 'Content-Type': 'text/plain', 'Access-Control-Allow-Origin': '*' });
  res.end(req.url === '/health' ? 'ok' : 'Pelican shell');
}

// ------------------------------------------------------------------ one port, three protocols

let tlsOptions = null;
function loadTls() {
  if (!wings.ssl) return null;
  return { cert: fs.readFileSync(wings.ssl.cert), key: fs.readFileSync(wings.ssl.key) };
}
tlsOptions = loadTls();
const httpsServer = tlsOptions ? https.createServer(tlsOptions, httpHandler) : null;
const plainServer = http.createServer(httpHandler);
if (httpsServer) httpsServer.on('upgrade', handleUpgrade);
plainServer.on('upgrade', handleUpgrade);

// Certificates are renewed by certbot: reload them twice a day.
setInterval(() => {
  try {
    wings = loadWings();
    const fresh = loadTls();
    if (fresh && httpsServer) httpsServer.setSecureContext(fresh);
  } catch (e) {
    log('reload failed', e.message);
  }
}, 12 * 60 * 60 * 1000).unref();

const front = net.createServer((socket) => {
  let routed = false;
  const route = (target) => {
    if (routed) return;
    routed = true;
    socket.setTimeout(0);
    target();
  };
  socket.once('data', (first) => {
    route(() => {
      const text = first.subarray(0, 8).toString('latin1');
      if (first[0] === 0x16 && httpsServer) relay(socket, first, ports.https);
      else if (/^[A-Z]+ \//.test(text)) relay(socket, first, ports.http);
      else relay(socket, first, ports.ssh);
    });
  });
  // Some SSH clients wait for the server banner first.
  socket.setTimeout(1500, () => {
    if (socket.bytesRead === 0) {
      socket.removeAllListeners('data');
      route(() => relay(socket, null, ports.ssh));
    }
  });
  socket.on('error', () => {});
});

// Each protocol has its own server on localhost; the public port relays to the right one.
function relay(socket, first, port) {
  const up = net.connect(port, '127.0.0.1', () => {
    realIps.set(up.localPort, socket.remoteAddress);
    if (first) up.write(first);
    socket.pipe(up);
    up.pipe(socket);
  });
  let closed = false;
  const done = () => {
    if (closed) return;
    closed = true;
    realIps.delete(up.localPort);
    socket.destroy();
    up.destroy();
  };
  up.on('close', done);
  up.on('error', done);
  socket.on('close', done);
  socket.on('error', done);
}

const ports = { ssh: 0, https: 0, http: 0 };
const listenLocal = (server, key) => server && server.listen(0, '127.0.0.1', () => (ports[key] = server.address().port));
listenLocal(sshServer, 'ssh');
listenLocal(httpsServer, 'https');
listenLocal(plainServer, 'http');

front.listen(PORT, () => log(`pelican-vscode-ssh listening on ${PORT} (${httpsServer ? 'ssh + wss' : 'ssh + ws'})`));
