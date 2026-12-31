<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Locking\Locked;

/**
 * Asks the lock of a record before an action restores or deletes it.
 *
 * The guard of the model refuses in the last listener of the event, after others have already written: the permissions
 * of a role deleted for good are detached before it answers. The guard stays, this only comes first.
 */
final class HeldRecord
{
    /**
     * An operation that only sends a request for approval writes nothing on the record, and the lock never refused it.
     */
    public static function refuses(Model $record, Operation $operation): bool
    {
        if (new Locked()->doesNotUseHasLocks($record) || ! method_exists($record, 'blocksWritesByCurrentUser') || ! $record->blocksWritesByCurrentUser()) {
            return false;
        }

        return ! method_exists($record, 'wouldRequireApproval') || ! $record->wouldRequireApproval($operation);
    }
}
