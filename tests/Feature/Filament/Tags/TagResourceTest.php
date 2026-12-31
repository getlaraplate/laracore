<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Laraplate\Core\Filament\Resources\Tags\Pages\ListTags;
use Laraplate\Core\Filament\Resources\Tags\TagResource;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\HttpContext;
use Laraplate\Core\Tests\Support\RegisteredTagTypes;
use Livewire\Livewire;

it('is in the panel, at core/tags, in the group of Core', function (): void {
    expect(TagResource::getModel())->toBe(Tag::class)
        ->and(TagResource::getSlug())->toBe('core/tags')
        ->and(TagResource::getNavigationGroup())->toBe('app.navigation.core')
        ->and(array_keys(TagResource::getPages()))->toBe(['index', 'create', 'edit'])
        ->and(Filament::getPanel('admin')->getResources())->toContain(TagResource::class);
});

it('shares its address with no other resource of the panel', function (): void {
    $slugs = array_map(static fn (string $resource): string => $resource::getSlug(), Filament::getPanel('admin')->getResources());

    expect(array_keys($slugs, 'core/tags', true))->toHaveCount(1);
});

it('names tags in the language of the page', function (string $locale, string $singular, string $plural): void {
    app()->setLocale($locale);

    expect(TagResource::getModelLabel())->toBe($singular)
        ->and(TagResource::getPluralModelLabel())->toBe($plural)
        ->and(TagResource::getNavigationLabel())->toBe($plural);
})->with([
    'de' => ['de', 'Tag', 'Tags'],
    'en' => ['en', 'Tag', 'Tags'],
    'es' => ['es', 'Etiqueta', 'Etiquetas'],
    'it' => ['it', 'Tag', 'Tag'],
    'sl' => ['sl', 'Oznaka', 'Oznake'],
]);

it('opens every page in the browser with no type registered', function (): void {
    RegisteredTagTypes::only();
    $tag = Tag::factory()->create(['type' => null]);
    // The factory leaves half of its users unverified, and the panel sends those to verify their email.
    $actor = User::factory()->create(['email_verified_at' => now()]);
    $actor->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));
    $this->actingAs($actor, 'admin');

    $this->get(TagResource::getUrl('index'))->assertOk();
    $this->get(TagResource::getUrl('create'))->assertOk();
    $this->get(TagResource::getUrl('edit', ['record' => $tag]))->assertOk();
});

/**
 * It proves the permissions of guard `web`.
 */
it('shows no tag to a user without the permission on tags', function (): void {
    Tag::factory()->create();
    HttpContext::panelActorWithoutApproval(new User, ['select']);
    Spatie\Permission\Models\Permission::findOrCreate('default.core_tags.select', 'web');

    Livewire::test(ListTags::class)->loadTable()->assertForbidden();
});
