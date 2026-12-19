<?php

declare(strict_types=1);

namespace Laraplate\Core\Actions\Users;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Auth\User;
use Laraplate\Core\Http\Resources\UserInfoResponse;
use Laraplate\Core\Listeners\AfterLoginListener;

final class GetUserInfoAction
{
    /**
     * @throws AuthorizationException
     */
    public function __invoke(?User $user): UserInfoResponse
    {
        if ($user instanceof User) {
            AfterLoginListener::checkUserLicense($user);
        }

        return new UserInfoResponse($user);
    }
}
