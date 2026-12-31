<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Laraplate\Core\Auth\LoginAttemptLimit;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Services\SettingsCacheCoordinator;

/**
 * The stored value of `auth.login.max_attempts`, as an approved change leaves it.
 */
final class LoginAttemptSetting
{
    public static function save(mixed $value): void
    {
        $setting = Setting::query()->where('name', LoginAttemptLimit::SETTING)->first()
            ?? Setting::factory()->persistedWithoutApprovalCapture()->create([
                'name' => LoginAttemptLimit::SETTING,
                'module' => 'Core',
                'value' => LoginAttemptLimit::DEFAULT_PER_MINUTE,
                'choices' => null,
                'encrypted' => false,
                'type' => SettingTypeEnum::Integer,
                'group_name' => 'auth',
            ]);

        // Raw, because the column refuses the SQL null a model would write: a row without a value holds the JSON one.
        Setting::query()->toBase()->where('id', $setting->getKey())->update(['value' => json_encode($value, JSON_THROW_ON_ERROR)]);
        app(SettingsCacheCoordinator::class)->flushAll();
    }
}
