<?php

declare(strict_types=1);

namespace Modules\Core\Authorization;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\HasApiTokens;
use WeakReference;

/**
 * Process-scoped memo of the per-row select decision, one entry per acting user, guard, token and model class.
 *
 * Hydrating N rows of a guarded model asks the same question N times: may this user read this class? The answer
 * depends on the user's roles and permissions, never on the row (the user's own row is answered before the memo is
 * consulted). Two users never share an entry: the key carries the user class and identifier, the request's guard and
 * the identity of the access token that authenticated the request, since a token narrows what its owner may do.
 * A guest has no entry: the check lets a guest through before the memo is consulted.
 *
 * The map is dropped by {@see self::flush()} whenever the answer may have changed: a role or a permission is
 * assigned, revoked, saved or deleted ({@see \Modules\Core\Providers\EventServiceProvider}), and before every queued
 * job. PHP-FPM resets static state per request; the application does not run under Octane. It is also dropped
 * whenever another application instance asks, so a test suite never reads the previous test's answers.
 */
final class PermissionDecisionMemo
{
    /**
     * @var array<string, bool>
     */
    private static array $decisions = [];

    private static ?WeakReference $application = null;

    /**
     * @param  class-string  $modelClass
     * @param  Closure(): bool  $decide
     */
    public static function remember(Authenticatable $user, string $modelClass, Closure $decide): bool
    {
        $current = Container::getInstance();

        if ($current !== self::$application?->get()) {
            self::$decisions = [];
            self::$application = WeakReference::create($current);
        }

        $key = implode('|', [$user::class, (string) $user->getAuthIdentifier(), Auth::getDefaultDriver(), self::tokenIdentity($user), $modelClass]);

        return self::$decisions[$key] ??= $decide();
    }

    public static function flush(): void
    {
        self::$decisions = [];
    }

    private static function tokenIdentity(Authenticatable $user): string
    {
        if (! in_array(HasApiTokens::class, class_uses_recursive($user), true)) {
            return '-';
        }

        /** @var HasApiTokens $user */
        $token = $user->currentAccessToken();

        if ($token === null) {
            return '-';
        }

        return $token instanceof Model ? $token::class . ':' . (string) $token->getKey() : $token::class;
    }
}
