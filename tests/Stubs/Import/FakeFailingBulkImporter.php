<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Import;

use Illuminate\Support\Facades\DB;
use Laraplate\Core\Import\Contracts\BulkImporterInterface;
use Laraplate\Core\Import\Enums\ImportFailureStage;
use Laraplate\Core\Import\Exceptions\RowImportException;
use Laraplate\Core\Import\Support\ImportFailureClassifier;
use Laraplate\Core\Import\Support\ImportFailureReport;
use LogicException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Imports `records` rows and fails the ones listed in `failing` (comma separated
 * row numbers) with the same row error, or with an error of their own when
 * `distinct=1`. The row listed in `systemic` raises an error the classifier treats
 * as systemic. Every outcome goes to the run's failure report.
 */
final class FakeFailingBulkImporter implements BulkImporterInterface
{
    public function __construct(
        private readonly ImportFailureReport $report,
        private readonly ImportFailureClassifier $classifier,
        public readonly string $records = '0',
        public readonly string $failing = '',
        public readonly string $distinct = '0',
        public readonly string $systemic = '',
        public readonly bool $dryRun = false,
        public readonly ?int $limit = null,
    ) {}

    public function import(?OutputInterface $output = null): int
    {
        $failing = array_map(intval(...), array_filter(explode(',', $this->failing), static fn (string $value): bool => $value !== ''));
        $imported = 0;

        for ($row = 1; $row <= (int) $this->records; $row++) {
            try {
                if ($this->systemic === (string) $row) {
                    throw new LogicException('Importer misconfigured');
                }

                if (in_array($row, $failing, true)) {
                    // Digits are folded in a signature, so a distinct error differs in its letters.
                    $message = $this->distinct === '1' ? str_repeat('a', $row) . ' is broken' : 'Row is broken';

                    throw RowImportException::withErrors(['_' => [$message]]);
                }

                DB::table(FakeBulkImporter::TABLE)->insert(['name' => "record-{$row}"]);
                $this->report->created();
                $imported++;
            } catch (RowImportException|LogicException $exception) {
                $this->report->add($this->classifier->failure('rows', (string) $row, ImportFailureStage::Save, $exception), $exception);
            }
        }

        return $imported;
    }
}
