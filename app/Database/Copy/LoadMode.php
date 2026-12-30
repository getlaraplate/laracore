<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Copy;

use Illuminate\Database\Connection;
use Throwable;

/**
 * Puts the target in the state a dump is restored in: foreign keys and triggers off while rows are loaded.
 *
 * Triggers matter as much as keys. Laraplate derives rows with triggers (a preset gets its version rows, a
 * closure table its paths), and the copy brings the derived rows along, so a trigger left on would insert them twice.
 */
final class LoadMode
{
    private const array FAMILIES = ['mysql', 'mariadb', 'pgsql', 'sqlite', 'oracle', 'sqlsrv'];

    /**
     * The `CREATE TRIGGER` statements taken off a MySQL target for the load, to run again at the end.
     *
     * @var list<string>
     */
    private array $dropped_triggers = [];

    /**
     * The SQL Server statements that switch back on what was switched off for the load.
     *
     * @var list<string>
     */
    private array $enable_statements = [];

    public function __construct(private readonly Connection $target, private readonly string $family) {}

    /**
     * Whether the family has a way to load with constraints off, so that order and cycles stop mattering.
     */
    public static function supports(string $family): bool
    {
        return in_array($family, self::FAMILIES, true);
    }

    public function begin(): void
    {
        match ($this->family) {
            // The replica role also silences the user triggers; the schema builder's switch only defers the keys.
            'pgsql' => $this->target->statement('set session_replication_role = replica'),
            'oracle' => $this->oracle('DISABLE'),
            'mysql', 'mariadb' => $this->beginMysql(),
            'sqlsrv' => $this->beginSqlServer(),
            default => $this->target->getSchemaBuilder()->disableForeignKeyConstraints(),
        };
    }

    /**
     * @return list<string> What could not be put back: a constraint that the copied rows violate.
     */
    public function end(): array
    {
        return match ($this->family) {
            'pgsql' => $this->restorePostgres(),
            'oracle' => $this->oracle('ENABLE'),
            'mysql', 'mariadb' => $this->endMysql(),
            'sqlsrv' => $this->endSqlServer(),
            default => $this->restoreSchemaBuilder(),
        };
    }

    /**
     * MySQL has no switch for triggers, so they are dropped for the load, their definitions kept, and created again.
     */
    private function beginMysql(): void
    {
        $this->dropped_triggers = [];

        foreach ($this->target->select('select trigger_name from information_schema.triggers where trigger_schema = database()') as $row) {
            $name = array_change_key_case((array) $row)['trigger_name'] ?? null;

            if (! is_string($name)) {
                continue;
            }

            $quoted = $this->target->getQueryGrammar()->wrap($name);
            $definition = array_change_key_case((array) $this->target->selectOne("show create trigger {$quoted}"))['sql original statement'] ?? null;

            // A trigger whose definition cannot be read is left alone: dropping it would lose it.
            if (! is_string($definition)) {
                continue;
            }

            $this->dropped_triggers[] = $definition;
            $this->target->statement("drop trigger {$quoted}");
        }

        $this->target->getSchemaBuilder()->disableForeignKeyConstraints();
    }

    /**
     * @return list<string> The triggers that could not be created again, with the database message.
     */
    private function endMysql(): array
    {
        $this->target->getSchemaBuilder()->enableForeignKeyConstraints();
        $failures = [];

        foreach ($this->dropped_triggers as $statement) {
            try {
                $this->target->getPdo()->exec($statement);
            } catch (Throwable $e) {
                $failures[] = 'trigger not restored: ' . ($e->getPrevious() ?? $e)->getMessage();
            }
        }

        $this->dropped_triggers = [];

        return $failures;
    }

    /**
     * Switches off the foreign keys and triggers that are on, and keeps the statements that switch those back on:
     * one that was already off before the copy stays off.
     */
    private function beginSqlServer(): void
    {
        $this->enable_statements = [];

        $foreign_keys = <<<'SQL'
            select quotename(schema_name(t.schema_id)) + '.' + quotename(t.name) as table_name, quotename(f.name) as name
            from sys.foreign_keys f join sys.tables t on t.object_id = f.parent_object_id
            where f.is_disabled = 0
            SQL;

        foreach ($this->sqlServerObjects($foreign_keys) as [$table, $name]) {
            $this->target->statement("ALTER TABLE {$table} NOCHECK CONSTRAINT {$name}");
            // WITH CHECK validates the loaded rows, so the key is trusted again and a violation is reported.
            $this->enable_statements[] = "ALTER TABLE {$table} WITH CHECK CHECK CONSTRAINT {$name}";
        }

        $triggers = <<<'SQL'
            select quotename(schema_name(t.schema_id)) + '.' + quotename(t.name) as table_name, quotename(r.name) as name
            from sys.triggers r join sys.tables t on t.object_id = r.parent_id
            where r.is_disabled = 0
            SQL;

        foreach ($this->sqlServerObjects($triggers) as [$table, $name]) {
            $this->target->statement("DISABLE TRIGGER {$name} ON {$table}");
            $this->enable_statements[] = "ENABLE TRIGGER {$name} ON {$table}";
        }
    }

    /**
     * @return list<array{string, string}> The quoted table and object name of every row.
     */
    private function sqlServerObjects(string $query): array
    {
        $objects = [];

        foreach ($this->target->select($query) as $row) {
            $row = array_change_key_case((array) $row);
            $table = $row['table_name'] ?? null;
            $name = $row['name'] ?? null;

            if (is_string($table) && is_string($name)) {
                $objects[] = [$table, $name];
            }
        }

        return $objects;
    }

    /**
     * @return list<string> The statements that failed, with the database message.
     */
    private function endSqlServer(): array
    {
        $failures = [];

        foreach ($this->enable_statements as $statement) {
            try {
                $this->target->statement($statement);
            } catch (Throwable $e) {
                $failures[] = $statement . ': ' . ($e->getPrevious() ?? $e)->getMessage();
            }
        }

        $this->enable_statements = [];

        return $failures;
    }

    /**
     * @return list<string>
     */
    private function restorePostgres(): array
    {
        $this->target->statement('set session_replication_role = origin');

        return [];
    }

    /**
     * @return list<string>
     */
    private function restoreSchemaBuilder(): array
    {
        $this->target->getSchemaBuilder()->enableForeignKeyConstraints();

        return [];
    }

    /**
     * Switches every foreign key and every trigger of the schema, one statement each.
     *
     * @return list<string> The statements that failed when enabling, with the database message.
     */
    private function oracle(string $action): array
    {
        $failures = [];
        $statements = [];
        $filter = $action === 'DISABLE' ? "status = 'ENABLED'" : "status = 'DISABLED'";

        foreach ($this->target->select("select table_name, constraint_name from user_constraints where constraint_type = 'R' and {$filter}") as $row) {
            $row = array_change_key_case((array) $row);
            $statements[] = sprintf('ALTER TABLE "%s" %s CONSTRAINT "%s"', $row['table_name'], $action, $row['constraint_name']);
        }

        foreach ($this->target->select("select distinct table_name from user_triggers where {$filter}") as $row) {
            $row = array_change_key_case((array) $row);
            $statements[] = sprintf('ALTER TABLE "%s" %s ALL TRIGGERS', $row['table_name'], $action);
        }

        foreach ($statements as $statement) {
            try {
                $this->target->statement($statement);
            } catch (Throwable $e) {
                $failures[] = $statement . ': ' . ($e->getPrevious() ?? $e)->getMessage();
            }
        }

        return $action === 'ENABLE' ? $failures : [];
    }
}
