<?php

declare(strict_types=1);

use App\Models\Page;
use Filament\Commands\FileGenerators\Resources\Pages\ResourceCreateRecordPageClassGenerator;
use Filament\Commands\FileGenerators\Resources\Pages\ResourceEditRecordPageClassGenerator;
use Filament\Commands\FileGenerators\Resources\Pages\ResourceListRecordsPageClassGenerator;
use Filament\Commands\FileGenerators\Resources\ResourceClassGenerator;
use Filament\Commands\FileGenerators\Resources\Schemas\ResourceFormSchemaClassGenerator;
use Filament\Commands\FileGenerators\Resources\Schemas\ResourceTableClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceFormSchemaClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceListRecordsPageClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceTableClassGenerator;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\Core\Filament\Utils\HasForm;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\Core\Filament\Utils\HasTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;
use Laraplate\Core\Models\Setting;

it('binds laraplate filament generators in the container', function (): void {
    expect(app(ResourceClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\SettingResource',
        'modelFqn' => Setting::class,
        'pageRoutes' => [],
        'formSchemaFqn' => null,
        'infolistSchemaFqn' => null,
        'tableFqn' => null,
        'clusterFqn' => null,
        'parentResourceFqn' => null,
        'recordTitleAttribute' => null,
        'hasViewOperation' => false,
        'isGenerated' => false,
        'isSoftDeletable' => false,
        'isSimple' => false,
    ]))->toBeInstanceOf(LaraplateResourceClassGenerator::class);

    expect(app(ResourceTableClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Tables\\SettingsTable',
        'modelFqn' => Setting::class,
        'parentResourceFqn' => null,
        'hasViewOperation' => false,
        'isGenerated' => false,
        'isSoftDeletable' => false,
        'isSimple' => false,
    ]))->toBeInstanceOf(LaraplateResourceTableClassGenerator::class);

    expect(app(ResourceFormSchemaClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Schemas\\SettingForm',
        'modelFqn' => Setting::class,
        'parentResourceFqn' => null,
        'isGenerated' => false,
    ]))->toBeInstanceOf(LaraplateResourceFormSchemaClassGenerator::class);

    expect(app(ResourceListRecordsPageClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Pages\\ListSettings',
        'resourceFqn' => 'App\\Filament\\Resources\\Settings\\SettingResource',
    ]))->toBeInstanceOf(LaraplateResourceListRecordsPageClassGenerator::class);
});

it('opens deleted records in the generated resource of a soft-deleted model only', function (): void {
    $source = static fn (bool $is_soft_deletable): string => app(ResourceClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\SettingResource',
        'modelFqn' => Setting::class,
        'pageRoutes' => [],
        'formSchemaFqn' => null,
        'infolistSchemaFqn' => null,
        'tableFqn' => null,
        'clusterFqn' => null,
        'parentResourceFqn' => null,
        'recordTitleAttribute' => null,
        'hasViewOperation' => false,
        'isGenerated' => false,
        'isSoftDeletable' => $is_soft_deletable,
        'isSimple' => false,
    ])->generate();

    expect($source(true))
        ->toContain('use ' . OpensDeletedRecords::class . ';')
        ->toContain('    use OpensDeletedRecords;')
        ->not->toContain('SoftDeletingScope')
        ->not->toContain('getRecordRouteBindingEloquentQuery')
        ->and($source(false))->not->toContain('OpensDeletedRecords');
});

it('emits HasTable and configureTable in generated table source', function (): void {
    $generator = app(ResourceTableClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Tables\\SettingsTable',
        'modelFqn' => Setting::class,
        'parentResourceFqn' => null,
        'hasViewOperation' => false,
        'isGenerated' => false,
        'isSoftDeletable' => false,
        'isSimple' => false,
    ]);

    $source = $generator->generate();

    expect($source)->toContain(HasTable::class)
        ->and($source)->toContain('configureTable');
});

it('passes generated domain columns into HasTable callback and omits timestamp grezzi', function (): void {
    $generator = app(ResourceTableClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Tables\\SettingsTable',
        'modelFqn' => Setting::class,
        'parentResourceFqn' => null,
        'hasViewOperation' => false,
        'isGenerated' => true,
        'isSoftDeletable' => false,
        'isSimple' => false,
    ]);

    $source = $generator->generate();

    expect($source)->toContain('columns: static function')
        ->and($source)->toContain('->unshift(')
        ->and($source)->not->toContain("make('created_at')")
        ->and($source)->not->toContain("make('updated_at')")
        ->and($source)->not->toContain("make('deleted_at')")
        ->and($source)->not->toContain("make('valid_from')")
        ->and($source)->not->toContain("make('valid_to')");
});

it('emits HasForm and configureForm in generated form source', function (): void {
    $generator = app(ResourceFormSchemaClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Schemas\\SettingForm',
        'modelFqn' => Setting::class,
        'parentResourceFqn' => null,
        'isGenerated' => false,
    ]);

    $source = $generator->generate();

    expect($source)->toContain(HasForm::class)
        ->and($source)->toContain('configureForm')
        ->and($source)->toContain('return self::configureForm(');
});

it('excludes HasForm-owned columns from generated HasDynamicContents forms', function (): void {
    Page::createTable();

    $generator = app(ResourceFormSchemaClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Pages\\Schemas\\PageForm',
        'modelFqn' => Page::class,
        'parentResourceFqn' => null,
        'isGenerated' => true,
    ]);

    try {
        $source = $generator->generate();
    } finally {
        Page::dropTable();
    }

    expect($source)->toContain(HasForm::class)
        ->and($source)->not->toContain("make('entity_id')")
        ->and($source)->not->toContain("make('presettable_id')");
});

it('emits HasTranslatedResourceLabels on generated resources', function (): void {
    $source = app(ResourceClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\SettingResource',
        'modelFqn' => Setting::class,
        'pageRoutes' => [],
        'formSchemaFqn' => null,
        'infolistSchemaFqn' => null,
        'tableFqn' => null,
        'clusterFqn' => null,
        'parentResourceFqn' => null,
        'recordTitleAttribute' => null,
        'hasViewOperation' => false,
        'isGenerated' => false,
        'isSoftDeletable' => false,
        'isSimple' => false,
    ])->generate();

    expect($source)->toContain('use ' . HasTranslatedResourceLabels::class . ';')
        ->toContain('use HasTranslatedResourceLabels;');
});

it('emits HasRecords on generated list pages', function (): void {
    $generator = app(ResourceListRecordsPageClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Pages\\ListSettings',
        'resourceFqn' => 'App\\Filament\\Resources\\Settings\\SettingResource',
    ]);

    $source = $generator->generate();

    expect($source)->toContain(HasRecords::class);
});

it('emits HasCloseOrCancelFormAction on generated create and edit pages', function (string $generator_class, array $parameters): void {
    $source = app($generator_class, $parameters)->generate();

    expect($source)->toContain('use ' . HasCloseOrCancelFormAction::class . ';')
        ->and($source)->toContain('use HasCloseOrCancelFormAction;');
})->with([
    'create page' => [ResourceCreateRecordPageClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Pages\\CreateSetting',
        'resourceFqn' => 'App\\Filament\\Resources\\Settings\\SettingResource',
    ]],
    'edit page' => [ResourceEditRecordPageClassGenerator::class, [
        'fqn' => 'App\\Filament\\Resources\\Settings\\Pages\\EditSetting',
        'resourceFqn' => 'App\\Filament\\Resources\\Settings\\SettingResource',
        'hasViewOperation' => false,
        'isSoftDeletable' => false,
    ]],
]);
