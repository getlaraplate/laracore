<?php

declare(strict_types=1);

namespace Laraplate\Core\Inspector;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes as BaseSoftDeletes;
use Laraplate\Core\Cache\HasCache;
use Laraplate\Core\Contracts\IActivatableModel;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Contracts\ISoftDeletableModel;
use Laraplate\Core\Contracts\IValidatableModel;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Models\Concerns\SortableTrait;
use Laraplate\Core\Search\Traits\Searchable;
use ReflectionClass;
use Spatie\EloquentSortable\SortableTrait as BaseSortableTrait;

/**
 * Immutable snapshot of a Model class's static metadata.
 * Built once per class and cached by ModelMetadataRegistry.
 */
final readonly class ModelMetadata
{
    /**
     * @param  class-string<Model>  $class
     * @param  array<int, string>  $traits
     * @param  array<int, string>  $fillable
     * @param  array<int, string>  $hidden
     * @param  array<string, string>  $casts
     * @param  string|array<int, string>  $keyName
     */
    public function __construct(
        public string $class,
        public string $table,
        public ?string $connection,
        public array $traits,
        public array $fillable,
        public array $hidden,
        public array $casts,
        public bool $timestamps,
        public bool $incrementing,
        public string|array $keyName,
        public string $keyType,
        public bool $hasSoftDeletes,
        public bool $hasValidity,
        public bool $hasActivation,
        public bool $hasLocks,
        public bool $hasSorts,
        public bool $hasSearchable,
        public bool $hasTranslations,
        public bool $hasCache,
    ) {}

    /**
     * @param  class-string<Model>  $class
     */
    public static function fromClass(string $class): self
    {
        $instance = new ReflectionClass($class)->newInstanceWithoutConstructor();
        $traits = class_uses_recursive($class);

        return new self(
            class: $class,
            table: $instance->getTable(),
            connection: $instance->getConnectionName(),
            traits: array_values($traits),
            fillable: $instance->getFillable(),
            hidden: $instance->getHidden(),
            casts: $instance->getCasts(),
            timestamps: $instance->usesTimestamps(),
            incrementing: $instance->getIncrementing(),
            keyName: $instance->getKeyName(),
            keyType: $instance->getKeyType(),
            hasSoftDeletes: ($instance instanceof ISoftDeletableModel && $instance->softDeletesEnabledBySettings()) || isset($traits[BaseSoftDeletes::class]),
            // Asked of the contract, not of the trait that satisfies it: a model can
            // gain validity, activation or locking from somewhere else, and generic
            // callers narrow on these interfaces anyway.
            hasValidity: is_a($class, IValidatableModel::class, true),
            hasActivation: is_a($class, IActivatableModel::class, true),
            hasLocks: is_a($class, ILockableModel::class, true),
            hasSorts: isset($traits[SortableTrait::class]) || isset($traits[BaseSortableTrait::class]),
            hasSearchable: isset($traits[Searchable::class]),
            hasTranslations: isset($traits[HasTranslations::class]),
            hasCache: isset($traits[HasCache::class]),
        );
    }

    public function hasTrait(string $trait): bool
    {
        return in_array($trait, $this->traits, true);
    }
}
