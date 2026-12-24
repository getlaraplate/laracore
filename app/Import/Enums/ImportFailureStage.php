<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Enums;

/**
 * Where a record failed: reading it from the source, turning it into import data, or writing it.
 */
enum ImportFailureStage: string
{
    case Fetch = 'fetch';
    case Map = 'map';
    case Save = 'save';
}
