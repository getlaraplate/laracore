<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Throwable;

/**
 * What the application's own configuration files take away from Laraplate, which the install command prints and
 * never changes.
 *
 * Core merges every file of its `config/` under the application's: for each key the application's file of the same
 * name sets, the application's value wins. Each such key whose value differs from Core's is listed, the classes and
 * the table names first. `config/queue.php`, `config/cache.php` and `config/session.php` are the application's
 * alone: the keys Laraplate is tested with are compared with what the application's file sets, or Laravel's default
 * when the file does not set them.
 *
 * Only key names are printed, with Laraplate's value as its source writes it, `env()` calls included: a value of the
 * application is never printed, and a resolved value only when Laraplate's source computes it without a call.
 */
final readonly class ApplicationConfigNotice
{
    /**
     * Core's file that the install publishes and the application then owns: its values are the application's choices.
     *
     * @var list<string>
     */
    public const array OWN_FILES = ['laraplate.php'];

    /**
     * The files of the application whose Laraplate keys are compared, under Core's `resources/install/config/keys`.
     *
     * @var list<string>
     */
    public const array APPLICATION_FILES = ['queue.php', 'cache.php', 'session.php'];

    /**
     * The sections Laravel merges with its own defaults one level deep, as `LoadConfiguration` does.
     *
     * @var array<string, list<string>>
     */
    private const array MERGED_SECTIONS = ['queue.php' => ['connections'], 'cache.php' => ['stores']];

    /**
     * @param  string  $core  Core's directory.
     */
    public function __construct(
        private string $basePath,
        private string $core,
    ) {}

    /**
     * One message per application file, with one snippet line per key: the key and Laraplate's value.
     *
     * @return list<array{message: string, snippet: list<string>}>
     */
    public function notices(): array
    {
        $notices = [];

        foreach ($this->coreFiles() as $file => $coreFile) {
            $application = ConfigFile::read($this->basePath . '/config/' . $file);
            $core = ConfigFile::read($coreFile);

            if ($application === null || $core === null) {
                continue;
            }

            $keys = self::overridden($core, $application);

            if ($keys !== []) {
                $notices[] = [
                    'message' => sprintf(
                        'config/%s is the application\'s and wins over Laraplate\'s for every key it sets. It sets these keys of Laraplate otherwise, so Laraplate does not get its values: %s. Laraplate\'s file is %s.',
                        $file,
                        implode(', ', array_map(self::dotted(...), $keys)),
                        $this->relative($coreFile),
                    ),
                    'snippet' => $this->snippet($coreFile, $core, $keys),
                ];
            }
        }

        foreach (self::APPLICATION_FILES as $file) {
            $reference = $this->core . '/resources/install/config/keys/' . $file;
            $needed = ConfigFile::read($reference) ?? [];
            $keys = $this->unmet($file, $needed);

            if ($keys !== []) {
                $notices[] = [
                    'message' => sprintf(
                        'config/%s stays the application\'s. Laraplate is tested with these keys set as below, and the application\'s configuration sets them otherwise or not at all: %s. The values are in %s.',
                        $file,
                        implode(', ', array_map(self::dotted(...), $keys)),
                        $this->relative($reference),
                    ),
                    'snippet' => $this->snippet($reference, $needed, $keys),
                ];
            }
        }

        return $notices;
    }

    /**
     * The key paths of `$core` that `$application` sets to another value. A key the application lacks is filled from
     * Core and left out; an associative array the application also sets is compared key by key; anything else, a
     * list or an empty array included, is taken whole from the application, as the merge does.
     *
     * @param  array<array-key, mixed>  $core
     * @param  array<array-key, mixed>  $application
     * @param  list<string>  $path
     * @return list<list<string>>
     */
    private static function overridden(array $core, array $application, array $path = []): array
    {
        $keys = [];

        foreach ($core as $key => $value) {
            if (! array_key_exists($key, $application)) {
                continue;
            }

            $at = [...$path, (string) $key];
            $own = $application[$key];

            if (is_array($value) && is_array($own) && self::isMap($value) && self::isMap($own)) {
                array_push($keys, ...self::overridden($value, $own, $at));
            } elseif (! self::same($own, $value)) {
                $keys[] = $at;
            }
        }

        return $keys;
    }

    /**
     * Whether two configuration values hold the same content: arrays by their sorted keys, objects such as a
     * `DateInterval` by their state. A value that cannot be compared so, a closure, is never the same.
     */
    private static function same(mixed $first, mixed $second): bool
    {
        try {
            return serialize(ConfigFile::normalized($first)) === serialize(ConfigFile::normalized($second));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    private static function isMap(array $value): bool
    {
        return $value !== [] && ! array_is_list($value);
    }

    /**
     * The leaf key paths of an associative array.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $path
     * @return list<list<string>>
     */
    private static function leaves(array $values, array $path = []): array
    {
        $leaves = [];

        foreach ($values as $key => $value) {
            $at = [...$path, (string) $key];

            if (is_array($value) && self::isMap($value)) {
                array_push($leaves, ...self::leaves($value, $at));
            } else {
                $leaves[] = $at;
            }
        }

        return $leaves;
    }

    /**
     * The value at a key path, and whether it is there.
     *
     * @param  array<array-key, mixed>|null  $values
     * @param  list<string>  $path
     * @return array{0: bool, 1: mixed}
     */
    private static function at(?array $values, array $path): array
    {
        $value = $values;

        foreach ($path as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return [false, null];
            }

            $value = $value[$key];
        }

        return [true, $value];
    }

    /**
     * Key paths with the classes and the table names first, each group in its order.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<list<string>>  $keys
     * @return list<list<string>>
     */
    private static function ordered(array $values, array $keys): array
    {
        $first = [];
        $rest = [];

        foreach ($keys as $key) {
            $value = self::at($values, $key)[1];
            $isClass = is_string($value) && (class_exists($value) || interface_exists($value));
            $isTable = str_contains(mb_strtolower(implode('.', $key)), 'table');

            if ($isClass || $isTable) {
                $first[] = $key;
            } else {
                $rest[] = $key;
            }
        }

        return [...$first, ...$rest];
    }

    /**
     * @param  list<string>  $path
     */
    private static function dotted(array $path): string
    {
        return implode('.', $path);
    }

    /**
     * Core's configuration files, keyed by the application file that wins over each, as Core merges them.
     *
     * @return array<string, string>
     */
    private function coreFiles(): array
    {
        $directory = $this->core . '/config';
        $files = [];

        if (! is_dir($directory)) {
            return [];
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = mb_substr($file->getPathname(), mb_strlen($directory) + 1);
            $name = $relative === 'config.php' ? 'core.php' : str_replace(DIRECTORY_SEPARATOR, '.', $relative);

            if (! in_array($name, self::OWN_FILES, true)) {
                $files[$name] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * The key paths of the reference that the application's configuration does not set to the reference's value.
     *
     * @param  array<array-key, mixed>  $needed
     * @return list<list<string>>
     */
    private function unmet(string $file, array $needed): array
    {
        $application = ConfigFile::read($this->basePath . '/config/' . $file);
        $framework = ConfigFile::read($this->frameworkConfig() . '/' . $file);
        $keys = [];

        foreach (self::leaves($needed) as $path) {
            [$set, $value] = self::at($application, $path);

            if (! $set && ($application === null || $this->mergedFromFramework($file, $application, $path))) {
                [$set, $value] = self::at($framework, $path);
            }

            $expected = self::at($needed, $path)[1];

            // Laravel reads a missing key as null, so a key Laraplate needs as null is met when nothing sets it.
            if ($set ? ! self::same($value, $expected) : $expected !== null) {
                $keys[] = $path;
            }
        }

        return $keys;
    }

    /**
     * Whether Laravel takes the entry of the key path from its own defaults: the application's file has the section,
     * one Laravel merges one level deep, but not the entry.
     *
     * @param  array<array-key, mixed>  $application
     * @param  list<string>  $path
     */
    private function mergedFromFramework(string $file, array $application, array $path): bool
    {
        return count($path) > 2
            && in_array($path[0], self::MERGED_SECTIONS[$file] ?? [], true)
            && self::at($application, [$path[0]])[0]
            && ! self::at($application, [$path[0], $path[1]])[0];
    }

    /**
     * One line per key: the key and Laraplate's value, the source text when it calls a function such as `env()`.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<list<string>>  $keys
     * @return list<string>
     */
    private function snippet(string $file, array $values, array $keys): array
    {
        $source = new PhpArraySource((string) file_get_contents($file));
        $lines = [];

        foreach (self::ordered($values, $keys) as $key) {
            $text = $key === [] ? null : $source->qualifiedItemText($key);
            $code = $text === null ? null : preg_replace('/^\s*([\'"])(?:\\\\.|(?!\1).)*\1\s*=>\s*/s', '', $text, 1);
            $value = self::at($values, $key)[1];

            if (is_string($code) && ! str_contains($code, '(') && (is_scalar($value) || $value === null)) {
                $code = $value === null ? 'null' : var_export($value, true);
            }

            $lines[] = '    ' . self::dotted($key) . ' => ' . (is_string($code) && ! str_contains($code, "\n") ? $code : sprintf('see %s', $this->relative($file)));
        }

        return $lines;
    }

    private function frameworkConfig(): string
    {
        return dirname((string) new ReflectionClass(LoadConfiguration::class)->getFileName(), 5) . '/config';
    }

    private function relative(string $path): string
    {
        return str_starts_with($path, $this->basePath . '/') ? mb_substr($path, mb_strlen($this->basePath) + 1) : $path;
    }
}
