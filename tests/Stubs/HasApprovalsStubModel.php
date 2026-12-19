<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasApprovals;

final class HasApprovalsStubModel extends Model
{
    use HasApprovals;

    protected $table = 'has_approvals_stub';

    protected $fillable = ['name'];

    public function setApproversRequired(int $count): void
    {
        $this->approversRequired = $count;
    }
}
