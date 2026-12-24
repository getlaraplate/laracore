<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Enums;

enum ExternalRecordState
{
    case Missing;
    case Unchanged;
    case Changed;
}
