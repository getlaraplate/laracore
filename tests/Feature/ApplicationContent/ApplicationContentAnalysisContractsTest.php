<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Once;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalProviderRegistry;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalService;
use Laraplate\Core\ApplicationContent\Data\AnalysisPerspective;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\ApplicationContent\Exceptions\ApplicationContentUnavailableException;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\User;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use Laraplate\Core\Services\AclResolverService;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Tests\Stubs\ApplicationContent\AnalysisContractsFakeProvider;
use Laraplate\Core\Tests\Stubs\ApplicationContent\CapturingApplicationContentProvider;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

function analysisContractsDescriptor(string $source = 'core.users'): ApplicationContentSourceDescriptor
{
    return new ApplicationContentSourceDescriptor($source, 'core', 'users', ['en'], ['lexical'], ['user_help']);
}

function analysisContractsOptions(): VariantFusionOptions
{
    return new VariantFusionOptions(true, 3, 1.0, 0.5, 0.3, 0.5, 30);
}

beforeEach(function (): void {
    Cache::flush();
    Once::flush();
    $permission = Permission::query()->firstOrCreate(['name' => 'default.users.select', 'guard_name' => 'web']);
    $this->user = User::factory()->create();
    $this->user->givePermissionTo($permission);
    Auth::login($this->user);
    $this->request = Request::create('/app/ai/messages', 'POST');
    $this->request->setUserResolver(fn (): User => $this->user);
    $this->provider = new AnalysisContractsFakeProvider(analysisContractsDescriptor());
    $this->plain = new CapturingApplicationContentProvider(analysisContractsDescriptor('core.plain'));
    $registry = new ApplicationContentRetrievalProviderRegistry;
    $registry->register($this->provider);
    $registry->register($this->plain);
    $this->service = new ApplicationContentRetrievalService(
        $registry,
        new AuthorizationService(new AclResolverService),
    );
});

it('passes variants, options and the resolved authorization to the provider', function (): void {
    $variants = [new QueryVariant('economic effects', 'llm')];
    $options = analysisContractsOptions();

    $result = $this->service->retrieveWithVariants(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
        $variants,
        $options,
    );

    expect($result->hits)->toHaveCount(1)
        ->and($this->provider->capturedVariants)->toBe($variants)
        ->and($this->provider->capturedOptions)->toBe($options)
        ->and($this->provider->capturedAuthorization?->permissionName)->toBe('default.users.select');
});

it('enforces the result invariants on variant retrieval', function (): void {
    $this->provider->result = new ApplicationContentResult('core.users', [
        CapturingApplicationContentProvider::defaultHit(1),
        CapturingApplicationContentProvider::defaultHit(2),
    ], 'lexical', false);

    expect(fn () => $this->service->retrieveWithVariants(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 1),
        [],
        analysisContractsOptions(),
    ))->toThrow(ApplicationContentUnavailableException::class);
});

it('rejects variant retrieval and entities for a provider without the contract', function (): void {
    expect(fn () => $this->service->retrieveWithVariants(
        $this->request,
        new ApplicationContentQuery('core.plain', 'visible record', 'en', 5),
        [],
        analysisContractsOptions(),
    ))->toThrow(ApplicationContentUnavailableException::class)
        ->and(fn () => $this->service->evidenceEntities($this->request, 'core.plain', [1], 'en'))
        ->toThrow(ApplicationContentUnavailableException::class);
});

it('rejects a guest request like retrieve does', function (): void {
    Auth::logout();

    expect(fn () => $this->service->retrieveWithVariants(
        $this->request,
        new ApplicationContentQuery('core.users', 'visible record', 'en', 5),
        [],
        analysisContractsOptions(),
    ))->toThrow(ApplicationContentUnavailableException::class)
        ->and(fn () => $this->service->evidenceEntities($this->request, 'core.users', [1], 'en'))
        ->toThrow(ApplicationContentUnavailableException::class)
        ->and($this->provider->capturedAuthorization)->toBeNull();
});

it('passes the authorization to the evidence entities call', function (): void {
    $entities = $this->service->evidenceEntities($this->request, 'core.users', [1, 'a'], 'en');

    expect($entities)->toHaveCount(1)
        ->and($entities[0]->name)->toBe('Mario Rossi')
        ->and($this->provider->capturedRecordKeys)->toBe([1, 'a'])
        ->and($this->provider->capturedAuthorization?->permissionName)->toBe('default.users.select');
});

it('lists perspectives, and none for a provider without the contract or an unknown source', function (): void {
    expect($this->service->analysisPerspectives('core.users'))->toHaveCount(1)
        ->and($this->service->analysisPerspectives('core.plain'))->toBe([])
        ->and($this->service->analysisPerspectives('core.unknown'))->toBe([]);
});

it('normalizes a perspective key and rejects an empty label or key', function (): void {
    $perspective = new AnalysisPerspective(' Economia Globale ', 'Economia', 'Angolo economico');

    expect($perspective->key)->toBe('economia-globale')
        ->and(fn () => new AnalysisPerspective('economy', '  ', ''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AnalysisPerspective('  ', 'Economy', ''))->toThrow(InvalidArgumentException::class);
});
