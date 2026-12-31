<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * An import that does not run because of its author: there is none, or they may not import the entity now. The message
 * is for the person who launched the import.
 */
final class ImportNotAllowedException extends AuthorizationException
{
    public static function withoutAuthor(): self
    {
        return new self('This import has no author whose permissions it could run with. Upload the file again.');
    }

    public static function forAuthor(): self
    {
        return new self('The author of this import does not hold the permissions to insert and update this entity.');
    }
}
