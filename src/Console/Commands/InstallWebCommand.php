<?php

namespace Xolli\VsCode\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Xolli\VsCode\Support\WebBuild;

class InstallWebCommand extends Command
{
    protected $signature = 'vscode:install-web {--web-version= : VS Code version to install} {--force : Download again even if installed}';

    protected $description = 'Download VS Code for the Web (Code - OSS, MIT) so the panel can serve it.';

    public function handle(): int
    {
        $version = (string) ($this->option('web-version') ?: config('vscode.web_version'));
        if (!preg_match('/^[\w.\-]+$/', $version)) {
            $this->error('Invalid version.');

            return self::FAILURE;
        }

        $target = WebBuild::root() . '/' . $version;
        if (!$this->option('force') && File::exists($target . '/out/vs/workbench/workbench.web.main.internal.js')) {
            File::replace(WebBuild::root() . '/current', $version);
            $this->info("VS Code for the Web $version is already installed.");

            return self::SUCCESS;
        }

        set_time_limit(900);
        File::ensureDirectoryExists(WebBuild::root());
        $archive = WebBuild::root() . "/download-$version.tar.gz";
        $work = WebBuild::root() . "/extract-$version";
        $url = sprintf((string) config('vscode.web_download'), $version);

        $this->line("Downloading $url ...");
        $response = Http::timeout(600)->withOptions(['sink' => $archive])->get($url);
        if (!$response->successful()) {
            File::delete($archive);
            $this->error("Download failed (HTTP {$response->status()}).");

            return self::FAILURE;
        }

        File::deleteDirectory($work);
        File::ensureDirectoryExists($work);
        $result = Process::timeout(600)->run(['tar', '-xzf', $archive, '-C', $work]);
        File::delete($archive);
        if (!$result->successful()) {
            File::deleteDirectory($work);
            $this->error('Extraction failed: ' . trim($result->errorOutput()));

            return self::FAILURE;
        }

        $source = File::exists("$work/vscode-web") ? "$work/vscode-web" : $work;
        if (!File::exists("$source/out/vs/workbench/workbench.web.main.internal.js")) {
            File::deleteDirectory($work);
            $this->error('The archive does not contain VS Code for the Web.');

            return self::FAILURE;
        }

        File::deleteDirectory($target);
        File::moveDirectory($source, $target);
        File::deleteDirectory($work);
        File::replace(WebBuild::root() . '/current', $version);

        // Remove older versions.
        foreach (File::directories(WebBuild::root()) as $dir) {
            if (basename($dir) !== $version) {
                File::deleteDirectory($dir);
            }
        }

        $this->info("VS Code for the Web $version installed.");

        return self::SUCCESS;
    }
}
