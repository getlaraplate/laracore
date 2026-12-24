<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Locking;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IOptimisticLockableModel;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Locking\Traits\HasOptimisticLocking;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * Carries both history and optimistic locking, like CMS Content does.
 *
 * @property int $id
 * @property string|null $name
 * @property int|null $lock_version
 */
final class VersionedLockModel extends Model implements IOptimisticLockableModel, IVersionedModel
{
    use HasOptimisticLocking;
    use HasVersions;

    public $timestamps = false;

    protected $table = 'versioned_lock_models';

    /**
     * @var list<string>
     */
    protected $fillable = ['name'];
}
