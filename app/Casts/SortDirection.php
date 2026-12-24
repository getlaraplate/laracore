<?php

declare(strict_types=1);

namespace Laraplate\Core\Casts;

enum SortDirection: string
{
    // common fo all the queries
    case Asc = 'asc';
    case Desc = 'desc';
}
