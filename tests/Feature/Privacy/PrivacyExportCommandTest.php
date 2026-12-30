<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Models\PrivacyExport;
use Laraplate\Core\Models\User;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->subject = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.test']);
    $this->actor = User::factory()->create();
});

it('prints the path of the archive and records the export', function (): void {
    $this->artisan('privacy:export', ['subject' => 'user:' . $this->subject->getKey(), '--user' => (string) $this->actor->getKey()])
        ->expectsOutputToContain('.zip')
        ->assertSuccessful();

    expect(Storage::disk('local')->allFiles())->toHaveCount(1)
        ->and(PrivacyExport::query()->sole()->exported_by)->toBe($this->actor->getKey());
});

it('fails with a clear message', function (array $arguments, string $message): void {
    $this->artisan('privacy:export', $arguments)
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(PrivacyExport::query()->count())->toBe(0);
})->with([
    'no user' => [['subject' => 'user:1'], 'The export honours the permissions of whoever runs it'],
    'an unknown alias' => [['subject' => 'nobody:1', '--user' => '1'], 'Unknown subject "nobody"'],
    'a subject that is not alias:key' => [['subject' => 'user', '--user' => '1'], 'alias:key'],
    'a record that does not exist' => [['subject' => 'user:999999', '--user' => '1'], 'No user with key 999999'],
]);
