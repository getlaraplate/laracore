<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * A versioned record whose writes need approval: a revert of it becomes a request (D62).
 */
final class VersionedApprovalDocument extends Model implements IVersionedModel
{
    use HasApprovals;
    use HasVersions;

    public const string TABLE = 'core_test_versioned_approval_documents';

    /**
     * @var list<Operation>|null
     */
    public static ?array $operations = null;

    protected $table = self::TABLE;

    protected $fillable = ['title'];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    public function approvalOperations(): array
    {
        return self::$operations ?? Operation::cases();
    }
}
