<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

namespace Laraplate\Core\Tests\Stubs\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Support\LegacyModuleNamespace;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

/**
 * Stored class names for the tests of the rewriter and of the data migrations that use it.
 *
 * Every Laraplate module but Shop is installed under the new root. Shop is an application module of the same name
 * still under the old root, so its names are not Laraplate's to rewrite.
 *
 * A data migration rewrites through the default connection, so open() points the default at a scratch sqlite
 * database holding only the tables and columns a migration names, and close() points it back.
 */
final class StoredClassNamesFixture
{
    /**
     * Values that are not Laraplate class names, or that must not be rewritten in place.
     *
     * @var list<string>
     */
    public const array FOREIGN_VALUES = [
        'App\\Models\\User',
        'Modules\\Shop\\Models\\Order',
        'Modules\\Blog\\Models\\Post',
        'purchase-order',
        'O:24:"Modules\\Core\\Models\\User":0:{}',
    ];

    private const string CONNECTION_NAME = 'stored_class_names_scratch';

    private function __construct(
        public readonly Connection $connection,
        private readonly string $previous_default,
    ) {}

    /**
     * The namespace map with every Laraplate module under the new root, except Shop.
     */
    public static function namespace(): LegacyModuleNamespace
    {
        $roots = [];

        foreach (LegacyModuleNamespace::NAMES as $name) {
            $roots[$name] = $name === 'Shop' ? 'Modules\\Shop' : 'Laraplate\\' . $name;
        }

        return new LegacyModuleNamespace(new FakeModuleNamespaceResolver($roots));
    }

    /**
     * Binds namespace() in the container, so the rewriter a migration resolves uses it.
     */
    public static function bindNamespace(): void
    {
        app()->instance(LegacyModuleNamespace::class, self::namespace());
    }

    /**
     * Makes a scratch sqlite database the default connection, with an `id` and the given nullable columns per table.
     *
     * @param  array<string, list<string>>  $string_columns  table => string columns
     * @param  array<string, list<string>>  $json_columns  table => JSON columns
     */
    public static function open(array $string_columns, array $json_columns = []): self
    {
        $previous_default = (string) config('database.default');

        config()->set('database.connections.' . self::CONNECTION_NAME, [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::purge(self::CONNECTION_NAME);
        config()->set('database.default', self::CONNECTION_NAME);

        $connection = DB::connection(self::CONNECTION_NAME);
        $schema = $connection->getSchemaBuilder();

        foreach (array_unique([...array_keys($string_columns), ...array_keys($json_columns)]) as $table_name) {
            $schema->create($table_name, static function (Blueprint $table) use ($table_name, $string_columns, $json_columns): void {
                $table->id();

                foreach ($string_columns[$table_name] ?? [] as $column) {
                    $table->string($column)->nullable();
                }

                foreach ($json_columns[$table_name] ?? [] as $column) {
                    $table->json($column)->nullable();
                }
            });
        }

        return new self($connection, $previous_default);
    }

    /**
     * Points the default connection back where it was and drops the scratch database.
     */
    public function close(): void
    {
        config()->set('database.default', $this->previous_default);
        DB::purge(self::CONNECTION_NAME);
    }

    /**
     * Writes one row per value into a column, the other columns of the row left null.
     *
     * @param  list<string>  $values
     */
    public function seed(string $table, string $column, array $values): void
    {
        foreach ($values as $value) {
            $this->connection->table($table)->insert([$column => $value]);
        }
    }

    /**
     * The non-null values of a column, in row order.
     *
     * @return list<string>
     */
    public function values(string $table, string $column): array
    {
        return array_values(array_map(
            static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
            $this->connection->table($table)->whereNotNull($column)->orderBy('id')->pluck($column)->all(),
        ));
    }
}
