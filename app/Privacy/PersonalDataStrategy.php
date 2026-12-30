<?php

declare(strict_types=1);

namespace Laraplate\Core\Privacy;

/**
 * What an erasure does to a personal column. The export reads the same classification: a column listed in a
 * {@see PersonalDataMap} is personal whatever its strategy.
 */
enum PersonalDataStrategy: string
{
    /**
     * The value is set to null.
     */
    case Clear = 'clear';

    /**
     * The value is replaced by a placeholder, for a column that is required or unique.
     */
    case Replace = 'replace';

    /**
     * A legal duty keeps the value; the map says why.
     */
    case Keep = 'keep';
}
