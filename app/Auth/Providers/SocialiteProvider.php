<?php

declare(strict_types=1);

namespace Laraplate\Core\Auth\Providers;

use App\Models\User;
use Exception;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laraplate\Core\Auth\Concerns\ChoosesSocialUsername;
use Laraplate\Core\Auth\Concerns\ReadsSocialiteTokens;
use Laraplate\Core\Auth\Concerns\ValidatesUserAccount;
use Laraplate\Core\Auth\Contracts\IAuthenticationProvider;
use Laravel\Socialite\Facades\Socialite;
use Override;

final class SocialiteProvider implements IAuthenticationProvider
{
    use ChoosesSocialUsername;
    use ReadsSocialiteTokens;
    use ValidatesUserAccount;

    #[Override]
    public function canHandle(Request $request): bool
    {
        return $request->has('provider')
            && in_array($request->provider, config('services.socialite.providers', []), true);
    }

    #[Override]
    public function authenticate(Request $request): array
    {
        try {
            $socialUser = Socialite::driver($request->provider)->user();

            // check if the user is already registered
            if (
                User::query()->where('email', $socialUser->getEmail())
                    ->where(fn (Builder $q) => $q->whereNull('social_id')->orWhere('social_id', '!=', $socialUser->getId()))
                    ->exists()
            ) {
                return [
                    'success' => false,
                    'user' => null,
                    'error' => 'User already registered with another account type',
                    'license' => null,
                ];
            }

            $isKnownSocialUser = User::query()->where('social_id', $socialUser->getId())->exists();

            if (! $isKnownSocialUser && ! config('core.auth.registration.enabled')) {
                return [
                    'success' => false,
                    'user' => null,
                    'error' => 'Registration is disabled',
                    'license' => null,
                ];
            }

            $tokens = $this->socialiteTokens($socialUser);

            $defaults = [
                'name' => $socialUser->getName(),
                'email' => $socialUser->getEmail(),
                'social_service' => $request->provider,
                'social_token' => $tokens['token'],
                'social_refresh_token' => $tokens['refresh_token'],
                'social_token_secret' => $tokens['token_secret'],
            ];

            // Only a user created here gets a username: a known one keeps its own.
            if (! $isKnownSocialUser) {
                $defaults['password'] = Str::random(40);
                $username = $this->socialUsername($socialUser, new User());

                if ($username !== null) {
                    $defaults['username'] = $username;
                }
            }

            $user = $this->upsertWithSocialUsername(
                static fn (array $attributes): User => User::query()->updateOrCreate(['social_id' => $socialUser->getId()], $attributes),
                $defaults,
            );

            $error = $this->accountValidityError($user);

            if ($error !== null) {
                return [
                    'success' => false,
                    'user' => null,
                    'error' => $error,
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
        } catch (Exception) {
            return [
                'success' => false,
                'user' => null,
                'error' => 'Social authentication failed',
                'license' => null,
            ];
        }
    }

    #[Override]
    public function isEnabled(): bool
    {
        return config('core.auth.social_login.enabled', false);
    }

    #[Override]
    public function satisfiesSecondFactor(): bool
    {
        return true;
    }

    #[Override]
    public function getProviderName(): string
    {
        return 'social';
    }
}
