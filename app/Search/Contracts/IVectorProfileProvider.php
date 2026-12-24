<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Contracts;

use Laraplate\Core\Search\DTOs\VectorProfile;

/**
 * Supplies the active vector profile. Core binds a provider that answers null (no vector
 * search); the module that owns the embedding setup replaces the binding.
 */
interface IVectorProfileProvider
{
    public function current(): ?VectorProfile;
}
