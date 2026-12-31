<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Spatie\Permission\PermissionRegistrar;

/**
 * The backoffice as a browser meets it: the address of a page, then the endpoint of Livewire, both through the
 * middleware of the panel.
 *
 * The user is the one of an installation: signed in on the guard of the panel, `admin`, where the permission `*` lets
 * them in, with the permissions of the tables on `web`, where `permission:refresh` creates them (and on `api`).
 */
final class BackofficeBrowser
{
    /**
     * Signs in a user who may enter the panel and holds these operations on the table of the model.
     */
    public static function signIn(Model $model, string ...$operations): User
    {
        if (! class_exists(\App\Models\User::class)) {
            class_alias(User::class, \App\Models\User::class);
        }

        foreach ([ActionEnum::Select, ActionEnum::Insert, ActionEnum::Update, ActionEnum::Delete, ActionEnum::Restore, ActionEnum::ForceDelete] as $operation) {
            foreach (['web', 'api'] as $guard) {
                Permission::findOrCreate(PermissionName::forModel($model, $operation->value), $guard);
            }
        }

        $entry = ['name' => '*', 'guard_name' => 'admin'];
        $permissions = DB::table(new Permission()->getTable());

        if ($permissions->clone()->where($entry)->doesntExist()) {
            // Written as a row: the rules of the model do not take the name.
            $permissions->insert([...$entry, 'created_at' => now(), 'updated_at' => now()]);
        }

        $door = Role::findOrCreate('backoffice', 'admin');
        $door->givePermissionTo(Permission::query()->where($entry)->sole());
        $role = Role::findOrCreate('operator_' . uniqid(), 'web');

        foreach ($operations as $operation) {
            $role->givePermissionTo(PermissionName::forModel($model, $operation));
        }

        /** @var User $user */
        $user = \App\Models\User::query()->create([...User::factory()->raw(), 'email_verified_at' => now()]);
        $user->assignRole($door, $role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        test()->actingAs($user, 'admin');
        Filament::setCurrentPanel('admin');
        Once::flush();

        return $user;
    }

    /**
     * Gives the signed-in user one more role, on the guard where the permissions of the tables are.
     */
    public static function grant(User $user, string ...$permissions): Role
    {
        $role = Role::findOrCreate('extra_' . uniqid(), 'web');

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Once::flush();

        return $role;
    }

    /**
     * Presses a button of a row of the list and confirms it, with the values of its form.
     *
     * @param  array<string, mixed>  $data
     */
    public static function pressOnRow(string $snapshot, string $action, int|string $record, array $data = []): TestResponse
    {
        $asked = self::call($snapshot, 'mountAction', [], $action, [], ['table' => true, 'recordKey' => (string) $record]);

        if ($asked->getStatusCode() !== 200) {
            return $asked;
        }

        $values = [];

        foreach ($data as $field => $value) {
            $values['mountedActions.0.data.' . $field] = $value;
        }

        return self::call(self::snapshot($asked), 'callMountedAction', $values);
    }

    public static function open(string $url): TestResponse
    {
        self::startRequest();

        return test()->get($url);
    }

    /**
     * The state of the page of a record, as the opened page or the last answer of the endpoint carries it. Another
     * component of the opened page is told by a property only it has.
     */
    public static function snapshot(TestResponse $response, string $marker = '"activeRelationManager"'): string
    {
        $content = (string) $response->getContent();

        if (json_validate($content)) {
            return (string) $response->json('components.0.snapshot');
        }

        preg_match_all('/wire:snapshot="([^"]+)"/', $content, $matches);

        return collect($matches[1])
            ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
            ->sole(static fn (string $snapshot): bool => str_contains($snapshot, $marker));
    }

    /**
     * @param  array<string, mixed>  $updates  the properties changed in the browser
     */
    public static function call(string $snapshot, string $method, array $updates = [], mixed ...$parameters): TestResponse
    {
        self::startRequest();

        return test()->withHeaders(['X-Livewire' => '1'])->postJson(app(HandleRequests::class)->getUpdateUri(), [
            '_token' => csrf_token(),
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => (object) $updates,
                'calls' => [['path' => '', 'method' => $method, 'params' => $parameters, 'metadata' => (object) []]],
            ]],
        ]);
    }

    /**
     * Presses a button of the page and confirms it.
     */
    public static function press(string $snapshot, string $action): TestResponse
    {
        $asked = self::call($snapshot, 'mountAction', [], $action);

        return $asked->getStatusCode() === 200 ? self::call(self::snapshot($asked), 'callMountedAction') : $asked;
    }

    /**
     * Each request starts on the default guard of the application, with the user read again and nothing kept by
     * Livewire: it would skip the middleware of the panel for a page it has just served.
     */
    private static function startRequest(): void
    {
        $guard = Auth::guard('admin');
        $guard->setUser(\App\Models\User::query()->withoutGlobalScopes()->findOrFail($guard->id()));
        Auth::shouldUse('web');
        Livewire::flushState();
        Once::flush();
    }
}
