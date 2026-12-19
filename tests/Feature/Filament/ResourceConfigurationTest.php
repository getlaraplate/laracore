<?php

declare(strict_types=1);

use Filament\Schemas\Schema;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resources\ACLS\ACLResource;
use Laraplate\Core\Filament\Resources\CronJobs\CronJobResource;
use Laraplate\Core\Filament\Resources\Fields\FieldResource;
use Laraplate\Core\Filament\Resources\Licenses\LicenseResource;
use Laraplate\Core\Filament\Resources\Modifications\ModificationResource;
use Laraplate\Core\Filament\Resources\Modules\ModuleResource;
use Laraplate\Core\Filament\Resources\Permissions\PermissionResource;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Resources\Settings\SettingResource;
use Laraplate\Core\Filament\Resources\Users\RelationManagers\ApiTokensRelationManager;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;

beforeEach(function (): void {
    if (! class_exists(App\Models\User::class)) {
        class_alias(User::class, App\Models\User::class);
    }

    /** @var App\Models\User $admin */
    $admin = App\Models\User::query()->create(User::factory()->raw([
        'email' => 'admin@example.com',
        'password' => 'Aa1!FilamentAdminPass',
    ]));
    $this->admin = $admin;

    $adminRole = Role::factory()->create(['name' => 'admin']);
    $this->admin->roles()->attach($adminRole);
});

it('exposes expected slugs and relation groups for core resources', function (): void {
    expect(UserResource::getSlug())->toBe('core/users')
        ->and(UserResource::getRelations())->toBe([ApiTokensRelationManager::class]);

    expect(RoleResource::getSlug())->toBe('core/roles')
        ->and(RoleResource::getRelations())->toBe([]);

    expect(PermissionResource::getSlug())->toBe('core/permissions')
        ->and(PermissionResource::getRelations())->toBe([]);

    expect(SettingResource::getSlug())->toBe('core/settings')
        ->and(SettingResource::getRelations())->toBe([]);

    expect(LicenseResource::getSlug())->toBe('core/licenses')
        ->and(LicenseResource::getRelations())->toBe([]);

    expect(CronJobResource::getSlug())->toBe('core/cron-jobs')
        ->and(CronJobResource::getRelations())->toBe([]);

    expect(ModuleResource::getSlug())->toBe('core/modules')
        ->and(ModuleResource::getRelations())->toBe([])
        ->and(array_keys(ModuleResource::getPages()))->toBe(['index', 'edit']);

    expect(ACLResource::getSlug())->toBe('core/acls')
        ->and(ACLResource::getRelations())->toBe([]);
});

it('configures user resource table and applies eager loading scope', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => UserResource::getModel()::query());

    UserResource::table($table);

    $query = $table->getQuery();
    expect($query)->not->toBeNull();
    expect($query->getEagerLoads())->toHaveKey('roles');
});

it('configures role resource table and applies eager loading scope', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => RoleResource::getModel()::query());

    RoleResource::table($table);

    $query = $table->getQuery();
    expect($query)->not->toBeNull();
    expect($query->getEagerLoads())->toHaveKey('permissions');
});

it('configures acl resource table and applies eager loading scope', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => ACLResource::getModel()::query());

    ACLResource::table($table);

    $query = $table->getQuery();
    expect($query)->not->toBeNull();
    expect($query->getEagerLoads())->toHaveKey('permission');
});

it('configures permission resource table without throwing', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => PermissionResource::getModel()::query());

    PermissionResource::table($table);

    expect($table->getQuery())->not->toBeNull();
});

it('configures setting resource table without throwing', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => SettingResource::getModel()::query());

    SettingResource::table($table);

    expect($table->getQuery())->not->toBeNull();
});

it('configures license resource table without throwing', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => LicenseResource::getModel()::query());

    LicenseResource::table($table);

    expect($table->getQuery())->not->toBeNull();
});

it('configures cron job resource table without throwing', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => CronJobResource::getModel()::query());

    CronJobResource::table($table);

    expect($table->getQuery())->not->toBeNull();
});

it('configures modification resource table with eager loaded relations', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => ModificationResource::getModel()::query());

    ModificationResource::table($table);

    $query = $table->getQuery();
    expect($query)->not->toBeNull();
    expect($query->getEagerLoads())->toHaveKeys(['modifier', 'approvals', 'disapprovals']);
});

it('configures core resource forms without throwing', function (): void {
    $this->actingAs($this->admin);

    expect(UserResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(RoleResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(ACLResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(FieldResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(PermissionResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(SettingResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(LicenseResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(CronJobResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
    expect(ModificationResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
});

it('configures field resource table without throwing', function (): void {
    $this->actingAs($this->admin);

    $livewire = $this->createStub(HasTable::class);
    $table = Table::make($livewire);
    $table->query(fn () => FieldResource::getModel()::query());

    FieldResource::table($table);

    expect($table->getQuery())->not->toBeNull();
});
