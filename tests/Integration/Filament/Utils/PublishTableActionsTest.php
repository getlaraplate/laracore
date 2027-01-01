<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Actions\ActionGroup;
use Filament\Tables\Contracts\HasTable as HasTableContract;
use Filament\Tables\Table;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Tests\Support\Unattended;
use Laraplate\Core\Tests\Unit\Filament\Utils\CoreHasTableTraitHarness;

/**
 * Publishing and unpublishing change when a record is live: the table offers them to the holder of the `publish`
 * permission only.
 *
 * @return list<string>
 */
function publishTableActionNames(User $actor): array
{
    test()->actingAs($actor);

    $livewire = Mockery::mock(HasTableContract::class)->shouldIgnoreMissing();
    $table = Table::make($livewire)->query(User::query());

    $configure = new ReflectionMethod(CoreHasTableTraitHarness::class, 'configureActions');
    $configure->setAccessible(true);
    $configure->invoke(
        null,
        $table,
        false,   // hasSoftDeletes
        true,    // hasValidity
        false,   // hasSearchable
        false,   // hasActivation
        false,   // hasTranslations
        false,   // hasLocks
        null,    // actions
        [],      // fixedActions
        'default.users',
        $actor,
    );

    // Record actions are wrapped in an ActionGroup, so the names live one level down.
    return collect($table->getRecordActions())
        ->flatMap(static fn (object $action): array => $action instanceof ActionGroup
            ? $action->getActions()
            : [$action])
        ->map(static fn (object $action): string => method_exists($action, 'getName') ? (string) $action->getName() : '')
        ->all();
}

function publishTableOperator(string ...$operations): User
{
    return Unattended::run(static function () use ($operations): User {
        $role = Role::findOrCreate('table_publish_' . uniqid(), 'web');

        foreach ($operations as $operation) {
            $name = 'default.users.' . $operation;
            Permission::findOrCreate($name, 'web');
            $role->givePermissionTo($name);
        }

        $operator = User::factory()->create();
        $operator->assignRole($role);

        return $operator;
    });
}

it('offers publish and unpublish only to a holder of the publish permission', function (): void {
    expect(publishTableActionNames(publishTableOperator('publish')))->toContain('publish')->toContain('unpublish')
        ->and(publishTableActionNames(publishTableOperator('update')))->not->toContain('publish')->not->toContain('unpublish');
});
