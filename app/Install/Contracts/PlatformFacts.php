<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Contracts;

/**
 * What the install command needs to know about the machine and the application it runs in.
 * A seam, so tests describe a platform instead of depending on the one they run on.
 */
interface PlatformFacts
{
    /**
     * The running PHP version, such as `8.5.1`.
     */
    public function phpVersion(): string;

    /**
     * The installed Laravel version, such as `13.17.0`.
     */
    public function laravelVersion(): string;

    /**
     * The names of the loaded PHP extensions.
     *
     * @return list<string>
     */
    public function loadedExtensions(): array;

    /**
     * Whether Composer has the package installed in the application.
     */
    public function isInstalled(string $package): bool;

    /**
     * Whether a child process can be given the terminal, so its prompts reach the user.
     */
    public function ttySupported(): bool;
}
