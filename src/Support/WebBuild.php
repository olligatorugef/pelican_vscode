<?php

namespace Xolli\VsCode\Support;

use Illuminate\Support\Facades\File;

/**
 * The VS Code for the Web files installed by the plugin.
 * They live in storage/app/vscode-web/<version>/.
 */
class WebBuild
{
    public static function root(): string
    {
        return storage_path('app/vscode-web');
    }

    public static function installedVersion(): ?string
    {
        $file = self::root() . '/current';

        if (!File::exists($file)) {
            return null;
        }

        $version = trim(File::get($file));

        return $version !== '' && $version === (string) config('vscode.web_version') ? $version : null;
    }

    public static function path(?string $version = null): ?string
    {
        $version ??= self::installedVersion();

        return $version ? self::root() . '/' . $version : null;
    }

    public static function integrityPinned(): bool
    {
        return preg_match('/^sha512-[A-Za-z0-9+\/]{86}==$/D', (string) config('vscode.web_integrity')) === 1;
    }

    public static function installed(): bool
    {
        $path = self::path();
        if (!self::integrityPinned() || $path === null || !File::exists($path . '/.pelican-integrity')) {
            return false;
        }

        $marker = trim(File::get($path . '/.pelican-integrity'));
        if (!hash_equals((string) config('vscode.web_integrity'), $marker)) {
            return false;
        }

        return File::exists($path . '/out/vs/workbench/workbench.web.main.internal.js');
    }

    /** product.json of the build (commit, quality...). */
    public static function product(): array
    {
        $path = self::path();
        if (!$path || !File::exists($path . '/product.json')) {
            return [];
        }

        return json_decode(File::get($path . '/product.json'), true) ?: [];
    }

    public static function extensionPath(): string
    {
        return dirname(__DIR__, 2) . '/extension';
    }

    public static function extensionVersion(): string
    {
        $manifest = json_decode(File::get(self::extensionPath() . '/package.json'), true);

        // The files are cached for a year: the path changes whenever they change.
        $hash = substr(md5(md5_file(self::extensionPath() . '/package.json') . md5_file(self::extensionPath() . '/extension.js')), 0, 8);

        return ($manifest['version'] ?? '1.0.0') . '-' . $hash;
    }
}
