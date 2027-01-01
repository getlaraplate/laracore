<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support\Import;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Laraplate\Core\Authorization\ResolvingAuthorization;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\Unattended;
use Spatie\Permission\PermissionRegistrar;

/**
 * The people and the sessions of the import tests. The people are the ones of an installation: the user class of the
 * application, with one role on `web`, where `permission:refresh` creates the permissions of the tables.
 */
final class ImportTestKit
{
    /**
     * A person whose one role holds these permissions, such as `default.users.insert`.
     */
    public static function person(string ...$permissions): User
    {
        return Unattended::run(static function () use ($permissions): User {
            $role = Role::findOrCreate('import_' . uniqid(), 'web');

            foreach ($permissions as $permission) {
                $role->givePermissionTo(self::permission($permission));
            }

            return self::member($role);
        });
    }

    /**
     * A person who holds these operations on the users table.
     */
    public static function userOperator(string ...$operations): User
    {
        return self::person(...array_map(static fn (string $operation): string => 'default.users.' . $operation, $operations));
    }

    public static function superAdmin(): User
    {
        return Unattended::run(static fn (): User => self::member(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));
    }

    /**
     * Signs the person in on `web` in a session of their own, whoever was signed in before.
     */
    public static function signIn(User $person): User
    {
        self::forgetTheRequest();
        test()->flushSession()->actingAs($person, 'web');

        return $person;
    }

    /**
     * Registers the permission for every guard `permission:refresh` serves and returns the one of `web`.
     */
    public static function permission(string $name): Permission
    {
        return Unattended::run(static function () use ($name): Permission {
            Permission::findOrCreate($name, 'api');

            /** @var Permission $permission */
            return Permission::findOrCreate($name, 'web');
        });
    }

    /**
     * Narrows what the role of the person reaches with a permission to the rows whose column holds the value.
     */
    public static function narrow(User $person, string $permission, string $column, string $value): void
    {
        $acl = new ACL;
        $acl->setSkipValidation(true);
        $acl->forceFill([
            'permission_id' => self::permission($permission)->getKey(),
            'role_id' => $person->roles()->sole()->getKey(),
            'filters' => new FiltersGroup([new Filter($column, $value, FilterOperator::Equals)]),
            'unrestricted' => false,
            'priority' => 10,
            'is_active' => true,
        ]);
        Unattended::run(static fn (): bool => $acl->save());
    }

    /**
     * A mapped session of the person, each column of the file on the field of the same name.
     */
    public static function session(?User $author, string $entity, string $csv): ImportSession
    {
        $path = 'imports/' . uniqid() . '.csv';
        Storage::disk('local')->put($path, $csv);
        $columns = explode(',', mb_strstr($csv, "\n", true) ?: $csv);

        return ImportSession::factory()->mapped($entity, array_combine($columns, $columns))->create([
            'user_id' => $author?->getKey(),
            'file_path' => $path,
        ]);
    }

    public static function file(string $csv): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('import.csv', $csv);
    }

    /**
     * Runs the next import waiting on the database queue as a worker does: nobody signed in, nothing remembered.
     */
    public static function work(): void
    {
        self::forgetTheRequest();
        test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'imports']);
    }

    public static function forgetTheRequest(): void
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        Once::flush();
    }

    /**
     * Creates the person as the test, whoever it has signed in.
     */
    private static function member(Role $role): User
    {
        return ResolvingAuthorization::resolve(static function () use ($role): User {
            $user_class = user_class();

            /** @var User $user */
            $user = $user_class::query()->create([...User::factory()->raw(), 'email_verified_at' => now()]);
            $user->assignRole($role);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return $user_class::query()->findOrFail($user->getKey());
        });
    }
}
