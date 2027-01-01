<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Filament\Resources\Media\Pages\ListMedia;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\FakeVectorProfile;
use Laraplate\Core\Tests\Support\Unattended;
use Livewire\Livewire;

function mediaOptionsUser(): Laraplate\Core\Models\User
{
    if (! class_exists(App\Models\User::class)) {
        class_alias(Laraplate\Core\Models\User::class, App\Models\User::class);
    }

    $user = App\Models\User::query()->create(Laraplate\Core\Models\User::factory()->raw());
    $user->assignRole(Laraplate\Core\Models\Role::findOrCreate(config('permission.roles.superadmin'), 'web'));

    return $user;
}

function newMediaRow(string $mime, string $collection = 'default'): Media
{
    $media = new Media();
    $media->forceFill([
        'collection_name' => $collection,
        'name' => 'file',
        'file_name' => 'file.bin',
        'mime_type' => $mime,
        'disk' => 'public',
        'size' => 10,
        'model_type' => Laraplate\Core\Models\User::class,
        'model_id' => 1,
        'custom_properties' => [],
        'manipulations' => [],
        'generated_conversions' => [],
        'responsive_images' => [],
    ]);

    return $media;
}

/**
 * @return array<int, string>
 */
function renderOptionQueries(): array
{
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        if (str_contains(mb_strtolower($query->sql), 'distinct')) {
            $queries[] = $query->sql;
        }
    });

    $filters = ['mime_type', 'collection_name', 'model_type'];
    $component = Livewire::test(ListMedia::class)->loadTable();
    $table = $component->instance()->getTable();

    foreach ($filters as $name) {
        $filter = $table->getFilter($name);
        expect($filter)->toBeInstanceOf(SelectFilter::class);
        $filter->getOptions();
    }

    return $queries;
}

beforeEach(function (): void {
    FakeVectorProfile::none();
    Filament::setCurrentPanel('admin');
    Cache::flush();
});

it('runs the distinct option queries once across two renders and refreshes after a media write', function (): void {
    $this->actingAs(mediaOptionsUser());
    $first = newMediaRow('image/jpeg');
    $first->save();

    $first_render = renderOptionQueries();
    expect($first_render)->toHaveCount(3);

    $second_queries = [];
    DB::listen(static function ($query) use (&$second_queries): void {
        if (str_contains(mb_strtolower($query->sql), 'distinct')) {
            $second_queries[] = $query->sql;
        }
    });
    $table = Livewire::test(ListMedia::class)->loadTable()->instance()->getTable();

    foreach (['mime_type', 'collection_name', 'model_type'] as $name) {
        $table->getFilter($name)->getOptions();
    }
    expect($second_queries)->toBe([]);

    newMediaRow('application/pdf')->save();

    $options = Livewire::test(ListMedia::class)->loadTable()->instance()->getTable()->getFilter('mime_type')->getOptions();
    expect($options)->toHaveKey('application/pdf');

    $first->delete();
    $options = Livewire::test(ListMedia::class)->loadTable()->instance()->getTable()->getFilter('mime_type')->getOptions();
    expect($options)->not->toHaveKey('image/jpeg');
});

it('offers in the filters the values of the rows one reads', function (bool $superadmin_first): void {
    $select = PermissionName::forClass(Media::class, 'select');
    newMediaRow('image/jpeg', 'photos')->save();
    newMediaRow('application/pdf', 'papers')->save();
    $options = static function (): array {
        $table = Livewire::test(ListMedia::class)->loadTable()->instance()->getTable();

        return array_map(static fn (string $name): array => array_keys($table->getFilter($name)->getOptions()), ['mime_type', 'collection_name']);
    };
    $readers = [
        function () use ($options): void {
            $this->actingAs(Unattended::run(mediaOptionsUser(...)));
            expect($options())->toEqualCanonicalizing([['application/pdf', 'image/jpeg'], ['papers', 'photos']]);
        },
        function () use ($options, $select): void {
            $user = BackofficeBrowser::signIn(new Media, 'select');
            BackofficeBrowser::leaveOnly(BackofficeBrowser::grant($user, $select), $select, 'mime_type', 'image/jpeg');
            expect($options())->toBe([['image/jpeg'], ['photos']]);
        },
    ];

    foreach ($superadmin_first ? $readers : array_reverse($readers) as $read) {
        $read();
    }
})->with(['the superadmin first' => [true], 'the superadmin after' => [false]]);
