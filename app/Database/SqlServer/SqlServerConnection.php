<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\SqlServer;

use Illuminate\Database\Schema\Grammars\SqlServerGrammar;
use Illuminate\Database\SqlServerConnection as BaseSqlServerConnection;
use Override;

/**
 * The SQL Server connection with the schema grammar Laraplate's migrations need.
 */
final class SqlServerConnection extends BaseSqlServerConnection
{
    #[Override]
    protected function getDefaultSchemaGrammar(): SqlServerGrammar
    {
        return new SqlServerSchemaGrammar($this);
    }
}
