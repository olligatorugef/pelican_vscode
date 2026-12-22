<?php

namespace Xolli\VsCode\Http\Controllers;

use App\Enums\SubuserPermission;
use App\Exceptions\Http\Server\FileSizeTooLargeException;
use App\Exceptions\Http\Server\ServerStateConflictException;
use App\Exceptions\Repository\FileExistsException;
use App\Exceptions\Repository\FileNotEditableException;
use App\Facades\Activity;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Repositories\Daemon\DaemonServerRepository;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * File, console and power endpoints used by the "Pelican Panel" VS Code extension.
 * Each one checks the same subuser permission as the panel's own client API.
 */
class ApiController extends Controller
{
    /** Always answer with JSON and a status VS Code understands (404 = missing file...). */
    public function callAction($method, $parameters)
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (HttpExceptionInterface $e) {
            return $this->error($e->getStatusCode(), $e->getMessage() ?: 'Request refused.');
        } catch (FileNotFoundException) {
            return $this->error(404, 'File not found.');
        } catch (FileSizeTooLargeException) {
            return $this->error(413, 'This file is larger than the limit set by the panel.');
        } catch (FileNotEditableException) {
            return $this->error(400, 'This is a folder or a file that cannot be opened.');
        } catch (FileExistsException) {
            return $this->error(409, 'A file with this name already exists.');
        } catch (ServerStateConflictException $e) {
            return $this->error(409, $e->getMessage());
        } catch (RequestException $e) {
            $status = $e->response->status();
            $detail = $e->response->json('errors.0.detail') ?? $e->response->json('error');

            return $this->error($status === 404 ? 404 : ($status === 409 ? 409 : 502), $detail ?: 'The node refused the request.');
        } catch (ConnectionException) {
            return $this->error(502, 'The node of this server cannot be reached.');
        } catch (Throwable $e) {
            report($e);

            return $this->error(500, 'Unexpected error, see the panel logs.');
        }
    }

    private function error(int $status, string $message): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }

    public function info(Request $request): JsonResponse
    {
        $server = $this->server($request, null, false);
        $user = $request->user();

        try {
            $panelUrl = ListFiles::getUrl(panel: 'server', tenant: $server);
        } catch (Throwable) {
            $panelUrl = url('/server/' . $server->uuid_short);
        }

        return response()->json([
            'id' => $server->uuid_short,
            'name' => $server->name,
            'description' => $server->description,
            'egg' => $server->egg?->name,
            'panel_url' => $panelUrl,
            'max_file_size' => (int) config('vscode.max_file_size'),
            'ssh' => $this->canUseShell($server, $user) ? [
                'host' => $server->node->fqdn,
                'port' => (int) config('vscode.ssh_port'),
                'username' => $user->username . '.' . $server->uuid_short,
            ] : null,
            'permissions' => array_values(array_map(fn ($p) => $p->value, array_filter(SubuserPermission::cases(), fn ($p) => $user->can($p, $server)))),
        ]);
    }

    public function resources(Request $request): JsonResponse
    {
        $server = $this->server($request, null, false);
        $details = app(DaemonServerRepository::class)->setServer($server)->getDetailsIfAnswered(3);
        $u = $details['utilization'] ?? [];

        return response()->json([
            'state' => $details['state'] ?? ($u['state'] ?? 'unknown'),
            'cpu' => round((float) ($u['cpu_absolute'] ?? 0), 1),
            'memory_mb' => round(($u['memory_bytes'] ?? 0) / 1048576),
            'memory_limit_mb' => $server->memory ?: null,
            'disk_mb' => round(($u['disk_bytes'] ?? 0) / 1048576),
        ]);
    }

    public function listDirectory(Request $request): JsonResponse
    {
        $server = $this->server($request, SubuserPermission::FileRead);
        $dir = $this->path($request->query('directory', '/'));

        $entries = collect($this->files($server)->getDirectory($dir))->map(fn ($f) => [
            'name' => (string) ($f['name'] ?? ''),
            'directory' => !($f['file'] ?? !($f['directory'] ?? false)),
            'size' => (int) ($f['size'] ?? 0),
            'modified' => $f['modified'] ?? null,
            'symlink' => (bool) ($f['symlink'] ?? false),
        ])->filter(fn ($e) => $e['name'] !== '')->values();

        return response()->json(['directory' => $dir, 'entries' => $entries]);
    }

    public function read(Request $request): Response
    {
        $server = $this->server($request, SubuserPermission::FileReadContent);
        $path = $this->path($request->query('path'));

        $content = $this->files($server)->getContent($path, (int) config('vscode.max_file_size'));

        return response($content, 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function write(Request $request): Response
    {
        $server = $this->server($request, SubuserPermission::FileCreate);
        $path = $this->path($request->query('path'));
        $content = $request->getContent();

        if (strlen($content) > (int) config('vscode.max_file_size')) {
            abort(413, 'This file is larger than the limit set by the panel.');
        }

        $this->files($server)->putContent($path, $content);
        $this->log('server:file.write', ['file' => $path]);

        return response()->noContent();
    }

    public function makeFolder(Request $request): Response
    {
        $server = $this->server($request, SubuserPermission::FileCreate);
        $path = $this->path($request->input('path'));

        $this->files($server)->createDirectory(basename($path), dirname($path));
        $this->log('server:file.create-directory', ['name' => basename($path), 'directory' => dirname($path)]);

        return response()->noContent();
    }

    public function remove(Request $request): Response
    {
        $server = $this->server($request, SubuserPermission::FileDelete);
        $paths = collect((array) $request->input('paths'))->map(fn ($p) => $this->path($p))->reject(fn ($p) => $p === '/');

        abort_if($paths->isEmpty(), 422, 'Nothing to delete.');

        foreach ($paths->groupBy(fn ($p) => dirname($p)) as $dir => $items) {
            $names = $items->map(fn ($p) => basename($p))->values()->all();
            $this->files($server)->deleteFiles($dir, $names);
            $this->log('server:file.delete', ['directory' => $dir, 'files' => $names]);
        }

        return response()->noContent();
    }

    public function move(Request $request): Response
    {
        $server = $this->server($request, SubuserPermission::FileUpdate);
        $from = $this->path($request->input('from'));
        $to = $this->path($request->input('to'));

        abort_if($from === '/' || $to === '/', 422, 'The root folder cannot be moved.');

        $files = [['from' => ltrim($from, '/'), 'to' => ltrim($to, '/')]];
        $this->files($server)->renameFiles('/', $files);
        $this->log('server:file.rename', ['directory' => '/', 'files' => $files, 'from' => $from, 'to' => $to]);

        return response()->noContent();
    }

    public function search(Request $request): JsonResponse
    {
        $server = $this->server($request, SubuserPermission::FileRead);
        $query = trim((string) $request->query('q'));

        abort_if(mb_strlen($query) < 3, 422, 'Type at least 3 characters.');

        $results = collect($this->files($server)->search($query, '/'))->take(200)->map(fn ($f) => [
            'path' => '/' . ltrim((string) ($f['name'] ?? ''), '/'),
            'directory' => !($f['file'] ?? !($f['directory'] ?? false)),
            'size' => (int) ($f['size'] ?? 0),
        ])->values();

        return response()->json(['results' => $results]);
    }

    public function console(Request $request): JsonResponse
    {
        $server = $this->server($request, SubuserPermission::WebsocketConnect, false);
        $lines = max(1, min(500, (int) $request->query('lines', 200)));

        $response = app(DaemonServerRepository::class)->setServer($server)->getHttpClient()
            ->timeout(8)
            ->get("/api/servers/{$server->uuid}/logs", ['size' => $lines]);

        return response()->json(['lines' => $response->successful() ? ($response->json('data') ?? []) : []]);
    }

    public function command(Request $request): Response
    {
        $server = $this->server($request, SubuserPermission::ControlConsole);
        $command = trim((string) $request->input('command'));

        abort_if($command === '' || mb_strlen($command) > 1000, 422, 'The command must be between 1 and 1000 characters.');

        try {
            $server->send($command);
        } catch (Throwable) {
            abort(409, 'The command could not be sent: is the server running?');
        }
        $this->log('server:console.command', ['command' => $command]);

        return response()->noContent();
    }

    public function power(Request $request): Response
    {
        $signal = (string) $request->input('signal');
        $permission = match ($signal) {
            'start' => SubuserPermission::ControlStart,
            'stop', 'kill' => SubuserPermission::ControlStop,
            'restart' => SubuserPermission::ControlRestart,
            default => abort(422, 'Unknown power action.'),
        };

        $server = $this->server($request, $permission);
        app(DaemonServerRepository::class)->setServer($server)->power($signal);
        $server->forgetStatus();
        $this->log('server:power.' . $signal);

        return response()->noContent();
    }

    /** One-time ticket (60 s) to open a shell in the container through the node's SSH agent. */
    public function shell(Request $request): JsonResponse
    {
        $server = $this->server($request, SubuserPermission::ControlConsole);
        $user = $request->user();

        abort_unless($this->canUseShell($server, $user), 403, 'The shell is turned off, or your account lacks the "file.sftp" or "control.console" permission.');

        $now = time();
        $ticket = $this->jwt([
            'aud' => 'pelican-vscode-shell',
            'iss' => config('app.url'),
            'server_uuid' => $server->uuid,
            'user_uuid' => $user->uuid,
            'username' => $user->username,
            'iat' => $now,
            'exp' => $now + 60,
            'jti' => bin2hex(random_bytes(16)),
        ], $server->node->daemon_token);

        $this->log('server:console.shell', ['node' => $server->node->name]);

        return response()->json([
            'url' => sprintf('%s://%s:%d/shell', $server->node->scheme === 'https' ? 'wss' : 'ws', $server->node->fqdn, (int) config('vscode.ssh_port')),
            'ticket' => $ticket,
        ]);
    }

    private function canUseShell(Server $server, $user): bool
    {
        if (!config('vscode.ssh_enabled')) {
            return false;
        }

        // Same rules as the agent: SFTP access (like the SSH login) and the console permission.
        $sftp = $server->owner_id === $user->id || $user->can('update', $server) || $user->can(SubuserPermission::FileSftp, $server);

        return $sftp && $user->can(SubuserPermission::ControlConsole, $server);
    }

    private function jwt(array $claims, string $key): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $b64(json_encode($claims));

        return "$head.$body." . $b64(hash_hmac('sha256', "$head.$body", $key, true));
    }

    private function server(Request $request, ?SubuserPermission $permission, bool $requireReady = true): Server
    {
        /** @var Server $server */
        $server = $request->attributes->get('vscode_server');
        $user = $request->user();

        if ($permission !== null && !$user->can($permission, $server)) {
            abort(403, "Your account lacks the \"{$permission->value}\" permission on this server.");
        }

        // Like the client API: admins may still manage files of a server that is installing or restoring.
        if ($requireReady && !$user->can('update', $server)) {
            try {
                $server->validateCurrentState();
            } catch (ServerStateConflictException $e) {
                abort(409, $e->getMessage());
            }
        }

        return $server;
    }

    private function files(Server $server): DaemonFileRepository
    {
        return app(DaemonFileRepository::class)->setServer($server);
    }

    private function path(mixed $path): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', (string) $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return '/' . implode('/', $parts);
    }

    private function log(string $event, array $properties = []): void
    {
        $token = request()->attributes->get('vscode_token');
        Activity::event($event)->property(array_merge($properties, ['via' => 'vscode', 'vscode' => $token?->kind]))->log();
    }
}
