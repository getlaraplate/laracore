<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;

final class VersionedArticle extends Model implements IVersionedModel
{
    use HasVersions;

    public const string TABLE = 'core_test_versioned_articles';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected array $versionable = ['title'];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    public function useVersionStrategy(VersionStrategy $strategy): void
    {
        $this->versionStrategy = $strategy;
    }

    /**
     * @param  list<string>  $attributes
     */
    public function encryptVersionAttributes(array $attributes): void
    {
        $this->encryptedVersionable = $attributes;
    }
}
