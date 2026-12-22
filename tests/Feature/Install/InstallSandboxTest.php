<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laraplate\Core\Tests\Support\InstallSandbox;

/*
 * The install command tests point the application at a temporary tree. destroy() must remove that tree, never what a
 * link inside it points to, and give the application its base path back.
 */

it('removes the tree without following its links and restores the base path', function (): void {
    $basePath = app()->basePath();
    $outside = sys_get_temp_dir() . '/install-sandbox-outside-' . bin2hex(random_bytes(6));
    mkdir($outside . '/kept', 0o700, true);
    file_put_contents($outside . '/target.txt', 'keep me');
    file_put_contents($outside . '/kept/inner.txt', 'keep me too');

    try {
        $sandbox = InstallSandbox::create();
        $sandbox->write('deep/nested/tree/file.txt', 'sandbox content');
        symlink($outside . '/target.txt', $sandbox->path('deep/link-to-file'));
        symlink($outside . '/kept', $sandbox->path('deep/link-to-directory'));

        expect(app()->basePath())->toBe($sandbox->path());

        $sandbox->destroy();

        expect(is_dir($sandbox->path()))->toBeFalse()
            ->and(file_exists($sandbox->path()))->toBeFalse()
            ->and(file_get_contents($outside . '/target.txt'))->toBe('keep me')
            ->and(file_get_contents($outside . '/kept/inner.txt'))->toBe('keep me too')
            ->and(app()->basePath())->toBe($basePath);
    } finally {
        app()->setBasePath($basePath);
        File::deleteDirectory($outside);
    }
});
