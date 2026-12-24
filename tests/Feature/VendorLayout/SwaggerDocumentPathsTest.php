<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laraplate\Core\Support\SwaggerDocumentPaths;
use Laraplate\Core\Tests\Support\FixtureTree;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;

uses(UsesVendorLayoutFixture::class);

beforeEach(function (): void {
    $this->useVendorLayoutFixture();
    $this->applicationCopy = resource_path('swagger/Probe-swagger.json');
    $this->staleCoreCopy = resource_path('swagger/Core-swagger.json');
    // A copy of the developer's own is never deleted: afterEach removes only the files this test wrote.
    $this->existedBefore = array_values(array_filter([$this->applicationCopy, $this->staleCoreCopy], file_exists(...)));
    expect($this->existedBefore)->toBe([]);
});

afterEach(function (): void {
    // A setup that stopped before it looked deletes nothing.
    if (! isset($this->existedBefore)) {
        return;
    }

    File::delete(array_diff([$this->applicationCopy, $this->staleCoreCopy], $this->existedBefore));
});

it('writes a vendor module document into the application', function (): void {
    expect(app(SwaggerDocumentPaths::class)->write('Probe'))->toBe(resource_path('swagger/Probe-swagger.json'));
});

it('keeps writing a host module document into the module', function (): void {
    expect(app(SwaggerDocumentPaths::class)->write('Core'))->toBe(module_path('Core', 'resources/swagger/Core-swagger.json'));
});

it('keeps the application document in the application', function (): void {
    $paths = app(SwaggerDocumentPaths::class);

    expect($paths->write('App'))->toBe(resource_path('swagger/App-swagger.json'))
        ->and($paths->read('App'))->toBe(resource_path('swagger/App-swagger.json'));
});

it('reads the application copy before the shipped document', function (): void {
    File::ensureDirectoryExists(dirname($this->applicationCopy));
    File::put($this->applicationCopy, '{}');

    expect(app(SwaggerDocumentPaths::class)->read('Probe'))->toBe($this->applicationCopy)
        ->and(swagger_doc_path('Probe'))->toBe($this->applicationCopy);
});

it('falls back to the shipped document', function (): void {
    $paths = app(SwaggerDocumentPaths::class);

    expect($paths->read('Probe'))->toBe(module_path('Probe', 'resources/swagger/Probe-swagger.json'))
        ->and($paths->read('Core'))->toBe(module_path('Core', 'resources/swagger/Core-swagger.json'))
        ->and(swagger_doc_path('Core'))->toBe(module_path('Core', 'resources/swagger/Core-swagger.json'));
});

it('reads the document of a host module where it writes it, past a stale application copy', function (): void {
    File::ensureDirectoryExists(dirname($this->staleCoreCopy));
    File::put($this->staleCoreCopy, '{}');
    $paths = app(SwaggerDocumentPaths::class);

    expect($paths->read('Core'))->toBe($paths->write('Core'))
        ->and($paths->read('Core'))->toBe(module_path('Core', 'resources/swagger/Core-swagger.json'))
        ->and(swagger_doc_path('Core'))->toBe(module_path('Core', 'resources/swagger/Core-swagger.json'));
});

it('writes the first document of a vendor module into the application and nothing into vendor', function (): void {
    if (! is_array(config('laravel-swagger'))) {
        config(['laravel-swagger' => require module_path('Core', 'config/laravel-swagger.php')]);
    }

    $vendor = FixtureTree::fingerprint($this->vendorLayoutRoot());
    $environment = $this->app['env'];

    // While testing the command refuses every document path; this one is the test's own and is deleted after it.
    $this->app['env'] = 'local';

    try {
        $this->artisan('laravel-swagger:generate', ['--module' => 'Probe'])->assertExitCode(0);
    } finally {
        $this->app['env'] = $environment;
    }

    expect($this->applicationCopy)->toBeFile()
        ->and(json_decode((string) file_get_contents($this->applicationCopy), true)['info']['title'] ?? null)->toContain('Probe module')
        ->and(FixtureTree::fingerprint($this->vendorLayoutRoot()))->toBe($vendor);
});
