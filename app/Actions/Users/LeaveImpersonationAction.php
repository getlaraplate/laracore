<?php

declare(strict_types=1);

namespace Laraplate\Core\Actions\Users;

use Illuminate\Foundation\Auth\User;
use Laraplate\Core\Events\UserLeftImpersonation;
use Laraplate\Core\Http\Resources\UserInfoResponse;

final class LeaveImpersonationAction
{
    public function __invoke(User $currentUser): UserInfoResponse
    {
        $currentUser->leaveImpersonation();

        event(new UserLeftImpersonation($currentUser));

        return new UserInfoResponse($currentUser);
    }
}
