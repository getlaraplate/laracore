<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Locking\Traits\HasLocks;

/**
 * A model that can be locked, for the `lock`/`unlock` branch of the permission refresh.
 */
final class PermissionsRefreshLockableModel extends Model
{
    use HasLocks;

    protected $table = 'perm_refresh_lockable';
}
