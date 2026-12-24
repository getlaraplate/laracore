<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Illuminate\Support\Env;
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
 * The model's `fillable`, `hidden` and `casts` that Core's `User` also defines are merged with Core's inside the change,
 * so the shown diff is the whole of it. Each change is shown as a diff and written after a yes, or without asking
 * under `--patch-user`. A model that overrides something else of Core's `User` is listed with a warning, and its
 * change needs a yes in an interactive run even under `--patch-user`. A model that already extends Core's `User` is
 * not changed; each member it shares with Core's `User` is reported as an instruction, with what Core loses by it.
 * The installation stops when a change is declined, when the run is not interactive and a change needs a yes, and
 * when the model cannot be patched safely: Laraplate cannot be enabled until the model extends Core's `User`.
 *
 * A published `config/auth.php` gets `env('AUTH_MODEL', \App\Models\User::class)`, as Laravel's own file has it.
 * The installation stops when the environment sets `AUTH_MODEL` to another class, which no change of the file fixes.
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
    public const string AUTH_MODEL_ITEM = "'model' => env('AUTH_MODEL', \\App\\Models\\User::class)";

    /**
     * The environment variable Laravel's `config/auth.php` reads the users provider model from.
     */
    public const string AUTH_MODEL_VARIABLE = 'AUTH_MODEL';

    /**
     * @var list<PlannedWrite>
     */
    private array $writes = [];

    /**
     * @var list<string>
     */
    private array $overlaps = [];

    /**
     * @var list<string>
     */
    private array $merged = [];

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
        $this->merged = [];
        $this->blocked = null;

        $this->planModel($report);
        $this->planAuthConfig($report);

        if ($this->merged !== []) {
            $report->describe(sprintf(
                'The change merges the %s of %s with those of Core\'s User, which the model would otherwise replace.',
                implode(', ', $this->merged),
                self::APPLICATION_USER,
            ));
        }

        if ($this->overlaps !== []) {
            $report->describe($this->overlapsMessage($this->overlaps, true));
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
            $this->console->warn($this->overlapsMessage($this->overlaps, true));
        }

        if (! $this->console->interactive() && (! $this->patchUser || $this->overlaps !== [])) {
            foreach ($this->writes as $write) {
                $this->console->lines(explode("\n", mb_rtrim($write->diff, "\n")));
            }

            throw new RuntimeException($this->patchUser
                ? sprintf(
                    '%s was not changed: %s overrides %s of Core\'s User, which the change cannot merge, so it needs a yes in an interactive run. Run php artisan laraplate:install interactively, or apply the change above yourself, then run the command again.',
                    implode(' and ', array_map(static fn (PlannedWrite $write): string => $write->path, $this->writes)),
                    self::APPLICATION_USER,
                    implode(', ', $this->overlaps),
                )
                : sprintf(
                    '%s was not changed: the run is not interactive. Run php artisan laraplate:install --patch-user to apply the change above, or apply it yourself, then run the command again.',
                    implode(' and ', array_map(static fn (PlannedWrite $write): string => $write->path, $this->writes)),
                ));
        }

        foreach ($this->writes as $write) {
            $this->console->lines(explode("\n", mb_rtrim($write->diff, "\n")));
            $ask = ! $this->patchUser || ($write->path === self::MODEL && $this->overlaps !== []);

            if ($ask && ! $this->console->confirm(sprintf('Apply this change to %s?', $write->path), true)) {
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

    /**
     * Whether a configured model names the application's `User`.
     */
    private static function isApplicationUser(string $model): bool
    {
        return strcasecmp(mb_ltrim($model, '\\'), self::APPLICATION_USER) === 0;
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

        if ($patch->patched === null) {
            if ($patch->overlaps !== []) {
                $report->instruct($this->overlapsMessage($patch->overlaps, false));
            }

            return;
        }

        $this->overlaps = $patch->overlaps;
        $this->merged = $patch->merged;
        $this->writes[] = $report->planFile(self::MODEL, $source, $patch->patched);
    }

    /**
     * A published `config/auth.php` that points the users provider at another class gets `App\Models\User`, still
     * read through `AUTH_MODEL`. Nothing else of the file changes: Core's configuration adds its guards to the
     * application's. Without a published file, Laravel's and Core's own `config/auth.php` read `AUTH_MODEL`, so the
     * installation stops when the environment sets it to another class.
     */
    private function planAuthConfig(InstallReport $report): void
    {
        $file = $this->basePath . '/config/auth.php';

        if (! is_file($file)) {
            $this->blockOnAuthModelVariable('the config/auth.php of Laravel and Core, which the application has not published,');

            return;
        }

        $providers = ConfigFile::read($file)['providers'] ?? null;
        $users = is_array($providers) ? $providers['users'] ?? null : null;

        if (! is_array($users) || ! array_key_exists('model', $users) || (is_string($users['model']) && self::isApplicationUser($users['model']))) {
            return;
        }

        if ($this->blockOnAuthModelVariable('config/auth.php')) {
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

    /**
     * Stops the installation when the environment sets `AUTH_MODEL` to a class other than `App\Models\User`, which
     * the named configuration reads: no change of a file overrides it. Returns whether it stopped.
     */
    private function blockOnAuthModelVariable(string $readBy): bool
    {
        $variable = Env::get(self::AUTH_MODEL_VARIABLE);

        if (! is_string($variable) || $variable === '' || self::isApplicationUser($variable)) {
            return false;
        }

        $this->blocked ??= [
            'message' => sprintf(
                'The environment sets %s to %s, which %s reads for auth.providers.users.model. Set it to %s, or remove it, then run php artisan laraplate:install again.',
                self::AUTH_MODEL_VARIABLE,
                $variable,
                $readBy,
                self::APPLICATION_USER,
            ),
            'snippet' => [self::AUTH_MODEL_VARIABLE . '=' . self::APPLICATION_USER],
        ];

        return true;
    }

    /**
     * What the model's own members cost Core's `User`: before the change, which cannot merge them, or in a model that
     * already extends Core's `User`.
     *
     * @param  list<string>  $overlaps
     */
    private function overlapsMessage(array $overlaps, bool $patching): string
    {
        $consequences = [];

        if (array_intersect(['fillable', 'guarded'], $overlaps) !== []) {
            $consequences[] = 'Its fillable or guarded list decides what is mass-assignable instead of Core\'s fillable columns, which Core\'s own code fills.';
        }

        if (in_array('hidden', $overlaps, true)) {
            $consequences[] = 'Its hidden list replaces Core\'s: the two-factor secret and the social tokens are serialised unless it hides them too.';
        }

        if (in_array('casts', $overlaps, true)) {
            $consequences[] = 'Its casts replace Core\'s unless they start from parent::casts(): the encrypted casts of the social tokens are lost otherwise.';
        }

        return sprintf(
            $patching
                ? '%s overrides %s of Core\'s User, which the change cannot merge: the model\'s own replaces Core\'s.%s Check that each still does what Core\'s does, for example by calling the parent, before you apply the change.'
                : '%s overrides %s of Core\'s User: the model\'s own replaces Core\'s.%s Check that each still does what Core\'s does, for example by calling the parent.',
            self::APPLICATION_USER,
            implode(', ', $overlaps),
            $consequences === [] ? '' : ' ' . implode(' ', $consequences),
        );
    }
}
