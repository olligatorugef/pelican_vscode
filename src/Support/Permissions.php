<?php

namespace Xolli\VsCode\Support;

use App\Enums\SubuserPermission;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;

/**
 * Subuser permissions of the plugin, in Server → Users next to the panel's own.
 * They add to the panel's file, console and SFTP permissions: both are needed.
 * Server owners and admins who can update the server always pass.
 */
final class Permissions
{
    public const GROUP = 'vscode';

    public const WEB = 'vscode.web';
    public const DESKTOP = 'vscode.desktop';
    public const SSH = 'vscode.ssh';

    public static function register(): void
    {
        Subuser::registerCustomPermissions(self::GROUP, ['web', 'desktop', 'ssh'], 'vscode::permissions', 'tabler-brand-vscode');
    }

    public static function canWeb(User $user, Server $server): bool
    {
        return $user->can(self::WEB, $server) && $user->can(SubuserPermission::FileRead, $server);
    }

    public static function canDesktop(User $user, Server $server): bool
    {
        return $user->can(self::DESKTOP, $server) && $user->can(SubuserPermission::FileRead, $server);
    }

    /** Shell in the container: also SFTP access (like the SSH login) and the console permission. */
    public static function canSsh(User $user, Server $server): bool
    {
        if (!config('vscode.ssh_enabled') || !$user->can(self::SSH, $server) || !$user->can(SubuserPermission::ControlConsole, $server)) {
            return false;
        }

        return $server->owner_id === $user->id || $user->can('update', $server) || $user->can(SubuserPermission::FileSftp, $server);
    }

    /** The kind of access a token was issued for still has to be allowed on every call. */
    public static function canUseToken(User $user, Server $server, string $kind): bool
    {
        return $kind === 'desktop' ? self::canDesktop($user, $server) : self::canWeb($user, $server);
    }
}
