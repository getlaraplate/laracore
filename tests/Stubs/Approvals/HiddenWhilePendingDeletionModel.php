<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Approvals;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Approvals\PendingDeletionStrategy;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\SoftDeletes\SoftDeletes;

/**
 * Same table as SoftDeletableApprovalModel, hidden instead of blocked while its deletion waits.
 */
final class HiddenWhilePendingDeletionModel extends Model
{
    use HasApprovals;
    use SoftDeletes;

    protected $table = 'approvals_soft_stub';

    protected $fillable = ['name'];

    public function pendingDeletionStrategy(): PendingDeletionStrategy
    {
        return PendingDeletionStrategy::Hide;
    }
}
