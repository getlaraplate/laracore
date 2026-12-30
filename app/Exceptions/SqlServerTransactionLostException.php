<?php

declare(strict_types=1);

namespace Laraplate\Core\Exceptions;

use RuntimeException;

/**
 * Thrown when a statement or a commit reaches a SQL Server transaction an emulation trigger already rolled back.
 *
 * SQL Server aborts the whole transaction when a trigger raises an error, savepoints included, and pdo_sqlsrv then
 * opens a new one without telling the caller. Everything the transaction did before the error is gone, so carrying
 * on would commit a fraction of the work as if it were all of it.
 */
final class SqlServerTransactionLostException extends RuntimeException
{
    public static function afterEmulationTrigger(): self
    {
        return new self('SQL Server rolled the transaction back after an error in a foreign key emulation trigger; roll back and start again.');
    }
}
