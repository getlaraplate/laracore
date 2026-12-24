<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Lab404\Impersonate\Services\ImpersonateManager;

/**
 * Decides which user a version is attributed to: the actor a version set declares, else the signed-in user, else
 * the system service account, else nobody. No model attribute takes part: a column such as `user_id` on a
 * versioned model usually names an owner, not whoever made the change.
 *
 * Bound as scoped: the system account is looked up once per request or job, and a worker starts each unit of work
 * without the previous answer. A process that creates the account (the seeder) calls `forgetSystemAccount()` after it. The system account stands in only for the console (queue, scheduler,
 * commands): an anonymous web request has no author.
 */
final class VersionActorResolver
{
    private ?int $systemAccountId = null;

    private bool $systemAccountLooked = false;

    public function resolve(Model|int|null $explicit = null): ?int
    {
        $explicit_id = $this->positiveId($explicit instanceof Model ? $explicit->getKey() : $explicit);

        if ($explicit_id !== null) {
            return $explicit_id;
        }

        return $this->positiveId(Auth::id()) ?? (app()->runningInConsole() ? $this->systemAccountId() : null);
    }

    /**
     * The real user behind the session when it impersonates another one, and only for the user the session acts as:
     * a set whose actor is somebody else (the system account, a user named on purpose) is not the impersonated
     * user's act. Null when nobody impersonates, in a job, in the console.
     */
    public function impersonatorFor(?int $actorId): ?int
    {
        if ($actorId === null || $actorId !== $this->positiveId(Auth::id())) {
            return null;
        }

        $manager = resolve(ImpersonateManager::class);

        if (! $manager->isImpersonating()) {
            return null;
        }

        $impersonator_id = $this->positiveId($manager->getImpersonatorId());

        // The session key is shared by every guard: a panel on another guard acting as the impersonator himself is not
        // an impersonation.
        return $impersonator_id === $actorId ? null : $impersonator_id;
    }

    /**
     * Drops the remembered answer: the system account was just created or changed in this process.
     */
    public function forgetSystemAccount(): void
    {
        $this->systemAccountId = null;
        $this->systemAccountLooked = false;
    }

    /**
     * The user whose username is `permission.users.system`, or null when it is not configured or not seeded.
     */
    private function systemAccountId(): ?int
    {
        if ($this->systemAccountLooked) {
            return $this->systemAccountId;
        }

        $username = config('permission.users.system');

        if (! is_string($username) || $username === '') {
            return null;
        }

        $user_class = user_class();
        $user = new $user_class();

        $this->systemAccountLooked = true;

        return $this->systemAccountId = $this->positiveId(
            $user_class::query()
                ->withoutGlobalScopes()
                ->where($user->qualifyColumn('username'), $username)
                ->value($user->getKeyName()),
        );
    }

    private function positiveId(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }
}
