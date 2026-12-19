<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laraplate\Core\Models\Place;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Yajra\Oci8\Oci8Connection;

/**
 * On Oracle the places table has no `geolocation` column: a spatial index on a function of the decimals
 * stands in for it, because OCI8 cannot fetch an SDO_GEOMETRY. These tests point the place at an Oracle
 * connection that is never opened and run the `saving` listeners without a write.
 */
beforeEach(function (): void {
    config()->set('database.connections.place-oracle', ['driver' => 'oracle', 'prefix' => '']);
    // yajra's resolver connects at once; a lazy PDO keeps the connection closed.
    DB::extend('place-oracle', static fn (array $config, string $name): Oci8Connection => new Oci8Connection(
        static fn (): never => throw new RuntimeException('The Oracle test connection is never opened.'),
        'unused',
        '',
        $config + ['name' => $name],
    ));
});

afterEach(function (): void {
    DB::purge('place-oracle');
});

/**
 * A place as read back from Oracle: decimals only.
 */
function storedOraclePlace(float $latitude, float $longitude): Place
{
    $place = (new Place)->setConnection('place-oracle');
    $place->setRawAttributes(['id' => 1, 'latitude' => $latitude, 'longitude' => $longitude], true);
    $place->exists = true;

    return $place;
}

function runOraclePlaceSaving(Place $place): void
{
    Place::getEventDispatcher()->until('eloquent.saving: ' . Place::class, $place);
}

it('moves a point set alone into the decimals and keeps it off the row', function (): void {
    $place = storedOraclePlace(1.0, 2.0);

    $place->geolocation = new Point(10.5, 20.25);
    runOraclePlaceSaving($place);

    expect($place->getAttributes())->not->toHaveKey('geolocation')
        ->and($place->latitude)->toBe(10.5)
        ->and($place->longitude)->toBe(20.25)
        ->and($place->getDirty())->toBe(['latitude' => 10.5, 'longitude' => 20.25]);
});

it('clears the decimals when the point is cleared', function (): void {
    $place = storedOraclePlace(1.0, 2.0);

    $place->geolocation = null;
    runOraclePlaceSaving($place);

    expect($place->getAttributes())->not->toHaveKey('geolocation')
        ->and($place->latitude)->toBeNull()
        ->and($place->longitude)->toBeNull();
});

it('lets changed decimals win over a point set with them', function (): void {
    $place = storedOraclePlace(1.0, 2.0);

    $place->latitude = 45.4642;
    $place->longitude = 9.19;
    $place->geolocation = new Point(10.5, 20.25);
    runOraclePlaceSaving($place);

    expect($place->getAttributes())->not->toHaveKey('geolocation')
        ->and($place->latitude)->toBe(45.4642)
        ->and($place->longitude)->toBe(9.19);
});

it('leaves a save that touches no coordinate alone', function (): void {
    $place = storedOraclePlace(1.0, 2.0);

    $place->city = 'Milano';
    runOraclePlaceSaving($place);

    expect($place->getDirty())->toBe(['city' => 'Milano']);
});
