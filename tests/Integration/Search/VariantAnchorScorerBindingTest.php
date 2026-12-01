<?php

declare(strict_types=1);

use Modules\Core\Search\Contracts\IVariantAnchorScorer;
use Modules\Core\Search\Services\NullVariantAnchorScorer;

it('resolves the null anchor scorer when nothing else is bound', function (): void {
    expect(app(IVariantAnchorScorer::class))->toBeInstanceOf(NullVariantAnchorScorer::class);
});
