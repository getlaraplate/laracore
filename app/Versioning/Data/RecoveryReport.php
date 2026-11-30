<?php

declare(strict_types=1);

namespace Modules\Core\Versioning\Data;

use Illuminate\Database\Eloquent\Model;

/**
 * What a recovery brought back: the record, the set it was written in (null when the table's versioning is off), and
 * the links it could not restore because the record they pointed at is gone too (D29).
 */
final readonly class RecoveryReport
{
    /**
     * @param  array<string, list<int|string>>  $skippedSubjects  per relation, the referenced records gone since
     */
    public function __construct(
        public Model $record,
        public ?int $revision,
        public array $skippedSubjects = [],
    ) {}

    public function isPartial(): bool
    {
        return $this->skippedSubjects !== [];
    }
}
