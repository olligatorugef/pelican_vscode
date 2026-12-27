<?php

namespace Xolli\VsCode;

use App\Contracts\Plugins\HasPluginSettings;
use App\Enums\HeaderActionPosition;
use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\Server;
use App\Traits\EnvironmentWriterTrait;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Enums\Width;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Artisan;
use Xolli\VsCode\Models\VsCodeToken;
use Xolli\VsCode\Support\Permissions;
use Xolli\VsCode\Support\WebBuild;

class VsCodePlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'vscode';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() !== 'server') {
            return;
        }

        $t = fn (string $key) => trans("vscode::messages.$key");
        $server = fn (): ?Server => Filament::getTenant();
        $canRead = fn () => ($s = $server()) && user()?->can(SubuserPermission::FileRead, $s);

        ListFiles::registerCustomHeaderActions(HeaderActionPosition::Before, ActionGroup::make([
            Action::make('vscode_web')
                ->label(fn () => $t('actions.web'))
                ->icon('tabler-world-code')
                ->visible(fn () => config('vscode.web_enabled') && WebBuild::installed() && ($s = $server()) && Permissions::canWeb(user(), $s))
                ->url(fn () => route('vscode.web', ['server' => $server()->uuid_short]), shouldOpenInNewTab: true),
            Action::make('vscode_desktop')
                ->label(fn () => $t('actions.desktop'))
                ->icon('tabler-device-desktop-code')
                ->visible(fn () => config('vscode.desktop_enabled') && ($s = $server()) && Permissions::canDesktop(user(), $s))
                ->url(fn () => route('vscode.desktop', ['server' => $server()->uuid_short]), shouldOpenInNewTab: true),
            Action::make('vscode_revoke')
                ->label(fn () => $t('actions.revoke'))
                ->icon('tabler-key-off')
                ->color('danger')
                ->requiresConfirmation()
                ->modalDescription(fn () => $t('actions.revoke_confirm'))
                ->action(function () use ($server, $t) {
                    $count = VsCodeToken::where('user_id', user()->id)->where('server_id', $server()->id)->delete();
                    Notification::make()->title($t('actions.revoked'))->body(trans_choice('vscode::messages.actions.revoked_count', $count, ['count' => $count]))->success()->send();
                }),
        ])
            ->label('VS Code')
            ->icon('tabler-brand-vscode')
            ->dropdownWidth(Width::Small)
            ->button()
            ->color('gray')
            ->visible($canRead));
    }

    public function boot(Panel $panel): void {}

    public function getSettingsFormData(): array
    {
        return config('vscode');
    }

    public function getSettingsForm(): array
    {
        $t = fn (string $key) => trans("vscode::messages.settings.$key");

        return [
            Text::make(fn () => WebBuild::installed()
                ? $t('web_installed') . ' ' . WebBuild::installedVersion()
                : $t('web_missing')),
            Toggle::make('web_enabled')->label($t('web_enabled'))->helperText($t('web_enabled_help'))->disabled(fn () => !WebBuild::integrityPinned())->inline(false),
            Toggle::make('desktop_enabled')->label($t('desktop_enabled'))->helperText($t('desktop_enabled_help'))->inline(false),
            Toggle::make('open_vsx')->label($t('open_vsx'))->helperText($t('open_vsx_help'))->inline(false),
            TextInput::make('web_endpoint_url_template')->label($t('web_endpoint_url_template'))->helperText($t('web_endpoint_url_template_help'))->placeholder('https://{{uuid}}.extensions.example.net'),
            Toggle::make('install_web')->label($t('install_web'))->helperText($t('install_web_help'))->disabled(fn () => !WebBuild::integrityPinned())->inline(false)->dehydrated(),
            TextInput::make('web_token_hours')->label($t('web_hours'))->numeric()->minValue(1)->maxValue(168)->suffix($t('hours'))->required(),
            TextInput::make('desktop_token_days')->label($t('desktop_days'))->numeric()->minValue(1)->maxValue(365)->suffix($t('days'))->required(),
            TextInput::make('max_file_size')->label($t('max_size'))->numeric()->minValue(1048576)->suffix('bytes')->required(),
        ];
    }

    public function saveSettings(array $data): void
    {
        $bool = fn ($v) => $v ? 'true' : 'false';

        $this->writeToEnvironment([
            'VSCODE_WEB_ENABLED' => $bool($data['web_enabled'] ?? false),
            'VSCODE_DESKTOP_ENABLED' => $bool($data['desktop_enabled'] ?? true),
            'VSCODE_OPEN_VSX' => $bool($data['open_vsx'] ?? false),
            'VSCODE_WEB_ENDPOINT_URL_TEMPLATE' => trim((string) ($data['web_endpoint_url_template'] ?? '')),
            'VSCODE_WEB_TOKEN_HOURS' => (int) $data['web_token_hours'],
            'VSCODE_DESKTOP_TOKEN_DAYS' => (int) $data['desktop_token_days'],
            'VSCODE_MAX_FILE_SIZE' => (int) $data['max_file_size'],
        ]);

        if (!empty($data['install_web'])) {
            $code = Artisan::call('vscode:install-web');
            $notification = Notification::make()->title(trans('vscode::messages.settings.' . ($code === 0 ? 'install_done' : 'install_failed')))
                ->body(trim(Artisan::output()));
            ($code === 0 ? $notification->success() : $notification->danger())->send();

            return;
        }

        Notification::make()->title(trans('vscode::messages.settings.saved'))->success()->send();
    }
}
