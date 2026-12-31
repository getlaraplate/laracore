<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\DynamicEntities;

use App\Casts\EntityType;
use App\Models\Entity;
use App\Models\Page;
use App\Models\Pivot\Presettable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laraplate\Core\Contracts\IDynamicEntityTypable;
use Laraplate\Core\Contracts\ISearchableModel;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Concerns\HasDynamicContents;
use Laraplate\Core\Overrides\Model;
use Laraplate\Core\Search\Traits\Searchable;
use Override;

/**
 * The rows of {@see Page} as a searchable model whose search document carries the content type, as the one of a CMS
 * content does. Tests create the table with {@see Page::createTable()}.
 */
final class SearchablePageStubModel extends Model implements ISearchableModel
{
    use HasDynamicContents;
    use Searchable {
        Searchable::toSearchableArray as private toSearchableArrayTrait;
    }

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

    /**
     * The pages built on the same presettable.
     *
     * @return HasMany<self, $this>
     */
    public function pagesOfSamePresettable(): HasMany
    {
        return $this->hasMany(self::class, 'presettable_id', 'presettable_id');
    }

    /**
     * The page itself: a relation to one record, through which a dotted name reads a single value.
     *
     * @return BelongsTo<self, $this>
     */
    public function samePage(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id', 'id');
    }

    /**
     * The entity through a relation of the content, which a facet can count over.
     *
     * @return BelongsToMany<Entity, $this>
     */
    public function entitiesOfPresettable(): BelongsToMany
    {
        return $this->belongsToMany(Entity::class, CoreTables::Presettables->value, 'id', 'entity_id', 'presettable_id', 'id');
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        $document = [...$this->toSearchableArrayTrait(), 'name' => $this->name, 'type' => $this->type, 'preset' => $this->preset?->name];

        // The database engine has no document: it searches the columns of the table the keys name.
        return config('scout.driver') === 'database' ? ['name' => $document['name']] : $document;
    }
}
