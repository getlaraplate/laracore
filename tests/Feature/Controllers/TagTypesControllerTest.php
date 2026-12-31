<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\RegisteredTagTypes;

beforeEach(function (): void {
    RegisteredTagTypes::peopleAndTopics();
    Lang::addLines(['tag_type_fixtures.people' => 'People', 'tag_type_fixtures.topics' => 'Topics'], 'en');
    Lang::addLines(['tag_type_fixtures.people' => 'Persone', 'tag_type_fixtures.topics' => 'Argomenti'], 'it');
});

it('lists the registered types with label and icons', function (string $locale, string $people, string $topics): void {
    app()->setLocale($locale);
    $this->actingAs(User::factory()->create());

    $this->getJson('/app/core/tag-types')
        ->assertOk()
        ->assertJsonPath('data', [
            ['type' => 'people', 'label' => $people, 'heroicon' => 'heroicon-o-users', 'lucide' => 'Users'],
            ['type' => 'topics', 'label' => $topics, 'heroicon' => 'heroicon-o-hashtag', 'lucide' => 'Hash'],
        ]);
})->with([
    'en' => ['en', 'People', 'Topics'],
    'it' => ['it', 'Persone', 'Argomenti'],
]);

it('answers an empty list when no type is registered', function (): void {
    RegisteredTagTypes::only();
    $this->actingAs(User::factory()->create());

    $this->getJson(route('core.tag-types.index'))
        ->assertOk()
        ->assertJsonPath('data', []);
});

it('refuses a guest', function (): void {
    $this->getJson(route('core.tag-types.index'))->assertUnauthorized();
});

it('has an address no generic crud route takes', function (): void {
    $request = Request::create('/app/core/tag-types');
    $routes = array_filter(Route::getRoutes()->getRoutes(), static fn (LaravelRoute $route): bool => ! $route->isFallback && $route->matches($request, includingMethod: false));

    expect(array_values(array_map(static fn (LaravelRoute $route): ?string => $route->getName(), $routes)))->toBe(['core.tag-types.index']);
});
