<p>&nbsp;</p>
<p align="center">
	<a href="https://github.com/getlaraplate" target="_blank">
		<img src="https://raw.githubusercontent.com/getlaraplate/brand/main/logos/blueprint/core.svg" width="160" alt="LaraCore" />
    </a>
</p>
<p>&nbsp;</p>
<p align="center">
    <img src="https://img.shields.io/badge/Laravel-13.x-FF2D20?style=for-the-badge&logo=laravel&logoColor=white" alt="Laravel 13">
    <img src="https://img.shields.io/badge/PHP-8.5+-777BB4?style=for-the-badge&logo=php&logoColor=white" alt="PHP 8.2+">
    <img src="https://img.shields.io/badge/License-GNU_AGPL_v3-green?style=for-the-badge" alt="GNU AGPL v3 License">
</p>
<p>&nbsp;</p>

# Laraplate Core Module

> ⚠️ **Caution**: This package is a **work in progress**. **Don't use this in production or use at your own risk**—no guarantees are provided... or better yet, collaborate with me to create the definitive Laravel boilerplate; that's the right place to introduce your ideas. Let me know your ideas...

## Table of Contents

-   [Description](#description)
-   [Installation](#installation)
-   [Configuration](#configuration)
-   [Upgrade notes](#upgrade-notes)
-   [Features](#features)
-   [Scripts](#scripts)
-   [Contributing](#contributing)
-   [License](#license)

## Description

The Core Module contains all the necessary functionalities to build a new Laravel application.

## Documentation

-   [Graph system](docs/GRAPH_SYSTEM.md): CRUD-aligned graph expand/search/stats framework for every CRUD-resolvable entity.
-   [Event orchestration](docs/EVENT_ORCHESTRATION.md): cross-module indexing and moderation events.
-   Transactional outbox: durable cross-system integration events with an application-replaceable publisher and queued delivery.
-   [ACL system](docs/ACL_SYSTEM.md): permission and row-level access control behavior.
-   [CRUD system](docs/CRUD_SYSTEM.md): generic CRUD pipeline and API behavior, including the facets and the aggregate route.
-   [API access control](docs/rag/API_ACCESS_CONTROL.md): guards, the `expose_api` switch, token authentication, default roles, related-record visibility, media projection, personal tokens and service accounts.
-   [Dates and timezones](docs/rag/TIMEZONES_DEVELOPER.md): UTC storage and API, the per-user timezone, the Filament display timezone, the profile page and `DateFormatter`. The user-facing side is in [docs/rag/USER_PREFERENCES_USER.md](docs/rag/USER_PREFERENCES_USER.md).
-   [Module import framework](docs/IMPORT_FRAMEWORK.md): abstract command and neutral services for module-owned external importers.
-   [Plan status](docs/PLAN_STATUS.md): the `plan-status` script, its options, the git dates and the module rules.
-   [Installing Laraplate](docs/INSTALLING_LARAPLATE.md): requirements, the Composer plugins, `laraplate:install` and its options, the global helpers, the configuration left to the application, the username backfill and the database drivers.
-   [The install command](docs/rag/INSTALL_COMMAND_DEVELOPER.md): the bootstrap provider and the early providers, the step order, the contracts the tests fake, the user model patcher and the fresh-application CI job.
-   [Module namespaces](docs/rag/MODULE_NAMESPACES_DEVELOPER.md): the `Laraplate` and application roots, `IModuleNamespaceResolver`, the architecture gate, the vendor layout (names from `module.json`, the write guard, the Swagger paths), the legacy alias and the skip-file marker.
-   Personal data export: `privacy:export` and the classification of personal data, see "Exporting the personal data of a subject" in Configuration.
-   [Upgrading to the Laraplate namespace](docs/UPGRADING_TO_LARAPLATE_NAMESPACE.md): the upgrade order, the stored class names the migrations rewrite, and the rollback.
-   [Upgrading: the tags move from the CMS to Core](docs/UPGRADING_TAGS_TO_CORE.md): the order, the ids, the permissions to give again and the old class names.

## Installation

Core is a Composer package. In a Laravel 13 application:

```bash
composer config allow-plugins.php-http/discovery true
composer config allow-plugins.wikimedia/composer-merge-plugin false
composer require getlaraplate/laracore
php artisan laraplate:install --pretend   # on an existing application: see what would change
php artisan laraplate:install
```

`laraplate:install` checks the requirements, offers the optional modules from Core's `suggest` and requires them, publishes the configuration Laraplate needs, enables the module scan of `vendor/getlaraplate/*`, rebases `App\Models\User` on Core's `User`, runs the migrations and writes the chosen module statuses into the `modules` table. It prints, key by key, what the application's own configuration files take from Laraplate, without their values. Its options are `--modules=`, `--pretend`, `--migrate` and `--patch-user`; a run without interaction needs `--migrate --patch-user` to migrate and to patch the user model, and stops with a non-zero status when it cannot enable the module scan. Core declares 21 global helper functions that an application must not redeclare. The whole procedure, the configuration it leaves to the application and the username backfill are in [docs/INSTALLING_LARAPLATE.md](docs/INSTALLING_LARAPLATE.md); how the command is built is in [docs/rag/INSTALL_COMMAND_DEVELOPER.md](docs/rag/INSTALL_COMMAND_DEVELOPER.md).

The `laraplate` repository is the development host of the modules, where Core is a submodule under `Modules/`. It is not an install path.

### Microsoft SQL Server

The `sqlsrv` connection (`config/database.php`, `pdo_sqlsrv` and the ODBC Driver 18) runs every migration: `php artisan migrate:fresh` builds the whole schema. The `engines` test group and a fresh application build run on it. `insertOrIgnore` has no SQL Server grammar, so code that runs on every engine inserts a missing row through `Laraplate\Core\Database\InsertIfMissing`, which falls back to a check and an insert in a transaction there, as `ModuleDatabaseActivator` does. `is_deleted` is a persisted computed column there, and `liveUniqueIndex()` a filtered unique index.

SQL Server refuses two things the other engines accept, and the Core schema grammar (`Laraplate\Core\Database\SqlServer\SqlServerSchemaGrammar`, registered for the `sqlsrv` driver) handles them:
-   `restrict`, which it does not have, is written as `no action`;
-   a cascading action (`cascade`, `set null`) on a key that would reach a table by two paths or close a cycle (error 1785): a key to its own table, the two columns of a closure table, a table reached both directly and through another one. Such a key is emulated by `Laraplate\Core\Database\SqlServer\ForeignKeyEmulation`: the key is created `no action` and disabled, an `after delete` trigger `{key}_ad` on the parent deletes or nulls the children, and an `after insert, update` trigger `{key}_ck` on the child refuses orphans. Keys SQL Server accepts stay real cascading keys. Measured on 2026-12-17 with every native module enabled: 76 of 281 cascading keys are emulated and 205 are real. Both triggers read with the `readcommittedlock` hint, so under `READ_COMMITTED_SNAPSHOT` a child insert and a parent delete that run at the same time wait for each other, as they do on a real key.

`dropForeign`, `drop` and `dropIfExists` remove the triggers of an emulated key, and `Schema::enableForeignKeyConstraints()` keeps the emulated keys disabled, but it re-validates every other key and the emulated ones too before disabling them: it fails with error 547 if an emulated key has orphans. `Schema::disableForeignKeyConstraints()` and `withoutForeignKeyConstraints()` leave the emulation triggers on: orphans are still refused with 50547 and deletes still cascade.

An error that leaves an emulation trigger carries the number 50547. SQL Server rolls back the whole transaction on a trigger error, unlike a real key violation, which fails only the statement. The Core connection then refuses every statement, the commit and the end of `DB::transaction()` with `Laraplate\Core\Exceptions\SqlServerTransactionLostException`, until the caller rolls back to level 0. The caller cannot carry on in the same transaction after catching such an error: it has to roll back and start again.

Known limits of the emulation:

-   a disabled key is not trusted by the query optimizer, so it gives up the join elimination a trusted key allows;
-   a self-referencing `cascade` is refused at migration time with a `LogicException`, because it would need the database option `recursive_triggers`; a self-referencing `set null` is emulated;
-   schema introspection reports an emulated key's delete rule as `no action`;
-   an update of a parent column referenced by an emulated key is not checked (on the current schema only `ai_write_proposals.turn_id` to `ai_assistant_turns.id`, a uuid);
-   renaming a table or a column an emulated key depends on is refused at migration time with a `LogicException` (the triggers name tables and columns as text, and a stale name would fail the next parent delete with error 208, inside a lost transaction): drop the foreign key, rename, and add it back. It applies to a table that owns an emulated key or is referenced by one, and to a column that is part of one;
-   an emulated key declared with a cascading `on update` (`cascade`, `set null`, `set default`) is refused with a `LogicException`, because the update action would be lost once the key is disabled;
-   under `SNAPSHOT` isolation the hinted triggers were checked on 2026-12-17 and still refuse orphans and block a concurrent child insert against a parent delete, so it needs no extra care;
-   `db:copy` disables the triggers while it loads and enables them again. The keys stay disabled, so the copy does not report an orphan on an emulated key, as it does on a real one;
-   a SQL Server database migrated by an earlier Laraplate keeps its `no action` keys: no migration converts them, it needs a rebuild.

`DB_ENCRYPT` and `DB_TRUST_SERVER_CERTIFICATE` (set to `true` for a container with a self-signed certificate) are read from the environment.

### IBM Db2 for i

The `db2` connection (`config/database.php`) uses the `easi-power/laravel-db2` fork. It is registered only when `pdo_odbc` is loaded.

> **Status: experimental.** Connection, commit, rollback, the UTF-8 round trip, table creation, the catalog queries and `dropAllTables`/`dropAllViews` are verified on IBM i 7.5. The full Db2 test group (`composer test:db2`) has not passed on a real system yet: the only test instance available refuses `CREATE TRIGGER` (see the `ADDPFTRG` requirement below), and every migration with a soft delete creates one. The SQL of every Db2 arm is pinned by tests in the default suite, not by a run on IBM i. Do not run production on Db2 for i until that run is green.

To use it:

-   install unixODBC and the `pdo_odbc` PHP extension, and register the driver with unixODBC (`odbcinst -i -d -f /opt/ibm/iaccess/unixodbcregistration`);
-   do not load the `ibm_db2` extension in the same PHP: its Db2 CLI library takes over the ODBC calls of `pdo_odbc` and the connection fails with `SQL1013N`;
-   install the IBM i Access ODBC driver, an IBM download that is never committed to the repository;
-   create the library with `CREATE SCHEMA`, so its tables are journaled, and set `DB_SCHEMA` to it: on Db2 for i `DB_SCHEMA` is the library that holds the tables, while `DB_DATABASE` is the relational database (RDB) name from `WRKRDBDIRE`, or empty for the local one. The application's Db2 tests stop at once when `DB_SCHEMA` is empty. A library created with `CRTLIB` is not journaled and every write under `*CHG` fails with `SQL7008`: give it a `QSQJRN` journal (`CRTJRNRCV`, `CRTJRN ... MNGRCV(*SYSTEM) DLTRCV(*YES)`, `STRJRNLIB`);
-   grant the database user `*USE` on the trigger command, which IBM ships as `*PUBLIC *EXCLUDE` since the June 2024 PTFs (7.5 SJ00316, 7.4 SJ00351); without it the migrations that create triggers fail with `SQL0552`: `GRTOBJAUT OBJ(QSYS/ADDPFTRG) OBJTYPE(*CMD) USER(<user>) AUT(*USE)`;
-   keep the commit mode at `*CHG` (`DB2_COMMIT_MODE=2`) or stricter;
-   use the Redis queue (`QUEUE_CONNECTION=redis`, the `.env.example` default): the database queue works, but Db2 has no `SKIP LOCKED`, so its workers wait on each other's locks.

What differs on Db2:

-   Columns derived from other columns (`is_deleted`, `live_key`, the permission name parts) are plain columns kept by a pair of `BEFORE INSERT` and `BEFORE UPDATE` triggers (`<table>_<column>_insert_trigger` and `_update_trigger`; the permission name parts share one pair, `<table>_name_parts_insert_trigger` and `_update_trigger`), because Db2 has no expression-based generated columns and Db2 for LUW refuses `BEFORE INSERT OR UPDATE`. A write that bypasses the database (a copy at file level) does not run them. When `MigrateUtils` adds `is_deleted` to a table that has rows, an `UPDATE` after the triggers sets it on those rows, a soft-deleted row included. On Db2 for i the `is_deleted` update trigger fires on any update; on Db2 for LUW it is `BEFORE UPDATE OF deleted_at` (see below).
-   A unique key over live rows (`MigrateUtils::liveUniqueIndex()`) is a plain unique index over the key and `live_key`, a `BIGINT NOT NULL DEFAULT 0` column that is 0 on a live row and the row id on a deleted one, so deleted duplicates are accepted and a live duplicate is refused.
-   Reserved words used as column names (`position`, `type`, `value`, `locale` and others) are quoted, upper case, in the schema and in Laraplate's raw SQL.
-   Not supported: semantic and hybrid search (vector columns and indexes), full-text indexes, fuzzy indexes and spatial columns. Database search falls back to the portable `LIKE` match; `places` has no `geolocation` column and keeps the point in `latitude`/`longitude`, as on SQLite. Neuron's database chat and workflow stores write `ON CONFLICT` upserts that Db2 refuses: do not configure them on a Db2 connection.
-   Filament table search is made case-insensitive on Db2 (`LIKE` is case-sensitive there).

### IBM Db2 for LUW

**Experimental.** The `db2_luw` connection (`config/database.php`) runs the same application on Db2 for Linux, Unix and Windows through the `db2_expressc_odbc` driver of the `easi-power/laravel-db2` fork (`swolley/laravel-db2`, branch `laraplate`). It is registered only when `pdo_odbc` is loaded. Select it with `DB_CONNECTION=db2_luw`, or migrate into it with `--database=db2_luw`.

Settings of the connection: `DB_HOST`, `DB_PORT` (default `50000`), `DB_DATABASE` (the database name, for example `LARAPLAT`), `DB_USERNAME`, `DB_PASSWORD`, `DB_PREFIX`, `DB_SCHEMA` (the schema that holds the tables; the catalog stores names upper case and every catalog query upper-cases the configured one, so `laraplate` and `LARAPLATE` are the same schema), and `DB2_LUW_ODBC_DRIVER` (optional, see below). The database codeset must be UTF-8: the connection has no `ccsid`.

**Driver install.** `pdo_odbc` has to be built against IBM's public Data Server Driver for ODBC and CLI. Neither unixODBC nor `pdo_ibm` works:

-   through unixODBC the public `libdb2.so` is built without `ODBC64` (4-byte `SQLLEN`), and every NULL `VARCHAR` comes back with a garbage length;
-   `pdo_ibm` returns LOBs as lazy streams: a CLOB followed by another LOB reads empty and a stream read after `fetchAll()` (what Laravel does) crashes PHP. Laraplate's `json` and long text columns are CLOBs.

The build replaces the system `pdo_odbc` (a PHP has one), so one PHP configuration cannot serve Db2 for i (unixODBC with IBM i Access) and LUW at once. The recipe below matches the workflow `.github/workflows/db2-luw.yml`, which is defined but does not run while GitHub Actions is disabled on the repository; IBM binaries are downloaded, never committed:

```bash
# 1. the driver (a tarball; unpack it, keep the clidriver directory)
curl -fsSL -o odbc_cli.tar.gz https://public.dhe.ibm.com/ibmdl/export/pub/software/data/db2/drivers/odbc_cli/linuxx64_odbc_cli.tar.gz
mkdir ibm && tar -xzf odbc_cli.tar.gz -C ibm          # ibm/clidriver/lib/libdb2.so
export LD_LIBRARY_PATH="$PWD/ibm/clidriver/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"

# 2. pdo_odbc from the source of the running PHP version, the ibm-db2 flavour
git clone --depth 1 --filter=blob:none --sparse --branch "php-$(php -r 'echo PHP_VERSION;')" https://github.com/php/php-src.git
git -C php-src sparse-checkout set ext/pdo_odbc
cd php-src/ext/pdo_odbc
phpize
./configure --with-pdo-odbc=ibm-db2,"$PWD/../../../ibm/clidriver"
make CFLAGS="-O2 -Wno-int-conversion" -j"$(nproc)"      # -Wno-int-conversion: GCC 14 and later
# modules/pdo_odbc.so is the build; `php -m` must list PDO_ODBC and `ldd` must show libdb2.so
```

Load it instead of the system one. The workflow installs it next to the other extensions; on a developer machine, point `PHP_INI_SCAN_DIR` at a directory that holds copies of the system `conf.d` files except the one that loads `pdo_odbc`, plus one file named so it sorts last (for example `zz-pdo_odbc-ibm.ini`) with `extension=/path/to/php-src/ext/pdo_odbc/modules/pdo_odbc.so`, so the system PHP stays as it is. The name matters: this build brings IBM's Db2 CLI library, whose ODBC functions take over those of unixODBC for every extension PHP loads after it, and `pdo_sqlsrv` loaded after it crashes PHP at startup (`pdo_dbh_t was null`, segmentation fault); loaded after `pdo_sqlsrv`, both work. Laraplate does not use the `ibm_db2` extension: leave it unloaded, since it brings the same library and causes the same crash. With this build `DRIVER=` in the DSN is ignored, so `DB2_LUW_ODBC_DRIVER` may stay empty; it is needed only if you go through unixODBC with an `ODBC64` `libdb2o.so` (not in the public tarball). A path or a registered name (`{IBM DB2 ODBC DRIVER}`) goes into `DRIVER=` unchanged.

**Development database.** Db2 Community Edition runs in a container (about 1 GB of RAM; setup takes about 20 seconds after the image pull). The password below is a placeholder: generate your own and keep it out of the repository.

```bash
docker run -d --name laraplate-db2 --privileged -p 127.0.0.1:50000:50000 \
  -e LICENSE=accept -e DB2INSTANCE=db2inst1 -e DB2INST1_PASSWORD='<password>' \
  -e DBNAME=LARAPLAT -e ARCHIVE_LOGS=false -e AUTOCONFIG=false \
  icr.io/db2_community/db2:latest
docker logs -f laraplate-db2        # wait for "Setup has completed"

export DB_CONNECTION=db2_luw DB_HOST=127.0.0.1 DB_PORT=50000 DB_DATABASE=LARAPLAT \
  DB_USERNAME=db2inst1 DB_PASSWORD='<password>' DB_SCHEMA=LARAPLATE
php artisan migrate:fresh --seed --database=db2_luw
composer test:db2                   # the same environment
```

`migrate:fresh` drops every table of the schema, so point it at a dedicated one. Each `RefreshDatabase` or `migrate:fresh` rebuild takes about 9 to 12 minutes on LUW.

What differs on Db2 for LUW, on top of the Db2 for i list above:

-   **Derived columns.** `is_deleted` is kept by `NO CASCADE BEFORE INSERT` and `BEFORE UPDATE OF deleted_at` triggers. LUW refuses an unscoped `BEFORE UPDATE` trigger on a table that one ancestor reaches through two `set null` keys (`SQL20253N`), and an `AFTER` trigger that rewrites the row fails inside a `MERGE` (`SQL0907N`, every upsert); the `OF deleted_at` form is accepted in both cases. Consequence: an `UPDATE` that writes `is_deleted` without touching `deleted_at` is not corrected. Db2 for i keeps the unscoped triggers. The `live_key` update trigger is unscoped on both: a table with `MigrateUtils::liveUniqueIndex()` must not be reached through two `set null` keys on LUW.
-   **`ON DELETE SET NULL` keys.** LUW refuses some of them with SQLSTATE `42915`: a self-reference on a table that another table's delete cascades into (`SQL20255N`) and a key that closes a delete cycle (`SQL20254N`). The driver tries the real key first and, when LUW refuses it, creates it `NOT ENFORCED` with three triggers (`<key>_SN_DEL`, `_SN_INS`, `_SN_UPD`): a parent delete nulls the children, and an orphan insert or update fails with SQLSTATE `7F503` (not `23503`). Migrations keep a plain `nullOnDelete()`. Today three keys are emulated: `core_taxonomies.parent_id`, `cms_comments.parent_id` and `mes_machine_sources.active_config_id`; `Modules/Core/tests/Feature/Db2/Db2SetNullForeignKeyTest.php` proves the emulation on `core_taxonomies.parent_id` on a real LUW. Limits (details in the fork README, section *Db2 LUW*): the check is a trigger, so two concurrent transactions can leave an orphan; changing a parent's key is not checked; introspection reports the key as `NOT ENFORCED` with `NO ACTION`; drop such a key with `dropForeign()`, otherwise dropping one table leaves the other side's triggers inoperative.
-   **Unique keys over nullable columns.** LUW refuses a unique constraint on a nullable column (`SQL0542N`), so the driver creates a unique index with `EXCLUDE NULL KEYS` instead. LUW counts NULLs as equal in a unique index: a key made of a single nullable column takes any number of NULLs, but in a compound key a NULL beside a value is compared, so two rows with the same other columns and NULL collide. `unique(['name', 'deleted_at'])` therefore allows one live row per name, stricter than MySQL and PostgreSQL. Live unique keys use `live_key`, not this mechanism.
-   **Types.** `timestamp` and `dateTime` are `TIMESTAMP(0)` unless the blueprint asks for more (a bare `TIMESTAMP` is `(6)`, and a row written in the current second would compare as later than the `now()` the application binds). A `date` or `immutable_date` cast is stored as `Y-m-d` on every driver, by the base models (`Overrides\Model`, `Overrides\Pivot`, `User`, trait `StoresDatesInApplicationTimezone`), taken in the zone the value carries: a DATE column on LUW refuses a time part (`CLI0114E`). A column added `NOT NULL` without a default is added `with default` and the default is dropped again (`SQL0193N`). `->change()` is not supported by the Db2 grammar: fold the change into the create migration.
-   **JSON.** Path keys are bare (`$.meta.erp_role`), because LUW reads a quoted key as a name that includes the quotes. A key with whitespace, a dot or a quote cannot be addressed. `whereJsonContains()` and `whereJsonLength()` do not work on LUW yet.
-   **`truncate()`** compiles to `truncate table ... immediate` and must be the first statement of its unit of work: after any write in the same transaction LUW fails with `SQL0428N` (SQLSTATE `25001`) and the `QueryException` reaches the caller. Nothing turns it into a `DELETE`.
-   **Warnings.** The DSN carries `IgnoreWarnings=1`, because `pdo_odbc` raises every CLI warning as an exception (SQLSTATE `01003` on a `max()` over a nullable column). It also hides truncation warnings; override with `'odbc_keywords' => ['IgnoreWarnings' => 0]`.
-   **Dropped columns.** A dropped column leaves a LUW table reorg-pending, refusing inserts, deletes and new indexes (`SQL0668N` reason code 7). The driver follows every `dropColumn()` (a run of consecutive drops of one blueprint once) with `CALL SYSPROC.ADMIN_CMD('REORG TABLE ...')`, so a `migrate:rollback` leaves the users table, and every other table whose `down()` drops columns, usable. The REORG commits the open unit of work, so such a `down()` is not atomic on LUW: a failure after it leaves the earlier steps done.
-   **Triggers and indexes of `MigrateUtils`.** The `is_deleted` triggers and the validity indexes are commands of the blueprint that adds their columns (`Laraplate\Core\Database\BlueprintStatements` for the triggers), so they run after the table or column exists, inside a migration transaction or without one (`schema_transactions` off, `$withinTransaction = false`, a `Schema::create()` outside the migrator). The blueprint runs them as prepared statements; this is verified on LUW only, not on Db2 for i.
-   **`migrate:fresh`** drops foreign keys, then triggers, then tables, so no inoperative trigger is left behind (`SYSCAT.TRIGGERS.VALID = 'X'`). Catalog queries read `SYSCAT`, not `information_schema`.

Developer note: through `pdo_odbc` (as through Oracle) integer columns come back as strings. A model with `$incrementing = false`, whose key Eloquent does not cast, and any integer column compared strictly, need an `integer` cast.

## Keeping the `.env` aligned with `.env.example`

A `.env` starts from `.env.example`. When an update adds variables to the example, the `.env` files already deployed do not get them. Run, after every update and on the production `.env`:

```bash
php artisan env:fill
```

It lists the variables of `.env.example` that the `.env` does not define (a commented line counts as not defined, an empty `NAME=` as defined), autocompletes their names, asks the value of the one you pick (the example value is the default, the comments above it are the hint, secret names such as `*_KEY`, `*_SECRET`, `*_PASSWORD`, `*_TOKEN` are asked with a masked prompt) and appends it to the file at once. An empty name ends the loop. If anything was written to the application's own `.env`, it then offers to run `config:clear` and `config:cache`; do not leave a cached configuration on a machine that runs the test suite.

The prompts take one line: a value that spans several lines (a PEM key) is written by editing the file, because a paste is cut at its first line. A secret name (any underscore-separated word `KEY`, `SECRET`, `PASSWORD`, `PASS`, `TOKEN` or `CREDENTIAL`, so also `AWS_ACCESS_KEY_ID`) is asked masked.

`--file=` and `--example=` point it at another pair of files, for example a copy of the production `.env`; the cache question is then not asked. Without a terminal to ask on (`--no-interaction`, or standard input that is not a terminal, as in `ssh host 'php artisan env:fill'` without `-t`) it only reports how many variables are missing and exits with `1`. It writes through a symlinked `.env` (Deployer, Envoyer layouts) to the file the link points to, keeps the mode and, for a superuser, the owner of the file, and builds on what the file holds when it writes, so an edit made while a prompt is open is kept. Accepting the default offered writes the example's own text, so a `"${APP_NAME}"` reference stays one.

## Configuration

```env
#users
AUTH_MODEL=App\Models\User				#authentication model

#locking
LOCKIN_LOCK_VERSION_COLUMN=lock_version			#column name for the lock version
LOCKIN_LOCK_AT_COLUMN=locked_at					#column name for the lock date
LOCKIN_LOCK_BY_COLUMN=locked_user_id			#column name for the lock owner (a users.id)
LOCKIN_LOCK_UNTIL_COLUMN=locked_until			#column name for the lock deadline; null means it never lapses
LOCKING_LEASE_TTL=900							#lifetime in seconds of the lease an edit form takes
LOCKING_CAN_BE_UNLOCKED=						#comma separated list of classes exempt when the above is false

#database
DB_EMULATE_PREPARES=false						#pgsql: one round trip per query instead of prepare + execute
DB_SCHEMA=										#db2: the library (schema) that holds the tables; also the ODBC default library on Db2 for i (on Db2 for LUW the schema name, upper-cased for catalog queries)
DB2_DRIVER=db2_ibmi_odbc						#db2: driver of the db2 connection (db2_ibmi_odbc, db2_ibmi_ibm, db2_expressc_odbc)
DB2_ODBC_DRIVER={IBM i Access ODBC Driver}		#db2: name of the installed ODBC driver
DB2_COMMIT_MODE=2								#db2: ODBC CommitMode, 2 = *CHG (commitment control; use *CHG or stricter)
DB2_SERVER_VERSION=7.5							#db2: server version reported to the framework, spares a PDO server-version read
DB2_CCSID=1208									#db2: CCSID of new char, varchar, text, enum and set columns (1208 = UTF-8); lengths stay in bytes, so a multi-byte character takes more than one; empty leaves the system default
DB_TNS=											#oracle: TNS descriptor
DB_SERVICE_NAME=								#oracle: service name
DB_CHARSET=AL32UTF8								#oracle: client character set
DB_PREFIX=										#oracle and db2: table prefix
DB_SCHEMA_PREFIX=								#oracle: schema prefix
DB_EDITION=ora$base								#oracle: edition
DB_SERVER_VERSION=11g							#oracle: server version
DB_LOAD_BALANCE=yes								#oracle: load balancing
ORA_MAX_NAME_LEN=128								#oracle: longest identifier the server accepts; a database migrated with another value keeps it, or a rollback misses the names it made
REDIS_CACHE_DB=1								#redis: database of the `cache` connection Core defines
REDIS_QUEUE_DB=2								#redis: database of the `queues` connection Core defines
REDIS_SESSION_DB=3								#redis: database of the `sessions` connection Core defines
REDIS_PREFIX=									#redis: key prefix of the three connections; unset, each gets `<slug of APP_NAME>:cache:`, `:queues:` or `:sessions:`
MODULES_ACTIVATOR=multi							#module activator: multi (the modules table once it exists, else modules_statuses.json), database or file
DB2_LUW_ODBC_DRIVER=									#db2_luw: optional name of the ODBC driver; the ibm-db2 build of pdo_odbc ignores it, it is needed only through unixODBC with an ODBC64 libdb2o.so

#https
FORCE_HTTPS=false								#enables HTTPS
TRUSTED_PROXIES=								#comma separated proxy IPs trusted for the X-Forwarded-* headers (* = the calling IP); unset, Core leaves TrustProxies to the application. Set it behind a reverse proxy, or HTTPS requests build http URLs

#logging
GRAYLOG_LEVEL=error								#log level for graylog
GRAYLOG_URL=									#graylog url
GRAYLOG_PORT=12201								#graylog port

#permission
PERMISSION_MODEL=Laraplate\Core\Models\Permission	#permission model
ROLE_MODEL=Laraplate\Core\Models\Role				#role model
SUPERADMIN_ROLE=superadmin						#superadmin role name
ADMIN_ROLE=admin								#admin role name
GUEST_ROLE=guest								#guest role name
SUPERADMIN_USER=superadmin						#superadmin user name
ADMIN_USER=admin								#admin user name
GUEST_USER=anonymous							#guest user name

#queues
HORIZON_DOMAIN=									#horizon domain
HORIZON_PATH=									#horizon path
HORIZON_PREFIX=									#horizon prefix
REDIS_QUEUE_RETRY_AFTER=1000						#redis queue retry_after (seconds); must stay above the longest job and Horizon supervisor timeout (960), or a running job is handed to a second worker

#ai (deprecated - moved to AI module)
# AI configuration is now in the AI module. See Modules/AI/README.md for configuration.
# These variables are kept for backward compatibility but will be removed in future versions.
OPENAI_API_KEY=									#openai api key (deprecated - use AI module config)
OPENAI_API_URL=                                 #openai compatible api url (deprecated - use AI module config)
OPENAI_MODEL=                                   #openai model (deprecated - use AI module config)
OLLAMA_API_URL=                                 #ollama compatible api url (deprecated - use AI module config)
OLLAMA_MODEL="llama3.2:3b"						#ollama model (deprecated - use AI module config)

#search
SCOUT_DRIVER=typesense                          #actually supperted drivers with full functionalities (typesense, elasticsearch)
#embeddings are produced by the AI module: the model is the setting features.embeddings.model (provider:model), not an env var. Core has no vector settings: it defines the VectorProfile contract (IVectorProfileProvider) and vector search runs only when a module provides a profile (the AI module does, from features.embeddings.serving_model); without one, search is keyword-only.
SEARCH_ENGINE=elasticsearch						#default search engine
SEARCH_DATABASE_PG_TRGM_ENABLED=false             #enable PostgreSQL pg_trgm matching for the database Scout driver
SEARCH_ANALYZER_IT=italian                        #Elasticsearch analyzer for the it locale sub-field
SEARCH_ANALYZER_EN=english                        #Elasticsearch analyzer for the en locale sub-field
SCOUT_PREFIX=									#scout index prefix
SCOUT_QUEUE=true								#enable scout queue
SCOUT_QUEUE_NAME=indexing						#scout queue name
SCOUT_QUEUE_TRIES=3								#scout queue retry attempts (superseded by retryUntil while it is unexpired)
SCOUT_QUEUE_TIMEOUT=120							#scout queue timeout
SCOUT_QUEUE_BACKOFF=30,60,120					#scout queue backoff times
SCOUT_QUEUE_MAX_EXCEPTIONS=3					#real errors before an indexing job fails (rate-limit releases do not count)
EMBEDDINGS_QUEUE_RATE_PER_MINUTE=10				#embedding jobs per minute; raise for faster bulk backfills, keep low if the embedding service saturates
INDEXING_QUEUE_RATE_PER_MINUTE=300				#indexing jobs per minute for each worker process (production only)
INDEXING_QUEUE_GLOBAL_RATE_PER_MINUTE=1200		#indexing jobs per minute across all workers (production only)
BULK_INDEX_BATCH=100							#optimistic batch size for bulk (scout:import) reindexing; the adaptive batcher shrinks it when the engine strains
SCOUT_QUEUE_RETRY_UNTIL_MINUTES=720				#retry window; lets rate-limited indexing jobs wait for a slot instead of dying with MaxAttemptsExceeded
SCOUT_IDENTIFY=false							#identify user in search engine

#elasticsearch
ELASTIC_INDEX_PREFIX=						#elasticsearch index prefix
ELASTIC_QUEUE_CONNECTION=sync				#elasticsearch queue connection
ELASTIC_QUEUE=indexing					#elasticsearch queue name
ELASTIC_QUEUE_TIMEOUT=300					#elasticsearch queue timeout
ELASTIC_QUEUE_TRIES=3						#elasticsearch queue retry attempts
ELASTIC_CONNECTION=default						#elasticsearch connection name
ELASTIC_HOST=localhost:9200						#elasticsearch host
ELASTIC_RETRIES=3								#elasticsearch retry attempts
ELASTIC_TIMEOUT=60								#elasticsearch timeout
ELASTIC_CONNECT_TIMEOUT=10						#elasticsearch connection timeout
ELASTIC_SSL_VERIFICATION=true					#elasticsearch SSL verification
ELASTIC_USERNAME=								#elasticsearch username
ELASTIC_PASSWORD=								#elasticsearch password
ELASTIC_LOG_ENABLED=false						#elasticsearch logging enabled
ELASTIC_LOG_LEVEL=error							#elasticsearch log level
ELASTIC_RETRY_ON_CONFLICT=3						#elasticsearch retry on conflict
ELASTIC_BULK_SIZE=500							#elasticsearch bulk size
ELASTIC_SUPPORTED_MAJOR_MIN=8					#lowest supported elasticsearch server major version
ELASTIC_SUPPORTED_MAJOR_MAX=8					#highest supported elasticsearch server major version
ELASTIC_COMPATIBLE_WITH=						#HACK, testing only, not supported: major version the elasticsearch client announces (see below); empty = off
ELASTIC_SCOUT_DRIVER_REFRESH_DOCUMENTS=false	#elasticsearch scout driver refresh documents

#typesense
TYPESENSE_API_KEY=xyz							#typesense api key
TYPESENSE_HOST=localhost						#typesense host
TYPESENSE_PORT=8108								#typesense port
TYPESENSE_PATH=									#typesense path
TYPESENSE_PROTOCOL=http							#typesense protocol
TYPESENSE_CONNECTION_TIMEOUT_SECONDS=2			#typesense connection timeout
TYPESENSE_HEALTHCHECK_INTERVAL_SECONDS=30		#typesense healthcheck interval
TYPESENSE_NUM_RETRIES=3							#typesense number of retries
TYPESENSE_RETRY_INTERVAL_SECONDS=1				#typesense retry interval
TYPESENSE_INDEX_PREFIX=							#typesense index prefix
TYPESENSE_HOSTS=http://localhost:8108			#typesense hosts (comma separated)

#cache
CACHE_DURATION_SHORT=10							#short cache duration in seconds
CACHE_DURATION_MEDIUM=300						#medium cache duration in seconds
CACHE_DURATION_LONG=3600						#long cache duration in seconds

#app
APP_LOGO=										#application logo
APP_FAVICON=										#browser tab icon of the admin panel

#social login
FACEBOOK_CLIENT_ID=								#facebook client id
FACEBOOK_CLIENT_SECRET=							#facebook client secret
X_CLIENT_ID=									#x client id
X_CLIENT_SECRET=								#x client secret
LINKEDIN_OPENID_CLIENT_ID=						#linkedin openid client id
LINKEDIN_OPENID_CLIENT_SECRET=					#linkedin openid client secret
GOOGLE_CLIENT_ID=								#google client id
GOOGLE_CLIENT_SECRET=							#google client secret
GITHUB_CLIENT_ID=								#github client id
GITHUB_CLIENT_SECRET=							#github client secret
GITLAB_CLIENT_ID=								#gitlab client id
GITLAB_CLIENT_SECRET=							#gitlab client secret
BITBUCKET_CLIENT_ID=							#bitbucket client id
BITBUCKET_CLIENT_SECRET=						#bitbucket client secret
SLACK_CLIENT_ID=								#slack client id
SLACK_CLIENT_SECRET=							#slack client secret
SLACK_OPENID_CLIENT_ID= 						#slack openid client id
SLACK_OPENID_CLIENT_SECRET=						#slack openid client secret
SOCIALITE_REDIRECT= 							#socialite redirect
```

### The backoffice panel (`config/laraplate.php`)

Core ships the Filament backoffice panel (`Laraplate\Core\Filament\LaraplatePanelProvider`), registered only when `laraplate.panel.enabled` is true; it is off by default, so an application opts in. `laraplate:install` publishes `config/laraplate.php` with `laraplate.panel.enabled` true when the panel is accepted, and `laraplate.panel.default` true when the application has no panel of its own. `laraplate.panel.provider` must name `LaraplatePanelProvider` or a subclass of it, otherwise the boot stops with an `InvalidArgumentException`. The application's own `config/laraplate.php` wins for every key it sets:

```php
'panel' => [
    'enabled' => true,                       // register the panel
    'default' => true,                       // make it the application's default Filament panel
    'id' => 'admin',
    'path' => 'admin',
    'guard' => 'admin',                      // Core defines the `admin` and `api` guards
    'vite_theme' => 'resources/css/app.css', // the application's Vite theme entry, or null
    'provider' => App\Providers\MyPanelProvider::class, // optional: a subclass of LaraplatePanelProvider
],
```

The panel carries the plugins of every enabled module and discovers the application's own `app/Filament/Resources` and `app/Filament/Pages`. Its stylesheet and scripts live in `resources/dist/` and are published by `php artisan filament:assets` under the package name `getlaraplate/laracore` (`public/css/getlaraplate/laracore/admin-css.css`, `public/js/getlaraplate/laracore/sidebar-*.js`); the host commits them, as it does Filament's own.

**Who may do what.** Two permissions are needed, both on the guard `web` and through a role, as for the rest of the application. The entry: `default.users.backoffice`. The work: the permission of each table, `{connection}.{table}.{operation}`. `permission:refresh` creates both; the seeder gives the entry to the `admin` role of a new installation. A service account, the anonymous account and a token never enter.

| In the backoffice | Operation |
|---|---|
| see the menu entry, the list, the page of a record, the results of the global search | `select` |
| create, replicate | `insert` |
| edit, reorder, activate, translate, index again, send the link to choose a password | `update` |
| publish, freeze, unfreeze | `publish`, `lock`, `unlock` |
| delete, restore, delete for good | `delete`, `restore`, `forceDelete` |

The rows of a list, of the pages of a record and of the global search are those the ACLs of `select` leave, as in the CRUD. A table without a bin has no `delete`: its delete button asks `forceDelete`. A model with a policy that answers for an operation keeps the answer of the policy. The superadmin passes everywhere. A model without permissions, such as the licenses, is open to the superadmin only. Requests for approval are listed to who may `approve` the entity they are about, and to who sent them. A save is whole or nothing: what the lock or the rules of the model refuse leaves nothing written, and the page says why.

**What a permission on the table is not enough for.** These rules are of the models, so the backoffice, the CRUD, the API and an import answer the same. They do not bind the superadmin, nor the console and the jobs that run for nobody.

| To | One must |
|---|---|
| change of an account the name, the language, the timezone, the preferences | nothing more: `update` on the users is enough |
| change anything else of an account (e-mail, username, password, second factor, validity), its tokens, its passkeys; lock, unlock, delete, restore or revert it | be that person, or hold every permission the account holds, roles above its own included, each on the same guard. For a superadmin: be a superadmin |
| change the roles of an account | not be that person; for a superadmin, be a superadmin |
| give a role to a user, or take it | hold every permission of the role, those of the roles above it included; not one's own roles, never the role of the superadmin |
| give a permission to a role, or take it | hold that permission and all those of the role; not on a role one has |
| delete or restore a role | hold all its permissions; not a role one has |
| change the name, the guard or the parent of a role, the name or the guard of a permission, or delete a permission | be a superadmin |
| write an ACL that narrows one's own rows | be a superadmin |
| create, change, run or delete a cron job | be a superadmin |

The comparison is guard by guard: the same name on `web` and on `api` is two permissions. The `admin` role of a new installation holds none on `api`, so an account with a role on `api`, such as a service account, is managed by the superadmin until somebody is given that role too. Row filters are not compared. The link to choose a password goes to the address of the account, so it asks `update` alone.

**Pages and widgets.** `PhpInfo`, the health pages (cache, Horizon) and their widgets are for the superadmin; `PhpInfo` shows how PHP is built and configured, not the environment, the variables or the headers of the request. A page without `canAccess()`, a widget without `canView()` and a resource that extends `Coolsam\Modules\Resource`, or takes `canAccess()` from its trait, do not say who may open them: only the superadmin does, and the log names them once a day.

Details: [docs/rag/MODULE.md](docs/rag/MODULE.md) (Permissions of the backoffice).

### Elasticsearch client against a server of another major (hack, testing only)

The Elasticsearch client of the stack (`elasticsearch/elasticsearch` 9) writes `compatible-with=9` into the `Accept` and `Content-Type` headers of every request, and a server of major 8 refuses it with a `400 media_type_header_exception` ("Accept version must be either version 8 or 7, but found 9"). The supported setup is a server and a client of the same major.

`ELASTIC_COMPATIBLE_WITH=8` is a **hack for testing**: it rewrites that number in the outgoing headers (`Search\Support\ElasticsearchCompatibilityHeader`, a Guzzle middleware put on every client built by `Search\Support\ElasticClientBuilder`: the container's client and the Scout driver's, which creates and deletes the indexes), so the version 9 client can be tried against a version 8 cluster.

- **No guarantee.** Only the header changes. The requests are still those of the version 9 client, so a call that the server does not know still fails, a request that the server parses differently can misbehave, and a client update can break it. Nothing in the test suite runs against a real server of another major.
- **Not for production.** Use it on a development or test machine, to see whether an indexing or a search runs. For anything else use a server of the major of the client, or a client of the major of the server.
- **Off by default.** Empty or not a positive integer leaves the headers alone. It does not change `ELASTIC_SUPPORTED_MAJOR_MIN` and `_MAX`: the cluster must still be inside that range.

### Boot cost: module cache, translations and commands

A web request must not scan the filesystem at boot, and reads the active modules from the cache. The one query it can still run is the `hasTable()` catalog check of `ModuleDatabaseActivator::checkModulesTable()`, which asks the database whether `core_modules` exists.

- `modules.cache` (root `config/modules.php`): `enabled` (default `true`), `driver` (`null` = default cache store). The database activator reads the active modules through it, so a request does not query `core_modules`. Saving or deleting a `Module` record flushes it (`ModuleDatabaseActivator::flushStatusesCache()`). The activator's own key and lifetime come from `modules.activators.database.cache-key` and `cache-lifetime` (default 3600 seconds).
- `translations()` scans the language folders once per process for each argument combination. A language folder added while a worker runs appears after it restarts.
- Command schedules are registered only when the application runs in console. The command class list of each module is cached for an hour under a key that ends in the modification time of the module's command directory (`CacheManager::key('modules', 'commands', <Module>, <mtime>)`), so adding or removing a command file is picked up by Artisan at once, without a cache flush.

### Permission events (`permission.events_enabled`)

`config/permission.php` turns Spatie's `events_enabled` on. Core listens to the role and permission attach/detach events to drop the remembered permission existence and select decisions (`PermissionExistenceMemo`, `PermissionDecisionMemo`), so a grant or revoke is seen by the next hydration in the same process. Turning it off leaves those memos stale until the request or queued job ends. Details: [docs/rag/PERFORMANCE_TOOLKIT.md](docs/rag/PERFORMANCE_TOOLKIT.md).

### Search index existence memo

`scout.index_exists_ttl_seconds` (config key in `Modules/Core/config/scout.php`, default `3600`) is the number of seconds a confirmed-existing search index is remembered, per process and in cache, so saving a searchable model does not query the engine for the index each time. Creating or deleting an index (engine, `ElasticsearchService`, alias swap of a reindex) forgets that index's shared cache entry and the in-process copy; every non-sync queued job clears only the worker's in-process copy, so it re-reads the shared cache. A cache outage makes the memo behave as unknown, never an error.

### API access configuration

These are config keys under `core.` (set them in the Core config, `Modules/Core/config/config.php`), not environment variables, except where a runtime setting is named:

| Key | Default | Meaning |
|-----|---------|---------|
| `core.expose_api` | `false` | Master switch of every `/api` route, Core and modules (ERP callbacks, SAO webhooks, MES machine data included). Off, they answer `403`. A runtime setting named `expose_api` (Filament > Settings, seeded by Core) overrides the default. |
| `core.api.rate_limit_per_minute` | `600` | Requests a minute per token, or per client address when there is no token. Also the number of failed bearer authentications a client address may make a minute before it gets `429`. |
| `core.api_tokens.max_lifetime_days` | `365` | Longest life of a personal access token. Service-account tokens may be non-expiring. |
| `core.notifications.retention_days` | `90` | Days a read database notification is kept; `notifications:prune` (daily, `onOneServer()`) deletes older ones in chunks of 1,000. `0` disables pruning. Unread notifications are never deleted. |
| `core.media.signed_url_ttl_minutes` | `60` | Minutes a temporary media URL of the `api` projection stays valid, on a disk whose driver can sign URLs. |
| `core.crud.max_page_size` | `500` | Rows one CRUD read may ask for: `pagination`, `limit` and the width of a `from`-`to` range (a larger one is `422`; `to` is required with `from` and must be at least `from`). Also the number of roots a tree read without a key returns (ordered by key, `meta.truncated` says whether some were left out; the subtree of each root and a keyed tree read are not capped). A value below 1 is read as 1. |
| `core.crud.max_history` | `200` | Versions a history read returns when the request names no `limit`; an explicit `limit` above it is `422`. |
| `core.crud.bulk_max_ids` | `200` | Records one write request may name (a JSON array of bodies, or one patch on a list of keys); a longer list is `422` and nothing is written. A value below 1 is read as 1. |
| `core.crud.max_facet_rows` | `5000` | Rows a facet on a computed attribute (one with no column to group on) may hydrate in memory; above it the request is refused with `422` "facet too large". Facets on real columns are a `GROUP BY` and are not capped. |

The anonymous account is the user named by `GUEST_USER` (default `anonymous`). See [docs/rag/API_ACCESS_CONTROL.md](docs/rag/API_ACCESS_CONTROL.md) for the behaviour behind these keys.

### Aggregate route configuration

The CRUD aggregate route (`GET|POST /app/crud/aggregate/{module}/{entity}`, also under `/api/v1`) is bounded by the ceilings below. Each one is an environment variable read by the `aggregate` block of `Modules/Core/config/config.php`, as the config key `core.aggregate.*`. A value below 1 or not numeric is replaced by its default, so a wrong setting never switches a limit off. The behaviour behind them, and the errors they raise, are in [docs/CRUD_SYSTEM.md](docs/CRUD_SYSTEM.md#aggregate-route).

| Variable | Config key | Default | Meaning |
|----------|------------|---------|---------|
| `CORE_AGGREGATE_MAX_MEASURES` | `core.aggregate.max_measures` | `3` | Measures one request may compute. |
| `CORE_AGGREGATE_MAX_GROUPS` | `core.aggregate.max_groups` | `50` | Groups one request may return. A `limit` above it, or a grouping that gives more groups with no `limit`, is `TOO_MANY_GROUPS`. |
| `CORE_AGGREGATE_MAX_POINTS` | `core.aggregate.max_points` | `400` | Points one series may hold: a bucketed period gives one point per bucket. The series of the period and the series of its previous period (with `compare`) are each held to it, so a result with a comparison can hold up to twice this many. More is `PERIOD_TOO_LONG`. |
| `CORE_AGGREGATE_MAX_PERIOD_DAYS` | `core.aggregate.max_period_days` | `1096` | Longest period one request may span, in days. More is `PERIOD_TOO_LONG`. |
| `CORE_AGGREGATE_MAX_OBJECTS_PER_MESSAGE` | `core.aggregate.max_objects_per_message` | `6` | Objects the assistant may put in one message; read by the AI module's `show_widget` tool, ignored by the route. |
| `CORE_AGGREGATE_RATE_PER_MINUTE` | `core.aggregate.rate_per_minute` | `60` | Aggregate requests a minute per user (per client address for the anonymous user), through the `aggregate` limiter. Over it the route answers `429`. |

### Import job configuration

`core.import.job_timeout_seconds` (default 570) is the per-attempt timeout of `ProcessImportSessionJob`, which runs on the `imports` queue with a bounded number of attempts (3 tries; it is not retried until a deadline, a failed third attempt fails the session). A retry resumes from the session's `processed_rows`, so a long import completes across attempts. Keep the value below the `supervisor-imports` timeout in `config/horizon.php` (600) and the Redis `retry_after` (`REDIS_QUEUE_RETRY_AFTER`, 1000); raising it requires raising both.

### Slow query log configuration

A query slower than a threshold is written to the `slow_queries` log channel (a daily file, `storage/logs/slow-queries.log`, kept 14 days). It is off by default.

| Variable | Config key | Default | Meaning |
|---|---|---|---|
| `SLOW_QUERY_LOG_ENABLED` | `core.slow_query_log.enabled` | `false` | Turns the log on. Read once when the application boots: restart queue workers and Octane after a change. |
| `SLOW_QUERY_LOG_THRESHOLD_MS` | `core.slow_query_log.threshold_ms` | `500` | Milliseconds a query must exceed to be logged; a query exactly at the threshold is not. |

Each entry holds the connection, the duration, the SQL with its `?` placeholders, the number of bindings, a fingerprint of the query shape and the origin (route name, or the console command, a queue worker being named by its own command). The bindings are never logged. The fingerprint is the same for the same query run with other values or a longer `in` list, so repeated slow queries group in any log reader: `grep` or count by `fingerprint`.

### Copying the database to another engine (`db:copy`)

`php artisan db:copy {target}` rebuilds a connection with the migrations (`migrate:fresh`) and copies into it every table of the default connection, so the same data can be run on MySQL, PostgreSQL, Oracle, SQL Server or Db2, for example to compare their performance. It reads from `database.default`, or from `--source`; the target is a connection name from `config/database.php`.

A connection of `config/database.php` reads `DB_HOST`, `DB_PORT` and the other `DB_*` variables, which describe the default connection. Replace the keys of the target with `--set key=value`, repeated as needed:

```bash
php artisan db:copy pgsql --set=host=127.0.0.1 --set=port=5432 --set=database=laraplate --set=username=postgres --set=password=secret
php artisan db:copy sqlsrv --set=host=127.0.0.1 --set=port=1433 --set=database=laraplate --set=username=sa --set=password=secret --set=trust_server_certificate=true
```

| Option | Meaning |
|---|---|
| `--source=` | Connection to read from, instead of the default one. |
| `--set=key=value` | Replace a key of the target connection. A password given here stays in the shell history. |
| `--only=table` / `--except=table` | Copy only these tables, or leave these out, on top of the skip list. Repeatable. |
| `--chunk=` | Rows read and written per round trip; default `core.db_copy.chunk` (1000). |
| `--no-migrate` | Do not migrate either side first, to resume or to copy into a schema prepared by hand. Without it the command runs `migrate` on the source, applying only its pending migrations, then `migrate:fresh` on the target, so both are at the version of the code. |
| `--force` | Allow a target whose host is not local. Without it the command refuses, because `migrate:fresh` drops every table. |

`core.db_copy.skip_tables` lists the tables whose rows are never copied (`migrations`, cache, cache locks, sessions, jobs, job batches, failed jobs). The tables it does copy are emptied first: what the migrations seeded on the target is replaced by the source rows.

The load runs with foreign keys and triggers off, as a dump is restored: PostgreSQL uses the replica role (the connecting role must be allowed to set it, a superuser in practice), Oracle disables every foreign key and trigger of the schema and enables them again at the end, MySQL and MariaDB switch foreign key checks off and drop their triggers for the load, creating them again at the end, SQL Server disables with `NOCHECK CONSTRAINT` and `DISABLE TRIGGER` the foreign keys and triggers that are on, and enables them again with `WITH CHECK`, so the keys are validated and trusted, SQLite switches foreign key checks off. Values follow the type of the target column: booleans, JSON, `vector` embeddings, MySQL zero dates and spatial points (read as text and rebuilt, and left out where the target has no `geolocation` column). Identity counters are moved to the highest id copied on PostgreSQL and Oracle. SQL Server gets the ids with `IDENTITY_INSERT` on, and UUIDs read from it are lower-cased, since it returns them in upper case. Oracle and Db2 get one row per insert statement.

The command prints, per table, the row count on the source and on the target, and exits with failure on any difference, any table that could not be copied, or any constraint that could not be enabled again. It never writes to the source, and an error from the database is shown without the bound values.

### Exporting the personal data of a subject (`privacy:export`)

`php artisan privacy:export {subject} --user=<key>` writes a zip with the personal data of one subject: a user (`user:12`) or a CRM contact (`crm_contact:7`). `--user` is required: the export reads as that user, so a related table the user may not `select` is left out of the archive and named in its `skipped` list, and the subject itself is refused when the user may not read it. The command prints the path of the archive, written under `storage/app/privacy-exports` on the `local` disk.

What is personal data is declared, not guessed from the schema. A module registers it at boot in the `PersonalDataRegistry`:

```php
$registry->register('crm_contact', Contact::class, new PersonalDataMap(
    columns: ['name' => ['strategy' => PersonalDataStrategy::Replace]],
    paths: ['counterparties', 'leads'],
    files: ['avatar'],
));
$registry->registerModel(Lead::class, new PersonalDataMap(columns: ['notes' => ['strategy' => PersonalDataStrategy::Clear]]));
```

`columns` lists the personal columns with what an erasure does to each (`Clear`, `Replace`, or `Keep` with a `reason` naming the legal duty); `paths` lists Eloquent relations that lead to rows holding more of the subject's data, each reached model needing a map of its own (a path to a model with none is skipped and named); `files` lists media collections whose files go into the archive. A column no map lists is never exported. The archive holds `data.json` (the subject, the rows by path, the files and the `skipped` list) and the files under `files/`. Each run writes one row in `core_privacy_exports` with the subject, who ran it and when, and no personal value.

`PersonalColumnsAreClassifiedTest` fails the build when a column named like a name, email, phone, address, birth date, tax code or IP address is neither in a map nor in its allowlist with a reason, so a new personal column cannot ship unclassified. The history of a record and the search indexes are not exported in this version.

### Versioning configuration

`versioning.strategy.{table}` settings are runtime controls only for models that do not pin a strategy in code. When a model declares `versionStrategy = VersionStrategy::DIFF`, `ForcedVersionStrategySettings` excludes any historical matching row from the Settings resource and prevents recreating it through that form. The row is not deleted automatically.

```php
<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasVersions;

class ... extends Model
{
    use HasVersions;

	protected $versionable = [ /** versionable fields */ ];
	protected $dontVersionable = [ /** fields not versionable */ ];
}
```

### Advanced search filters

Core search applies filters inside the active engine before pagination. When a model exposes a searchable schema, public filters are accepted only on fields declared filterable or facetable.

Indexed relation fields use schema-declared dot paths such as `tags.id`. Elasticsearch receives nested queries, Typesense receives nested-field filter syntax, and the database driver uses the schema field option `relation` to translate the same filter to `whereHas` / `whereDoesntHave`. On relation fields, `!=` and `not in` mean anti-exists: no related indexed row may match the value/list.

### Portable text matching

Text matching is configured under `search.text_matching.defaults` and translated by each engine adapter. The options are granular so named profiles can remain replaceable presets instead of becoming part of the engine contract.

The database engine always provides case-insensitive prefix or substring matching. PostgreSQL can additionally use `strict_word_similarity()` after installing the trusted `pg_trgm` extension and setting `SEARCH_DATABASE_PG_TRGM_ENABLED=true`. Oracle adds Oracle Text `FUZZY` matching on the columns that carry a `CONTEXT` index (`MigrateUtils::fuzzyIndex()`); no setting is needed. Other database drivers report typo tolerance as degraded.

### Retrieval tuning profile

Orchestrated search fuses keyword, vector and hybrid rankings with parameters from the planner (L0). The `search.adaptive_tuning` setting (group `search`, seeded off) swaps in the committed, measured profile `config/search_tuning.php`, selected per query class (`identifier`, `short_keyword`, `multi_term`, `natural_language`). The profile shapes fusion and reranking only, never which strategies run; off, missing or invalid means the planner values are used unchanged. Every tuned response carries `meta['tuning']` with the profile version and the query class. Profile values are produced by `php artisan test:ai:tune-retrieval` (AI module) and committed by hand. Details: `docs/rag/SEARCH_RETRIEVAL_PIPELINE.md`.

Orchestrated search also reads the query before it reaches the engines. A date it names ("of 2024", "marzo 2025", "last month", "latest") becomes a filter on the column a model declares with `protected ?string $searchDateField` (`Searchable::searchDateField()`; a model without it is unaffected), widened through `core.search.recency_windows_days` (default `[90, 365]`) and `core.search.recency_min_results` (default `3`) and finally dropped when it finds too little; a date filter passed in the request wins, and the result is reported in `meta['date_filter']`. The request words of `core.search.request_words` ("find me", "articoli su") are removed from the keyword query only. Text fields with a stemming analyzer get an unstemmed `exact` sub-field, so an existing index is reported stale by `scout:check-index` until it is repaired: `scout:rebuild` syncs the mapping and reindexes in place, and recreates only the indexes that cannot be patched, after confirmation (`--dry-run`, `--force`, `--queue`). A model can declare a one-line embedding context header with `Searchable::embedHeader()` (null by default), which changes its content hashes and so re-embeds it. Upgrade steps and details: `docs/rag/SEARCH_RETRIEVAL_PIPELINE.md`.

### Elasticsearch configuration

```php
<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Search\Traits\Searchable;

class ... extends Model
{
    use Searchable {
        toSearchableArray as toSearchableArrayTrait;
    }

	protected function toSearchableArray(): array
    {
		// get default model data if you like
		$document = $this->toSearchableArrayTrait();
        // add your customizations
		return $document + [
            'id' => 'keyword',
            'title' => 'text',
            'published' => 'boolean',
            'created_at' => 'date',
			// ...
        ];
    }
}
```

### Validations configuration

```php
<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasValidations;

class ... extends Model
{
    use HasValidations;

	protected $rules = [
		'create' => [ /** rules for create */ ],
		'update' => [ /** rules for update */ ],
		'always' => [ /** rules for always */ ],
	];
}
```

### Validity configuration

`HasValidity` adds `valid_from` / `valid_to` datetime columns (via `MigrateUtils::timestamps(..., hasValidity: true)`) and helpers such as `isValid()`, `isExpired()`, `isScheduled()`, `isDraft()`, `publish()`, and `unpublish()`.

```php
<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasValidity;

class ... extends Model
{
    use HasValidity;

	protected static $valid_from_column = 'valid_from';
	protected static $valid_to_column = 'valid_to';
}
```

#### Query scopes and the expiring window

`HasValidity` declares the scopes `valid`, `expired`, `scheduled`, `draft`, `published`, `expiring`, `validAt`, `expiredAt` and `validityOrdered`.

All of them except `validityOrdered` are declared filter scopes (`#[FilterScope(client: true)]`), so an ACL or a CRUD request can name them (`{"scope": "valid"}`): see [docs/ACL_SYSTEM.md](docs/ACL_SYSTEM.md#scope-filters). `validityOrdered` orders and cannot be a filter.

`validAt($date)` and `expiredAt($date)` are the two that take a moment in time: the first returns what was in force then, the second what had already lapsed by then. `expired()` is `expiredAt(now())`.

`expiring` answers the question the other scopes do not: which rows are valid now but stop being valid soon. A row with no `valid_to` never expires and is never returned.

```php
// The model's own window
Licence::expiring()->get();

// An explicit one, in hours
Licence::expiring(24 * 30)->get();
```

The window is resolved nearest first: the argument, then the model's own `$expiring_within_hours`, then `core.validity.expiring_within_hours`.

| Setting | Default | Meaning |
| --- | --- | --- |
| `validity.expiring_within_hours` | `48` | Hours of lead time for `expiring()` when no window is given. A stored `0` or negative value reads as `1`. |

It is a runtime setting (Filament > Settings, group `validity`), read from config as `core.validity.expiring_within_hours`.

The default suits a record measured in days. A model whose rows live for months is expected to widen it for itself, rather than moving the default for everyone:

```php
class Licence extends Model
{
    use HasValidity;

    protected static int $expiring_within_hours = 720; // 30 days
}
```

The `Expiring` option in the Filament table filter calls the scope with no argument, so each resource shows what that model considers near.

#### Temporary users (`Core\Models\User`)

`User` uses `HasValidity` so accounts can expire automatically at `valid_to` without soft-delete or manual deactivation.

| Account type | `valid_from` | `valid_to` |
| --- | --- | --- |
| Permanent | `now()` (or start date) | `null` |
| Temporary | access start | access end |

```php
// Seven-day contractor account
$user->publish(now(), now()->addDays(7));

// Or direct assignment
$user->update([
    'valid_from' => now(),
    'valid_to' => now()->addDays(7),
]);
```

Seeded system users (`superadmin`, `admin`, `guest`, `system`) use `valid_from => now()` and `valid_to => null`. Enforce the window at login by checking `$user->isValid()` in Fortify/Socialite providers or auth middleware (not applied automatically on every query).

If you need to override the Core Module or dependencies configs you can publish them by running the following command:

## Upgrade notes

### Permissions of the backoffice

-   **Every page of the backoffice asks the permission of the record.** Entering needs `default.users.backoffice`; each list, page and button needs the permission of its table (tables above, "The backoffice panel"); all of them are on the guard `web`. Who enters and finds a menu without entries holds the first and not the second. In this order:
    0. Release and update Core and the modules together, never Core alone: the resources of a module that is not updated are open to the superadmin only.
    1. Before updating, check that somebody can sign in as superadmin: until step 5 nobody else enters.
    2. Update. When Core is updated by hand, run `composer dump-autoload`.
    3. Run `php artisan permission:refresh`, which creates the permission of the entry and the missing ones of every table. It gives them to nobody.
    4. Clear the caches (`php artisan optimize:clear`) and restart the workers. Do not skip it: it also clears the compiled views, and one compiled before the update can be served in place of the new one.
    5. As superadmin open **Roles** in the backoffice and create, or open, a role with guard `web`. Give it `default.users.backoffice` and the permissions of its work. To read a list: `default.<table>.select`. To work on it add `insert`, `update`, `delete`, `restore`, `forceDelete` as needed. For example, who manages the tags needs `default.core_tags.select`, `.insert`, `.update` and `.delete`.
    6. Open the users in **Users** and give them the role. Who assigns the working roles must hold their permissions, or be the superadmin.
    7. Look in the log for "Components of the backoffice that do not say who may open them" and give each one its rule (next point).
-   **The entry has a name of its own.** A permission named `*`, on any guard, does not open the backoffice: a row with that name can be deleted.
-   **The pages of the application say who may open them.** A resource that extends `Coolsam\Modules\Resource` extends `Laraplate\Core\Filament\Resource` instead; a page declares `canAccess()`, a widget `canView()`, for example with `PanelAbilities::may(ActionEnum::Select, Order::class)`. Until then only the superadmin opens them.
-   **Accounts, roles, permissions, ACLs and cron jobs ask more than the permission of their table**, in the CRUD and the API too: see "What a permission on the table is not enough for" above. Who changes the e-mail of accounts, locks or deletes them holds what these accounts hold. An integration that creates roles with a parent, renames them or writes cron jobs signs in as a superadmin, or runs in the console.
-   **A restore asks `restore` alone and a deletion for good `forceDelete` alone**, also in the CRUD and the API.
-   **A lock met by who changes or resets a password answers 423**, no longer a server error; the profile page says it in the form.
-   **`module` of a setting is the name of an installed module**, or empty.
-   The panel opens a database transaction around every save and action. An action that must commit on its own calls `->databaseTransaction(false)`.

### Tags in Core

-   **The tags of the CMS belong to Core** (`core_tags`, `core_tags_translations`, `core_taggables`). The existing tags are not copied and the permissions on them must be given again. Clients write on `core/tags`; `cms/tags` only reads. Update Core and the CMS together and follow [docs/UPGRADING_TAGS_TO_CORE.md](docs/UPGRADING_TAGS_TO_CORE.md).

### Laraplate namespace

-   **The modules moved from the `Modules` root to `Laraplate`** (`Laraplate\Core`, `Laraplate\CMS` and the others). Only the root changed; `config('modules.namespace')` stays `Modules` for the application's own modules. Stored class names are rewritten by migrations, and old names in queued jobs and caches load through a legacy alias until a later major version. Follow [docs/UPGRADING_TO_LARAPLATE_NAMESPACE.md](docs/UPGRADING_TO_LARAPLATE_NAMESPACE.md): it gives the order, and a user model or `config/modules.php` that still names an old class stops the application from booting.

### API access control (guards, tokens, related records)

-   **The API switch is renamed.** The seeded setting `crud.expose_api` (config `core.crud.expose_api`) is now `expose_api` (config `core.expose_api`, default `false`). It gates every `/api` route of Core and of the modules, not only the CRUD routes: with it off, ERP provider callbacks, SAO webhooks and MES machine data answer `403`. Anything that writes the old key literally (scripts, tests) must write the new one; `CrudApiExposure::enable()` already does.
-   **Rebuild existing installations with `php artisan migrate:fresh --seed`.** There is no migration of roles or permissions: every permission now exists for both the `web` and the `api` guard, the users table gains `is_service_account`, and `personal_access_tokens` gains `allowed_cidrs`, all folded into their create migrations. Re-seeding an existing database is not enough: the seeder creates missing roles only and never revokes a grant, so the old `guest` role of `web` keeps its `select` permissions (it no longer affects `/api`, but an anonymous `/app` session can still read those entities). A freshly seeded `guest` on `web` holds no permission, and `guest` on `api` holds the public list. The anonymous user is cached: clear the cache after seeding if it was cached before its roles existed.
-   **Related records obey their own permission.** A user who read a relation through its parent without holding the related entity's `select` permission loses it (the seeded roles were given the related permissions their screens need). Clients that send `method` columns now get `400` unless the model declares the method in `crudComputedDependencies()`; no production model does.
-   Rebuild the CMS search indexes after upgrading (see the CMS README).

### Vector search owned by the AI module

-   **Core has no `search.vector.*` settings.** Core defines `Laraplate\Core\Search\DTOs\VectorProfile` (`modelKey`, `dimensions`, `similarity` and the optional `minSimilarity` floor) and `Laraplate\Core\Search\Contracts\IVectorProfileProvider::current(): ?VectorProfile`. The default binding, `NullVectorProfileProvider`, returns `null`: no vector field is indexed and search is keyword-only. Vector search is available only when a module binds a provider that returns a profile; the AI module does (`ActiveEmbeddingProfileProvider`, from `features.embeddings.enabled` and `features.embeddings.serving_model`). The search engines, `FallbackSearchPlanner`, `AdvancedSearchService`, `VectorSearchAvailability` and the `Searchable` trait read the profile through `VectorProfileContext::get()`. Dimensions, similarity and the floor belong to the embedding profile (`ai.features.embeddings.models.*`), not to settings. The floor is on the scale of the similarity function, not the engine score; on MySQL and SQLite a `cosine` profile with a floor replaces the built-in 0.7 cut of the database engine.
-   **No migration.** On an existing database delete the five obsolete rows, seed the AI module so `features.embeddings.serving_model` exists, and flush the settings cache. A fresh install or `php artisan migrate:fresh --seed` needs nothing.

    ```sql
    DELETE FROM core_settings WHERE name IN ('search.vector.enabled','search.vector.model','search.vector.dimensions','search.vector.similarity','search.vector.suspended_reason');
    ```

    ```bash
    php artisan db:seed --class="Laraplate\AI\Database\Seeders\AIDatabaseSeeder"
    ```

    Without the `serving_model` row, `ai:embeddings:switch` fails in its `activate` phase: seed and resume.

## PHP Attributes

This module uses PHP 8 attributes to improve type safety and follow modern PHP standards.

### Override Attribute

Use `#[Override]` when overriding parent methods for better type safety:

```php
use Override;

#[Override]
public function getAttribute($key): mixed
{
    // Your implementation
}
```


## Seeding and reconciliation

Production seeders run on **every release**, against a database that already has real operator
data in it. `Laraplate\Core\Seeding` (`Modules/Core/app/Seeding/`) is the mechanism that makes that
safe: it orders seeders by declared dependency instead of a flat priority number, reconciles rows
without clobbering values an operator changed after seeding, and removes settings whose owning
module is gone — never anything else.

### Dependency graph replaces `module.json` priority

A seeder opts into explicit ordering by implementing `DeclaresSeedDependencies`:

```php
<?php
namespace Laraplate\ERP\Database\Seeders;

use Laraplate\Core\Seeding\Contracts\DeclaresSeedDependencies;

final class ErpDatabaseSeeder extends Seeder implements DeclaresSeedDependencies
{
    public static function dependsOn(): array
    {
        return [\Laraplate\Core\Database\Seeders\CoreDatabaseSeeder::class];
    }
}
```

`dependsOn()` is only for edges *within the same module* or edges that are not already implied by
`module.json`. `SeedGraphBuilder` adds an implicit edge from every seeder of a module to every
seeder of each module it `requires` in `module.json`, so cross-module order does not need to be
restated. `SeedGraph::sort()` then performs a topological sort with a deterministic
`[module, seederClass]` tie-break, so the same set of seeders always produces the same order
regardless of discovery order.

This replaced an implicit `module.json` `priority` ordering that could silently violate a
module's own declared `requires`: `MES` declares `"requires": ["ERP"]` but carries a lower
`priority` (`2`) than `ERP` (`99`), so under priority-based ordering `MES` seeded before the `ERP`
data it depends on. The graph raises instead of degrading silently: `SeedGraphCycleException` on a
dependency cycle, `MissingSeedDependencyException` when a declared dependency belongs to a module
that is disabled or absent (a seeder cannot depend on a class the graph never discovered).

Seeder discovery is automatic: any `database/seeders/*.php` class of an enabled module is a node,
except classes whose basename starts with `Dev` (`DevDatabaseSeeder` and friends are never part of
the production graph). A seeder does not need to implement `DeclaresSeedDependencies` at all if
`module.json requires` already expresses everything it needs — `CoreDatabaseSeeder` is the
example: it declares no dependencies of its own.

### Declaring what to reconcile — `SeedDefinition`

`SeedDefinition` is a value object that tells `SeedReconciler` how to treat a set of rows for one
model:

```php
$outcome = app(SeedReconciler::class)->reconcile(
    SeedDefinition::for(Setting::class)
        ->identity(['name'])
        ->structural(['type', 'description', 'choices', 'is_internal'])
        ->initial(['value'])
        ->ownedBy('Core')
        ->rows($defaultSettings),
);
```

Module seeders build this exact definition through
`Seeder::internalSettingsDefinition($module, $rows)`, which stamps `is_internal` from the declaring
module's ownership: `true` when `is_laraplate_owned_module($module)` holds (`module.json`
`laraplate_owned`, or a `getlaraplate/lara*` composer name), `false` for a third-party module
shipping its own settings. Because the flag is structural, a re-seed also follows a module that
changes ownership.
`group_name` is deliberately not structural: it is written when the row is created and then
belongs to the operator, so a re-seed never undoes a regrouping done in the panel.

- **`identity`** must be exactly one column. A composite identity would need one `OR` clause per
  row, which defeats the fixed query budget the reconciler exists to provide;
  `identityColumn()` throws `LogicException` unless exactly one column is declared.
- **`structural`** fields follow the code: every release realigns them to whatever the seeder
  declares, overwriting any value an operator set directly.
- **`initial`** fields are written once, at creation, and never touched again by a later run —
  this is how a seeded default (e.g. a `Setting`'s `value`) stays an operator's to change.
- **`rows()`** normalizes every empty string (`''`) to `null` and throws `InvalidArgumentException`
  if a row is missing the identity column or its identity value is null/empty/absent. Do this
  normalization here, not in a model saving hook: reconciliation writes via `upsert()`, which never
  fires Eloquent events.

### `SeedReconciler` and drift

`SeedReconciler::reconcile()` runs a fixed number of queries regardless of row count: one read
(existing rows keyed by identity), one `upsert()` for created/realigned rows, one `restore()` for
soft-deleted rows found among the declared set, and one baseline-backfill `upsert()` for rows that
predate the `seeded_value` column — each write only runs when its row set is non-empty. Because it
writes through `upsert()`, **no Eloquent event fires** (no observers, no `saving`/`saved`) — this is
deliberate, not an oversight, and is why `SeedDefinition::rows()` does its own normalization instead
of relying on a model hook. The `$update` list passed to the realignment `upsert()` is exactly
`$definition->structural` — nothing else. `value` and `seeded_value` must never be added to it: doing
so would silently overwrite an operator's customization on every release.

For `Setting`, drift is **computed**, never asserted: `core_settings.module` records the owning
module (`null` when the row was not written by a seeder) and `core_settings.seeded_value` records
the last value a seeder wrote there. A setting has drifted when `value !== seeded_value`, compared
via `ValueComparator::equal()` (which normalizes JSON key order, numeric-string vs. numeric, and
`BackedEnum` vs. its backing value so none of those read as drift). `seeded_value IS NULL` means the
seeder never wrote that row — for example, a row created before this column existed.

### Seeder console output

A seeder prints one header and one line per step, whatever the step seeds. `logOperation($model)`
opens the step (`Creating default <table>` or `Updating default <table>`); `logOutcome($created,
$realigned, $unchanged)` closes it with `nothing to update` when no row changed, otherwise with the
three counts. `logReconciliation($outcome)` does the same for a `ReconciliationOutcome`, counting
restored rows as realigned. Both come from `HasSeedersUtils`, so a module seeder extending
`Laraplate\Core\Overrides\Seeder` reports in the same shape as Core. Row names are not printed. The
only detail beyond the counts is the superadmin password, shown once, when that user is created.
Warnings about a missing prerequisite (a role or permission a step needs) are still printed.

With `APP_DEBUG` on, `db:seed` and `module:seed` print one benchmark line (`⚡ BOOT … TIME … MEM …
SQL …`) at the end of the run, with the totals of every seeder and of the nested `db:seed` calls.
The outermost of the two commands owns it (`BenchmarksSeedingRun`): while it runs, the
`Seeder::RUN_BENCHMARK_BINDING` key is bound and a seeder skips its own benchmark. A seeder run
outside these commands, for example from a test, still benchmarks itself. Queries are counted by
a listener, not by the query log, so a long dev seed does not hold every query in memory.

### Cleanup by module state

`SettingsCleaner::clean()` runs once, after every node in the graph has succeeded, and only ever
touches rows a seeder actually wrote:

| `module` | `seeded_value` | Module state | Drifted (`value !== seeded_value`) | Outcome |
| --- | --- | --- | --- | --- |
| `null` | any | — | — | never a candidate, always preserved |
| any | `null` | — | — | never a candidate, always preserved |
| set | set | Enabled | any | preserved |
| set | set | Disabled | No | hard deleted (`forceDelete()`) |
| set | set | Disabled | Yes | soft deleted (`delete()`) — operator's customization kept, recoverable |
| set | set | Absent (module directory gone) | any | hard deleted (`forceDelete()`) |

The `whereNotNull('module')->whereNotNull('seeded_value')` pair on the candidate query is the
safety mechanism, not an optimization: a row without both is never a seeder-owned row and must
never be a deletion candidate. Keep that filter in the query, not in the loop body, so a later
refactor of the loop cannot bypass it.

Module state itself is resolved by `ModuleStateResolver`, which uses `Module::find($name)?->isEnabled()`
rather than an array lookup — see [Gotchas](#gotchas-for-seeder-and-test-authors) below.

### Resuming a failed run

`SeedOrchestrator::run()` executes every node in graph order inside its own transaction, stops at
the **first** failure (a release must not apply half a configuration), and records progress per
node in the `core_seed_runs` ledger (`SeedLedger`, table `CoreTables::SeedRuns`). `db:seed --resume`
(declared by `Laraplate\Core\Console\SeedCommand`) re-runs the last failed `run_id` and skips any node
already marked `succeeded` under it, so a fix-and-retry does not repeat completed work.

`--skip-unchanged` is deliberately **not implemented**. The ledger already records a `content_hash`
per succeeded node, but today that hash is a placeholder — `hash('xxh128', $node->seederClass)`,
the class name only, not a digest of what the node would actually write. A `--skip-unchanged` flag
built on that hash would skip nodes whose content changed but whose class name did not, which is
the opposite of what the flag would promise. Do not wire a skip decision to `content_hash` until it
hashes the node's actual definitions.

### Dev data and volume scaling

`db:seed --dev` (declared by `Laraplate\Core\Console\SeedCommand`) runs the `Dev*` seeders instead of
the production graph: it dispatches `DevDatabaseSeeder`, which discovers every enabled module's
`database/seeders/Dev*.php` class and fills the database with fake bulk data. These seeders extend
`Laraplate\Core\Helpers\BatchSeeder` and pass a hardcoded target count (their "max" size) to
`createInBatches()` / `createInParallelBatches()`.

Four mutually-exclusive flags scale that fake volume without editing the seeders:

| Flag | Multiplier | Example (`TARGET_COUNT_CONTENTS = 500_000`) |
| --- | --- | --- |
| `--pico` | ×0.001 | 5 00 |
| `--micro` | ×0.01 | 5 000 |
| `--min` | ×0.1 | 50 000 |
| `--mid` | ×0.5 | 250 000 |
| `--max` | ×1.0 | 500 000 |

- The default, when no flag is given, is `--pico` (1% — a fast, workable dev dataset).
- Precedence is fixed as `pico → micro → min → mid → max`: the first one present wins (so `--min --mid`
  resolves to `--min`), regardless of the order typed on the command line.
- `SeedCommand` resolves the factor **once**, from the real invocation flags, and publishes it on the
  container under `BatchSeeder::SCALE_CONTAINER_KEY` before dispatching (clearing it in a `finally`).
  `BatchSeeder` reads the factor from there and multiplies each target count. It is **not** read off
  `$this->command`: `db:seed` is a shared container instance whose input is rebound by the nested
  `module:seed → db:seed` calls the dev seeders make, so a seeder reading `option('min')` later would
  see that mutated input, not the operator's flags. A positive target is floored to at least one
  record, so a scaled-down run never leaves a table empty for a dependent seeder; a zero target
  stays zero.
- Only fake bulk volume scales. Reference/settings data seeded via `module:seed` inside the dev
  seeders is **not** scaled — partial reference data would break dependencies.
- The flags are no-ops outside `--dev`: the production graph seeds fixed reference data only, and the
  container key is never published.

The same flags work per module: `module:seed <Module> --dev [--pico|--micro|--min|--mid|--max]`
(`Laraplate\Core\Console\ModuleSeedCommand`, an override of nwidart's `module:seed`) runs that module's
`Dev{Module}DatabaseSeeder` alone, publishing the scale the same way. Both commands share
`Laraplate\Core\Console\Concerns\ResolvesDevSeedScale` so the flag set, precedence, and container
publishing live in one place.

### Per-node atomicity — what "rolled back" does and does not mean

Each node runs inside a transaction on the **default** database connection only, opened via the
injected `DatabaseManager`. This is a documented compromise: `SeedNode` carries no connection
information, and a seeder is free to write to any model on any connection, so the orchestrator has
no general way to know which connection(s) a given node touches. If a node fails:

- Writes it made on the **default connection** are rolled back.
- Writes it made on **any other connection** are **not** rolled back by this mechanism, and must be
  verified manually before resuming. A seeder that writes to a non-default connection is
  responsible for wrapping those writes in its own transaction on that connection — the project's
  connection-affinity tests already forbid `DB::transaction(` inside a seeder file, so this is the
  existing convention, not a new obligation.

The failure message printed to the console and written to the log repeats this caveat verbatim, so
whoever is reading a broken release sees it without reading the source.

### Gotchas for seeder and test authors

- **`Setting::query()->forceCreate()` silently no-ops.** `Setting::requiresApprovalWhen()` shadows
  `HasApprovals`'s version and returns `true` for any fillable-field change other than
  `description` and `group_name`, so the approval
  package's saving listener cancels every direct create/update on `Setting` — including
  `forceCreate()`. When a seeder test needs a real, already-persisted `Setting` row (for example to
  simulate one written before the reconciler existed), use
  `Setting::factory()->persistedWithoutApprovalCapture()->create([...])` instead.
- **`nwidart/laravel-modules` keys its module arrays by lowercase name; `core_settings.module`
  does not.** `Nwidart\Modules\FileRepository::scan()` keys `all()`/`allEnabled()` by
  `strtolower($name)`, but `core_settings.module` stores the module's declared case (`Core`, `MES`,
  ...). `array_key_exists('Core', Module::allEnabled())` is therefore always `false`, misclassifying
  every real module as absent. Resolve module state with `Module::find($name)?->isEnabled()`
  instead — `find()` lowercases internally. `ModuleStateResolver` already does this; reach for it
  rather than re-deriving module state from the array helpers.

## Features

### Requirements

-   PHP >= 8.5
-   Laravel 13.0+
-   **PHP Extensions:**

    -   `ext-curl`: Provides support for URL requests.
    -   `ext-json`: Enables JSON serialization and deserialization.
    -   `ext-redis`: Allows interaction with Redis databases.
    -   `ext-pcntl`: Provides process control functions.
    -   `ext-posix`: Offers access to POSIX functions.
    -   `ext-intl`: Provides internationalization services.
    -   `ext-sockets`: Provides low-level networking interface.

### Installed Packages

The Core Module utilizes several packages to enhance its functionality. Below is a list of the key packages included in the `composer.json` file:

-   **Database and ORM:**

    -   [doctrine/dbal](https://github.com/doctrine/dbal): Database abstraction layer.
    -   [laravel/fortify](https://github.com/laravel/fortify): Authentication scaffolding.
    -   Model versioning is part of Core (`HasVersions`, `Version`), derived from overtrue/laravel-versionable, which is no longer a dependency (see Third-party code).
    -   [spatie/laravel-permission](https://github.com/spatie/laravel-permission): Roles and permissions.
    -   Hierarchies (roles, taxonomies, comments) use Core's own closure tables (`HasClosureTable`, `MigrateUtils::closureTable()`, `ClosureTableMaintainer`), which replaced staudenmeir/laravel-adjacency-list; their writers take a per-hierarchy lock in `core_hierarchy_locks`; see [docs/rag/HIERARCHIES_DEVELOPER.md](docs/rag/HIERARCHIES_DEVELOPER.md).
    -   [spatie/eloquent-sortable](https://github.com/spatie/eloquent-sortable): Ordering helpers for Eloquent.

-   **UI / Admin:**

    -   [filament/filament](https://github.com/filamentphp/filament): Admin panel toolkit (v4).
    -   Built-in Filament environment indicator (Core plugin): env badge + module versions dropdown for super-admins.
    -   `filament:make-resources` — scaffold Filament resources for `App` or custom (non-owned) modules; injects `HasTable` / `HasForm` / `HasRecords` via rebound ClassGenerators. See `docs/rag/MODULE.md` (Filament scaffolding).

-   **Media:**

    -   [spatie/laravel-medialibrary](https://github.com/spatie/laravel-medialibrary): Media handling for models.
    -   Core owns the media foundation: the shared `vend_media` table (guarded migration), the app-wide `media_model` (`Laraplate\Core\Models\Media`, soft-delete + version aware with a computed `expires_at`), the `file_namer` (`Laraplate\Core\Helpers\MediaFileNamer`), and the generic soft-delete-aware lifecycle trait `Laraplate\Core\Helpers\HasMedia`. Any module that needs attachments uses `HasMedia`; rows live in `vend_media`. The full `config/media-library.php` is Core-owned.
    -   Core also exposes a generic media HTTP API (`core.crud.media.*`) with a token-keyed pending bucket (`Laraplate\Core\Models\MediaDraft`, table `core_media_drafts`) for CREATE forms; stale drafts are pruned daily by `core:prune-media-drafts`.
    -   Env: `MEDIA_DISK` (default `media-library`), `MAX_FILE_SIZE` (bytes, default 10MB), `MEDIA_QUEUE` (default `media-library`), `QUEUE_CONVERSIONS_BY_DEFAULT`, `QUEUE_CONVERSIONS_AFTER_DB_COMMIT`, `IMAGE_DRIVER` (default `imagick`), `FFMPEG_PATH`, `FFPROBE_PATH`, `MEDIA_DOWNLOADER_SSL`, `MEDIA_PREFIX`.
    -   Setting `media.draft_ttl_hours` (group `media`, default 24): hours a pending-media draft is kept before `core:prune-media-drafts` removes it; `0` (or a negative value) disables pruning.

-   **Logging and Monitoring:**

    -   [hedii/laravel-gelf-logger](https://github.com/hedii/laravel-gelf-logger): Graylog via GELF.
    -   [laravel/horizon](https://github.com/laravel/horizon): Queue dashboard and management.
    -   **Error fingerprinting** (`app/Logging/Fingerprint`): a dependency-free, ordered normalization rule chain (`StripStackTraces`, `CollapseVolatilePayloads`, `CollapseSqlState`, `SubstituteUuidIpHex`, value-position-only `SubstituteNumbersInValuePosition`) plus a `Fingerprinter` that hashes `kind+module+class+file+function+normalized message` — the line is deliberately excluded so a refactor does not fork a group, and a 404 and a 500 stay distinct. `GelfErrorFingerprintResolver` (in-process) and SAO's payload path share this chain, so one error yields one key however it is captured.

-   **User Management:**

    -   [lab404/laravel-impersonate](https://github.com/404labfr/laravel-impersonate): User impersonation.
    -   [laravel/socialite](https://github.com/laravel/socialite): OAuth providers.

-   **API and Documentation:**

    -   [wotz/laravel-swagger-ui](https://github.com/wotzebra/laravel-swagger-ui): Swagger UI hosting.
    -   [mtrajano/laravel-swagger](https://github.com/mtrajano/laravel-swagger): Swagger annotations.

-   **Search and Caching:**

    -   [elasticsearch/elasticsearch](https://github.com/elasticsearch/elasticsearch): Elasticsearch client.
    -   [theodo-group/llphant](https://github.com/theodo-group/llphant): Elasticsearch indexing helpers.
    -   [babenkoivan/elastic-scout-driver](https://github.com/babenkoivan/elastic-scout-driver): Scout driver for Elasticsearch.
    -   [babenkoivan/elastic-scout-driver-plus](https://github.com/babenkoivan/elastic-scout-driver-plus): Enhanced Elasticsearch features.
    -   [typesense/typesense-php](https://github.com/typesense/typesense-php): Typesense client.
    -   [laravel/scout](https://github.com/laravel/scout): Scout full-text abstraction.

-   **Spatial Data:**

    -   [matanyadaev/laravel-eloquent-spatial](https://github.com/matanyadaev/laravel-eloquent-spatial): Spatial types for Eloquent.

-   **Development and Testing** (declared by the application, not by this module — the module's
    `require-dev` was removed on 2026-09-15 and the toolchain lives in the root `composer.json`):

    -   [pestphp/pest](https://github.com/pestphp/pest) (+ stressless, type-coverage, laravel plugins).
    -   [laravel/pint](https://github.com/laravel/pint): Code style fixer.
    -   [nunomaduro/phpinsights](https://github.com/nunomaduro/phpinsights): Quality insights.
    -   [peckphp/peck](https://github.com/peckphp/peck): Typo checker.
    -   [rector/rector](https://github.com/rectorphp/rector): Automated refactoring.
    -   [driftingly/rector-laravel](https://github.com/driftingly/rector-laravel): Rector rules for Laravel.
    -   [larastan/larastan](https://github.com/nunomaduro/larastan): PHPStan for Laravel.
    -   [barryvdh/laravel-ide-helper](https://github.com/barryvdh/laravel-ide-helper): IDE helpers.
    -   [laravel/boost](https://github.com/laravel/boost): Local dev helper.
    -   [laravel/pail](https://github.com/laravel/pail): CLI log viewer.

### Environment (principali variabili)

-   Feature toggles: `FORCE_HTTPS`. User and CRUD toggles are runtime settings (Filament > Settings), not env vars: `auth.email_verification.enabled`, `auth.registration.enabled`, `auth.two_factor.enabled`, `auth.licenses.enabled`, `auth.social_login.enabled`, `auth.passkeys.enabled`, `auth.login.max_attempts` (sign in attempts a minute for one account from one address, default 5, 0 = no limit; the backoffice counts the whole address; two-factor codes keep their own fixed limit), `crud.dynamic_entities` (off by default: it opens the raw tables, see `docs/CRUD_SYSTEM.md`, *Raw tables*), `expose_api` (gates every `/api` route, Core and modules), `soft_deletes.expiration_days` (0 = never purge). Search ranking is tuned from the `search` settings group too: `search.reranker.enabled`, `search.reranker.top_k`, `search.reranker.weight` (rerank blend, seeded `0.6`) and `search.adaptive_tuning` (seeded off: applies the committed `config/search_tuning.php` profile per query class; see `docs/rag/SEARCH_RETRIEVAL_PIPELINE.md`). Settings are listed without the module prefix (the module is a column) and read from config as `core.<name>`.
-   Timing settings (runtime, Filament > Settings, read as `core.<name>`; a stored `0` or negative value reads as `1`, except `media.draft_ttl_hours`, where it disables pruning): `media.draft_ttl_hours` (pending-media draft TTL, default 24), `validity.expiring_within_hours` (lead time for the `expiring` scope, default 48), `filament.tabs_counts_ttl_seconds` (seconds the backoffice caches tab counts and filter options on the Modifications, Permissions and Settings lists, default 60).
-   CRUD aggregate route: `CORE_AGGREGATE_MAX_MEASURES` (default 3), `CORE_AGGREGATE_MAX_GROUPS` (50), `CORE_AGGREGATE_MAX_POINTS` (400), `CORE_AGGREGATE_MAX_PERIOD_DAYS` (1096) and `CORE_AGGREGATE_RATE_PER_MINUTE` (60), plus `CORE_AGGREGATE_MAX_OBJECTS_PER_MESSAGE` (6, the objects the assistant may put in one message, read by the AI module's `show_widget` tool and ignored by the route); see [Aggregate route configuration](#aggregate-route-configuration).
-   Standard stack: `DB_*`, `REDIS_*`, `SESSION_*`, `CACHE_STORE=redis`, `CACHE_PREFIX`, `QUEUE_CONNECTION=redis`, `HORIZON_MEMORY_LIMIT`, `FILESYSTEM_DISK`, `LOG_*`.

### Additional Functionalities

The Core Module includes built-in features such as:

-   User management with multi-level roles and permissions.
-   Temporal user validity (`valid_from` / `valid_to` on `users` for temporary accounts that auto-expire).
-   Email verification for new users.
-   Command-line tools for user registration and model management.
-   Redis caching for improved performance.
-   Automatic indexing of entities with Elasticsearch (embeddings generation requires AI module).
-   **Event orchestration** for search indexing and modification moderation ([docs/EVENT_ORCHESTRATION.md](docs/EVENT_ORCHESTRATION.md)).
-   **Adaptive search matching** user/API behavior ([docs/rag/SEARCH_MATCHING_USER.md](docs/rag/SEARCH_MATCHING_USER.md)) and developer/operator integration ([docs/rag/SEARCH_MATCHING_DEVELOPER.md](docs/rag/SEARCH_MATCHING_DEVELOPER.md)).
-   Enhanced Swagger documentation generation.
-   Utilities for translations and model versioning.
-   Support for Laravel Octane and Horizon for improved performance and queue management.
-   Multi entities and connections crud endpoints with standardized requests parameters
-   API access control: one guard, one switch and one optional token authentication for every `/api` route, permissions per guard, personal tokens and service accounts, related records that obey their own permission and ACL, attributes hidden from anonymous callers and a safe media projection ([docs/rag/API_ACCESS_CONTROL.md](docs/rag/API_ACCESS_CONTROL.md))
-   Strongly validated requests for Core routes
-   Default common Response Formatter
-   App settings and configurable Cron-Jobs on db tables
-   Automatic localization set on user request
-   Preview middleware for pending models approvals and multiuser approval system
-   Models versioning functionalities, with rollback functionalities
-   Dynamic entities for non mapped models
-   Dynamic gridutils for non mapped models
-   CRUD API for non mapped models
-   CRUD-aligned graph expand/search/stats endpoints for every CRUD-resolvable entity ([docs/GRAPH_SYSTEM.md](docs/GRAPH_SYSTEM.md)).
-   User licenses
-   Locking system for models
-   Graylog logging
-   Social login integration with multiple providers
-   Spatial data support for geographical applications
-   Composite primary keys support
-   Closure-table hierarchies (roles, taxonomies, comments) with set-based maintenance
-   Vector search capabilities with AI-powered embeddings
-   Typesense search engine integration

## Scripts

The Core Module provides several useful scripts for development and maintenance:

### Code Quality and Testing

**Run everything from the application root, not from the module.** The module has no
runner of its own: it declares no `require-dev`, ships no `phpunit.xml`, and has no
`vendor/` directory. Its test cases extend the application's, and the application's
`phpunit.xml` globs `Modules/*/tests/...` into the three suites, so a new module needs no
configuration to be picked up.

```bash
php artisan test --compact Modules/Core/tests        # the whole module
php artisan test --compact Modules/Core/tests/Unit   # one suite of it
php artisan test --compact --testsuite=Unit          # the fast suite, every module

composer test                 # the full test and quality pipeline
composer test:type-coverage   # type coverage (target: 100%)
composer test:typos           # typo check
composer test:lint            # Pint + Rector dry-run
composer test:types           # PHPStan
composer test:refactor        # Rector
```

**The three suites** are classified by the bootstrap each test needs, not by what it
tests: `Unit` runs under a minimal TestCase with no application and no database;
`Integration` and `Feature` run under the full shell. `tests/UnitShell` holds what needs
the shell *without* a wrapping transaction — tests that manage their own database
lifecycle — and the `Integration` suite globs it.

**Test database:** tests use an in-memory SQLite database, so `pdo_sqlite` is required
(on Arch: `php-sqlite`).

**Memory:** the full suite needs more than the default 2G and dies about two thirds of
the way through. Run it as `php -d memory_limit=-1 vendor/bin/pest --compact`, or per
suite.

**Db2 test group:** the `db2` Pest group collects the tests that exercise what differs on a
Db2 connection (for i or LUW): schema build and introspection, real rollbacks, reserved-word columns,
`insertOrIgnore`, JSON path wheres, soft deletes with `is_deleted`, a live unique index, the
permission columns, a `/app` CRUD round trip and a queue round trip. The tag changes nothing
in the default suite: tagged tests keep running on SQLite under `phpunit.xml` like any other.
`phpunit.db2.xml` (application root) selects the group and sets `DB_CONNECTION=db2` by default (`DB_CONNECTION=db2_luw` selects LUW) without
forcing `DB_HOST`, `DB_PORT`, `DB_URL` or `DB_READ_HOSTS`, so the connection comes from the
shell or `.env` (`DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`,
`DB_PREFIX`, `DB_SCHEMA`). The environment guard refuses a remote `DB_HOST` unless
`ALLOW_REMOTE_TEST_DATABASE=1` is set knowingly. The run executes `migrate:fresh`, which drops every table in the target library: point it only at a dedicated, empty library.

```bash
composer test:db2                    # vendor/bin/pest -c phpunit.db2.xml --group=db2
vendor/bin/pest --group=db2          # the same tests on SQLite, default configuration
```

Tagged tests:

| Module | Test | Covers |
|--------|------|--------|
| application | `tests/Feature/Db2/Db2MigrateFreshTest` | `migrate:fresh --seed` exits 0 (bare test case, no wrapping transaction) |
| application | `tests/Feature/Db2/Db2UnicodeRoundTripTest` | `città €✓ 日本` written and read back through a varchar and a text column |
| Core | `Feature/Db2/Db2SchemaTest` | transaction rollback, schema introspection of `users`, indexes and foreign keys of `core_taxonomies`, reserved-word column `value` |
| Core | `Feature/Db2/Db2QueueRoundTripTest` | a job pushed on the database queue and worked off |
| Core | `Feature/Db2/Db2SetNullForeignKeyTest` | emulated `set null` key on `core_taxonomies.parent_id`: children nulled, orphan refused (`7F503` on LUW), catalog state (LUW only) |
| application | `tests/Feature/Db2/Db2LuwCatalogTest` | after `migrate:fresh` no inoperative trigger and no table outside the migrations (LUW only) |
| application | `tests/Feature/Db2/Db2TruncateTest` | `truncate()` after a write in a transaction fails with `25001` (LUW only) |
| CMS | `Feature/Db2/Db2LiveUniqueKeyTest` | two soft-deleted rows with one natural key, one live row, restore over a live row refused |
| Core | `Feature/Helpers/ModuleDatabaseActivatorChoicesTest` | the module rows `ModuleDatabaseActivator` inserts when missing |
| Core | `Feature/Authorization/InheritedPermissionTest` | permission and role columns |
| Core | `Integration/SoftDeletes/SoftDeletesSwitchTest` | soft deletes with `is_deleted` |
| CMS | `Feature/Models/CategoryTest` | taxonomy hierarchy and translation order |
| ERP | `Feature/Services/MovementPostingServiceTest` | `meta->erp_role` JSON path where |
| MES | `Feature/Machine/IdempotentWriterTest` | `insertOrIgnore` and its per-row fallback |
| Shop | `Feature/ProductStoredPropertyFilterTest` | `/app` CRUD list with filters on extended content |
| AI | `Feature/MediaAnalysis/MediaAnalysisModelTest` | live unique index on the content hash |
| SAO | `Feature/Models/ProjectTest` | project model round trip |

### Code Quality Tools

```bash
# Code style and IDE helpers
composer lint               # Fix code style and generate IDE helpers

# Static analysis
composer check              # Run PHPStan analysis
composer check:debt         # Count the errors the baseline is holding
composer fix                # Run PHPStan analysis with auto-fix
composer refactor           # Run Rector refactoring
```

`composer check` includes `phpstan-baseline.neon`, so it answers one question:
did this change make things worse. `[OK] No errors` means nothing new, not
nothing wrong. It is the one to run before a commit and in CI.

`composer check:debt` runs the same analysis with that include removed and
reports what is still frozen, broken down by identifier with the number of
distinct places each one comes from. A large count over few places is a single
fact reported once per class using a trait, which is usually where the cheap
fixes are. Add `-- --quiet` for the number alone.

Never add an entry to the baseline by hand. Fix the code, or, when a rule
genuinely cannot see something that is correct, add a scoped `ignoreErrors` entry
to `phpstan.neon` with the reason next to it, then regenerate:

```bash
vendor/bin/phpstan analyse --memory-limit=4G --generate-baseline phpstan-baseline.neon
```

### Version Management

Releases are cut by the maintainers with private tooling; do not bump versions or edit `CHANGELOG.md` by hand.

### Plan status

Lists the development plans of a repository, or of a whole workspace, with their progress, their modules and, with `--git-dates`, when their work started and finished. Run it from the application root:

```bash
composer run plan-status -- --open                  # plans still open
php scripts/plan-status.php --format=json --git-dates
```

Options, date rules and module rules are in [`docs/PLAN_STATUS.md`](docs/PLAN_STATUS.md).

### Third-party code

Core contains code derived from these MIT-licensed libraries, which it does not require as dependencies. Each license, with the upstream commit the code was taken from, is kept in [`NOTICES/`](NOTICES/), and the derived files carry a note in their header:

-   [sfolador/laravel-locked](https://github.com/sfolador/laravel-locked): record locking (`app/Locking`), see [`NOTICES/laravel-locked.md`](NOTICES/laravel-locked.md)
-   [reshadman/laravel-optimistic-locking](https://github.com/reshadman/laravel-optimistic-locking): optimistic locking (`HasOptimisticLocking`), see [`NOTICES/laravel-optimistic-locking.md`](NOTICES/laravel-optimistic-locking.md)
-   [cloudcake/laravel-approval](https://github.com/cloudcake/laravel-approval): approvals (`HasApprovals`, `Modification`, `ModificationVoteService`), see [`NOTICES/laravel-approval.md`](NOTICES/laravel-approval.md)
-   [overtrue/laravel-versionable](https://github.com/overtrue/laravel-versionable): versioning (`HasVersions`, `Version`, `VersionStrategy`), see [`NOTICES/laravel-versionable.md`](NOTICES/laravel-versionable.md).

Core also takes inspiration from, without deriving code from:

-   [vicgutt/laravel-inspect-db](https://github.com/VicGUTT/laravel-inspect-db): schema inspection (`app/Inspector`)

## Contributing

If you want to contribute to this project, follow these steps:

1. Fork the repository.
2. Create a new branch for your feature or correction.
3. Send a pull request.

## License

Core Module is open-sourced software licensed under the [GNU AGPL v3](https://www.gnu.org/licenses/agpl-3.0.html).

Copyright (c) 2025 Marco P. The full licence text is in [LICENSE](LICENSE).

## TODO and FIXME

This section tracks all pending tasks and issues that need to be addressed in the Core Module.

### High Priority

- [ ] **Database Compatibility Testing** - `Modules/Core/app/Models/DynamicEntity.php:104`
  - Test DynamicEntity with Oracle and SQL Server databases
  - Current implementation may not be fully compatible

- [ ] **Authentication Events Fix** - `Modules/Core/app/Models/Concerns/HasValidations.php:97`
  - FIXME: No events before retrieved, current implementation queries and then checks permissions
  - Need to implement proper event handling for user authorization

- [ ] **Development Middleware Cleanup** - `bootstrap/app.php:51`
  - TODO: Remove temporary middleware removals at end of development
  - Currently removes ValidateCsrfToken, EnsureEmailIsVerified, and AuthenticateSession

### Medium Priority

- [ ] **Database Index Optimization** - `Modules/Core/database/migrations/2019_05_31_042934_create_versions_table.php:26`
  - TODO: Consider adding index on versionable_type and versionable_id columns
  - Evaluate performance impact and implement if beneficial

- [ ] **Strict Mode Configuration** - `Modules/Core/app/Providers/CoreServiceProvider.php:298`
  - TODO: Strict mode prevents eager loading, application not yet ready
  - Need to review and implement proper eager loading strategies

- [ ] **CRUD Helper Relations** - `Modules/Core/app/Crud/CrudHelper.php:52`
  - TODO: Missing columns for relations when foreign key is on main table
  - Need to implement proper relation handling

- [ ] **Filter Grouping** - `Modules/Core/app/Crud/CrudHelper.php:99`
  - TODO: Need to implement filter disassembly and grouping for single relations
  - Current implementation may not handle complex filter scenarios properly

- [ ] **Sublevel Validation** - `Modules/Core/app/Crud/CrudHelper.php:255`
  - TODO: Current validation only works for first sublevel
  - Need to extend to support multiple sublevels

### Low Priority

- [ ] **Preview Record Management** - `Modules/Core/app/Http/Controllers/CrudController.php:304`
  - TODO: How to handle record preview? What to do with pending changes?
  - Need to implement proper preview functionality

- [ ] **Versioning Implementation** - `Modules/Core/app/Models/Concerns/HasVersions.php:161,166`
  - TODO: May need override for multiple primary keys
  - TODO: Complete implementation for versioning functionality

- [ ] **Entity Definition Testing** - `Modules/Core/app/Grids/Definitions/Entity.php:323,779`
  - TODO: May induce false paths if same sub-name exists in different sub-relations
  - TODO: Verify implementation, currently only sketched

### Notes

- Most TODO items are related to edge cases and advanced features
- Several items require testing with different database systems
- Some components need completion of implementation details
- Priority should be given to high-priority items that affect core functionality
