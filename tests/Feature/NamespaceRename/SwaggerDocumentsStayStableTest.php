<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laraplate\Core\Console\SwaggerGenerateCommand;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The document without what a release or the environment changes: the host and the module version.
 *
 * @param  array<array-key, mixed>  $document
 * @return array<array-key, mixed>
 */
function swagger_document_without_release_fields(array $document): array
{
    unset($document['host']);

    if (is_array($document['info'] ?? null)) {
        unset($document['info']['version']);
    }

    return $document;
}

/**
 * Pins the generated Swagger documents across the namespace rename. The host and the module version are left out
 * of the comparison, so a release bump or another APP_URL keeps it green.
 * Regenerate the fixtures with NAMESPACE_RENAME_BASELINE=1.
 */
it('generates the same swagger document as the baseline', function (string $module): void {
    $config_path = module_path('Core', 'config/laravel-swagger.php');
    config(['laravel-swagger' => require $config_path]);

    $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'swagger_baseline_' . uniqid('', true);
    mkdir($base, 0755, true);
    $output_file = $base . DIRECTORY_SEPARATOR . $module . '.json';

    try {
        $command = app(SwaggerGenerateCommand::class);
        $command->setLaravel(app());
        $exit = $command->run(new ArrayInput([
            '--module' => $module,
            '--format' => 'json',
            '--output' => $output_file,
        ]), new BufferedOutput());

        expect($exit)->toBe(0)->and(is_file($output_file))->toBeTrue();

        $generated = json_decode((string) file_get_contents($output_file), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        File::deleteDirectory($base);
    }

    $fixture = __DIR__ . '/../../Fixtures/namespace-rename/swagger/' . $module . '.json';

    if (getenv('NAMESPACE_RENAME_BASELINE') === '1') {
        File::ensureDirectoryExists(dirname($fixture));
        file_put_contents($fixture, json_encode($generated, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    $expected = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);

    expect(swagger_document_without_release_fields($generated))->toBe(swagger_document_without_release_fields($expected));
})->with(['Core', 'CMS', 'AI', 'ERP', 'MES', 'SAO', 'App']);
