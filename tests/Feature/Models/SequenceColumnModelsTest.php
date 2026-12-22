<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasSequenceColumn;

/*
 * yajra/laravel-oci8 takes `$model->sequence` as the name of the sequence a new key comes from, so a model whose table
 * has a `sequence` column fails every insert on Oracle unless it uses HasSequenceColumn. This reads the tables of
 * every model the modules declare, on the migrated test database.
 */

it('gives every model whose table has a sequence column the insert that Oracle accepts', function (): void {
    $with_column = [];

    foreach (models(false) as $class) {
        $reflection = new ReflectionClass($class);

        if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Model::class)) {
            continue;
        }

        /** @var Model $model */
        $model = $reflection->newInstanceWithoutConstructor();
        $schema = $model->getConnection()->getSchemaBuilder();
        $table = $model->getTable();

        if ($schema->hasTable($table) && $schema->hasColumn($table, 'sequence')) {
            $with_column[$class] = in_array(HasSequenceColumn::class, class_uses_recursive($class), true);
        }
    }

    expect($with_column)->not->toBeEmpty()
        ->and(array_keys(array_filter($with_column, static fn (bool $uses): bool => ! $uses)))->toBe([]);
});
