<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class EnsureIsSuperAdmin
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        abort_if(! Auth::check() || Auth::user()->isSuperAdmin(), 401, 'Unauthorized');

        return $next($request);
    }
}
