<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Import;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Laraplate\Core\Import\Contracts\BulkImporterInterface;
use Laraplate\Core\Import\Contracts\ConnectionAwareBulkImporterInterface;
use Symfony\Component\Console\Output\OutputInterface;

final readonly class FakeConnectionAwareBulkImporter implements BulkImporterInterface, ConnectionAwareBulkImporterInterface
{
    public function __construct(
        private ConnectionResolverInterface $database,
        private string $connectionName,
        private string $table,
    ) {}

    public function import(?OutputInterface $output = null): int
    {
        $this->importConnection()->table($this->table)->insert(['name' => 'connection-aware']);

        return 1;
    }

    public function importConnection(): ConnectionInterface
    {
        return $this->database->connection($this->connectionName);
    }
}
