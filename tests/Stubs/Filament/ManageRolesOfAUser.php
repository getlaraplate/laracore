<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Actions\AttachAction;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Override;

/**
 * The roles of a user on a page of their own.
 */
final class ManageRolesOfAUser extends ManageRelatedRecords
{
    #[Override]
    protected static string $resource = UserResource::class;

    #[Override]
    protected static string $relationship = 'roles';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([TextColumn::make('name')])
            ->headerActions([AttachAction::make()]);
    }
}
