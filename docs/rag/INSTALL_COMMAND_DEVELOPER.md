---
module: core
audience: developer
---
# The install command: bootstrap provider, steps and contracts

`php artisan laraplate:install` sets Laraplate up in a Laravel 13 application that required `getlaraplate/laracore`.
This page says how it is built: the provider that carries it, the order of its steps, the contracts its tests fake,
and the CI job that installs the modules into `vendor/`. The operator guide is
`Modules/Core/docs/INSTALLING_LARAPLATE.md`.

The code lives in `Modules/Core/app/Install/`, outside `app/Console`, which Core scans for commands. The two
commands are therefore registered once, by the bootstrap provider, also before Core itself is loaded.

## The bootstrap provider

`Laraplate\Core\Install\LaraplateBootstrapServiceProvider` is the only entry of Core's `extra.laravel.providers`,
so it is the only provider Composer discovers for Core. `CoreServiceProvider` is still registered through the
`providers` list of `module.json`, once the module scan finds Core. Core is never registered twice.

`register()`:

- binds the three seams: `PlatformFacts` to `RuntimePlatformFacts`, `ProcessRunner` to `SymfonyProcessRunner`,
  `ModuleDependencies` to `ComposerModuleDependencies`;
- registers `RedisServiceProvider`, `CacheServiceProvider`, `FilesystemServiceProvider` and
  `TranslationServiceProvider`, in that order;
- calls `registerDatabaseDrivers()`.

`boot()` registers `laraplate:install` and `laraplate:queues`. In the console, while `CoreServiceProvider` is not
loaded, it writes `LaraplateBootstrapServiceProvider::NOTICE` to stderr, so `artisan list --format=json` and
`package:discover` keep a clean stdout. Tests redirect the stream with the `NOTICE_STREAM_BINDING` binding.

### Why the early providers (Task 1, outcome B)

`ProviderRepository::load()` registers every eager provider before it adds the deferred services, so `cache`,
`redis` and `translator` do not exist yet while providers register. `Nwidart\Modules\LaravelModulesServiceProvider`
builds the activator in its `register()`. `ModuleDatabaseActivator` reads the statuses through `Cache::store()` in
its constructor, and `ModuleMultiActivator` reaches the cache through `checkModulesTable()`. Without the early
providers the `database` activator fails with `Target class [cache] does not exist`, and the `multi` activator
silently falls back to the file. `redis` must be early too when the cache store is Redis.

A discovered provider registers before `nwidart/laravel-modules` only because Composer writes
`vendor/composer/installed.json` sorted by package name and `PackageManifest` keeps that order:
`getlaraplate/laracore` sorts before `nwidart/laravel-modules`. Nothing else guarantees it.

The development host cannot discover the provider: its modules are submodules under `Modules/`, and the host
`replace`s the eight packages, so no `getlaraplate/*` package is in `vendor/`. The host lists the provider in
`bootstrap/providers.php` for its commands, which registers after every package provider, and keeps its own
`beforeBootstrapping(RegisterProviders::class, ...)` hook in `bootstrap/app.php`. The hook registers the same four
providers and calls `registerDatabaseDrivers()`. `Modules/Core/tests/Feature/Bootstrap/EarlyProvidersTest.php` pins
the order in the host.

### Database drivers

`registerDatabaseDrivers(Application $app, bool $afterCoreConfiguration = false)` registers:

- `Oci8ServiceProvider` and `Oci8ValidationServiceProvider` when `oci8` is loaded and `yajra/laravel-oci8` is
  installed;
- `DB2ServiceProvider` when `pdo_odbc` is loaded and `easi-power/laravel-db2` is installed.

Both packages are in Core's `suggest` and in its `extra.laravel.dont-discover`. Laravel merges the `dont-discover`
list of the root `composer.json` and of every installed package, so Core's list applies in a consumer. The host
lists both packages itself, because Core is replaced there and its list is never read.

They register early because the activator opens the default connection while the module repository registers. A
Db2 or Oracle default connection needs its driver before that. `CoreServiceProvider::registerDatabaseDrivers()`
calls the same method with `$afterCoreConfiguration` true once Core's `config/database.php` is merged, so the Db2
provider registers again and extends the connections only Core declares.

Registered early, `Oci8ValidationServiceProvider` no longer replaces Illuminate's deferred
`ValidationServiceProvider`, which rebinds `validation.presence` the first time `validator` is resolved. A container
extender on `validation.presence` keeps `Oci8DatabasePresenceVerifier` in place of `DatabasePresenceVerifier`.
Tests replace `extension_loaded()` with a `Closure(string): bool` bound to `EXTENSION_CHECK_BINDING`.

## The command

`Laraplate\Core\Install\Console\InstallCommand` extends `Laraplate\Core\Overrides\Command`. Options: `--modules=`,
`--pretend`, `--migrate`, `--patch-user` and the internal `--continue`.

1. **Preflight.** `InstallPreflight::check()` returns the reasons the application is refused: PHP below
   `MINIMUM_PHP` (8.5.0), a Laravel major other than `LARAVEL_MAJOR` (13), a missing extension of `EXTENSIONS`, a
   starter kit of `STARTER_KITS` installed, and the `users` table. `isIdentityKey()` accepts the column
   `$table->id()` creates on each driver. A missing table needs a migration in `database/migrations` whose file name
   holds `create_users_table` or whose body calls `Schema::create('users'`. An unreachable database is a reason,
   not an exception.
2. **Module choice.** `ModuleCatalog::optional()` reads the `getlaraplate/*` entries of Core's own `suggest`: the
   prompt has no other source. `resolve()` takes `cms` or `getlaraplate/laracms`. The command walks
   `ModuleDependencies::requires()` breadth-first from each chosen module and announces each module it adds, with
   the chosen modules that pulled it in.
3. **`composer require`.** Only the packages `PlatformFacts::isInstalled()` denies. After it the process holds a
   stale autoloader, so the command runs `php artisan laraplate:install --continue --modules=<resolved list>` as a
   child, forwarding `--migrate` and `--patch-user`. The child gets the terminal when the run is interactive and
   `PlatformFacts::ttySupported()` is true. Otherwise it gets `--no-interaction`, and an interactive parent first
   warns that the steps will print instead of ask. When every package is installed, the steps run in the same
   process.
4. **Steps.** Each step's `plan()` runs, then, unless `--pretend`, its `apply()`, and the instructions the step
   recorded are printed after it. Under `--pretend` the whole report is printed at the end.

### The steps, in order

| Step | Does |
|---|---|
| `UserModelStep` | Rebases `app/Models/User.php` on Core's `User` and points a published `auth.providers.users.model` at `App\Models\User`. First: once the scan is on, `CoreServiceProvider` refuses a user model that does not extend Core's. |
| `ApplicationRoutesStep` | Lists the routes with `route:list --json` in a child process, before Laraplate's exist. |
| `ConfigurationStep` | Publishes the missing `config/{modules,filament-modules,horizon,laraplate}.php`; changes the `MODULES_KEYS` of an existing `config/modules.php` after a yes; prints the keys an existing `horizon.php` or `filament-modules.php` lacks, the `DatabaseConnectionNotice` entries and the missing `bootstrap/app.php` lines. |
| `ModuleStatusesStep` | Sets Core and the chosen modules to true in the statuses file of the file activator, keeping every other entry, with names read from each package's `module.json`. Creates `Modules/`. |
| `ComposerScriptsStep` | Appends `ComposerScriptsStep::SCRIPTS` to `composer.json` after a yes, in place in the text, or rewrites the file whole with `REWRITE_NOTICE`. |
| `ClearCachesStep` | Deletes `bootstrap/cache/modules.php` and runs `config:clear` in a child process. |
| `RouteConflictsStep` | Lists the routes again and reports the application routes now served by a Laraplate action, or sharing a name with one. |
| `MigrateStep` | Shows `UsernameBackfill::plan()` and runs `migrate --force` in a child process, after a yes or under `--migrate`. |

The order of the writes is safe for a crash: `composer require`, then the user model, then configuration and scan,
then migrations. Each step reads what is done already, so a rerun completes an interrupted one and a second run
changes nothing.

Not built: a `BootstrapAppStep` that patches `bootstrap/app.php`. Under outcome B the provider gives the ordering
the early hook gave, and the two lines left to the application are printed. No keys are printed for an existing
`config/laraplate.php`: the configuration merge fills what it lacks.

### Contracts

```php
interface InstallStep
{
    public function plan(InstallReport $report): void;

    public function apply(): void;
}

interface PlatformFacts
{
    public function phpVersion(): string;
    public function laravelVersion(): string;
    public function loadedExtensions(): array;      // list<string>
    public function isInstalled(string $package): bool;
    public function ttySupported(): bool;
}

interface ProcessRunner
{
    public function run(array $command, string $cwd, ?Closure $onOutput = null, bool $tty = false): ProcessResult;
}

interface ModuleDependencies
{
    public function requires(string $package): array; // the getlaraplate/* packages it requires directly
}
```

- `plan()` never writes. It may ask the questions that shape the plan. It records planned writes with
  `InstallReport::planFile()` (a unified diff with three lines of context per hunk, and the new content), other
  actions with `describe()`, printed only under `--pretend`, and what the user must do with `instruct()`, printed on
  every run.
- `apply()` writes a new file at once and an existing one only after a shown diff and a yes. Without interaction it
  prints the diff and what to do instead. A `RuntimeException` stops the command with a non-zero status.
- `InstallConsole` wraps the output and answers every `confirm()` with its default when the run is not interactive
  or pretends.
- `ProcessRunner::run()` streams each chunk to `$onOutput` as it arrives, so `composer require` shows progress. With
  `$tty` the child owns the terminal and its output bypasses `$onOutput`. `ProcessResult` holds `exitCode`,
  `output` and `errorOutput`.
- `ComposerModuleDependencies` reads the package's own `composer.json` through `LocalPackages` when it is on disk,
  in Composer's install path or under `Modules/` in the host, and otherwise runs
  `composer show --all --format=json <package>`.

### The user model patcher

`UserModelPatcher::patch(string $source): UserModelPatch` works on the `nikic/php-parser` AST and prints with the
format-preserving printer. `UserModelPatch` carries `?string $patched` (null when the model already extends Core's
`User` or is refused), `list<string> $overlaps`, `bool $safe`, the `merged` members and the `refusal` reason.

- The parent becomes Core's `User`, imported as `CoreUser`. Traits Core's `User` already uses are dropped, because
  using them again would redeclare methods Core overrides with other signatures. An import left unused is removed.
- `UserModelMerger` merges `$fillable` and `$hidden` lists into `#[Fillable]` and `#[Hidden]` attributes, and a
  `$casts` property or a `casts()` whose body is one `return [...]` into a `casts()` that returns
  `[...parent::casts(), ...]`.
- Any other member Core's `User` defines is an overlap: the model's replaces Core's. Under `--patch-user` an overlap
  makes the change need an interactive yes, and a run without interaction refuses with a non-zero status.
- Refused: a source that does not parse; not exactly one named class; a parent other than Laravel's or Core's
  `User`; `CoreUser` already taken; a renamed or preferred Core trait; a kept trait that cannot be loaded; a member
  that could not override Core's (final, static where Core's is not, less visible, a type removed or changed, fewer
  parameters or more required ones).

`Laraplate\Core\Models\User::newFactory()` serves a subclass's own factory: its `#[UseFactory]` attribute, then the
class `Factory::resolveFactoryName()` gives when it exists, `Database\Factories\UserFactory` for
`App\Models\User`, then Core's `UserFactory` building the subclass. A subclass's `protected static $factory`
property is not read.

### Usernames

`Laraplate\Core\Database\UsernameBackfill`:

- `complete(string $table, int $chunk = 500): int` is the step Core's `2024_03_30_150000_integrate_users_table`
  takes. An empty table without the column gets it required and unique at once. Otherwise the column is added
  nullable, filled, made `NOT NULL` (not on Db2, which cannot change a column) and given `{table}_username_UN` when
  absent. Each part checks what is done, so a rerun completes an interrupted run.
- `plan(string $table): array{rows: int, suffixed: int}` counts without writing, also before the column exists.
- `run(string $table, int $chunk = 500): int` fills the null usernames by ascending id, soft-deleted rows included.
- `candidate(?string $name, int $id, Closure $isTaken): string` and `baseOf(?string $name): ?string` hold the rule:
  the slug of the name, `user-{id}` for a null, empty or `@` name, `-{id}` appended while the lowercase result is
  taken.

`UserObserver::saving()` gives a new user without a username the slug of its name when it is free, else a
`pending-<uuid>` placeholder. It runs on `saving`, not `creating`, because `HasValidations` validates the required
username in its own `creating` listener, which runs before any observer. `replacePendingUsername()`, called from a
`created` listener the model registers before its traits boot, replaces the placeholder with `candidate()` once
the id is known, so the creation version and later listeners never see the placeholder. The observer's taken check
is a case-insensitive `whereLike`, whose result depends on the column collation.

## Known behaviours

- `ModuleDatabaseActivator::checkModulesTable()` catches every `Throwable`, logs
  `Error checking modules db activator: ...` and returns false. A database or Redis outage at boot therefore makes
  the `multi` activator fall back to `modules_statuses.json` without failing.
- The configuration merge (`Laraplate\Core\Overrides\ServiceProvider::mergeConfigFrom()`) reads the application's
  value from its own `config/<key>.php`. Values set with `config([...])` in a provider's `register()`, nested
  configuration directories such as `config/elastic/client.php`, and functions called without a guard in an
  application config file are not seen as the application's.
- A non-interactive run that cannot change an existing `config/modules.php` exits 0 with the scan still off. Its
  output says what to apply.
- The `throttleWithRedis()` line the command prints has no `runningUnitTests()` guard. The host adds one.

## Testing

- `Modules/Core/tests/Support/InstallSandbox.php` builds a temporary application, with `composer.json`,
  `app/Models/User.php`, `config/` and `database/migrations/`, and points the base path at it.
- `Modules/Core/tests/Stubs/Install/` holds `FakePlatformFacts`, `FakeProcessRunner`, `FakeModuleDependencies` and
  the model sources of the patcher tests under `users/`.
- `Modules/Core/tests/Feature/Install/`: `BootstrapProviderTest`, `PreflightTest`, `ModuleChoiceTest`,
  `ConfigurationStepTest`, `UserModelPatcherTest` and `InstallCommandTest`.
- `Modules/Core/tests/Feature/Bootstrap/`: `EarlyProvidersTest`, `DatabaseDriversTest`. The host's early hook has
  its own `tests/Feature/Bootstrap/DatabaseDriversHookTest.php`.
- `UsernameBackfillTest` is in the `engines` group.

### The fresh application in CI

- `scripts/fresh-app/build.sh <target-dir> [--own-user]` in the host runs `composer create-project
  laravel/laravel:^13`, adds a path repository per `Modules/*` with `"symlink": false`, so the modules are copied
  into `vendor/getlaraplate/`, allows `php-http/discovery` and denies `wikimedia/composer-merge-plugin`, requires the
  eight packages at `@dev` and runs `laraplate:install --no-interaction --modules=ai,cms,crm,erp,mes,sao,shop
  --migrate --patch-user`. `--own-user` first gives the user model a cast of its own, publishes `config/auth.php`
  and inserts two users with the same name.
- `scripts/fresh-app/checks.php <target-dir> [--all] [--own-user] [--panel-disabled]` boots the application and
  checks the module statuses, `models()`, the routes, the panel plugins and resources, `module:seed Core`,
  `laravel-swagger:generate` writing into the application and not under `vendor/`, and that
  `vendor/getlaraplate/laracore` is a real directory. Run against the host, only the vendor-layout checks fail.
- `.github/workflows/fresh-app.yml` runs both scenarios on PHP 8.5 with sqlite, and the panel-disabled check.
- `.github/workflows/laravel.yml` runs the host suite and an `engines` matrix that runs the `engines` group on MySQL
  and PostgreSQL. `db2-luw.yml` runs the `db2` group.

## FAQ prompts for RAG

- Why does Core register the Redis, Cache, Filesystem and Translation providers itself?
- Why is `LaraplateBootstrapServiceProvider` listed in the host's `bootstrap/providers.php`?
- In what order does `laraplate:install` run its steps, and why is the user model first?
- How do I add a step to the install command?
- How do the install tests fake Composer and child processes?
- Why does the `--continue` child run without interaction?
- When does the user model patcher refuse a model?
- Which factory does `User::factory()` use for an application's `User`?
- Why is a new user's username set on `saving`?
- Why did a database outage at boot leave the modules enabled from `modules_statuses.json`?
