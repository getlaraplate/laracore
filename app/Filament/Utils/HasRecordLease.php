<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Locking\Locked;
use Laraplate\Core\Models\User;

/**
 * Takes an editorial lease when an edit page is opened, and says so when somebody else holds one.
 *
 * Opening the edit page is a statement of intent — Filament keeps viewing on its own page — so the
 * lease is taken here rather than on the first keystroke. There is no reliable "left the page" hook
 * in a SPA-ish panel, so only deleting the record releases it explicitly: otherwise the deadline
 * does. The client is the panel itself, which reopens the page and takes a fresh lease if the old
 * one lapsed.
 *
 * When the record is already held, the page does not decide for the user. It asks: cancel and go
 * back to the list, or open read-only. Opening read-only is genuinely read-only — the whole schema
 * is disabled — because letting somebody type into a form whose save the lock guard will refuse is
 * the one outcome worth ruling out.
 *
 * @phpstan-require-extends \Filament\Resources\Pages\EditRecord
 */
trait HasRecordLease
{
    use KeepsDeletedRecordsReadOnly;

    /**
     * Set when the record is held by somebody else, or frozen. Livewire-public so it survives the
     * round trip that closes the modal.
     */
    public bool $record_is_read_only = false;

    private bool $record_was_live = false;

    public function form(Schema $schema): Schema
    {
        return parent::form($schema)->disabled(fn (): bool => $this->record_is_read_only || $this->showsDeletedRecord());
    }

    public function bootedHasRecordLease(): void
    {
        $this->record_was_live = ! $this->showsDeletedRecord();
    }

    /**
     * Who deletes the record from its page is done with it: the lease goes too, or it would refuse the restore to a
     * colleague until it lapses.
     */
    public function dehydrateHasRecordLease(): void
    {
        $record = $this->record;
        $user = Auth::user();

        if (! $this->record_was_live || ! $this->showsDeletedRecord() || ! $record instanceof ILockableModel || ! $user instanceof User) {
            return;
        }

        $locked = new Locked();

        if ($locked->usesHasLocks($record) && $locked->canBeUnlocked($record) && $record->isLockedBy($user) && ! $this->isHeldOnPurpose($record, $user)) {
            $record->unlock();
        }
    }

    /**
     * The choice offered when the record is not available for editing.
     *
     * Resolved by name from {@see \Filament\Actions\Concerns\InteractsWithActions::mountAction()},
     * which looks for a `<name>Action` method on the page.
     */
    public function recordHeldWarningAction(): Action
    {
        return Action::make('recordHeldWarning')
            ->modalHeading(__('app.locking.held.heading'))
            ->modalDescription(fn (): ?string => self::describeLockOf($this->getRecord()))
            ->modalSubmitActionLabel(__('app.locking.held.open_read_only'))
            ->modalCancelAction(fn (Action $action): Action => $action
                ->label(__('app.locking.held.cancel'))
                ->url(static::getResource()::getUrl('index')))
            // The choice has to be made: no dismissing it by clicking away or hitting the corner.
            ->closeModalByClickingAway(false)
            ->modalCloseButton(false)
            ->action(static fn (): null => null);
    }

    /**
     * Called by {@see \Filament\Resources\Pages\EditRecord::fillFormWithDataAndCallHooks()} once the
     * record is resolved and the form filled. A deleted record is not opened for editing, so it takes no lease.
     */
    protected function afterFill(): void
    {
        // Asked again at every fill: the page may have been opened while somebody else held the record.
        $this->record_is_read_only = false;
        $record = $this->getRecord();

        if ($this->showsDeletedRecord() || ! $record instanceof ILockableModel || new Locked()->doesNotUseHasLocks($record)) {
            return;
        }

        $user = Auth::user();

        if ($record->isLocked() && ! ($user instanceof User && $record->isLockedBy($user))) {
            $this->record_is_read_only = true;
            $this->mountAction('recordHeldWarning');

            return;
        }

        if (! $user instanceof User) {
            // A lease with no owner would be a freeze, blocking the record for everybody. Better no
            // lease at all than the wrong one.
            return;
        }

        // Without the right to lock the record, as for an account that holds more, the page writes what it may without.
        if (! $this->isHeldOnPurpose($record, $user) && resolve(PrivilegeGuard::class)->allows($record, 'lock')) {
            $record->lockBy($user, $this->leaseDeadline());
        }
    }

    /**
     * An own lock that lasts longer than a lease was put there on purpose: it is neither shortened when the page is
     * opened nor taken off when the record is deleted.
     */
    private function isHeldOnPurpose(ILockableModel&Model $record, User $user): bool
    {
        if (! $record->isLockedBy($user)) {
            return false;
        }

        $until = $record->getAttribute(new Locked()->lockedUntilColumn());

        return ! $until instanceof CarbonInterface || $until->isAfter($this->leaseDeadline());
    }

    private function leaseDeadline(): CarbonInterface
    {
        return now()->addSeconds(new Locked()->leaseTtl());
    }
}
