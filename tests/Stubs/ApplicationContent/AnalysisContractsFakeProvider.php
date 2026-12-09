<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Stubs\ApplicationContent;

use Modules\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderInterface;
use Modules\Core\ApplicationContent\Contracts\ProvidesAnalysisPerspectives;
use Modules\Core\ApplicationContent\Contracts\ProvidesEvidenceEntities;
use Modules\Core\ApplicationContent\Contracts\ProvidesVariantRetrieval;
use Modules\Core\ApplicationContent\Data\AnalysisPerspective;
use Modules\Core\ApplicationContent\Data\ApplicationContentAuthorization;
use Modules\Core\ApplicationContent\Data\ApplicationContentQuery;
use Modules\Core\ApplicationContent\Data\ApplicationContentResult;
use Modules\Core\ApplicationContent\Data\ApplicationContentSourceDescriptor;
use Modules\Core\ApplicationContent\Data\EvidenceEntity;
use Modules\Core\Search\DTOs\VariantFusionOptions;

final class AnalysisContractsFakeProvider implements ApplicationContentRetrievalProviderInterface, ProvidesAnalysisPerspectives, ProvidesEvidenceEntities, ProvidesVariantRetrieval
{
    /**
     * @var list<\Modules\Core\Search\DTOs\QueryVariant>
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
