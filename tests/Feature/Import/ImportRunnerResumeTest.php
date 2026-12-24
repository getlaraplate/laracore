<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Import\Enums\ImportSessionStatus;
use Laraplate\Core\Import\Enums\ImportSourceFormat;
use Laraplate\Core\Import\Support\EntityImporterRegistry;
use Laraplate\Core\Import\Support\ImportRunner;
use Laraplate\Core\Jobs\ProcessImportSessionJob;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Tests\Support\Import\StubWidget;
use Laraplate\Core\Tests\Support\Import\StubWidgetImporter;

beforeEach(function (): void {
    Storage::fake('local');
    Schema::create('stub_widgets', static function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->string('name');
        $table->timestamps();
    });
    app(EntityImporterRegistry::class)->register(new StubWidgetImporter);
});

afterEach(function (): void {
    Schema::dropIfExists('stub_widgets');
});

test('a session with processed rows resumes after them and continues the counters', function (): void {
    Storage::disk('local')->put('widgets.csv', "code,name\na,A\nb,B\nc,C\nd,D\ne,E\n");
    $session = ImportSession::factory()->create([
        'entity_key' => 'stub.widget',
        'source_format' => ImportSourceFormat::Csv,
        'file_disk' => 'local',
        'file_path' => 'widgets.csv',
        'mapping' => ['code' => 'code', 'name' => 'name'],
        'status' => ImportSessionStatus::Processing,
        'processed_rows' => 3,
        'created_rows' => 3,
    ]);

    app(ImportRunner::class)->process($session);
    $session->refresh();

    expect(StubWidget::query()->orderBy('code')->pluck('code')->all())->toBe(['d', 'e'])
        ->and($session->processed_rows)->toBe(5)
        ->and($session->created_rows)->toBe(5)
        ->and($session->status)->toBe(ImportSessionStatus::Completed);
});

test('the import job is supervised on the imports queue with a bounded timeout and retries', function (): void {
    $job = new ProcessImportSessionJob(1);

    expect($job->queue)->toBe('imports')
        ->and($job->timeout)->toBe(570)
        ->and($job->tries)->toBe(3)
        ->and($job->maxExceptions)->toBe(3);
});
