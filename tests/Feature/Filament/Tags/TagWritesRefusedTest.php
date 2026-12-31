<?php

declare(strict_types=1);

use Laraplate\Core\Filament\Resources\Tags\Pages\CreateTag;
use Laraplate\Core\Filament\Resources\Tags\Pages\EditTag;
use Laraplate\Core\Filament\Resources\Tags\Pages\ListTags;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/**
 * Each write is asked for twice in the same way, by a user who may only read and by one who also has the permission,
 * so a request that does nothing for a reason of its own cannot pass for a refusal. A restore is also an update.
 * It proves the permissions of guard `web`.
 */
it('refuses a write to a user who may only read the tags', function (array $permissions, Closure $write, Closure $is_written): void {
    foreach (['insert', 'update', 'delete', 'restore', 'forceDelete'] as $action) {
        Permission::findOrCreate('default.core_tags.' . $action, 'web');
    }

    $tag = Tag::factory()->create();

    HttpContext::panelActorWithoutApproval(new Tag, ['select']);
    $write($tag);
    expect($is_written($tag))->toBeFalse();

    HttpContext::panelActorWithoutApproval(new Tag, ['select', ...$permissions]);
    $write($tag);
    expect($is_written($tag))->toBeTrue();
})->with([
    'create' => [
        ['insert'],
        static fn (Tag $tag) => Livewire::test(CreateTag::class)->fillForm(['name' => 'Created', 'slug' => 'created'])->call('create'),
        static fn (Tag $tag): bool => Tag::query()->count() === 2,
    ],
    'delete' => [
        ['delete'],
        static fn (Tag $tag) => Livewire::test(EditTag::class, ['record' => $tag->getKey()])->callAction('delete'),
        static fn (Tag $tag): bool => $tag->fresh()->trashed(),
    ],
    'restore' => [
        ['restore', 'update'],
        static function (Tag $tag): void {
            Tag::withTrashed()->whereKey($tag->getKey())->toBase()->update(['deleted_at' => now()]);
            Livewire::test(ListTags::class)
                ->loadTable()
                ->set('tableFilters.deleted_at.value', 'only')
                ->call('mountAction', 'restore', [], ['table' => true, 'recordKey' => (string) $tag->getKey()])
                ->call('callMountedAction');
        },
        static fn (Tag $tag): bool => ! $tag->fresh()->trashed(),
    ],
    'bulk delete' => [
        ['delete'],
        static fn (Tag $tag) => Livewire::test(ListTags::class)
            ->loadTable()
            ->set('selectedTableRecords', [(string) $tag->getKey()])
            ->call('mountAction', 'delete', [], ['table' => true, 'bulk' => true])
            ->call('callMountedAction'),
        static fn (Tag $tag): bool => $tag->fresh()->trashed(),
    ],
]);
