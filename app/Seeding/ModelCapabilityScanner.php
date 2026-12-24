<?php

declare(strict_types=1);

namespace Laraplate\Core\Seeding;

use function class_uses_recursive;
use function models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Laraplate\Core\Locking\Traits\HasLocks;
use Laraplate\Core\Locking\Traits\HasOptimisticLocking;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\SoftDeletes\SoftDeletes;
use Laraplate\Core\Versioning\NeverVersionedModels;
use ReflectionClass;
use Throwable;

final class ModelCapabilityScanner
{
    /**
     * Walk every discoverable model once, resolving its full trait set in a
     * single traversal instead of one per capability.
     *
     * @return list<ModelCapabilities>
     */
    public function scan(): array
    {
        $scanned = [];

        foreach (models() as $model_class) {
            try {
                /** @var Model $instance */
                $instance = new ReflectionClass($model_class)->newInstanceWithoutConstructor();
                $table = $instance->getTable();
            } catch (Throwable $throwable) {
                Log::warning('Model capability scan skipped a model', [
                    'model' => $model_class,
                    'exception' => $throwable,
                ]);

                continue;
            }

            // DynamicEntity binds to a real table at runtime; its own table name is a placeholder,
            // so it owns no per-table settings (the bound table's settings apply instead).
            $traits = is_a($model_class, DynamicEntity::class, true) ? [] : class_uses_recursive($model_class);

            $scanned[] = new ModelCapabilities(
                modelClass: $model_class,
                table: $table,
                hasVersions: isset($traits[HasVersions::class]) && ! NeverVersionedModels::includes($model_class),
                hasSoftDeletes: isset($traits[SoftDeletes::class]),
                hasLocks: isset($traits[HasLocks::class]),
                hasOptimisticLocking: isset($traits[HasOptimisticLocking::class]),
                hasTranslations: isset($traits[HasTranslations::class]),
                hasApprovals: isset($traits[HasApprovals::class]),
            );
        }

        return $scanned;
    }
}
