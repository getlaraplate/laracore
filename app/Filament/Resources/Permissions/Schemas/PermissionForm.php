<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Permissions\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;
use Laraplate\Core\Models\Permission;

final class PermissionForm
{
    use HasForm;

    public static function configure(Schema $schema): Schema
    {
        self::configureForm($schema);

        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->regex('/^\\w+\\.\\w+\\.\\w+$/')
                    ->disabled(self::isForTheSuperadmin(...))
                    ->helperText(__('app.help.permissionName')),
                TextInput::make('guard_name')
                    ->required()
                    ->maxLength(255)
                    ->default('web')
                    ->disabled(self::isForTheSuperadmin(...)),
                TextInput::make('description')
                    ->maxLength(255),
            ]);
    }

    /**
     * The name and the guard of a permission that exists: the code asks it by them.
     */
    private static function isForTheSuperadmin(?Permission $record): bool
    {
        return $record instanceof Permission && ! self::currentUserIsSuperAdmin();
    }
}
