<?php

declare(strict_types=1);

namespace Laraplate\Core\Locking\Exceptions;

use RuntimeException;

final class StaleModelLockingException extends RuntimeException {}
