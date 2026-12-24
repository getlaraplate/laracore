<?php

declare(strict_types=1);

namespace Laraplate\Core\Locking\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @see \Sfolador\Locked\Locked
 */
final class Locked extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \Laraplate\Core\Locking\Locked::class;
    }
}
