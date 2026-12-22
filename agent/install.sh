#!/usr/bin/env bash
# Installs the Pelican VS Code SSH agent on a Wings node.
#   curl -fsSL https://raw.githubusercontent.com/olligatorugef/pelican_vscode/main/agent/install.sh | sudo bash
set -euo pipefail

REPO="olligatorugef/pelican_vscode"
REF="${PELICAN_VSCODE_REF:-main}"
DIR=/opt/pelican-vscode-ssh
PORT="${PORT:-2222}"

[ "$(id -u)" = 0 ] || { echo "Run as root (sudo)."; exit 1; }
[ -f /etc/pelican/config.yml ] || { echo "/etc/pelican/config.yml not found: run this on a Wings node."; exit 1; }
command -v docker >/dev/null || { echo "Docker is required."; exit 1; }
if ! command -v node >/dev/null || [ "$(node -p 'process.versions.node.split(".")[0]')" -lt 18 ]; then
  echo "Node.js 18 or newer is required (https://nodejs.org)."; exit 1
fi

echo "Installing to $DIR ..."
mkdir -p "$DIR"
for f in index.js package.json pelican-vscode-ssh.service; do
  curl -fsSL "https://raw.githubusercontent.com/$REPO/$REF/agent/$f" -o "$DIR/$f"
done
(cd "$DIR" && npm install --omit=dev --no-audit --no-fund --loglevel=error)

[ -f /etc/pelican-vscode-ssh.env ] || echo "PORT=$PORT" > /etc/pelican-vscode-ssh.env
install -m 644 "$DIR/pelican-vscode-ssh.service" /etc/systemd/system/pelican-vscode-ssh.service
systemctl daemon-reload
systemctl enable --now pelican-vscode-ssh
systemctl restart pelican-vscode-ssh
sleep 2
systemctl --no-pager --lines=5 status pelican-vscode-ssh || true

if command -v ufw >/dev/null && ufw status | grep -q "Status: active"; then
  ufw allow "$(. /etc/pelican-vscode-ssh.env; echo "$PORT")/tcp" >/dev/null && echo "Opened the port in ufw."
fi
echo
echo "Done. Open port $(. /etc/pelican-vscode-ssh.env; echo "$PORT")/tcp on your firewall/router if the node is behind one."
