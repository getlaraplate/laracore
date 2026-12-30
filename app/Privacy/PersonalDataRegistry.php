<?php

declare(strict_types=1);

namespace Laraplate\Core\Privacy;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Core-owned registry of what is personal data, filled at boot by the modules that own the models, the way
 * {@see \Laraplate\Core\Support\Hierarchy\OwnerCascadeRegistry} is: Core knows no model of another module. A subject is a
 * model an export or an erasure starts from, under an alias such as `user`; the other models are registered by class, for the
 * rows a path reaches.
 */
final class PersonalDataRegistry
{
    /**
     * @var array<string, class-string<Model>>
     */
    private array $subjects = [];

    /**
     * @var array<class-string<Model>, PersonalDataMap>
     */
    private array $maps = [];

    /**
     * Register a subject: its alias, its model and its map.
     *
     * @param  class-string<Model>  $modelClass
     *
     * @throws InvalidArgumentException when the alias is taken by another model
     */
    public function register(string $subjectAlias, string $modelClass, PersonalDataMap $map): void
    {
        if (isset($this->subjects[$subjectAlias]) && $this->subjects[$subjectAlias] !== $modelClass) {
            throw new InvalidArgumentException(sprintf('The subject "%s" is already registered for %s.', $subjectAlias, $this->subjects[$subjectAlias]));
        }

        $this->subjects[$subjectAlias] = $modelClass;
        $this->registerModel($modelClass, $map);
    }

    /**
     * Register the map of a model that is not a subject, reached by the path of another one.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function registerModel(string $modelClass, PersonalDataMap $map): void
    {
        $this->maps[$modelClass] = $map;
    }

    /**
     * @throws InvalidArgumentException when no subject has the alias
     *
     * @return array{model: class-string<Model>, map: PersonalDataMap}
     */
    public function for(string $subjectAlias): array
    {
        if (! isset($this->subjects[$subjectAlias])) {
            throw new InvalidArgumentException(sprintf('Unknown subject "%s". Choose from: %s.', $subjectAlias, implode(', ', $this->aliases()) ?: 'none registered'));
        }

        $model = $this->subjects[$subjectAlias];

        return ['model' => $model, 'map' => $this->maps[$model]];
    }

    /**
     * The alias of the subject a model is, or null when it is not one.
     */
    public function aliasOf(Model $model): ?string
    {
        $alias = array_search($model::class, $this->subjects, true);

        return $alias === false ? null : (string) $alias;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    public function mapFor(string $modelClass): ?PersonalDataMap
    {
        return $this->maps[$modelClass] ?? null;
    }

    /**
     * Every registered model with its map.
     *
     * @return array<class-string<Model>, PersonalDataMap>
     */
    public function maps(): array
    {
        return $this->maps;
    }

    /**
     * @return list<string>
     */
    public function aliases(): array
    {
        $aliases = array_keys($this->subjects);
        sort($aliases);

        return $aliases;
    }
}
