<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Permissions\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;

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
                    ->helperText(__('app.help.permissionName')),
                TextInput::make('guard_name')
                    ->required()
                    ->maxLength(255)
                    ->default('web'),
                TextInput::make('description')
                    ->maxLength(255),
            ]);
    }
}
