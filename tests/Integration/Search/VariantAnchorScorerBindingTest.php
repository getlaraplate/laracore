<?php

declare(strict_types=1);

use Laraplate\Core\Providers\SearchServiceProvider;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Laraplate\Core\Search\Services\NullVariantAnchorScorer;

/**
 * Another module (AI) may overlay the binding in the test application, so the binding is dropped and the
 * Core search provider alone registers it again.
 */
it('binds the null anchor scorer by default in the search provider alone', function (): void {
    unset(app()[IVariantAnchorScorer::class]);

    new SearchServiceProvider(app())->register();

    expect(app(IVariantAnchorScorer::class))->toBeInstanceOf(NullVariantAnchorScorer::class);
});
