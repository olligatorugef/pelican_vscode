<?php

namespace Xolli\VsCode\Support;

use App\Enums\SubuserPermission;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;

/**
 * Subuser permissions of the plugin, in Server → Users next to the panel's own.
 * They add to the panel's file permissions.
 * Server owners and admins who can update the server always pass.
 */
final class Permissions
{
    public const GROUP = 'vscode';

    public const WEB = 'vscode.web';
    public const DESKTOP = 'vscode.desktop';

    public static function register(): void
    {
        Subuser::registerCustomPermissions(self::GROUP, ['web', 'desktop'], 'vscode::permissions', 'tabler-brand-vscode');
    }

    public static function canWeb(User $user, Server $server): bool
    {
        return $user->can(self::WEB, $server) && $user->can(SubuserPermission::FileRead, $server);
    }

    public static function canDesktop(User $user, Server $server): bool
    {
        return $user->can(self::DESKTOP, $server) && $user->can(SubuserPermission::FileRead, $server);
    }

    /** The kind of access a token was issued for still has to be allowed on every call. */
    public static function canUseToken(User $user, Server $server, string $kind): bool
    {
        return $kind === 'desktop' ? self::canDesktop($user, $server) : self::canWeb($user, $server);
    }
}
