<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Contracts;

use Illuminate\Database\ConnectionInterface;

interface ConnectionAwareBulkImporterInterface
{
    public function importConnection(): ConnectionInterface;
}
