<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laraplate\Core\Import\Contracts\EntityImporterInterface;
use Laraplate\Core\Import\Contracts\ModelAwareEntityImporterInterface;
use ReflectionClass;

/**
 * Finds the model an importer writes, whose table decides which permissions an import asks.
 *
 * The importer names it ({@see ModelAwareEntityImporterInterface}), or its name does, when all three parts agree: the
 * class `{Root}\Import\{Entity}Importer`, the key `{module}.{entity}` and the model `{Root}\Models\{Entity}`. No other
 * guess is made: a wrong table would ask the wrong permissions.
 */
final class ImportTargetResolver
{
    /**
     * The model of each importer already looked up, by class and key, since one class may serve more entities; false
     * when it has no usable one.
     *
     * @var array<string, class-string<Model>|false>
     */
    private array $known = [];

    /**
     * An empty instance of the model, or null when it cannot be known.
     */
    public function modelOf(EntityImporterInterface $importer): ?Model
    {
        $model_class = $this->known[$importer::class . '|' . $importer->key()] ??= $this->modelClassOf($importer);

        return $model_class === false ? null : new $model_class;
    }

    /**
     * @return class-string<Model>|false
     */
    private function modelClassOf(EntityImporterInterface $importer): string|false
    {
        $model_class = $importer instanceof ModelAwareEntityImporterInterface ? $importer->targetModel() : $this->modelByName($importer);

        if (is_subclass_of($model_class, Model::class) && new ReflectionClass($model_class)->isInstantiable()) {
            return $model_class;
        }

        Log::warning('The import entity names no usable model: only a superadmin may import it. Its importer opens it to who holds the permissions by implementing ' . ModelAwareEntityImporterInterface::class . ' with the class of the model it writes.', [
            'entity_key' => $importer->key(),
            'importer' => $importer::class,
            'model' => $model_class,
        ]);

        return false;
    }

    /**
     * The model the name of the importer points at, which may not exist; empty when the names do not agree.
     */
    private function modelByName(EntityImporterInterface $importer): string
    {
        $entity = Str::studly(Str::afterLast($importer->key(), '.'));
        $suffix = '\\Import\\' . $entity . 'Importer';

        return str_ends_with($importer::class, $suffix)
            ? Str::beforeLast($importer::class, $suffix) . '\\Models\\' . $entity
            : '';
    }
}
