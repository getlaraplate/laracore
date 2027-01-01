<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Approvals;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * A role attached to a {@see TranslatedApprovalModel}.
 */
final class TranslatedApprovalRole extends Pivot
{
    public const string TABLE = 'core_test_translated_approval_roles';

    public $timestamps = false;

    protected $table = self::TABLE;
}
