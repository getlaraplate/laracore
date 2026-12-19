<?php

declare(strict_types=1);

namespace Laraplate\Core\ApplicationContent\Contracts;

use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;

/**
 * Opt-in companion to {@see ApplicationContentRetrievalProviderInterface}: a provider that can run the original
 * query together with reworded variants and fuse the lists. The retrieval service applies the same identity,
 * permission and ACL steps as `retrieve()` and hands the resolved authorization to the provider.
 */
interface ProvidesVariantRetrieval
{
    /**
     * @param  list<QueryVariant>  $variants
     */
    public function retrieveWithVariants(
        ApplicationContentQuery $query,
        array $variants,
        VariantFusionOptions $options,
        ApplicationContentAuthorization $authorization,
    ): ApplicationContentResult;
}
