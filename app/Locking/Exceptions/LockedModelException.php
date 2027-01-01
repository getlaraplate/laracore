<?php

declare(strict_types=1);

namespace Laraplate\Core\Locking\Exceptions;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\LockedHttpException;

final class LockedModelException extends RuntimeException
{
    /**
     * Where nobody answers it first, as the CRUD does, the lock is the reason and not a fault of the server: 423.
     */
    public function render(Request $request): Response
    {
        /** @var ExceptionHandler $handler */
        $handler = resolve(ExceptionHandler::class);

        return $handler->render($request, new LockedHttpException($this->getMessage(), $this));
    }
}
