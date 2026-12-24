<?php

namespace Xolli\VsCode\Mcp;

use App\Enums\SubuserPermission;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\Tools\ToolGroup;
use Xolli\VsCode\Support\Permissions;
use Xolli\VsCode\Support\WebBuild;

/** VS Code tool for the Pelican MCP plugin, added through its documented extension point. */
final class VsCodeTools extends ToolGroup
{
    public function tools(): array
    {
        return [
            $this->tool('vscode_links', 'VS Code links', 'Links to open a server in VS Code: in the browser, in the desktop app, and the SSH command for a shell. Each one is only given when the account may use it. The links ask the user to sign in to the panel, so they are safe to share with them.',
                'files:read', ['server' => self::serverProp()], ['server'],
                fn (array $a, ToolContext $ctx) => $this->links($a, $ctx), ['readOnly' => true]),
        ];
    }

    private function links(array $a, ToolContext $ctx): array
    {
        $server = $ctx->server($a['server'] ?? '', SubuserPermission::FileRead, false);
        $user = $ctx->user;

        return [
            'server' => $server->name,
            'browser' => config('vscode.web_enabled') && WebBuild::installed() && Permissions::canWeb($user, $server)
                ? route('vscode.web', ['server' => $server->uuid_short]) : null,
            'desktop' => config('vscode.desktop_enabled') && Permissions::canDesktop($user, $server)
                ? route('vscode.desktop', ['server' => $server->uuid_short]) : null,
            'ssh' => Permissions::canSsh($user, $server)
                ? sprintf('ssh %s.%s@%s -p %d', $user->username, $server->uuid_short, $server->node->fqdn, (int) config('vscode.ssh_port')) : null,
        ];
    }
}
