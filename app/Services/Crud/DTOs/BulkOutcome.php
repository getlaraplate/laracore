<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Crud\DTOs;

use InvalidArgumentException;

/**
 * The outcome of one record of a bulk operation (spec 2026-12-14-bulk-operations-with-per-record-outcome-design.md).
 *
 * Only a refusal carries a reason: an applied, captured or missing record has nothing to explain. The position is
 * set when the request listed its records (the key of a record being created does not exist yet).
 */
final readonly class BulkOutcome
{
    public function __construct(
        public int|string|null $id,
        public BulkOutcomeStatus $status,
        public ?string $error = null,
        public ?int $index = null,
    ) {
        if ($error !== null && $status !== BulkOutcomeStatus::Refused) {
            throw new InvalidArgumentException('Only a refused outcome carries an error.');
        }
    }

    /**
     * @return array{index?: int, id: int|string|null, status: string, error?: string}
     */
    public function toArray(): array
    {
        $outcome = $this->index === null ? [] : ['index' => $this->index];
        $outcome = [...$outcome, 'id' => $this->id, 'status' => $this->status->value];

        if ($this->error !== null) {
            $outcome['error'] = $this->error;
        }

        return $outcome;
    }
}
