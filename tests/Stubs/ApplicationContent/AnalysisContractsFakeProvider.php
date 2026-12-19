<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\ApplicationContent;

use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesAnalysisPerspectives;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesEvidenceEntities;
use Laraplate\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Laraplate\Core\ApplicationContent\Data\AnalysisPerspective;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentQuery;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentResult;
use Laraplate\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Laraplate\Core\ApplicationContent\Data\EvidenceEntity;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;

final class AnalysisContractsFakeProvider implements ApplicationContentRetrievalProviderInterface, ProvidesAnalysisPerspectives, ProvidesEvidenceEntities, ProvidesVariantRetrieval
{
    /**
     * @var list<\Laraplate\Core\Search\DTOs\QueryVariant>
     */
    public array $capturedVariants = [];

    public ?VariantFusionOptions $capturedOptions = null;

    public ?ApplicationContentAuthorization $capturedAuthorization = null;

    /**
     * @var list<int|string>
     */
    public array $capturedRecordKeys = [];

    public ?ApplicationContentResult $result = null;

    public function __construct(public ApplicationContentSourceDescriptor $source) {}

    public function descriptor(): ApplicationContentSourceDescriptor
    {
        return $this->source;
    }

    public function retrieve(
        ApplicationContentQuery $query,
        ApplicationContentAuthorization $authorization,
    ): ApplicationContentResult {
        return new ApplicationContentResult($query->source, [], 'lexical', false);
    }

    public function retrieveWithVariants(
        ApplicationContentQuery $query,
        array $variants,
        VariantFusionOptions $options,
        ApplicationContentAuthorization $authorization,
    ): ApplicationContentResult {
        $this->capturedVariants = $variants;
        $this->capturedOptions = $options;
        $this->capturedAuthorization = $authorization;

        return $this->result ?? new ApplicationContentResult(
            $query->source,
            [CapturingApplicationContentProvider::defaultHit()],
            'lexical',
            false,
        );
    }

    public function evidenceEntities(
        array $recordKeys,
        string $locale,
        ApplicationContentAuthorization $authorization,
    ): array {
        $this->capturedRecordKeys = $recordKeys;
        $this->capturedAuthorization = $authorization;

        return [new EvidenceEntity('Mario Rossi', 'people', 2)];
    }

    public function analysisPerspectives(): array
    {
        return [new AnalysisPerspective('economy', 'Economy', 'Economic angle')];
    }
}
