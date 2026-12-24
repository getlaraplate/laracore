<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning\Data;

use Illuminate\Database\Eloquent\Model;

/**
 * What a recovery brought back: the record, the set it was written in (null when the table's versioning is off), and
 * the links it could not restore because the record they pointed at is gone too (D29).
 */
final readonly class RecoveryReport
{
    /**
     * @param  array<string, list<int|string>>  $skippedSubjects  per relation, the referenced records gone since
     * @param  list<string>  $skippedColumns  the columns of the snapshot the table no longer has
     * @param  list<array{source_key: mixed, external_id: mixed}>  $skippedOrigins  the import origins another record holds now
     */
    public function __construct(
        public Model $record,
        public ?int $revision,
        public array $skippedSubjects = [],
        public array $skippedColumns = [],
        public array $skippedOrigins = [],
    ) {}

    public function isPartial(): bool
    {
        return $this->skippedSubjects !== [] || $this->skippedColumns !== [] || $this->skippedOrigins !== [];
    }
}
