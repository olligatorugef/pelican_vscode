<?php

namespace Xolli\VsCode\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Xolli\VsCode\Http\Controllers\ApiController;
use Xolli\VsCode\Http\Controllers\WorkbenchController;
use Xolli\VsCode\Http\Middleware\AuthenticateVsCodeToken;
use Xolli\VsCode\Http\Middleware\VsCodeCors;
use Xolli\VsCode\Mcp\VsCodeTools;
use Xolli\VsCode\Support\Permissions;

class VsCodeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Our subuser permissions, in Server → Users next to the panel's own.
        Permissions::register();
    }

    public function boot(): void
    {
        // With the Pelican MCP plugin installed, add our tool through its documented extension point.
        $registry = 'Xolli\\PelicanMcp\\Mcp\\ToolRegistry';
        if (class_exists($registry) && property_exists($registry, 'groups') && !in_array(VsCodeTools::class, $registry::$groups, true)) {
            $registry::$groups[] = VsCodeTools::class;
        }

        RateLimiter::for('vscode', fn (Request $request) => Limit::perMinute(1200)->by('vscode:' . hash('sha256', (string) $request->bearerToken() ?: $request->ip())));

        // Pages opened from the panel: the user's normal session (login, 2FA) applies.
        Route::middleware(['web', 'auth'])->group(function () {
            Route::get('/vscode/{server}', [WorkbenchController::class, 'web'])->name('vscode.web');
            Route::get('/vscode/{server}/desktop', [WorkbenchController::class, 'desktop'])->name('vscode.desktop');
        });

        // Static files: public, nothing secret in them.
        Route::get('/vscode-static/{version}/{path}', [WorkbenchController::class, 'asset'])->where('path', '.*')->name('vscode.static');
        Route::get('/vscode-ext/{version}/{path}', [WorkbenchController::class, 'extension'])->where('path', '.*')->name('vscode.extension');

        // API for the VS Code extension: bearer token only, no session, no CSRF.
        Route::prefix('/api/vscode/servers/{server}')->middleware([VsCodeCors::class])->group(function () {
            Route::options('/{any?}', fn () => response('', 204))->where('any', '.*');

            Route::middleware([AuthenticateVsCodeToken::class, 'throttle:vscode'])->group(function () {
                Route::get('/info', [ApiController::class, 'info']);
                Route::get('/resources', [ApiController::class, 'resources']);
                Route::get('/files/list', [ApiController::class, 'listDirectory']);
                Route::get('/files/read', [ApiController::class, 'read']);
                Route::get('/files/search', [ApiController::class, 'search']);
                Route::post('/files/write', [ApiController::class, 'write']);
                Route::post('/files/mkdir', [ApiController::class, 'makeFolder']);
                Route::post('/files/delete', [ApiController::class, 'remove']);
                Route::post('/files/move', [ApiController::class, 'move']);
                Route::get('/console', [ApiController::class, 'console']);
                Route::post('/command', [ApiController::class, 'command']);
                Route::post('/power', [ApiController::class, 'power']);
                Route::post('/shell', [ApiController::class, 'shell']);
            });
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('model:prune', ['--model' => \Xolli\VsCode\Models\VsCodeToken::class])->daily()->at('04:50');
        });
    }
}
