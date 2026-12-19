<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Locking\Traits\HasLocks;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * A lockable versioned record with no `$versionable` list, so its lock columns would reach the history unless
 * they are excluded (D21).
 */
final class VersionedLockableDocument extends Model implements ILockableModel, IVersionedModel
{
    use HasLocks;
    use HasVersions;

    public const string TABLE = 'core_test_versioned_lockable_documents';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected VersionStrategy $versionStrategy = VersionStrategy::SNAPSHOT;
}
