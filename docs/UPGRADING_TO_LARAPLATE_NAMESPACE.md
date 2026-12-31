# Upgrading to the Laraplate namespace

<!-- rename-module-namespace: skip-file -->

This release moves Laraplate's eight modules from the `Modules` root namespace to `Laraplate`:

| Before | After |
|---|---|
| `Modules\Core` | `Laraplate\Core` |
| `Modules\CMS` | `Laraplate\CMS` |
| `Modules\AI` | `Laraplate\AI` |
| `Modules\ERP` | `Laraplate\ERP` |
| `Modules\MES` | `Laraplate\MES` |
| `Modules\SAO` | `Laraplate\SAO` |
| `Modules\Shop` | `Laraplate\Shop` |
| `Modules\CRM` | `Laraplate\CRM` |

Only the root changes. Module names, table names, configuration keys, class names, routes and the Swagger documents
stay the same. How code finds a module's namespace now, and how old names stay loadable, is in
`Modules/Core/docs/rag/MODULE_NAMESPACES_DEVELOPER.md`.

The database stores class names, so this upgrade cannot go out like an ordinary release. Follow the order below.

## What stays the same for your application

- Your own code under `App\*` and your own Nwidart modules under `Modules\*` keep working. The migrations and the
  legacy alias leave their classes and their stored names alone, also for a module of yours named like a Laraplate
  module (for example your own `Modules\Shop` while Laraplate's Shop is not installed).
- `config('modules.namespace')` stays `Modules`. `module:make` still generates your modules there.

## Before you start

Find the places in your own code and configuration that name a Laraplate class by its old name:

```bash
grep -rnE 'Modules\\+(Core|CMS|AI|ERP|MES|SAO|Shop|CRM)([^A-Za-z0-9_]|$)' app bootstrap/app.php bootstrap/providers.php config database routes .env .env.*
```

The environment files count: `AUTH_MODEL`, `PERMISSION_MODEL` and `ROLE_MODEL` take a class name, read by Core's
`config/auth.php` and `config/permission.php`. A value such as `AUTH_MODEL=Modules\Core\Models\User` still loads
through the alias, but the configuration keeps the old string, and code that compares it with a discovered class,
such as the dynamic entities, no longer finds it: `users` can then match two models. Update these variables in every
`.env` your deploy uses, the server's included, with the code at step 3.

Add the directories of your own modules under `Modules/`, not those of Laraplate's modules, whose changelogs and
dated plans keep the old names on purpose. Leave out the hits that belong to a module of your own named like a
Laraplate one. Update the rest in the code you deploy at step 3.

The host ships the script that did the rename, `scripts/rename-module-namespace.php`. Run it with
`--dry-run --list <directory>` first. It renames every `Modules\<Name>` of the eight names without asking which
module is installed, so do not run it on a directory that holds a module of yours named like a Laraplate one.

One place cannot wait for the legacy alias, because it loads before Core registers it. If it still names an old
class, the application does not boot:

- the activator classes in `config/modules.php`: `Modules\Core\Helpers\ModuleDatabaseActivator` and
  `Modules\Core\Helpers\ModuleMultiActivator` become `Laraplate\Core\Helpers\...`. Nwidart builds the activator
  before any module provider registers.

The user model, `App\Models\User` or whatever `auth.providers.users.model` names, boots even when it still extends,
implements or uses (as a trait) a Core class by its old name, such as `Modules\Core\Models\User`: Core registers
the alias before it checks the user class. Update it to `Laraplate\Core\...` all the same.

An application module whose service provider extends Core's `ModuleServiceProvider` and calls or overrides its
protected `inspectFolderCommands(string $commandsSubpath): array` must rename it: the method is now
`commandClassesIn(string $commandsSubpath): array`, with the same signature.

Everything else that still names an old class loads through the alias, but the alias goes away in a later major
version. Code that compares a class name as a string (`$model->getMorphClass() === 'Modules\Core\Models\User'`)
breaks at once: `::class`, `get_class()` and `getMorphClass()` now return the new name.

The same change reaches whatever reads a class name outside the code. After the upgrade, morph types read through
the API (`model_type`, `versionable_type` and the like), the `aggregate_type` of the outbox events an application's
`OutboxPublisher` emits, and the Horizon tags of a model (`Modules\CMS\Models\Content:5`) carry
`Laraplate\<Name>\...`. Tell the subscribers, integrations and monitors that match on the old strings. Filament
keeps a table's persisted filters under a hash of its Livewire class, so each user finds them reset once.

Update `laraplate-importers` to the release that matches this one, if you use it.

## The upgrade, step by step

1. **Back up the database.**
2. **Turn maintenance mode on, let the queues drain, then stop the workers and Horizon.**
   `php artisan down`. A worker does not take jobs while the application is down unless it runs with `--force`
   (Horizon: the supervisor's `force` option). Drain each queue with
   `php artisan queue:work <connection> --queue=<queues> --force --stop-when-empty`, then stop the workers and
   Horizon (`php artisan horizon:terminate`). A job still queued after the deploy runs all the same: Core's queue
   handler rewrites the old class names inside a queued command, private properties included, when a worker takes
   it, on every queue driver, and also when a job of `failed_jobs` is retried. The later links of a `Bus::chain`
   are not covered, so let running chains finish. Draining still keeps the deploy simple.
   Finish or cancel a running embedding model switch first: `php artisan ai:embeddings:status` must show the status
   `idle` (`php artisan ai:embeddings:switch --abandon` cancels one). Its plan, kept in `core_settings`, names the
   models by class and is not rewritten, so a switch running across the upgrade drops the completions of its queued
   chunks and restarts its walk, at worst until it fails a phase and needs `--resume`.
3. **Deploy the code and run `composer install`.** Composer reads the new `Laraplate\<Name>\` autoload entries of
   each module. Deploy your own updated code (see Before you start) in the same step. Composer's scripts delete the
   cached configuration, `bootstrap/cache/config.php`; a pipeline that runs `composer install --no-scripts` must
   delete that file by hand, because a cached configuration that names the old activator classes stops every
   `artisan` command, `optimize:clear` included, from booting.
4. **Clear the caches.** `php artisan optimize:clear` clears the configuration, application cache, compiled
   classes, events, routes, views and Filament's cached components. The application cache must be flushed: cached
   objects carry old class names, and nothing rewrites them; an object with private properties would come back
   without them. Sessions are not rewritten either: if your application keeps objects of Laraplate classes in the
   session, flush the sessions too (with the database driver, empty the `sessions` table); users then log in again.
   The list of active modules is cached in the store `modules.cache.driver` names,
   the default store when it is `null`; clear that store too if it is another one (`php artisan cache:clear <store>`).
   Nwidart's provider manifest, `bootstrap/cache/modules.php`, is rebuilt on its own when the provider classes
   change.
5. **Run the migrations.** `php artisan migrate --force`. They include the rewrite of stored class names, described
   below. On a large `core_versions` table this step takes time.
6. **Update published configuration files that name a class**, or leave them to the legacy alias (except
   `config/modules.php`, see Before you start). Core's `media-library.php`, `permission.php`, `search.php`,
   `logging.php` and `versionable.php` name classes, and so does SAO's configuration (its external drivers). Compare your published copies
   with the module files, or run the grep of Before you start on `config`. Check `AUTH_MODEL`, `PERMISSION_MODEL`
   and `ROLE_MODEL` in `.env` too, see Before you start.
7. **Search indexes.** No rebuild is needed for the rename: index names come from table names, not class names.
   Cache keys come from table names too.
8. **Restart the workers and Horizon. Turn maintenance mode off** (`php artisan up`). Users with a page open across
   the deploy should reload it: Livewire snapshots in the browser hold component class names.

If you cache the configuration in production (`php artisan optimize`), do it after step 6.

## What the migrations rewrite

Three data migrations, one per module that owns a column holding class names. No AI, MES, SAO, Shop or CRM column
stores a class name, so those modules have none.

- `Modules/Core/database/migrations/2026_12_19_100000_rename_stored_core_class_names.php`
- `Modules/CMS/database/migrations/2026_12_19_100000_rename_stored_cms_class_names.php`
- `Modules/ERP/database/migrations/2026_12_19_100000_rename_stored_erp_class_names.php`

String columns, rewritten value by value:

| Table | Columns | Migration |
|---|---|---|
| `core_versions` | `versionable_type` | Core |
| `core_versions_sets` | `root_type` | Core |
| `core_versions_epochs` | `root_type` | Core |
| `core_seed_runs` | `node` (seeder classes, read by `db:seed --resume`) | Core |
| `core_model_embeddings` | `model_type` | Core |
| `core_record_origins` | `referable_type` | Core |
| `core_outbox_events` | `aggregate_type` | Core |
| `core_modifications` | `modifiable_type`, `modifier_type` | Core |
| `core_approvals` | `approver_type` | Core |
| `core_disapprovals` | `disapprover_type` | Core |
| `vend_media` | `model_type` | Core |
| `vend_model_has_roles` | `model_type` | Core |
| `vend_model_has_permissions` | `model_type` | Core |
| `notifications` | `notifiable_type`, `type` (skipped when the table does not exist) | Core |
| `personal_access_tokens` | `tokenable_type` (skipped when the table does not exist) | Core |
| `core_taggables` | `taggable_type` | CMS |
| `erp_journal_entries` | `reference_type` | ERP |
| `erp_stock_movements` | `source_type` | ERP |
| `erp_stock_reservations` | `source_type` | ERP |

An installation that still has a `cms_taggables` table keeps the old names in it. Nothing reads that table: see
`UPGRADING_TAGS_TO_CORE.md`.

JSON columns, rewritten document by document, by `id`, in chunks of 200 rows:

| Table | Columns | What they hold |
|---|---|---|
| `core_acls` | `filters` | the `morph_types` of an ACL filter, such as the CMS anonymous-reader ACL every install seeds |
| `core_versions` | `contents`, `original_contents` | the attributes a version kept, including a versioned `*_type` and a versioned JSON attribute such as the ACL `filters` above |

What is rewritten:

- A class name of one of the eight Laraplate modules, in three spellings: one backslash (`Modules\CMS\Models\Content`,
  a plain value), two (`Modules\\CMS\\Models\\Content`, a JSON string) and four (`Modules\\\\CMS\\\\Models\\\\Content`,
  a JSON string inside a JSON string, such as the `filters` of an ACL kept in `core_versions.contents`).
- Any text in the version history that reads as such a name, not only class names: `core_versions.contents` and
  `original_contents` are rewritten whole, so an article body or a code block kept in a version that mentions
  `Modules\Core\Models\User` reads `Laraplate\Core\Models\User` afterwards, while the live row keeps the old text.
  Restoring that version writes the new name into the text.
- Only for a Laraplate module that is installed under the new root. Names of a module of yours under `Modules`, of
  your `App\*` classes (`App\Models\User` in the permission pivots stays as it is) and opaque labels such as the
  ERP `fx_revaluation` are left alone.

What is never rewritten:

- A value that carries PHP-serialized data. A longer name would break the length prefix of the serialized token
  and make the value unreadable. This covers `jobs.payload`, `failed_jobs.payload`, `job_batches.options`, the
  database `cache` and the `sessions` payload. A queued command keeps its old names in the table and is rewritten
  when a worker takes it (see step 2); the cache and the sessions are flushed (see step 4); the rest loads through
  the legacy alias. A JSON document in which any part looks serialized is left unchanged as a whole: the Core
  migration logs a warning with the table, the column and the number of such documents.
- Columns that hold no class name: `core_outbox_events.event_type` (a label), `core_search_query_stats.model` (a
  table name), `core_cron_jobs.command` and `core_settings.action_command` (Artisan signatures), and
  `core_modifications.modifications` (no approvable model has a class-name attribute today).

### Running them again is safe

The migrations are idempotent: a second run finds nothing left to change. On a fresh database they change nothing.

A database that ran a pre-release build of this work has run them already, under the file names
`2026_12_19_000000_rename_stored_*_class_names.php`. The release names them `2026_12_19_100000_...`, so `migrate`
runs them again. That is harmless, because they are idempotent. The rows of the old file names stay in the
`migrations` table.

### Time cost

Each column is filtered with `LIKE '%Modules%'`. The leading wildcard defeats any index, so every listed column is
read in full. On `core_versions` that means three full scans (`versionable_type`, `contents`,
`original_contents`), and an `UPDATE` by key for each version document that changes. A string column is not
processed in chunks: its distinct values holding the root are read at once, and each one that changes gets one
`UPDATE` over all its rows, which on a large table touches many rows in one statement. On a large history this takes
a while. Run the migrations in maintenance mode, as step 2 says, and time them on a restored backup first.

On PostgreSQL and SQL Server Laravel runs each migration inside a transaction, so a failed migration leaves its
tables as they were. On MySQL, MariaDB, SQLite and the other drivers it does not: the rows rewritten before a failure stay
rewritten. Either way, run `php artisan migrate` again once the cause is fixed; it carries on from where it is.

### Unique-key collisions

The rewrite does not merge duplicates. If a row with the old spelling of a name and a row with the new spelling
would become identical under a unique key, the `UPDATE` fails with the database's unique-constraint error and the
migration stops. These are all the unique and primary keys of Core, CMS, ERP and the host that contain a rewritten
column:

| Table | Key | Columns |
|---|---|---|
| `vend_model_has_roles` | primary | role, `model_id`, `model_type` (and the team key with teams) |
| `vend_model_has_permissions` | primary | permission, `model_id`, `model_type` (and the team key with teams) |
| `core_taggables` | primary | `tag_id`, `taggable_id`, `taggable_type` |
| `core_seed_runs` | unique | `run_id`, `node` |
| `core_versions_epochs` | unique | `root_type`, `root_table`, `fingerprint` |
| `core_record_origins` | unique | `referable_type`, `source_key`, `external_id` |
| `core_approvals` | unique | `modification_id`, `approver_id`, `approver_type` |
| `core_disapprovals` | unique | `modification_id`, `disapprover_id`, `disapprover_type` |

This cannot happen when the steps are followed: nothing writes a new name before the migrations run, and the
application is in maintenance. It can happen when the new code wrote before the migrations ran (served traffic,
ran a job or a command), or after a partial rollback.

To recover from a collision in any table but `core_versions_epochs`, find each pair and keep one row, then run
`php artisan migrate` again. For a pivot both rows are the same link, so delete the old-spelled one.

`core_versions_epochs` needs its own recovery. An epoch is keyed by the class name of its root, so the first
versioned save of the new code before the migrations creates an epoch under the new name next to the old one, with
the same table and fingerprint. An epoch cannot be deleted while a version points at it: `core_versions.epoch_id`
references the epoch and refuses the delete. The new-spelled epoch usually has versions already, those of the saves
made under it, so move them to the old epoch before deleting it:

1. Find the pairs: rows with the same `root_table` and `fingerprint` whose `root_type` is the old and the new
   spelling of the same class.

   ```sql
   SELECT e.id, e.root_type, e.root_table, e.fingerprint
   FROM core_versions_epochs e
   JOIN (
       SELECT root_table, fingerprint FROM core_versions_epochs
       GROUP BY root_table, fingerprint HAVING COUNT(*) > 1
   ) d ON d.root_table = e.root_table AND d.fingerprint = e.fingerprint
   ORDER BY e.root_table, e.fingerprint, e.id;
   ```

   Two different classes on one table can share a shape; leave such a pair alone.
2. For each pair, point the versions of the new-spelled epoch at the old one, then delete the new-spelled epoch:

   ```sql
   UPDATE core_versions SET epoch_id = <old epoch id> WHERE epoch_id = <new epoch id>;
   DELETE FROM core_versions_epochs WHERE id = <new epoch id>;
   ```
3. Run `php artisan migrate` again.

## Rollback

Jobs queued by the new code name the new classes, and the old code cannot load them. A rollback after traffic has
resumed loses those jobs unless the queues are drained first.

The same holds for the rows of `failed_jobs` and the session payloads the new code wrote: they can name new
classes. `queue:retry` on the old code fails for such a job, so retry the failed jobs on the new code before the
rollback, or delete the ones that failed after the upgrade one by one: `php artisan queue:failed` lists them with
their ids and failure times, `php artisan queue:forget <id>` deletes one. `php artisan queue:flush` would delete the
jobs that failed before the upgrade too, which the old code can still retry. Sessions may need a flush too: with the database driver, empty
the `sessions` table; otherwise clear the session store. Users then log in again.

The rewrite's `down()` restores the old names, but it only works while the new code is installed: the old code has
neither these migrations nor the classes they use. So roll the data back first, then the code.

**Does the database have both `core_taggables` and `cms_taggables`?** Then the tags have moved to Core since, and the
installed CMS no longer writes the old names back in `cms_taggables`. The older code would find no tags on any record,
without an error. First go back to the last release that had the tags in the CMS, see *Going back* in
`UPGRADING_TAGS_TO_CORE.md`, and do the steps below with that release.

1. Turn maintenance mode on. Drain the queues as in step 2, then stop the workers and Horizon. Retry the failed
   jobs, or forget those that failed after the upgrade.
2. With the new code still deployed, run the `down()` of the three migrations:

   ```bash
   php artisan migrate:rollback --force \
     --path=Modules/ERP/database/migrations/2026_12_19_100000_rename_stored_erp_class_names.php \
     --path=Modules/CMS/database/migrations/2026_12_19_100000_rename_stored_cms_class_names.php \
     --path=Modules/Core/database/migrations/2026_12_19_100000_rename_stored_core_class_names.php
   ```

   Without `--batch` this looks in the last batch of the `migrations` table. If other migrations ran after the
   upgrade, add `--batch=<n>` with the batch of the three rows. `--path` limits the rollback to these files; other
   migrations of the same batch are reported as not found and left in place. Roll those back as their own notes
   say.
3. Deploy the old code and run `composer install`. Put your own code and `config/modules.php` back to the old
   names.
4. Clear the caches again with `php artisan optimize:clear`: values cached by the new code name the new classes.
   Flush the sessions if users were logged in on the new code.
5. Restart the workers and Horizon. Turn maintenance mode off.

## The legacy alias

Core registers a fallback autoloader, `Laraplate\Core\Support\LegacyClassAutoloader`. When something asks for an
old class such as `Modules\Core\Models\User`, it aliases it to `Laraplate\Core\Models\User`, on demand. It covers
what the migrations do not reach: code and published configuration that name a class, and serialized values.
The alias alone cannot bring back the private properties of a serialized object, which PHP keys by the old class
name: Core's queue handler rewrites queued commands for that reason, and cached objects and sessions are flushed.

- It acts only for the eight Laraplate module names, and only when the installed module of that name is
  Laraplate's. A module of yours named like a Laraplate one keeps its classes.
- It cannot help a class needed before Core registers: the activator classes, see Before you start.
- It goes away in a later major version. Move your code and configuration to the new names now.
