<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Once;
use LogicException;
use Spatie\Permission\PermissionRegistrar;

/**
 * What a test prepares, or what somebody else changes meanwhile, while a person is signed in: written as the console
 * writes it, with nobody signed in. The person of the test may not write roles, permissions and ACLs.
 */
final class Unattended
{
    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $prepare
     * @return TReturn
     */
    public static function run(Closure $prepare): mixed
    {
        $guard_name = Auth::getDefaultDriver();
        $guard = Auth::guard('web');

        throw_unless($guard instanceof SessionGuard, LogicException::class, 'The guard `web` keeps its user in the session.');

        $user = $guard->hasUser() ? $guard->user() : null;
        $signed_in = session()->pull($guard->getName());
        $guard->forgetUser();
        Auth::shouldUse('web');

        try {
            return $prepare();
        } finally {
            if ($signed_in !== null) {
                session()->put($guard->getName(), $signed_in);
            }

            if ($user !== null) {
                $guard->setUser($user);
            }

            Auth::shouldUse($guard_name);
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Once::flush();
        }
    }
}
