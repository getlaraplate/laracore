<?php

declare(strict_types=1);

use Illuminate\Validation\Rules\Password;
use Laraplate\Core\Inspector\Entities\Table;
use Laraplate\Core\Inspector\SchemaInspector;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\CrudApiExposure;

/**
 * @return array{module: string, entity: string}
 */
function coreCrudRouteParams(string $entity): array
{
    return ['module' => 'core', 'entity' => $entity];
}

beforeEach(function (): void {
    // Write the database setting the per-request overlay reads. A process-level
    // Config::set is discarded when ApplyDatabaseSettingsOverlay runs.
    CrudApiExposure::enable();
    $this->user = User::factory()->create();
    $this->user->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($this->user);
});

// Verify SQLite + Inspector compatibility and model resolution (LaravelTestCase populates HelpersCache so models() works).
test('inspector returns users table with SQLite and tryResolveModel returns User', function (): void {
    $inspected = SchemaInspector::getInstance()->table('users', null);
    expect($inspected)->toBeInstanceOf(Table::class)
        ->and($inspected->columns->isNotEmpty())->toBeTrue('Inspector should return columns for users table');

    $resolved = DynamicEntity::tryResolveModel('users', null);

    /** @var class-string<Illuminate\Database\Eloquent\Model> $expected_user_model */
    $expected_user_model = config('auth.providers.users.model');
    expect($resolved)->toBe($expected_user_model);

    expect(DynamicEntity::tryResolveModel('users', null, 'Core'))->toBe(User::class);
});

// Search API disabled: route and controller method commented out.
// test('api search returns data for valid entity', function (): void {
//     $response = $this->getJson(route('core.api.search', ['entity' => 'users']));
//     $response->assertStatus(200)
//         ->assertJsonStructure([
//             'data' => [
//                 '*' => [
//                     'id', 'name', 'email', 'created_at', 'updated_at',
//                 ],
//             ],
//         ]);
// });
// test('api search returns empty data for invalid entity', function (): void {
//     $response = $this->getJson(route('core.api.search', ['entity' => 'invalid']));
//     $response->assertStatus(200)->assertJson(['data' => []]);
// });
// test('api search supports pagination', function (): void {
//     User::factory()->count(5)->create();
//     $response = $this->getJson(route('core.api.search', ['entity' => 'users', 'page' => 1, 'per_page' => 3]));
//     $response->assertStatus(200)->assertJsonStructure(['data' => [], 'meta' => ['current_page', 'per_page', 'total']]);
// });
// test('api search supports filtering', function (): void {
//     User::factory()->create(['name' => 'John Doe']);
//     User::factory()->create(['name' => 'Jane Smith']);
//     $response = $this->getJson(route('core.api.search', [
//         'entity' => 'users',
//         'filters' => [['property' => 'name', 'value' => 'John', 'operator' => 'contains']],
//     ]));
//     $response->assertStatus(200);
//     $data = $response->json('data');
//     expect($data)->toHaveCount(1);
//     expect($data[0]['name'])->toBe('John Doe');
// });
// test('api search supports sorting', function (): void {
//     User::factory()->create(['name' => 'Z User']);
//     User::factory()->create(['name' => 'A User']);
//     $response = $this->getJson(route('core.api.search', ['entity' => 'users', 'sort' => 'name', 'order' => 'asc']));
//     $response->assertStatus(200);
//     $data = $response->json('data');
//     expect($data)->toHaveCount(3);
//     expect($data[0]['name'])->toBe('A User');
// });

test('api select returns data for valid entity', function (): void {
    $response = $this->getJson(route('core.api.list', coreCrudRouteParams('users')));

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id', 'name', 'email',
                ],
            ],
        ]);
});

test('api list defaults to look-ahead: hasMore, lookahead mode, no total', function (): void {
    User::factory()->count(5)->create();

    // No `totals` param: the default is now look-ahead (no COUNT).
    $response = $this->getJson(route('core.api.list', coreCrudRouteParams('users') + [
        'page' => 1,
        'pagination' => 2,
    ]));

    $response->assertStatus(200)
        ->assertJsonPath('meta.hasMore', true)
        ->assertJsonPath('meta.mode', 'lookahead')
        ->assertJsonMissingPath('meta.totalRecords')
        ->assertJsonMissingPath('meta.totalPages');

    expect($response->json('data'))->toHaveCount(2);
});

test('api list computes the exact total and counted mode when totals=true', function (): void {
    User::factory()->count(5)->create();

    $response = $this->getJson(route('core.api.list', coreCrudRouteParams('users') + [
        'page' => 1,
        'pagination' => 2,
        'totals' => 1,
    ]));

    // 5 factory users + the acting superadmin = 6 rows, 3 pages of 2.
    $response->assertStatus(200)
        ->assertJsonPath('meta.totalRecords', 6)
        ->assertJsonPath('meta.totalPages', 3)
        ->assertJsonPath('meta.mode', 'counted')
        ->assertJsonMissingPath('meta.hasMore');
});

test('api detail returns specific record', function (): void {
    $response = $this->getJson(route('core.api.detail', [
        ...coreCrudRouteParams('users'),
        'id' => $this->user->id,
    ]));

    $response->assertStatus(200)
        ->assertJson([
            'data' => [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ],
        ]);
});

test('api detail returns 404 for non-existent record', function (): void {
    $response = $this->getJson(route('core.api.detail', [
        ...coreCrudRouteParams('users'),
        'id' => 99999,
    ]));

    $response->assertStatus(404);
});

test('api insert creates new record', function (): void {
    Password::defaults(static fn () => Password::min(8)->letters()->mixedCase()->numbers()->symbols());

    $userData = [
        'name' => 'New User',
        'username' => 'newuser',
        'email' => 'new@example.com',
        'password' => 'Aa1!VeryUniqueTestPass',
    ];

    $response = $this->postJson(route('core.api.insert', coreCrudRouteParams('users')), $userData);

    $response->assertStatus(201)
        ->assertJsonStructure([
            'data' => [
                'id', 'name', 'email',
            ],
        ]);

    $this->assertDatabaseHas($this->user->getTable(), [
        'name' => 'New User',
        'email' => 'new@example.com',
    ], $this->user->getConnectionName());
});

test('api insert validates required fields', function (): void {
    $response = $this->postJson(route('core.api.insert', coreCrudRouteParams('users')), []);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['name', 'email', 'password']);
});

test('api insert rejects weak password and does not create record', function (): void {
    Password::defaults(static fn () => Password::min(8)->letters()->mixedCase()->numbers()->symbols());

    $userData = [
        'name' => 'Weak Password User',
        'username' => 'weakpassworduser',
        'email' => 'weak@example.com',
        'password' => 'password',
    ];

    $response = $this->postJson(route('core.api.insert', coreCrudRouteParams('users')), $userData);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['password']);

    $this->assertDatabaseMissing($this->user->getTable(), [
        'email' => 'weak@example.com',
    ], $this->user->getConnectionName());
});

test('api update modifies existing record', function (): void {
    $updateData = [
        'name' => 'Updated User',
        'email' => 'updated@example.com',
    ];

    $response = $this->putJson(route('core.api.replace', [
        ...coreCrudRouteParams('users'),
        'id' => $this->user->id,
    ]), $updateData);

    $response->assertStatus(200);
    $data = $response->json('data');
    expect($data)->toBeArray()->toHaveCount(1);
    expect($data[0])->toMatchArray([
        'id' => $this->user->id,
        'name' => 'Updated User',
        'email' => 'updated@example.com',
    ]);

    $this->assertDatabaseHas($this->user->getTable(), [
        'id' => $this->user->id,
        'name' => 'Updated User',
        'email' => 'updated@example.com',
    ], $this->user->getConnectionName());
});

test('api update returns 404 for non-existent record', function (): void {
    $updateData = [
        'name' => 'Updated User',
    ];

    $response = $this->putJson(route('core.api.replace', [
        ...coreCrudRouteParams('users'),
        'id' => 99999,
    ]), $updateData);

    $response->assertStatus(404);
});

test('api delete removes record', function (): void {
    $response = $this->deleteJson(route('core.api.delete', [
        ...coreCrudRouteParams('users'),
        'id' => $this->user->id,
    ]));

    $response->assertStatus(200);

    $this->assertDatabaseMissing($this->user->getTable(), [
        'id' => $this->user->id,
    ], $this->user->getConnectionName());
});

test('api delete returns 404 for non-existent record', function (): void {
    $response = $this->deleteJson(route('core.api.delete', [
        ...coreCrudRouteParams('users'),
        'id' => 99999,
    ]));

    $response->assertStatus(404);
});

test('api tree returns hierarchical data', function (): void {
    $response = $this->getJson(route('core.api.tree', coreCrudRouteParams('roles')));

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                '*' => [
                    'id', 'name',
                ],
            ],
        ]);
});

test('api history returns record history', function (): void {
    $response = $this->getJson(route('core.api.history', [
        ...coreCrudRouteParams('users'),
        'id' => $this->user->id,
    ]));

    $response->assertStatus(200)
        ->assertJsonStructure([
            'data' => [
                'record',
                'history',
            ],
        ]);
});

// test('api search handles complex filters', ...);
// test('api search handles multiple sort fields', ...);
// test('api search handles limit parameter', ...);
// test('api search handles offset parameter', ...);
// test('api search returns proper error for invalid entity', ...);
// test('api search handles empty results gracefully', ...);
