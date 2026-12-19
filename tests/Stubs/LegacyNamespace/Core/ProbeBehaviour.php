<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

/**
 * A trait under the new root of Core, loaded by its old name in the legacy autoloader tests.
 */
trait ProbeBehaviour
{
    public function probed(): bool
    {
        return true;
    }
}
