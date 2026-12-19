<?php

declare(strict_types=1);

use App\Casts\EntityType;
use App\Models\Entity;
use App\Models\Page;
use App\Models\Pivot\Presettable;
use App\Models\Preset;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Casts\FieldType;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Services\PresetVersioningService;

beforeEach(function (): void {
    Page::createTable();
});

afterEach(function (): void {
    Page::dropTable();
});

/**
 * Create an entity + preset with fields and a versioned presettable.
 *
 * @return array{entity: Entity, preset: Preset, fields: array<Field>, presettable: Presettable}
 */
function createPresetWithFields(int $field_count = 2): array
{
    DynamicContentsService::reset();

    $entity = Entity::query()->create([
        'name' => 'test_entity_' . uniqid(),
        'slug' => 'test-entity-' . uniqid(),
        'type' => EntityType::Pages,
    ]);

    $preset = Preset::query()->create([
        'entity_id' => $entity->id,
        'name' => 'test_preset_' . uniqid(),
    ]);

    $fields = [];

    for ($i = 0; $i < $field_count; $i++) {
        $field = Field::query()->create([
            'name' => 'field_' . uniqid(),
            'type' => FieldType::Text,
            'options' => new stdClass(),
        ]);
        $field->is_translatable = $i === 0;
        $field->save();
        $fields[] = $field;
    }

    $preset->fields()->attach(
        collect($fields)->mapWithKeys(fn (Field $field, int $index): array => [
            $field->id => [
                'is_required' => $index === 0,
                'order_column' => $index,
                'default' => null,
            ],
        ])->all(),
    );

    $presettable = $preset->createFieldsVersion();

    return ['entity' => $entity, 'preset' => $preset, 'fields' => $fields, 'presettable' => $presettable];
}

/**
 * Create a page bound to the given presettable version.
 *
 * @param  array<string, mixed>  $components
 */
function createPageOnPresettable(Entity $entity, Presettable $presettable, array $components): Page
{
    return Page::query()->create([
        'entity_id' => $entity->id,
        'presettable_id' => $presettable->id,
        'components' => $components,
    ]);
}

describe('PresetVersioningService', function (): void {
    it('creates a versioned presettable with correct fields snapshot', function (): void {
        ['presettable' => $presettable, 'fields' => $fields] = createPresetWithFields();

        expect($presettable->fields_snapshot)->toBeArray();
        expect($presettable->fields_snapshot)->toHaveCount(2);

        $snapshot_names = array_column($presettable->fields_snapshot, 'name');
        expect($snapshot_names)->toContain($fields[0]->name, $fields[1]->name);
    });

    it('captures field properties in the snapshot', function (): void {
        ['presettable' => $presettable, 'fields' => $fields] = createPresetWithFields(1);

        $snapshot_field = $presettable->fields_snapshot[0];

        expect($snapshot_field['field_id'])->toBe($fields[0]->id);
        expect($snapshot_field['name'])->toBe($fields[0]->name);
        expect($snapshot_field['type'])->toBe(FieldType::Text->value);
        expect($snapshot_field['is_translatable'])->toBeTrue();
        expect($snapshot_field['pivot']['is_required'])->toBeTrue();
        expect($snapshot_field['pivot']['order_column'])->toBeInt();
    });

    it('auto-increments version numbers per preset', function (): void {
        ['preset' => $preset] = createPresetWithFields();

        $v1 = Presettable::query()
            ->withTrashed()
            ->where('preset_id', $preset->id)
            ->orderBy('version')
            ->first();

        $service = resolve(PresetVersioningService::class);
        $v2 = $service->createVersion($preset);

        expect($v1->version)->toBeLessThan($v2->version);
        expect($v2->version)->toBeGreaterThan(1);
    });

    it('soft-deletes previous active version when creating new one', function (): void {
        ['preset' => $preset, 'presettable' => $v1] = createPresetWithFields();

        $service = resolve(PresetVersioningService::class);
        $v2 = $service->createVersion($preset);

        $v1->refresh();

        expect($v1->deleted_at)->not->toBeNull();
        expect($v2->deleted_at)->toBeNull();
    });

    it('preserves old version snapshot when fields change', function (): void {
        ['preset' => $preset, 'presettable' => $v1, 'fields' => $fields] = createPresetWithFields();

        $original_snapshot = $v1->fields_snapshot;

        $new_field = Field::query()->create([
            'name' => 'new_field_' . uniqid(),
            'type' => FieldType::Number,
            'options' => new stdClass(),
        ]);
        $preset->fields()->attach($new_field->id, [
            'is_required' => false,
            'order_column' => 10,
            'default' => null,
        ]);

        $v2 = $preset->createFieldsVersion();

        $v1->refresh();

        expect($v1->fields_snapshot)->toBe($original_snapshot);
        expect($v1->fields_snapshot)->toHaveCount(2);
        expect($v2->fields_snapshot)->toHaveCount(3);
    });

    it('hydrates Field models from snapshot correctly', function (): void {
        ['presettable' => $presettable, 'fields' => $fields] = createPresetWithFields();

        $hydrated = $presettable->getFieldsFromSnapshot();

        expect($hydrated)->toHaveCount(2);
        expect($hydrated->first()->name)->toBe($fields[0]->name);
        expect($hydrated->first()->type)->toBe(FieldType::Text);
        expect($hydrated->first()->getRelation('pivot')->is_required)->toBeTrue();
    });

    it('snapshot fields are sorted by order_column', function (): void {
        ['presettable' => $presettable, 'fields' => $fields] = createPresetWithFields();

        $hydrated = $presettable->getFieldsFromSnapshot();

        $first_order = $hydrated->first()->getRelation('pivot')->order_column;
        $last_order = $hydrated->last()->getRelation('pivot')->order_column;
        expect($first_order)->toBeLessThan($last_order);
    });
});

describe('Dynamic content uses presettable snapshot', function (): void {
    it('reads dynamic fields from presettable snapshot', function (): void {
        ['entity' => $entity, 'presettable' => $presettable, 'fields' => $fields] = createPresetWithFields(1);

        $content = createPageOnPresettable($entity, $presettable, [$fields[0]->name => 'value']);

        $dynamic_fields = $content->getDynamicFields();
        expect($dynamic_fields)->toContain($fields[0]->name);
    });

    it('content preserves old field structure after preset changes', function (): void {
        ['entity' => $entity, 'preset' => $preset, 'presettable' => $v1, 'fields' => $fields] = createPresetWithFields(1);

        $content = createPageOnPresettable($entity, $v1, [$fields[0]->name => 'value']);

        $new_field = Field::query()->create([
            'name' => 'extra_field_' . uniqid(),
            'type' => FieldType::Text,
            'options' => new stdClass(),
        ]);
        $preset->fields()->attach($new_field->id, [
            'is_required' => false,
            'order_column' => 5,
            'default' => null,
        ]);
        $preset->createFieldsVersion();

        $content->refresh();

        $dynamic_fields = $content->getDynamicFields();
        expect($dynamic_fields)->toContain($fields[0]->name);
        expect($dynamic_fields)->not->toContain($new_field->name);
    });

    it('new content uses latest active presettable', function (): void {
        ['entity' => $entity, 'preset' => $preset, 'fields' => $fields] = createPresetWithFields(1);

        DynamicContentsService::reset();

        $new_field = Field::query()->create([
            'name' => 'added_field_' . uniqid(),
            'type' => FieldType::Text,
            'options' => new stdClass(),
        ]);
        $preset->fields()->attach($new_field->id, [
            'is_required' => false,
            'order_column' => 5,
            'default' => null,
        ]);
        $v2 = $preset->createFieldsVersion();

        DynamicContentsService::reset();

        $content = createPageOnPresettable($entity, $v2, [$fields[0]->name => 'value']);

        $dynamic_fields = $content->getDynamicFields();
        expect($dynamic_fields)->toContain($fields[0]->name);
        expect($dynamic_fields)->toContain($new_field->name);
    });

    it('takes the entity from the new presettable, not from the one already loaded', function (): void {
        ['presettable' => $first] = createPresetWithFields(1);
        ['entity' => $other_entity, 'presettable' => $second] = createPresetWithFields(1);

        $page = new Page();
        $page->setRelation('presettable', $first);
        $page->presettable_id = $second->id;

        expect($page->entity_id)->toBe($other_entity->id)
            ->and($page->presettable->id)->toBe($second->id);
    });
});

describe('DynamicContentsService with versioning', function (): void {
    it('returns only active presettables', function (): void {
        ['entity' => $entity, 'preset' => $preset] = createPresetWithFields();

        DynamicContentsService::reset();

        $presettables = DynamicContentsService::getInstance()
            ->fetchAvailablePresettables(EntityType::Pages);

        $preset_presettables = $presettables->where('preset_id', $preset->id);

        expect($preset_presettables)->toHaveCount(1);
        expect($preset_presettables->first()->deleted_at)->toBeNull();
    });

    it('excludes soft-deleted presettable versions', function (): void {
        ['entity' => $entity, 'preset' => $preset] = createPresetWithFields();

        $service = resolve(PresetVersioningService::class);
        $service->createVersion($preset);

        DynamicContentsService::reset();

        $presettables = DynamicContentsService::getInstance()
            ->fetchAvailablePresettables(EntityType::Pages);

        $preset_presettables = $presettables->where('preset_id', $preset->id);

        expect($preset_presettables)->toHaveCount(1);
    });
});

describe('Presettable model', function (): void {
    it('is created automatically when a preset is created', function (): void {
        $entity = Entity::query()->create([
            'name' => 'auto_entity_' . uniqid(),
            'slug' => 'auto-entity-' . uniqid(),
            'type' => EntityType::Pages,
        ]);

        $preset = Preset::query()->create([
            'entity_id' => $entity->id,
            'name' => 'auto_preset_' . uniqid(),
        ]);

        $presettable = Presettable::query()
            ->where('preset_id', $preset->id)
            ->where('entity_id', $entity->id)
            ->first();

        expect($presettable)->not->toBeNull();
        expect($presettable->version)->toBe(1);
        expect($presettable->fields_snapshot)->toBe([]);
    });

    it('allows loading soft-deleted presettable through withTrashed relation', function (): void {
        ['preset' => $preset, 'presettable' => $v1] = createPresetWithFields();

        $service = resolve(PresetVersioningService::class);
        $service->createVersion($preset);

        $v1->refresh();
        expect($v1->trashed())->toBeTrue();

        $loaded = Presettable::withTrashed()->find($v1->id);
        expect($loaded)->not->toBeNull();
        expect($loaded->fields_snapshot)->toBeArray();
    });

    it('returns empty collection for empty snapshot', function (): void {
        $entity = Entity::query()->create([
            'name' => 'empty_entity_' . uniqid(),
            'slug' => 'empty-entity-' . uniqid(),
            'type' => EntityType::Pages,
        ]);

        $preset = Preset::query()->create([
            'entity_id' => $entity->id,
            'name' => 'empty_preset_' . uniqid(),
        ]);

        $presettable = Presettable::query()
            ->where('preset_id', $preset->id)
            ->first();

        expect($presettable->getFieldsFromSnapshot())->toHaveCount(0);
    });
});

/*
|--------------------------------------------------------------------------
| getFieldsFromSnapshot() hydrates Field + Fieldable models out of the frozen
| snapshot. isFieldTranslatable() calls it once per dynamic field per model, so
| rebuilding those models on every call dominated list serialization (a 25-row
| /app/crud/select with relations spent seconds there). The result is memoized
| per instance and keyed on the snapshot, so a changed snapshot still rebuilds.
|--------------------------------------------------------------------------
*/
describe('Presettable::getFieldsFromSnapshot memoization', function (): void {
    it('rebuilds the fields only once per snapshot', function (): void {
        ['presettable' => $presettable] = createPresetWithFields();

        $first = $presettable->getFieldsFromSnapshot();
        $second = $presettable->getFieldsFromSnapshot();

        expect($second)->toBe($first)
            ->and($second->first())->toBe($first->first());
    });

    it('still returns the snapshot contents', function (): void {
        ['presettable' => $presettable, 'fields' => $fields] = createPresetWithFields();

        $hydrated = $presettable->getFieldsFromSnapshot();

        expect($hydrated)->toHaveCount(2)
            ->and($hydrated->pluck('name')->all())->toContain($fields[0]->name, $fields[1]->name)
            ->and($hydrated->first()->pivot->is_required)->toBeTrue();
    });

    it('rebuilds when the snapshot changes', function (): void {
        ['presettable' => $presettable] = createPresetWithFields();

        $before = $presettable->getFieldsFromSnapshot();

        $snapshot = $presettable->fields_snapshot;
        array_pop($snapshot);
        $presettable->fields_snapshot = $snapshot;

        $after = $presettable->getFieldsFromSnapshot();

        expect($after)->not->toBe($before)
            ->and($after)->toHaveCount(1);
    });
});

it('writes the new version on the preset connection, not on the default one', function (): void {
    ['preset' => $preset] = createPresetWithFields(1);
    $default_versions = Presettable::query()->count();

    config()->set('database.connections.affinity', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => false,
    ]);
    DB::purge('affinity');

    try {
        $migrations = array_map(
            static fn (string $file): string => module_path('Core', 'database/migrations/' . $file),
            ['2024_11_27_230300_create_entities_table.php', '2024_11_28_224314_create_presets_table.php', '2024_11_28_224400_create_presettables_table.php', '2024_11_28_225525_create_fields_table.php', '2024_11_28_225526_create_fieldables_table.php'],
        );
        Artisan::call('migrate', ['--database' => 'affinity', '--path' => $migrations, '--realpath' => true, '--force' => true]);

        DB::connection('affinity')->table(CoreTables::Entities->value)->insert(['id' => $preset->entity_id, 'name' => 'affinity', 'slug' => 'affinity', 'type' => EntityType::Pages->value]);
        DB::connection('affinity')->table(CoreTables::Presets->value)->insert(['id' => $preset->id, 'entity_id' => $preset->entity_id, 'name' => 'affinity']);
        $preset->setConnection('affinity');

        $version = resolve(PresetVersioningService::class)->createVersion($preset);

        // Inserting the preset fires the migration's trigger, which writes the first version: the
        // service must retire it and add the new one on the same connection.
        $versions = DB::connection('affinity')->table(CoreTables::Presettables->value)->where('preset_id', $preset->id);

        expect($version->getConnectionName())->toBe('affinity')
            ->and((clone $versions)->whereNull('deleted_at')->pluck('id')->all())->toBe([$version->id])
            ->and((clone $versions)->whereNotNull('deleted_at')->count())->toBe(1)
            ->and(Presettable::query()->count())->toBe($default_versions);
    } finally {
        DB::disconnect('affinity');
        DB::purge('affinity');
    }
});
