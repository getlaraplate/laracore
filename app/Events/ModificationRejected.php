<?php

declare(strict_types=1);

namespace Laraplate\Core\Events;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Modification;

/**
 * A request reached its disapproval quorum; nothing was applied.
 */
final readonly class ModificationRejected
{
    public function __construct(
        public Modification $modification,
        public ?Model $modifiable,
    ) {}
}
