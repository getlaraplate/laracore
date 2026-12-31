<?php

declare(strict_types=1);

namespace Laraplate\Core\Auth\Providers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laraplate\Core\Auth\Concerns\ValidatesUserAccount;
use Laraplate\Core\Auth\Contracts\IAuthenticationProvider;
use Laraplate\Core\Auth\LoginIdentifier;
use Override;

final class FortifyCredentialsProvider implements IAuthenticationProvider
{
    use ValidatesUserAccount;

    #[Override]
    public function canHandle(Request $request): bool
    {
        if ($request->has(['email', 'password'])) {
            return true;
        }

        return $request->has(['username', 'password']);
    }

    #[Override]
    public function authenticate(Request $request): array
    {
        $identifier = LoginIdentifier::fromRequest($request);
        $password = $request->input('password');

        $user = $identifier->value === null
            ? null
            : User::query()->has('roles')->where($identifier->column, $identifier->value)->first();

        if (! $user || ! $identifier->countsAgainst($user) || ! is_string($password) || ! Hash::check($password, $user->password)) {
            return [
                'success' => false,
                'user' => null,
                'error' => 'Invalid credentials or user not allowed to login',
                'license' => null,
            ];
        }

        $error = $this->accountValidityError($user);

        if ($error !== null) {
            return [
                'success' => false,
                'user' => null,
                'error' => $error,
                'license' => null,
            ];
        }

        // Verifica email
        if ($this->shouldVerifyEmail($user)) {
            return [
                'success' => false,
                'user' => null,
                'error' => 'Email not verified',
                'license' => null,
            ];
        }

        // Verifica licenza
        $error = $this->checkLicense($user);

        if (! in_array($error, [null, '', '0'], true)) {
            return [
                'success' => false,
                'user' => null,
                'error' => $error,
                'license' => null,
            ];
        }

        return [
            'success' => true,
            'user' => $user,
            'error' => null,
            'license' => $user->license,
        ];
    }

    #[Override]
    public function isEnabled(): bool
    {
        return config('auth.providers.users.driver') === 'eloquent';
    }

    #[Override]
    public function satisfiesSecondFactor(): bool
    {
        return false;
    }

    #[Override]
    public function getProviderName(): string
    {
        return 'credentials';
    }
}
