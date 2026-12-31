<?php

declare(strict_types=1);

namespace Laraplate\Core\Exceptions;

use UnexpectedValueException;

/**
 * Thrown when an entity has neither a model nor a table the generic CRUD may read.
 * Mapped to HTTP 404 by {@see \Laraplate\Core\Http\Requests\CrudRequest}.
 */
final class EntityNotFoundException extends UnexpectedValueException {}
