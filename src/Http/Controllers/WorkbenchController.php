<?php

namespace Xolli\VsCode\Http\Controllers;

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\Server;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;
use Xolli\VsCode\Support\Tokens;
use Xolli\VsCode\Support\Permissions;
use Xolli\VsCode\Support\WebBuild;

class WorkbenchController extends Controller
{
    private const MIME = [
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json',
        'html' => 'text/html', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif',
        'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'wasm' => 'application/wasm',
        'map' => 'application/json', 'txt' => 'text/plain', 'md' => 'text/markdown', 'webmanifest' => 'application/manifest+json',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'tmLanguage' => 'application/xml', 'plist' => 'application/xml',
    ];

    /** VS Code in the browser, opened on the server's files. */
    public function web(Request $request, string $server): Response
    {
        abort_unless(config('vscode.web_enabled'), 404);
        $server = $this->resolve($request, $server);
        abort_unless(Permissions::canWeb($request->user(), $server), 403, trans('vscode::messages.web.no_permission'));
        abort_unless(WebBuild::installed(), 503, trans('vscode::messages.web.not_installed'));

        $host = $request->getHttpHost();
        $authority = "{$server->uuid_short}@{$host}";
        $token = Tokens::issue($request->user(), $server, 'web', 'Browser · ' . $request->userAgent());
        $version = WebBuild::installedVersion();
        $product = WebBuild::product();
        $base = url("/vscode-static/$version");

        $productConfiguration = [
            'nameShort' => 'VS Code',
            'nameLong' => 'VS Code · ' . $server->name,
            'applicationName' => 'code-pelican',
            'dataFolderName' => '.vscode-pelican',
            'version' => $product['version'] ?? $version,
            'commit' => $product['commit'] ?? null,
            'quality' => $product['quality'] ?? 'stable',
            'date' => $product['date'] ?? null,
            'licenseUrl' => 'https://github.com/microsoft/vscode/blob/main/LICENSE.txt',
            'reportIssueUrl' => 'https://github.com/olligatorugef/pelican_vscode/issues',
            'webviewContentExternalBaseUrlTemplate' => $product['webviewContentExternalBaseUrlTemplate']
                ?? (isset($product['commit']) ? 'https://{{uuid}}.vscode-cdn.net/stable/' . $product['commit'] . '/out/vs/workbench/contrib/webview/browser/pre/' : null),
        ];

        $webEndpointTemplate = $this->isolatedWebEndpointTemplate($request);
        if ($webEndpointTemplate !== null) {
            $productConfiguration['webEndpointUrlTemplate'] = $webEndpointTemplate;
        }

        if (config('vscode.open_vsx') && $webEndpointTemplate !== null) {
            $productConfiguration['extensionsGallery'] = [
                'serviceUrl' => 'https://open-vsx.org/vscode/gallery',
                'itemUrl' => 'https://open-vsx.org/vscode/item',
                'resourceUrlTemplate' => 'https://open-vsx.org/vscode/unpkg/{publisher}/{name}/{version}/{path}',
                'extensionUrlTemplate' => 'https://open-vsx.org/vscode/gallery/{publisher}/{name}/latest',
                'controlUrl' => '',
                'nlsBaseUrl' => '',
                'publisherUrl' => '',
            ];
        }

        try {
            $panelUrl = ListFiles::getUrl(panel: 'server', tenant: $server);
        } catch (Throwable) {
            $panelUrl = url('/server/' . $server->uuid_short);
        }

        $config = [
            'folderUri' => ['scheme' => 'pelican', 'authority' => $authority, 'path' => '/'],
            'additionalBuiltinExtensions' => [
                ['scheme' => $request->getScheme(), 'authority' => $host, 'path' => '/vscode-ext/' . WebBuild::extensionVersion()],
            ],
            'productConfiguration' => array_filter($productConfiguration, fn ($v) => $v !== null),
            'configurationDefaults' => [
                'pelican.webTokens' => [$authority => $token],
                'workbench.colorTheme' => 'Dark 2026',
                'security.workspace.trust.enabled' => false,
                'workbench.startupEditor' => 'none',
                'workbench.tips.enabled' => false,
                'files.autoSave' => 'off',
                'telemetry.telemetryLevel' => 'off',
                'update.mode' => 'none',
                'extensions.autoCheckUpdates' => true,
                'git.enabled' => false,
            ],
            'homeIndicator' => ['href' => $panelUrl, 'icon' => 'server', 'title' => trans('vscode::messages.web.back')],
            'windowIndicator' => ['label' => '$(server) Pelican', 'tooltip' => trans('vscode::messages.web.indicator')],
            'settingsSyncOptions' => ['enabled' => false],
        ];

        // Without a separate domain, extensions a browser kept from an earlier install must not run either.
        if ($webEndpointTemplate === null) {
            $config['configurationDefaults']['extensions.allowed'] = ['*' => false, 'xolli.pelican-remote' => true];
        }

        return response()
            ->view('vscode::workbench', ['base' => $base, 'config' => $config, 'title' => 'VS Code · ' . $server->name])
            ->header('Cache-Control', 'no-store')
            ->header('X-Frame-Options', 'SAMEORIGIN')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** Hand the server over to VS Code on the user's computer (vscode:// link). */
    public function desktop(Request $request, string $server): Response
    {
        abort_unless(config('vscode.desktop_enabled'), 404);
        $server = $this->resolve($request, $server);
        abort_unless(Permissions::canDesktop($request->user(), $server), 403, trans('vscode::messages.web.no_permission'));

        $token = Tokens::issue($request->user(), $server, 'desktop', 'Desktop · ' . $request->userAgent());
        $query = http_build_query(['panel' => url('/'), 'server' => $server->uuid_short, 'token' => $token]);
        $extension = config('vscode.extension_id');

        return response()
            ->view('vscode::desktop', [
                'server' => $server,
                'links' => [
                    'VS Code' => "vscode://$extension/open?$query",
                    'VS Code Insiders' => "vscode-insiders://$extension/open?$query",
                    'Cursor' => "cursor://$extension/open?$query",
                    'VSCodium' => "vscodium://$extension/open?$query",
                ],
                'marketplace' => "vscode:extension/$extension",
                'vsix' => config('vscode.extension_vsix'),
                'days' => (int) config('vscode.desktop_token_days'),
            ])
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** Static files of VS Code for the Web. Versioned path, cached for a year. */
    public function asset(string $version, string $path): BinaryFileResponse
    {
        abort_unless(WebBuild::installed() && $version === WebBuild::installedVersion(), 404);

        return $this->serve(WebBuild::root() . '/' . $version, $path);
    }

    /** Files of the bundled "Pelican Panel" extension, loaded by VS Code for the Web. */
    public function extension(string $version, string $path): BinaryFileResponse
    {
        abort_unless(in_array($path, ['package.json', 'package.nls.json', 'extension.js', 'icon.png', 'README.md', 'LICENSE'], true), 404);

        return $this->serve(WebBuild::extensionPath(), $path, $version === WebBuild::extensionVersion());
    }

    private function serve(string $root, string $path, bool $immutable = true): BinaryFileResponse
    {
        $base = realpath($root);
        $file = $base ? realpath($base . '/' . $path) : false;
        abort_unless($file && str_starts_with($file, $base . DIRECTORY_SEPARATOR) && File::isFile($file), 404);

        $ext = pathinfo($file, PATHINFO_EXTENSION);

        return response()->file($file, [
            'Content-Type' => self::MIME[$ext] ?? 'application/octet-stream',
            'Cache-Control' => $immutable ? 'public, max-age=31536000, immutable' : 'no-cache',
            'Access-Control-Allow-Origin' => '*',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Marketplace extensions run in this endpoint, never on the panel's origin. It must be a
     * dedicated HTTPS domain: the panel's own domain and its other subdomains are refused.
     */
    private function isolatedWebEndpointTemplate(Request $request): ?string
    {
        $template = trim((string) config('vscode.web_endpoint_url_template'));
        if ($template === '' || substr_count($template, '{{uuid}}') !== 1) {
            return null;
        }

        $parts = parse_url(str_replace('{{uuid}}', 'isolated', $template));
        if (!is_array($parts)) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $panelHost = strtolower($request->getHost());

        if (
            strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || !str_starts_with($host, 'isolated.')
            || $this->site($host) === $this->site($panelHost)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['port'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || !empty($parts['path'])
        ) {
            return null;
        }

        return $template;
    }

    /** The last two labels of a host. May refuse two sites under a suffix like co.uk, never the opposite. */
    private function site(string $host): string
    {
        return implode('.', array_slice(explode('.', rtrim($host, '.')), -2));
    }

    private function resolve(Request $request, string $identifier): Server
    {
        $user = $request->user();
        $server = Server::where('uuid_short', $identifier)->firstOrFail();

        $allowed = $server->owner_id === $user->id || $user->can('view', $server) || $user->can('update', $server)
            || $server->subusers()->where('user_id', $user->id)->exists();
        abort_unless($allowed, 404);
        abort_unless($user->can(SubuserPermission::FileRead, $server), 403, trans('vscode::messages.web.no_permission'));

        return $server;
    }
}
