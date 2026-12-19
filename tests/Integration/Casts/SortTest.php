<?php

declare(strict_types=1);

use Laraplate\Core\Casts\Sort;
use Laraplate\Core\Casts\SortDirection;

it('creates sort with property and direction enum', function (): void {
    $sort = new Sort('name', SortDirection::Desc);

    expect($sort->property)->toBe('name')
        ->and($sort->direction)->toBe(SortDirection::Desc);
});

it('creates sort with property and direction string', function (): void {
    $sort = new Sort('email', 'asc');

    expect($sort->property)->toBe('email')
        ->and($sort->direction)->toBe(SortDirection::Asc);
});
