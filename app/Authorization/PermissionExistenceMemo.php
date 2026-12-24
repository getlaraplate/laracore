<?php

declare(strict_types=1);

namespace Laraplate\Core\Authorization;

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use WeakReference;

/**
 * Process-scoped memo answering "is this permission name registered?".
 *
 * The answers live in a static array. PHP-FPM resets all static state at the end of every request, so the memo is
 * request-scoped there (the application does not run under Octane). A long-running process keeps its answers until
 * {@see self::flush()}, which runs when a permission is saved or deleted
 * ({@see \Laraplate\Core\Providers\EventServiceProvider}) and before every queued job
 * ({@see \Laraplate\Core\Listeners\FlushAuthorizationMemosBeforeJob}). The memo is also dropped whenever a different
 * application instance is the one asking, so a test suite booting an application per test never reads an answer
 * from the previous one.
 *
 * It lives in a final class rather than inline in {@see \Laraplate\Core\Models\Concerns\HasValidations} because a
 * trait's static properties are copied into every composing model: the answer depends on the permission name alone,
 * so it must be shared by all of them.
 */
final class PermissionExistenceMemo
{
    /**
     * @var array<string, bool>
     */
    private static array $known = [];

    private static ?WeakReference $application = null;

    /**
     * @param  class-string<Model>  $permissionClass  The configured permission model.
     * @param  string  $permission  Full permission name, e.g. `default.orders.select`.
     */
    public static function exists(string $permissionClass, string $permission): bool
    {
        self::dropWhenApplicationChanged();

        $key = $permissionClass . '|' . $permission;

        return self::$known[$key] ??= (new $permissionClass)->newQuery()
            ->where('name', $permission)
            ->exists();
    }

    public static function flush(): void
    {
        self::$known = [];
    }

    private static function dropWhenApplicationChanged(): void
    {
        $current = Container::getInstance();

        if ($current !== self::$application?->get()) {
            self::$known = [];
            self::$application = WeakReference::create($current);
        }
    }
}
