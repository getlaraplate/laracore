<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laraplate\Core\Support\SwaggerDocumentPaths;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;

uses(UsesVendorLayoutFixture::class);

beforeEach(function (): void {
    $this->useVendorLayoutFixture();
    $this->applicationCopy = resource_path('swagger/Probe-swagger.json');
    expect(file_exists($this->applicationCopy))->toBeFalse();
});

afterEach(function (): void {
    File::delete($this->applicationCopy);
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
