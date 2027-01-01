<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Roles\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\Core\Authorization\PermissionEnforcement;
use Laraplate\Core\Authorization\PermissionNote;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Filament\Utils\HasForm;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;

final class RoleForm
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
                    ->disabled(self::isForTheSuperadmin(...)),
                TextInput::make('guard_name')
                    ->required()
                    ->maxLength(255)
                    ->default('web')
                    ->disabled(self::isForTheSuperadmin(...)),
                TextInput::make('description')
                    ->maxLength(255),
                // The label carries the warning because this is where the grant is made:
                // a permission whose capability is switched off in settings still binds
                // to the role, and changes nothing until somebody switches it back on.
                Select::make('permissions')
                    ->multiple()
                    ->helperText(__('app.help.permissionsWithinReach'))
                    // Not on a role of theirs, nor on one that may do what they may not. Filament does not save the
                    // relationship of a disabled field, whatever the browser sends.
                    ->disabled(static fn (?Role $record): bool => $record instanceof Role && ! resolve(PrivilegeGuard::class)->mayChangePermissionsOf($record))
                    // Offered: the permissions the person holds, and those the role has already.
                    ->relationship('permissions', 'name', static function (Builder $query, ?Role $record): Builder {
                        $keys = resolve(PrivilegeGuard::class)->permissionsInReach();

                        return $keys === null ? $query : $query->whereKey([...$keys, ...($record?->permissions()->get()->modelKeys() ?? [])]);
                    })
                    ->getOptionLabelFromRecordUsing(static function (Permission $record): string {
                        $name = (string) $record->name;
                        $note = app(PermissionEnforcement::class)->noteFor($name, $record->table_name);

                        return $note instanceof PermissionNote ? sprintf('%s (%s)', $name, $note->label) : $name;
                    })
                    ->preload(),
            ]);
    }

    /**
     * The name and the guard of a role that exists: the code knows it by them.
     */
    private static function isForTheSuperadmin(?Role $record): bool
    {
        return $record instanceof Role && ! self::currentUserIsSuperAdmin();
    }
}
