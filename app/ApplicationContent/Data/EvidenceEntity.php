<?php

declare(strict_types=1);

namespace Laraplate\Core\ApplicationContent\Data;

use InvalidArgumentException;

final readonly class EvidenceEntity
{
    public const array TYPES = ['people', 'locations', 'organizations', 'events'];

    public string $name;

    /**
     * @param  string  $type  one of {@see self::TYPES}
     * @param  int  $count  number of contents carrying the entity
     */
    public function __construct(
        string $name,
        public string $type,
        public int $count,
    ) {
        $this->name = mb_trim($name);

        if ($this->name === '' || ! in_array($this->type, self::TYPES, true) || $this->count < 1) {
            throw new InvalidArgumentException('Evidence entity is invalid.');
        }
    }
}
