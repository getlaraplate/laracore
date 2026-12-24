<?php

declare(strict_types=1);

use Laraplate\Core\Search\DTOs\VectorProfile;
use Laraplate\Core\Search\Schema\FieldDefinition;
use Laraplate\Core\Search\Schema\FieldType;
use Laraplate\Core\Search\Schema\IndexType;
use Laraplate\Core\Search\Schema\SchemaDefinition;
use Laraplate\Core\Search\Translators\ElasticsearchTranslator;
use Laraplate\Core\Tests\Support\FakeVectorProfile;

it('maps a locale object field to per-language analyzers', function (): void {
    $schema = new SchemaDefinition('cms_contents');
    $schema->addField(new FieldDefinition('title', FieldType::Object, [IndexType::Searchable], [
        'locale_properties' => [
            'it' => ['analyzer' => 'italian'],
            'en' => ['analyzer' => 'english'],
        ],
    ]));

    $mapping = (new ElasticsearchTranslator)->translate($schema);
    $title = $mapping['mappings']['properties']['title'];

    expect($title['type'])->toBe('object')
        ->and($title['properties']['it'])->toMatchArray(['type' => 'text', 'analyzer' => 'italian'])
        ->and($title['properties']['en'])->toMatchArray(['type' => 'text', 'analyzer' => 'english']);
});

it('the mapping of a localised text field has an exact sub-field', function (): void {
    $schema = new SchemaDefinition('cms_contents');
    $schema->addField(new FieldDefinition('title', FieldType::Object, [IndexType::Searchable], [
        'locale_properties' => [
            'it' => ['analyzer' => 'italian'],
            'en' => ['analyzer' => 'english'],
        ],
    ]));

    $title = (new ElasticsearchTranslator)->translate($schema)['mappings']['properties']['title'];

    expect($title['properties']['it'])->toBe([
        'type' => 'text',
        'analyzer' => 'italian',
        'fields' => ['exact' => ['type' => 'text', 'analyzer' => 'standard']],
    ])
        ->and($title['properties']['en']['fields'])->toBe(['exact' => ['type' => 'text', 'analyzer' => 'standard']]);
});

it('gives no exact sub-field to a text field whose analyzer does not stem', function (): void {
    $schema = new SchemaDefinition('cms_contents');
    $schema->addField(new FieldDefinition('title', FieldType::Object, [IndexType::Searchable], [
        'locale_properties' => ['de' => ['analyzer' => 'standard'], 'it' => []],
    ]));
    $schema->addField(new FieldDefinition('slug', FieldType::Object, [IndexType::Searchable], [
        'locale_properties' => ['it' => ['analyzer' => 'keyword']],
    ]));
    $schema->addField(new FieldDefinition('code', FieldType::Text, [IndexType::Searchable]));

    $properties = (new ElasticsearchTranslator)->translate($schema)['mappings']['properties'];

    expect($properties['title']['properties']['de'])->toBe(['type' => 'text', 'analyzer' => 'standard'])
        ->and($properties['title']['properties']['it'])->toBe(['type' => 'text', 'analyzer' => 'standard'])
        ->and($properties['slug']['properties']['it'])->toBe(['type' => 'text', 'analyzer' => 'keyword'])
        ->and($properties['code'])->toBe(['type' => 'text', 'analyzer' => 'standard']);
});

it('gives an exact sub-field to a plain text field analysed with a stemming analyzer', function (): void {
    $schema = new SchemaDefinition('cms_contents');
    $schema->addField(new FieldDefinition('body', FieldType::Text, [IndexType::Searchable], ['analyzer' => 'italian']));

    $body = (new ElasticsearchTranslator)->translate($schema)['mappings']['properties']['body'];

    expect($body)->toBe([
        'type' => 'text',
        'analyzer' => 'italian',
        'fields' => ['exact' => ['type' => 'text', 'analyzer' => 'standard']],
    ]);
});

it('maps a geocode field to a bare geo_point without the obsolete lat_lon parameter', function (): void {
    $schema = new SchemaDefinition('cms_locations');
    $schema->addField(new FieldDefinition('geocode', FieldType::Geocode, [IndexType::Filterable]));

    $mapping = (new ElasticsearchTranslator)->translate($schema);
    $geocode = $mapping['mappings']['properties']['geocode'];

    // lat_lon was removed in Elasticsearch 5.0; emitting it makes index
    // creation fail with mapper_parsing_exception on any modern cluster.
    expect($geocode['type'])->toBe('geo_point')
        ->and($geocode)->not->toHaveKey('lat_lon');
});

it('maps a vector-carrying array field to a nested dense_vector', function (): void {
    $schema = new SchemaDefinition('cms_contents');
    $schema->addField(new FieldDefinition('embeddings', FieldType::Array, [IndexType::Searchable, IndexType::Vector], [
        'vector' => ['dimensions' => 384, 'similarity' => 'cosine'],
    ]));

    $mapping = (new ElasticsearchTranslator)->translate($schema);
    $field = $mapping['mappings']['properties']['embeddings'];

    expect($field['type'])->toBe('nested')
        ->and($field['properties']['vector'])->toMatchArray([
            'type' => 'dense_vector', 'dims' => 384, 'index' => true, 'similarity' => 'cosine',
        ]);
});

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function esNestedVectorProperty(array $options): array
{
    $schema = new SchemaDefinition('cms_contents');
    $schema->addField(new FieldDefinition('embeddings', FieldType::Array, [IndexType::Searchable], ['vector' => $options]));

    return (new ElasticsearchTranslator)->translate($schema)['mappings']['properties']['embeddings'];
}

it('maps a nested vector field with the dimensions and similarity of its option', function (): void {
    FakeVectorProfile::use(new VectorProfile('a:one', 384, 'cosine'));

    $vector = esNestedVectorProperty(['dimensions' => 1024, 'similarity' => 'dot_product'])['properties']['vector'];

    expect($vector)->toMatchArray(['type' => 'dense_vector', 'dims' => 1024, 'similarity' => 'dot_product']);
});

it('maps a nested vector field from the vector profile when the option names nothing', function (): void {
    FakeVectorProfile::use(new VectorProfile('a:one', 768, 'l2_norm'));

    $vector = esNestedVectorProperty([])['properties']['vector'];

    expect($vector)->toMatchArray(['type' => 'dense_vector', 'dims' => 768, 'similarity' => 'l2_norm']);
});

it('emits no dense_vector for a nested vector field without option and without profile', function (): void {
    FakeVectorProfile::none();

    $embeddings = esNestedVectorProperty([]);

    expect($embeddings)->not->toHaveKey('properties');
});

/**
 * An object field whose sub-fields are declared as Core types, as CMS `Content` declares `extension` from the
 * mappings of its extenders.
 *
 * @return array<string, mixed>
 */
function esTypedObjectField(): array
{
    $schema = new SchemaDefinition('cms_contents');
    $schema->addField(new FieldDefinition('extension', FieldType::Object, [IndexType::Searchable, IndexType::Filterable], [
        'properties' => [
            'type' => ['type' => FieldType::Keyword, 'filterable' => true],
            'featured' => ['type' => FieldType::Boolean, 'filterable' => true],
            'label' => FieldType::Keyword,
        ],
    ]));

    return (new ElasticsearchTranslator)->translate($schema)['mappings']['properties']['extension'];
}

it('translates the typed sub-fields of an object field into Elasticsearch leaves', function (): void {
    $extension = esTypedObjectField();

    expect($extension['type'])->toBe('object')
        ->and($extension['properties']['type'])->toBe(['type' => 'keyword', 'index' => true, 'meta' => ['filterable' => true]])
        ->and($extension['properties']['featured'])->toBe(['type' => 'boolean', 'index' => true, 'meta' => ['filterable' => true]])
        ->and($extension['properties']['label'])->toBe(['type' => 'keyword']);
});

it('leaves no Core-only key in the sub-fields of an object field', function (): void {
    foreach (esTypedObjectField()['properties'] as $property) {
        expect($property)->not->toHaveKey('filterable')
            ->and($property['type'])->toBeString();
    }
});
