<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Extensions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IExtendableModel;
use Laraplate\Core\Models\Concerns\HasExtensions;
use Laraplate\Core\Search\Engines\DatabaseEngine;
use Laraplate\Core\Search\Extensions\HidesExtendedRows;
use Laraplate\Core\Search\Schema\FieldDefinition;
use Laraplate\Core\Search\Schema\FieldType;
use Laraplate\Core\Search\Schema\IndexType;
use Laraplate\Core\Search\Schema\SchemaDefinition;
use Laraplate\Core\Search\Traits\Searchable as CoreSearchable;
use Laravel\Scout\Builder as ScoutBuilder;
use Override;

/**
 * A host of the extension contracts on its own table: a row with `extension_type` set is owned by an extender. It
 * declares no default search filter, so only the host contract keeps extended rows out of a search.
 *
 * The engine is the database engine reading the table without the hiding scope, as an external index holds every
 * row. `title` is filterable, an attribute an extender mounts from its host; the mapping carries the `extension`
 * object of the registered extenders, as a host's index does, which the database engine reads from the extender
 * tables.
 */
final class ExtensionHostStub extends Model implements IExtendableModel
{
    use CoreSearchable {
        getSearchMapping as getSearchMappingTrait;
    }
    use HasExtensions;

    public const string TABLE = 'extension_host_stubs';

    #[Override]
    protected $table = self::TABLE;

    #[Override]
    protected $guarded = [];

    public function extensionTypeColumn(): string
    {
        return 'extension_type';
    }

    public function searchableUsing(): DatabaseEngine
    {
        return new DatabaseEngine();
    }

    /**
     * @param  ScoutBuilder<self>  $builder
     * @return Builder<self>
     */
    public function newScoutQuery(ScoutBuilder $builder): Builder
    {
        return $this->newQuery()->withoutGlobalScope(HidesExtendedRows::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array
    {
        return [
            'id' => $this->getKey(),
            'title' => (string) $this->getAttribute('title'),
            'extension_type' => $this->getAttribute('extension_type'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSearchMapping(?SchemaDefinition $schema = null): array
    {
        $schema ??= new SchemaDefinition($this->getTable());
        $schema->addField(new FieldDefinition('id', FieldType::Integer, [IndexType::Filterable]));
        $schema->addField(new FieldDefinition('title', FieldType::Text, [IndexType::Searchable, IndexType::Filterable]));
        $schema->addField(new FieldDefinition('extension_type', FieldType::Keyword, [IndexType::Filterable]));
        $extension_properties = $this->extensionSearchMapping();

        if ($extension_properties !== []) {
            $schema->addField(new FieldDefinition(self::EXTENSION_FIELD, FieldType::Object, [IndexType::Searchable, IndexType::Filterable], ['properties' => $extension_properties]));
        }

        return $this->getSearchMappingTrait($schema);
    }
}
