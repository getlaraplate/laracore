<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Import;

use Illuminate\Support\Facades\DB;
use Laraplate\Core\Import\Contracts\BulkImporterInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class FakeBulkImporter implements BulkImporterInterface
{
    public const string TABLE = 'core_fake_import_rows';

    /**
     * @var array<string, mixed>
     */
    public static array $arguments = [];

    public function __construct(
        public readonly string $records = '0',
        public readonly bool $dryRun = false,
        public readonly ?int $limit = null,
    ) {}

    public function import(?OutputInterface $output = null): int
    {
        self::$arguments = [
            'records' => $this->records,
            'dryRun' => $this->dryRun,
            'limit' => $this->limit,
        ];

        $records = max(0, (int) $this->records);

        if ($this->limit !== null && $this->limit > 0) {
            $records = min($records, $this->limit);
        }

        for ($index = 0; $index < $records; $index++) {
            DB::table(self::TABLE)->insert(['name' => "record-{$index}"]);
        }

        return $records;
    }
}
