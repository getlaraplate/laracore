<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Services;

use Laraplate\Core\Filament\Data\ModuleVersionEntry;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Facades\Module;

final readonly class ModuleVersionCatalog
{
    /**
     * @param  array<string, string>  $module_directories  module name => module directory
     * @param  callable(string): bool  $is_module_enabled
     */
    public function __construct(
        private string $app_composer_path,
        private array $module_directories,
        private mixed $is_module_enabled,
    ) {}

    /**
     * The installed modules as the module repository finds them, in every scanned path: a module's name comes from
     * its `module.json`, its version from the `composer.json` beside it, whatever its directory is called.
     */
    public static function make(): self
    {
        $directories = [];

        foreach (app(RepositoryInterface::class)->all() as $module) {
            $directories[$module->getName()] = $module->getPath();
        }

        return new self(
            base_path('composer.json'),
            $directories,
            static fn (string $name): bool => Module::isEnabled($name),
        );
    }

    /**
     * @return list<ModuleVersionEntry>
     */
    public function entries(): array
    {
        $entries = [
            new ModuleVersionEntry(
                name: 'App',
                version: $this->readComposerVersion($this->app_composer_path),
                enabled: true,
                isApp: true,
            ),
        ];

        $names = array_keys($this->module_directories);
        sort($names, SORT_STRING);

        foreach ($names as $name) {
            $composer_path = $this->module_directories[$name] . DIRECTORY_SEPARATOR . 'composer.json';
            $enabled = (bool) ($this->is_module_enabled)($name);

            $entries[] = new ModuleVersionEntry(
                name: $name,
                version: $this->readComposerVersion($composer_path),
                enabled: $enabled,
            );
        }

        return $entries;
    }

    private function readComposerVersion(string $composer_json_path): string
    {
        if (! is_file($composer_json_path)) {
            return 'unknown';
        }

        $raw = file_get_contents($composer_json_path);

        if ($raw === false) {
            return 'unknown';
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return 'unknown';
        }

        $version = $decoded['version'] ?? null;

        return is_string($version) && $version !== '' ? $version : 'unknown';
    }
}
