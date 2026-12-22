<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

/**
 * Where the OpenAPI documents live. A module installed by Composer cannot hold a generated document, so its
 * generated copy goes to the application's `resources/swagger`; the document the module ships stays readable.
 */
final readonly class SwaggerDocumentPaths
{
    public function __construct(private ModuleWriteGuard $guard) {}

    /**
     * The document to read, the one {@see write()} replaces: the module's own for a module of the host, and for a
     * vendor module the application copy, or the document the module ships until a first generation wrote one.
     */
    public function read(string $module): string
    {
        $written = $this->write($module);

        if ($module === 'App' || is_file($written)) {
            return $written;
        }

        return $this->shippedPath($module);
    }

    /**
     * The document to write: the module's own for a module of the host, the application's for a vendor module.
     */
    public function write(string $module): string
    {
        if ($module === 'App') {
            return $this->applicationPath($module);
        }

        $shipped = $this->shippedPath($module);

        return $this->guard->isInsideVendor($shipped) ? $this->applicationPath($module) : $shipped;
    }

    private function applicationPath(string $module): string
    {
        return resource_path('swagger' . DIRECTORY_SEPARATOR . $module . '-swagger.json');
    }

    private function shippedPath(string $module): string
    {
        return module_path($module, 'resources/swagger/' . $module . '-swagger.json');
    }
}
