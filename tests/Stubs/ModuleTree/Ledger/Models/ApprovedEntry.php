<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\ModuleTree\Ledger\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasApprovals;

/**
 * A model that needs approvals, in a module whose root is `Laraplate\Core\Tests\Stubs\ModuleTree\Ledger`.
 */
final class ApprovedEntry extends Model
{
    use HasApprovals;

    protected $table = 'ledger_approved_entries';
}
