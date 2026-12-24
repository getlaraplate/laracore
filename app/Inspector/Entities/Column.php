<?php

declare(strict_types=1);

namespace Laraplate\Core\Inspector\Entities;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laraplate\Core\Inspector\Types\DoctrineTypeEnum;

final readonly class Column
{
    public DoctrineTypeEnum $type;

    /**
     * @param  Collection<string>  $attributes
     */
    public function __construct(
        public string $name,
        public Collection $attributes,
        public mixed $default,
        public string $rawType,
    ) {
        $this->type = DoctrineTypeEnum::fromString($rawType);
    }

    public function isAutoincrement(): bool
    {
        return $this->attributes->contains('autoincrement');
    }

    public function isNullable(): bool
    {
        return $this->attributes->contains('nullable');
    }

    /**
     * Read from the type the schema reports (`int unsigned`), not from the mapped Doctrine type, which drops it.
     */
    public function isUnsigned(): bool
    {
        return Str::contains(Str::lower($this->rawType), 'unsigned');
    }

    public function getLength(): ?int
    {
        $length = filter_var($this->type->value, FILTER_SANITIZE_NUMBER_INT);

        return $length === [] ? null : (int) $length;
    }
}
