<?php

declare(strict_types=1);

namespace Laraplate\Core\Enums;

enum RelationOwnership: string
{
    case Reference = 'reference';
    case Owned = 'owned';
}
