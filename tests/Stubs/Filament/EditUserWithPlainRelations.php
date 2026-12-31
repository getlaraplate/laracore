<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Laraplate\Core\Filament\Resources\Users\RelationManagers\ApiTokensRelationManager;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\Core\Filament\Utils\HasRecordLease;
use Override;

/**
 * The edit page of a user with relation managers of both kinds, alone and in a group.
 */
final class EditUserWithPlainRelations extends EditRecord
{
    use HasCloseOrCancelFormAction;
    use HasRecordLease;

    #[Override]
    protected static string $resource = UserResource::class;

    /**
     * @return array<class-string<\Filament\Resources\RelationManagers\RelationManager>|RelationGroup>
     */
    #[Override]
    protected function getAllRelationManagers(): array
    {
        return [
            'tokens' => ApiTokensRelationManager::class,
            'plain' => PlainRolesRelationManager::class,
            'group' => RelationGroup::make('Both', [ApiTokensRelationManager::class, PlainRolesRelationManager::class]),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [RestoreAction::make()];
    }
}
