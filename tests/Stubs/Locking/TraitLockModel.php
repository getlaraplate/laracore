<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Locking;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Locking\Traits\HasLocks;

final class TraitLockModel extends Model
{
    use HasLocks;

    protected $table = 'trait_lock_models';
}
