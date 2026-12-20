<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

/**
 * A class under the new root of Core, loaded by its old name only in the test of a loader that reads the current
 * container: no other test aliases it.
 */
final class ContainerProbe {}
