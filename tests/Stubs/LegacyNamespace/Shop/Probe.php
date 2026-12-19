<?php

declare(strict_types=1);

namespace Laraplate\Shop\LegacyNamespaceProbe;

/**
 * A class under the new root of Shop, for a test where the installed Shop is an application module
 * that still lives under the old root: its old name must not be aliased to this class.
 */
final class Probe {}
