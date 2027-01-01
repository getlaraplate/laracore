<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Pages;

use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Laraplate\Core\Authorization\CorePermissions;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Models\User;
use Override;
use UnitEnum;

final class Swagger extends Page
{
    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCodeBracket;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.documentation';

    #[Override]
    protected static ?string $slug = 'documentation/swagger';

    #[Override]
    protected static ?int $navigationSort = 2;

    #[Override]
    protected string $view = 'core::filament.pages.swagger';

    /**
     * For everybody who enters the backoffice.
     */
    #[Override]
    public static function canAccess(): bool
    {
        return PanelAbilities::may(CorePermissions::BACKOFFICE, User::class);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('app.pages.apiDocumentation');
    }

    public function mount(): void
    {
        //
    }

    public function getSwaggerUrl(): string
    {
        return route('swagger.index');
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('app.pages.apiDocumentation');
    }
}
