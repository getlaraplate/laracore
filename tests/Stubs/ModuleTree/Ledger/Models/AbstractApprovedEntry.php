<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\ModuleTree\Ledger\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasApprovals;

/**
 * An abstract model that needs approvals: never instantiated by the discovery.
 */
abstract class AbstractApprovedEntry extends Model
{
    use HasApprovals;

    protected $table = 'ledger_abstract_entries';
}
