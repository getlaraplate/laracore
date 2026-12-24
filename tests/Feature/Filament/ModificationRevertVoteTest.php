<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\RevertMode;
use Laraplate\Core\Filament\Resources\Modifications\Pages\ListModifications;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Tests\Stubs\Versioning\VersionedApprovalDocument;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

/*
 * An approver whose vote applies a revert the record no longer allows: the vote rolls back, the request stays pending,
 * and the panel says why instead of failing.
 */

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    config()->set('versionable.version_model', Version::class);

    Schema::create(VersionedApprovalDocument::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->timestamps();
    });
    VersionedApprovalDocument::$operations = null;

    $this->document = VersionedApprovalDocument::query()->create(['title' => 'First']);
    $this->target = (int) $this->document->currentRevision();
    $this->document->update(['title' => 'Second']);
    $this->expected = (int) $this->document->currentRevision();

    if (! class_exists(App\Models\User::class)) {
        class_alias(User::class, App\Models\User::class);
    }

    /** @var App\Models\User $superadmin */
    $superadmin = App\Models\User::query()->create(User::factory()->raw());
    $superadmin->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));
    $this->superadmin = $superadmin;
});

afterEach(function (): void {
    VersionedApprovalDocument::$operations = null;
    Schema::dropIfExists(VersionedApprovalDocument::TABLE);
});

it('keeps the vote unrecorded and says why when the approved revert no longer applies', function (): void {
    HttpContext::pretendHttpRequest();
    Auth::login(User::factory()->create());
    $modification = $this->document->revertToRevision($this->target, $this->expected, RevertMode::Scalar)->pendingRequest;

    Auth::login($this->superadmin);
    VersionedApprovalDocument::query()->findOrFail($this->document->getKey())->update(['title' => 'Third']);

    $this->actingAs($this->superadmin);

    Livewire::test(ListModifications::class)
        ->callTableAction('approve', $modification, ['reason' => 'Looks right'])
        ->assertNotified('The vote was not recorded');

    expect($this->document->fresh()->title)->toBe('Third')
        ->and($modification->fresh()?->active)->toBeTrue()
        ->and($modification->fresh()?->approvals()->count())->toBe(0);
});
