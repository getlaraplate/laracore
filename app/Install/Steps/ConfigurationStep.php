<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Illuminate\Contracts\Config\Repository;
use Laraplate\Core\Install\ConfigFile;
use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\DatabaseConnectionNotice;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\PhpArraySource;
use Laraplate\Core\Install\PlannedWrite;
use Laraplate\Core\Install\Steps\Concerns\WritesPlannedFiles;
use Override;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The configuration Laraplate needs in the application, and the application files it needs and leaves alone.
 *
 * A missing `config/modules.php`, `config/filament-modules.php`, `config/horizon.php` or `config/laraplate.php`
 * is published from Core's templates. An existing `config/modules.php` gets the template's `scan`, `activator`,
 * `activators` and `stubs` after a shown diff and a yes. Every other existing file is left alone: the step prints
 * what Laraplate needs from it, and the same for `config/database.php`, `bootstrap/app.php` and the
 * `dont-discover` entries of `composer.json`, as instructions in the report, which the command prints after `apply()`.
 */
final class ConfigurationStep implements InstallStep
{
    use WritesPlannedFiles;

    /**
     * The keys of an existing `config/modules.php` that Laraplate sets as its template does.
     */
    public const array MODULES_KEYS = ['scan', 'activator', 'activators', 'stubs'];

    /**
     * The templates under Core's `resources/install/config`.
     */
    private const array TEMPLATES = ['modules.php', 'filament-modules.php', 'horizon.php'];

    /**
     * @var list<PlannedWrite>
     */
    private array $published = [];

    private ?PlannedWrite $modulesChange = null;

    /**
     * Core's directory, found from this class: in an application Core lives under `vendor/getlaraplate/laracore`.
     */
    private readonly string $core;

    public function __construct(
        private readonly InstallConsole $console,
        private readonly string $basePath,
        private readonly Repository $config,
        private readonly PlatformFacts $facts,
    ) {
        $this->core = dirname(__DIR__, 3);
    }

    #[Override]
    public function plan(InstallReport $report): void
    {
        $this->published = [];
        $this->modulesChange = null;

        foreach ([...self::TEMPLATES, 'laraplate.php'] as $file) {
            $template = $file === 'laraplate.php' ? $this->core . '/config/laraplate.php' : $this->core . '/resources/install/config/' . $file;
            $target = $this->basePath . '/config/' . $file;

            if (! is_file($target)) {
                $content = (string) file_get_contents($template);
                $this->published[] = $report->planFile('config/' . $file, '', $file === 'laraplate.php' ? $this->laraplateConfig($report, $content) : $content);
            } elseif ($file === 'modules.php') {
                $this->planModulesConfig($report, $target, $template);
            } elseif ($file === 'laraplate.php') {
                $this->checkExistingPanel($report, $target);
            } else {
                $this->planNeededKeys($report, $file, $target, $template);
            }
        }

        foreach (new DatabaseConnectionNotice($this->config, $this->basePath, $this->core . '/config/database.php')->notices() as $notice) {
            $report->instruct($notice['message'], $notice['snippet']);
        }

        $this->planBootstrapLines($report);
        $this->planDontDiscover($report);
    }

    /**
     * @throws RuntimeException when a file cannot be written
     */
    #[Override]
    public function apply(): void
    {
        foreach ($this->published as $write) {
            $this->writePlanned($write, 'Published');
        }

        if ($this->modulesChange instanceof PlannedWrite) {
            $this->changeAfterYes($this->modulesChange, 'Apply the change above yourself, or run php artisan laraplate:install again in a terminal: without the scan the modules in vendor/getlaraplate are not loaded.');
        }
    }

    /**
     * A value with the keys of every associative array sorted, so that two configurations compare by content.
     */
    private static function normalized(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::normalized(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Core's `config/laraplate.php` with the panel enabled when the user accepts it, and the default panel when
     * the application has no panel of its own, or when the user says so.
     *
     * @throws RuntimeException when the template no longer holds the two flags
     */
    private function laraplateConfig(InstallReport $report, string $template): string
    {
        $enabled = $this->console->confirm('Enable the Laraplate backoffice panel?', true);
        $default = false;

        if ($enabled) {
            $panels = $this->applicationPanels();
            $this->warnSameId($report, $panels, 'admin');
            $default = $panels === [] || $this->console->confirm('The application has its own panel. Make the Laraplate panel the default one?', false);
        }

        $content = preg_replace(
            ["/'enabled' => false,/", "/'default' => false,/"],
            ["'enabled' => " . ($enabled ? 'true' : 'false') . ',', "'default' => " . ($default ? 'true' : 'false') . ','],
            $template,
            1,
            $count,
        );

        if (! is_string($content) || $count !== 2) {
            throw new RuntimeException('Core\'s config/laraplate.php no longer holds the panel flags the install command sets.');
        }

        return $content;
    }

    /**
     * An existing `config/laraplate.php` stays as it is; with its panel enabled, a clash of ids is still reported.
     */
    private function checkExistingPanel(InstallReport $report, string $target): void
    {
        $panel = ConfigFile::read($target)['panel'] ?? null;

        if (is_array($panel) && ($panel['enabled'] ?? false) === true) {
            $this->warnSameId($report, $this->applicationPanels(), is_string($panel['id'] ?? null) ? $panel['id'] : 'admin');
        }
    }

    /**
     * The panel providers of the application: every class under `app/Providers` that extends
     * `Filament\PanelProvider`, with the id it passes to `->id()` as a literal, or null.
     *
     * @return list<array{file: string, id: string|null}>
     */
    private function applicationPanels(): array
    {
        $directory = $this->basePath . '/app/Providers';

        if (! is_dir($directory)) {
            return [];
        }

        $panels = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $code = $this->withoutComments((string) file_get_contents($file->getPathname()));
            $alias = preg_match('/^\s*use\s+\\\\?Filament\\\\PanelProvider(?:\s+as\s+(\w+))?\s*;/mi', $code, $import) === 1 ? ($import[1] ?? 'PanelProvider') : null;
            $extends = preg_match('/\bextends\s+\\\\?Filament\\\\PanelProvider\b/i', $code) === 1
                || ($alias !== null && preg_match('/\bextends\s+' . preg_quote($alias, '/') . '\b/', $code) === 1);

            if ($extends) {
                $panels[] = [
                    'file' => $this->relative($file->getPathname()),
                    'id' => preg_match('/->id\(\s*([\'"])([^\'"]+)\1\s*\)/', $code, $id) === 1 ? $id[2] : null,
                ];
            }
        }

        usort($panels, static fn (array $first, array $second): int => strcmp($first['file'], $second['file']));

        return $panels;
    }

    /**
     * Warn about each application panel that registers the id the Laraplate panel takes: now, before the next
     * question, when interactive; as an instruction in the report otherwise.
     *
     * @param  list<array{file: string, id: string|null}>  $panels
     */
    private function warnSameId(InstallReport $report, array $panels, string $id): void
    {
        foreach ($panels as $panel) {
            if ($panel['id'] !== $id) {
                continue;
            }

            $message = sprintf('%s already registers a panel with the id "%s". Change laraplate.panel.id in config/laraplate.php, or the id of that panel: Filament keeps one panel per id.', $panel['file'], $id);

            if ($this->console->interactive()) {
                $this->console->warn($message);
            } else {
                $report->instruct($message);
            }
        }
    }

    /**
     * Plan the template's items for the keys of an existing `config/modules.php` that differ from it: a key the
     * file has is replaced in place, a key it lacks is added at the end. Nothing else of the file changes.
     */
    private function planModulesConfig(InstallReport $report, string $target, string $template): void
    {
        $before = (string) file_get_contents($target);
        $current = ConfigFile::read($target);
        $wanted = ConfigFile::read($template) ?? [];
        $source = new PhpArraySource($before);
        $templateSource = new PhpArraySource((string) file_get_contents($template));
        $edits = [];
        $added = [];
        $unplaced = [];

        foreach (self::MODULES_KEYS as $key) {
            if (is_array($current) && array_key_exists($key, $current) && self::normalized($current[$key]) === self::normalized($wanted[$key] ?? null)) {
                continue;
            }

            $text = $templateSource->qualifiedItemText([$key]);
            $range = $source->itemRange([$key]);

            if ($text === null || ! is_array($current)) {
                $unplaced[] = $key;
            } elseif ($range !== null) {
                $edits[] = [$range[0], $range[1], $text];
            } elseif (array_key_exists($key, $current)) {
                $unplaced[] = $key;
            } else {
                $added[$key] = $text;
            }
        }

        $end = $added === [] ? null : $source->endOfReturnedArray();

        if ($end !== null) {
            $edits[] = [$end[0], $end[0], ($end[1] ? ',' : '') . "\n\n    " . implode(",\n\n    ", $added) . ','];
        } else {
            $unplaced = [...$unplaced, ...array_keys($added)];
        }

        if ($unplaced !== []) {
            $report->instruct(sprintf(
                'config/modules.php cannot be changed automatically. Laraplate needs these keys as its template sets them: %s. The template is %s.',
                implode(', ', array_values(array_unique($unplaced))),
                $this->relative($template),
            ));
        }

        if ($edits === []) {
            return;
        }

        usort($edits, static fn (array $first, array $second): int => $second[0] <=> $first[0]);
        $after = $before;

        foreach ($edits as [$from, $to, $text]) {
            $after = substr_replace($after, $text, $from, $to - $from);
        }

        $this->modulesChange = $report->planFile('config/modules.php', $before, $after);
    }

    /**
     * For an existing file Laraplate does not edit: the template's keys it lacks or sets otherwise.
     */
    private function planNeededKeys(InstallReport $report, string $file, string $target, string $template): void
    {
        $current = ConfigFile::read($target);
        $needed = [];

        foreach (ConfigFile::read($template) ?? [] as $key => $value) {
            if (! is_array($current) || ! array_key_exists($key, $current) || self::normalized($current[$key]) !== self::normalized($value)) {
                $needed[] = (string) $key;
            }
        }

        if ($needed !== []) {
            $report->instruct(sprintf(
                'config/%s differs from Laraplate\'s template. Laraplate needs these keys as the template sets them: %s. The template is %s.',
                $file,
                implode(', ', $needed),
                $this->relative($template),
            ));
        }
    }

    /**
     * The two `bootstrap/app.php` lines Laraplate relies on that the application lacks. A package cannot add them.
     */
    private function planBootstrapLines(InstallReport $report): void
    {
        $file = $this->basePath . '/bootstrap/app.php';
        $code = is_file($file) ? $this->withoutComments((string) file_get_contents($file)) : '';
        $missing = [];

        if (preg_match('/->throttleWithRedis\(\s*\)/', $code) !== 1) {
            $missing[] = '    $middleware->throttleWithRedis();';
        }

        if (preg_match('/->web\([^;]*[\'"]auth\.session[\'"]/s', $code) !== 1) {
            $missing[] = "    \$middleware->web(append: ['auth.session']);";
        }

        if ($missing !== []) {
            $report->instruct('Add these lines to bootstrap/app.php, inside ->withMiddleware(function (Middleware $middleware): void { ... }): Laraplate counts its rate limits in Redis and signs a session out when its password changes.', $missing);
        }
    }

    /**
     * The packages of Core's `extra.laravel.dont-discover` that the application has installed and does not list in
     * its own. Laravel reads that list from the application's `composer.json` only, and Core registers the providers
     * of these drivers itself, when their database extension is loaded, from its bootstrap provider.
     * {@see \Laraplate\Core\Install\LaraplateBootstrapServiceProvider::registerDatabaseDrivers()}.
     */
    private function planDontDiscover(InstallReport $report): void
    {
        $core = $this->composerJson($this->core . '/composer.json');
        $application = $this->composerJson($this->basePath . '/composer.json');
        $listed = $application['extra']['laravel']['dont-discover'] ?? [];
        $listed = is_array($listed) ? $listed : [];
        $missing = [];

        foreach (is_array($core['extra']['laravel']['dont-discover'] ?? null) ? $core['extra']['laravel']['dont-discover'] : [] as $package) {
            if (is_string($package) && ! in_array($package, $listed, true) && $this->facts->isInstalled($package)) {
                $missing[] = '    "' . $package . '",';
            }
        }

        if ($missing !== []) {
            $report->instruct('Add these packages to "extra.laravel.dont-discover" in composer.json, then run php artisan package:discover: Laraplate registers their providers itself, only when their database extension is loaded, and before the module repository opens the default connection.', $missing);
        }
    }

    /**
     * A `composer.json` decoded, or an empty array when it is missing or invalid.
     *
     * @return array<mixed>
     */
    private function composerJson(string $file): array
    {
        $decoded = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function withoutComments(string $code): string
    {
        $kept = '';

        foreach (PhpToken::tokenize($code) as $token) {
            $kept .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text;
        }

        return $kept;
    }
}
