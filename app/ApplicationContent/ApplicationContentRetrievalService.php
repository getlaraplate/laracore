<?php

declare(strict_types=1);

namespace Modules\Core\ApplicationContent;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Modules\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Modules\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderRegistryInterface;
use Modules\Core\ApplicationContent\Contracts\ProvidesAnalysisPerspectives;
use Modules\Core\ApplicationContent\Contracts\ProvidesEvidenceEntities;
use Modules\Core\ApplicationContent\Contracts\ProvidesPermissionModel;
use Modules\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Modules\Core\ApplicationContent\Data\AnalysisPerspective;
use Modules\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Modules\Core\ApplicationContent\Data\ApplicationContentQuery;
use Modules\Core\ApplicationContent\Data\ApplicationContentResult;
use Modules\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Modules\Core\ApplicationContent\Data\EvidenceEntity;
use Modules\Core\ApplicationContent\Exceptions\ApplicationContentUnavailableException;
use Modules\Core\Models\User;
use Modules\Core\Search\DTOs\QueryVariant;
use Modules\Core\Search\DTOs\VariantFusionOptions;
use Modules\Core\Services\Authorization\AuthorizationService;
use Nwidart\Modules\Facades\Module;
use Throwable;

final readonly class ApplicationContentRetrievalService
{
    public function __construct(
        private ApplicationContentRetrievalProviderRegistryInterface $providers,
        private AuthorizationService $authorization,
    ) {}

    public function retrieve(Request $request, ApplicationContentQuery $query): ApplicationContentResult
    {
        try {
            [$provider, $descriptor, $authorization] = $this->authorizeSource($request, $query->source, $query->locale);

            $result = $provider->retrieve($query, $authorization);

            $this->assertResultInvariants($result, $descriptor, $query);

            return $result;
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    /**
     * @param  list<QueryVariant>  $variants
     */
    public function retrieveWithVariants(
        Request $request,
        ApplicationContentQuery $query,
        array $variants,
        VariantFusionOptions $options,
    ): ApplicationContentResult {
        try {
            [$provider, $descriptor, $authorization] = $this->authorizeSource($request, $query->source, $query->locale);

            if (! $provider instanceof ProvidesVariantRetrieval) {
                throw new ApplicationContentUnavailableException;
            }

            $result = $provider->retrieveWithVariants($query, $variants, $options, $authorization);

            $this->assertResultInvariants($result, $descriptor, $query);

            return $result;
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    /**
     * @param  list<int|string>  $recordKeys
     * @return list<EvidenceEntity>
     */
    public function evidenceEntities(Request $request, string $source, array $recordKeys, string $locale): array
    {
        try {
            [$provider, , $authorization] = $this->authorizeSource($request, $source, $locale);

            if (! $provider instanceof ProvidesEvidenceEntities) {
                throw new ApplicationContentUnavailableException;
            }

            return $provider->evidenceEntities($recordKeys, $locale, $authorization);
        } catch (Throwable $exception) {
            throw $this->unavailable($exception);
        }
    }

    /**
     * @return list<AnalysisPerspective>
     */
    public function analysisPerspectives(string $source): array
    {
        $provider = $this->providers->providerFor($source);

        return $provider instanceof ProvidesAnalysisPerspectives ? $provider->analysisPerspectives() : [];
    }

    private function unavailable(Throwable $exception): ApplicationContentUnavailableException
    {
        return $exception instanceof ApplicationContentUnavailableException
            ? $exception
            : new ApplicationContentUnavailableException;
    }

    /**
     * Identity, descriptor, permission and ACL steps shared by every call that reads content.
     *
     * @return array{0: ApplicationContentRetrievalProviderInterface, 1: ApplicationContentSourceDescriptor, 2: ApplicationContentAuthorization}
     */
    private function authorizeSource(Request $request, string $source, string $locale): array
    {
        $this->assertConsistentIdentity($request);
        $provider = $this->providers->providerFor($source)
            ?? throw new ApplicationContentUnavailableException;
        $descriptor = $this->providers->descriptorFor($source)
            ?? throw new ApplicationContentUnavailableException;

        $this->assertDescriptorAvailable($descriptor, $source, $locale);

        $permission_name = $provider instanceof ProvidesPermissionModel
            ? $this->authorization->ensurePermissionForClass(
                $request,
                $provider->permissionModel(),
                'select',
            )
            : $this->authorization->ensurePermission(
                $request,
                $descriptor->entity,
                'select',
            );
        // The providers hand the filters to the CRUD query builder and the search, neither of which knows the
        // ACL placeholders.
        $acl_filters = $this->authorization->resolvedAclFilters($permission_name);

        return [$provider, $descriptor, new ApplicationContentAuthorization($permission_name, $acl_filters)];
    }

    private function assertConsistentIdentity(Request $request): void
    {
        $request_user = $request->user();
        $guard_user = Auth::user();

        if (! $request_user instanceof User
            || ! $guard_user instanceof User
            || $request_user !== $guard_user
            || $request_user->getAuthIdentifier() === null
            || $request_user->isGuest()) {
            throw new ApplicationContentUnavailableException;
        }
    }

    private function assertDescriptorAvailable(
        ApplicationContentSourceDescriptor $descriptor,
        string $source,
        string $locale,
    ): void {
        $module = Str::studly($descriptor->module);

        if ($descriptor->source !== $source
            || ! Module::isEnabled($module)
            || ! in_array($locale, $descriptor->supportedLocales, true)) {
            throw new ApplicationContentUnavailableException;
        }
    }

    private function assertResultInvariants(
        ApplicationContentResult $result,
        ApplicationContentSourceDescriptor $descriptor,
        ApplicationContentQuery $query,
    ): void {
        if ($result->source !== $descriptor->source
            || ! in_array($result->strategy, $descriptor->capabilities, true)
            || $query->limit < count($result->hits)) {
            throw new ApplicationContentUnavailableException;
        }

        $hit_ids = [];

        foreach ($result->hits as $hit) {
            if ($hit->source !== $descriptor->source
                || $hit->module !== $descriptor->module
                || $hit->entity !== $descriptor->entity
                || ! in_array($hit->locale, $descriptor->supportedLocales, true)) {
                throw new ApplicationContentUnavailableException;
            }

            $hit_ids[] = $hit->id;
        }

        if (count(array_unique($hit_ids)) !== count($hit_ids)) {
            throw new ApplicationContentUnavailableException;
        }
    }
}
