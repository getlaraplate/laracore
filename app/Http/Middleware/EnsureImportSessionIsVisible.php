<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Middleware;

use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Laraplate\Core\Import\Support\ImportAuthorization;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\User;
use Symfony\Component\HttpFoundation\Response;

/**
 * An import session is for its author and for a superadmin. Anybody else is answered as for a session that does not
 * exist, before the request is validated.
 */
final readonly class EnsureImportSessionIsVisible
{
    public function __construct(private ImportAuthorization $authorization) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->route('import');
        $person = $request->user();

        if ($session instanceof ImportSession && ! ($person instanceof User && $this->authorization->maySee($person, $session))) {
            throw new ModelNotFoundException()->setModel(ImportSession::class, [$session->id]);
        }

        return $next($request);
    }
}
