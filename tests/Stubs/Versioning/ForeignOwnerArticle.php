<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * A versioned model whose `user_id` names the owner of the row, not whoever edits it.
 */
final class ForeignOwnerArticle extends Model implements IVersionedModel
{
    use HasVersions;

    public const string TABLE = 'core_test_foreign_owner_articles';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected array $versionable = ['title'];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;
}
