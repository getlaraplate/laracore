<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

namespace Laraplate\Core\Tests\Stubs\Auth;

/**
 * An application user model not yet updated after the rename: it extends Core's User by its old name, which loads
 * only through the legacy alias.
 */
final class LegacyNamedUser extends \Modules\Core\Models\User {}
