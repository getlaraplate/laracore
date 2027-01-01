<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Once;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalProviderRegistry;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalService;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentHit;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\ApplicationContent\Exceptions\ApplicationContentUnavailableException;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Casts\WhereClause;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\AclResolverService;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Tests\Stubs\ApplicationContent\CapturingApplicationContentProvider;
use Laraplate\Core\Tests\Support\Unattended;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

function applicationContentServiceHit(int $key = 1): ApplicationContentHit
{
    return CapturingApplicationContentProvider::defaultHit($key);
}

beforeEach(function (): void {
    Cache::flush();
    Once::flush();
    $this->permission = Permission::query()->firstOrCreate([
        'name' => 'default.users.select',
        'guard_name' => 'web',
    ]);
    $this->user = User::factory()->create();
    $this->user->givePermissionTo($this->permission);
    Auth::login($this->user);
    $this->request = Request::create('/app/ai/messages', 'POST');
    $this->request->setUserResolver(fn (): User => $this->user);
    $this->provider = new CapturingApplicationContentProvider(
        new ApplicationContentSourceDescriptor(
            'core.users',
            'core',
            'users',
            ['en'],
            ['lexical'],
            ['user_help'],
        ),
    );
    $this->registry = new ApplicationContentRetrievalProviderRegistry;
    $this->registry->register($this->provider);
    $this->service = new ApplicationContentRetrievalService(
        $this->registry,
        new AuthorizationService(new AclResolverService),
    );
});

it('authorizes and returns bounded provider evidence', function (): void {
    $result = $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    );

    expect($result->hits)->toHaveCount(1)
        ->and($this->provider->calls)->toBe(1)
        ->and($this->provider->capturedAuthorization?->permissionName)->toBe('default.users.select')
        ->and($this->provider->capturedAuthorization?->filters)->toBeNull();
});

it('uses the descriptor snapshot instead of re-reading mutable provider metadata', function (): void {
    $this->provider->source = new ApplicationContentSourceDescriptor(
        'missing.changed',
        'missing',
        'changed',
        ['en'],
        ['lexical'],
        ['changed_help'],
    );

    $result = $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    );

    expect($result->source)->toBe('core.users')
        ->and($this->provider->calls)->toBe(1);
});

it('passes server-resolved row ACL filters to the provider', function (): void {
    $role = Unattended::run(fn (): Role => Role::factory()->create(['name' => 'limited_' . uniqid(), 'guard_name' => 'web'])->givePermissionTo($this->permission));
    $acl = new ACL;
    $acl->setSkipValidation(true);
    $acl->forceFill([
        'permission_id' => $this->permission->id,
        'filters' => new FiltersGroup([
            new Filter('users.id', [1], FilterOperator::In),
        ], WhereClause::And),
        'unrestricted' => false,
        'priority' => 10,
        'is_active' => true,
    ]);
    Unattended::run(function () use ($acl, $role): void {
        $acl->save();
        $this->user->assignRole($role);
    });
    Cache::flush();

    $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    );

    expect($this->provider->capturedAuthorization?->filters)->toBeInstanceOf(FiltersGroup::class);
});

it('passes the row ACL filters to the provider with their placeholders resolved', function (): void {
    $role = Unattended::run(fn (): Role => Role::factory()->create(['name' => 'limited_' . uniqid(), 'guard_name' => 'web'])->givePermissionTo($this->permission));
    $acl = new ACL;
    $acl->setSkipValidation(true);
    $acl->forceFill([
        'permission_id' => $this->permission->id,
        'role_id' => $role->id,
        'filters' => new FiltersGroup([
            new Filter('created_at', '@now', FilterOperator::LessEquals),
        ], WhereClause::And),
        'unrestricted' => false,
        'priority' => 10,
        'is_active' => true,
    ]);
    Unattended::run(function () use ($acl, $role): void {
        $acl->save();
        $this->user->assignRole($role);
    });
    Cache::flush();

    $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    );

    expect($this->provider->capturedAuthorization?->filters?->filters[0]->value)->toBeInstanceOf(Carbon\CarbonInterface::class);
});

it('fails closed before provider execution for missing or mismatched identity', function (string $case): void {
    if ($case === 'missing') {
        Auth::logout();
        $this->request->setUserResolver(static fn (): null => null);
    } else {
        Auth::login(User::factory()->create());
    }

    expect(fn () => $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    ))->toThrow(ApplicationContentUnavailableException::class)
        ->and($this->provider->calls)->toBe(0);
})->with(['missing', 'mismatched']);

it('rejects the configured guest before provider execution', function (): void {
    config()->set('permission.users.guest', 'visitor');
    $guest = User::factory()->create([
        'name' => 'visitor',
        'username' => 'visitor',
        'email' => 'visitor@example.test',
    ]);
    $guest->givePermissionTo($this->permission);
    Auth::login($guest);
    $this->request->setUserResolver(static fn (): User => $guest);

    expect(fn () => $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    ))->toThrow(ApplicationContentUnavailableException::class)
        ->and($this->provider->calls)->toBe(0);
});

it('fails closed before provider execution when guest classification fails', function (): void {
    config()->set('permission.users.guest', '');

    expect(fn () => $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    ))->toThrow(ApplicationContentUnavailableException::class)
        ->and($this->provider->calls)->toBe(0);
});

it('fails closed before provider execution for unknown source or permission denial', function (string $case): void {
    $query = new ApplicationContentQuery('core.users', 'visible record', 'en', 5);

    if ($case === 'unknown') {
        $query = new ApplicationContentQuery('core.unknown', 'visible record', 'en', 5);
    } else {
        $denied = User::factory()->create();
        Auth::login($denied);
        $this->request->setUserResolver(static fn (): User => $denied);
    }

    expect(fn () => $this->service->retrieve($this->request, $query))
        ->toThrow(ApplicationContentUnavailableException::class)
        ->and($this->provider->calls)->toBe(0);
})->with(['unknown', 'denied']);

it('rejects a provider from a disabled module before execution', function (): void {
    $provider = new CapturingApplicationContentProvider(
        new ApplicationContentSourceDescriptor(
            'missing.records',
            'missing',
            'records',
            ['en'],
            ['lexical'],
            ['record_help'],
        ),
    );
    $registry = new ApplicationContentRetrievalProviderRegistry;
    $registry->register($provider);
    $service = new ApplicationContentRetrievalService(
        $registry,
        new AuthorizationService(new AclResolverService),
    );

    expect(fn () => $service->retrieve(
        $this->request,
        new ApplicationContentQuery('missing.records', 'visible record', 'en', 5),
    ))->toThrow(ApplicationContentUnavailableException::class)
        ->and($provider->calls)->toBe(0);
});

it('normalizes provider failures and invalid result invariants', function (string $case): void {
    if ($case === 'exception') {
        $this->provider->failure = new RuntimeException('Sensitive provider details');
    } elseif ($case === 'wrong-source') {
        $this->provider->result = new ApplicationContentResult('core.other', [], 'lexical', false);
    } else {
        $this->provider->result = new ApplicationContentResult(
            'core.users',
            array_map(applicationContentServiceHit(...), range(1, 6)),
            'lexical',
            false,
        );
    }

    expect(fn () => $this->service->retrieve(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
    ))->toThrow(ApplicationContentUnavailableException::class, 'Application content is unavailable.');
})->with(['exception', 'wrong-source', 'oversized']);
