<?php

namespace Xolli\VsCode\Support;

use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Str;
use Xolli\VsCode\Models\VsCodeToken;

class Tokens
{
    public const PREFIX = 'pvsc_';

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Create an access for VS Code and return the plain token (only shown once). */
    public static function issue(User $user, Server $server, string $kind, ?string $label = null): string
    {
        $plain = self::PREFIX . Str::random(48);

        VsCodeToken::create([
            'user_id' => $user->id,
            'server_id' => $server->id,
            'kind' => $kind,
            'token_hash' => self::hash($plain),
            'label' => $label ? Str::limit($label, 250, '') : null,
            'expires_at' => $kind === 'web'
                ? now()->addHours(max(1, (int) config('vscode.web_token_hours', 12)))
                : now()->addDays(max(1, (int) config('vscode.desktop_token_days', 30))),
        ]);

        return $plain;
    }

    public static function find(string $plain): ?VsCodeToken
    {
        if (!str_starts_with($plain, self::PREFIX)) {
            return null;
        }

        return VsCodeToken::with('user', 'server')->where('token_hash', self::hash($plain))->first();
    }
}
