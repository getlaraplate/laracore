<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use ReflectionClass;

/**
 * The connections Laraplate defines that the application uses by default without declaring them itself.
 *
 * The module activator opens the default database connection and the default cache store before Core's
 * configuration is merged, so a default database connection, cache store, queue or session on `oracle`, `db2`,
 * `db2_luw` or one of Laraplate's Redis connections must be declared in the application's `config/database.php`.
 * The uses are read from the configuration of the running process, and from the keys Laraplate prescribes for
 * `config/queue.php`, `config/cache.php` and `config/session.php`, so that the first run names every connection the
 * printed keys need. The declarations are read from the application's file, or from the framework's when the
 * application has none.
 */
final readonly class DatabaseConnectionNotice
{
    /**
     * The keys of Laraplate's `config/queue.php`, `config/cache.php` and `config/session.php` that name a Redis
     * connection, by file under Core's `resources/install/config/keys` and path. The install prints these keys for the
     * application to set, so the connections they name are needed on the same run, before the application uses them.
     *
     * @var list<array{0: string, 1: list<string>}>
     */
    public const array PRESCRIBED_REDIS = [
        ['cache.php', ['stores', 'redis', 'connection']],
        ['queue.php', ['connections', 'redis', 'connection']],
        ['cache.php', ['stores', 'sessions', 'connection']],
        ['session.php', ['connection']],
    ];

    public function __construct(
        private Repository $config,
        private string $basePath,
        private string $coreDatabaseConfig,
    ) {}

    /**
     * One message per missing connection, with the entry to copy from Core's `config/database.php`: first those the
     * running configuration uses, then those Laraplate's keys name, which the application uses once it sets them.
     *
     * @return list<array{message: string, snippet: list<string>}>
     */
    public function notices(): array
    {
        $core = ConfigFile::read($this->coreDatabaseConfig) ?? [];
        $declared = $this->declared();
        $source = new PhpArraySource((string) file_get_contents($this->coreDatabaseConfig));
        $notices = [];

        foreach ([...$this->uses(), ...$this->prescribed()] as [$what, $section, $name]) {
            $defined = is_array($core[$section] ?? null) && array_key_exists($name, $core[$section]);

            if (! $defined || isset($notices[$section . '.' . $name]) || array_key_exists($name, $declared[$section])) {
                continue;
            }

            $text = $source->qualifiedItemText([$section, $name]);

            $notices[$section . '.' . $name] = [
                'message' => sprintf(
                    '%s uses the %s connection "%s", which Laraplate defines. The module activator reads it before Laraplate\'s configuration is merged: copy this entry into the "%s" section of config/database.php.',
                    $what,
                    $section === 'redis' ? 'Redis' : 'database',
                    $name,
                    $section,
                ),
                'snippet' => $text === null ? [] : explode("\n", '        ' . $text . ','),
            ];
        }

        return array_values($notices);
    }

    /**
     * What the application uses by default: a description, the section of `config/database.php`, the connection.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function uses(): array
    {
        $database = $this->string('database.default');
        $uses = [['The default database connection', 'connections', $database]];

        $store = $this->string('cache.default');
        $uses[] = $this->usage('The default cache store', $this->string(sprintf('cache.stores.%s.driver', $store)), $this->config->get(sprintf('cache.stores.%s.connection', $store)), $database);

        $queue = $this->string('queue.default');
        $uses[] = $this->usage('The default queue', $this->string(sprintf('queue.connections.%s.driver', $queue)), $this->config->get(sprintf('queue.connections.%s.connection', $queue)), $database);

        $uses[] = $this->usage('The session', $this->string('session.driver'), $this->config->get('session.connection'), $database);

        return array_values(array_filter($uses));
    }

    /**
     * The Redis connections that Laraplate's keys of `config/queue.php`, `config/cache.php` and `config/session.php`
     * name, as {@see uses()} describes them.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function prescribed(): array
    {
        $keys = dirname($this->coreDatabaseConfig, 2) . '/resources/install/config/keys/';
        $uses = [];

        foreach (self::PRESCRIBED_REDIS as [$file, $path]) {
            $value = ConfigFile::read($keys . $file);

            foreach ($path as $key) {
                $value = is_array($value) ? $value[$key] ?? null : null;
            }

            if (is_string($value) && $value !== '') {
                $uses[] = [sprintf('Laraplate\'s %s.%s', basename($file, '.php'), implode('.', $path)), 'redis', $value];
            }
        }

        return $uses;
    }

    /**
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function usage(string $what, string $driver, mixed $connection, string $database): ?array
    {
        return match ($driver) {
            'redis' => [$what, 'redis', is_string($connection) && $connection !== '' ? $connection : 'default'],
            'database' => [$what, 'connections', is_string($connection) && $connection !== '' ? $connection : $database],
            default => null,
        };
    }

    /**
     * The database and Redis connections the application declares without Laraplate.
     *
     * @return array{connections: array<array-key, mixed>, redis: array<array-key, mixed>}
     */
    private function declared(): array
    {
        $framework = dirname((string) new ReflectionClass(LoadConfiguration::class)->getFileName(), 5) . '/config/database.php';
        $application = ConfigFile::read($this->basePath . '/config/database.php');
        $base = ConfigFile::read($framework) ?? [];
        $file = $application ?? $base;

        $connections = is_array($file['connections'] ?? null) ? $file['connections'] : [];
        $redis = array_key_exists('redis', $file) ? $file['redis'] : ($base['redis'] ?? []);

        return ['connections' => $connections + (is_array($base['connections'] ?? null) ? $base['connections'] : []), 'redis' => is_array($redis) ? $redis : []];
    }

    private function string(string $key): string
    {
        $value = $this->config->get($key);

        return is_string($value) ? $value : '';
    }
}
