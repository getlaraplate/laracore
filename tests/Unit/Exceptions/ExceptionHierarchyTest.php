<?php

declare(strict_types=1);

use Laraplate\Core\Exceptions\AmbiguousModelException;
use Laraplate\Core\Exceptions\ConfigurationException;
use Laraplate\Core\Locking\Exceptions\CannotUnlockException;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Search\Exceptions\ElasticsearchException;
use Laraplate\Core\Search\Exceptions\EmbeddingsException;
use Laraplate\Core\Search\Exceptions\MissingSearchSchemaException;
use Laraplate\Core\Search\Exceptions\ReindexException;
use Laraplate\Core\Search\Exceptions\SearchCollectionResolutionException;
use Laraplate\Core\Search\Exceptions\SearchException;
use Laraplate\Core\Search\Exceptions\UnsupportedSearchEngineException;

test('core search exceptions extend SearchException', function (): void {
    expect(MissingSearchSchemaException::class)
        ->toExtend(SearchException::class)
        ->and(SearchCollectionResolutionException::class)->toExtend(SearchException::class)
        ->and(ReindexException::class)->toExtend(SearchException::class)
        ->and(EmbeddingsException::class)->toExtend(SearchException::class)
        ->and(ElasticsearchException::class)->toExtend(SearchException::class)
        ->and(UnsupportedSearchEngineException::class)->toExtend(SearchException::class);
});

test('configuration exception extends runtime exception', function (): void {
    expect(ConfigurationException::class)->toExtend(RuntimeException::class);
});

test('ambiguous model exception extends logic exception', function (): void {
    expect(AmbiguousModelException::class)->toExtend(LogicException::class);
});

test('locking exceptions extend runtime exception', function (): void {
    expect(LockedModelException::class)->toExtend(RuntimeException::class)
        ->and(CannotUnlockException::class)->toExtend(RuntimeException::class);
});
