<?php

declare(strict_types=1);

use Laraplate\Core\Tests\Stubs\Database\Db2PretendConnection;

/*
| Every Core migration has to compile on both Db2 variants: the Db2 grammar has no column change (`->change()` throws
| "This database driver does not support modifying columns"), so a schema change goes into the create migration.
*/
it('compiles every Core migration on Db2', function (string $driver): void {
    $files = glob(base_path('Modules/Core/database/migrations/*.php')) ?: [];
    sort($files);
    $failures = [];

    foreach ($files as $file) {
        try {
            Db2PretendConnection::capture(static function () use ($file): void {
                $migration = require $file;
                $migration->up();
            }, $driver);
        } catch (Throwable $throwable) {
            $failures[basename($file)] = $throwable->getMessage();
        }
    }

    expect($files)->not->toBeEmpty()
        ->and($failures)->toBe([]);
})->with(['db2_ibmi_odbc', 'db2_expressc_odbc']);
