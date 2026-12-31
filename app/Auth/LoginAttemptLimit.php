<?php

declare(strict_types=1);

namespace Laraplate\Core\Auth;

use Laraplate\Core\Services\PerModelSettingResolver;

/**
 * How many password sign in attempts a minute the setting `auth.login.max_attempts` allows, at the sign in address
 * and in the backoffice. The codes of the second factor are not sign in attempts: they keep their own fixed limit.
 *
 * Read from the settings and not from `config('core.auth.login.max_attempts')`: Laravel sorts the throttle middleware
 * before the one that copies the settings into the configuration, so the limiter would still find no value there.
 */
final readonly class LoginAttemptLimit
{
    public const string SETTING = 'auth.login.max_attempts';

    public const int DEFAULT_PER_MINUTE = 5;

    public function __construct(
        private PerModelSettingResolver $settings,
    ) {}

    /**
     * Null is no limit, and only a stored 0 says so: a missing row, a negative number or anything that is not a
     * whole number counts as the default.
     */
    public function perMinute(): ?int
    {
        $stored = $this->settings->overlay()['core.' . self::SETTING] ?? null;
        $attempts = filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($attempts === false) {
            return self::DEFAULT_PER_MINUTE;
        }

        return $attempts === 0 ? null : $attempts;
    }
}
