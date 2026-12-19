<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Locking;

use Illuminate\Database\Eloquent\Model;

final class PlainLockModel extends Model
{
    protected $table = 'plain_lock_models';
}
