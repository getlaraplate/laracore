<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\ConfigFile;
use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\PhpArraySource;
use Laraplate\Core\Install\PlannedWrite;
use Laraplate\Core\Install\Steps\Concerns\WritesPlannedFiles;
use Laraplate\Core\Install\UserModelPatcher;
use Laraplate\Core\Models\User as CoreUser;
use Override;
use RuntimeException;

/**
 * Rebases `App\Models\User` on Core's `User` and points `auth.providers.users.model` of a published `config/auth.php`
 * at it. It runs before the configuration step: once the module scan is on, Core refuses to register with a user
 * model that does not extend its own.
 *
 * Each change is shown as a diff and written after a yes, or without asking under `--patch-user`. The installation
 * stops when a change is declined, when the run is not interactive and `--patch-user` is not given, and when the
 * model cannot be patched safely: Laraplate cannot be enabled until the model extends Core's `User`.
 */
final class UserModelStep implements InstallStep
{
    use WritesPlannedFiles;

    /**
     * The model file, relative to the application.
     */
    public const string MODEL = 'app/Models/User.php';

    /**
     * The class the auth provider must name.
     */
    public const string APPLICATION_USER = 'App\Models\User';

    /**
     * What replaces the `model` item of a published `config/auth.php` that names another class.
     */
    public const string AUTH_MODEL_ITEM = "'model' => \\App\\Models\\User::class";

    /**
     * @var list<PlannedWrite>
     */
    private array $writes = [];

    /**
     * @var list<string>
     */
    private array $overlaps = [];

    /**
     * Why the installation cannot go on, with the lines to change by hand, or null.
     *
     * @var array{message: string, snippet: list<string>}|null
     */
    private ?array $blocked = null;

    public function __construct(
        private readonly InstallConsole $console,
        private readonly string $basePath,
        private readonly UserModelPatcher $patcher,
        private readonly bool $patchUser,
    ) {}

    #[Override]
    public function plan(InstallReport $report): void
    {
        $this->writes = [];
        $this->overlaps = [];
        $this->blocked = null;

        $this->planModel($report);
        $this->planAuthConfig($report);

        if ($this->overlaps !== []) {
            $report->describe($this->overlapsMessage());
        }

        if ($this->blocked !== null) {
            $report->instruct($this->blocked['message'], $this->blocked['snippet']);
        }
    }

    /**
     * @throws RuntimeException when a change is declined or cannot be applied: the installation stops
     */
    #[Override]
    public function apply(): void
    {
        if ($this->blocked !== null) {
            $this->console->lines($this->blocked['snippet']);

            throw new RuntimeException($this->blocked['message']);
        }

        if ($this->writes === []) {
            return;
        }

        if ($this->overlaps !== []) {
            $this->console->warn($this->overlapsMessage());
        }

        if (! $this->patchUser && ! $this->console->interactive()) {
            foreach ($this->writes as $write) {
                $this->console->lines(explode("\n", mb_rtrim($write->diff, "\n")));
            }

            throw new RuntimeException(sprintf(
                '%s was not changed: the run is not interactive. Run php artisan laraplate:install --patch-user to apply the change above, or apply it yourself, then run the command again.',
                implode(' and ', array_map(static fn (PlannedWrite $write): string => $write->path, $this->writes)),
            ));
        }

        foreach ($this->writes as $write) {
            $this->console->lines(explode("\n", mb_rtrim($write->diff, "\n")));

            if (! $this->patchUser && ! $this->console->confirm(sprintf('Apply this change to %s?', $write->path), true)) {
                throw new RuntimeException(sprintf(
                    '%s was not changed. Laraplate cannot be enabled until %s extends %s and the auth provider uses it: apply the change above, then run php artisan laraplate:install again.',
                    $write->path,
                    self::APPLICATION_USER,
                    CoreUser::class,
                ));
            }

            $this->writePlanned($write, 'Changed');
        }
    }

    /**
     * The lines of a model that extends Core's `User`.
     *
     * @return list<string>
     */
    private static function modelSnippet(): array
    {
        return [
            'use ' . CoreUser::class . ' as ' . UserModelPatcher::ALIAS . ';',
            '',
            'class User extends ' . UserModelPatcher::ALIAS,
        ];
    }

    private function planModel(InstallReport $report): void
    {
        $file = $this->basePath . '/' . self::MODEL;

        if (! is_file($file)) {
            $this->blocked = [
                'message' => sprintf('%s does not exist. Create %s extending %s, then run php artisan laraplate:install again.', self::MODEL, self::APPLICATION_USER, CoreUser::class),
                'snippet' => self::modelSnippet(),
            ];

            return;
        }

        $source = (string) file_get_contents($file);
        $patch = $this->patcher->patch($source);

        if (! $patch->safe) {
            $this->blocked = [
                'message' => sprintf(
                    '%s cannot be patched safely: %s. Make %s extend %s yourself, as below, then run php artisan laraplate:install again.',
                    self::MODEL,
                    $patch->refusal ?? 'unknown reason',
                    self::APPLICATION_USER,
                    CoreUser::class,
                ),
                'snippet' => self::modelSnippet(),
            ];

            return;
        }

        if ($patch->patched !== null) {
            $this->overlaps = $patch->overlaps;
            $this->writes[] = $report->planFile(self::MODEL, $source, $patch->patched);
        }
    }

    /**
     * A published `config/auth.php` that points the users provider at another class gets `App\Models\User`.
     * Nothing else of the file changes: Core's configuration adds its guards to the application's.
     */
    private function planAuthConfig(InstallReport $report): void
    {
        $file = $this->basePath . '/config/auth.php';
        $providers = ConfigFile::read($file)['providers'] ?? null;
        $users = is_array($providers) ? $providers['users'] ?? null : null;

        if (! is_array($users) || ! array_key_exists('model', $users)
            || (is_string($users['model']) && strcasecmp(mb_ltrim($users['model'], '\\'), self::APPLICATION_USER) === 0)) {
            return;
        }

        $before = (string) file_get_contents($file);
        $range = new PhpArraySource($before)->itemRange(['providers', 'users', 'model']);

        if ($range === null) {
            $this->blocked ??= [
                'message' => sprintf('config/auth.php points auth.providers.users.model at %s and cannot be changed automatically. Point it at %s, then run php artisan laraplate:install again.', is_string($users['model']) ? $users['model'] : 'something else', self::APPLICATION_USER),
                'snippet' => [self::AUTH_MODEL_ITEM . ','],
            ];

            return;
        }

        $this->writes[] = $report->planFile('config/auth.php', $before, substr_replace($before, self::AUTH_MODEL_ITEM, $range[0], $range[1] - $range[0]));
    }

    private function overlapsMessage(): string
    {
        return sprintf(
            '%s defines %s, which Core\'s User defines too: the model\'s own replaces Core\'s. Merge Core\'s values into each of them, for example return [...parent::casts(), ...] in casts(), or Core\'s casts, fillable and hidden attributes are lost.',
            self::APPLICATION_USER,
            implode(', ', $this->overlaps),
        );
    }
}
