<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

use Illuminate\Database\Schema\Builder;

/**
 * The columns Core's users migration adds to the `users` table of an application, and which existing columns of the
 * same name it can keep.
 *
 * An application may already have some of them: the Laravel 13 starter kits add Fortify's two-factor columns. The
 * migration skips a column that exists with a compatible type; the install preflight refuses a table where one
 * exists with another type, before anything is written. A type is compared by family, as `Schema::getColumns()`
 * names it on each driver: a string, a long text, a date and time, a boolean, a big integer or JSON.
 */
final class UsersTableColumns
{
    /**
     * Each column the migration adds, with the family of its type. The soft delete, lock and validity columns are
     * left out: their own helper already skips the ones that exist.
     *
     * @var array<string, 'string'|'text'|'datetime'|'boolean'|'big_integer'|'json'>
     */
    public const array COLUMNS = [
        'lang' => 'string',
        'timezone' => 'string',
        'last_login_at' => 'datetime',
        'license_id' => 'big_integer',
        'two_factor_secret' => 'text',
        'two_factor_recovery_codes' => 'text',
        'two_factor_confirmed_at' => 'datetime',
        'is_first_login' => 'boolean',
        'preferences' => 'json',
        'is_service_account' => 'boolean',
        'social_id' => 'string',
        'social_service' => 'string',
        'social_token' => 'text',
        'social_refresh_token' => 'text',
        'social_token_secret' => 'text',
    ];

    /**
     * The type names of each family that hold what the migration would store.
     */
    private const array TYPE_NAMES = [
        'string' => ['varchar', 'char', 'nvarchar', 'nchar', 'varchar2', 'nvarchar2', 'character varying', 'character', 'bpchar', 'citext', 'text', 'tinytext', 'mediumtext', 'longtext', 'ntext', 'clob', 'nclob'],
        'text' => ['text', 'mediumtext', 'longtext', 'ntext', 'clob', 'nclob', 'citext'],
        'boolean' => ['bool', 'boolean', 'bit', 'tinyint', 'smallint', 'number'],
        'big_integer' => ['bigint', 'int8', 'integer', 'number'],
        'json' => ['json', 'jsonb', 'text', 'mediumtext', 'longtext', 'ntext', 'clob', 'nclob'],
    ];

    /**
     * Whether an existing column, a descriptor from `Schema::getColumns()`, holds what the migration would add as
     * the family: a date and time is any `datetime` or `timestamp` type, and a long text or JSON also an unbounded
     * `varchar`, as `varchar(max)` on SQL Server or `character varying` without a length on PostgreSQL.
     *
     * On oracle it also accepts what yajra/laravel-oci8 creates: `date` for a date and time, since an Oracle `DATE`
     * holds the time of day, and `char(1)` for a boolean. On the other drivers a `date` has no time and a `char` is
     * text, so they stay refused there.
     *
     * @param  'string'|'text'|'datetime'|'boolean'|'big_integer'|'json'  $family
     * @param  array{name?: string, type_name?: string, type?: string, collation?: string|null, nullable?: bool, default?: mixed, auto_increment?: bool, comment?: string|null, generation?: array{type: string, expression: string|null}|null, length?: int|null}  $column
     * @param  string  $driver  The driver of the connection the column was read on.
     */
    public static function compatible(string $family, array $column, string $driver = ''): bool
    {
        $typeName = mb_strtolower($column['type_name'] ?? '');
        $type = mb_strtolower($column['type'] ?? '');
        $oracle = $driver === 'oracle';

        if ($family === 'datetime') {
            return str_starts_with($typeName, 'datetime') || str_starts_with($typeName, 'timestamp') || $typeName === 'smalldatetime'
                || ($oracle && $typeName === 'date');
        }

        if (in_array($typeName, self::TYPE_NAMES[$family], true)) {
            return true;
        }

        if ($family === 'boolean' && $oracle && $typeName === 'char') {
            return ($column['length'] ?? null) === 1 || $type === 'char(1)';
        }

        $unbounded = in_array($typeName, ['varchar', 'nvarchar', 'character varying'], true) && (str_contains($type, '(max)') || ! str_contains($type, '('));

        return in_array($family, ['text', 'json'], true) && $unbounded;
    }

    /**
     * The columns the migration adds that the table already has, keyed by name, each with whether its type is
     * compatible.
     *
     * @return array<string, bool>
     */
    public static function existing(Builder $schema, string $table): array
    {
        $existing = [];
        $driver = $schema->getConnection()->getDriverName();

        foreach ($schema->getColumns($table) as $column) {
            $family = self::COLUMNS[$column['name']] ?? null;

            if ($family !== null) {
                $existing[$column['name']] = self::compatible($family, $column, $driver);
            }
        }

        return $existing;
    }

    /**
     * Why the migration cannot run on the table: one sentence for each column it would add that exists with a type
     * it cannot keep. An empty list means it can run.
     *
     * @return list<string>
     */
    public static function conflicts(Builder $schema, string $table): array
    {
        $types = [];

        foreach ($schema->getColumns($table) as $column) {
            $types[$column['name']] = $column['type'];
        }

        $conflicts = [];

        foreach (self::existing($schema, $table) as $name => $compatible) {
            if (! $compatible) {
                $conflicts[] = sprintf(
                    'The "%s.%s" column is "%s", and Laraplate adds it as %s. Change its type, or rename it, before you install.',
                    $table,
                    $name,
                    $types[$name] ?? '',
                    str_replace('_', ' ', self::COLUMNS[$name]),
                );
            }
        }

        return $conflicts;
    }
}
