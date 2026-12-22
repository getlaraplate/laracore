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
 * An application route is a route of the first list that is not Laraplate's and is not a closure defined under
 * `vendor/`. Both lists are read from the route files, never from a route cache, which would give no closure its
 * file (`ApplicationRoutesStep::NO_ROUTES_CACHE`); a route is never paired with itself, and a listing without a path
 * still matches the same route with one. A Laraplate route is a route of the second list that the first does not hold,
 * whatever its action: the only change between the two lists is that Laraplate is enabled, so Filament, Horizon
 * and Livewire routes it registers count too, on the run that enables Laraplate only: on a later run they are in both
 * lists. A route whose action is a class in `Laraplate\` or in `Laravel\Fortify\` (Core registers
 * Fortify's routes for its sign-in), or a closure defined under `vendor/getlaraplate/`, is Laraplate's in both lists,
 * so a second run still reports its clashes.
 *
 * An application route clashes when a Laraplate route has its method and URI, which replaced it or now competes with
 * it, or carries its name, which `route()` then resolves to one of the two. URIs are compared with their parameter
 * names left out: `users/{user}` and `users/{id}` match the same requests. A route Laraplate only moved, the same
 * controller action, method and name at another URI, as Horizon's routes under the published `config/horizon.php`,
 * is no clash.
 */
final readonly class RouteConflictsStep implements InstallStep
{
    /**
     * The action prefix of the Fortify routes Core registers.
     */
    public const string FORTIFY_ACTIONS = 'Laravel\\Fortify\\';

    /**
     * Where Laraplate's packages live in an application: a closure defined there is Laraplate's.
     */
    public const string PACKAGES_PATH = 'vendor/getlaraplate/';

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
        $listed = self::entries($before);
        $application = array_values(array_filter(
            $listed,
            static fn (array $route): bool => ! self::laraplate($route) && ! str_starts_with($route['path'], 'vendor/'),
        ));
        $laraplate = array_values(array_filter(
            self::entries($after),
            static fn (array $route): bool => self::laraplate($route)
                || array_filter($listed, static fn (array $known): bool => self::same($known, $route)) === [],
        ));
        $pairs = [];

        foreach ($application as $ours) {
            foreach ($laraplate as $theirs) {
                if (self::same($ours, $theirs) || self::moved($ours, $theirs)) {
                    continue;
                }

                $samePath = self::pattern($ours['domain']) === self::pattern($theirs['domain'])
                    && self::pattern($ours['uri']) === self::pattern($theirs['uri'])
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
     * Whether a route is Laraplate's by its action, or by where its closure is defined.
     *
     * @param  array{domain: string, method: string, uri: string, name: string, action: string, path: string}  $route
     */
    private static function laraplate(array $route): bool
    {
        // The root namespace of Laraplate's classes, read from this class rather than spelled.
        $root = mb_substr(self::class, 0, (int) mb_strpos(self::class, '\\') + 1);

        return str_starts_with($route['action'], $root)
            || str_starts_with($route['action'], self::FORTIFY_ACTIONS)
            || str_starts_with($route['path'], self::PACKAGES_PATH);
    }

    /**
     * Whether two listed routes are the same route: the same domain, method, URI, name and action, and the same path
     * or no path in one of them. A route cache lists a closure without its path, which the next listing gives it once
     * the cache is cleared. The middleware is left out, since Laraplate adds to the groups.
     *
     * @param  array{domain: string, method: string, uri: string, name: string, action: string, path: string}  $first
     * @param  array{domain: string, method: string, uri: string, name: string, action: string, path: string}  $second
     */
    private static function same(array $first, array $second): bool
    {
        foreach (['domain', 'method', 'uri', 'name', 'action'] as $field) {
            if ($first[$field] !== $second[$field]) {
                return false;
            }
        }

        return $first['path'] === $second['path'] || $first['path'] === '' || $second['path'] === '';
    }

    /**
     * Whether the second route is the first one, moved: the same controller action and the same name, at another URI
     * or domain. Laraplate's configuration moves routes of the packages it brings, such as Horizon's from `horizon/...`
     * to `admin/health/horizon/...`. Nothing competes there and nothing of the application's is to rename. A closure
     * is never taken for a moved route: two closures share the action `Closure`.
     *
     * @param  array{domain: string, method: string, uri: string, name: string, action: string, path: string}  $first
     * @param  array{domain: string, method: string, uri: string, name: string, action: string, path: string}  $second
     */
    private static function moved(array $first, array $second): bool
    {
        return $first['action'] !== ''
            && $first['action'] !== 'Closure'
            && $first['action'] === $second['action']
            && $first['name'] === $second['name']
            && $first['method'] === $second['method'];
    }

    /**
     * A URI or a domain without its surrounding slashes and its parameter names: `{user}` and `{id?}` become `{}`.
     */
    private static function pattern(string $uri): string
    {
        return (string) preg_replace('/\{[^}]*\}/', '{}', mb_trim($uri, '/'));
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
