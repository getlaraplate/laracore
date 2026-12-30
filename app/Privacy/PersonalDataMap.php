<?php

declare(strict_types=1);

namespace Laraplate\Core\Privacy;

/**
 * The personal data of one model: its classified columns, the Eloquent relations that lead from it to rows holding more
 * of the subject's data, and the media collections whose files belong to the subject. Declared, never guessed from the schema.
 */
final readonly class PersonalDataMap
{
    /**
     * @param  array<string, array{strategy: PersonalDataStrategy, reason?: string}>  $columns  The personal columns, each with what an erasure does to it; a `Keep` carries the legal duty in `reason`.
     * @param  list<string>  $paths  Relation names from the model to the rows that hold the subject's data; each related model has a map of its own.
     * @param  list<string>  $files  Media collection names whose files are the subject's.
     */
    public function __construct(
        public array $columns,
        public array $paths = [],
        public array $files = [],
    ) {}

    /**
     * @return list<string>
     */
    public function columnNames(): array
    {
        return array_keys($this->columns);
    }
}
