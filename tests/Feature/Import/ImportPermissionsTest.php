<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Import\Enums\ImportSessionStatus;
use Laraplate\Core\Import\Support\EntityImporterRegistry;
use Laraplate\Core\Jobs\ProcessImportSessionJob;
use Laraplate\Core\Models\ImportRowError;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Taxonomy;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Tests\Support\Import\DeclaredWidgetImporter;
use Laraplate\Core\Tests\Support\Import\ImportTestKit;
use Laraplate\Core\Tests\Support\Import\StubWidget;
use Laraplate\Core\Tests\Support\Import\StubWidgetImporter;
use Laraplate\Core\Tests\Support\Unattended;
use Laraplate\Core\Versioning\VersionStrategyCache;
use Spatie\Permission\PermissionRegistrar;

/*
 * An import asks `insert` and `update` on the table of the entity it writes: at every address, and again in the job,
 * for the author of the session as they are at that moment.
 */

const IMPORTS = '/app/crud/imports';

beforeEach(function (): void {
    Storage::fake('local');
    config(['queue.default' => 'database', 'core.auth.email_verification.enabled' => false]);

    foreach (['select', 'insert', 'update'] as $operation) {
        ImportTestKit::permission('default.users.' . $operation);
    }
});

dataset('people who may not import users', [
    'no permission' => [[]],
    'only select' => [['select']],
    'only insert' => [['insert']],
    'only update' => [['update']],
]);

function newUserCsv(): string
{
    return "name,email\nAda Lovelace,ada@example.test\n";
}

it('refuses the upload without both permissions', function (array $operations): void {
    ImportTestKit::signIn(ImportTestKit::userOperator(...$operations));

    $this->postJson(IMPORTS, ['file' => ImportTestKit::file(newUserCsv()), 'entity_key' => 'core.user'])->assertForbidden();

    expect(ImportSession::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with('people who may not import users');

it('refuses the preview, the mapping and the run of an own session without both permissions', function (array $operations): void {
    Queue::fake();
    $person = ImportTestKit::userOperator(...$operations);
    $session = ImportTestKit::session($person, 'core.user', newUserCsv());
    ImportTestKit::signIn($person);

    $this->getJson(IMPORTS . "/{$session->id}/preview")->assertForbidden();
    $this->putJson(IMPORTS . "/{$session->id}/mapping", ['mapping' => ['name' => 'email']])->assertForbidden();
    $this->postJson(IMPORTS . "/{$session->id}/run")->assertForbidden();

    Queue::assertNothingPushed();
    expect($session->fresh()->mapping)->toBe(['name' => 'name', 'email' => 'email'])
        ->and($session->fresh()->status)->toBe(ImportSessionStatus::Draft);
})->with('people who may not import users');

it('shows an author their own session and its report whatever they hold now', function (): void {
    $person = ImportTestKit::userOperator();
    $session = ImportTestKit::session($person, 'core.user', newUserCsv());
    ImportTestKit::signIn($person);

    $this->getJson(IMPORTS . "/{$session->id}")->assertOk();
    $this->get(IMPORTS . "/{$session->id}/errors")->assertOk();
});

it('imports from the upload to the worker with both permissions', function (Closure $person): void {
    ImportTestKit::signIn($person());

    $id = $this->postJson(IMPORTS, ['file' => ImportTestKit::file(newUserCsv()), 'entity_key' => 'core.user'])->assertCreated()->json('data.id');
    $this->getJson(IMPORTS . "/{$id}/preview")->assertOk();
    $this->putJson(IMPORTS . "/{$id}/mapping", ['mapping' => ['name' => 'name', 'email' => 'email']])->assertOk();
    $this->postJson(IMPORTS . "/{$id}/run")->assertOk();
    ImportTestKit::work();

    $session = ImportSession::query()->findOrFail($id);
    expect($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($session->rowErrors()->pluck('errors')->all())->toBe([])
        ->and($session->created_rows)->toBe(1)
        ->and(User::query()->where('email', 'ada@example.test')->exists())->toBeTrue();
})->with([
    'insert and update' => [fn (): User => ImportTestKit::userOperator('insert', 'update')],
    'superadmin' => [fn (): User => ImportTestKit::superAdmin()],
]);

it('leaves nobody signed in after the job', function (string $csv): void {
    $session = ImportTestKit::session(ImportTestKit::userOperator('insert', 'update'), 'core.user', $csv);
    ProcessImportSessionJob::dispatch($session->id);

    ImportTestKit::work();

    expect($session->fresh()->status->isTerminal())->toBeTrue()
        ->and(Auth::guard('web')->hasUser())->toBeFalse()
        ->and(Auth::getDefaultDriver())->toBe('web');
})->with([
    'rows imported' => [newUserCsv()],
    'rows failed' => ["name,email\nAda,not-an-email\n"],
]);

it('attributes what the job writes to the author', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'versioning.strategy.' . (new User)->getTable(),
        'type' => 'json',
        'value' => VersionStrategy::DIFF->value,
        'choices' => [false, ...VersionStrategy::cases()],
        'group_name' => 'versioning',
    ]);
    app(PerModelSettingResolver::class)->flush();
    VersionStrategyCache::flush();
    $author = ImportTestKit::userOperator('select', 'insert', 'update');
    $session = ImportTestKit::session($author, 'core.user', newUserCsv());
    ProcessImportSessionJob::dispatch($session->id);

    ImportTestKit::work();

    $created = User::query()->where('email', 'ada@example.test')->sole();
    expect($created->versions()->pluck('user_id')->unique()->all())->toBe([$author->id]);
    VersionStrategyCache::flush();
});

it('stops when the author has lost a permission while the import waited', function (Closure $withdraw): void {
    $author = ImportTestKit::userOperator('select', 'insert', 'update');
    $session = ImportTestKit::session($author, 'core.user', newUserCsv());
    ImportTestKit::signIn($author);
    $this->postJson(IMPORTS . "/{$session->id}/run")->assertOk();

    Unattended::run(static fn () => $withdraw($author));
    ImportTestKit::work();

    $session->refresh();
    expect($session->status)->toBe(ImportSessionStatus::Failed)
        ->and($session->processed_rows)->toBe(0)
        ->and($session->finished_at)->not->toBeNull()
        ->and(User::query()->where('email', 'ada@example.test')->exists())->toBeFalse()
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('notifications')->where('notifiable_id', $author->id)->count())->toBe(User::query()->whereKey($author->id)->count());
})->with([
    'the role lost it' => [fn (User $author) => $author->roles()->sole()->revokePermissionTo('default.users.update')],
    'another process took it from the role' => [function (User $author): void {
        // The worker holds the permissions in memory, and only the shared cache is told of the change.
        app(PermissionRegistrar::class)->getPermissions();
        $author->can('default.users.update');
        $store = app(PermissionRegistrar::class)->getCacheRepository();
        DB::table(config('permission.table_names.role_has_permissions'))->delete();
        $store->forget(config('permission.cache.key'));
    }],
    'the author lost the role' => [fn (User $author) => $author->removeRole($author->roles()->sole())],
    'the account is no longer active' => [fn (User $author) => DB::table('users')->where('id', $author->id)->update(['valid_from' => now()->subYear(), 'valid_to' => now()->subDay()])],
    'the account is in the bin' => [fn (User $author) => DB::table('users')->where('id', $author->id)->update(['deleted_at' => now()])],
]);

it('stops between two chunks when the author loses a permission meanwhile', function (): void {
    Schema::create('stub_widgets', static function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->string('name');
        $table->timestamps();
    });
    $author = ImportTestKit::person('default.stub_widgets.insert', 'default.stub_widgets.update');
    app(EntityImporterRegistry::class)->register(new DeclaredWidgetImporter(import: function (array $row, $context) use ($author) {
        if ($row['code'] === 'c200') {
            Unattended::run(static fn () => $author->roles()->sole()->revokePermissionTo('default.stub_widgets.update'));
        }

        return new StubWidgetImporter()->import($row, $context);
    }));
    $rows = implode("\n", array_map(static fn (int $number): string => "c{$number},Name", range(1, 250)));
    $session = ImportTestKit::session($author, 'stub.declared', "code,name\n{$rows}\n");

    ProcessImportSessionJob::dispatch($session->id);
    ImportTestKit::work();

    expect($session->fresh()->status)->toBe(ImportSessionStatus::Failed)
        ->and($session->fresh()->processed_rows)->toBe(200)
        ->and(StubWidget::query()->count())->toBe(200);
});

it('does not run a session without an author', function (): void {
    $session = ImportTestKit::session(null, 'core.user', newUserCsv());
    ProcessImportSessionJob::dispatch($session->id);
    ImportTestKit::work();

    expect($session->fresh()->status)->toBe(ImportSessionStatus::Failed)
        ->and(User::query()->where('email', 'ada@example.test')->exists())->toBeFalse();
});

it('answers for the session of another as for one that does not exist', function (): void {
    Queue::fake();
    $session = ImportTestKit::session(ImportTestKit::userOperator('select', 'insert', 'update'), 'core.user', newUserCsv());
    ImportRowError::factory()->create(['import_session_id' => $session->id]);
    ImportTestKit::signIn(ImportTestKit::userOperator('select', 'insert', 'update'));

    foreach ([
        ['GET', '', []],
        ['GET', '/preview', []],
        ['PUT', '/mapping', ['mapping' => ['name' => 'name']]],
        ['PUT', '/mapping', []],
        ['POST', '/run', []],
        ['GET', '/errors', []],
    ] as [$method, $path, $body]) {
        $theirs = $this->json($method, IMPORTS . "/{$session->id}{$path}", $body)->assertNotFound();
        $missing = $this->json($method, IMPORTS . "/987654{$path}", $body)->assertNotFound();

        expect(str_replace((string) $session->id, '987654', (string) $theirs->json('message')))->toBe($missing->json('message'));
    }

    Queue::assertNothingPushed();
});

it('opens the session of another, and one without an author, to a superadmin only', function (Closure $author): void {
    $session = ImportTestKit::session($author(), 'core.user', newUserCsv());

    ImportTestKit::signIn(ImportTestKit::userOperator('select', 'insert', 'update'));
    $this->getJson(IMPORTS . "/{$session->id}")->assertNotFound();

    ImportTestKit::signIn(ImportTestKit::superAdmin());
    $this->getJson(IMPORTS . "/{$session->id}")->assertOk();
    $this->getJson(IMPORTS . "/{$session->id}/preview")->assertOk();
    $this->get(IMPORTS . "/{$session->id}/errors")->assertOk();
})->with([
    'of another' => [fn (): User => ImportTestKit::userOperator('insert', 'update')],
    'without an author' => [fn (): ?User => null],
]);

it('runs the session of another with the permissions of its author', function (): void {
    $author = ImportTestKit::userOperator('select', 'insert', 'update');
    ImportTestKit::narrow($author, 'default.users.update', 'name', 'Mine');
    $hidden = User::factory()->create(['name' => 'Theirs']);
    $session = ImportTestKit::session($author, 'core.user', "name,email\nChanged,{$hidden->email}\n");
    ImportTestKit::signIn(ImportTestKit::superAdmin());

    $this->postJson(IMPORTS . "/{$session->id}/run")->assertOk();
    ImportTestKit::work();

    expect($session->fresh()->failed_rows)->toBe(1)
        ->and($session->fresh()->user_id)->toBe($author->id)
        ->and($hidden->fresh()->name)->toBe('Theirs');
});

it('does not run a session whose author may not import, nor one without an author, for a superadmin', function (Closure $author): void {
    Queue::fake();
    $session = ImportTestKit::session($author(), 'core.user', newUserCsv());
    ImportTestKit::signIn(ImportTestKit::superAdmin());

    $this->postJson(IMPORTS . "/{$session->id}/run")->assertForbidden();

    Queue::assertNothingPushed();
    expect($session->fresh()->status)->toBe(ImportSessionStatus::Draft);
})->with([
    'an author without the permissions' => [fn (): User => ImportTestKit::userOperator('insert')],
    'no author' => [fn (): ?User => null],
]);

it('lists only the entities the person may import', function (): void {
    $keys = fn (): array => array_column($this->getJson(IMPORTS . '/entities')->assertOk()->json('data'), 'key');

    ImportTestKit::signIn(ImportTestKit::userOperator('select', 'insert'));
    expect($keys())->toBe([]);

    ImportTestKit::signIn(ImportTestKit::userOperator('insert', 'update'));
    expect($keys())->toBe(['core.user']);

    ImportTestKit::signIn(ImportTestKit::superAdmin());
    expect($keys())->toBe(array_keys(app(EntityImporterRegistry::class)->all()));
});

it('answers for an entity that is not registered as for one the person may not import', function (): void {
    ImportTestKit::signIn(ImportTestKit::userOperator());
    $upload = fn (string $entity) => $this->postJson(IMPORTS, ['file' => ImportTestKit::file(newUserCsv()), 'entity_key' => $entity]);

    expect($upload('no.such')->assertForbidden()->json('message'))->toBe($upload('core.user')->assertForbidden()->json('message'));

    $this->postJson(IMPORTS, ['file' => ImportTestKit::file(newUserCsv())])->assertUnprocessable()->assertJsonValidationErrors('entity_key');
    ImportTestKit::signIn(ImportTestKit::superAdmin());
    $upload('no.such')->assertUnprocessable()->assertJsonValidationErrors('entity_key');
});

it('imports for a third party that names its model', function (): void {
    ImportTestKit::permission('default.stub_widgets.insert');
    app(EntityImporterRegistry::class)->register(new DeclaredWidgetImporter);
    $upload = fn () => $this->postJson(IMPORTS, ['file' => ImportTestKit::file("code,name\na,Alpha\n"), 'entity_key' => 'stub.declared']);

    ImportTestKit::signIn(ImportTestKit::person('default.stub_widgets.insert'));
    $upload()->assertForbidden();
    ImportTestKit::signIn(ImportTestKit::person('default.stub_widgets.insert', 'default.stub_widgets.update'));
    $upload()->assertCreated();
});

it('keeps an importer whose table is not known to superadmins', function (): void {
    app(EntityImporterRegistry::class)->register(new StubWidgetImporter);
    $upload = fn () => $this->postJson(IMPORTS, ['file' => ImportTestKit::file("code,name\na,Alpha\n"), 'entity_key' => 'stub.widget']);

    ImportTestKit::signIn(ImportTestKit::person('default.stub_widgets.insert', 'default.stub_widgets.update'));
    $upload()->assertForbidden();
    ImportTestKit::signIn(ImportTestKit::superAdmin());
    $upload()->assertCreated();
});

it('keeps an importer that names no usable model to superadmins, and lists the other entities to everybody', function (string $model): void {
    app(EntityImporterRegistry::class)->register(new DeclaredWidgetImporter($model));
    $entities = fn (): array => array_column($this->getJson(IMPORTS . '/entities')->assertOk()->json('data'), 'key');
    Log::spy();

    ImportTestKit::signIn(ImportTestKit::userOperator('insert', 'update'));
    expect($entities())->toBe(['core.user']);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['entity_key'] === 'stub.declared');

    ImportTestKit::signIn(ImportTestKit::superAdmin());
    expect($entities())->toContain('stub.declared');
})->with([
    'a class that does not exist' => ['Laraplate\\Core\\Models\\NoSuchModel'],
    'nothing' => [''],
    'a class that is no model' => [stdClass::class],
    'an abstract model' => [Taxonomy::class],
]);

it('knows the table of every importer registered by Core and the installed modules', function (): void {
    $importers = app(EntityImporterRegistry::class)->all();
    expect($importers)->not->toBe([]);

    foreach ($importers as $key => $importer) {
        expect(app(Laraplate\Core\Import\Support\ImportTargetResolver::class)->modelOf($importer))
            ->toBeInstanceOf(Illuminate\Database\Eloquent\Model::class, "The importer [{$key}] names no model.");
    }
});

it('leaves an account as it is when the author may not import users', function (array $operations): void {
    $account = User::factory()->create(['name' => 'Before']);
    $author = ImportTestKit::userOperator(...$operations);
    $session = ImportTestKit::session($author, 'core.user', "name,email\nAfter,{$account->email}\n");
    ImportTestKit::signIn($author);
    $this->postJson(IMPORTS . "/{$session->id}/run")->assertForbidden();

    // The job asks by itself.
    ProcessImportSessionJob::dispatch($session->id);
    ImportTestKit::work();

    expect($session->fresh()->status)->toBe(ImportSessionStatus::Failed)
        ->and($account->fresh()->name)->toBe('Before');
})->with('people who may not import users');

it('does not open the sessions and their reports to the writes of the CRUD', function (string $entity): void {
    $person = ImportTestKit::person("default.core_{$entity}.select", "default.core_{$entity}.insert", "default.core_{$entity}.update", "default.core_{$entity}.forceDelete");
    $session = ImportTestKit::session($person, 'core.user', newUserCsv());
    $error = ImportRowError::factory()->create(['import_session_id' => $session->id]);
    $id = $entity === 'import_sessions' ? $session->id : $error->id;
    ImportTestKit::signIn($person);
    $address = static fn (string $verb): string => route('core.crud.' . $verb, ['module' => 'core', 'entity' => $entity]);

    $this->patchJson($address('replace'), ['id' => $id])->assertForbidden();
    $this->postJson($address('insert'), [])->assertForbidden();
    $this->deleteJson($address('delete'), ['id' => $id])->assertForbidden();
})->with(['import_sessions', 'import_row_errors']);
