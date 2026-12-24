<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Laravel\LaravelFileRepository;

/**
 * Installs the vendor-layout fixture for one test: the module `Probe`, in a directory named `laraprobe` under
 * a `vendor/getlaraplate` folder, the layout a Composer installation of Laraplate has.
 *
 * For a test case of the full application with a migrated database. Everything it changes is put back before
 * the application is destroyed, so later tests of the same process see the host modules only.
 *
 * @property Application $app
 */
trait UsesVendorLayoutFixture
{
    /**
     * The scan path of the fixture, the same shape as the one a Composer installation scans.
     */
    protected function vendorLayoutScanPath(): string
    {
        return $this->vendorLayoutRoot() . '/vendor/getlaraplate/*';
    }

    /**
     * The directory of the fixture module.
     */
    protected function vendorLayoutModulePath(): string
    {
        return $this->vendorLayoutRoot() . '/vendor/getlaraplate/laraprobe';
    }

    /**
     * The folder holding the fixture's `vendor` directory, as an application root holds its own.
     */
    protected function vendorLayoutRoot(): string
    {
        return dirname(__DIR__) . '/Stubs/VendorLayout';
    }

    /**
     * Scans the fixture beside the host modules, through a fresh module repository and a database activator
     * that knows it, and enables `Probe`.
     *
     * The activator is a {@see ModuleDatabaseActivator}, as the multi activator picks once the modules table
     * exists: the file activator would write the tracked `modules_statuses.json` of the host. The statuses file the
     * activator seeds new rows from is the fixture's, which does not exist.
     */
    protected function useVendorLayoutFixture(): void
    {
        $config = $this->app->make('config');
        $saved_config = [
            'modules.scan.enabled' => $config->get('modules.scan.enabled'),
            'modules.scan.paths' => $config->get('modules.scan.paths'),
            'modules.cache.enabled' => $config->get('modules.cache.enabled'),
            'modules.activators.file.statuses-file' => $config->get('modules.activators.file.statuses-file'),
        ];
        $saved_repository = $this->app->make(RepositoryInterface::class);
        $saved_activator = $this->app->make(ActivatorInterface::class);
        $saved_resolver = $this->app->make(IModuleNamespaceResolver::class);

        $this->beforeApplicationDestroyed(function () use ($config, $saved_config, $saved_repository, $saved_activator, $saved_resolver): void {
            foreach ($saved_config as $key => $value) {
                $config->set($key, $value);
            }

            $this->app->instance(RepositoryInterface::class, $saved_repository);
            $this->app->instance(ActivatorInterface::class, $saved_activator);
            $saved_resolver->flush();
            $this->app->instance(IModuleNamespaceResolver::class, $saved_resolver);
            Facade::clearResolvedInstance('modules');
        });

        $config->set('modules.scan.enabled', true);
        $config->set('modules.scan.paths', [$this->vendorLayoutScanPath()]);
        $config->set('modules.cache.enabled', false);
        // The fixture's root has no statuses file, so the rows the activator creates are active, as they are in an
        // installation without one; the host's tracked file does not list Probe.
        $config->set('modules.activators.file.statuses-file', $this->vendorLayoutRoot() . '/modules_statuses.json');

        // `modules` is an alias of the interface, so the facade and the helpers see this instance too.
        $this->app->instance(RepositoryInterface::class, new LaravelFileRepository($this->app));
        Facade::clearResolvedInstance('modules');

        $activator = new ModuleDatabaseActivator($this->app);
        $this->app->instance(ActivatorInterface::class, $activator);
        $activator->setActiveByName('Probe', true);

        // The resolver holds the repository it was built with: the next one is built with the fresh repository.
        $saved_resolver->flush();
        $this->app->forgetInstance(IModuleNamespaceResolver::class);
    }
}
