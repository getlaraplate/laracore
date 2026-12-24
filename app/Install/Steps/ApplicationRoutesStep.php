<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallReport;
use Override;

/**
 * Lists the application's routes before the configuration step enables the module scan, so that
 * `RouteConflictsStep` can tell, once Laraplate is enabled, which of them Laraplate's routes replaced. It only reads:
 * `php artisan route:list --json` in a child process. `RouteConflictsStep` describes both lists in the plan.
 *
 * The child reads the route files, never a route cache: `APP_ROUTES_CACHE` points it at a file that does not exist.
 * A cached route list gives no closure its file, so an application closure and a Laraplate closure with the same
 * method, URI and name could not be told apart, and the clash check needs that file.
 */
final class ApplicationRoutesStep implements InstallStep
{
    /**
     * The route cache the listing child is pointed at, relative to the base path: the file never exists, so the child
     * reads the route files.
     */
    public const string NO_ROUTES_CACHE = 'bootstrap/cache/laraplate-install-no-routes-cache.php';

    /**
     * @var array<array-key, mixed>|null
     */
    private ?array $routes = null;

    private ?int $failedWith = null;

    private bool $listed = false;

    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly string $basePath,
    ) {}

    /**
     * The routes `php artisan route:list --json` lists, or null when they cannot be read, and the exit code of the
     * command when it failed.
     *
     * @return array{0: array<array-key, mixed>|null, 1: int|null}
     */
    public static function list(ProcessRunner $runner, string $basePath): array
    {
        $result = $runner->run([PHP_BINARY, $basePath . '/artisan', 'route:list', '--json'], $basePath, environment: ['APP_ROUTES_CACHE' => self::NO_ROUTES_CACHE]);
        $routes = $result->successful() ? json_decode(mb_trim($result->output), true) : null;

        return [is_array($routes) ? $routes : null, $result->successful() ? null : $result->exitCode];
    }

    #[Override]
    public function plan(InstallReport $report): void
    {
        $this->routes = null;
        $this->failedWith = null;
        $this->listed = false;
    }

    #[Override]
    public function apply(): void
    {
        [$this->routes, $this->failedWith] = self::list($this->runner, $this->basePath);
        $this->listed = true;
    }

    /**
     * The routes listed before Laraplate was enabled, or null when they were not listed or could not be read.
     *
     * @return array<array-key, mixed>|null
     */
    public function routes(): ?array
    {
        return $this->routes;
    }

    /**
     * Whether the step ran.
     */
    public function listed(): bool
    {
        return $this->listed;
    }

    /**
     * The exit code of a failed listing, or null.
     */
    public function failedWith(): ?int
    {
        return $this->failedWith;
    }
}
