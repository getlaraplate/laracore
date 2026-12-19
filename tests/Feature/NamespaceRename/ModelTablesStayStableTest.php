<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\File;

/**
 * Pins every model table name across the namespace rename. The key is read from the
 * namespace text (Modules\<Name>\ or Laraplate\<Name>\), so it is the same before and after.
 * Regenerate the fixture with NAMESPACE_RENAME_BASELINE=1.
 */
it('keeps the table name of every model', function (): void {
    $tables = [];

    foreach (models(false) as $class) {
        if ((new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        if (preg_match('/^(?:Modules|Laraplate)\\\\([^\\\\]+)\\\\(.+)$/', $class, $match) === 1) {
            $key = $match[1] . ':' . $match[2];
        } elseif (preg_match('/^App\\\\Models\\\\(.+)$/', $class, $match) === 1) {
            $key = 'App:' . $match[1];
        } else {
            $key = '?:' . $class;
        }

        /** @var Model $model */
        $model = new $class();
        $tables[$key] = $model->getTable();
    }

    ksort($tables);

    $fixture = __DIR__ . '/../../Fixtures/namespace-rename/model-tables.json';

    if (getenv('NAMESPACE_RENAME_BASELINE') === '1') {
        File::ensureDirectoryExists(dirname($fixture));
        file_put_contents($fixture, json_encode($tables, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    $expected = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);

    expect($tables)->toBe($expected);
});
