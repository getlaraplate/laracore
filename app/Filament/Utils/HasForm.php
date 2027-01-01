<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Contracts\IDynamicContentModel;
use Laraplate\Core\Contracts\IDynamicEntityTypable;
use Laraplate\Core\Contracts\IOptimisticLockableModel;
use Laraplate\Core\Filament\FilamentTraitResolver;
use Laraplate\Core\Locking\Traits\HasOptimisticLocking;
use Laraplate\Core\Models\Concerns\HasDynamicContents;
use Laraplate\Core\Models\Preset;
use Laraplate\Core\Models\User;

trait HasForm
{
    /**
     * Wire shared form behaviour. Call as:
     * `return self::configureForm($schema->components([...]));`
     *
     * When the schema model uses HasOptimisticLocking, appends the hidden lock
     * version so the value read when the form opened survives the round trip
     * and can guard the update against a concurrent writer.
     *
     * When the schema model uses HasDynamicContents, prepends Entity → Preset
     * UI (dehydrated) and a required hidden presettable_id resolved from the
     * active presettable. Legacy `self::configureForm($schema)` before
     * `->components()` is a no-op for injection.
     */
    protected static function configureForm(Schema $schema): Schema
    {
        $model_class = $schema->getModel();

        if ($model_class === null) {
            return $schema;
        }

        // Asked of the contract rather than of the trait that satisfies it: a trait
        // is not a type, so the annotation it forced here resolved to nothing and
        // took the lock column's own type with it.
        if (is_a($model_class, IOptimisticLockableModel::class, true)) {
            $schema->components([
                // Re-declaring components replaces the list, so carry the
                // resource's own fields over instead of dropping them.
                ...$schema->getComponents(withActions: true, withHidden: true),
                Hidden::make($model_class::lockVersionColumn()),
            ]);
        }

        if (! is_a($model_class, IDynamicContentModel::class, true)) {
            return $schema;
        }

        // The contract types the return, so the instanceof that used to stand here
        // was always true: the check it looked like it performed was never one.
        $entity_type = $model_class::getEntityType();

        $owned = FilamentTraitResolver::formColumnsOwnedByHasForm($model_class);
        $existing = array_values(array_filter(
            $schema->getComponents(withActions: true, withHidden: true),
            static function (mixed $component) use ($owned): bool {
                if (! is_object($component) || ! method_exists($component, 'getName')) {
                    return true;
                }

                return ! in_array($component->getName(), $owned, true);
            },
        ));

        return $schema->components([
            ...self::dynamicEntityPresetComponents($model_class, $entity_type),
            ...$existing,
        ]);
    }

    /**
     * For what only the superadmin may write, whatever permissions the others hold.
     */
    protected static function currentUserIsSuperAdmin(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    /**
     * @param  class-string<Model&IDynamicContentModel>  $model_class
     * @return list<Component>
     */
    private static function dynamicEntityPresetComponents(string $model_class, IDynamicEntityTypable $entity_type): array
    {
        return [
            Select::make('dynamic_entity_id')
                ->options(static fn (): array => $model_class::fetchAvailableEntities($entity_type)
                    ->pluck('name', 'id')
                    ->all())
                ->searchable()
                ->preload()
                ->required()
                ->live()
                ->dehydrated(false)
                ->afterStateHydrated(static function (Select $component, mixed $state): void {
                    if (filled($state)) {
                        return;
                    }

                    $record = $component->getRecord();

                    // The relation belongs to the contract, not to Model: a record
                    // without it has nothing to hydrate from.
                    if (! $record instanceof IDynamicContentModel) {
                        return;
                    }

                    // getRelationValue() returns whatever is loaded, so the type is
                    // only known once it is a model.
                    $presettable = $record->getRelationValue('presettable') ?? $record->presettable()->first();

                    if ($presettable instanceof Model) {
                        $component->state($presettable->getAttribute('entity_id'));
                    }
                })
                ->afterStateUpdated(static function (Set $set): void {
                    $set('dynamic_preset_id', null);
                    $set('presettable_id', null);
                }),
            Select::make('dynamic_preset_id')
                ->options(static function (Get $get) use ($model_class, $entity_type): array {
                    $entity_id = $get('dynamic_entity_id');

                    if (blank($entity_id)) {
                        return [];
                    }

                    return $model_class::fetchAvailablePresets($entity_type)
                        ->where('entity_id', is_numeric($entity_id) ? (int) $entity_id : 0)
                        ->pluck('name', 'id')
                        ->all();
                })
                ->searchable()
                ->preload()
                ->required()
                ->live()
                ->dehydrated(false)
                ->disabled(static fn (Get $get): bool => blank($get('dynamic_entity_id')))
                ->afterStateHydrated(static function (Select $component, mixed $state): void {
                    if (filled($state)) {
                        return;
                    }

                    $record = $component->getRecord();

                    // The relation belongs to the contract, not to Model: a record
                    // without it has nothing to hydrate from.
                    if (! $record instanceof IDynamicContentModel) {
                        return;
                    }

                    // getRelationValue() returns whatever is loaded, so the type is
                    // only known once it is a model.
                    $presettable = $record->getRelationValue('presettable') ?? $record->presettable()->first();

                    if ($presettable instanceof Model) {
                        $component->state($presettable->getAttribute('preset_id'));
                    }
                })
                ->afterStateUpdated(static function (Set $set, Get $get, mixed $state) use ($model_class, $entity_type): void {
                    // The form state is whatever the client sent, so a non-numeric
                    // value is a state with no preset behind it.
                    if (blank($state) || ! is_numeric($state)) {
                        $set('presettable_id', null);

                        return;
                    }

                    $preset = $model_class::fetchAvailablePresets($entity_type)
                        ->firstWhere('id', (int) $state);

                    if (! $preset instanceof Preset) {
                        $set('presettable_id', null);

                        return;
                    }

                    $active = $preset->activePresettable();
                    $set('presettable_id', $active?->getKey());
                }),
            Hidden::make('presettable_id')
                ->required(),
        ];
    }
}
