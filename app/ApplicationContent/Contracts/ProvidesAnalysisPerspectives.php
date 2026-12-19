<?php

declare(strict_types=1);

namespace Laraplate\Core\ApplicationContent\Contracts;

use Laraplate\Core\ApplicationContent\Data\AnalysisPerspective;

/**
 * Opt-in companion to {@see ApplicationContentRetrievalProviderInterface}: a provider declares the perspectives
 * an analysis of its content can take. The list is optional and per content type; there is no default list.
 */
interface ProvidesAnalysisPerspectives
{
    /**
     * @return list<AnalysisPerspective>
     */
    public function analysisPerspectives(): array;
}
