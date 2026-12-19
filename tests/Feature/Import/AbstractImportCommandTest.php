<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Events\ModelRequiresIndexing;
use Laraplate\Core\Events\ModelsRequireIndexing;
use Laraplate\Core\Import\Support\BulkImportRunner;
use Laraplate\Core\Import\Support\ContainerBulkImporterResolver;
use Laraplate\Core\Tests\Stubs\Import\FakeBulkImporter;
use Laraplate\Core\Tests\Stubs\Import\FakeBulkImporterResolver;
use Laraplate\Core\Tests\Stubs\Import\FakeConnectionAwareBulkImporter;
use Laraplate\Core\Tests\Stubs\Import\FakeFailingBulkImporter;
use Laraplate\Core\Tests\Stubs\Import\FakeImportPluginDiscovery;
use Laraplate\Core\Tests\Stubs\Import\FakeSearchableBulkImporter;
use Laraplate\Core\Tests\Stubs\Import\TestImportCommand;
use Laraplate\Core\Tests\Stubs\Search\DeferredSearchableStubModel;
use Laraplate\Core\Tests\Stubs\Search\RecordingSearchEngineStub;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    Schema::create(FakeBulkImporter::TABLE, static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    FakeBulkImporter::$arguments = [];
});

afterEach(function (): void {
    Schema::dropIfExists(FakeBulkImporter::TABLE);
});

it('defines the shared module import command contract without a signature', function (): void {
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        new FakeBulkImporterResolver(app()),
        new FakeImportPluginDiscovery,
    );
    $definition = $command->getDefinition();

    expect($command->getName())->toBe('test:import')
        ->and($definition->getArguments())->toBe([])
        ->and(array_keys($definition->getOptions()))->toContain(
            'importer',
            'bootstrap',
            'arg',
            'dry-run',
            'limit',
            'no-search',
            'index-batch',
            'fail-fast',
            'max-same-error',
            'failure-report',
        )
        ->and($definition->getOption('arg')->isArray())->toBeTrue()
        ->and($definition->getOption('dry-run')->acceptValue())->toBeFalse()
        ->and($definition->getOption('dry-run')->getDescription())->toContain('importer-selected or default')
        ->and($definition->getOption('limit')->isValueOptional())->toBeTrue();
});

it('resolves importer constructor parameters and reports imported records', function (): void {
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        new FakeBulkImporterResolver(app()),
        new FakeImportPluginDiscovery,
    );
    [$status, $output] = runCoreImportCommand($command, [
        '--importer' => FakeBulkImporter::class,
        '--arg' => ['records=4', 'ignored', '=blank', 'records=3'],
        '--limit' => 2,
    ]);

    expect($status)->toBe(TestImportCommand::SUCCESS)
        ->and($output)->toContain('Imported 2 record(s).')
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(2)
        ->and(FakeBulkImporter::$arguments)->toBe([
            'records' => '3',
            'dryRun' => false,
            'limit' => 2,
        ]);
});

it('rolls back default connection writes in dry run', function (): void {
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        new FakeBulkImporterResolver(app()),
        new FakeImportPluginDiscovery,
    );
    [$status, $output] = runCoreImportCommand($command, [
        '--importer' => FakeBulkImporter::class,
        '--arg' => ['records=2'],
        '--dry-run' => true,
    ]);

    expect($status)->toBe(TestImportCommand::SUCCESS)
        ->and($output)->toContain('selected database transaction will be rolled back')
        ->and($output)->toContain('Search indexing disabled')
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(0)
        ->and(FakeBulkImporter::$arguments['dryRun'])->toBeTrue();
});

it('rolls back writes on the connection declared by the importer', function (): void {
    config([
        'database.connections.import_affinity' => [
            ...config('database.connections.sqlite'),
            'database' => ':memory:',
        ],
    ]);
    DB::purge('import_affinity');
    Schema::connection('import_affinity')->create(FakeBulkImporter::TABLE, static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });

    try {
        $command = new TestImportCommand(
            app(BulkImportRunner::class),
            new FakeBulkImporterResolver(app()),
            new FakeImportPluginDiscovery,
        );
        [$status] = runCoreImportCommand($command, [
            '--importer' => FakeConnectionAwareBulkImporter::class,
            '--arg' => [
                'connectionName=import_affinity',
                'table=' . FakeBulkImporter::TABLE,
            ],
            '--dry-run' => true,
        ]);

        expect($status)->toBe(TestImportCommand::SUCCESS)
            ->and(DB::connection('import_affinity')->table(FakeBulkImporter::TABLE)->count())->toBe(0);
    } finally {
        Schema::connection('import_affinity')->dropIfExists(FakeBulkImporter::TABLE);
        DB::purge('import_affinity');
    }
});

it('validates importer classes through the injected resolver contract', function (): void {
    $resolver = new ContainerBulkImporterResolver(app());
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        $resolver,
        new FakeImportPluginDiscovery,
    );
    [$status, $output] = runCoreImportCommand($command, ['--importer' => stdClass::class]);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and($output)->toContain('must implement');
});

it('indexes imported records in bulk flushes of --index-batch', function (): void {
    DeferredSearchableStubModel::createTable();
    DeferredSearchableStubModel::$engine = new RecordingSearchEngineStub;
    config(['scout.queue' => true]);
    Event::fake([ModelRequiresIndexing::class, ModelsRequireIndexing::class]);
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        new FakeBulkImporterResolver(app()),
        new FakeImportPluginDiscovery,
    );

    try {
        [$status, $output] = runCoreImportCommand($command, [
            '--importer' => FakeSearchableBulkImporter::class,
            '--arg' => ['records=5'],
            '--index-batch' => 2,
        ]);

        expect($status)->toBe(TestImportCommand::SUCCESS);
        expect(DeferredSearchableStubModel::$engine->batch_sizes)->toBe([2, 2, 1]);
        expect(mb_substr_count($output, 'Search: indexed 2 DeferredSearchableStubModel record(s)'))->toBe(2)
            ->and($output)->toContain('Search: indexed 1 DeferredSearchableStubModel record(s)');
        Event::assertNotDispatched(ModelRequiresIndexing::class);
    } finally {
        DeferredSearchableStubModel::dropTable();
        DeferredSearchableStubModel::$engine = null;
    }
});

it('imports without indexing or embedding anything with --no-search', function (): void {
    DeferredSearchableStubModel::createTable();
    DeferredSearchableStubModel::$engine = new RecordingSearchEngineStub;
    config(['scout.queue' => true]);
    Event::fake([ModelRequiresIndexing::class, ModelsRequireIndexing::class]);
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        new FakeBulkImporterResolver(app()),
        new FakeImportPluginDiscovery,
    );

    try {
        [$status] = runCoreImportCommand($command, [
            '--importer' => FakeSearchableBulkImporter::class,
            '--arg' => ['records=3'],
            '--no-search' => true,
        ]);

        expect($status)->toBe(TestImportCommand::SUCCESS);
        expect(DeferredSearchableStubModel::query()->count())->toBe(3);
        expect(DeferredSearchableStubModel::$engine->update_calls)->toBe(0);
        Event::assertNotDispatched(ModelRequiresIndexing::class);
        Event::assertNotDispatched(ModelsRequireIndexing::class);
    } finally {
        DeferredSearchableStubModel::dropTable();
        DeferredSearchableStubModel::$engine = null;
    }
});

it('stops an interrupted import with status 130 after indexing what it imported', function (): void {
    DeferredSearchableStubModel::createTable();
    DeferredSearchableStubModel::$engine = new RecordingSearchEngineStub;
    config(['scout.queue' => true]);
    Event::fake([ModelRequiresIndexing::class, ModelsRequireIndexing::class]);
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        new FakeBulkImporterResolver(app()),
        new FakeImportPluginDiscovery,
    );

    try {
        [$status, $output] = runCoreImportCommand($command, [
            '--importer' => FakeSearchableBulkImporter::class,
            '--arg' => ['records=5', 'interruptAfter=2'],
        ]);

        expect($status)->toBe(130);
        expect($output)->toContain('Import interrupted');
        expect(DeferredSearchableStubModel::query()->count())->toBe(2);
        expect(DeferredSearchableStubModel::$engine->batch_sizes)->toBe([2]);
    } finally {
        DeferredSearchableStubModel::dropTable();
        DeferredSearchableStubModel::$engine = null;
    }
});

it('goes on after a failed record, reports it and exits non-zero', function (): void {
    [$status, $output] = runFailingImport(['records=5', 'failing=2,4']);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(3)
        ->and($output)->toContain('rows 2 [save] record error: Row is broken')
        ->and($output)->toContain('rows 4 [save] record error: Row is broken')
        ->and($output)->toContain('Imported 3 record(s), 2 failed.')
        ->and($output)->toContain('3 created, 0 updated, 0 unchanged, 0 kept because edited locally, 0 skipped, 2 failed')
        ->and($output)->toMatch('/rows\s*\|\s*2\s*\|\s*save\s*\|\s*record\s*\|\s*Row is broken/');
});

it('stops on the first failed record with --fail-fast', function (): void {
    [$status, $output] = runFailingImport(['records=5', 'failing=2,4'], ['--fail-fast' => true]);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(1)
        ->and($output)->toContain('Stopped: --fail-fast, rows 2 [save] Row is broken')
        ->and($output)->toContain('1 created, 0 updated, 0 unchanged, 0 kept because edited locally, 0 skipped, 1 failed');
});

it('stops when the same error reaches --max-same-error, with successes in between', function (): void {
    [$status, $output] = runFailingImport(['records=8', 'failing=2,4,6,7'], ['--max-same-error' => 3]);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(3)
        ->and($output)->toContain('Stopped: 3 failures with the same error, rows [save] Row is broken');
});

it('goes on when every failure has an error of its own', function (): void {
    [$status, $output] = runFailingImport(['records=6', 'failing=1,2,3,4', 'distinct=1'], ['--max-same-error' => 2]);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(2)
        ->and($output)->not->toContain('Stopped:')
        ->and($output)->toContain('2 created, 0 updated, 0 unchanged, 0 kept because edited locally, 0 skipped, 4 failed');
});

it('stops at once on a systemic error and still prints the summary', function (): void {
    [$status, $output] = runFailingImport(['records=5', 'systemic=2']);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(1)
        ->and($output)->toContain('Stopped: systemic error, rows 2 [save] Importer misconfigured')
        ->and($output)->toContain('1 created, 0 updated, 0 unchanged, 0 kept because edited locally, 0 skipped, 1 failed');
});

it('logs where a systemic error came from, without its arguments', function (): void {
    Log::spy();

    runFailingImport(['records=5', 'systemic=2']);

    Log::shouldHaveReceived('error')->once()->withArgs(static fn (string $message, array $context): bool => $message === 'Import run stopped'
        && $context['reason'] === 'Stopped: systemic error, rows 2 [save] Importer misconfigured'
        && $context['exception'] === LogicException::class
        && str_contains($context['trace'][0], 'FakeFailingBulkImporter.php:')
        && ! str_contains(implode("\n", $context['trace']), 'records=5'));
});

it('reports failures the same way in dry run and rolls everything back', function (): void {
    [$status, $output] = runFailingImport(['records=3', 'failing=2'], ['--dry-run' => true]);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(0)
        ->and($output)->toContain('rows 2 [save] record error: Row is broken')
        ->and($output)->toContain('2 created, 0 updated, 0 unchanged, 0 kept because edited locally, 0 skipped, 1 failed');
});

it('writes the failure report to the --failure-report path', function (): void {
    $path = sys_get_temp_dir() . '/core-import-report-' . uniqid() . '.json';

    try {
        [$status, $output] = runFailingImport(['records=3', 'failing=2'], ['--failure-report' => $path]);
        $json = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        expect($status)->toBe(TestImportCommand::FAILURE)
            ->and($output)->toContain("Failure report written to {$path}")
            ->and($json['counts']['failed'])->toBe(1)
            ->and($json['failures'][0]['external_id'])->toBe('2');
    } finally {
        @unlink($path);
    }
});

it('refuses a --max-same-error that is not a whole number of 1 or more', function (string $value): void {
    [$status, $output] = runFailingImport(['records=3'], ['--max-same-error' => $value]);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and($output)->toContain("--max-same-error must be a whole number of 1 or more, got [{$value}].")
        ->and(DB::table(FakeBulkImporter::TABLE)->count())->toBe(0);
})->with(['abc', '0', '-2', '1.5']);

it('prints the run and fails when the failure report cannot be written, without hiding the outcome', function (): void {
    $path = sys_get_temp_dir() . '/missing-dir-' . uniqid() . '/report.json';

    [$status, $output] = runFailingImport(['records=3', 'failing=2'], ['--failure-report' => $path]);

    expect($status)->toBe(TestImportCommand::FAILURE)
        ->and($output)->toContain('2 created, 0 updated, 0 unchanged, 0 kept because edited locally, 0 skipped, 1 failed')
        ->and($output)->toContain("Cannot write the import failure report to {$path}.");
});

it('does not register a runnable Core import command', function (): void {
    expect(Artisan::all())->not->toHaveKey('core:import');
});

/**
 * @param  array<string, mixed>  $input
 * @return array{int, string}
 */
function runCoreImportCommand(TestImportCommand $command, array $input): array
{
    $command->setLaravel(app());
    $output = new BufferedOutput;
    $status = $command->run(new ArrayInput($input), $output);

    return [$status, $output->fetch()];
}

/**
 * @param  list<string>  $arguments
 * @param  array<string, mixed>  $options
 * @return array{int, string}
 */
function runFailingImport(array $arguments, array $options = []): array
{
    $command = new TestImportCommand(
        app(BulkImportRunner::class),
        new FakeBulkImporterResolver(app()),
        new FakeImportPluginDiscovery,
    );

    return runCoreImportCommand($command, [
        '--importer' => FakeFailingBulkImporter::class,
        '--arg' => $arguments,
        ...$options,
    ]);
}
