<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * A second versioned class on the table of {@see EpochArticle}: the epoch belongs to the root class, not to the table.
 */
final class EpochArticleTwin extends Model implements IVersionedModel
{
    use HasVersions;

    protected $table = EpochArticle::TABLE;

    protected $guarded = [];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;
}
