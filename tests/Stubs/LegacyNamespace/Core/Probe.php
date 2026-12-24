<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

/**
 * A class under the new root of Core, loaded by its old name in the legacy autoloader tests.
 */
final class Probe implements ProbeContract
{
    use ProbeBehaviour;

    public string $label = 'probe';
}
