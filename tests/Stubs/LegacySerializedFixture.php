<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

namespace Laraplate\Core\Tests\Stubs;

/**
 * Serialized values as a worker of the code before the rename wrote them, for the tests of the legacy payload
 * rewrite. Test data only: it rewrites with a pattern, which the code under test must not do.
 */
final class LegacySerializedFixture
{
    /**
     * The same bytes with every Core class name under the old root, length prefixes and private keys included.
     */
    public static function asOld(string $serialized): string
    {
        return (string) preg_replace_callback(
            '/([OCEs]):(\d+):"(\x00?)Laraplate\\\\Core\\\\/',
            static fn (array $match): string => $match[1] . ':' . ((int) $match[2] - 2) . ':"' . $match[3] . 'Modules\\Core\\',
            $serialized,
        );
    }
}
