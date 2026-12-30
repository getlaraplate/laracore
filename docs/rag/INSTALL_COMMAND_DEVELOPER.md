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
`getlaraplate/laracore` sorts before `nwidart/laravel-modules`. Nothing else guarantees it. So `register()` checks
the order it finds: in the console, when a `LaravelModulesServiceProvider` is registered already and Redis or the
cache is missing or came after it (read from `getProviders(ServiceProvider::class)`), it writes `LATE_NOTICE` to
stderr through the same stream as `NOTICE`. The host's order and the discovery order print nothing.
`BootstrapProviderTest` covers four orders, with the inert stub `Tests\Stubs\Install\InertModulesServiceProvider`.

When the check of the `modules` table fails anyway, on a database or Redis error, `checkModulesTable()` returns
false and the `multi` activator reads the statuses file: the boot goes on. `reportFallback()` reports it once per
application, through a container binding: a `Log::warning` that names the error class and its message, context
`['error' => class]`, and the event `Laraplate\Core\Events\ModuleActivatorFellBack` (`exceptionClass`,
`message`). The event is dispatched from `$app->booted()`, since the check runs while providers register, before
any listener exists. A listener that throws is logged by its exception class only, and the boot goes on.
`withoutCredentials()` masks the message: every password under `database.connections` and `database.redis`, at
any depth and longest first; every DSN pair whose key ends in `password` or `pwd`, braced, quoted and unclosed
values whole; and the user information of every URL, up to the last `@` before another URL, which can over-mask,
never under-mask. Usernames stay. `Modules/Core/tests/Feature/Helpers/ModuleActivatorFallbackTest.php` uses a
refused MySQL connection.

The development host cannot discover the provider: its modules are submodules under `Modules/`, and the host
`replace`s the eight packages, so no `getlaraplate/*` package is in `vendor/`. The host lists the provider in
`bootstrap/providers.php` for its commands, which registers after every package provider, and keeps its own
`beforeBootstrapping(RegisterProviders::class, ...)` hook in `bootstrap/app.php`. The hook registers the same four
providers and calls `registerDatabaseDrivers()`. `Modules/Core/tests/Feature/Bootstrap/EarlyProvidersTest.php` pins
the order in the host.

### Database drivers

`registerDatabaseDrivers(Application $app)` registers:

- `Oci8ServiceProvider` and `Oci8ValidationServiceProvider` when `oci8` is loaded and `yajra/laravel-oci8` is
  installed;
- `DB2ServiceProvider` when `pdo_odbc` is loaded and `easi-power/laravel-db2` is installed.

Both packages are in Core's `suggest` and in its `extra.laravel.dont-discover`. Laravel merges the `dont-discover`
list of the root `composer.json` and of every installed package, so Core's list applies in a consumer. The host
lists both packages itself, because Core is replaced there and its list is never read.

They register early because the activator opens the default connection while the module repository registers. A
Db2 or Oracle default connection needs its driver before that. `CoreServiceProvider::registerDatabaseDrivers()`
calls the same method from Core's own registration, for an application where neither early path ran; elsewhere each
provider is registered already and Laravel does not register it again. The Db2 provider resolves its connections by
driver, so the connections only Core's `config/database.php` declares need no second registration.

Registered early, `Oci8ValidationServiceProvider` no longer replaces Illuminate's deferred
`ValidationServiceProvider`, which rebinds `validation.presence` the first time `validator` is resolved. A container
extender on `validation.presence` keeps `Oci8DatabasePresenceVerifier` in place of `DatabasePresenceVerifier`.
Tests replace `extension_loaded()` with a `Closure(string): bool` bound to `EXTENSION_CHECK_BINDING`.

## The command

`Laraplate\Core\Install\Console\InstallCommand` extends `Laraplate\Core\Overrides\Command`. Options: `--modules=`,
`--pretend`, `--migrate`, `--patch-user` and the internal `--continue`.

1. **Preflight.** `InstallPreflight::check()` returns the reasons the application is refused: PHP below
   `MINIMUM_PHP` (8.5.0), a Laravel major other than `LARAVEL_MAJOR` (13), a missing extension of `EXTENSIONS`, a
   starter kit of `STARTER_KITS` installed, and the `users` table, which needs an `id` and a `name` column (the
   username backfill selects `name`), and no `username` value that several rows share while `users_username_UN`
   is missing (`sharedUsernames()`, a `group by` with `having count(*) > 1` in the database, so the collation decides;
   a query error counts as none and the migration reports it). `maskedDriverMessage()` masks the connection's host,
   database, user and password in a driver message; `InstallCommand::failWith()` uses it too. `isIdentityKey(array $column, string $driver,
   bool $sequence = false)` accepts the column `$table->id()` creates on each driver. On pgsql an `int8` key needs
   auto-increment or a sequence, which `select pg_get_serial_sequence(?, 'id')` names for `bigserial` and identity
   columns; on Oracle the key sequence yajra/laravel-oci8 creates decides. A missing table needs a migration in the
   application's database path (`$app->databasePath('migrations')`, passed as `$migrationsPath`) whose file name
   holds `create_users_table` or whose body calls `Schema::create('users'`, also through `Schema::connection(...)`
   with one level of nested call. Only a `QueryException`, a `PDOException` or a `LostConnectionException` makes
   an unreachable database a reason, not an exception; the reason carries the driver message on one line, with the
   host, database, username, password and url of the connection replaced by `***` where they stand alone. Any other
   error surfaces. `UsersTableColumns::conflicts()` adds a reason for each existing `users` column that Core adds
   with an incompatible type family (`UsersTableColumns::COLUMNS`); on Oracle `date` counts as datetime and
   `char(1)` as boolean.
2. **Module choice.** `ModuleCatalog::optional()` reads the `getlaraplate/*` entries of Core's own `suggest`: the
   prompt has no other source, and memoises it. `resolve()` takes `cms` or `getlaraplate/laracms`. The command walks
   `ModuleDependencies::requires()` breadth-first from each chosen module and announces each module it adds, with
   the chosen modules that pulled it in and the chain (`required by A through B`). The walk does not go through a
   module that was chosen itself. Each newly seen requirement goes through `ModuleCatalog::resolve()`: a
   `getlaraplate/*` requirement that is not a module of the catalog throws `InvalidArgumentException` before any
   `composer require`.
3. **`composer require`.** Only the packages `PlatformFacts::isInstalled()` denies. After it the process holds a
   stale autoloader, so the command runs `php artisan laraplate:install --continue --modules=<resolved list>` as a
   child, forwarding `--migrate` and `--patch-user`. The child gets the terminal when the run is interactive and
   `PlatformFacts::ttySupported()` is true. Otherwise it gets `--no-interaction`, and an interactive parent first
   warns that the steps will print instead of ask. When every package is installed, the steps run in the same
   process. A failed `composer require` prints only `composer require failed with exit code N. Its output is
   above.`: both streams were already streamed.
4. **Steps.** Each step's `plan()` runs, then, unless `--pretend`, its `apply()`, and the instructions the step
   recorded are printed after it. Under `--pretend` the whole report is printed at the end.

A `RuntimeException`, a `JsonException` or an `ErrorException` (every PHP warning Laravel raises, a programming error
included) stops the run with its message on one line and exit 1. With `-v` the file and line it was raised at
follow; the trace is never printed, since its arguments can hold the content of a file the run writes.

### The steps, in order

| Step | Does |
|---|---|
| `UserModelStep` | Rebases `app/Models/User.php` on Core's `User` and points a published `auth.providers.users.model` at `App\Models\User`, written as `env('AUTH_MODEL', \App\Models\User::class)`; stops when the environment sets `AUTH_MODEL` to another class, a published `config/auth.php` or not. For a model already on Core's `User` it records an instruction per shared member, on every run. First: once the scan is on, `CoreServiceProvider` refuses a user model that does not extend Core's. |
| `ApplicationRoutesStep` | Lists the routes with `route:list --json` in a child process, before Laraplate's exist. The child gets `APP_ROUTES_CACHE` pointed at `NO_ROUTES_CACHE`, a file that never exists, so it reads the route files and every closure keeps its path. |
| `ConfigurationStep` | Publishes the missing `config/{modules,filament-modules,horizon,laraplate}.php`; changes the `MODULES_KEYS` of an existing `config/modules.php` after a yes, and throws when a change that turns the `scan` on is not applied, or when the `scan` item cannot be placed (a returned variable, a spread), naming the template; prints the keys an existing `horizon.php` or `filament-modules.php` lacks, the `DatabaseConnectionNotice` and `ApplicationConfigNotice` entries and the missing `bootstrap/app.php` lines. |
| `ModuleStatusesStep` | Sets Core and the chosen modules to true in the statuses file of the file activator, keeping every other entry, with names read from each package's `module.json`; prints the diff of an existing file first. Creates `Modules/`. `statuses()` gives the status of a new row, `enabled()` the modules to switch on. A package in `$pending` (to be required under `--pretend`) with no `module.json` is described as enabled once installed. |
| `ModuleTableStep` (before the caches) | When the `modules` table exists, passes `statuses()` and `enabled()` to `ModuleDatabaseActivator::storeStatuses()` and prints the changed rows. |
| `ComposerScriptsStep` | Appends `ComposerScriptsStep::SCRIPTS` to `composer.json` after a yes, in place in the text, or rewrites the file whole with `REWRITE_NOTICE`. |
| `ClearCachesStep` | Deletes `bootstrap/cache/modules.php` and runs `config:clear` and `route:clear` in child processes; with the panel enabled in `config/laraplate.php`, `filament:assets`, whose failure is an `InstallConsole::remind()` warning that the command repeats when the run ends. |
| `RouteConflictsStep` | Lists the routes again, with the same `APP_ROUTES_CACHE`, and reports the application routes now served by a Laraplate action, or sharing a name with one. URIs and domains are compared without parameter names. A route of the second list is Laraplate's when no route of the first is `same()` as it (domain, method, URI, name and action equal, paths equal or one missing), or when its action is in `Laraplate\` or `Laravel\Fortify\` or it is a closure under `vendor/getlaraplate/`. |
| `MigrateStep` | Reads pending migrations from the exit code of `migrate:status --pending=1` (1 pending or no migration table, 0 none). Shows `UsernameBackfill::plan()` and runs `migrate --force` in a child process, after a yes or under `--migrate`. The question defaults to no when `plan()` counts rows to fill. A failed migrate throws with its exit code only: its output was streamed. Pending migrations left unrun are an `InstallConsole::block()` reminder: the command repeats it under "Laraplate is not ready" and exits 1, because the rebased `User` cannot load before Core's columns exist. |
| `ModuleTableStep` (after the migrations) | The same write, for a first install whose migrations created the table. |

The order of the writes is safe for a crash: `composer require`, then the user model, then configuration and scan,
then migrations. Each step reads what is done already, so a rerun completes an interrupted one and a second run
changes nothing.

`statuses()` holds Core and every chosen module on, every other Laraplate package on disk on only when the statuses
file already has it on, and each application module of `Modules/*/module.json` at its file value, off when absent.
`enabled()` lists Core and the chosen modules found on disk.
`ModuleDatabaseActivator::storeStatuses(array<string, bool> $statuses, list<string> $enabled): ?array` returns null
without the table. Otherwise Core and `$enabled` are switched on, with a new row or in theirs; a module of `$statuses`
with no row gets one, with its status there; every other existing row is left alone, because the table holds what
`module:make`, `module:enable`, `module:disable` and the backoffice set. A missing row is written through
`InsertIfMissing`; when a concurrent session wrote it first, its status stays unless the module is to be switched
on. It flushes the statuses cache and returns what changed.
`ModuleDatabaseActivator::syncModules()` seeds a row the table lacks from `modules_statuses.json`
(`modules.activators.file.statuses-file`) when the file exists and parses, and active otherwise.

`ApplicationConfigNotice` reads two sources. For each file of Core's `config/` but `laraplate.php` (`config.php` as
`core.php`) that the application also has, it walks both evaluated arrays: a key the application lacks is skipped,
two non-empty associative arrays are compared key by key, anything else is compared whole, as the merge takes it.
For `queue.php`, `cache.php` and `session.php` it compares the leaves of `resources/install/config/keys/<file>` with
the application's file, or with Laravel's own `config/<file>` when the application has no file, or lacks the entry
inside the `connections` or `stores` sections Laravel merges. The snippet line of each key is the reference
source's text for it (`PhpArraySource::qualifiedItemText()`), or the `var_export()` of a value the source computes
without a call, so an `env()` call is printed as written and no value of the application ever is.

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
    public function run(array $command, string $cwd, ?Closure $onOutput = null, bool $tty = false, array $environment = []): ProcessResult;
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
  `$tty` the child owns the terminal and its output bypasses `$onOutput`. `$environment` is set on top of the
  inherited environment. `ProcessResult` holds `exitCode`,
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
- `UserModelMerger` merges non-empty `$fillable` and `$hidden` lists into `#[Fillable]` and `#[Hidden]` attributes, and a
  `$casts` property or a `casts()` whose body is one `return [...]` into a `casts()` that returns
  `[...parent::casts(), ...]`.
- Any other member Core's `User` defines is an overlap: the model's replaces Core's. An empty `$fillable` is one,
  since merged it would become Core's list, and so is `guarded` for a `$guarded` property or a `#[Guarded]` or
  `#[Unguarded]` attribute. Under `--patch-user` an overlap makes the change need an interactive yes, and a run
  without interaction refuses with a non-zero status.
- Refused: a source that does not parse; not exactly one named class; a parent other than Laravel's or Core's
  `User`; `CoreUser` already taken; a renamed or preferred Core trait; a kept trait that cannot be loaded; a member
  that could not override Core's (final, static where Core's is not, less visible, a type removed or changed, fewer
  parameters or more required ones).

`Laraplate\Core\Models\User::newFactory()` serves a subclass's own factory: its `protected static $factory`
property, then its `#[UseFactory]` attribute, then the class `Factory::resolveFactoryName()` gives when it exists,
`Database\Factories\UserFactory` for `App\Models\User`, then Core's `UserFactory` building the subclass.

### Usernames

`Laraplate\Core\Database\UsernameBackfill`:

- `complete(string $table, int $chunk = 500): int` is the step Core's `2024_03_30_150000_integrate_users_table`
  takes. An empty table without the column gets it required and unique at once. Otherwise the column is added
  nullable, filled, made `NOT NULL` and given `{table}_username_UN` when absent. Db2's grammar cannot change a column,
  so there `makeRequired()` runs `ALTER COLUMN ... SET NOT NULL`, and on Db2 for LUW a REORG, which commits the work
  done so far. Each part checks what is done, so a rerun completes an interrupted run.
- `plan(string $table): array{rows: int, suffixed: int}` counts without writing, also before the column exists.
- `run(string $table, int $chunk = 500): int` fills the null usernames by ascending id, soft-deleted rows included.
- `candidate(?string $name, int $id, Closure $isTaken): string` and `baseOf(?string $name): ?string` hold the rule:
  the slug of the name, `user-{id}` for a null, empty or `@` name, `-{id}` appended while the lowercase result is
  taken. `MAX_LENGTH` (255) bounds the result: the base is cut, without a trailing `-`, so that it and its suffixes
  fit.

`Laraplate\Core\Database\UsersTableColumns` lists the columns Core's `integrate_users_table` adds, with their type
family. The migration adds only the missing ones, and creates the `license_id` foreign key and the `social_id` index
only with the column; an existing column of an incompatible type stops it before any change.

`Laraplate\Core\Database\AddedColumns` keeps the record of what `up()` changed, in `core_added_columns`
(`CoreTables::AddedColumns`), on the table's connection: one row per table and column, unique on the pair, with a
`change_kind`. `claim()` records, before the add, every column of the migration's list the table lacks (`added`),
and on the first claim a marker row, column `*` (`migrated`), so a run that found every column in place is
recorded too. `recordRequired()` records an application's nullable `username` that the backfill makes required
(`required`). A record table made before the change kinds existed is read as claims only and gets `change_kind` on
the next write. `down()`:

- with a record of the table (`recorded()`), drops the claimed columns that exist, with the keys `up()` gave them
  (license foreign key and index, social index) and `users_username_UN`, and makes a `required` username nullable
  again with `UsernameBackfill::makeNullable()` (on Db2 `ALTER ... DROP NOT NULL`, plus REORG on LUW);
- without one (no record table, or a schema dump that loaded it without rows), drops `username` and the explicit
  columns of `UsersTableColumns::COLUMNS` with their keys, keeps the soft delete, lock and validity columns and
  `is_locked`, and names them in a `Log::warning`;
- then `forget()` deletes the table's rows and drops `core_added_columns` once empty.

Existing rows start their validity at their creation. On every engine but SQLite, `valid_from` is added required
with the current time as default, then set from `created_at` in one UPDATE, only when this run or an interrupted one
claimed the column, so a `valid_from` the application had keeps its values. SQLite adds it nullable, fills each null
`valid_from` from `created_at`, or the current time, and then rebuilds the table to the fresh-install shape.

`UserObserver::saving()` gives a new user without a username the slug of its name when it is free, else a
`pending-<uuid>` placeholder. It runs on `saving`, not `creating`, because `HasValidations` validates the required
username in its own `creating` listener, which runs before any observer. `replacePendingUsername()`, called from a
`created` listener the model registers before its traits boot, replaces the placeholder with `candidate()` once
the id is known, with an UPDATE of the username alone, so the creation version and later listeners never see the
placeholder. The observer's taken check is a case-insensitive `whereLike`, whose result depends on the column
collation. A free slug that a concurrent creation takes before the insert fails on the unique index:
`User::insertAndSetId()` retries that insert once with the placeholder, in a savepoint on PostgreSQL so an open
transaction stays usable (`UserInsertRetryEnginesTest`). An explicit username is never retried.

## Known behaviours

- `ModuleDatabaseActivator::checkModulesTable()` catches every `Throwable` and returns false, so a database or Redis
  outage at boot makes the `multi` activator fall back to `modules_statuses.json` without failing. It is reported
  once per process, with a warning and the `ModuleActivatorFellBack` event: see
  [Why the early providers](#why-the-early-providers-task-1-outcome-b).
- The configuration merge (`Laraplate\Core\Overrides\ServiceProvider::mergeConfigFrom()`) reads the application's
  value from its own `config/<key>.php`. Values set with `config([...])` in a provider's `register()`, nested
  configuration directories such as `config/elastic/client.php`, and functions called without a guard in an
  application config file are not seen as the application's.
- A run that cannot change an existing `config/modules.php` whose `scan` is off stops with a non-zero status before
  the statuses, the caches and the migrations. A declined change that leaves the scan as it is does not stop it.
- The `throttleWithRedis()` lines the command prints carry the host's `runningUnitTests()` guard.
- A later run never overwrites a live row of the `modules` table and never switches a module off: deselecting a
  module in the prompt does not disable it.
- A route of the first list whose controller action, method and name come back at another URI is taken as moved,
  not as a clash (`RouteConflictsStep::moved()`): Horizon's routes under the published `config/horizon.php`.
- A clash with a route of another package (Filament, Horizon, Livewire) is reported only on the run that enables
  Laraplate: on a later run that route is in both lists.
- A failed `filament:assets` is a warning, repeated under "Laraplate is installed, with this left to do:", not a
  stop: the panel works once the assets are published.
- Pending migrations that were declined or skipped do not stop the later steps, but the run exits 1 and the closing
  block reads "Laraplate is not ready". The `User` model and the scan are already changed by then: the scan needs the
  migrations to run with the modules on, so neither can wait for them. The command warns to `php artisan down` first
  when the users table has rows.
- The modules are not on Packagist, and Composer reads `repositories` only from the application's own
  `composer.json`. When `composer show` says `Package "<name>" not found` while the command resolves what a chosen
  module requires, `ComposerModuleDependencies` throws `PackageNotFound` and the command stops before `composer
  require`: it names the package and prints one
  `composer config repositories.lara<short> '{"type":"vcs","url":"https://github.com/<package>","no-api":true}'` line
  (`ModuleRepositories`) for every package of the catalog, Core included, that is not on disk (`LocalPackages`) and
  for the one that was not found. The modules a chosen one requires are not known
  until it can be read, so the list is the whole catalog, not only the package named. The text counts only when it
  comes without `could not be fully loaded`: Composer 2.11 answers the same "not found" offline, after saying that
  Packagist could not be loaded, and then the package may exist, so that run keeps Composer's own error. The
  repositories carry `no-api`: without it Composer asks the GitHub API for every tag and runs into its 60 requests an
  hour without a token.

## Testing

- `Modules/Core/tests/Support/InstallSandbox.php` builds a temporary application, with `composer.json`,
  `app/Models/User.php`, `config/` and `database/migrations/`, and points the base path at it.
- `Modules/Core/tests/Stubs/Install/` holds `FakePlatformFacts`, `FakeProcessRunner`, `FakeModuleDependencies` and
  the model sources of the patcher tests under `users/`.
- `Modules/Core/tests/Feature/Install/`: `BootstrapProviderTest`, `PreflightTest`, `ModuleChoiceTest`,
  `ConfigurationStepTest`, `ApplicationConfigNoticeTest`, `ModuleTableTest`, `UserModelPatcherTest`,
  `InstallCommandTest` and `InstallSandboxTest`. `FakeProcessRunner::$beforeRun` lets a test act when a child
  command runs, as the migrations creating the `modules` table.
- `Modules/Core/tests/Feature/Migrations/IntegrateUsersExistingColumnsTest.php` runs the users migration on sqlite
  over the Fortify two-factor columns and an application's own columns, and rolls it back with and without a
  record. `Modules/Core/tests/Feature/Database/AddedColumnsTest.php` covers the record table.
- `Modules/Core/tests/Feature/Bootstrap/`: `EarlyProvidersTest`, `DatabaseDriversTest`. The host's early hook has
  its own `tests/Feature/Bootstrap/DatabaseDriversHookTest.php`.
- The `engines` group holds what differs between database engines: `UsernameBackfillTest` and the users
  migration round trip, the `users.id` checks of `PreflightTest`, `ModuleDatabaseActivatorEnginesTest` (the module
  rows inserted when missing, a concurrent insert included), `InsertIfMissingTest`, `MigrateUtilsEnginesTest`
  (`is_deleted` and the live unique index), `VersionInsertEnginesTest` (a version row, whose `sequence` column the
  Oracle driver would read as a sequence name), `PresetInsertKeyTest` (the key of a preset on SQL Server, whose
  insert trigger writes another identity row), `PermissionsRefreshCommandTest` (more than 2100 permission names),
  `UserInsertRetryEnginesTest` (the username retry inside a transaction), `ModelEmbeddingsVectorTest` (Oracle's
  VECTOR copy of an embedding), and the rewrite of stored class names of the namespace upgrade:
  `StoredClassNameRewriterTest` and the Core, CMS and ERP `RenameStored*ClassNamesMigrationTest`. Run it with the engine's
  `DB_*` variables and a copy of `phpunit.xml` without its `DB_HOST`, `DB_PORT` and `DB_URL` entries, which point
  every test at an unreachable port: `vendor/bin/pest -c phpunit.engines.xml --group=engines`, as `engines.yml`
  builds it. A test that cannot apply to an engine skips with the reason. On Oracle the Core and CMS migrations
  need Oracle Text (`CTXSYS.CONTEXT` indexes), which the `slim` images of `gvenzl/oracle-free` leave out.

### The fresh application in CI

- `scripts/fresh-app/build.sh <target-dir> [--own-user] [--modules=<list>]` in the host runs `composer create-project
  laravel/laravel:^13`, adds a path repository per `Modules/*` with `"symlink": false`, so the modules are copied
  into `vendor/getlaraplate/`, allows `php-http/discovery` and denies `wikimedia/composer-merge-plugin`, requires the
  eight packages at `@dev` and runs `laraplate:install --no-interaction --modules=<list> --migrate --patch-user`
  (default `ai,cms,crm,erp,mes,sao,shop`). The database is the one the `DB_*` variables name. On `oracle`, `db2` or
  `db2_luw` it also requires the driver package and copies the connection from Core's `config/database.php` into the
  application's. `--own-user` first gives the user model a cast of its own, publishes `config/auth.php` and inserts
  two users with the same name.
- `scripts/fresh-app/checks.php <target-dir> [--all] [--own-user] [--panel-disabled] [--modules=<list>]
  [--existing-db=<snapshot>]` boots the application and checks that it boots, the module statuses, `models()`, the
  routes, the panel plugins and resources, `module:seed Core`, `laravel-swagger:generate` writing into the
  application and not under `vendor/`, and that `vendor/getlaraplate/laracore` is a real directory. Run against the
  host, only the vendor-layout checks fail.
- `scripts/fresh-app/host-database.sh <snapshot>` migrates and seeds the database the environment names with the
  host, adds what an install never writes (two users with the same name, a modules row `Acme` with a url, a url on
  `CMS`, `SAO` and `Shop` off), and writes a snapshot with `snapshot.php`: the `migrations` rows, every column of
  the modules rows, the usernames, and the schema of `users` and the modules table. `FreshApp\fixture_problems()`
  refuses a snapshot an install could have written. `checks.php --existing-db=<snapshot> --modules=<list>` (the two
  go together) checks that the install ran no migration, kept every modules row in every column but a chosen module
  turned on, kept the usernames and both schemas, and leaves nothing pending.
- `.github/workflows/fresh-app.yml` runs the scenarios `clean`, `own-user` and `existing-db` on PHP 8.5 with sqlite,
  and the panel-disabled check.
- `.github/workflows/engines.yml` runs, on MySQL 8.4, MariaDB 11.4, PostgreSQL 16 with PostGIS, SQL Server 2022 and
  Oracle 23 Free (`gvenzl/oracle-free:23-faststart`, which has Oracle Text), three proofs each: the `engines` group,
  the fresh application and the existing database (`--modules=cms,sao`).
- `.github/workflows/db2-luw.yml` runs on Db2 for LUW the `db2` group, the `engines` group and the fresh
  application. `laravel.yml` runs the host suite on sqlite. Every workflow runs on every push and pull request.
- None of them has run on GitHub yet: the repository shows no workflow run. Locally the `engines` group, the fresh
  application and the existing database passed on sqlite, MySQL, MariaDB, PostgreSQL, SQL Server and Oracle. Db2 was
  not run.

## Adding a step

1. Write a class in `Modules/Core/app/Install/Steps/` that implements `InstallStep`, as its siblings do: `final`,
   with its collaborators (`InstallConsole`, `ProcessRunner`, the base path) in the constructor.
2. In `plan()`, read the application and record what `apply()` would do: `planFile()` for a write,
   `describe()` for anything else, `instruct()` for what the user must do. Never write there. Throw a
   `RuntimeException` when the install cannot go on.
3. In `apply()`, do what the last `plan()` recorded. Show a change to an existing file and write it only after a
   yes; without interaction, print it with what to do instead. Run child commands through the `ProcessRunner`, never
   with `exec()`, so the tests can fake them.
4. Add it to `InstallCommand::steps()` where the order is safe: after the steps whose writes it needs, and before
   the steps that must see its result. The user model comes first, the caches come before the route and migration
   steps, the modules table is written last.
5. Check what is already done in `plan()`, so a second run changes nothing.
6. Test it through the command, in `Modules/Core/tests/Feature/Install/`: `InstallSandbox::create()` for the
   application, `FakePlatformFacts`, `FakeProcessRunner` (with `answers` per child command and the `calls` it
   received) and `FakeModuleDependencies` bound in the container, then
   `$this->artisan('laraplate:install', ['--continue' => true, '--modules' => ...])`. Cover the real run, the
   `--pretend` run (nothing written, the sandbox's `hash()` unchanged) and a second run. Update the child command
   lists the other install tests pin when the step runs a command.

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
- Why does the install write the module statuses into the `modules` table?
- Which keys of an application's config file does the install print, and why never its values?
- Why does a non-interactive install fail when it cannot enable the module scan?
- Does a later run of the install change the `modules` table rows I switched in the backoffice?
- What does a rollback of Core's users migration drop, and what does `core_added_columns` record?
- Which event and warning tell me the module activator fell back to the statuses file?
- Why does a console command say Laraplate registered after nwidart/laravel-modules?
- How is the install on a database the development host migrated proven in CI?
