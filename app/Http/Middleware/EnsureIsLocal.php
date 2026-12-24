<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

final class EnsureIsLocal
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless(App::isLocal(), 401, 'Unauthorized');

        return $next($request);
    }
}
