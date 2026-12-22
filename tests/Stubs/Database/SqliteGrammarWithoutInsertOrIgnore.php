<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Override;
use RuntimeException;

/**
 * SQLite's query grammar without insert-or-ignore, as Laravel's SQL Server grammar and easi-power's Db2 grammar are:
 * the message is the one the framework's base grammar throws.
 */
final class SqliteGrammarWithoutInsertOrIgnore extends SQLiteGrammar
{
    /**
     * @param  array<int|string, mixed>  $values
     */
    #[Override]
    public function compileInsertOrIgnore(Builder $query, array $values): string
    {
        throw new RuntimeException('This database engine does not support inserting while ignoring errors.');
    }
}
