<?php

namespace Xolli\VsCode\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Xolli\VsCode\Support\WebBuild;

class InstallWebCommand extends Command
{
    protected $signature = 'vscode:install-web {--force : Download again even if installed}';

    protected $description = 'Install the pinned Code - OSS npm package after verifying its SHA-512 integrity.';

    public function handle(): int
    {
        $package = (string) config('vscode.web_package');
        $version = (string) config('vscode.web_version');
        $integrity = (string) config('vscode.web_integrity');

        // Package name and version are fixed in the plugin; custom URLs and versions are not accepted.
        if ($package !== 'code-oss' || $version !== '1.151.1') {
            $this->error('Installation refused: only code-oss@1.151.1 is supported.');

            return self::FAILURE;
        }

        // Do not download or extract anything until the reviewed SHA-512 pin is present.
        if (!preg_match('/^sha512-[A-Za-z0-9+\/]{86}==$/D', $integrity)) {
            $this->error('Installation refused: the verified SHA-512 integrity for code-oss@1.151.1 has not been committed to the plugin.');

            return self::FAILURE;
        }

        $target = WebBuild::root() . '/' . $version;
        if (!$this->option('force') && WebBuild::installed()) {
            $this->info("VS Code for the Web $version is already installed and verified.");

            return self::SUCCESS;
        }

        set_time_limit(900);
        File::ensureDirectoryExists(WebBuild::root());

        $archive = WebBuild::root() . "/download-$version.tgz";
        $work = WebBuild::root() . "/extract-$version";
        $url = 'https://registry.npmjs.org/code-oss/-/code-oss-1.151.1.tgz';

        $this->line("Downloading $package@$version from the npm registry ...");
        $response = Http::timeout(600)->withOptions(['sink' => $archive])->get($url);
        if (!$response->successful() || !File::exists($archive) || File::size($archive) === 0) {
            File::delete($archive);
            $this->error('The npm package download failed.');

            return self::FAILURE;
        }

        $digest = hash_file('sha512', $archive);
        if (!is_string($digest) || !hash_equals($integrity, 'sha512-' . base64_encode(hex2bin($digest)))) {
            File::delete($archive);
            $this->error('SHA-512 mismatch. The package was not extracted or installed.');

            return self::FAILURE;
        }

        File::deleteDirectory($work);
        File::ensureDirectoryExists($work);

        $result = Process::timeout(600)->run([
            'tar', '--no-same-owner', '--no-same-permissions', '-xzf', $archive, '-C', $work,
        ]);
        File::delete($archive);

        if (!$result->successful()) {
            File::deleteDirectory($work);
            $this->error('Extraction failed: ' . trim($result->errorOutput()));

            return self::FAILURE;
        }

        $source = File::exists("$work/package") ? "$work/package" : $work;
        if (!File::exists("$source/out/vs/workbench/workbench.web.main.internal.js")) {
            File::deleteDirectory($work);
            $this->error('The verified package does not contain the expected VS Code Web workbench.');

            return self::FAILURE;
        }

        $staging = WebBuild::root() . "/install-$version";
        $backup = WebBuild::root() . "/backup-$version";
        File::deleteDirectory($staging);
        File::deleteDirectory($backup);

        if (!File::moveDirectory($source, $staging)) {
            File::deleteDirectory($work);
            $this->error('Could not stage the verified VS Code Web package.');

            return self::FAILURE;
        }
        File::put($staging . '/.pelican-integrity', $integrity);
        File::deleteDirectory($work);

        if (File::exists($target) && !File::moveDirectory($target, $backup)) {
            File::deleteDirectory($staging);
            $this->error('Could not preserve the previously installed build.');

            return self::FAILURE;
        }

        if (!File::moveDirectory($staging, $target)) {
            if (File::exists($backup)) {
                File::moveDirectory($backup, $target);
            }
            File::deleteDirectory($staging);
            $this->error('Could not activate the verified VS Code Web package.');

            return self::FAILURE;
        }

        File::replace(WebBuild::root() . '/current', $version);
        File::deleteDirectory($backup);

        foreach (File::directories(WebBuild::root()) as $dir) {
            if (basename($dir) !== $version) {
                File::deleteDirectory($dir);
            }
        }

        $this->info("Verified VS Code for the Web $version installed.");

        return self::SUCCESS;
    }
}
