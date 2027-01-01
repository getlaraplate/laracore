<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Override;
use UnitEnum;

final class PhpInfo extends Page
{
    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServer;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.documentation';

    #[Override]
    protected static ?string $slug = 'documentation/phpinfo';

    #[Override]
    protected static ?int $navigationSort = 3;

    #[Override]
    protected string $view = 'core::filament.pages.phpinfo';

    #[Override]
    public static function canAccess(): bool
    {
        return PanelAbilities::isSuperAdmin();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('app.pages.server');
    }

    /**
     * What `phpinfo()` says of the server: how PHP is built, configured and extended. Not the environment, the variables
     * and the headers of the request; the modules only where none of them prints these too, as Apache's does.
     */
    public static function report(): string
    {
        $sections = INFO_GENERAL | INFO_CONFIGURATION;

        if (in_array(PHP_SAPI, ['cli', 'cli-server', 'cgi-fcgi', 'fpm-fcgi'], true)) {
            $sections |= INFO_MODULES;
        }

        ob_start();
        phpinfo($sections);

        return (string) ob_get_clean();
    }

    public function mount(): void
    {
        //
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('app.pages.server');
    }
}
