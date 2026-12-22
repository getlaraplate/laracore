<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Override;

/**
 * Reports the application routes that Laraplate's routes replace or share a name with. The routes are listed twice
 * with `php artisan route:list --json` in a child process: by `ApplicationRoutesStep` before the module scan is
 * enabled, when only the application's routes are registered, and by this step after the caches are cleared, when
 * Laraplate's are registered too. The step only reports: neither Core nor the install command touches the
 * application's routes.
 *
 * An application route is a route of the first list whose action is not Laraplate's and is not a closure defined
 * under `vendor/`. It clashes when its method and URI now resolve, in the second list, to a Laraplate action, which
 * replaced it, or when a Laraplate route of the second list carries its name, which `route()` then resolves to one
 * of the two. A Laraplate action is a class in `Laraplate\`, or in `Laravel\Fortify\`, whose routes Core registers for
 * its sign-in.
 */
final readonly class RouteConflictsStep implements InstallStep
{
    /**
     * The action prefix of the Fortify routes Core registers.
     */
    public const string FORTIFY_ACTIONS = 'Laravel\\Fortify\\';

    public function __construct(
        private InstallConsole $console,
        private ProcessRunner $runner,
        private string $basePath,
        private ApplicationRoutesStep $before,
    ) {}

    /**
     * The clashing pairs between the routes listed before and after Laraplate was enabled. Each list holds what
     * `route:list --json` prints: `domain`, `method` (`GET|HEAD`), `uri`, `name`, `action` (`Class@method`, a class,
     * or `Closure`), `middleware` and `path` (where a closure is defined).
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return list<array{application: array{method: string, uri: string, name: string, action: string}, laraplate: array{method: string, uri: string, name: string, action: string}}>
     */
    public static function conflicts(array $before, array $after): array
    {
        $application = array_values(array_filter(
            self::entries($before),
            static fn (array $route): bool => ! self::laraplate($route['action']) && ! str_starts_with($route['path'], 'vendor/'),
        ));
        $laraplate = array_values(array_filter(self::entries($after), static fn (array $route): bool => self::laraplate($route['action'])));
        $pairs = [];

        foreach ($application as $ours) {
            foreach ($laraplate as $theirs) {
                $samePath = $ours['domain'] === $theirs['domain']
                    && mb_trim($ours['uri'], '/') === mb_trim($theirs['uri'], '/')
                    && array_intersect(explode('|', $ours['method']), explode('|', $theirs['method'])) !== [];
                $sameName = $ours['name'] !== '' && $ours['name'] === $theirs['name'];

                if ($samePath || $sameName) {
                    $pairs[] = ['application' => self::withoutDomain($ours), 'laraplate' => self::withoutDomain($theirs)];
                }
            }
        }

        return $pairs;
    }

    #[Override]
    public function plan(InstallReport $report): void
    {
        $report->describe('The clashes between the application\'s routes and Laraplate\'s are checked on a real run: php artisan route:list --json runs before Laraplate is enabled and again after, and the application routes that Laraplate\'s replace or share a name with are reported.');
    }

    #[Override]
    public function apply(): void
    {
        $before = $this->before->routes();

        if ($before === null) {
            $this->unchecked('before Laraplate was enabled', $this->before->listed() ? $this->before->failedWith() : null);

            return;
        }

        [$after, $failedWith] = ApplicationRoutesStep::list($this->runner, $this->basePath);

        if ($after === null) {
            $this->unchecked('after Laraplate was enabled', $failedWith);

            return;
        }

        $pairs = self::conflicts($before, $after);

        if ($pairs === []) {
            return;
        }

        $this->console->warn('These application routes are replaced by a Laraplate route with the same method and URI, or share their name with one. Rename or remove the application route of each pair.');

        foreach ($pairs as $pair) {
            $this->console->line(sprintf('  %s  clashes with  %s', self::described($pair['application']), self::described($pair['laraplate'])));
        }
    }

    /**
     * Whether an action is Laraplate's.
     */
    private static function laraplate(string $action): bool
    {
        // The root namespace of Laraplate's classes, read from this class rather than spelled.
        $root = mb_substr(self::class, 0, (int) mb_strpos(self::class, '\\') + 1);

        return str_starts_with($action, $root) || str_starts_with($action, self::FORTIFY_ACTIONS);
    }

    /**
     * The routes of a list with every field a string.
     *
     * @param  array<array-key, mixed>  $routes
     * @return list<array{domain: string, method: string, uri: string, name: string, action: string, path: string}>
     */
    private static function entries(array $routes): array
    {
        $entries = [];

        foreach ($routes as $route) {
            if (! is_array($route) || ! is_string($route['uri'] ?? null) || ! is_string($route['method'] ?? null)) {
                continue;
            }

            $entries[] = [
                'domain' => is_string($route['domain'] ?? null) ? $route['domain'] : '',
                'method' => $route['method'],
                'uri' => $route['uri'],
                'name' => is_string($route['name'] ?? null) ? $route['name'] : '',
                'action' => is_string($route['action'] ?? null) ? $route['action'] : '',
                'path' => is_string($route['path'] ?? null) ? $route['path'] : '',
            ];
        }

        return $entries;
    }

    /**
     * @param  array{domain: string, method: string, uri: string, name: string, action: string, path: string}  $route
     * @return array{method: string, uri: string, name: string, action: string}
     */
    private static function withoutDomain(array $route): array
    {
        return ['method' => $route['method'], 'uri' => $route['uri'], 'name' => $route['name'], 'action' => $route['action']];
    }

    /**
     * @param  array{method: string, uri: string, name: string, action: string}  $route
     */
    private static function described(array $route): string
    {
        return sprintf('%s %s%s (%s)', $route['method'], $route['uri'], $route['name'] === '' ? '' : ' name ' . $route['name'], $route['action']);
    }

    /**
     * Warn that the clashes were not checked because a listing failed.
     */
    private function unchecked(string $when, ?int $failedWith): void
    {
        $this->console->warn(sprintf(
            'The routes could not be listed %s, so the clashes with Laraplate\'s routes were not checked. Run php artisan route:list to see them%s',
            $when,
            $failedWith === null ? '.' : sprintf(': it failed with exit code %d.', $failedWith),
        ));
    }
}
