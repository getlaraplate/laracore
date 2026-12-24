<?php

declare(strict_types=1);

namespace Laraplate\Core\ApplicationContent\Contracts;

use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\EvidenceEntity;

/**
 * Opt-in companion to {@see ApplicationContentRetrievalProviderInterface}: a provider that can name the entities
 * (people, locations, organizations, events) carried by contents it already returned. Only contents the
 * authorization allows are considered.
 */
interface ProvidesEvidenceEntities
{
    /**
     * @param  list<int|string>  $recordKeys
     * @return list<EvidenceEntity>
     */
    public function evidenceEntities(
        array $recordKeys,
        string $locale,
        ApplicationContentAuthorization $authorization,
    ): array;
}
