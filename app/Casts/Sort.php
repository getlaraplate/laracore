<?php

declare(strict_types=1);

namespace Laraplate\Core\Casts;

final readonly class Sort
{
    public SortDirection $direction;

    public function __construct(public string $property, string|SortDirection $type = SortDirection::Asc)
    {
        $this->direction = $type instanceof SortDirection ? $type : SortDirection::tryFrom(mb_strtolower($type));
    }
}
