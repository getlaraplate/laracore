<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Filament\Resources\ImportSessions\ImportSessionResource;
use Laraplate\Core\Filament\Resources\ImportSessions\Pages\ListImportSessions;
use Laraplate\Core\Import\Enums\ImportSessionStatus;
use Laraplate\Core\Jobs\ProcessImportSessionJob;
use Laraplate\Core\Models\ImportRowError;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Import\ImportTestKit;
use Laraplate\Core\Tests\Support\Unattended;
use Livewire\Livewire;

/*
 * The buttons of the import sessions follow the rule of the SPA: they are for the author of the session and for a
 * superadmin, and the run asks `insert` and `update` on the table of the entity. The person is signed in on the guard
 * of the panel, `admin`; the permissions of the tables are the ones of `web`.
 */

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake();
});

/**
 * Signs in to the panel a person who sees the import sessions and holds these operations on the users table.
 */
function backofficeImporter(string ...$operations): User
{
    $user = BackofficeBrowser::signIn(new ImportSession, 'select');

    Unattended::run(static fn () => array_map(static fn (string $operation) => ImportTestKit::permission('default.users.' . $operation), ['insert', 'update']));
    BackofficeBrowser::grant($user, ...array_map(static fn (string $operation): string => 'default.users.' . $operation, $operations));

    return $user;
}

function importOf(?User $author): ImportSession
{
    $session = ImportTestKit::session($author, 'core.user', "name,email\nAda,ada@example.test\n");
    $session->forceFill(['failed_rows' => 1])->save();
    ImportRowError::factory()->create(['import_session_id' => $session->id]);

    return $session;
}

function pressRunInThePanel(ImportSession $session): void
{
    $page = BackofficeBrowser::open(ImportSessionResource::getUrl('index', panel: 'admin'))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
    $snapshot = collect($matches[1])
        ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
        ->sole(static fn (string $decoded): bool => str_contains($decoded, 'isTableReordering'));
    $context = ['table' => true, 'recordKey' => (string) $session->id];

    $loaded = BackofficeBrowser::call($snapshot, 'loadTable')->assertOk();
    $asked = BackofficeBrowser::call((string) $loaded->json('components.0.snapshot'), 'mountAction', [], 'run', [], $context)->assertOk();
    BackofficeBrowser::call((string) $asked->json('components.0.snapshot'), 'callMountedAction')->assertSuccessful();
}

it('runs an own import from the panel with both permissions', function (): void {
    $session = importOf(backofficeImporter('insert', 'update'));

    pressRunInThePanel($session);

    Queue::assertPushed(ProcessImportSessionJob::class, 1);
    expect($session->fresh()->status)->toBe(ImportSessionStatus::Queued);
});

it('does not run it from the panel without both permissions', function (array $operations): void {
    $session = importOf(backofficeImporter(...$operations));

    pressRunInThePanel($session);

    Queue::assertNothingPushed();
    expect($session->fresh()->status)->toBe(ImportSessionStatus::Draft);
})->with(['panel entry only' => [[]], 'only insert' => [['insert']], 'only update' => [['update']]]);

it('does not run the import of another from the panel', function (): void {
    $session = importOf(ImportTestKit::userOperator('insert', 'update'));
    backofficeImporter('insert', 'update');

    pressRunInThePanel($session);

    Queue::assertNothingPushed();
});

it('shows the buttons to who may press them', function (): void {
    $own = importOf($me = backofficeImporter('insert', 'update'));
    $other = Unattended::run(static fn (): ImportSession => importOf(ImportTestKit::userOperator('insert', 'update')));
    $table = fn () => Livewire::test(ListImportSessions::class)->loadTable();

    $table()
        ->assertActionVisible(TestAction::make('run')->table($own))
        ->assertActionVisible(TestAction::make('downloadErrors')->table($own))
        ->assertActionHidden(TestAction::make('run')->table($other))
        ->assertActionHidden(TestAction::make('downloadErrors')->table($other));

    Unattended::run(static fn () => $me->roles()->where('name', 'like', 'extra_%')->sole()->revokePermissionTo('default.users.update'));
    Auth::guard('admin')->setUser($me->fresh());
    $table()
        ->assertActionHidden(TestAction::make('run')->table($own))
        ->assertActionVisible(TestAction::make('downloadErrors')->table($own));
});

it('runs for a superadmin the import of an author who may still import, and says why it does not run the others', function (Closure $author, bool $runs): void {
    $session = importOf($author());
    $me = backofficeImporter();
    Unattended::run(static fn () => $me->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web')));
    Auth::guard('admin')->setUser($me->fresh());

    $page = Livewire::test(ListImportSessions::class)->loadTable()->callAction(TestAction::make('run')->table($session));

    $runs ? Queue::assertPushed(ProcessImportSessionJob::class, 1) : Queue::assertNothingPushed();
    $page->assertNotified($runs ? 'Import queued' : 'Import not allowed');
})->with([
    'an author who may' => [fn (): User => ImportTestKit::userOperator('insert', 'update'), true],
    'an author who may not' => [fn (): User => ImportTestKit::userOperator('insert'), false],
    'no author' => [fn (): ?User => null, false],
]);
