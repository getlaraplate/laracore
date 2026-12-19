<?php

declare(strict_types=1);

use Laraplate\Core\Search\Services\NullVariantAnchorScorer;
use Laraplate\Core\Tests\Stubs\Search\FusionFixtureSearchModel;

it('scores nothing because no anchor scorer is available', function (): void {
    $hits = [['id' => '1', 'source' => ['title' => 'Bike']]];

    expect((new NullVariantAnchorScorer())->score(new FusionFixtureSearchModel(), 'bike', $hits))->toBeNull();
});
