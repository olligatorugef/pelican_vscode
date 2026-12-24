<?php

namespace Xolli\VsCode\Http\Middleware;

use App\Facades\LogTarget;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Xolli\VsCode\Support\Permissions;
use Xolli\VsCode\Support\Tokens;

/**
 * Bearer token given to one VS Code window. It only opens the server it was made for,
 * and every call is still checked against the user's current permissions on that server.
 */
class AuthenticateVsCodeToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        $token = $plain ? Tokens::find($plain) : null;

        if (!$token || $token->expires_at->isPast() || !$token->user || !$token->server) {
            return response()->json(['message' => 'This VS Code access has expired or was revoked. Open the server again from the panel.'], 401);
        }

        $server = $token->server;
        if ($request->route('server') !== $server->uuid_short) {
            return response()->json(['message' => 'This access is for another server.'], 403);
        }

        $user = $token->user;
        $allowed = $server->owner_id === $user->id
            || $user->can('view', $server)
            || $user->can('update', $server)
            || $server->subusers()->where('user_id', $user->id)->exists();
        if (!$allowed) {
            return response()->json(['message' => 'You no longer have access to this server.'], 403);
        }

        // The panel permission for this kind of access (browser or desktop) may have been taken away since.
        if (!Permissions::canUseToken($user, $server, (string) $token->kind)) {
            return response()->json(['message' => 'Your account may no longer open this server in VS Code.'], 403);
        }

        // Like the panel: a suspended server is closed to everyone but admins.
        if ($server->isSuspended() && !$user->can('update', $server)) {
            return response()->json(['message' => 'This server is suspended.'], 403);
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
        LogTarget::setActor($user);
        LogTarget::setSubject($server);

        $request->attributes->set('vscode_token', $token);
        $request->attributes->set('vscode_server', $server);

        return $next($request);
    }
}
