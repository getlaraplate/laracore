<?php

declare(strict_types=1);

namespace Laraplate\Core\Events;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Modification;

final class ModificationApproved
{
    public function __construct(
        public readonly Modification $modification,
        public readonly Model $modifiable,
    ) {}
}
