<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Support;

use Laraplate\Core\Filament\Resource;

/**
 * Gives {@see Resource} to whoever asks for Coolsam's class of the same purpose, which the resources of the modules
 * extend, so that who may not read a list does not reach it, whatever module it comes from.
 *
 * A class already loaded cannot be replaced: `app/Filament/autoload.php` registers this with the autoloader of
 * Composer, before any of them. The provider registers it again for an autoloader dumped before that file was there.
 */
final class CoolsamResourceStandIn
{
    private const string CLASS_NAME = 'Coolsam\\Modules\\Resource';

    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;

        spl_autoload_register(static function (string $class): void {
            if ($class === self::CLASS_NAME) {
                class_alias(Resource::class, self::CLASS_NAME);
            }
        }, prepend: true);
    }
}
