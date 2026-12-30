<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\SqlServer;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SqlServerGrammar;
use Illuminate\Support\Fluent;
use LogicException;

/**
 * A cascading foreign key SQL Server refuses (error 1785), emulated with a disabled key and two triggers.
 *
 * - The key is created `no action` and then disabled (`nocheck`): it stays in the catalog, and nothing checks it.
 * - An `after delete` trigger on the parent deletes the children (`cascade`) or nulls their key columns (`set null`),
 *   joining the child to `deleted`. What its statements raise is rethrown with {@see self::ERROR_NUMBER}.
 * - An `after insert, update` trigger on the child refuses a row whose key columns are all set and that has no parent row.
 *
 * Both triggers read with `readcommittedlock`, so that under `read_committed_snapshot` they take shared locks instead of
 * reading row versions: a child insert and a parent delete that run at the same time then wait for each other, as
 * they do on a real key, rather than both committing.
 *
 * Only delete actions are emulated: no key uses a cascading `on update`.
 */
final class ForeignKeyEmulation
{
    /**
     * Error number of everything that leaves an emulation trigger, so the connection can recognise it.
     */
    public const int ERROR_NUMBER = 50547;

    private const int MAX_NAME_LENGTH = 128;

    private const int SUFFIX_LENGTH = 3;

    /**
     * The names of the two triggers of a key: `delete` on the parent, `check` on the child.
     *
     * A name over 128 characters is cut and given `_` plus the first 8 hex characters of `sha1(strtoupper($foreign_key))`.
     *
     * @return array{delete: string, check: string}
     */
    public static function triggerNames(string $foreign_key): array
    {
        $base = $foreign_key;

        if (mb_strlen($base) + self::SUFFIX_LENGTH > self::MAX_NAME_LENGTH) {
            $base = mb_substr($base, 0, self::MAX_NAME_LENGTH - self::SUFFIX_LENGTH - 9) . '_' . mb_substr(sha1(mb_strtoupper($foreign_key)), 0, 8);
        }

        return [
            'delete' => $base . '_ad',
            'check' => $base . '_ck',
        ];
    }

    /**
     * The statements that create an emulated key: the key itself, its disabling and the two triggers.
     *
     * @param  Fluent<string, mixed>  $command  The key as declared; it is read, never changed.
     * @param  string  $action  `cascade` or `set null`.
     * @param  string  $key_sql  The key compiled `no action`, which the caller produces.
     * @return list<string>
     */
    public static function statements(SqlServerGrammar $grammar, Blueprint $blueprint, Fluent $command, string $action, string $key_sql): array
    {
        if (! in_array($action, ['cascade', 'set null'], true)) {
            throw new LogicException(sprintf('The foreign key %s cannot be emulated for the action "%s".', self::keyName($command), $action));
        }

        $key = self::keyName($command);

        $columns = self::strings($command->get('columns'));
        $references = self::strings($command->get('references'));
        $on = $command->get('on');
        $parent_table = is_string($on) ? $on : '';

        $child = $grammar->wrapTable($blueprint);
        $parent = $grammar->wrapTable($parent_table);
        $names = self::triggerNames($key);

        $joined = implode(' and ', array_map(
            static fn (string $column, string $reference): string => $child . '.' . $grammar->wrap($column) . ' = deleted.' . $grammar->wrap($reference),
            $columns,
            $references,
        ));

        $effect = $action === 'cascade'
            ? sprintf('delete %s from %s with (readcommittedlock) inner join deleted on %s', $child, $child, $joined)
            : sprintf(
                'update %s set %s from %s with (readcommittedlock) inner join deleted on %s',
                $child,
                implode(', ', array_map(static fn (string $column): string => $grammar->wrap($column) . ' = null', $columns)),
                $child,
                $joined,
            );

        $delete_trigger = sprintf(
            'create trigger %s on %s after delete as begin set nocount on; begin try %s; end try begin catch declare @message nvarchar(2048) = error_message(); throw %d, @message, 1; end catch end',
            $grammar->wrap($names['delete']),
            $parent,
            $effect,
            self::ERROR_NUMBER,
        );

        $changed = implode(' or ', array_map(static fn (string $column): string => 'update(' . $grammar->wrap($column) . ')', $columns));
        $all_set = implode(' and ', array_map(static fn (string $column): string => 'inserted.' . $grammar->wrap($column) . ' is not null', $columns));
        $matches = implode(' and ', array_map(
            static fn (string $column, string $reference): string => $parent . '.' . $grammar->wrap($reference) . ' = inserted.' . $grammar->wrap($column),
            $columns,
            $references,
        ));
        $message = str_replace("'", "''", sprintf(
            'Foreign key %s: a row of %s has no parent row in %s.',
            $key,
            $blueprint->getTable(),
            $parent_table,
        ));

        $check_trigger = sprintf(
            'create trigger %s on %s after insert, update as begin set nocount on; if (%s) and exists (select 1 from inserted where %s and not exists (select 1 from %s with (readcommittedlock) where %s)) throw %d, \'%s\', 1; end',
            $grammar->wrap($names['check']),
            $child,
            $changed,
            $all_set,
            $parent,
            $matches,
            self::ERROR_NUMBER,
            $message,
        );

        return [
            $key_sql,
            sprintf('alter table %s nocheck constraint %s', $child, $grammar->wrap($key)),
            $delete_trigger,
            $check_trigger,
        ];
    }

    /**
     * @param  Fluent<string, mixed>  $command
     */
    private static function keyName(Fluent $command): string
    {
        $index = $command->get('index');

        return is_string($index) ? $index : '';
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];

        return array_values(array_filter($values, is_string(...)));
    }
}
