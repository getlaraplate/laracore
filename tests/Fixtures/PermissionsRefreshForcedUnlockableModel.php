<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Locking\Traits\HasLocks;

/**
 * A lockable model that pins the answer in its own code: the columns are there, the
 * feature is not, so the verbs are not part of its vocabulary either.
 */
final class PermissionsRefreshForcedUnlockableModel extends Model
{
    use HasLocks;

    protected bool $locksEnabled = false;

    protected $table = 'perm_refresh_forced_unlockable';
}
