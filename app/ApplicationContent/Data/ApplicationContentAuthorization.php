<?php

declare(strict_types=1);

namespace Laraplate\Core\ApplicationContent\Data;

use InvalidArgumentException;
use Laraplate\Core\Casts\FiltersGroup;

final readonly class ApplicationContentAuthorization
{
    public function __construct(
        public string $permissionName,
        public ?FiltersGroup $filters,
    ) {
        if (mb_trim($this->permissionName) === '') {
            throw new InvalidArgumentException('Application content authorization is invalid.');
        }
    }
}
