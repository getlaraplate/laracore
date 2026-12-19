<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Support\Db2Drivers;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $connection = app('db')->connection();
        $schema = $connection->getSchemaBuilder();
        $places_table = CoreTables::Places->value;
        $schema->create($places_table, function (Blueprint $table) use ($connection, $places_table): void {
            $table->id();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('province')->nullable();
            $table->string('country')->nullable();
            $table->string('postcode')->nullable();
            $table->string('zone')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            $driver = Db2Drivers::family($connection->getDriverName());

            if ($driver === 'pgsql') {
                // Create PostGIS extension first
                $connection->unprepared('CREATE EXTENSION IF NOT EXISTS postgis;');
                $table->geometry('geolocation', 'point', 4326)->nullable()->spatialIndex()->comment('The geolocation of the location');
            } elseif (in_array($driver, ['mysql', 'mariadb', 'sqlite'], true)) {
                // Campo opzionale, nessun spatial index per evitare NOT NULL forzato
                $table->geometry('geolocation')->nullable()->comment('The geolocation of the location');
            } elseif ($driver === Db2Drivers::FAMILY) {
                // No spatial column on Db2: latitude and longitude hold the point, as SQLite does for spatial reads.
                // Nothing writes `geolocation` on this driver (see HasPlace and Place), so there is no column to create.
            }
            // Oracle has no geolocation column: see addOracleSpatialIndex().

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: true,
                connection: $connection,
            );

            $table->index('city', "{$places_table}_city_IDX");
            $table->index('province', "{$places_table}_province_IDX");
        });

        if ($connection->getDriverName() === 'oracle') {
            $this->addOracleSpatialIndex($connection, $places_table);
        }

        MigrateUtils::fuzzyIndex($places_table, 'address', connection: $connection);
        MigrateUtils::fuzzyIndex($places_table, 'city', connection: $connection);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $connection = app('db')->connection();
        $places_table = CoreTables::Places->value;
        $connection->getSchemaBuilder()->dropIfExists($places_table);

        if ($connection->getDriverName() === 'oracle') {
            $connection->statement('DELETE FROM user_sdo_geom_metadata WHERE table_name = ?', [$this->oracleName($connection, $places_table)]);
            $connection->unprepared(sprintf(
                "BEGIN EXECUTE IMMEDIATE 'DROP FUNCTION %s'; EXCEPTION WHEN OTHERS THEN IF SQLCODE != -4043 THEN RAISE; END IF; END;",
                str_replace("'", "''", $connection->getQueryGrammar()->wrap($this->oracleName($connection, "{$places_table}_point"))),
            ));
        }
    }

    /**
     * Indexes the point of each place on Oracle without a geometry column.
     *
     * PHP's OCI8 cannot fetch an object type (ORA-00932), so an SDO_GEOMETRY column would break every
     * `SELECT *` on the table, and Oracle refuses to make such a column INVISIBLE (ORA-54041). The point
     * is therefore built from `longitude`/`latitude` by a deterministic function, and the spatial index is
     * on that function: `SDO_WITHIN_DISTANCE(core_places_point(longitude, latitude), ...)` uses it. The
     * application reads and writes the decimals only; {@see Laraplate\Core\Models\Concerns\HasPlace} rebuilds the point.
     */
    private function addOracleSpatialIndex(Connection $connection, string $placesTable): void
    {
        $grammar = $connection->getQueryGrammar();
        $function = $this->oracleName($connection, "{$placesTable}_point");
        $wrapped_function = $grammar->wrap($function);
        $owner = (string) $connection->scalar('SELECT USER FROM DUAL');

        $connection->unprepared("CREATE OR REPLACE FUNCTION {$wrapped_function}(p_longitude NUMBER, p_latitude NUMBER)
            RETURN MDSYS.SDO_GEOMETRY DETERMINISTIC PARALLEL_ENABLE IS
            BEGIN
                IF p_longitude IS NULL OR p_latitude IS NULL THEN
                    RETURN NULL;
                END IF;

                RETURN MDSYS.SDO_GEOMETRY(2001, 4326, MDSYS.SDO_POINT_TYPE(p_longitude, p_latitude, NULL), NULL, NULL);
            END;");

        $metadata = [$this->oracleName($connection, $placesTable), "{$owner}.{$function}(LONGITUDE,LATITUDE)"];
        $connection->statement('DELETE FROM user_sdo_geom_metadata WHERE table_name = ? AND column_name = ?', $metadata);
        $connection->statement(
            "INSERT INTO user_sdo_geom_metadata (table_name, column_name, diminfo, srid)
                VALUES (?, ?, MDSYS.SDO_DIM_ARRAY(
                    MDSYS.SDO_DIM_ELEMENT('LONG', -180, 180, 0.05),
                    MDSYS.SDO_DIM_ELEMENT('LAT', -90, 90, 0.05)
                ), 4326)",
            $metadata,
        );

        $connection->statement(sprintf(
            'CREATE INDEX %s ON %s (%s(%s, %s)) INDEXTYPE IS MDSYS.SPATIAL_INDEX_V2',
            $grammar->wrap("{$placesTable}_geolocation_spx"),
            $grammar->wrapTable($placesTable),
            $wrapped_function,
            $grammar->wrap('longitude'),
            $grammar->wrap('latitude'),
        ));
    }

    /**
     * An object name as Oracle stores it: the grammar quotes identifiers upper-cased, with the connection prefix.
     */
    private function oracleName(Connection $connection, string $name): string
    {
        return mb_strtoupper($connection->getTablePrefix() . $name);
    }
};
