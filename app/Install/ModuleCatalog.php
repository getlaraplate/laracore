<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use InvalidArgumentException;
use JsonException;

/**
 * The optional modules the install command offers. The only source is the `suggest` section of Core's own
 * `composer.json`, so no second list can drift from it. The file is read once per instance.
 */
final class ModuleCatalog
{
    /**
     * The package every installation includes.
     */
    public const string CORE = 'getlaraplate/laracore';

    /**
     * The vendor prefix of the module packages.
     */
    public const string PREFIX = 'getlaraplate/';

    /**
     * The module packages of `suggest`, once read.
     *
     * @var array<string, string>|null
     */
    private ?array $modules = null;

    /**
     * @param  string|null  $composerFile  Core's `composer.json`; found relative to this class, because Core lives under `vendor/` in an application.
     */
    public function __construct(private readonly ?string $composerFile = null) {}

    /**
     * The module packages Core suggests, each with its description. Database drivers in `suggest` are left out.
     *
     * @throws JsonException when the file is not valid JSON
     *
     * @return array<string, string>
     */
    public function optional(): array
    {
        return $this->modules ??= $this->readModules();
    }

    /**
     * The full package name for `cms` or `getlaraplate/laracms`, case-insensitive. Core resolves too.
     *
     * @throws InvalidArgumentException when the name is not Core or one of the optional modules
     * @throws JsonException when the file is not valid JSON
     */
    public function resolve(string $shortOrFull): string
    {
        $name = mb_strtolower(mb_trim($shortOrFull));
        $package = str_contains($name, '/') ? $name : self::PREFIX . 'lara' . $name;
        $optional = $this->optional();

        if ($package === self::CORE || array_key_exists($package, $optional)) {
            return $package;
        }

        throw new InvalidArgumentException(sprintf('Unknown module "%s". Choose from: %s.', $shortOrFull, implode(', ', array_map($this->shortName(...), [self::CORE, ...array_keys($optional)]))));
    }

    /**
     * The short name of a package: `cms` for `getlaraplate/laracms`.
     */
    public function shortName(string $package): string
    {
        return mb_substr($package, mb_strlen(self::PREFIX . 'lara'));
    }

    /**
     * @throws JsonException
     *
     * @return array<string, string>
     */
    private function readModules(): array
    {
        $file = $this->composerFile ?? dirname(__DIR__, 2) . '/composer.json';
        $composer = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $suggest = is_array($composer) && is_array($composer['suggest'] ?? null) ? $composer['suggest'] : [];
        $modules = [];

        foreach ($suggest as $package => $description) {
            if (is_string($package) && is_string($description) && str_starts_with($package, self::PREFIX)) {
                $modules[$package] = $description;
            }
        }

        return $modules;
    }
}
