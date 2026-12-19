<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Laraplate\Core\Search\Contracts\IVectorProfileProvider;
use Laraplate\Core\Search\DTOs\VectorProfile;

/**
 * Provider that always answers the profile it was built with.
 */
final readonly class FixedVectorProfileProvider implements IVectorProfileProvider
{
    public function __construct(private ?VectorProfile $profile) {}

    public function current(): ?VectorProfile
    {
        return $this->profile;
    }
}
