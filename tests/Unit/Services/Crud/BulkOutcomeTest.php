<?php

declare(strict_types=1);

use Modules\Core\Services\Crud\DTOs\BulkOutcome;
use Modules\Core\Services\Crud\DTOs\BulkOutcomeStatus;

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
