<?php

declare(strict_types=1);

namespace Laraplate\Core\Seeding;

enum ModuleState
{
    case Enabled;
    case Disabled;
    case Absent;
}
