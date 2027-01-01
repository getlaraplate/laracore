<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Users\Schemas;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Filament\Utils\HasForm;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;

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
                    ->disabled(self::holdsMore(...))
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                TextInput::make('email')
                    ->disabled(self::holdsMore(...))
                    ->email()
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true),
                Toggle::make('is_service_account')
                    ->disabled(self::holdsMore(...))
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
                    ->helperText(__('app.help.rolesWithinReach'))
                    // Nobody changes their own roles. Filament does not save the relationship of a disabled field.
                    ->disabled(static fn (?User $record): bool => $record?->is(Auth::user()) === true && ! self::currentUserIsSuperAdmin())
                    // Offered: the roles whose permissions the person holds, and those the user has already.
                    ->relationship('roles', 'name', static function (Builder $query, ?User $record): Builder {
                        $keys = resolve(PrivilegeGuard::class)->rolesInReach();

                        return $keys === null ? $query : $query->whereKey([...$keys, ...self::roleKeysOf($record)]);
                    })
                    ->rule(static fn (?User $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $keys = resolve(PrivilegeGuard::class)->rolesInReach();
                        $taken = array_diff(self::roleKeysOf($record), is_array($value) ? array_filter($value, is_scalar(...)) : []);

                        if ($keys !== null && array_diff($taken, $keys) !== []) {
                            $fail(__('app.help.rolesWithinReach'));
                        }
                    })
                    ->getOptionLabelFromRecordUsing(static fn (Role $record): string => $record->name . ' · ' . $record->guard_name)
                    ->preload(),
            ]);
    }

    /**
     * Whether the account holds more than who is signed in: of such an account they write the preferences alone.
     */
    private static function holdsMore(?User $record): bool
    {
        return $record instanceof User && ! resolve(PrivilegeGuard::class)->mayManage($record);
    }

    /**
     * @return list<int|string>
     */
    private static function roleKeysOf(?User $user): array
    {
        return array_values($user?->roles()->get()->modelKeys() ?? []);
    }
}
