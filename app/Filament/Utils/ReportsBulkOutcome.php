<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Closure;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Services\Crud\BulkRefusal;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcome;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcomeStatus;
use Throwable;

/**
 * Table bulk actions that act on each selected record on its own and say what became of every one (spec
 * 2026-12-14-bulk-operations-with-per-record-outcome-design.md): applied, sent for approval, or refused with a reason.
 */
trait ReportsBulkOutcome
{
    private const int BULK_OUTCOME_REASON_LIMIT = 10;

    /**
     * Run $apply on each record, so that a refusal of one never stops the others. A true result is applied; a false
     * one is captured when the operation waits for approval, and refused otherwise. The exceptions a single write
     * answers with a `4xx` are a refusal with their message; any other exception is a fault and stops the loop.
     *
     * The operations, all of them deletions or restores, ask the lock of the record first: {@see HeldRecord}.
     *
     * @param  iterable<int|string, Model>  $records
     * @param  Closure(Model): ?bool  $apply
     * @param  Closure(Model): ?string|null  $authorize  The reason a record is refused before $apply, null when allowed
     * @return list<BulkOutcome>
     */
    public static function runPerRecord(iterable $records, ?Operation $operation, Closure $apply, ?Closure $authorize = null): array
    {
        $outcomes = [];

        foreach ($records as $record) {
            $denied = $authorize instanceof Closure ? $authorize($record) : null;
            $outcomes[] = $denied !== null
                ? new BulkOutcome($record->getKey(), BulkOutcomeStatus::Refused, $denied)
                : self::bulkOutcomeOf($record, $operation, $apply);
        }

        return $outcomes;
    }

    /**
     * @param  list<BulkOutcome>  $outcomes
     */
    public static function bulkOutcomeNotification(array $outcomes): Notification
    {
        $count = static fn (BulkOutcomeStatus $status): int => count(array_filter($outcomes, static fn (BulkOutcome $outcome): bool => $outcome->status === $status));
        $applied = $count(BulkOutcomeStatus::Applied);
        $captured = $count(BulkOutcomeStatus::Captured);
        $refused = array_values(array_filter($outcomes, static fn (BulkOutcome $outcome): bool => $outcome->status === BulkOutcomeStatus::Refused || $outcome->status === BulkOutcomeStatus::NotFound));

        $lines = array_filter([
            $applied > 0 ? $applied . ' ' . __('app.messages.bulkOutcomeApplied') : null,
            $captured > 0 ? $captured . ' ' . __('app.messages.bulkOutcomeCaptured') : null,
            $refused !== [] ? count($refused) . ' ' . __('app.messages.bulkOutcomeRefused') : null,
        ]);

        foreach (array_slice($refused, 0, self::BULK_OUTCOME_REASON_LIMIT) as $outcome) {
            $lines[] = '#' . $outcome->id . ': ' . ($outcome->error ?? __('app.messages.bulkOutcomeNotFound'));
        }

        if (count($refused) > self::BULK_OUTCOME_REASON_LIMIT) {
            $lines[] = __('app.messages.bulkOutcomeMore', ['count' => count($refused) - self::BULK_OUTCOME_REASON_LIMIT]);
        }

        // One row per line: Filament prints the body as sanitized HTML, so a reason is escaped and the lines are joined by a break.
        $notification = Notification::make()->body(implode('<br>', array_map(e(...), $lines)));

        if ($refused === [] && $captured === 0) {
            return $notification->success()->title(__('app.messages.bulkOutcomeDone'));
        }

        return $applied === 0 && $captured === 0
            ? $notification->danger()->title(__('app.messages.bulkOutcomeNone'))
            : $notification->warning()->title(__('app.messages.bulkOutcomePartial'));
    }

    /**
     * Make a bulk action act through {@see runPerRecord()} and end with one notification of the outcomes.
     *
     * @template TAction of BulkAction
     *
     * @param  TAction  $action
     * @param  Closure(Model): ?bool  $apply
     * @return TAction
     */
    public static function reportingBulkOutcome(BulkAction $action, ?Operation $operation, Closure $apply): BulkAction
    {
        return $action
            ->successNotification(null)
            ->failureNotification(null)
            ->action(static function (BulkAction $action, Collection $records) use ($operation, $apply): void {
                // The default is no per-record check, as the stock bulk actions have; an action that asks for one
                // with authorizeIndividualRecords() gets each refusal reported with its reason.
                $authorize = $action->shouldAuthorizeIndividualRecords()
                    ? static function (Model $record) use ($action): ?string {
                        $response = $action->getIndividualRecordAuthorizationResponse($record);

                        return $response->allowed() ? null : ($response->message() ?: __('app.messages.bulkNotAuthorized'));
                    }
                : null;

                self::bulkOutcomeNotification(self::runPerRecord($records, $operation, $apply, $authorize))->send();
            });
    }

    /**
     * A fault that is not a decision about the record, as the stock bulk actions treat it: reported, the record is
     * refused with a generic reason and the loop goes on, so the records after it are still tried and the user gets
     * the notification of what was done.
     */
    private static function bulkOutcomeOfFault(int|string $id, Throwable $exception): BulkOutcome
    {
        report($exception);

        return new BulkOutcome($id, BulkOutcomeStatus::Refused, __('app.messages.bulkOutcomeNotApplied'));
    }

    /**
     * @param  Closure(Model): ?bool  $apply
     */
    private static function bulkOutcomeOf(Model $record, ?Operation $operation, Closure $apply): BulkOutcome
    {
        $id = $record->getKey();

        try {
            throw_if($operation instanceof Operation && HeldRecord::refuses($record, $operation), LockedModelException::class, 'This model is locked');

            // Each record on its own: one that is refused leaves nothing behind, and the others go on.
            if ($record->getConnection()->transaction(static fn (): ?bool => $apply($record))) {
                return new BulkOutcome($id, BulkOutcomeStatus::Applied);
            }
        } catch (Throwable $exception) {
            return BulkRefusal::outcomeFor($id, $exception) ?? self::bulkOutcomeOfFault($id, $exception);
        }

        if (method_exists($record, 'pendingModification') && $record->pendingModification() !== null) {
            return new BulkOutcome($id, BulkOutcomeStatus::Captured);
        }

        return new BulkOutcome($id, BulkOutcomeStatus::Refused, __('app.messages.bulkOutcomeNotApplied'));
    }
}
