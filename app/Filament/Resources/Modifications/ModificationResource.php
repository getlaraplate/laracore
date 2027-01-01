<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Modifications;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
// use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Resources\Modifications\Pages\ListModifications;
use Laraplate\Core\Filament\Resources\Modifications\Schemas\ModificationForm;
use Laraplate\Core\Filament\Resources\Modifications\Tables\ModificationsTable;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Override;
use UnitEnum;

final class ModificationResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Modification::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHandThumbUp;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 6;

    /**
     * Modifications only exist when some active model goes through approvals.
     */
    #[Override]
    public static function canAccess(): bool
    {
        return self::hasApprovableModels() && parent::canAccess();
    }

    /**
     * Requests have no permission of their own: who may decide on an entity, or has sent a request, reads them here.
     */
    #[Override]
    public static function getViewAnyAuthorizationResponse(): Response
    {
        $user = Auth::user();

        return $user instanceof User && ($user->isSuperAdmin() || self::decidableTypes() !== [] || self::hasSentRequests($user))
            ? Response::allow()
            : Response::deny();
    }

    #[Override]
    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return self::getEloquentQuery()->whereKey($record->getKey())->exists() ? Response::allow() : Response::deny();
    }

    /**
     * The requests on the entities the user may decide on, and their own, as the inbox of the application lists them.
     *
     * @return Builder<Modification>
     */
    #[Override]
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Modification> $query */
        $query = parent::getEloquentQuery();
        $user = Auth::user();

        if (! $user instanceof User) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        return $query->where(static fn (Builder $visible): Builder => $visible
            ->whereIn('modifiable_type', self::decidableTypes())
            ->orWhere(static fn (Builder $own): Builder => $own->where('modifier_type', $user::class)->where('modifier_id', $user->getKey())));
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/modifications';
    }

    public static function form(Schema $schema): Schema
    {
        return ModificationForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ModificationsTable::configure($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['modifier', 'approvals', 'disapprovals']));
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListModifications::route('/'),
        ];
    }

    /**
     * Modifications are written by the approval flow: the panel only votes on them.
     */
    #[Override]
    public static function getCreateAuthorizationResponse(): Response
    {
        return Response::deny('Modifications are created by the approval flow.');
    }

    #[Override]
    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return Response::deny('Modifications can only be approved or disapproved.');
    }

    #[Override]
    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return Response::deny('Modifications can only be approved or disapproved.');
    }

    #[Override]
    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny('Modifications can only be approved or disapproved.');
    }

    #[Override]
    public static function getForceDeleteAuthorizationResponse(Model $record): Response
    {
        return Response::deny('Modifications can only be approved or disapproved.');
    }

    #[Override]
    public static function getForceDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny('Modifications can only be approved or disapproved.');
    }

    private static function hasApprovableModels(): bool
    {
        return self::approvableModels() !== [];
    }

    /**
     * @return list<class-string<Model>>
     */
    private static function approvableModels(): array
    {
        return once(static fn (): array => models(
            filter: static fn (string $model): bool => class_uses_trait($model, HasApprovals::class),
        ));
    }

    /**
     * The entities whose requests the signed-in user may vote on.
     *
     * @return list<class-string<Model>>
     */
    private static function decidableTypes(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        return once(static fn (): array => array_values(array_filter(
            self::approvableModels(),
            static fn (string $model): bool => PanelAbilities::holds($user, PermissionName::forClass($model, ActionEnum::Approve->value)),
        )));
    }

    private static function hasSentRequests(User $user): bool
    {
        return once(static fn (): bool => Modification::query()->where('modifier_type', $user::class)->where('modifier_id', $user->getKey())->exists());
    }
}
