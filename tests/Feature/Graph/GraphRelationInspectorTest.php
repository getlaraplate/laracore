<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Laraplate\Core\Graph\GraphRelationInspector;
use Laraplate\Core\Tests\Stubs\Graphs\GraphInspectorChild;
use Laraplate\Core\Tests\Stubs\Graphs\GraphInspectorParent;

it('inspects normal eloquent relations', function (): void {
    $relation = (new GraphRelationInspector())->inspect(new GraphInspectorParent(), 'children');

    expect($relation->name)->toBe('children');
    expect($relation->relatedClass)->toBe(GraphInspectorChild::class);
    expect($relation->isMultiple)->toBeTrue();
});

it('rejects missing relations with validation errors', function (): void {
    expect(fn () => (new GraphRelationInspector())->inspect(new GraphInspectorParent(), 'missing'))
        ->toThrow(ValidationException::class);
});
