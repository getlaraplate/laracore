<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A temporary application tree for the install command tests: `composer.json`, `app/Models/User.php`,
 * `config/` and `database/migrations/`. While it exists the application base path points at it.
 *
 * Call `destroy()` after the test: it puts the original base path back and removes the tree.
 */
final class InstallSandbox
{
    private function __construct(
        private readonly string $path,
        private readonly string $originalBasePath,
    ) {}

    /**
     * Build a sandbox and point the application at it. With `$usersMigration`, the tree holds the stock
     * Laravel `create_users_table` migration.
     */
    public static function create(bool $usersMigration = true): self
    {
        $path = sys_get_temp_dir() . '/install-sandbox-' . bin2hex(random_bytes(6));
        $sandbox = new self($path, app()->basePath());

        mkdir($path, 0o700, true);
        $sandbox->write('composer.json', '{"name":"acme/shop","require":{"php":"^8.5","laravel/framework":"^13.0"}}' . "\n");
        $sandbox->write('app/Models/User.php', "<?php\n\nnamespace App\\Models;\n\nclass User extends Authenticatable {}\n");
        $sandbox->write('config/app.php', "<?php\n\nreturn ['name' => 'Acme'];\n");
        mkdir($path . '/database/migrations', 0o700, true);

        if ($usersMigration) {
            $sandbox->write(
                'database/migrations/0001_01_01_000000_create_users_table.php',
                "<?php\n\nSchema::create('users', function (Blueprint \$table) {\n    \$table->id();\n});\n",
            );
        }

        app()->setBasePath($path);

        return $sandbox;
    }

    /**
     * The absolute path of the sandbox root.
     */
    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->path : $this->path . '/' . mb_ltrim($relative, '/');
    }

    /**
     * Write a file under the sandbox, creating its directory.
     */
    public function write(string $relative, string $contents): void
    {
        $file = $this->path($relative);

        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0o700, true);
        }

        file_put_contents($file, $contents);
    }

    /**
     * A hash of every path and every content of the tree: equal before and after means nothing was written.
     */
    public function hash(): string
    {
        $entries = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            $entries[mb_substr((string) $file->getPathname(), mb_strlen($this->path))] = $file->isFile() ? hash_file('sha256', (string) $file->getPathname()) : 'dir';
        }

        ksort($entries);

        return hash('sha256', json_encode($entries, JSON_THROW_ON_ERROR));
    }

    /**
     * Restore the original base path and remove the tree.
     */
    public function destroy(): void
    {
        app()->setBasePath($this->originalBasePath);
        exec('rm -rf ' . escapeshellarg($this->path));
    }
}
