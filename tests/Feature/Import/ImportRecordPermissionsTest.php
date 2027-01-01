<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Authorization\ActingAs;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Import\Enums\ImportRowOutcome;
use Laraplate\Core\Import\Enums\ImportSessionStatus;
use Laraplate\Core\Import\Support\EntityImporterRegistry;
use Laraplate\Core\Import\Support\ImportRunner;
use Laraplate\Core\Jobs\ProcessImportSessionJob;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Approvals\SoftDeletableApprovalModel;
use Laraplate\Core\Tests\Stubs\Approvals\TranslatedApprovalModel;
use Laraplate\Core\Tests\Stubs\Approvals\TranslatedApprovalModelTranslation;
use Laraplate\Core\Tests\Stubs\Approvals\TranslatedApprovalRole;
use Laraplate\Core\Tests\Support\Import\DeclaredWidgetImporter;
use Laraplate\Core\Tests\Support\Import\ImportTestKit;

/*
 * What the CRUD refuses to a person for one record is a failed row of their import: the other rows go on, and the
 * report says the same words whatever the reason.
 */

const ROW_REFUSED = 'This row could not be imported: your permissions do not allow it, or the record is locked or its change needs an approval.';

beforeEach(function (): void {
    Storage::fake('local');
    config(['queue.default' => 'database', 'core.auth.email_verification.enabled' => false]);

    foreach (['select', 'insert', 'update', 'restore', 'publish'] as $operation) {
        ImportTestKit::permission('default.users.' . $operation);
    }
});

/**
 * Runs the file through a worker for the author and returns the finished session.
 */
function importThroughWorker(User $author, string $csv, string $entity = 'core.user'): ImportSession
{
    $session = ImportTestKit::session($author, $entity, $csv);
    ProcessImportSessionJob::dispatch($session->id);
    ImportTestKit::work();

    return $session->refresh();
}

/**
 * Registers an importer of users that does this to the user whose id is the code of the row.
 */
function importUsersWith(Closure $change): void
{
    app(EntityImporterRegistry::class)->register(new DeclaredWidgetImporter(User::class, function (array $row) use ($change): ImportRowOutcome {
        $change(User::query()->withoutGlobalScopes()->findOrFail((int) $row['code']));

        return ImportRowOutcome::Updated;
    }));
}

function expectOneRefusedRow(ImportSession $session): void
{
    expect($session->status)->toBe(ImportSessionStatus::Completed)
        ->and($session->failed_rows)->toBe(1)
        ->and($session->rowErrors()->sole()->errors)->toBe(['_' => [ROW_REFUSED]]);
}

/**
 * A record with a title and the role `kept`, stored in tables of their own, and an importer that changes it.
 */
function recordWithParts(Closure $change): TranslatedApprovalModel
{
    Schema::create(TranslatedApprovalModel::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('code')->nullable();
        $table->timestamp('locked_at')->nullable();
        $table->unsignedBigInteger('locked_user_id')->nullable();
        $table->timestamp('locked_until')->nullable();
        $table->timestamps();
    });
    Schema::create(TranslatedApprovalModelTranslation::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->foreignId('translated_approval_model_id');
        $table->string('locale');
        $table->string('title')->nullable();
        $table->timestamps();
    });
    Schema::create(TranslatedApprovalRole::TABLE, function (Blueprint $table): void {
        $table->foreignId('record_id');
        $table->foreignId('role_id');
    });

    foreach (['select', 'insert', 'update', 'approve'] as $operation) {
        ImportTestKit::permission('default.' . TranslatedApprovalModel::TABLE . '.' . $operation);
    }

    app(EntityImporterRegistry::class)->register(new DeclaredWidgetImporter(TranslatedApprovalModel::class, function (array $row) use ($change): ImportRowOutcome {
        $change(TranslatedApprovalModel::query()->withoutGlobalScopes()->find((int) $row['code']) ?? new TranslatedApprovalModel);

        return ImportRowOutcome::Updated;
    }));

    $record = TranslatedApprovalModel::query()->create(['code' => 'r']);
    $record->setTranslation('en', ['title' => 'Before']);
    $record->roles()->attach(Role::findOrCreate('kept', 'web'));

    return $record;
}

/**
 * Who may import the records of {@see recordWithParts()}, with the other operations given.
 */
function authorOfParts(string ...$operations): User
{
    return ImportTestKit::person(PermissionName::forClass(Role::class, 'select'), ...array_map(
        static fn (string $operation): string => 'default.' . TranslatedApprovalModel::TABLE . '.' . $operation,
        ['select', 'insert', 'update', ...$operations],
    ));
}

/**
 * @return array{0: string|null, 1: list<string>}
 */
function partsOf(TranslatedApprovalModel $record): array
{
    return [$record->translations()->where('locale', 'en')->value('title'), $record->roles()->orderBy('name')->pluck('name')->all()];
}

dataset('changes of the parts of a record', [
    'its title' => [fn (TranslatedApprovalModel $record) => $record->setTranslation('en', ['title' => 'After']), ['After', ['kept']]],
    'its title, saved with it' => [function (TranslatedApprovalModel $record): void {
        $record->title = 'After';
        $record->save();
    }, ['After', ['kept']]],
    'its title, saved on its own' => [fn (TranslatedApprovalModel $record) => $record->translations()->sole()->update(['title' => 'After']), ['After', ['kept']]],
    'a role attached' => [fn (TranslatedApprovalModel $record) => $record->roles()->attach(Role::findOrCreate('added', 'web')), ['Before', ['added', 'kept']]],
    'a role detached' => [fn (TranslatedApprovalModel $record) => $record->roles()->sync([]), ['Before', []]],
]);

it('refuses the row of a record out of the reach of the author and imports the others', function (): void {
    $author = ImportTestKit::userOperator('select', 'insert', 'update');
    ImportTestKit::narrow($author, 'default.users.update', 'name', 'Mine');
    $mine = User::factory()->create(['name' => 'Mine']);
    $hidden = User::factory()->create(['name' => 'Theirs']);

    $session = importThroughWorker($author, "name,email\nX,{$hidden->email}\nY,{$mine->email}\nZ,new@example.test\n");

    expectOneRefusedRow($session);
    expect($session->rowErrors()->sole()->row_number)->toBe(1)
        ->and([$session->updated_rows, $session->created_rows])->toBe([1, 1])
        ->and($hidden->fresh()->name)->toBe('Theirs')
        ->and($mine->fresh()->name)->toBe('Y');
});

it('refuses the row of an existing record to who may not read the table, as the CRUD does', function (): void {
    $user = User::factory()->create(['name' => 'Before']);

    $session = importThroughWorker(ImportTestKit::userOperator('insert', 'update'), "name,email\nAfter,{$user->email}\n");

    expectOneRefusedRow($session);
    expect($user->fresh()->name)->toBe('Before');
});

it('refuses the row of a record locked by somebody else and writes the one the author holds', function (bool $own): void {
    $author = ImportTestKit::userOperator('select', 'insert', 'update');
    $user = User::factory()->create(['name' => 'Before']);
    $user->newQueryWithoutScopes()->whereKey($user->getKey())->toBase()->update([
        'locked_at' => now(),
        'locked_user_id' => $own ? $author->id : User::factory()->create()->id,
    ]);

    $session = importThroughWorker($author, "name,email\nAfter,{$user->email}\n");

    $own ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
    expect($user->fresh()->name)->toBe($own ? 'After' : 'Before');
})->with(['by somebody else' => [false], 'by the author' => [true]]);

it('asks restore to take a record out of the bin', function (array $operations, bool $allowed, bool $quietly): void {
    $user = User::factory()->create();
    $user->newQueryWithoutScopes()->whereKey($user->getKey())->toBase()->update(['deleted_at' => now()]);
    importUsersWith(function (User $user) use ($quietly): void {
        if ($quietly) {
            $user->reviveInMemory();
            $user->save();

            return;
        }

        $user->restore();
    });

    $session = importThroughWorker(ImportTestKit::userOperator(...$operations), "code\n{$user->id}\n", 'stub.declared');

    $allowed ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
    expect(User::query()->withoutGlobalScopes()->find($user->id)->deleted_at === null)->toBe($allowed);
})->with([
    'without restore' => [['select', 'insert', 'update'], false],
    'with restore' => [['select', 'insert', 'update', 'restore'], true],
])->with(['restored' => [false], 'revived and saved' => [true]]);

it('asks publish to change the validity of a record', function (array $operations, bool $allowed): void {
    $user = User::factory()->create();
    importUsersWith(function (User $user): void {
        $user->valid_from = now()->subYear();
        $user->save();
    });

    $session = importThroughWorker(ImportTestKit::userOperator(...$operations), "code\n{$user->id}\n", 'stub.declared');

    $allowed ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
})->with([
    'without publish' => [['select', 'insert', 'update'], false],
    'with publish' => [['select', 'insert', 'update', 'publish'], true],
]);

it('attaches and detaches only the records the author can read', function (string $method, string $role, bool $allowed): void {
    $select = PermissionName::forClass(Role::class, 'select');
    $author = ImportTestKit::person('default.users.select', 'default.users.insert', 'default.users.update', $select);
    ImportTestKit::narrow($author, $select, 'name', 'visible');
    $target = Role::findOrCreate($role, 'web');
    $user = User::factory()->create();

    if ($method === 'detach') {
        $user->roles()->attach($target);
    }

    importUsersWith(fn (User $user) => $user->roles()->{$method}($target->getKey()));
    $session = importThroughWorker($author, "code\n{$user->id}\n", 'stub.declared');

    $allowed ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
    expect($user->roles()->count())->toBe(($method === 'attach') === $allowed ? 1 : 0);
})->with(['attach', 'detach'])->with(['a readable record' => ['visible', true], 'a hidden record' => ['hidden', false]]);

it('refuses the row of a change that needs an approval, and records no request', function (Closure $person, bool $allowed): void {
    Schema::create('approvals_soft_stub', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
        $table->softDeletes();
        $table->boolean('is_deleted')->storedAs('deleted_at IS NOT NULL');
    });
    $record = SoftDeletableApprovalModel::query()->create(['name' => 'Before']);
    app(EntityImporterRegistry::class)->register(new DeclaredWidgetImporter(SoftDeletableApprovalModel::class, function (array $row): ImportRowOutcome {
        SoftDeletableApprovalModel::query()->findOrFail((int) $row['code'])->update(['name' => 'After']);

        return ImportRowOutcome::Updated;
    }));

    $session = importThroughWorker($person(), "code\n{$record->id}\n", 'stub.declared');

    $allowed ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
    expect($record->fresh()->name)->toBe($allowed ? 'After' : 'Before')
        ->and(Modification::query()->count())->toBe(0);
})->with([
    'an author' => [fn (): User => ImportTestKit::person('default.approvals_soft_stub.insert', 'default.approvals_soft_stub.update'), false],
    'a superadmin' => [fn (): User => ImportTestKit::superAdmin(), true],
]);

it('asks for a change of the text or of the relations of a record the approval the record asks', function (Closure $change, array $after, Closure $person, bool $allowed): void {
    $record = recordWithParts($change);
    Role::findOrCreate('added', 'web');

    $session = importThroughWorker($person(), "code\n{$record->id}\n", 'stub.declared');

    $allowed ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
    expect(partsOf($record))->toBe($allowed ? $after : ['Before', ['kept']])
        ->and(Modification::query()->count())->toBe(0);
})->with('changes of the parts of a record')->with([
    'an author' => [fn (): User => authorOfParts(), false],
    'an author who approves' => [fn (): User => authorOfParts('approve'), true],
    'a superadmin' => [fn (): User => ImportTestKit::superAdmin(), true],
]);

it('refuses a change of the text or of the relations of a record locked by somebody else', function (Closure $change, array $after, bool $own): void {
    $record = recordWithParts($change);
    Role::findOrCreate('added', 'web');
    $author = authorOfParts('approve');
    $record->newQueryWithoutScopes()->whereKey($record->id)->toBase()->update([
        'locked_at' => now(),
        'locked_user_id' => $own ? $author->id : User::factory()->create()->id,
    ]);

    $session = importThroughWorker($author, "code\n{$record->id}\n", 'stub.declared');

    $own ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
    expect(partsOf($record))->toBe($own ? $after : ['Before', ['kept']]);
})->with('changes of the parts of a record')->with(['by somebody else' => [false], 'by the author' => [true]]);

it('refuses a change of the text or of the relations of a record whose deletion waits', function (Closure $change): void {
    $record = recordWithParts($change);
    Role::findOrCreate('added', 'web');
    TranslatedApprovalModel::captureOperation($record, Operation::Delete);

    expectOneRefusedRow(importThroughWorker(authorOfParts('approve'), "code\n{$record->id}\n", 'stub.declared'));
    expect(partsOf($record))->toBe(['Before', ['kept']]);
})->with('changes of the parts of a record');

it('refuses a change of the text or of the relations of a record out of the reach of the author', function (Closure $change): void {
    $record = recordWithParts($change);
    Role::findOrCreate('added', 'web');
    $author = authorOfParts('approve');
    ImportTestKit::narrow($author, 'default.' . TranslatedApprovalModel::TABLE . '.update', 'code', 'another');

    expectOneRefusedRow(importThroughWorker($author, "code\n{$record->id}\n", 'stub.declared'));
    expect(partsOf($record))->toBe(['Before', ['kept']]);
})->with('changes of the parts of a record');

it('writes the text and the relations of a new record with the record', function (): void {
    recordWithParts(function (TranslatedApprovalModel $record): void {
        $record->fill(['code' => 'new'])->save();
        $record->setTranslation('en', ['title' => 'New']);
        $record->save();
        $record->roles()->sync([Role::findByName('kept', 'web')->getKey()]);
    });
    $author = authorOfParts();
    ImportTestKit::narrow($author, 'default.' . TranslatedApprovalModel::TABLE . '.update', 'code', 'another');
    TranslatedApprovalModel::$operations = [Operation::Update];

    try {
        $session = importThroughWorker($author, "code\n0\n", 'stub.declared');
    } finally {
        TranslatedApprovalModel::$operations = null;
    }

    expect($session->updated_rows)->toBe(1)
        ->and(partsOf(TranslatedApprovalModel::query()->withoutGlobalScopes()->where('code', 'new')->sole()))->toBe(['New', ['kept']]);
});

it('writes the text in a locale the application does not have, with the approval the record asks', function (Closure $person, bool $allowed): void {
    $record = recordWithParts(fn (TranslatedApprovalModel $record) => $record->setTranslation('xx', ['title' => 'After']));
    expect(LocaleContext::getAvailable())->not->toContain('xx');

    $session = importThroughWorker($person(), "code\n{$record->id}\n", 'stub.declared');

    $allowed ? expect($session->updated_rows)->toBe(1) : expectOneRefusedRow($session);
    expect($record->translations()->where('locale', 'xx')->value('title'))->toBe($allowed ? 'After' : null);
})->with([
    'an author' => [fn (): User => authorOfParts(), false],
    'an author who approves' => [fn (): User => authorOfParts('approve'), true],
    'a superadmin' => [fn (): User => ImportTestKit::superAdmin(), true],
]);

it('imports a row that changes nothing of a record whose changes need an approval', function (): void {
    $record = recordWithParts(function (TranslatedApprovalModel $record): void {
        $record->save();
        $record->setTranslation('en', ['title' => 'Before']);
        $record->roles()->sync([Role::findByName('kept', 'web')->getKey()]);
    });

    expect(importThroughWorker(authorOfParts(), "code\n{$record->id}\n", 'stub.declared')->updated_rows)->toBe(1);
});

it('holds the password of the file to the rules of the CRUD', function (bool $existing): void {
    $author = ImportTestKit::userOperator('select', 'insert', 'update');
    $email = $existing ? User::factory()->create()->email : 'ada@example.test';

    $session = importThroughWorker($author, "name,email,password\nAda,{$email},short\n");

    $errors = $session->rowErrors()->sole()->errors;
    expect(array_keys($errors))->toBe(['password'])
        ->and(json_encode($errors))->not->toContain('short')
        ->and(User::query()->where('name', 'Ada')->exists())->toBeFalse();
})->with(['of a new user' => [false], 'of an existing one' => [true]]);

it('leaves the values of the hidden columns out of the report of a failed row', function (): void {
    $author = ImportTestKit::userOperator('select', 'insert', 'update');

    $session = importThroughWorker($author, "name,email,password\nAda,not-an-address,Chosen-Pass-123!\n");

    expect($session->rowErrors()->sole()->raw)->toBe(['name' => 'Ada', 'email' => 'not-an-address']);
    ImportTestKit::signIn($author);
    expect($this->get("/app/crud/imports/{$session->id}/errors")->assertOk()->streamedContent())
        ->toContain('not-an-address')->not->toContain('Chosen-Pass-123!');
});

it('writes a password that follows the rules', function (): void {
    $user = User::factory()->create();

    importThroughWorker(ImportTestKit::userOperator('select', 'insert', 'update'), "name,email,password\nAda,{$user->email},Chosen-Pass-123!\n");

    expect(Hash::check('Chosen-Pass-123!', $user->fresh()->password))->toBeTrue();
});

it('reports the rules a record breaks by field, and an unexpected error without its values', function (): void {
    $user = User::factory()->create();
    $taken = User::factory()->create();
    importUsersWith(function (User $user): void {
        $user->timezone = 'Nowhere/Never';
        $user->save();
    });
    $session = importThroughWorker(ImportTestKit::userOperator('select', 'insert', 'update'), "code\n{$user->id}\n", 'stub.declared');
    expect(array_keys($session->rowErrors()->sole()->errors))->toBe(['timezone']);

    importUsersWith(function (User $user) use ($taken): void {
        $user->newQueryWithoutScopes()->whereKey($user->getKey())->toBase()->update(['email' => $taken->email]);
    });
    $session = importThroughWorker(ImportTestKit::userOperator('select', 'insert', 'update'), "code\n{$user->id}\n", 'stub.declared');
    expect($session->rowErrors()->sole()->errors['_'][0])->not->toContain($taken->email)->not->toContain('update "users"');
});

it('imports as the system, with nobody signed in, when code runs a session itself', function (): void {
    $user = User::factory()->create(['name' => 'Before']);
    $session = ImportTestKit::session(null, 'core.user', "name,email\nAfter,{$user->email}\n");
    ImportTestKit::forgetTheRequest();

    app(ImportRunner::class)->process($session);

    expect($session->fresh()->updated_rows)->toBe(1)
        ->and($user->fresh()->name)->toBe('After');
});

it('gives the request back its person and its guard after acting as another', function (bool $fails): void {
    $person = ImportTestKit::userOperator();
    $author = ImportTestKit::userOperator();
    $this->actingAs($person, 'web');
    Auth::shouldUse('admin');
    $seen = null;

    try {
        ActingAs::run($author, 'web', function () use (&$seen, $fails): void {
            $seen = [Auth::id(), Auth::getDefaultDriver(), ActingAs::inProgress()];
            throw_if($fails, RuntimeException::class, 'stop');
        });
    } catch (RuntimeException) {
    }

    expect($seen)->toBe([$author->id, 'web', true])
        ->and(Auth::guard('web')->id())->toBe($person->id)
        ->and(Auth::getDefaultDriver())->toBe('admin')
        ->and(ActingAs::inProgress())->toBeFalse();
})->with(['when it ends' => [false], 'when it fails' => [true]]);
