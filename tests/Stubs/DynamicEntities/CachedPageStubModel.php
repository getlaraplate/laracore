<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\DynamicEntities;

use App\Casts\EntityType;
use App\Models\Entity;
use App\Models\Page;
use App\Models\Pivot\Presettable;
use Laraplate\Core\Cache\HasCache;
use Laraplate\Core\Contracts\IDynamicEntityTypable;
use Laraplate\Core\Models\Concerns\HasDynamicContents;
use Laraplate\Core\Overrides\Model;
use Override;

/**
 * The rows of {@see Page} as a model whose reads go through the response cache. Tests create the table with
 * {@see Page::createTable()}.
 */
final class CachedPageStubModel extends Model
{
    use HasCache;
    use HasDynamicContents;

    #[Override]
    protected $table = Page::TABLE;

    #[Override]
    protected $fillable = [
        'name',
    ];

    public static function getEntityType(): IDynamicEntityTypable
    {
        return EntityType::Pages;
    }

    /**
     * @return class-string<Entity>
     */
    public static function getEntityModelClass(): string
    {
        return Entity::class;
    }

    /**
     * @return class-string<Presettable>
     */
    public static function getPresettableClass(): string
    {
        return Presettable::class;
    }
}
