<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Filament\Resources\Roles\Pages\ListRoles;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcome;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcomeStatus;
use Laraplate\Core\Tests\Stubs\Approvals\SoftDeletableApprovalModel;
use Laraplate\Core\Tests\Stubs\Filament\BulkOutcomeHost;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
});

/**
 * @return Collection<int, SoftDeletableApprovalModel>
 */
function bulkOutcomeApprovalRecords(int $count): Collection
{
    Schema::create('approvals_soft_stub', function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->timestamps();
        $table->softDeletes();
        $table->boolean('is_deleted')->storedAs('deleted_at IS NOT NULL');
    });
    SoftDeletableApprovalModel::$operations = null;
    SoftDeletableApprovalModel::$approvers = null;
    $records = collect(range(1, $count))->map(static fn (int $i): SoftDeletableApprovalModel => SoftDeletableApprovalModel::query()->create(['name' => 'record ' . $i]));
    HttpContext::pretendHttpRequest();
    Auth::login(User::factory()->create());

    return $records;
}

afterEach(fn () => Schema::dropIfExists('approvals_soft_stub'));

it('classifies each record as applied, captured or refused', function (): void {
    $records = bulkOutcomeApprovalRecords(3);

    $outcomes = BulkOutcomeHost::runPerRecord($records, null, static function (SoftDeletableApprovalModel $record): ?bool {
        return match ($record->name) {
            'record 1' => true,
            'record 2' => $record->delete(),
            default => throw new LockedModelException('Locked by Ada'),
        };
    });

    expect(array_map(static fn (BulkOutcome $outcome): array => $outcome->toArray(), $outcomes))->toBe([
        ['id' => $records[0]->getKey(), 'status' => 'applied'],
        ['id' => $records[1]->getKey(), 'status' => 'captured'],
        ['id' => $records[2]->getKey(), 'status' => 'refused', 'error' => 'Locked by Ada'],
    ]);
});

it('keeps applying after a record is refused', function (): void {
    $records = bulkOutcomeApprovalRecords(3);
    $visited = [];

    $outcomes = BulkOutcomeHost::runPerRecord($records, null, static function (SoftDeletableApprovalModel $record) use (&$visited): bool {
        $visited[] = $record->name;

        if ($record->name === 'record 2') {
            throw new LockedModelException('Locked by Ada');
        }

        return true;
    });

    expect($visited)->toBe(['record 1', 'record 2', 'record 3'])
        ->and(array_map(static fn (BulkOutcome $outcome): string => $outcome->status->value, $outcomes))->toBe(['applied', 'refused', 'applied']);
});

it('refuses with a reason the records the caller may not act on', function (): void {
    $records = bulkOutcomeApprovalRecords(2);
    $applied = [];

    $outcomes = BulkOutcomeHost::runPerRecord(
        $records,
        null,
        static function (SoftDeletableApprovalModel $record) use (&$applied): bool {
            $applied[] = $record->name;

            return true;
        },
        static fn (SoftDeletableApprovalModel $record): ?string => $record->name === 'record 2' ? 'Not yours' : null,
    );

    expect($applied)->toBe(['record 1'])
        ->and(array_map(static fn (BulkOutcome $outcome): array => $outcome->toArray(), $outcomes))->toBe([
            ['id' => $records[0]->getKey(), 'status' => 'applied'],
            ['id' => $records[1]->getKey(), 'status' => 'refused', 'error' => 'Not yours'],
        ]);
});

it('reports an unexpected failure of one record as a refusal and goes on with the others', function (): void {
    $records = bulkOutcomeApprovalRecords(3);
    $failing = $records->first()->getKey();

    $outcomes = BulkOutcomeHost::runPerRecord($records, null, static function (Model $record) use ($failing): bool {
        throw_if($failing === $record->getKey(), RuntimeException::class, 'disk full');

        return true;
    });

    expect(array_map(static fn (BulkOutcome $outcome): string => $outcome->status->value, $outcomes))->toBe(['refused', 'applied', 'applied'])
        ->and($outcomes[0]->error)->not->toContain('disk full');
});

it('lists applied, captured and refused records in one notification', function (): void {
    $notification = BulkOutcomeHost::bulkOutcomeNotification([
        new BulkOutcome(1, BulkOutcomeStatus::Applied),
        new BulkOutcome(2, BulkOutcomeStatus::Captured),
        new BulkOutcome(3, BulkOutcomeStatus::Refused, 'Locked by Ada'),
    ]);

    expect($notification->getTitle())->toBe(__('app.messages.bulkOutcomePartial'))
        ->and((string) $notification->getBody())->toContain('1 ' . __('app.messages.bulkOutcomeApplied'))
        ->toContain('1 ' . __('app.messages.bulkOutcomeCaptured'))
        ->toContain('1 ' . __('app.messages.bulkOutcomeRefused'))
        ->toContain('#3: Locked by Ada');
});

it('caps the refusal reasons at ten and counts the rest', function (): void {
    $outcomes = array_map(static fn (int $id): BulkOutcome => new BulkOutcome($id, BulkOutcomeStatus::Refused, 'reason ' . $id), range(1, 12));

    $body = (string) BulkOutcomeHost::bulkOutcomeNotification($outcomes)->getBody();

    expect($body)->toContain('#10: reason 10')
        ->not->toContain('#11: reason 11')
        ->toContain(__('app.messages.bulkOutcomeMore', ['count' => 2]));
});

it('reports a frozen record as refused with the reason, not as applied', function (): void {
    $user = User::factory()->create();
    $user->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));
    $this->actingAs($user);
    $frozen = Role::query()->create(['name' => 'bulk_frozen_' . uniqid(), 'guard_name' => 'web']);
    $frozen->lock();
    $free = Role::query()->create(['name' => 'bulk_free_' . uniqid(), 'guard_name' => 'web']);

    Livewire::test(ListRoles::class)
        ->callTableBulkAction('freeze', [$frozen, $free])
        ->assertNotified(__('app.messages.bulkOutcomePartial'));

    expect($free->fresh()->isLocked())->toBeTrue();
});

it('puts each line of the notification on its own row and escapes a reason', function (): void {
    $notification = BulkOutcomeHost::bulkOutcomeNotification([
        new BulkOutcome(1, BulkOutcomeStatus::Applied),
        new BulkOutcome(3, BulkOutcomeStatus::Refused, 'Locked by <b>Ada</b>'),
    ]);

    expect($notification->getBody())->toContain('1 ' . __('app.messages.bulkOutcomeApplied') . '<br>')
        ->toContain('#3: Locked by &lt;b&gt;Ada&lt;/b&gt;');
});
