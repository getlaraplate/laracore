<?php

declare(strict_types=1);

namespace Laraplate\Core\Casts;

enum AuthTypeEnum: string
{
    case Basic = 'basic';
    case Bearer = 'bearer';
}
