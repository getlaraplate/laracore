<?php

declare(strict_types=1);

namespace Laraplate\Core\Auth\Concerns;

use Illuminate\Database\Eloquent\Model;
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
}
