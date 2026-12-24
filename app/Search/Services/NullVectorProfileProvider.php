<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Services;

use Laraplate\Core\Search\Contracts\IVectorProfileProvider;
use Laraplate\Core\Search\DTOs\VectorProfile;

/**
 * Default binding: no embedding setup is known, so there is no vector profile.
 */
final readonly class NullVectorProfileProvider implements IVectorProfileProvider
{
    public function current(): ?VectorProfile
    {
        return null;
    }
}
