<?php

declare(strict_types=1);

namespace Modules\Core\Services\Crud\DTOs;

use InvalidArgumentException;

/**
 * The outcome of one record of a bulk operation (spec 2026-12-14-bulk-operations-with-per-record-outcome-design.md).
 *
 * Only a refusal carries a reason: an applied, captured or missing record has nothing to explain.
 */
final readonly class BulkOutcome
{
    public function __construct(
        public int|string $id,
        public BulkOutcomeStatus $status,
        public ?string $error = null,
    ) {
        if ($error !== null && $status !== BulkOutcomeStatus::Refused) {
            throw new InvalidArgumentException('Only a refused outcome carries an error.');
        }
    }

    /**
     * @return array{id: int|string, status: string, error?: string}
     */
    public function toArray(): array
    {
        $outcome = ['id' => $this->id, 'status' => $this->status->value];

        if ($this->error !== null) {
            $outcome['error'] = $this->error;
        }

        return $outcome;
    }
}
