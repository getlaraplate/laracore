<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Override;

/**
 * A relation manager as Filament generates it: it knows nothing of deleted owners.
 */
final class PlainRolesRelationManager extends RelationManager
{
    #[Override]
    protected static string $relationship = 'roles';

    #[Override]
    public function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')]);
    }
}
