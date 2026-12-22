<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseManager;

/**
 * eloquent-spatial's DatabaseServiceProvider subclass rebinds `db`; the Db2 drivers must survive that on the real
 * application. Core registers the Db2 provider only when pdo_odbc is loaded, and the host keeps it out of package
 * discovery, so the drivers exist only there: the Db2 workflow, which selects the `db2` group, loads it.
 */
it('keeps the Db2 drivers registered on the booted database manager', function (): void {
    /** @var DatabaseManager $manager */
    $manager = app('db');
    $extensions = (fn (): array => $this->extensions)->call($manager);

    expect($extensions)->toHaveKeys(['db2', 'vms_rms_gateway']);
})->skip(! extension_loaded('pdo_odbc'), 'Core registers the Db2 provider only when pdo_odbc is loaded.')->group('db2');
