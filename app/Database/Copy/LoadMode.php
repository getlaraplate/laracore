<?php

declare(strict_types=1);

namespace Modules\Core\Database\Copy;

use Illuminate\Database\Connection;
use Throwable;

/**
 * Puts the target in the state a dump is restored in: foreign keys and triggers off while rows are loaded.
 *
 * Triggers matter as much as keys. Laraplate derives rows with triggers (a preset gets its version rows, a
 * closure table its paths), and the copy brings the derived rows along, so a trigger left on would insert them twice.
 */
final readonly class LoadMode
{
    private const array FAMILIES = ['mysql', 'mariadb', 'pgsql', 'sqlite', 'oracle'];

    public function __construct(private Connection $target, private string $family) {}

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
            default => $this->restoreSchemaBuilder(),
        };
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
