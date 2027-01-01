<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Import\Enums\ImportSessionStatus;
use Laraplate\Core\Import\Enums\ImportSourceFormat;
use Laraplate\Core\Import\Events\ImportSessionFailed;
use Laraplate\Core\Import\Support\EntityImporterRegistry;
use Laraplate\Core\Jobs\ProcessImportSessionJob;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Tests\Support\Import\DeclaredWidgetImporter;
use Laraplate\Core\Tests\Support\Import\ImportTestKit;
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

test('the job runs an import to completion', function (): void {
    Storage::disk('local')->put('widgets.csv', "code,name\na,Alpha\nb,Beta\n");
    $session = ImportSession::factory()->create([
        'entity_key' => 'stub.widget',
        'source_format' => ImportSourceFormat::Csv,
        'file_disk' => 'local',
        'file_path' => 'widgets.csv',
        'mapping' => ['code' => 'code', 'name' => 'name'],
        'user_id' => ImportTestKit::superAdmin()->getKey(),
    ]);

    (new ProcessImportSessionJob($session->id))->handle(app(Laraplate\Core\Import\Support\ImportRunner::class));

    expect($session->fresh()->status)->toBe(ImportSessionStatus::Completed)
        ->and(StubWidget::query()->count())->toBe(2);
});

test('the failed hook marks the session failed and fires the event', function (): void {
    Event::fake([ImportSessionFailed::class]);
    $session = ImportSession::factory()->create(['status' => ImportSessionStatus::Processing]);

    (new ProcessImportSessionJob($session->id))->failed(new RuntimeException('reader exploded'));

    $session->refresh();
    expect($session->status)->toBe(ImportSessionStatus::Failed)
        ->and($session->finished_at)->not->toBeNull();

    Event::assertDispatched(
        ImportSessionFailed::class,
        fn (ImportSessionFailed $event): bool => $event->session->is($session) && $event->reason === 'reader exploded',
    );
});

test('the reason of a failed import names no path of the server', function (ImportSourceFormat $format): void {
    Event::fake([ImportSessionFailed::class]);
    $session = ImportSession::factory()->create([
        'entity_key' => 'stub.widget',
        'source_format' => $format,
        'file_disk' => 'local',
        'file_path' => 'imports/missing.' . $format->value,
        'mapping' => ['code' => 'code'],
        'user_id' => ImportTestKit::superAdmin()->getKey(),
    ]);
    $job = new ProcessImportSessionJob($session->id);

    try {
        $job->handle(app(Laraplate\Core\Import\Support\ImportRunner::class));
    } catch (Throwable $exception) {
        $job->failed($exception);
    }

    Event::assertDispatched(
        ImportSessionFailed::class,
        fn (ImportSessionFailed $event): bool => $event->reason !== '' && ! str_contains($event->reason, Storage::disk('local')->path('')) && ! str_contains($event->reason, 'missing.'),
    );
})->with(ImportSourceFormat::cases());

test('an error that names a path is told in fixed words and kept in the log', function (string $message): void {
    Event::fake([ImportSessionFailed::class]);
    Log::spy();
    $session = ImportSession::factory()->create(['status' => ImportSessionStatus::Processing]);

    (new ProcessImportSessionJob($session->id))->failed(new RuntimeException($message));

    Event::assertDispatched(ImportSessionFailed::class, fn (ImportSessionFailed $event): bool => $event->reason === 'Unexpected error: the details are in the log of the application.');
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $text, array $context): bool => $context['error'] === $message);
})->with([
    'more parts' => ['Could not open /srv/app/x.ods for reading!'],
    'a folder with a space' => ['Could not open /srv/my app/x.ods for reading!'],
    'one part' => ['Unable to read the file [/x.json].'],
    'in a call' => ['fopen(/srv/app/x.csv): Failed to open stream'],
    'a drive' => ['Could not open C:\\my app\\x.ods for reading!'],
    'a network folder' => ['Could not open \\\\nas\\my app\\x.ods for reading!'],
    'a file address' => ['Could not open file:///srv/x.ods for reading!'],
]);

test('an error that names no path is told as it is', function (string $message): void {
    Event::fake([ImportSessionFailed::class]);
    $session = ImportSession::factory()->create(['status' => ImportSessionStatus::Processing]);

    (new ProcessImportSessionJob($session->id))->failed(new RuntimeException($message));

    Event::assertDispatched(ImportSessionFailed::class, fn (ImportSessionFailed $event): bool => $event->reason === $message);
})->with([
    'a media type and a date' => ['Expected text/csv on 12/31/2026 and/or later'],
    'a class' => ['No importer of App\\Import\\Widget / Gadget'],
]);

test('the report of a failed row names no path of the server', function (): void {
    app(EntityImporterRegistry::class)->register(new DeclaredWidgetImporter(import: fn () => throw new RuntimeException('Could not open /srv/my app/x.ods for reading!')));
    $session = ImportTestKit::session(ImportTestKit::superAdmin(), 'stub.declared', "code\na\n");

    (new ProcessImportSessionJob($session->id))->handle(app(Laraplate\Core\Import\Support\ImportRunner::class));

    expect($session->rowErrors()->sole()->errors)->toBe(['_' => ['Unexpected error: the details are in the log of the application.']]);
});
