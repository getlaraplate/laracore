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
  migration that creates the table in the application's migrations directory, `database/migrations` unless the
  application sets another database path. UUID and ULID user keys are not supported.
- A `name` column in an existing `users` table. Laraplate derives each username from it, and its User model uses
  it. A table that splits it, into `first_name` and `last_name` for example, is refused.
- When the `users` table already has a `username` column, no value that several rows share, as the database
  compares them: an empty string on two rows counts, and on MySQL with a `_ci` collation so do `Ada` and `ada`. The
  migration fills only the null usernames and then makes the column unique, so a shared value would fail it.
- No column of the `users` table that Laraplate adds with another type. A column already there with a compatible
  type is kept, with its data, also through a rollback: the two-factor columns of Laravel 13's Fortify starter,
  `two_factor_secret`, `two_factor_recovery_codes` and `two_factor_confirmed_at`, for example. See
  [Rolling back the users migration](#rolling-back-the-users-migration). A `preferences` integer where Laraplate
  adds json is refused with the column, its type and Laraplate's. On Oracle a `date` counts as a date and time and a
  `char(1)` as a boolean, the types yajra/laravel-oci8 creates for them.
- Neither `laravel/breeze` nor `laravel/jetstream`. Laraplate brings its own authentication, through Fortify.
- A reachable default database connection. The install command reads the `users` table through it. When the
  database cannot be read, the reason carries the driver's message with the host, database, username and password
  of the connection replaced by `***`.
- A supported database engine: see [Database engines](#database-engines).
- A Redis server for the cache, the queues, the sessions and the rate limits, as the development host uses it.

The command checks every item but the last two before it writes anything: it does not check the engine nor Redis.
A failed check prints its reason and the command exits with a non-zero status. A database error that stops a later
step is printed with the same masking.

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

The install only adds modules. Deselecting a preselected module in the prompt, or leaving an enabled one out of
`--modules`, does not disable it. Disable a module with `php artisan module:disable <Name>` or in the backoffice.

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

### The repositories to add

The modules are not on Packagist yet, and Composer reads `repositories` only from the application's own
`composer.json`, never from a dependency's. Add the repositories of the packages you need before the first
`composer require`; the lines for all eight are:

```bash
composer config repositories.laracore '{"type":"vcs","url":"https://github.com/getlaraplate/laracore","no-api":true}'
composer config repositories.laraai '{"type":"vcs","url":"https://github.com/getlaraplate/laraai","no-api":true}'
composer config repositories.laracms '{"type":"vcs","url":"https://github.com/getlaraplate/laracms","no-api":true}'
composer config repositories.laracrm '{"type":"vcs","url":"https://github.com/getlaraplate/laracrm","no-api":true}'
composer config repositories.laraerp '{"type":"vcs","url":"https://github.com/getlaraplate/laraerp","no-api":true}'
composer config repositories.larames '{"type":"vcs","url":"https://github.com/getlaraplate/larames","no-api":true}'
composer config repositories.larasao '{"type":"vcs","url":"https://github.com/getlaraplate/larasao","no-api":true}'
composer config repositories.larashop '{"type":"vcs","url":"https://github.com/getlaraplate/larashop","no-api":true}'
```

`no-api` makes Composer clone each repository instead of asking the GitHub API for every tag. The API allows 60
requests an hour without a token, and the tags of eight repositories use them up: the `composer require` then stops
with "GitHub API limit exhausted". Leave `no-api` out only if you have a GitHub token configured.

A module needs its own repository and those of every module it requires, directly or not:

| Package | Repositories to add |
|---|---|
| `getlaraplate/laracore` | `laracore` |
| `getlaraplate/laraai` | `laraai`, `laracore` |
| `getlaraplate/laracms` | `laracms`, `laracore` |
| `getlaraplate/laracrm` | `laracrm`, `laracore` |
| `getlaraplate/laraerp` | `laraerp`, `laracrm`, `laracore` |
| `getlaraplate/larames` | `larames`, `laraerp`, `laracrm`, `laracore` |
| `getlaraplate/larasao` | `larasao`, `laracore` |
| `getlaraplate/larashop` | `larashop`, `laracms`, `laraerp`, `laracrm`, `larasao`, `laracore` |

Database drivers keep their own repository: the Db2 fork, `https://github.com/swolley/laravel-db2`, is added as
shown under [Database drivers](#database-drivers).

The modules carry release tags, so `minimum-stability` stays `stable` in your application: `composer require
getlaraplate/laracore` takes the latest tag. If you pick a module and miss the repository of another one, the
install command stops before `composer require`, names the package Composer could not find and prints the
`composer config` lines for the packages of the catalog that are not installed. Once the packages are on Packagist,
this section and those lines go away.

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

On Oracle the modules need Oracle 12.2 or newer and `ORA_MAX_NAME_LEN` 128, the default: see
[Database engines](#database-engines).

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

## Database engines

Laraplate runs on every engine Core configures a connection for. Each one below was proven on this branch by local
runs: the `engines` test group of the development host, a fresh application built with `scripts/fresh-app/build.sh`
and checked with `scripts/fresh-app/checks.php --all`, and the install on an existing database
(`--existing-db`, see [Moving an existing Laraplate application](#moving-an-existing-laraplate-application-to-a-clean-laravel-13-application)).
The workflows `engines.yml`, `fresh-app.yml` and `db2-luw.yml` of the development host run the same proofs on
GitHub Actions, but none of them has run there yet.

| Engine | Proven on | Needs |
|---|---|---|
| SQLite | the whole host suite, fresh application, existing database | nothing |
| MySQL | 8.4: engines group, fresh application, existing database | nothing |
| MariaDB | 11.4: engines group, fresh application, existing database | nothing |
| PostgreSQL | 16 with PostGIS 3.5: engines group, fresh application, existing database | PostGIS |
| SQL Server | 2022: engines group, fresh application, existing database | `pdo_sqlsrv` and the Microsoft ODBC Driver 18 |
| Oracle | 23 Free: engines group, fresh application, existing database | 12.2 or newer, `oci8`, `yajra/laravel-oci8`, Oracle Text |
| Db2 for LUW | not run: proven only by reading the code and by tests that pin the SQL | the `pdo_odbc` build and the fork above |
| Db2 for i | not run: experimental, see the Core README | the `pdo_odbc` driver and the fork above |

### PostgreSQL

Core's `places` migration runs `CREATE EXTENSION IF NOT EXISTS postgis`. The server needs PostGIS installed, and the
database user the right to create the extension, or the extension created beforehand.

### SQL Server

- The Laravel skeleton's `sqlsrv` connection has `trust_server_certificate` commented out. A server whose certificate
  the client does not trust, such as a self-signed one, needs it: set the key in the connection, or pass it in
  `DB_URL`, for example `sqlsrv://user:password@host:1433/laraplate?trust_server_certificate=true`.
- `is_deleted` is a persisted computed column, and a unique key over the rows that are not deleted is a filtered
  index. A SQL Server database migrated by an earlier Laraplate has `is_deleted` as a plain column and needs a
  rebuild: no migration converts it.
- SQL Server has no insert-or-ignore and binds at most 2100 parameters. Core inserts a missing row with a check and
  an insert in a transaction there, and `permission:refresh` compares the permission names in PHP.
- SQL Server refuses a cascading foreign key that gives a table a second cascading path, and one from a table to
  itself. Core emulates them with a disabled key and triggers, so a delete behaves as on the other engines. This holds
  for the application's own migrations too: a self-referencing `cascadeOnDelete()`, and the rename of a table or a
  column such a key uses, stop the migration with an error that says why. A database migrated by an earlier Laraplate
  has plain `no action` keys instead and needs a rebuild. The limits are in the Core README, *Microsoft SQL Server*.

### Oracle

- Oracle 12.2 or newer: the migrations give indexes and keys names longer than the 30 characters an older server
  accepts. `ORA_MAX_NAME_LEN` defaults to 128, the limit from 12.2. A database migrated with another value must keep
  it: the names a rollback looks for, of sequences and of indexes and keys named by default, are built with it.
- Oracle Text: Core's and CMS's migrations create `CTXSYS.CONTEXT` indexes for fuzzy search. The `slim` images of
  `gvenzl/oracle-free` leave Oracle Text out, and the migrations fail there with ORA-29833.
- `DB_SERVER_VERSION` defaults to `11g`. With it yajra/laravel-oci8 feeds each key from a sequence through a trigger,
  and the preflight accepts a `users.id` fed that way.
- yajra creates a boolean as `char(1)` and a date and time as `date`. The preflight and the users migration accept
  both on Oracle. A date and time with a precision, such as MES's millisecond columns, is a `timestamp(p)`: Core
  compiles it so, because a `date` holds whole seconds.
- Core sets the session's `NLS_TIMESTAMP_FORMAT` to `YYYY-MM-DD HH24:MI:SS.FF3`, so a timestamp keeps its
  milliseconds. Raw SQL and tools then print a timestamp with three digits, `2026-01-02 10:11:12.000`, and a `date`
  without them. A connection's own `sessionVars` or `session` entry for `NLS_TIMESTAMP_FORMAT` wins.
- yajra's `config/oracle.php`, the one `php artisan vendor:publish --tag=oracle` copies, sets
  `NLS_TIMESTAMP_FORMAT` to `YYYY-MM-DD HH24:MI:SS`, without a fraction. A connection configured from it refuses
  MES's milliseconds (ORA-01830) and reads them back without a fraction. Drop `NLS_TIMESTAMP_FORMAT` from the
  connection's `sessionVars` and `session`, or set it to `YYYY-MM-DD HH24:MI:SS.FF3`. A second connection
  configured from it, with the same credentials as the default, changes the default's format too: the driver gives
  both one session, and the format set last applies.
- `skip_session_vars` makes yajra set no session variable at all, so the database's own `NLS_TIMESTAMP_FORMAT`
  applies, which on a stock instance refuses Laravel's dates. Remove the key, or set the format on the database.
- The command warns, without stopping, when MES is installed and the default connection is Oracle with either
  setting.
- The application's own `config/database.php` must declare the `oracle` connection when it is the default: copy it
  from `vendor/getlaraplate/laracore/config/database.php`. The command prints it, see
  [`config/database.php`](#configdatabasephp).

### Db2

- `username` is `NOT NULL` on Db2 too. Db2's schema grammar cannot change a column, so the users migration runs
  `ALTER TABLE ... ALTER COLUMN username SET NOT NULL`.
- On Db2 for LUW a `REORG TABLE` follows, through `SYSPROC.ADMIN_CMD`, because the alter leaves the table
  reorg-pending. The REORG commits the work done so far: the migration is not atomic there. If it fails after the
  REORG, run `php artisan migrate` again: every step checks what is done, so the rerun completes it, and a rollback
  after it drops only what the migration added.
- Db2 for i needs no REORG.
- No Db2 server was available for this branch. The Db2 paths are proven only by reading the code and the driver, and
  by tests that pin the SQL in the default suite. `db2-luw.yml` runs them on a real Db2 for LUW once GitHub Actions
  runs.

## Run `--pretend` first

On an existing application, start with:

```bash
php artisan laraplate:install --pretend
```

It runs the preflight and the module choice, then prints everything a real run would do: the `composer require`
command, the diff of each file it would change or publish, the commands it would run, the instructions it would
print, and the number of users that would get a username. It writes nothing and runs no `composer require` and no
`php artisan` child process. The only command it may start is `composer show`, to read what a module that is not
installed yet requires. A module the run would require is not on disk yet, so the pretend run says it would enable
it once `composer require` has installed it.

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
- Without `--migrate`, when migrations are pending, it prints that they were not run and exits with a non-zero
  status. The application cannot load its users until they ran: see step 11 below.

A starter or a deployment script that installs without a terminal passes both flags:

```bash
php artisan laraplate:install --no-interaction --modules=cms,erp --migrate --patch-user
```

## What the command does, in order

On an application that already has users, run `php artisan down` first, and `php artisan up` once the migrations
ran. From the change to `App\Models\User` in step 4 to the migrations in step 11, the application cannot load its
users. The command says so when the users table has rows.

1. **Preflight.** The checks of the requirements above.
2. **Module choice.** A multiple-select prompt built from Core's `suggest`, with the installed modules preselected.
   Core is always installed. Each module a chosen one requires is added, with a line that names the chosen module
   that pulled it in and the chain, for example `Adding getlaraplate/laracrm: required by getlaraplate/larames
   through getlaraplate/laraerp.` A module left out is not disabled: see
   [Requiring the packages](#requiring-the-packages). A `getlaraplate/*` package required by a module that is not a
   module of Core's catalog stops the command before anything is installed.
3. **`composer require`.** The command prints the exact command for the packages not yet installed and asks before
   it runs it. When it fails, its output is shown once, as Composer wrote it, and the command names Composer's exit
   code and stops with a non-zero status. The running process then holds a stale autoloader, so the rest runs in a
   fresh `php artisan laraplate:install --continue` child process. The child gets the terminal when the platform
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
   non-zero status. So it does when its `scan` item cannot be changed automatically, for example a returned variable
   or a spread array: the message names the template to copy the four keys from. Every other existing file stays as
   it is, and the command prints what Laraplate needs from it, key by key. See
   [Configuration left to you](#configuration-left-to-you).
7. **Module statuses.** `modules_statuses.json` gets Core and the chosen modules set to `true`. Every other entry of
   the file is kept. An existing file is shown as a diff before it is written. `Modules/` is created for your own
   modules. When the `modules` table already exists, Core and the chosen modules are switched on in it too, and
   every other row is kept: see [The modules table](#the-modules-table).
8. **Composer scripts.** `@php artisan filament:upgrade` in `post-autoload-dump` and
   `@php artisan vendor:publish --tag=laravel-assets --ansi --force` in `post-update-cmd`, each only when missing,
   after a diff and a yes. A run without interaction prints the diff and writes nothing.
9. **Caches.** `bootstrap/cache/modules.php` is deleted, and `php artisan config:clear` and `php artisan route:clear`
   run. With the panel enabled, `php artisan filament:assets` publishes its stylesheet and scripts. A failure there
   is only a warning, and the command repeats it when the run ends, under "Laraplate is installed, with this left
   to do".
10. **Route clashes.** The routes are listed again, with Laraplate's. See [Route clashes](#route-clashes).
11. **Migrations.** When migrations are pending, as the exit code of `php artisan migrate:status --pending=1` tells,
    the command shows how many users will get a username and how many of them an id suffix, warns you to back up
    the database, and asks before `php artisan migrate --force`. The question defaults to no when users get a
    username, so that Enter does not change a production database, and to yes otherwise. With nothing pending it
    prints `Nothing to migrate`. Migrations declined or skipped while pending end the run with a non-zero status and
    repeat, under "Laraplate is not ready", that the application cannot load its users until you run
    `php artisan migrate`: step 4 already rebased `App\Models\User` on Core's User, which reads the columns the
    migrations add.
12. **Modules table.** After the migrations the choice of step 7 is written into the `modules` table, which the
    first migration creates. See [The modules table](#the-modules-table).

A step that cannot complete stops the command with a non-zero status and its reason.

### Running it again

The command is idempotent. A second run changes no file, asks nothing that is already done and runs no
`composer require` for installed packages. Run it again after a crash, after you applied a printed change by hand,
or to add a module later with `--modules=`.

Every run clears the configuration and route caches. When it found one, as on a production server after
`php artisan optimize`, it says so and repeats at the end to run `php artisan optimize` again.

A later run never overwrites a live row of the `modules` table. It switches Core and the modules it is given on, and
leaves every other row as it is. A module is never switched off by the command: one you leave out stays as the table
has it.

### The modules table

Once migrated, the `multi` activator reads the module statuses from the `modules` table, not from
`modules_statuses.json`. The command therefore writes its choice into the table too, and prints the rows it
changed, for example `Set in the modules table: CMS on, MES off`:

- Core and every chosen module on, with a new row or in the row they have. A chosen module switched off since, in
  the backoffice or with `module:disable`, is switched on again.
- A module on disk without a row gets one: each Laraplate module in `vendor/getlaraplate` and each of your own
  modules in `Modules/`. Its status is the one `modules_statuses.json` gives it, off when the file does not enable
  it.
- Every other row is kept as it is, its `url` included. The table, not the file, holds what `module:make`,
  `module:enable`, `module:disable` and the backoffice set: a module you switched in the backoffice keeps its
  status through every later run, unless you choose it again.
- When another process writes a row first, while the command runs, that row keeps its status, unless the command
  switches the module on.

Then it clears the statuses cache. On a first install the table is written after the migrations that create it; on
a later run, which adds a module with `--modules=`, before the caches are cleared, so the new module boots in the
child processes that follow. A module the table does not know yet, found later by the scan, gets the value of
`modules_statuses.json` when that file exists, and is on otherwise.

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

`cache.serializable_classes` must stay `null`, or be removed. Laravel 13's skeleton sets it to `false`, and the
command prints it:

```text
config/cache.php stays the application's. ... sets them otherwise or not at all: serializable_classes. ...
    serializable_classes => null
```

Laraplate caches models, collections of models, enums and dates: the MES device map, the dynamic entities, the
settings and others. With `false`, a store that serializes (Redis, database, file) reads each of them back in the
next process as `__PHP_Incomplete_Class`, and the code that reads it fails. The `array` store does not serialize,
which is why tests on it do not see this. An allow-list of classes is not offered: it would have to name every model
of every module and of the application, and every class a model may hold, such as its relations, dates, enums and
cast values, and one missed class breaks a read without an error at write time. `null` lets every class be
unserialized, as Laravel did before 13. Only what can write to the cache store can plant a payload there: keep the
store private to the application, with its own Redis database and password.

`session.serialization` stays yours. The skeleton sets `json`, the development host reads Laravel's default, `php`.
A clean install works with either. On a move from the development host, `json` cannot read the sessions the old
application wrote, so every user is signed out once at the cutover. To keep them signed in, set
`'serialization' => 'php'` in `config/session.php`; otherwise accept the one sign-out.

### `config/database.php`

Core's `config/database.php` adds the connections `oracle`, `db2` and `db2_luw`, and the Redis connections `cache`
(database 1), `queues` (2) and `sessions` (3). The module activator opens the default database connection and the
default cache store before Core's configuration is merged, and the Redis manager keeps the connections it read then.
So a connection that your default database connection, cache store, queue or session uses, or that a key the
command prints for `config/queue.php`, `config/cache.php` or `config/session.php` names, must be declared in your own
`config/database.php`. A connection Laraplate defines but you do not declare fails at its first use, for example
`Redis connection [queues] not configured` when a job is dispatched, or a 500 on the panel for `sessions`.

The command prints each such entry, ready to copy, already on the first run. On a stock Laravel 13 application,
which declares the Redis connections `default` and `cache`, that is `queues` and `sessions`. Add them to the `redis`
section, as the development host has them:

```php
        'queues' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_QUEUE_DB', '2'),
            'prefix' => env('REDIS_PREFIX', \Illuminate\Support\Str::slug((string) env('APP_NAME', 'laraplate')) . ':queues:'),
        ],

        'sessions' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_SESSION_DB', '3'),
            'prefix' => env('REDIS_PREFIX', \Illuminate\Support\Str::slug((string) env('APP_NAME', 'laraplate')) . ':sessions:'),
        ],
```

The development host's `cache` entry also sets `'prefix' => env('REDIS_PREFIX', ... . ':cache:')`, which the
skeleton's lacks: copy that line too when you move an application whose cache must survive.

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

The `auth` group shadows Laravel's `auth` alias. A route of yours with a bare `->middleware('auth')` therefore also
gets the session stack: `EncryptCookies`, `StartSession`, `PreventRequestForgery`, `SubstituteBindings` and
`auth.session`. Inside the `web` group nothing changes. Outside it, a stateless route, such as a POST of an API that
authenticates with a token, now answers 419 for want of a CSRF token. Give such routes the guard explicitly,
`auth:sanctum` or `auth:<guard>`, which the group does not catch.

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
- On Db2 the column is made `NOT NULL` too, with SQL, because Db2's schema grammar cannot change a column. On Db2
  for LUW a `REORG TABLE` follows, and it commits the work done so far: the migration is not atomic there. If it
  fails after the REORG, run `migrate` again: every step checks what is done, and the rerun completes it. See
  [Db2](#db2).
- The backfill compares names lowercase. The check made for a new user and the unique index follow the column
  collation: on MySQL a `_ci` collation treats `Anna` and `anna` as the same name, a `_bin` one does not.

A new user without a username gets the same rule. When another user takes the same name between the check and the
insert, the new user gets the `-{id}` form instead. A username given explicitly is kept, and a clash on it fails.

The migration also adds the validity columns `valid_from` and `valid_to`, with the soft delete and lock columns, when
the table lacks them. Each existing user's `valid_from` is its `created_at`, on every engine, or the time of the
migration when it has none. A `valid_from` the application had keeps its values.

## Rolling back the users migration

`php artisan migrate:rollback` of Core's users migration drops only what the migration added, and keeps every
column the application had before, with its data.

- Before it adds a column, the migration records it in the table `core_added_columns`, one row per table and column.
  A column already there is never recorded. A run that stops halfway leaves its records, so the rerun and the
  rollback still know the columns it added.
- The first run on the `users` table also writes a marker row, column `*`. A run that found every column in place,
  as on a table restored from another Laraplate database, and recorded none, still reads as recorded: its rollback
  drops nothing.
- A nullable `username` of the application, which the migration makes required, is recorded as `required`. The
  rollback makes it nullable again and keeps its values.
- The rollback drops the recorded columns, with the keys the migration gave them: the `license_id` foreign key and
  index, the `social_id` index, and the `users_username_UN` unique index. Then it deletes the table's records, and
  drops `core_added_columns` once it is empty.

Without a record, the rollback cannot tell. That is a database migrated before the records existed, with no
`core_added_columns` table, or one loaded from a schema dump, whose table holds no rows. The rollback then drops
`username` and the columns only Laraplate adds: `lang`, `timezone`, `last_login_at`, `license_id`, the two-factor
and social columns, `is_first_login`, `preferences` and `is_service_account`, with their keys. It keeps the soft
delete, lock and validity columns and `is_locked`, which the application may have had, and names them in a log
warning. Drop by hand the ones Laraplate added.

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
`Laraplate\` or `Laravel\Fortify\`, or a closure in a `getlaraplate` package, are compared again. A clash with a
route of another package, such as Filament or Horizon, is therefore reported only on the run that enables Laraplate:
fix it then, or list the routes yourself with `php artisan route:list`. URIs are compared without their parameter
names, so `users/{user}` and `users/{id}` clash. A route that Laraplate only moves is not a clash: the published
`config/horizon.php` moves Horizon's routes from `horizon/...` to `admin/health/horizon/...` with the same names and
controllers, and the old `/horizon` URIs are gone once the install ran. The routes are read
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

## Moving an existing Laraplate application to a clean Laravel 13 application

The case: an application that ran from the `laraplate` repository, with a database it migrated and seeded, moves to
a new application made with `laravel new`, which installs Laraplate through Composer on the same database. The install
finds every migration run, keeps every username, and leaves every row of the modules table as it was, except the
modules you name, which it switches on. The development host proves this on every engine it can run: see
[How the result is proven](#how-the-result-is-proven).

### 1. Back up

- Dump the database with the engine's own tool, and check that the dump restores.
- Keep a copy of the old application's `.env`.
- Keep a copy of the files the application stored, such as `storage/app`, and of your own code.
- Stop the queue workers, or Horizon, and let the queues drain. Put the old application down with
  `php artisan down`.

### 2. Write down what the install must keep

On the old application, before anything changes:

```bash
php artisan migrate:status --pending=1; echo "exit $?"
php artisan tinker --execute 'echo json_encode(DB::table("migrations")->orderBy("id")->get(["migration", "batch"])), "\n";' > migrations-before.json
php artisan tinker --execute 'echo json_encode(DB::table("core_modules")->orderBy("name")->get(["name", "is_active", "url"])), "\n";' > modules-before.json
php artisan tinker --execute 'echo json_encode(DB::table("users")->orderBy("id")->pluck("username", "id")), "\n";' > usernames-before.json
php artisan config:show session.cookie
```

- `migrate:status --pending=1` must exit with 0: nothing pending. Run `php artisan migrate` on the old application
  first otherwise.
- The Laraplate modules on in `modules-before.json` are the modules to install.
- Keep the session cookie name for step 4.

### 3. Create the application

```bash
composer create-project laravel/laravel:^13 my-app
cd my-app
```

`laravel new my-app` does the same; choose no starter kit, since a starter kit adds migrations of its own. The
skeleton generates its own `APP_KEY` and migrates its own SQLite file. Neither touches the old database, as long as
the shell sets no `DB_*` variable.

### 4. Carry the environment over

Replace the new `.env` with the old one, then run `php artisan config:clear`. These keys matter most:

- `APP_KEY`. With another key the encrypted columns, such as the two-factor secrets and the social tokens, and every
  session cannot be read.
- `APP_NAME`. The prefixes of the Redis connections derive from it when `REDIS_PREFIX` is unset.
- `APP_URL`, `APP_ENV`, `TRUSTED_PROXIES` and `FORCE_HTTPS`.
- The `DB_*` keys: `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, and `DB_URL`,
  `DB_PREFIX` and `DB_SCHEMA` where set. On Oracle keep `ORA_MAX_NAME_LEN` and `DB_SERVER_VERSION` at the values the
  database was migrated with.
- The `REDIS_*` keys, `CACHE_STORE`, `CACHE_PREFIX`, `QUEUE_CONNECTION`, `SESSION_DRIVER` and `SESSION_CONNECTION`.
  Keep `REDIS_PREFIX` as it was: unset, the `queues` and `sessions` connections use `<slug of APP_NAME>:queues:` and
  `:sessions:` in both applications, once step 8 declares them as the development host does. The skeleton's own
  `default` and `cache` connections fall back to `<slug of APP_NAME>-database-`, so what is kept there starts empty,
  unless you copy the host's `prefix` line of `cache`.
- `SESSION_COOKIE`, set to the name step 2 printed. Unset, the skeleton names the cookie
  `<slug of APP_NAME>-session` and the development host `<slug of APP_NAME, joined with _>_session`: with another
  name every user is signed out.
- The keys of the modules, such as those of search, indexing and embeddings: the old `.env` has them already.

### 5. Check the database connection

The new `config/database.php` is the skeleton's. Compare your connection with the old file and copy what your server
needs: the development host sets `timezone` on `mysql`, `mariadb` and `pgsql`, and `encrypt` and
`trust_server_certificate` on `sqlsrv`; the skeleton does not. On Oracle or Db2, require the driver and declare the
connection: see [Database drivers](#database-drivers) and [Database engines](#database-engines).

### 6. Require Laraplate

```bash
composer config allow-plugins.php-http/discovery true
composer config allow-plugins.wikimedia/composer-merge-plugin false
composer require getlaraplate/laracore getlaraplate/laracms getlaraplate/laraerp
```

Name Core and every module that is on in `modules-before.json`. Until a release carries this package layout, add
the path or VCS repositories first, as `scripts/fresh-app/build.sh` does.

### 7. Run the install with the same modules

```bash
php artisan laraplate:install --pretend --modules=cms,erp
php artisan laraplate:install --modules=cms,erp
```

Name the same modules as in step 6. A named module that is off in the table is switched on. A module you leave out
keeps its row, on or off: the install never switches a module off. The migration step prints `Nothing to migrate`,
and no user gets a username: they all have one.

The install changes `app/Models/User.php`, which now extends `Laraplate\Core\Models\User`. It publishes
`config/modules.php`, `config/filament-modules.php`, `config/horizon.php` and `config/laraplate.php`, creates
`Modules/`, deletes `bootstrap/cache/modules.php` and publishes the panel assets.

### 8. Apply what the install leaves to you

The install prints these, and the development host has them set. Apply each one as the old application had it:

- `config/database.php`: the Redis connections `queues` and `sessions`, which the skeleton does not declare, and
  `cache` when yours lacks it. The install prints each entry, and
  [`config/database.php`](#configdatabasephp) shows them. Without `queues` every job dispatch fails with
  `Redis connection [queues] not configured`; without `sessions` the panel answers 500.
- `config/queue.php`: `after_commit` true on the `database`, `beanstalkd`, `sqs` and `redis` connections, and the
  `redis` connection on `queues`. The skeleton has `false` and `default`. Its `retry_after` reads
  `REDIS_QUEUE_RETRY_AFTER`, which the old `.env` sets to 1000: keep that key. See
  [`config/queue.php`, `config/cache.php`, `config/session.php`](#configqueuephp-configcachephp-configsessionphp).
- `config/cache.php`: the `sessions` store on Redis, and `serializable_classes` set to `null` in place of the
  skeleton's `false`, or Laraplate's cached models read back broken.
- `config/session.php`: `connection` and `store` set to `sessions`. The skeleton has null. Set `serialization` to
  `php`, as the old application read it, or every user is signed out once: the skeleton's `json` cannot read the
  old sessions, even with the same cookie and `APP_KEY`.
- `bootstrap/app.php`: `throttleWithRedis()` outside the tests, and `web(append: ['auth.session'])`. See
  [`bootstrap/app.php`](#bootstrapappphp).
- `composer.json`: `@php artisan filament:upgrade` in `post-autoload-dump`. A run without interaction prints it and
  does not write it.
- `config/laraplate.php`: `panel.vite_theme` only once the theme is built. The development host sets
  `resources/css/app.css`; the published file has null, and null is the safe value: the panel then uses Filament's
  own styles. A theme set before it is built makes the panel answer 500 with `Vite manifest not found`. To carry the
  theme over: copy `resources/css/app.css`, and `vite.config.js` when yours differs from the skeleton's. Change each
  `@source` path of the CSS from `../../Modules/<Name>/...` to `../../vendor/getlaraplate/lara<name>/...`, for
  example `../../Modules/Cms/resources/views` to `../../vendor/getlaraplate/laracms/resources/views`. Run
  `npm install && npm run build`, check that `public/build/manifest.json` exists, then set `vite_theme`.

Then copy the files of your own the old application had and a stock one lacks. On the development host these are
`routes/api.php`, `lang/en`, `resources/lang/modules`, `resources/views/modules`, `resources/views/vendor`,
`public/flags`, `resources/swagger/App-swagger.json`, `config/cors.php` and `config/sanctum.php`: copy the ones you
use.

Copy the stored files, backed up in step 1: `storage/app` with `media`, `public` and the imports, into the new
application's `storage/app`. The `media-library` disk is `storage/app/media` in both applications, so without them
every media URL answers 404. When the old application had a `public/storage` link, run `php artisan storage:link`.

Copy your own modules, the ones of the application and not the eight Laraplate ones, from the old `Modules/` into
the new `Modules/`, with their entries of `modules_statuses.json`, then run `composer dump-autoload`. Their rows of
the modules table are kept, on or off, but without their code they load nothing.

### The stock migrations count as run

The skeleton's three migrations have the names the development host's have:
`0001_01_01_000000_create_users_table`, `0001_01_01_000001_create_cache_table` and
`0001_01_01_000002_create_jobs_table`. The new application sees them as run, but their content differs, so a database
the development host migrated and one a clean application migrated do not have the same schema:

- the host's migrations use the `CoreTables` table names and `declare(strict_types=1)`;
- `cache.expiration` and `cache_locks.expiration` are `bigInteger()->index()` in the skeleton, `integer` on the host;
- `jobs.attempts` is `unsignedSmallInteger` in the skeleton, `unsignedTinyInteger` on the host;
- `failed_jobs.connection` and `failed_jobs.queue` are `string` with an index on `connection, queue, failed_at` in
  the skeleton, `text` with no index on the host.

The moved application keeps the host's schema. Nothing reruns these migrations, and nothing needs to.

### 9. Check the result

In the new application, with the same commands as step 2:

```bash
php artisan migrate:status --pending=1; echo "exit $?"
php artisan tinker --execute 'echo json_encode(DB::table("migrations")->orderBy("id")->get(["migration", "batch"])), "\n";' > migrations-after.json
php artisan tinker --execute 'echo json_encode(DB::table("core_modules")->orderBy("name")->get(["name", "is_active", "url"])), "\n";' > modules-after.json
php artisan tinker --execute 'echo json_encode(DB::table("users")->orderBy("id")->pluck("username", "id")), "\n";' > usernames-after.json
diff migrations-before.json migrations-after.json
diff modules-before.json modules-after.json
diff usernames-before.json usernames-after.json
```

- `migrate:status --pending=1` exits with 0: nothing is pending.
- The three `diff` commands print nothing: the same migrations in the same batches, the same module rows with the
  same statuses and urls, and every username kept. A module you named that was off shows as switched on, and nothing
  else.
- Open the panel at `/admin`, or the path of `laraplate.panel.path`, and sign in as before.

Then switch over:

- Point the web server at the new application.
- Point the `schedule:run` cron entry at the new application's `artisan`. Core schedules jobs of its own, which
  stop without a warning while the cron runs the old path.
- Point the supervisor programs of Horizon or of the workers at the new application, and start them.
- Run `php artisan optimize` as a production deploy does: it caches the configuration, the routes, the events and
  the views, and Filament's components. Run it again after each change to `config/` or the routes.
- Run `php artisan up` in the new application if you put it down. The old application stays down.

### How the result is proven

The development host runs the same move in CI, with three scripts of `scripts/fresh-app/`:

1. `host-database.sh <snapshot-file>` migrates and seeds the database the environment names with the development
   host. It adds what an install from scratch never writes: two users with the same name, a modules row of an
   application module with a url, a url on the CMS row, and SAO and Shop switched off as from the backoffice. Then it
   writes a snapshot: the `migrations` rows, every column of the modules rows, the usernames, and the schema of the
   `users` and modules tables.
2. `build.sh <target-dir> --modules=cms,sao` creates a stock Laravel 13 application on the same database, requires
   the eight packages and runs `laraplate:install --no-interaction --modules=cms,sao --migrate --patch-user`.
3. `checks.php <target-dir> --all --existing-db=<snapshot-file> --modules=cms,sao` checks that the snapshot is a fair
   test, that the install ran no migration, that every modules row is identical in every column except SAO, which
   it switched on, that Shop stays off, that every username and the schema of both tables are kept, and that
   `migrate:status --pending=1` shows nothing pending, then the checks of a fresh application.

`fresh-app.yml` runs it on SQLite as the `existing-db` scenario, and `engines.yml` as the `existing-db` proof on
MySQL, MariaDB, PostgreSQL, SQL Server and Oracle. Locally all ten checks pass on all six engines; Db2 has no such
run. On GitHub none of the workflows has run yet.

## Troubleshooting

- **The modules are not loaded.** Check the `scan` of `config/modules.php` and `modules_statuses.json`, then run
  `php artisan config:clear`.
- **The modules follow `modules_statuses.json`, not the `modules` table.** With the `multi` activator, a database or
  Redis error while the activator checks the `modules` table does not stop the boot: the statuses file is read
  instead. It is reported once per process:
  - a log warning, `The modules table could not be checked, so the module statuses are read from the statuses
    file.`, followed by the error class and its message;
  - the event `Laraplate\Core\Events\ModuleActivatorFellBack`, with the properties `exceptionClass` and `message`,
    dispatched once the application has booted, so a listener registered during the boot receives it. A listener
    runs during a degraded boot: it must not rely on the database, the cache, Redis or a queue on them. One that
    throws is logged by its exception class, and the boot goes on.

  The message has its credentials masked with `***`: every password of the database and Redis configuration, at
  any depth, every DSN pair whose key ends in `password` or `pwd`, and the user information of every URL. Usernames
  are kept.
- **"Laraplate registered after nwidart/laravel-modules, so the module activator could not read the cache or the
  modules table."** A console command prints it on stderr when `nwidart/laravel-modules` registered before Redis or
  the cache. Core's bootstrap provider registers them first only because Composer sorts `getlaraplate/laracore`
  before `nwidart/laravel-modules` in `vendor/composer/installed.json`. Register Redis and the cache yourself in a
  `beforeBootstrapping(RegisterProviders::class, ...)` hook in `bootstrap/app.php`, as the development host does.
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
