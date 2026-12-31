<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Locking\Locked;
use Laraplate\Core\Models\User;
use Throwable;

/**
 * Asks who holds a record before the page restores it, deletes it or deletes it for good, and tells the user when the
 * lock refuses, instead of answering with a server error. A save finds out from the lock itself: the transaction of the
 * panel leaves nothing of it, and what was typed stays in the form.
 *
 * It comes with {@see HasRecords} for the lists and with {@see KeepsDeletedRecordsReadOnly} for the create and edit
 * pages. The bulk actions of {@see HasTable} ask in {@see ReportsBulkOutcome}, record by record.
 *
 * @phpstan-require-extends \Filament\Pages\Page
 */
trait ReportsLockRefusal
{
    /**
     * Every confirmed action of the page runs from here. One the user may not run is no longer mounted here.
     * It overrides the method of the page, without the attribute: a class that is not a page may use {@see HasRecords}.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function callMountedAction(array $arguments = []): mixed
    {
        $action = $this->getMountedAction();
        $operation = self::operationTheLockMayRefuse($action);
        $record = $action?->getRecord();

        if ($operation instanceof Operation && $record instanceof Model && HeldRecord::refuses($record, $operation)) {
            $this->tellLockRefusal($record);

            return null;
        }

        return parent::callMountedAction($arguments);
    }

    /**
     * The lock met once the write has started: that of the record saved, or that of another record the operation
     * reaches, which is reported because nobody asked for it. The transaction of the panel has been rolled back. Called
     * by Livewire, with these argument names, for whatever a method of the page throws.
     */
    public function exceptionReportsLockRefusal(Throwable $e, callable $stopPropagation): void
    {
        if (! $e instanceof LockedModelException) {
            return;
        }

        $action = $this->getMountedAction();

        if (self::operationTheLockMayRefuse($action) instanceof Operation) {
            report($e);
        }

        $record = $action instanceof Action ? $action->getRecord() : ($this->record ?? null);

        // The write that was refused left its values on the record: a refused restore would look restored.
        if ($record instanceof Model && $record->exists) {
            $record->refresh();
        }

        $this->tellLockRefusal($record instanceof Model ? $record : null, closing: ! $action instanceof EditAction && ! $action instanceof CreateAction);
        $stopPropagation();
    }

    private static function operationTheLockMayRefuse(?Action $action): ?Operation
    {
        return match (true) {
            $action instanceof RestoreAction => Operation::Restore,
            $action instanceof ForceDeleteAction => Operation::ForceDelete,
            $action instanceof DeleteAction => Operation::Delete,
            default => null,
        };
    }

    /**
     * Who holds the record and until when, or null when it is not locked: a write can also be refused by the lock of
     * another record it reaches.
     */
    private static function describeLockOf(Model $record): ?string
    {
        if (! $record instanceof ILockableModel || ! $record->isLocked()) {
            return null;
        }

        $locked = new Locked();
        $owner_id = $record->getAttribute($locked->lockedByColumn());
        $until = $record->getAttribute($locked->lockedUntilColumn());
        $deadline = $until instanceof CarbonInterface ? $until->toDateTimeString() : null;

        if (! is_int($owner_id) && ! is_string($owner_id)) {
            return $deadline === null
                ? __('app.locking.held.frozen')
                : __('app.locking.held.frozen_until', ['until' => $deadline]);
        }

        $name = User::query()->whereKey($owner_id)->value('name');
        $owner = is_string($name) ? $name : (string) $owner_id;

        return $deadline === null
            ? __('app.locking.held.by', ['user' => $owner])
            : __('app.locking.held.by_until', ['user' => $owner, 'until' => $deadline]);
    }

    /**
     * @param  bool  $closing  whether the window of the action goes away: one that holds a form keeps what was typed
     */
    private function tellLockRefusal(?Model $record, bool $closing = true): void
    {
        $description = $record instanceof Model && $record->exists ? self::describeLockOf($record) : null;

        if ($closing) {
            $this->unmountAction();
        }

        Notification::make()
            ->danger()
            ->persistent()
            ->title(__('app.locking.held.heading'))
            ->body($description === null ? null : e($description))
            ->send();
    }
}
