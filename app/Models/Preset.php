<?php

declare(strict_types=1);

namespace Laraplate\Core\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laraplate\Core\Cache\HasCache;
use Laraplate\Core\Contracts\IActivatableModel;
use Laraplate\Core\Contracts\IDynamicEntityTypable;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Concerns\HasActivation;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Pivot\Fieldable;
use Laraplate\Core\Models\Pivot\Presettable;
use Laraplate\Core\Observers\DynamicContentMetadataObserver;
use Laraplate\Core\Observers\HierarchyOwnerObserver;
use Laraplate\Core\Overrides\Model;
use Laraplate\Core\Services\PresetVersioningService;
use Override;

/**
 * @property int|string $id
 * @property string $name
 * @property int|string|null $entity_id
 * @property int|string|null $template_id
 * @property bool $is_active Whether the preset is active
 * @property int $is_default Whether the preset is the default preset for same entity
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 */
#[ObservedBy([DynamicContentMetadataObserver::class, HierarchyOwnerObserver::class])]
abstract class Preset extends Model implements IActivatableModel
{
    use HasActivation {
        HasActivation::casts as private activationCasts;
    }
    use HasApprovals;
    use HasCache;

    #[Override]
    final protected $table = CoreTables::Presets->value;

    /**
     * The attributes that are mass assignable.
     */
    #[Override]
    final protected $fillable = [
        'entity_id',
        'name',
        'template_id',
    ];

    #[Override]
    final protected $hidden = [
        'entity_id',
        'template_id',
    ];

    /**
     * Get the model class for the related content.
     *
     * @return class-string<Model>
     */
    abstract protected static function getRelatedModelClass(): string;

    /**
     * @return BelongsTo<Template>
     */
    final public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /**
     * @return BelongsTo<Entity>
     */
    final public function entity(): BelongsTo
    {
        return $this->belongsTo(str_replace('Preset', 'Entity', static::class));
    }

    /**
     * @return BelongsToMany<Field,Preset,Fieldable,'pivot'>
     */
    final public function fields(): BelongsToMany
    {
        return $this->belongsToMany(Field::class, CoreTables::Fieldables->value)->using(Fieldable::class)->withTimestamps()->withPivot(['id', 'order_column', 'is_required', 'default']);
    }

    /**
     * Create a new presettable version with the current fields snapshot.
     * Call this after modifying the fields relationship (attach/detach/sync)
     * since BelongsToMany bulk operations don't fire pivot model events.
     */
    final public function createFieldsVersion(): Presettable
    {
        return resolve(PresetVersioningService::class)->createVersion($this);
    }

    /**
     * Get the current active presettable for this preset.
     */
    final public function activePresettable(): ?Presettable
    {
        $presettable_class = $this->getModuleModelClass(Presettable::class);

        return $presettable_class::query()
            ->where('preset_id', $this->id)
            ->where('entity_id', $this->entity_id)
            ->whereNull('deleted_at')
            ->latest('version')
            ->first();
    }

    final public function getRules(): array
    {
        $rules = parent::getRules();
        $rules[Model::DEFAULT_RULE] = array_merge($rules[Model::DEFAULT_RULE], [
            'is_active' => 'boolean',
            'template_id' => ['sometimes', 'exists:' . CoreTables::Templates->value . ',id'],
            'entity_id' => ['required', 'exists:' . CoreTables::Entities->value . ',id'],
        ]);
        $rules['create'] = array_merge($rules['create'], [
            'name' => ['required', 'string', 'max:255'],
        ]);
        $rules['update'] = array_merge($rules['update'], [
            'name' => ['sometimes', 'string', 'max:255'],
        ]);

        return $rules;
    }

    /**
     * Migrate the contents to the latest presettable version.
     * This reassigns the presettable_id of the live (not trashed) rows to the current active version, one `chunkById`
     * page at a time so no single statement rewrites the whole set. Trashed rows are immutable until restored and
     * stay out. Rows already on the active version are left out, so a run interrupted midway resumes where it
     * stopped and running it again changes nothing. Other global scopes (locale, ordering) are left out: they depend
     * on the caller, and a queued run has none.
     *
     * A run stops after `$max_chunks` pages or once `$deadline` (a `microtime(true)` instant) has passed, so a
     * queued caller keeps under its timeout and queues itself again while {@see hasRelatedModelsToMigrate()}.
     *
     * @return int how many rows were moved to the active version
     */
    final public function migrateRelatedModelsToLastVersion(int $max_chunks = PHP_INT_MAX, float $deadline = INF): int
    {
        $active = $this->activePresettable();

        if (! $active instanceof Presettable) {
            return 0;
        }

        $related_model_class = static::getRelatedModelClass();
        $key = (new $related_model_class())->getKeyName();
        $moved = 0;
        $chunks = 0;

        $this->relatedModelsToMigrate($active)
            ->toBase()
            ->select($key)
            ->chunkById(1000, function (Collection $rows) use ($active, $key, $max_chunks, $deadline, &$moved, &$chunks): bool {
                $moved += $this->relatedModelsToMigrate($active)
                    ->whereIn($key, $rows->pluck($key)->all())
                    ->update(['presettable_id' => $active->id]);
                $chunks++;

                return $chunks < $max_chunks && $deadline > microtime(true);
            }, $key);

        return $moved;
    }

    /**
     * How many rows a migration would move to the active version.
     */
    final public function countRelatedModelsToMigrate(): int
    {
        $active = $this->activePresettable();

        return $active instanceof Presettable ? $this->relatedModelsToMigrate($active)->count() : 0;
    }

    final public function hasRelatedModelsToMigrate(): bool
    {
        $active = $this->activePresettable();

        return $active instanceof Presettable && $this->relatedModelsToMigrate($active)->exists();
    }

    /**
     * Active presets whose related entity is active and matches the given CMS table type (e.g. contents).
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    final protected function forActiveEntityOfType(Builder $query, IDynamicEntityTypable $entity_type): void
    {
        $query->where($query->qualifyColumn(self::activationColumn()), true)
            ->whereHas('entity', function (Builder $entity_query) use ($entity_type): void {
                $entity_query->where($entity_query->qualifyColumn(Entity::activationColumn()), true)
                    ->where($entity_query->qualifyColumn('type'), $entity_type);
            });
    }

    final protected function casts(): array
    {
        return array_merge($this->activationCasts(), [
            'template_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'datetime',
        ]);
    }

    /**
     * The live rows of this preset still on an older presettable version than the active one.
     *
     * @return Builder<Model>
     */
    private function relatedModelsToMigrate(Presettable $active): Builder
    {
        $related_model_class = static::getRelatedModelClass();
        $related_model = new $related_model_class();

        return $related_model_class::query()
            ->withoutGlobalScopes()
            ->whereIn('presettable_id', function (QueryBuilder $query): void {
                $query->select('id')
                    ->from(CoreTables::Presettables->value)
                    ->where('preset_id', $this->id)
                    ->where('entity_id', $this->entity_id);
            })
            ->where('presettable_id', '!=', $active->id)
            ->when(
                method_exists($related_model, 'getQualifiedDeletedAtColumn'),
                static fn (Builder $query): Builder => $query->whereNull($related_model->getQualifiedDeletedAtColumn()),
            );
    }

    /**
     * The module's concrete counterpart of a Core model class, resolved from the concrete
     * preset's module (`static`), not from this abstract class, which always lives in Core.
     */
    private function getModuleModelClass(string $class): string
    {
        $module = class_module(static::class);
        $resolver = resolve(IModuleNamespaceResolver::class);
        $relative = Str::after($class, $resolver->rootOf('Core') . '\\');

        return $module === 'App' ? 'App\\' . $relative : $resolver->classIn($module, $relative);
    }
}
