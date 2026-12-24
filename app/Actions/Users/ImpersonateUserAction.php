<?php

declare(strict_types=1);

namespace Laraplate\Core\Actions\Users;

use Illuminate\Foundation\Auth\User;
use Laraplate\Core\Events\UserImpersonated;
use Laraplate\Core\Http\Resources\UserInfoResponse;

final class ImpersonateUserAction
{
    public function __invoke(User $currentUser, User $targetUser): UserInfoResponse
    {
        $currentUser->impersonate($targetUser);

        event(new UserImpersonated($currentUser, $targetUser));

        return new UserInfoResponse($targetUser);
    }
}
