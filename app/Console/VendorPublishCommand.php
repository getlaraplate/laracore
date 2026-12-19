<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use function config;
use function module_path;
use function modules;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Console\VendorPublishCommand as BaseVendorPublishCommand;
use Illuminate\Support\Str;
use Laraplate\Core\Console\Concerns\HasBenchmark;
use Override;

final class VendorPublishCommand extends BaseVendorPublishCommand
{
    use HasBenchmark;

    private array $modules = [];

    public function __construct(Filesystem $files)
    {
        $this->description .= ' <fg=green>(⚡ Laraplate\Core)</fg=green>';

        parent::__construct($files);

        $modules = modules(false, true, false);

        foreach ($modules as $module) {
            $exploded_path = explode(DIRECTORY_SEPARATOR, $module);
            $module_name = array_pop($exploded_path);
            $migrations_subpath = config('modules.paths.generator.migration.path');
            $configs_subpath = config('modules.paths.generator.config.path');
            $this->modules[$module_name] = [
                'path' => $module,
                'migrations' => glob(module_path($module_name, $migrations_subpath . DIRECTORY_SEPARATOR . '*.php')),
                'config' => array_filter(glob(module_path($module_name, $configs_subpath . DIRECTORY_SEPARATOR . '*.php')), static fn (string $c): bool => ! Str::endsWith($c, 'config.php')),
            ];
        }
    }

    #[Override]
    /**
     * @param  string  $from
     * @param  string  $to
     */
    protected function publishFile($from, $to): void // @pest-ignore-type
    {
        $found = false;
        $file_name = basename($to);
        $migrations_subpath = config('modules.paths.generator.migration.path');
        $configs_subpath = config('modules.paths.generator.config.path');

        if (Str::contains($from, $migrations_subpath, true)) {
            $found = $this->moduleMigrationExists($file_name);
        } else {
            $from_normalized = mb_strtolower(str_replace('\\', '/', $from));
            $config_file_suffix = mb_strtolower(str_replace('\\', '/', $configs_subpath . '/' . $file_name));
            $config_php_suffix = mb_strtolower(str_replace('\\', '/', $configs_subpath . '/config.php'));

            if (str_ends_with($from_normalized, $config_file_suffix) || str_ends_with($from_normalized, $config_php_suffix)) {
                $found = $this->moduleConfigExists($file_name);

                if ($this->option('force') && $found) {
                    /** @psalm-suppress UnresolvableInclude */
                    $merged = array_merge(require $from, require $found);
                    file_put_contents($to, $merged);
                    $this->status($found, $to, 'file');

                    return;
                }
            }
        }

        if ($found) {
            $to = $found;
        }

        parent::publishFile($from, $to);
    }

    private function moduleMigrationExists(string $file): string|false
    {
        foreach ($this->modules as $data) {
            foreach ($data['migrations'] as $migration) {
                $only_description = preg_replace('/.*\d{4}_\d{2}_\d{2}_\d{6}/', '', (string) $migration);

                if (Str::endsWith($file, $only_description)) {
                    return $migration;
                }
            }
        }

        return false;
    }

    private function moduleConfigExists(string $file): string|false
    {
        foreach ($this->modules as $data) {
            foreach ($data['config'] as $config) {
                $only_name = basename((string) $config);

                if ($file === $only_name) {
                    return $config;
                }
            }
        }

        return false;
    }
}
