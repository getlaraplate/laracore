<?php

declare(strict_types=1);

namespace Laraplate\Core\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use LogicException;

/**
 * Runs code as a person who is not the one of the request, or where there is no request: a queued job that writes on
 * somebody's behalf. Inside, the person is signed in on the given guard and that guard is the default one, so the
 * model events, the ACL, the locks, the approvals and the versions answer as in a request of theirs.
 *
 * Nothing is left behind: the default guard and who was signed in on it come back when the code ends, also when it
 * fails, so a worker never carries a person into its next job. No session is written.
 */
final class ActingAs
{
    private static int $depth = 0;

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function run(Authenticatable $person, string $guard_name, callable $callback): mixed
    {
        $guard = Auth::guard($guard_name);

        if (! method_exists($guard, 'forgetUser')) {
            throw new LogicException("Nobody can be signed in for a while on the guard [{$guard_name}].");
        }

        $previous_guard = Auth::getDefaultDriver();
        $previous_person = $guard->hasUser() ? $guard->user() : null;
        self::$depth++;

        try {
            Auth::shouldUse($guard_name);
            $guard->setUser($person);

            return $callback();
        } finally {
            self::$depth--;
            $previous_person instanceof Authenticatable ? $guard->setUser($previous_person) : $guard->forgetUser();
            Auth::shouldUse($previous_guard);
        }
    }

    public static function inProgress(): bool
    {
        return self::$depth > 0;
    }
}
