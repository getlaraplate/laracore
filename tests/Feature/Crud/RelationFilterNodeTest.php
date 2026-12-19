<?php

declare(strict_types=1);

use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * A `relation` node of a list filter is evaluated on one related record: its conditions hold together on the same
 * row of the relation, and `negate` asks for the records with no such row.
 */
beforeEach(function (): void {
    $actor = User::factory()->create(['username' => 'relation_node_actor']);
    $actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($actor);

    $web_a = Role::findOrCreate('rf_a', 'web');
    $api_a = Role::findOrCreate('rf_a', 'api');
    $web_b = Role::findOrCreate('rf_b', 'web');

    $this->both_on_one_role = User::factory()->create(['username' => 'rf_one_role']);
    $this->both_on_one_role->assignRole($web_a);

    $this->split_over_two_roles = User::factory()->create(['username' => 'rf_two_roles']);
    $this->split_over_two_roles->assignRole($api_a, $web_b);

    $this->without_roles = User::factory()->create(['username' => 'rf_no_roles']);
});

/**
 * @param  array<string, mixed>  $node
 * @return list<string>
 */
function relationNodeUsernames(array $node, int $expectedStatus = Response::HTTP_OK): array
{
    $response = test()->postJson(route('core.crud.list', ['module' => 'core', 'entity' => 'users']), [
        'filters' => [['property' => 'username', 'operator' => 'like', 'value' => 'rf_%'], $node],
    ]);

    $response->assertStatus($expectedStatus);

    return collect($response->json('data'))->pluck('username')->sort()->values()->all();
}

/**
 * @param  list<array<string, mixed>>  $conditions
 * @return array<string, mixed>
 */
function relationNode(array $conditions, bool $negate = false): array
{
    return ['relation' => 'roles', 'negate' => $negate, 'filters' => ['operator' => 'and', 'filters' => $conditions]];
}

it('holds the conditions of a relation node on the same related record', function (): void {
    $usernames = relationNodeUsernames(relationNode([
        ['property' => 'name', 'operator' => '=', 'value' => 'rf_a'],
        ['property' => 'guard_name', 'operator' => '=', 'value' => 'web'],
    ]));

    expect($usernames)->toBe(['rf_one_role']);
});

it('returns the records with no related record that matches when the node is negated', function (): void {
    $usernames = relationNodeUsernames(relationNode([
        ['property' => 'name', 'operator' => '=', 'value' => 'rf_a'],
        ['property' => 'guard_name', 'operator' => '=', 'value' => 'web'],
    ], negate: true));

    expect($usernames)->toBe(['rf_no_roles', 'rf_two_roles']);
});

it('refuses a relation that is not one of the entity', function (): void {
    relationNodeUsernames(['relation' => 'no_such_relation', 'filters' => ['operator' => 'and', 'filters' => [['property' => 'id', 'operator' => '=', 'value' => 1]]]], Response::HTTP_BAD_REQUEST);
});

it('refuses a relation node nested in another and a dotted property inside one', function (): void {
    $nested = relationNode([['relation' => 'permissions', 'filters' => ['operator' => 'and', 'filters' => [['property' => 'name', 'operator' => '=', 'value' => 'x']]]]]);
    $dotted = relationNode([['property' => 'permissions.name', 'operator' => '=', 'value' => 'x']]);

    relationNodeUsernames($nested, Response::HTTP_UNPROCESSABLE_ENTITY);
    relationNodeUsernames($dotted, Response::HTTP_UNPROCESSABLE_ENTITY);
});
