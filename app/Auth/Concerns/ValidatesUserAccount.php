<?php

declare(strict_types=1);

namespace Laraplate\Core\Auth\Concerns;

use App\Models\User;
use Illuminate\Auth\MustVerifyEmail;
use Laraplate\Core\Models\License;

trait ValidatesUserAccount
{
    private function accountValidityError(User $user): ?string
    {
        if ($user->isServiceAccount()) {
            return 'Service accounts cannot sign in';
        }

        if (! $user->canAuthenticate()) {
            return 'Account is not active';
        }

        return null;
    }

    private function checkLicense(User $user): ?string
    {
        if (! config('core.auth.licenses.enabled')) {
            return null;
        }

        if (! $user->license_id) {
            $available_license = License::query()
                ->doesntHave('user')
                ->first();

            if (! $available_license && ! $user->isSuperAdmin()) {
                return 'No free licenses available';
            }
        }

        return null;
    }

    private function shouldVerifyEmail(User $user): bool
    {
        return class_uses_trait($user, MustVerifyEmail::class)
            && ! $user->hasVerifiedEmail();
    }
}
