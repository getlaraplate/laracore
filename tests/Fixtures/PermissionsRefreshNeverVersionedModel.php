<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\INeverVersionedModel;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * A model that carries the versioning trait but is never versioned, like comments and ratings: it keeps no history to
 * read or revert.
 */
final class PermissionsRefreshNeverVersionedModel extends Model implements INeverVersionedModel
{
    use HasVersions;

    protected $table = 'perm_refresh_never_versioned';
}
