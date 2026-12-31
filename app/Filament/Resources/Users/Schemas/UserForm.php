<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Users\Schemas;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;
use Laraplate\Core\Models\Role;

final class UserForm
{
    use HasForm;

    public static function configure(Schema $schema): Schema
    {
        self::configureForm($schema);

        return $schema
            ->components([
                TextInput::make('name')
                    ->required()
                    ->maxLength(255),
                TextInput::make('username')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                Toggle::make('is_service_account')
                    ->helperText(__('app.help.serviceAccount'))
                    ->live()
                    ->rules([
                        static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if ($value !== true) {
                                return;
                            }

                            $guest = config('permission.users.guest');

                            if (is_string($guest) && $guest !== '' && in_array($guest, [$get('name'), $get('username')], true)) {
                                $fail('The anonymous account, and any account named like it, cannot be a service account.');
                            }
                        },
                    ]),
                TextInput::make('password')
                    ->password()
                    ->required(static fn (Get $get): bool => ! $get('is_service_account'))
                    ->minLength(8)
                    ->hidden(static fn (Get $get, string $operation): bool => $operation === 'edit' || (bool) $get('is_service_account')),
                Select::make('lang')
                    ->options(translations())
                    ->nullable(),
                Select::make('roles')
                    ->multiple()
                    // Which roles a user has is for the superadmin to say, as the CRUD and the API write them for nobody.
                    // Filament does not save the relationship of a disabled field, whatever the browser sends.
                    ->disabled(static fn (): bool => ! self::currentUserIsSuperAdmin())
                    ->relationship('roles', 'name')
                    ->getOptionLabelFromRecordUsing(static fn (Role $record): string => $record->name . ' · ' . $record->guard_name)
                    ->preload(),
            ]);
    }
}
