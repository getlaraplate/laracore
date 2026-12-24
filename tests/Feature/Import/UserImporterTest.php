<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Import\Enums\ImportSourceFormat;
use Laraplate\Core\Import\Support\ImportRunner;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\RecordOrigin;
use Laraplate\Core\Models\User;

beforeEach(function (): void {
    Storage::fake('local');
});

/**
 * @param  array<string, string>  $mapping
 */
function userImportSession(string $csv, array $mapping = ['name' => 'name', 'email' => 'email']): ImportSession
{
    Storage::disk('local')->put('users.csv', $csv);

    return ImportSession::factory()->create([
        'entity_key' => 'core.user',
        'source_format' => ImportSourceFormat::Csv,
        'file_disk' => 'local',
        'file_path' => 'users.csv',
        'original_filename' => 'users.csv',
        'mapping' => $mapping,
    ]);
}

test('the user importer creates users and stamps provenance, idempotently by email', function (): void {
    $session = userImportSession("name,email\nAda Lovelace,ada@example.test\nAlan Turing,alan@example.test\n");

    app(ImportRunner::class)->process($session);
    $session->refresh();

    expect($session->created_rows)->toBe(2)
        ->and($session->failed_rows)->toBe(0)
        ->and(User::query()->whereIn('email', ['ada@example.test', 'alan@example.test'])->count())->toBe(2)
        ->and(RecordOrigin::query()->where('source_key', 'import:core.user')->count())->toBe(2);

    // Re-import the same file with a changed name: matched by email, so updated not duplicated.
    $again = userImportSession("name,email\nAda Byron,ada@example.test\n");
    app(ImportRunner::class)->process($again);

    expect($again->fresh()->updated_rows)->toBe(1)
        ->and(User::query()->where('email', 'ada@example.test')->value('name'))->toBe('Ada Byron')
        ->and(User::query()->where('email', 'ada@example.test')->count())->toBe(1);
});

test('a row with an invalid email is recorded as a failure and skipped', function (): void {
    $session = userImportSession("name,email\nNoEmail,not-an-email\n");

    app(ImportRunner::class)->process($session);
    $session->refresh();

    expect($session->created_rows)->toBe(0)
        ->and($session->failed_rows)->toBe(1)
        ->and($session->rowErrors()->first()->errors)->toHaveKey('email')
        ->and(User::query()->where('name', 'NoEmail')->exists())->toBeFalse();
});

test('a new user without a username gets the slug of its name, suffixed with the id on a clash, never the email', function (): void {
    User::factory()->create(['name' => 'Someone Else', 'username' => 'anna-rossi']);
    $session = userImportSession("name,email\nAda Lovelace,ada.private@example.test\nAnna Rossi,anna.private@example.test\n");

    app(ImportRunner::class)->process($session);

    $ada = User::query()->where('email', 'ada.private@example.test')->sole();
    $anna = User::query()->where('email', 'anna.private@example.test')->sole();

    expect($session->fresh()->created_rows)->toBe(2)
        ->and($ada->username)->toBe('ada-lovelace')
        ->and($anna->username)->toBe('anna-rossi-' . $anna->getKey())
        ->and($ada->username . ' ' . $anna->username)->not->toContain('private');
});

test('a new user keeps the username its row gives when it is free, else takes the one of its name', function (): void {
    User::factory()->create(['name' => 'Someone Else', 'username' => 'taken.handle']);
    $session = userImportSession(
        "name,email,username\nAda Lovelace,ada@example.test,ada.handle\nAlan Turing,alan@example.test,taken.handle\n",
        ['name' => 'name', 'email' => 'email', 'username' => 'username'],
    );

    app(ImportRunner::class)->process($session);

    expect($session->fresh()->created_rows)->toBe(2)
        ->and(User::query()->where('email', 'ada@example.test')->value('username'))->toBe('ada.handle')
        ->and(User::query()->where('email', 'alan@example.test')->value('username'))->toBe('alan-turing');
});
