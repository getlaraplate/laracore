<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laraplate\Core\Services\Crud\BulkRefusal;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcome;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcomeStatus;

it('serializes an outcome without an error key when there is none', function (): void {
    expect((new BulkOutcome(7, BulkOutcomeStatus::Applied))->toArray())->toBe(['id' => 7, 'status' => 'applied'])
        ->and((new BulkOutcome('a1', BulkOutcomeStatus::Captured))->toArray())->toBe(['id' => 'a1', 'status' => 'captured'])
        ->and((new BulkOutcome(9, BulkOutcomeStatus::Refused, 'locked'))->toArray())->toBe(['id' => 9, 'status' => 'refused', 'error' => 'locked'])
        ->and((new BulkOutcome(3, BulkOutcomeStatus::NotFound))->toArray())->toBe(['id' => 3, 'status' => 'not_found']);
});

it('refuses an error on an applied outcome', function (): void {
    new BulkOutcome(7, BulkOutcomeStatus::Applied, 'nothing to say');
})->throws(InvalidArgumentException::class);

it('refuses an error on a captured or not found outcome', function (BulkOutcomeStatus $status): void {
    new BulkOutcome(7, $status, 'nothing to say');
})->throws(InvalidArgumentException::class)->with([
    'captured' => [BulkOutcomeStatus::Captured],
    'not found' => [BulkOutcomeStatus::NotFound],
]);

it('serializes the position of a record and an id that does not exist yet', function (): void {
    expect((new BulkOutcome(null, BulkOutcomeStatus::Refused, 'x', 2))->toArray())->toBe(['index' => 2, 'id' => null, 'status' => 'refused', 'error' => 'x'])
        ->and((new BulkOutcome(5, BulkOutcomeStatus::Applied, index: 0))->toArray())->toBe(['index' => 0, 'id' => 5, 'status' => 'applied']);
});

it('keeps the position on the outcome of a mapped refusal', function (): void {
    $outcome = BulkRefusal::outcomeFor(null, new DomainException('frozen'), 1);

    expect($outcome)->toBeInstanceOf(BulkOutcome::class)
        ->and($outcome->toArray())->toBe(['index' => 1, 'id' => null, 'status' => 'refused', 'error' => 'frozen'])
        ->and(BulkRefusal::outcomeFor(4, new ModelNotFoundException(), 3)?->toArray())->toBe(['index' => 3, 'id' => 4, 'status' => 'not_found']);
});
