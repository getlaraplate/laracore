<?php

declare(strict_types=1);

namespace Laraplate\Core\Auth\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Observers\UserObserver;
use Laravel\Socialite\Contracts\User as SocialUser;

/**
 * The username a social login gives a user it creates. A user it finds keeps its own: the provider nickname is never
 * written on a later login, where a missing one would break the required column and a taken one the unique index.
 */
trait ChoosesSocialUsername
{
    /**
     * The provider nickname, when it is non-empty, fits the column and no user holds it; null otherwise, so that
     * {@see UserObserver} derives the username from the name.
     */
    private function socialUsername(SocialUser $socialUser, Model $users): ?string
    {
        $nickname = $socialUser->getNickname();
        $nickname = is_string($nickname) ? mb_trim($nickname) : '';

        if ($nickname === '' || mb_strlen($nickname) > UsernameBackfill::MAX_LENGTH) {
            return null;
        }

        return new UsernameBackfill($users->getConnection())->isFree($users->getTable(), $nickname) ? $nickname : null;
    }

    /**
     * Runs the upsert of a social login once, and once more without the nickname when a concurrent first login took
     * it after the check of {@see socialUsername()}: the model's validation then finds it taken, or, a moment later,
     * the insert breaks the unique index. {@see UserObserver} derives the username of the retry from the name. A
     * retry that fails again, a clash with no username in the attributes, and any other invalid field are reported
     * as they are.
     *
     * @template TUser of Model
     *
     * @param  Closure(array<string, mixed>): TUser  $upsert
     * @param  array<string, mixed>  $attributes
     * @return TUser
     */
    private function upsertWithSocialUsername(Closure $upsert, array $attributes): Model
    {
        try {
            return $upsert($attributes);
        } catch (UniqueConstraintViolationException|ValidationException $exception) {
            $onlyUsername = ! $exception instanceof ValidationException || ['username'] === array_keys($exception->errors());

            if (! $onlyUsername || ! array_key_exists('username', $attributes)) {
                throw $exception;
            }

            unset($attributes['username']);

            return $upsert($attributes);
        }
    }
}
