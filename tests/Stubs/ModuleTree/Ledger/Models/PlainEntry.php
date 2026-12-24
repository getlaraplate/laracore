<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\ModuleTree\Ledger\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A model without approvals, in a module whose root is `Laraplate\Core\Tests\Stubs\ModuleTree\Ledger`.
 */
final class PlainEntry extends Model
{
    protected $table = 'ledger_plain_entries';
}
