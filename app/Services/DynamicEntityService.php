<?php

declare(strict_types=1);

namespace Laraplate\Core\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laraplate\Core\Exceptions\EntityNotFoundException;
use Laraplate\Core\Inspector\Entities\Table;
use Laraplate\Core\Inspector\SchemaInspector;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Models\Tag;

/**
 * Request-scoped service that caches DynamicEntity instances for the current request/command.
 * When a concrete model exists for the table (e.g. User for "users"), returns that instead.
 * Schema inspection is delegated to SchemaInspector (shared in-memory cache).
 */
final class DynamicEntityService
{
    /**
     * In-memory cache for resolved DynamicEntity instances (concrete models like User are not cached).
     */
    private array $resolved_cache = [];

    /**
     * Cached config value for dynamic entities.
     */
    private ?bool $dynamic_entities_enabled = null;

    /**
     * Get the request-scoped service instance.
     *
     * Scoped container binding rather than a process-level singleton: the resolved
     * cache holds DynamicEntity models built from the current Request, which must
     * not leak into the next request under a long-lived worker.
     */
    public static function getInstance(): self
    {
        return app(self::class);
    }

    /**
     * Drop the current instance (tests, cache invalidation, post-fork workers).
     */
    public static function reset(): void
    {
        app()->forgetInstance(self::class);
    }

    public function resolve(string $tableName, ?string $connection = null, array $attributes = [], ?Request $request = null, ?string $module = null): Model
    {
        $cache_key = sprintf('dynamic_entities.%s.%s', $connection ?? 'default', $tableName);

        // Check in-memory cache first
        if (isset($this->resolved_cache[$cache_key])) {
            $cached = $this->resolved_cache[$cache_key];

            // Clone to avoid sharing state
            return clone $cached;
        }

        $model = DynamicEntity::tryResolveModel($tableName, $connection, $module);

        if (! in_array($model, [null, '', '0'], true)) {
            $instance = new $model($attributes);

            // At the address of another module the Tag of Core shows only the tags of that module.
            return $instance instanceof Tag && $module !== null && $module !== '' && strcasecmp(class_module(Tag::class), $module) !== 0
                ? $instance->limitedToModule($module)
                : $instance;
        }

        // Cache config value to avoid repeated calls
        if ($this->dynamic_entities_enabled === null) {
            $this->dynamic_entities_enabled = config('core.crud.dynamic_entities', false);
        }

        throw_unless($this->dynamic_entities_enabled, EntityNotFoundException::class, 'Dynamic tables mapping is not enabled');

        $resolved = Cache::remember($cache_key, null, function () use ($tableName, $connection, $attributes, $request): DynamicEntity {
            $model = new DynamicEntity($attributes);
            $model->inspect($tableName, $connection, $request);

            return $model;
        });

        // Store in memory
        $this->resolved_cache[$cache_key] = $resolved;

        // Clone to avoid sharing state
        return clone $resolved;
    }

    /**
     * Get inspected table data via SchemaInspector (shared in-memory cache).
     */
    public function getInspectedTable(string $tableName, ?string $connection = null): ?Table
    {
        return SchemaInspector::getInstance()->table($tableName, $connection);
    }

    public function clearCache(string $tableName, ?string $connection = null): void
    {
        $cache_key = sprintf('dynamic_entities.%s.%s', $connection ?? 'default', $tableName);
        unset($this->resolved_cache[$cache_key]);
        Cache::forget($cache_key);

        SchemaInspector::getInstance()->clearTable($tableName, $connection);
    }

    public function clearAllCaches(): void
    {
        $this->resolved_cache = [];
        SchemaInspector::getInstance()->clearAll();
    }
}
