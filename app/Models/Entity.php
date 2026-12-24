<?php

declare(strict_types=1);

namespace Laraplate\Core\Models;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Laraplate\Core\Cache\HasCache;
use Laraplate\Core\Contracts\IActivatableModel;
use Laraplate\Core\Contracts\IDynamicEntityTypable;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Database\Factories\EntityFactory;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Locking\Traits\HasLocks;
use Laraplate\Core\Models\Concerns\HasActivation;
use Laraplate\Core\Models\Concerns\HasSlug;
use Laraplate\Core\Observers\DynamicContentMetadataObserver;
use Laraplate\Core\Observers\HierarchyOwnerObserver;
use Laraplate\Core\Overrides\Model;
use Override;

/**
 * @property int|string $id
 * @property string $name
 * @property string $slug
 * @property IDynamicEntityTypable $type
 * @property bool $is_active Whether the entity is active
 * @property bool $is_default Whether the entity is the default entity for same type
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property \Carbon\CarbonImmutable|null $locked_at The date and time when the entity was locked
 * @property int|null $locked_user_id The user who locked the entity
 * @property \Carbon\CarbonImmutable|null $locked_until The moment the lock expires; null means it never does
 */
#[ObservedBy([DynamicContentMetadataObserver::class, HierarchyOwnerObserver::class])]
abstract class Entity extends Model implements IActivatableModel, ILockableModel
{
    // region Traits
    use HasActivation {
        HasActivation::casts as private activationCasts;
    }
    use HasCache;
    use HasLocks;
    use HasSlug;
    // endregion

    #[Override]
    final protected $table = CoreTables::Entities->value;

    /**
     * The attributes that are mass assignable.
     */
    #[Override]
    final protected $fillable = [
        'name',
        'slug',
        'type',
        'is_default',
    ];

    #[Override]
    final protected $hidden = [
        'type',
    ];

    /**
     * Get the entity type enum class.
     *
     * @return class-string<IDynamicEntityTypable>
     */
    abstract protected static function getEntityTypeEnumClass(): string;

    /**
     * The presets that belong to the entity.
     *
     * @return HasMany<Preset>
     */
    final public function presets(): HasMany
    {
        return $this->hasMany(str_replace('Entity', 'Preset', static::class));
    }

    final public function getRules(): array
    {
        $rules = parent::getRules();
        $rules[Model::DEFAULT_RULE] = array_merge($rules[Model::DEFAULT_RULE], [
            'is_active' => 'boolean',
            'slug' => 'sometimes|nullable|string|max:255',
            'type' => ['required', static::getEntityTypeEnumClass()::validationRule()],
            'is_default' => 'sometimes|boolean',
        ]);
        $rules['create'] = array_merge($rules['create'], [
            'name' => ['required', 'string', 'max:255', 'unique:' . CoreTables::Entities->value . ',name'],
        ]);
        $rules['update'] = array_merge($rules['update'], [
            'name' => ['sometimes', 'string', 'max:255', 'unique:' . CoreTables::Entities->value . ',name,' . $this->id],
        ]);

        return $rules;
    }

    protected static function newFactory(): EntityFactory
    {
        $factory = EntityFactory::new();
        $factory->model = static::class;

        return $factory;
    }

    #[Override]
    protected static function booted(): void
    {
        self::addGlobalScope('active', static function (Builder $builder): void {
            $builder->active();
        });
    }

    #[Override]
    protected function newBaseQueryBuilder(): QueryBuilder
    {
        return parent::newBaseQueryBuilder()->whereIn($this->qualifyColumn('type'), static::getEntityTypeEnumClass()::values());
    }

    final protected function casts(): array
    {
        return array_merge($this->activationCasts(), [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'datetime',
            'type' => static::getEntityTypeEnumClass(),
            'is_default' => 'boolean',
        ]);
    }
}
