<?php

declare(strict_types=1);

namespace Laraplate\Core\Observers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Models\User;

final class UserObserver
{
    private const string PENDING_PREFIX = 'pending-';

    /**
     * Gives a new user without a username the one its name makes, never one made from its email: the username is
     * public. The id is unknown before the insert, so a name that is taken or cannot give a slug leaves a placeholder
     * that replacePendingUsername() replaces right after the insert.
     *
     * This runs on saving, not on creating: the model validates its required username in its own creating listener,
     * which runs before any observer.
     */
    public function saving(User $user): void
    {
        if ($user->exists || ! in_array($user->getAttribute('username'), [null, ''], true)) {
            return;
        }

        $base = $this->usernames($user)->baseOf($this->nameOf($user));

        if ($base !== null && ! $this->isTaken($user, $base)) {
            $user->useDerivedUsername($base);

            return;
        }

        $this->usePlaceholder($user);
    }

    /**
     * Gives a new user the placeholder replacePendingUsername() replaces once the id is known.
     */
    public function usePlaceholder(User $user): void
    {
        $user->setAttribute('username', self::PENDING_PREFIX . Str::uuid()->toString());
    }

    /**
     * Handle the User "creating" event.
     */
    public function creating(User $user): void
    {
        $user->lang ??= App::getLocale();

        $user->password ??= Str::password();
    }

    public function created(User $user): void
    {
        if (! $user->hasVerifiedEmail() && config('core.auth.email_verification.enabled')) {
            $user->sendEmailVerificationNotification();
        }
    }

    /**
     * Replaces the placeholder saving() left with the username the backfill rule gives once the id is known. The
     * write is a query on the username alone, and the model takes it as original: the user was just validated and
     * authorized as created, and the listeners of the creating save see no other attribute as changed.
     *
     * The model calls it from a `created` listener registered before its traits boot ({@see User::boot()}), so the
     * creation version and every later `created` listener see the final username, never the placeholder.
     */
    public function replacePendingUsername(User $user): void
    {
        $username = $user->getAttribute('username');

        if (! is_string($username) || ! str_starts_with($username, self::PENDING_PREFIX) || ! Str::isUuid(mb_substr($username, mb_strlen(self::PENDING_PREFIX)))) {
            return;
        }

        $id = $user->getKey();

        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            return;
        }

        $username = $this->usernames($user)->candidate(
            $this->nameOf($user),
            (int) $id,
            fn (string $lowercase): bool => $this->isTaken($user, $lowercase),
        );

        $user->newQueryWithoutScopes()->whereKey($id)->toBase()->update(['username' => $username]);
        $user->setAttribute('username', $username);
        $user->syncOriginalAttribute('username');
    }

    public function deleted(User $user): void
    {
        // Deleted for good: the row is gone, and saving the model now would insert it again. Its tokens and
        // notifications hang from it by a polymorphic key and go with it; the license is freed with the row.
        if (! $user->exists) {
            $user->tokens()->delete();
            $user->notifications()->delete();

            return;
        }

        if (config('core.auth.licenses.enabled') && $user->license_id) {
            $user->license_id = null;
            $user->save();
        }
    }

    private function usernames(User $user): UsernameBackfill
    {
        return new UsernameBackfill($user->getConnection());
    }

    private function nameOf(User $user): ?string
    {
        $name = $user->getAttribute('name');

        return is_string($name) ? $name : null;
    }

    /**
     * Whether another user, soft-deleted ones included, holds the username in any letter case. The candidates are
     * slugs, `user-{id}` and their `-{id}` suffixes, which hold no LIKE wildcard, so a case-insensitive LIKE is an
     * equality every supported grammar compiles.
     */
    private function isTaken(User $user, string $lowercase): bool
    {
        return $user->newQueryWithoutScopes()
            ->whereLike($user->qualifyColumn('username'), $lowercase)
            ->when($user->exists, fn (Builder $query): Builder => $query->whereKeyNot($user->getKey()))
            ->exists();
    }
}
