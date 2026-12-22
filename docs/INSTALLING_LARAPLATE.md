# Installing Laraplate into a Laravel application

Laraplate is a set of Composer packages. `getlaraplate/laracore` is required, the other modules are optional, and
all of them install into `vendor/getlaraplate/`. `php artisan laraplate:install` then sets the application up: it
enables the modules, publishes the configuration Laraplate needs, rebases `App\Models\User` on Core's `User` and runs
the migrations.

The `laraplate` repository is the development host of the modules, not an install path. It keeps the modules as git
submodules under `Modules/` and runs their test suites. Do not clone it to start an application.

How the command is built, for developers: `Modules/Core/docs/rag/INSTALL_COMMAND_DEVELOPER.md`.

## Requirements

- PHP 8.5 or newer and Laravel 13.
- The PHP extensions `pcntl`, `posix`, `redis`, `sockets` and `intl`.
- A `users` table whose `id` is an auto-incrementing unsigned big integer, as `$table->id()` creates it, or a
  migration in `database/migrations` that creates the table. UUID and ULID user keys are not supported.
- No column of the `users` table that Laraplate adds with another type. A column already there with a compatible
  type is kept, with its data: the two-factor columns of Laravel 13's Fortify starter, `two_factor_secret`,
  `two_factor_recovery_codes` and `two_factor_confirmed_at`, for example. A `preferences` integer where Laraplate
  adds json is refused with the column, its type and Laraplate's. On Oracle a `date` counts as a date and time and a
  `char(1)` as a boolean, the types yajra/laravel-oci8 creates for them.
- Neither `laravel/breeze` nor `laravel/jetstream`. Laraplate brings its own authentication, through Fortify.
- A reachable default database connection. The install command reads the `users` table through it.
- A Redis server for the cache, the queues, the sessions and the rate limits, as the development host uses it.

The command checks every item but the last before it writes anything. A failed check prints its reason and the
command exits with a non-zero status.

## Before the first `composer require`

Two Composer plugins come with Core's dependencies. The root project must decide on each, or a non-interactive
`composer require` stops and asks:

```bash
composer config allow-plugins.php-http/discovery true
composer config allow-plugins.wikimedia/composer-merge-plugin false
```

- `php-http/discovery` is a plugin in Core's dependency tree and must run.
- `wikimedia/composer-merge-plugin` comes from `nwidart/laravel-modules`, which requires it. It does nothing without
  an `extra.merge-plugin` section in your `composer.json`. `false` keeps it from running and stops the prompt.

### Global functions

Core and AI load helper files through Composer's `autoload.files`. Composer loads them in every process of the
application as soon as the package is required, before `laraplate:install` has run.

Core declares 21 global functions:

`class_module`, `file_module`, `modules`, `is_laraplate_owned_module`, `laraplate_module_is_owned_at_path`,
`normalize_path`, `swagger_doc_path`, `connections`, `translations`, `migrations`, `models`, `controllers`,
`routes`, `version`, `api_versions`, `preview`, `class_uses_trait`, `is_json`, `array_sort_keys`, `user_class`,
`cast_value`.

AI declares 6:

`ai_config_string`, `ai_config_nullable_string`, `ai_config_bool`, `ai_config_int`, `ai_config_float`,
`rag_paths`.

Each one is guarded with `function_exists`. The risk is on your side:

- An application that declares one of these names without a guard fails with a redeclaration error right after
  `composer require`, when its own file loads after Laraplate's.
- An application that guards its own function, or whose file loads first, keeps its function, and Laraplate calls
  that one. Several names are generic: `modules`, `models`, `routes`, `controllers`, `migrations`, `translations`,
  `connections`, `version`, `preview`, `is_json`.

Search your code for these names before you require Core. The ERP helpers live in the namespace
`Laraplate\ERP\Helpers` and declare no global function.

## Requiring the packages

```bash
composer require getlaraplate/laracore
```

That is enough: the install command offers the other modules and requires the ones you choose. You may also require
them yourself, for example `composer require getlaraplate/larames`. Each module requires the modules it needs, so
MES brings ERP, CRM and Core with it. The install command preselects the installed modules in its prompt. Without
interaction it enables only the modules named in `--modules`, plus the ones they require.

| Package | Module | Requires |
|---|---|---|
| `getlaraplate/laracore` | Core | |
| `getlaraplate/laraai` | AI | Core |
| `getlaraplate/laracms` | CMS | Core |
| `getlaraplate/laracrm` | CRM | Core |
| `getlaraplate/laraerp` | ERP | Core, CRM |
| `getlaraplate/larames` | MES | ERP |
| `getlaraplate/larasao` | SAO | Core |
| `getlaraplate/larashop` | Shop | Core, CMS, ERP, SAO |

Until a release carries this package layout, require the packages from a path or VCS repository, as
`scripts/fresh-app/build.sh` in the development host does.

After the require, every console command prints this line on stderr until Laraplate is set up:

```text
Laraplate is installed but not set up. Run: php artisan laraplate:install
```

### Database drivers

`yajra/laravel-oci8` (Oracle) and `easi-power/laravel-db2` (IBM Db2) are in Core's `suggest`, not in its `require`.
Require the one you need yourself. Both are kept out of package discovery: Core's `extra.laravel.dont-discover`
lists them, and Laravel applies the `dont-discover` lists of every installed package, so you add nothing. Core
registers each driver early, before the modules load, and only when its PHP extension is loaded: `oci8` for Oracle,
`pdo_odbc` for Db2.

On Oracle the modules need Oracle 12.2 or newer: their migrations give indexes and keys names longer than the 30
characters an older server accepts. `ORA_MAX_NAME_LEN` defaults to 128, the limit from 12.2. A database migrated with
another value must keep it: the names a rollback looks for, of sequences and of indexes and keys named by default, are
built with it.

The Db2 driver is a fork, published from its Git repository and not from Packagist. Add it to the application's
`composer.json` as the development host does:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/swolley/laravel-db2.git",
            "no-api": true
        }
    ],
    "require": {
        "easi-power/laravel-db2": "dev-laraplate"
    },
    "minimum-stability": "stable",
    "prefer-stable": true
}
```

The host keeps `minimum-stability` at `stable`: a `dev-` branch named in the application's own `require` is allowed
at dev stability for that package alone, so nothing else in the tree drops to dev. The fork's own requirements must
then be stable. Composer does not read `repositories` from a dependency's `composer.json`, which is why Core cannot
declare the fork for you. The Db2 sections of the Core README describe the connection settings.

## Run `--pretend` first

On an existing application, start with:

```bash
php artisan laraplate:install --pretend
```

It runs the preflight and the module choice, then prints everything a real run would do: the `composer require`
command, the diff of each file it would change or publish, the commands it would run, the instructions it would
print, and the number of users that would get a username. It writes nothing and runs no `composer require` and no
`php artisan` child process. The only command it may start is `composer show`, to read what a module that is not
installed yet requires.

## Options

```text
php artisan laraplate:install [--modules=...] [--pretend] [--migrate] [--patch-user] [--continue] [--no-interaction]
```

| Option | Effect |
|---|---|
| `--modules=` | Comma-separated modules to install, by short name (`cms`) or package name (`getlaraplate/laracms`), case-insensitive. Core is always included, and the modules they require are added. An unknown name stops the command. |
| `--pretend` | Show what would change and write nothing. |
| `--migrate` | Run the migrations without asking. Without interaction the migrations run only with this flag. |
| `--patch-user` | Apply the change to `app/Models/User.php` and `config/auth.php` without asking. Without interaction the model is patched only with this flag. |
| `--continue` | Internal. The command passes it to the child process that resumes after `composer require`. |
| `--no-interaction` | Ask nothing. See below. |

### Without interaction

A run with `--no-interaction`, or without a terminal, asks no question:

- Without `--modules` it installs Core only. With `--modules` it requires the named modules: naming them is the
  consent to `composer require`.
- It publishes the configuration files that are missing, enables the panel and makes it the default panel when the
  application has no panel of its own.
- It never changes an existing file. It prints the diff and what to do instead, for `config/modules.php` and
  `composer.json`. When the change to `config/modules.php` turns the module scan on, the run stops there with a
  non-zero status: without the scan Laraplate is not loaded. See [The module scan](#the-module-scan).
- Without `--patch-user` it prints the change to `app/Models/User.php` and exits with a non-zero status. With it, a
  model whose `casts()`, `$fillable`, `$hidden` or `$guarded` the change cannot merge is still refused: see
  [The user model](#the-user-model).
- Without `--migrate` it prints that the migrations were not run and exits with status 0.

A starter or a deployment script that installs without a terminal passes both flags:

```bash
php artisan laraplate:install --no-interaction --modules=cms,erp --migrate --patch-user
```

## What the command does, in order

1. **Preflight.** The checks of the requirements above.
2. **Module choice.** A multiple-select prompt built from Core's `suggest`, with the installed modules preselected.
   Core is always installed. Each module a chosen one requires is added, with a line that names the module that
   pulled it in.
3. **`composer require`.** The command prints the exact command for the packages not yet installed and asks before
   it runs it. The running process then holds a stale autoloader, so the rest runs in a fresh
   `php artisan laraplate:install --continue` child process. The child gets the terminal when the platform
   supports it. Otherwise it runs with `--no-interaction`, and the command says so first.
4. **`User`.** `App\Models\User` is rebased on `Laraplate\Core\Models\User`, imported as `CoreUser`. A published
   `config/auth.php` whose `auth.providers.users.model` names another class is pointed at `App\Models\User`.
   When the environment sets `AUTH_MODEL` to another class, the command stops and asks you to change it, whether
   `config/auth.php` is published or not: Laravel's and Core's own files read it too.
   Each change is shown as a diff and written after a yes. This comes before the configuration: once the module scan
   is on, Core refuses to boot with a user model that does not extend its own. See [The user model](#the-user-model).
5. **Application routes.** `php artisan route:list --json` lists the application's routes before Laraplate's are
   loaded.
6. **Configuration.** The missing files among `config/modules.php`, `config/filament-modules.php`,
   `config/horizon.php` and `config/laraplate.php` are published. The command asks whether to enable the backoffice
   panel. An existing `config/modules.php` gets a diff of the keys `scan`, `activator`, `activators` and `stubs` and
   is changed only after a yes; when the scan is part of the change and it is not applied, the command stops with a
   non-zero status. Every other existing file stays as it is, and the command prints what Laraplate needs from it,
   key by key. See [Configuration left to you](#configuration-left-to-you).
7. **Module statuses.** `modules_statuses.json` gets Core and the chosen modules set to `true`. Every other entry of
   the file is kept. An existing file is shown as a diff before it is written. `Modules/` is created for your own
   modules. When the `modules` table already exists, the same statuses are written into it: see
   [The modules table](#the-modules-table).
8. **Composer scripts.** `@php artisan filament:upgrade` in `post-autoload-dump` and
   `@php artisan vendor:publish --tag=laravel-assets --ansi --force` in `post-update-cmd`, each only when missing,
   after a diff and a yes.
9. **Caches.** `bootstrap/cache/modules.php` is deleted, and `php artisan config:clear` and `php artisan route:clear`
   run. With the panel enabled, `php artisan filament:assets` publishes its stylesheet and scripts. A failure there
   is only a warning, and the command repeats it when the run ends, under "Laraplate is installed, with this left
   to do".
10. **Route clashes.** The routes are listed again, with Laraplate's. See [Route clashes](#route-clashes).
11. **Migrations.** When migrations are pending, the command shows how many users will get a username and how many of
    them an id suffix, warns you to back up the database, and asks before `php artisan migrate --force`. The
    question defaults to no when users get a username, so that Enter does not change a production database, and to
    yes otherwise.
12. **Modules table.** After the migrations the statuses of step 7 are written into the `modules` table, which the
    first migration creates. See [The modules table](#the-modules-table).

A step that cannot complete stops the command with a non-zero status and its reason.

### Running it again

The command is idempotent. A second run changes no file, asks nothing that is already done and runs no
`composer require` for installed packages. Run it again after a crash, after you applied a printed change by hand,
or to add a module later with `--modules=`.

### The modules table

Once migrated, the `multi` activator reads the module statuses from the `modules` table, not from
`modules_statuses.json`. The command therefore writes its statuses into the table too, and prints the rows it
changed, for example `Set in the modules table: CMS on, MES off`:

- Core and every chosen module on.
- Every other Laraplate module installed in `vendor/getlaraplate` off, unless `modules_statuses.json` already had it
  on.
- Your own modules in `Modules/` keep the value `modules_statuses.json` gives them, off when it has none.

Then it clears the statuses cache. On a first install the table is written after the migrations that create it; on
a later run, which adds a module with `--modules=`, before the caches are cleared, so the new module boots in the
child processes that follow. A module the table does not know yet, found later by the scan, gets the value of
`modules_statuses.json` when that file exists, and is on otherwise.

A module you switched in the backoffice is written back to the value of the file on the next run of the command. Set
it in `modules_statuses.json` too when you want it to last.

## The module scan

The modules in `vendor/` are found by the `scan` of Nwidart's `config/modules.php`. The template the command
publishes sets:

- `scan.enabled` true, with the path `base_path('vendor/getlaraplate/*')`. Never `vendor/*/*`, which would load any
  package that ships a `module.json`.
- `paths.modules` `base_path('Modules')`, for your own modules.
- the activators `file`, `database` (`ModuleDatabaseActivator`) and `multi` (`ModuleMultiActivator`), and the
  default `env('MODULES_ACTIVATOR', 'multi')`: the database while the `modules` table exists, else
  `modules_statuses.json`.
- `stubs.path` `base_path('vendor/getlaraplate/laracore/stubs')`.

Without the scan Laraplate is not loaded. When the command could not change your `config/modules.php`, apply the four
keys yourself from `vendor/getlaraplate/laracore/resources/install/config/modules.php`.

## Configuration left to you

The command never overwrites an existing configuration file. Core's own defaults are merged under yours: for every
key your file sets, your value wins, and Core fills only the keys you lack.

### `config/horizon.php`

A published file is Laraplate's template. For an existing file the command lists the keys that differ from it.
Copy the Laraplate supervisors from `vendor/getlaraplate/laracore/resources/install/config/horizon.php`, in both
`defaults` and `environments`. They supervise these queues: `default`, `outbox`, `media-library`, `embeddings`,
`indexing`, `embeddings-switch`, `embeddings-index`, `translations`, `media_analysis`, `geocoding`, `mes`,
`mes-machine` and `imports`.

`php artisan laraplate:queues` prints the supervised queues of `horizon.defaults` as one comma-separated line, for a
worker outside Horizon:

```bash
php artisan queue:listen --queue=$(php artisan laraplate:queues)
```

### Your files that win over Core's

Core merges each file of its own `config/` (`config.php` as `core`) under the application's file of the same name.
For every key your file sets, your value wins. A published vendor file can so take a key away from Laraplate: a
`config/permission.php` published by `spatie/laravel-permission` names Spatie's `Role` and the `roles` table, while
Laraplate uses its own `Role` and migrates `vend_roles`.

For each such file the command prints the Laraplate keys it sets otherwise, the classes and the tables first, with
Laraplate's value as its source writes it:

```text
config/permission.php is the application's and wins over Laraplate's for every key it sets. It sets these keys of
Laraplate otherwise, so Laraplate does not get its values: models.role, table_names.roles. ...
    models.role => env('ROLE_MODEL', \Laraplate\Core\Models\Role::class)
    table_names.roles => 'vend_roles'
```

Copy the printed values into your file, or remove the keys from it so that Core fills them. Keys your file lacks are
not listed: Core fills them. The command prints only key names, `env()` names and Laraplate's own values, never a
value of yours.

### `config/queue.php`, `config/cache.php`, `config/session.php`

These stay yours. Laraplate is tested with the keys in
`vendor/getlaraplate/laracore/resources/install/config/keys/`: `queue.php`, `cache.php` and `session.php` there.
The command compares each key with what your file sets, or with Laravel's default when your file does not set it, and
prints the keys that differ, with Laraplate's value:

```text
config/queue.php stays the application's. Laraplate is tested with these keys set as below, and the application's
configuration sets them otherwise or not at all: connections.redis.connection, connections.redis.after_commit. ...
    connections.redis.connection => env('REDIS_QUEUE_CONNECTION', 'queues')
    connections.redis.after_commit => true
```

The `retry_after` of the Redis queue must stay above the longest Horizon supervisor timeout, 960 seconds in the
template. Otherwise a long job is handed to a second worker while the first still runs. Core logs a warning when a
worker starts on a Redis queue whose `retry_after` is not above it.

### `config/database.php`

Core's `config/database.php` adds the connections `oracle`, `db2` and `db2_luw`, and the Redis connections `cache`
(database 1), `queues` (2) and `sessions` (3). The module activator opens the default database connection and the
default cache store before Core's configuration is merged. So when your default database connection, cache store,
queue or session uses one of these connections, it must be declared in your own `config/database.php`. The command
prints each such entry, ready to copy.

### `bootstrap/app.php`

A package cannot edit `bootstrap/app.php`. When the lines are missing, the command prints them, to add inside
`->withMiddleware(function (Middleware $middleware): void { ... })`:

```php
if (! app()->runningUnitTests()) {
    $middleware->throttleWithRedis();
}
$middleware->web(append: ['auth.session']);
```

- `throttleWithRedis()` counts Laraplate's rate limits in Redis. Under `app()->runningUnitTests()` it is skipped, as
  in the development host, so the tests do not touch the developer's Redis.
- `auth.session` signs a session out when its user's password changes.

Core registers the rest itself: the `auth` and `info` middleware groups, the validation context of the exception
handler and the early framework providers.

### Trusted proxies

Core trusts proxies only when `TRUSTED_PROXIES` is set, a comma-separated list of proxy IPs, or `*` for the calling
IP. Unset, Core leaves `TrustProxies` alone, so the application's own setting applies. Set it when the application
runs behind a reverse proxy, otherwise HTTPS requests produce `http` URLs that the browser blocks as mixed content.

### `config/laraplate.php`: the panel

```php
'panel' => [
    'enabled' => true,
    'default' => true,
    'id' => 'admin',
    'path' => 'admin',
    'guard' => 'admin',
    'vite_theme' => null,
    // 'provider' => App\Providers\Filament\BackofficePanelProvider::class,
],
```

- `enabled`: the Filament backoffice panel is registered only when this is true. The command sets it when you accept
  the panel. Core's own default is false.
- `default`: the application's default panel. The command sets it when the application has no `PanelProvider` under
  `app/Providers`, otherwise it asks, with no as the default answer. It warns when one of your panels already uses
  the id: Filament keeps one panel per id.
- `id`, `path`, `guard`: Core's `auth.php` defines the `admin` guard.
- `vite_theme`: your Vite entry of the panel theme, for example `resources/css/app.css`, or null.
- `provider`: optional, a subclass of `Laraplate\Core\Filament\LaraplatePanelProvider`. Any other class stops the
  boot with an `InvalidArgumentException`.

The panel carries the Filament plugin of every enabled module and discovers your own `app/Filament/Resources` and
`app/Filament/Pages`. The command publishes its stylesheet and scripts with `php artisan filament:assets`.

An existing `config/laraplate.php` is left as it is, and no key is printed for it: Core's defaults fill what it
lacks.

### What the merge does not see

The rule "your value wins" reads your own `config/<name>.php`. It does not see:

- values set with `config([...])` in a provider's `register()`;
- files in nested configuration directories, such as `config/elastic/client.php`;
- the result of functions called without a guard in your configuration files.

For those, Core's value wins. Set them in the top-level file instead.

## The user model

The application's `User` must extend `Laraplate\Core\Models\User`. The command patches `app/Models/User.php` on its
syntax tree and keeps every untouched byte of the file:

- the parent becomes Core's `User`, imported as `CoreUser`;
- the traits Core's `User` already uses are dropped: the parent brings them;
- a non-empty `$fillable` or `$hidden` list becomes a `#[Fillable]` or `#[Hidden]` attribute, which Laravel merges
  with Core's;
- a `casts()` that only returns an array, or a `$casts` property, becomes one `casts()` that returns
  `[...parent::casts(), ...]`, so Core's encrypted and typed casts stay and yours still win.

Any other member that Core's `User` also defines is listed with a warning, because yours replaces Core's. So are an
empty `$fillable`, which says that nothing is mass-assignable and merged would allow Core's columns, and a
`$guarded` property or a `#[Guarded]` or `#[Unguarded]` attribute, which decide mass assignment beside Core's
fillable list. A model
the command cannot patch safely is left alone: it prints the change to make and exits with a non-zero status. For
example a model that does not extend Laravel's `User`, a member whose signature cannot override Core's, or a
`casts()` with logic in its body.

With `--patch-user` the change is applied without asking, unless the model overrides a member the change cannot
merge. Then an interactive run asks after the warning, and a run without interaction refuses with a non-zero
status.

A model that already extends Core's `User` is not changed. Each member it shares with Core's `User`, such as its own
`$fillable` or `$hidden`, is reported with what Core loses by it, on every run, and the run goes on. Nothing silences
the report but removing the member: keep it only if you accept the cost it names.

Your factory keeps working: Core's `User::newFactory()` uses the model's `protected static $factory` property, then
its `#[UseFactory]` attribute, then the factory Laravel's naming gives, `Database\Factories\UserFactory`, and only
then Core's.

## Usernames

Core's users migration adds a required, unique `username` column. Usernames come from `name`, never from the email,
because a username is public.

- The base is `Str::slug($name)`: `José Núñez` becomes `jose-nunez`.
- A row gets `user-{id}` when `name` is null, slugs to nothing or contains `@`.
- Rows are filled by ascending `id`, soft-deleted rows included. The first row keeps a name. A later row with a
  taken name gets `-{id}`, and again `-{id}` while the result is still taken: `anna-rossi`, `anna-rossi-2`. Taken
  names are compared lowercase.
- The `-{id}` suffix shows a row's internal id. The result stays the same on every run.
- A username fits the 255 characters of the column: a longer slug is cut, without a trailing `-`, and a suffixed one
  is cut so that the base and its suffixes fit.
- An existing table gets the column nullable, then the fill in chunks, then `NOT NULL` and the unique index
  `users_username_UN`. A run that stops halfway completes on the next one.
- An application's own `username` column is retyped to a string and gets the `users_username_UN` index. Its
  existing values are kept, and only null usernames are filled.
- On Db2 the column is made `NOT NULL` with SQL, because Db2's schema grammar cannot change a column. On Db2 for LUW
  a `REORG TABLE` follows, and it commits the work done so far: the migration is not atomic there. If it fails after
  the REORG, run `migrate` again: every step checks what is done, and the rerun completes it.
- The backfill compares names lowercase. The check made for a new user and the unique index follow the column
  collation: on MySQL a `_ci` collation treats `Anna` and `anna` as the same name, a `_bin` one does not.

A new user without a username gets the same rule.

## Personal access tokens

Core ships its own `personal_access_tokens` migration, `2025_03_06_214617_create_personal_access_tokens_table`.
It creates the table when it is missing and adds the `allowed_cidrs` column when the table exists without it.

- Do not run `php artisan install:api` or publish Sanctum's migrations after installing Laraplate. Sanctum's copy is
  dated later and fails with "table exists".
- The migration's `down()` drops only `allowed_cidrs`. A rollback on a fresh install leaves the table. On an
  application that already had CIDR data, it drops that data.

## Route clashes

Neither Core nor the command touches your routes. The command lists the application's routes before the scan is
enabled and all routes after it. It reports an application route that is now served by a Laraplate or Fortify
action with the same method and URI, or that shares its name with one, for example a `login` route. Rename or remove
the application route of each pair.

On the run that enables Laraplate, every route that appears with it counts as Laraplate's: the Filament pages, Horizon
and Livewire routes too. On a later run those are in both lists, so only the routes whose action is a class in
`Laraplate\` or `Laravel\Fortify\`, or a closure in a `getlaraplate` package, are compared again. The routes are read
from your route files both times, never from a route cache. Under `--pretend` the command only says that clashes are
checked on a real run.

## After the install

- `php artisan module:seed --all --force` seeds every enabled module. Core's seeder creates the settings, the roles and the
  system users (`SUPERADMIN_USER`, `ADMIN_USER`, `GUEST_USER`) with random passwords.
- `php artisan filament:assets` publishes the panel assets again, when the command warned that it could not.
- Start Horizon, or a worker with `php artisan laraplate:queues`, for the queues above.
- `php artisan laravel-swagger:generate` writes the OpenAPI documents of the modules into the application's
  `resources/swagger/`, never into `vendor/`.

Generators that write into a module, such as `make:translation` or `model:soft-deletes-add`, refuse a module under
`vendor/` with `ModuleNotWritableException`. They still write into your own modules under `Modules/`.

## Troubleshooting

- **The modules are not loaded.** Check the `scan` of `config/modules.php` and `modules_statuses.json`, then run
  `php artisan config:clear`. With the `multi` activator, a database or Redis error while the activator checks the
  `modules` table is logged as `Error checking modules db activator: ...`, and the statuses file is used instead.
- **"Configured user model must extend Laraplate\Core\Models\User".** `auth.providers.users.model` names a class
  that does not extend Core's `User`. Run `php artisan laraplate:install --patch-user`, or apply the printed change.
- **"Cannot redeclare ...".** One of the global functions above is declared by the application without a guard.
- **`composer require` stops on a plugin question.** Allow `php-http/discovery` and deny
  `wikimedia/composer-merge-plugin` first, see above.
- **"Laraplate is not set up: config/modules.php does not scan vendor/getlaraplate".** The change to
  `config/modules.php` was declined, or the run had no interaction. Apply the printed diff, then run the command
  again.
- **A module is on or off against what you chose.** Once migrated, the statuses live in the `modules` table. See
  [The modules table](#the-modules-table).
- **Roles, permissions or another Laraplate feature use the wrong class or table.** Your own file of the same name
  in `config/` wins. The command prints its keys: see [Your files that win over Core's](#your-files-that-win-over-cores).
