<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

/**
 * An enum under the new root of Core, loaded by its old name in the legacy autoloader tests.
 */
enum ProbeKind: string
{
    case Queued = 'queued';
}
