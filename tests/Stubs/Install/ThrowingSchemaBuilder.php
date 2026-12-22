<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Override;
use Throwable;

/**
 * A schema builder whose first question, whether a table exists, throws the given error: the preflight sees what
 * a failing database, or a failing inspection, would make it see.
 */
final class ThrowingSchemaBuilder extends Builder
{
    public function __construct(Connection $connection, private readonly Throwable $error)
    {
        parent::__construct($connection);
    }

    /**
     * @param  string  $table
     *
     * @throws Throwable
     */
    #[Override]
    public function hasTable($table): bool
    {
        throw $this->error;
    }
}
