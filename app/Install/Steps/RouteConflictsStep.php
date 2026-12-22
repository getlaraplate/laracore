<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Override;

/**
 * Reports the application routes that clash with Laraplate's: a pair that shares a method and a URI on the same
 * domain, or a name. One of the two silently replaces the other. The routes are read from
 * `php artisan route:list --json` in a child process, which boots with the modules the earlier steps enabled. The
 * step only reports: neither Core nor the install command touches the application's routes.
 *
 * A Laraplate route is one whose action is a class in `Laraplate\`, or in `Laravel\Fortify\`, whose routes Core
 * registers for its sign-in. Every other route is the application's, except a closure defined under `vendor/`.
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
    ) {}

    /**
     * The clashing pairs among the routes `route:list --json` lists: `domain`, `method` (`GET|HEAD`), `uri`,
     * `name`, `action` (`Class@method` or `Closure`), `middleware` and `path` (where a closure is defined).
     *
     * @param  array<array-key, mixed>  $routes
     * @return list<array{application: array{method: string, uri: string, name: string, action: string}, laraplate: array{method: string, uri: string, name: string, action: string}}>
     */
    public static function conflicts(array $routes): array
    {
        $application = [];
        $laraplate = [];
        // The root namespace of Laraplate's classes, read from this class rather than spelled.
        $prefixes = [mb_substr(self::class, 0, (int) mb_strpos(self::class, '\\') + 1), self::FORTIFY_ACTIONS];

        foreach ($routes as $route) {
            if (! is_array($route) || ! is_string($route['uri'] ?? null) || ! is_string($route['method'] ?? null)) {
                continue;
            }

            $action = is_string($route['action'] ?? null) ? $route['action'] : '';
            $entry = [
                'domain' => is_string($route['domain'] ?? null) ? $route['domain'] : '',
                'method' => $route['method'],
                'uri' => $route['uri'],
                'name' => is_string($route['name'] ?? null) ? $route['name'] : '',
                'action' => $action,
            ];

            if (array_any($prefixes, static fn (string $prefix): bool => str_starts_with($action, $prefix))) {
                $laraplate[] = $entry;
            } elseif (! str_starts_with(is_string($route['path'] ?? null) ? $route['path'] : '', 'vendor/')) {
                $application[] = $entry;
            }
        }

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
        $report->describe('Would run: php artisan route:list --json, and report the application routes that share a method and URI, or a name, with a Laraplate route.');
    }

    #[Override]
    public function apply(): void
    {
        $result = $this->runner->run([PHP_BINARY, $this->basePath . '/artisan', 'route:list', '--json'], $this->basePath);
        $routes = $result->successful() ? json_decode(mb_trim($result->output), true) : null;

        if (! is_array($routes)) {
            $this->console->warn(sprintf(
                'The routes could not be listed, so the clashes with Laraplate\'s routes were not checked. Run php artisan route:list to see them%s',
                $result->successful() ? '.' : sprintf(': it failed with exit code %d.', $result->exitCode),
            ));

            return;
        }

        $pairs = self::conflicts($routes);

        if ($pairs === []) {
            return;
        }

        $this->console->warn('These application routes share a method and URI, or a name, with a Laraplate route: the one registered last replaces the other. Rename or remove the application route of each pair.');

        foreach ($pairs as $pair) {
            $this->console->line(sprintf('  %s  clashes with  %s', self::described($pair['application']), self::described($pair['laraplate'])));
        }
    }

    /**
     * @param  array{domain: string, method: string, uri: string, name: string, action: string}  $route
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
}
