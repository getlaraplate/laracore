<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Locking\Traits\HasLocks;
use Laraplate\Core\Models\Concerns\HasVersions;

final class VersionedLockableArticle extends Model implements ILockableModel, IVersionedModel
{
    use HasLocks;
    use HasVersions;

    public const string TABLE = 'core_test_versioned_lockable_articles';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected array $versionable = ['title'];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;
}
