<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Str;
use Laraplate\Core\Support\Db2Drivers;

/**
 * Fills the usernames of a users table from the names, never from the emails: a username is public, and one built
 * from an email would publish it.
 *
 * Rows with a null username are processed by ascending id, soft-deleted rows included. The base is the slug of the
 * name, or `user-{id}` when the name is null, slugs to nothing or contains `@`. Taken names are compared lowercase:
 * a taken base gets `-{id}`, and a result still taken gets `-{id}` again until it is free. The base is cut so that it
 * and its suffixes fit the 255 characters of the column.
 *
 * The taken names are read once per run into a lowercase set, and every name given is added to it, so a run costs one
 * read of the column plus one update per row. The set holds one short string per user, which stays small next to the
 * memory a migration has for any users table Laraplate is installed into. Only portable query builder calls are used,
 * chunked by id, so the same code runs on every supported database. A run that stops halfway leaves the rows it
 * filled, and the next run fills the rest.
 *
 * complete() is the whole step Core's users migration takes: the table of an existing application already has rows,
 * so the column is added nullable, filled and only then made required and unique, on every supported database.
 */
final readonly class UsernameBackfill
{
    /**
     * The length of the `username` column: a slug and its suffixes are cut to fit it.
     */
    public const int MAX_LENGTH = 255;

    private const string COLUMN_COMMENT = 'The username of the user';

    public function __construct(private Connection $connection) {}

    /**
     * Gives the table a required, unique username and returns the rows filled.
     *
     * An empty table without the column takes it required and unique in one step, as a fresh install always has. A
     * table with rows gets it nullable, filled, then made required through {@see makeRequired()}, on every engine
     * Db2 included, and the unique index `{table}_username_UN` is added when it is absent. Every step checks what is
     * done already, so a run that stopped after the column was added completes on the next one.
     */
    public function complete(string $table, int $chunk = 500): int
    {
        $schema = $this->connection->getSchemaBuilder();
        $index = $table . '_username_UN';

        if (! $schema->hasColumn($table, 'username') && ! $this->connection->table($table)->exists()) {
            $schema->table($table, static function (Blueprint $blueprint) use ($index): void {
                $blueprint->string('username')->unique($index)->nullable(false)->comment(self::COLUMN_COMMENT);
            });

            return 0;
        }

        if (! $schema->hasColumn($table, 'username')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->string('username')->nullable()->comment(self::COLUMN_COMMENT);
            });
        }

        $filled = $this->run($table, $chunk);

        $this->makeRequired($table);

        if (! $schema->hasIndex($table, $index, 'unique')) {
            $schema->table($table, static function (Blueprint $blueprint) use ($index): void {
                $blueprint->unique('username', $index);
            });
        }

        return $filled;
    }

    /**
     * Makes the filled username column required.
     *
     * Every engine but Db2 changes the column through the schema builder. The Db2 grammar of easi-power/laravel-db2
     * has no `compileChange()`, so on Db2 the column is altered with SQL, unless the catalog reports it required
     * already. On Db2 for LUW that alter leaves the table reorg-pending, which refuses the unique index added next and
     * most other access, so a REORG follows it. Db2 for i needs none.
     *
     * The REORG of `SYSPROC.ADMIN_CMD` commits the open unit of work before it starts. On Db2 for LUW the migration
     * that calls this is therefore not atomic: what it did before, the claims, the column and the backfill included,
     * is committed there, and a failure after it leaves those steps in place. Each step checks what is done already,
     * so a rerun completes the migration.
     */
    public function makeRequired(string $table): void
    {
        $this->changeNullability($table, false);
    }

    /**
     * Makes the username column nullable again: the rollback of a column of the application that was nullable before
     * {@see makeRequired()}. Db2 drops the NOT NULL with SQL, followed by a REORG on Db2 for LUW, as makeRequired()
     * sets it.
     */
    public function makeNullable(string $table): void
    {
        $this->changeNullability($table, true);
    }

    /**
     * What a run would do, without writing: the rows it would fill and how many of them would need an id suffix. On
     * a table without the column, as before the migration, every row counts and no name is taken.
     *
     * @return array{rows: int, suffixed: int}
     */
    public function plan(string $table): array
    {
        $rows = 0;
        $suffixed = 0;

        $this->walk($table, 500, function (int $id, string $username, ?string $base) use (&$rows, &$suffixed): void {
            $rows++;

            if ($username !== ($base ?? 'user-' . $id)) {
                $suffixed++;
            }
        });

        return ['rows' => $rows, 'suffixed' => $suffixed];
    }

    /**
     * Fills every null username of the table and returns the number of rows filled.
     */
    public function run(string $table, int $chunk = 500): int
    {
        $filled = 0;

        $this->walk($table, $chunk, function (int $id, string $username) use ($table, &$filled): void {
            $filled += $this->connection->table($table)->where('id', $id)->whereNull('username')->update(['username' => $username]);
        });

        return $filled;
    }

    /**
     * The username of one row: the slug of its name, `user-{id}` when the name cannot give one, suffixed with
     * `-{id}` for as long as `$isTaken` says the lowercase result is taken.
     *
     * @param  Closure(string): bool  $isTaken
     */
    public function candidate(?string $name, int $id, Closure $isTaken): string
    {
        $base = $this->baseOf($name) ?? 'user-' . $id;
        $suffix = '';
        $candidate = $base;

        while ($isTaken(mb_strtolower($candidate))) {
            $suffix .= '-' . $id;
            $candidate = self::fitted($base, self::MAX_LENGTH - mb_strlen($suffix)) . $suffix;
        }

        return $candidate;
    }

    /**
     * Whether no row of the table, soft-deleted ones included, holds the username. It compares as the unique index
     * `{table}_username_UN` does on the engine, so a free username can be inserted.
     */
    public function isFree(string $table, string $username): bool
    {
        return ! $this->connection->table($table)->where('username', $username)->exists();
    }

    /**
     * The slug of a name, or null when the name is null, slugs to nothing or contains `@` and may be an email.
     */
    public function baseOf(?string $name): ?string
    {
        if ($name === null || str_contains($name, '@')) {
            return null;
        }

        $slug = self::fitted(Str::slug($name), self::MAX_LENGTH);

        return $slug === '' ? null : $slug;
    }

    /**
     * A slug cut to a length, without the separator a cut can leave at its end.
     */
    private static function fitted(string $slug, int $length): string
    {
        return $length >= mb_strlen($slug) ? $slug : mb_rtrim(mb_substr($slug, 0, max(0, $length)), '-');
    }

    private function changeNullability(string $table, bool $nullable): void
    {
        if (! Db2Drivers::is($this->connection->getDriverName())) {
            $this->connection->getSchemaBuilder()->table($table, static function (Blueprint $blueprint) use ($nullable): void {
                $blueprint->string('username')->nullable($nullable)->comment(self::COLUMN_COMMENT)->change();
            });

            return;
        }

        if ($nullable === $this->nullability($table)) {
            return;
        }

        foreach ($this->db2NullabilityStatements($table, $nullable) as $statement) {
            $this->connection->statement($statement);
        }
    }

    /**
     * The SQL that sets or drops the NOT NULL of the username of a Db2 table, and on Db2 for LUW the REORG it calls
     * for. The table is quoted as the connection's grammar quotes it, prefix included, and qualified with the schema
     * of the connection when it has one, which REORG reads as text.
     *
     * @return list<string>
     */
    private function db2NullabilityStatements(string $table, bool $nullable): array
    {
        $grammar = $this->connection->getQueryGrammar();
        $schema = $this->connection->getConfig('schema');
        $qualified = $grammar->wrapTable(is_string($schema) && $schema !== '' ? mb_strtoupper($schema) . '.' . $table : $table);
        $statements = [sprintf('ALTER TABLE %s ALTER COLUMN %s %s NOT NULL', $qualified, $grammar->wrap('username'), $nullable ? 'DROP' : 'SET')];

        if (Db2Drivers::isLuw($this->connection->getDriverName())) {
            $statements[] = sprintf("CALL SYSPROC.ADMIN_CMD('REORG TABLE %s')", str_replace("'", "''", $qualified));
        }

        return $statements;
    }

    /**
     * Whether the username column of the table accepts null, or null when the catalog does not report the column.
     */
    private function nullability(string $table): ?bool
    {
        foreach ($this->connection->getSchemaBuilder()->getColumns($table) as $column) {
            if (mb_strtolower($column['name']) === 'username') {
                return $column['nullable'];
            }
        }

        return null;
    }

    /**
     * Walks the rows with a null username by ascending id and hands each one its username, the taken set growing
     * with every name given.
     *
     * @param  Closure(int, string, ?string): void  $visit
     */
    private function walk(string $table, int $chunk, Closure $visit): void
    {
        /** @var array<string, true> $taken */
        $taken = [];
        // Before the migration adds the column, every row is to fill and no name is taken yet.
        $has_column = $this->connection->getSchemaBuilder()->hasColumn($table, 'username');

        if ($has_column) {
            foreach ($this->connection->table($table)->select(['id', 'username'])->whereNotNull('username')->lazyById($chunk, 'id')->pluck('username') as $username) {
                if (is_string($username)) {
                    $taken[mb_strtolower($username)] = true;
                }
            }
        }

        $is_taken = static function (string $lowercase) use (&$taken): bool {
            return isset($taken[$lowercase]);
        };

        $this->connection->table($table)
            ->when($has_column, static fn (Builder $query): Builder => $query->whereNull('username'))
            ->select(['id', 'name'])
            ->chunkById($chunk, function (iterable $rows) use ($visit, $is_taken, &$taken): void {
                foreach ($rows as $row) {
                    /** @var object{id: int|string, name: ?string} $row */
                    $id = (int) $row->id;
                    $name = $row->name === null ? null : (string) $row->name;
                    $username = $this->candidate($name, $id, $is_taken);
                    $taken[mb_strtolower($username)] = true;

                    $visit($id, $username, $this->baseOf($name));
                }
            }, 'id');
    }
}
