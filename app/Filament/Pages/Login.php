<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Pages;

use Filament\Auth\Pages\Login as BaseLogin;
use Laraplate\Core\Auth\LoginAttemptLimit;
use Override;

/**
 * The sign in page of the backoffice: the Filament one, with the attempts a minute of the setting
 * `auth.login.max_attempts` instead of its fixed five. Registered with `->login()` on the panel, not discovered.
 *
 * Filament counts the attempts of an address whatever the account, and limits the codes of its second factor apart
 * from this: both stay as they are.
 */
final class Login extends BaseLogin
{
    /**
     * @param  int  $maxAttempts  the five of Filament, which the setting replaces
     * @param  int  $decaySeconds
     * @param  string|null  $method
     * @param  class-string|null  $component
     */
    #[Override]
    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null): void // @pest-ignore-type: the limiter's trait leaves the parameters untyped
    {
        $attempts = app(LoginAttemptLimit::class)->perMinute();

        if ($attempts === null) {
            return;
        }

        // Named here because the trait would otherwise take the name of its caller, which is this method.
        parent::rateLimit($attempts, $decaySeconds, $method ?? 'authenticate', $component);
    }
}
