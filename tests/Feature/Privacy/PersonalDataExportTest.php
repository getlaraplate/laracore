<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\PrivacyExport;
use Laraplate\Core\Models\User;
use Laraplate\Core\Privacy\PersonalDataExporter;
use Laraplate\Core\Privacy\PersonalDataMap;
use Laraplate\Core\Privacy\PersonalDataRegistry;
use Laraplate\Core\Privacy\PersonalDataStrategy;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Media\MediaProjectionOwnerStub;

uses(RefreshDatabase::class);

/*
 * The export of a subject: the columns a map classifies, the rows its declared paths reach and the files of its declared
 * media collections, in one archive, with what the person who runs it may read.
 */

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    Carbon::setTestNow('2026-12-30 10:00:00');

    $this->registry = new PersonalDataRegistry();
    $this->registry->register('user', User::class, new PersonalDataMap(
        columns: [
            'name' => ['strategy' => PersonalDataStrategy::Replace],
            'email' => ['strategy' => PersonalDataStrategy::Replace],
        ],
        paths: ['license'],
    ));
    $this->registry->registerModel(License::class, new PersonalDataMap(columns: ['uuid' => ['strategy' => PersonalDataStrategy::Clear]]));
    $this->exporter = new PersonalDataExporter($this->registry);

    // The select permission must exist for the guard to run: with none registered, the check reads "not registered" and allows.
    $this->selectPermission = PermissionName::forModel(new License(), 'select');
    Permission::query()->firstOrCreate(['name' => $this->selectPermission, 'guard_name' => 'web']);

    $this->license = License::factory()->create();
    $this->subject = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'license_id' => $this->license->getKey()]);
    $this->actor = User::factory()->create();
    $this->actor->givePermissionTo($this->selectPermission);

    /** Reads the archive back: the decoded data.json and the names of the files in it. */
    $this->read = function (string $path): array {
        $zip = new ZipArchive();
        expect($zip->open($path))->toBeTrue();

        $names = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }

        $data = json_decode((string) $zip->getFromName('data.json'), true, 512, JSON_THROW_ON_ERROR);
        $zip->close();

        return [$data, $names];
    };
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('exports the classified columns of a subject and the rows its paths reach', function (): void {
    [$data] = ($this->read)($this->exporter->export($this->subject, $this->actor));

    expect($data['subject'])->toBe(['alias' => 'user', 'id' => (string) $this->subject->getKey(), 'columns' => ['name' => 'Ada Lovelace', 'email' => 'ada@example.test']])
        ->and($data['rows']['license'])->toBe([['table' => $this->license->getTable(), 'id' => (string) $this->license->getKey(), 'columns' => ['uuid' => $this->license->uuid]]])
        ->and($data['skipped'])->toBe([]);
});

it('leaves out a column no map classifies', function (): void {
    $this->subject->forceFill(['username' => 'ada-secret-handle'])->save();

    $path = $this->exporter->export($this->subject, $this->actor);
    [$data] = ($this->read)($path);

    expect(array_keys($data['subject']['columns']))->toBe(['name', 'email'])
        ->and((string) file_get_contents($path))->not->toContain('ada-secret-handle');
    expect(json_encode($data, JSON_THROW_ON_ERROR))->not->toContain('ada-secret-handle')->not->toContain('password');
});

it('includes the files of the declared media collections', function (): void {
    Schema::create('media_projection_owners', function ($table): void {
        $table->id();
        $table->string('title')->nullable();
    });

    $owner = MediaProjectionOwnerStub::query()->create(['title' => 'Owner']);
    $owner->addMediaFromString('portrait')->usingFileName('portrait.txt')->toMediaCollection('images', 'public');
    $owner->addMediaFromString('internal')->usingFileName('internal.txt')->toMediaCollection('private-notes', 'public');
    $this->registry->register('stub', MediaProjectionOwnerStub::class, new PersonalDataMap(columns: ['title' => ['strategy' => PersonalDataStrategy::Clear]], files: ['images']));

    [$data, $names] = ($this->read)($this->exporter->export($owner, $this->actor));

    $files = array_values(array_filter($names, static fn (string $name): bool => str_starts_with($name, 'files/')));

    expect($files)->toHaveCount(1)
        ->and($files[0])->toStartWith('files/images/')->toEndWith('portrait.txt')
        ->and($data['files'])->toHaveCount(1);
});

it('exports only what the actor may read', function (): void {
    $stranger = User::factory()->create();
    [$data] = ($this->read)($this->exporter->export($this->subject, $stranger));

    expect($data['rows'])->toBe([])
        ->and($data['skipped'])->toHaveCount(1)
        ->and($data['skipped'][0]['path'])->toBe('license')
        ->and(json_encode($data, JSON_THROW_ON_ERROR))->not->toContain($this->license->uuid);

    [$allowed] = ($this->read)($this->exporter->export($this->subject, $this->actor));

    expect($allowed['skipped'])->toBe([])
        ->and($allowed['rows']['license'])->toHaveCount(1);
});

it('skips a row whose model no map classifies', function (): void {
    $registry = new PersonalDataRegistry();
    $registry->register('user', User::class, new PersonalDataMap(columns: ['name' => ['strategy' => PersonalDataStrategy::Replace]], paths: ['license']));

    [$data] = ($this->read)((new PersonalDataExporter($registry))->export($this->subject, $this->actor));

    expect($data['rows'])->toBe([])
        ->and($data['skipped'][0]['path'])->toBe('license');
});

it('writes nothing but the archive and one audit row', function (): void {
    $users = User::query()->count();
    $licenses = License::query()->count();

    $path = $this->exporter->export($this->subject, $this->actor);

    expect(Storage::disk('local')->allFiles())->toHaveCount(1)
        ->and(file_exists($path))->toBeTrue()
        ->and(User::query()->count())->toBe($users)
        ->and(License::query()->count())->toBe($licenses)
        ->and(PrivacyExport::query()->count())->toBe(1);
});

it('records who exported whom and when without copying a personal value', function (): void {
    $this->exporter->export($this->subject, $this->actor);

    $row = PrivacyExport::query()->sole();

    expect($row->subject_alias)->toBe('user')
        ->and($row->subject_id)->toBe((string) $this->subject->getKey())
        ->and($row->exported_by)->toBe($this->actor->getKey())
        ->and($row->created_at->toDateTimeString())->toBe('2026-12-30 10:00:00')
        ->and(json_encode($row->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain('Ada')->not->toContain('ada@example.test');
});

it('refuses a subject no map registers', function (): void {
    $exporter = new PersonalDataExporter(new PersonalDataRegistry());

    expect(fn (): string => $exporter->export($this->subject, $this->actor))->toThrow(InvalidArgumentException::class)
        ->and(PrivacyExport::query()->count())->toBe(0);
});

it('refuses an unknown subject alias', function (): void {
    expect(fn (): array => $this->registry->for('nobody'))->toThrow(InvalidArgumentException::class, 'nobody');
});
