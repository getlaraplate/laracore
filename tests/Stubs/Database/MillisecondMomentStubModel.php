<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

/**
 * The same row written with milliseconds, as the MES machine data models write theirs.
 */
final class MillisecondMomentStubModel extends MomentStubModel
{
    protected $dateFormat = 'Y-m-d H:i:s.v';
}
