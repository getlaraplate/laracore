<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Modules\Core\Enums\VersionChangeType;
use Modules\Core\Filament\Pages\DeletedRecords;
use Modules\Core\Models\Role;
use Modules\Core\Models\User;
use Modules\Core\Models\Version;
use Modules\Core\Models\VersionSet;
use Modules\Core\Tests\Stubs\Versioning\TranslatedDocument;
use Modules\Core\Tests\Stubs\Versioning\TranslatedDocumentTranslation;

/*
 * The deleted records page lists the snapshots of records deleted for good and recovers one, for superadmins only
 * (D29, D63).
 */

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);
    config()->set('core.hard_deletes.expiration_days', 30);

    Schema::create(TranslatedDocument::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('code')->nullable();
        $table->unsignedInteger('lock_version')->default(1);
        $table->timestamps();
    });
    Schema::create(TranslatedDocumentTranslation::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->foreignId('translated_document_id')->constrained(TranslatedDocument::TABLE)->cascadeOnDelete();
        $table->string('locale');
        $table->string('title')->nullable();
        $table->string('body')->nullable();
        $table->timestamps();
    });

    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Schema::dropIfExists(TranslatedDocumentTranslation::TABLE);
    Schema::dropIfExists(TranslatedDocument::TABLE);
});

function deleted_records_superadmin(): User
{
    $superadmin = User::factory()->create(['timezone' => null]);
    $superadmin->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));

    return $superadmin;
}

/**
 * Deletes a document for good and returns the root `deleted` row of its snapshot.
 */
function deleted_records_snapshot_row(string $code): Version
{
    $document = TranslatedDocument::query()->create(['code' => $code]);
    $id = $document->getKey();
    $document->delete();

    return Version::query()
        ->where('change_type', VersionChangeType::Deleted->value)
        ->whereNull('relation_path')
        ->where('versionable_id', $id)
        ->sole();
}

it('lists the snapshots of records deleted for good to a superadmin', function (): void {
    $first = deleted_records_snapshot_row('first');
    $second = deleted_records_snapshot_row('second');
    $this->actingAs(deleted_records_superadmin());

    Livewire::test(DeletedRecords::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$second, $first], inOrder: true)
        ->assertSee('second');
});

it('is closed to anybody but a superadmin', function (): void {
    deleted_records_snapshot_row('hidden');
    $this->actingAs(User::factory()->create(['timezone' => null]));

    expect(DeletedRecords::canAccess())->toBeFalse();

    Livewire::test(DeletedRecords::class)->assertForbidden();
});

it('recovers a record and drops its row from the page', function (): void {
    $row = deleted_records_snapshot_row('back');
    $id = $row->versionable_id;
    $this->actingAs(deleted_records_superadmin());

    Livewire::test(DeletedRecords::class)
        ->callTableAction('recover', $row)
        ->assertNotified()
        ->assertCanNotSeeTableRecords([$row]);

    expect(TranslatedDocument::query()->withoutGlobalScopes()->whereKey($id)->toBase()->value('code'))->toBe('back');
});

it('shows a refusal and writes nothing when the key is taken', function (): void {
    $row = deleted_records_snapshot_row('taken');
    $id = (int) $row->versionable_id;
    TranslatedDocument::query()->toBase()->insert(['id' => $id, 'code' => 'squatter', 'lock_version' => 1]);
    $this->actingAs(deleted_records_superadmin());

    Livewire::test(DeletedRecords::class)
        ->callTableAction('recover', $row)
        ->assertNotified();

    expect(TranslatedDocument::query()->withoutGlobalScopes()->whereKey($id)->toBase()->value('code'))->toBe('squatter')
        ->and(VersionSet::query()->whereKey($row->version_set_id)->exists())->toBeTrue();
});

it('tells the superadmin that the record is gone when the purge removed its snapshot while the page was open', function (): void {
    $row = deleted_records_snapshot_row('purged');
    $this->actingAs(deleted_records_superadmin());

    $page = Livewire::test(DeletedRecords::class)->mountTableAction('recover', $row);
    VersionSet::query()->whereKey($row->version_set_id)->delete();

    $page->callMountedTableAction()->assertNotified();

    expect(TranslatedDocument::query()->withoutGlobalScopes()->whereKey($row->versionable_id)->exists())->toBeFalse();
});

