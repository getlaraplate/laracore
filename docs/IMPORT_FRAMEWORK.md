# Module import command framework

Core provides reusable infrastructure for module-owned bulk import commands. It deliberately does not register a runnable `core:import` command: the destination domain must remain visible in each concrete command name, such as `cms:import` or `erp:import`.

## Core components

| Component | Responsibility |
|---|---|
| `AbstractImportCommand` | Common command execution, options, bootstrap loading, interactive plugin selection, output, and exit codes |
| `BulkImporterInterface` | Neutral executable contract returning the imported root-record count; optional `OutputInterface` for console progress |
| `ConnectionAwareBulkImporterInterface` | Optional contract selecting the destination database connection for dry-run isolation |
| `BulkImporterResolverInterface` | Module-supplied validation and container resolution boundary |
| `ImportPluginDiscoveryInterface` | Module-supplied external plugin discovery boundary |
| `ContainerBulkImporterResolver` | Reusable container resolver parameterized by the accepted importer marker interface |
| `FilesystemImportPluginDiscovery` | Reusable Composer-loaded plugin scan parameterized by root and accepted contract |
| `BulkImportRunner` | Normal execution or default-connection transactional dry-run |

The abstract command is excluded from automatic module command discovery because only instantiable console commands are registered.

## Concrete module commands

A module command extends `AbstractImportCommand`, declares `$name` and `$description`, and injects module-aware resolver/discovery collaborators:

```php
final class ImportCommand extends AbstractImportCommand
{
    protected $name = 'example:import';

    protected $description = 'Import example records <fg=green>(Modules\\Example)</fg=green>';
}
```

Do not declare `$signature`. Core defines the shared options through `getOptions()`:

- `--importer=`: concrete importer FQCN;
- `--bootstrap=`: optional external Composer autoloader;
- `--arg=*`: repeatable importer constructor argument in `key=value` form;
- `--dry-run`: roll back writes on the connection declared by the importer, or the default connection;
- `--limit=`: non-negative import limit passed to the importer;
- `--no-search`: import without search indexing: no document is written and no embedding is generated;
- `--index-batch=`: distinct records indexed per bulk search flush (default `scout.chunk.searchable`, 500);
- `--fail-fast`: stop at the first failed record;
- `--max-same-error=`: stop after this many failed records with the same error, counted over the whole run (default 10); a value that is not a whole number of 1 or more is refused before the run starts;
- `--failure-report=`: also write the failed records as JSON to this path. A file that cannot be written is reported as an error after the summary and makes the run exit with a failure code; it never hides the outcome of the run.

Module marker interfaces should extend `Laraplate\Core\Import\Contracts\BulkImporterInterface`. Configure the module resolver and discovery with that marker so a command rejects importers targeting another module before execution.

## Failed records

One record that fails does not stop the run. An importer hands the failure to the run's `ImportFailureReport` (a singleton) as an `ImportFailure`, built by `ImportFailureClassifier::failure()` from the record's resource, external id, stage (`fetch`, `map`, `save`) and exception, and moves on to the next record. The report prints a line for each failure as it happens: `<resource> <id> [<stage>] <kind> error: <message>`.

The classifier gives each failure a kind:

| Kind | Errors | Effect |
|---|---|---|
| `record` | `RowImportException`, a missing model, an integrity violation, any error of the mapper that is not a `LogicException`, an `InvalidArgumentException` of the mapper such as an unreadable date or timezone, HTTP 4xx other than 401, 403 and 429 | Reported, the run goes on |
| `transient` | Connection errors, HTTP 429 and 5xx, deadlocks and lock waits | The importer may retry it; once it gives up, it counts as a record error |
| `systemic` | any other `LogicException`, a lost database connection, HTTP 401 and 403, anything unknown | The run stops at once |

Failures that trace back to the same error share a signature: the stage, the exception class and the first line of the message with digits, quotes and urls taken out. The readable message keeps a quoted name, such as `"title"` in an undefined array key, and replaces any other quoted value with `?`, since it can be payload. For a database error it is the SQLSTATE, the driver code and the constraint; for an HTTP error the status and the resource. The run stops, by throwing `ImportRunStoppedException`, when `--max-same-error` failures share one signature, at the first failure with `--fail-fast`, or at a systemic error. Different errors do not add up, and a success in between does not reset the count. An importer that passes the record's exception as the second argument of `add()` makes it the cause of the stop: the command then logs `Import run stopped` at `error` with the reason, the exception class and its frames, without its message or arguments, which can carry the payload.

At the end the command prints a summary, `Summary: X created, Y updated, Z unchanged, K kept because edited locally, S skipped, F failed.`, lists the records kept because they were edited locally, and shows the failed records in a table sorted by signature. The summary appears only when the importer reported to the report. A run with a failed record or a stop exits with a failure code. `--failure-report=path` writes the same content as JSON.

## Domain boundary

Core does not know source schemas, destination entities, import ordering, DTOs, upserters, accounting rules, inventory rules, or conflict policies. A module owns its destination pipeline and an external plugin owns source access and source-specific mapping.

Importers must call module services for protected domain mutations. They must not bypass posting, numbering, locking, inventory, accounting, audit, or authorization rules through raw writes.

## Dry-run guarantee

`BulkImportRunner` opens a transaction on the connection returned by an optional `ConnectionAwareBulkImporterInterface`, falling back to the current default connection, and restores its previous transaction nesting level. This rolls back database writes made on that connection only.

It does not roll back other connections, files, object storage, queued work, HTTP calls, or other external side effects. Importers receive `dryRun` as a named constructor parameter and are responsible for suppressing non-transactional effects. The command disables search indexing when dry-run is active.

## Search indexing during an import

The command runs the importer inside `Laraplate\Core\Search\DeferredSearchIndexing::run()`. While it runs, a `searchable()` call made by Scout's observer (or by the AI single-locale re-embed listener) does not index anything: it records the model class and its scout key. A searchable model saved inside a transaction is also recorded at save time, so an interruption between the commit and Scout's after-commit callbacks loses none of the models that transaction wrote. Several saves of the same record collapse into one entry, and only keys are kept in memory.

The recorded records are indexed through the bulk path every `--index-batch` distinct records and once at the end. A flush reloads them by key through the model's Scout import query (`makeAllSearchableQuery()`), skips rows deleted in the meantime or no longer searchable, then calls `makeSearchableInBulk()`: one `ModelsRequireIndexing` pre-process pass (embeddings for every stale locale in one batched call) and adaptive engine writes.

Where that work runs depends on the queue. When `scout.queue` is on and the default queue connection is not `sync`, a flush only queues one `Search\Jobs\IndexDeferredSearchChunkJob` per chunk of keys on the `scout.queue.queue` queue (`indexing`), and a worker reloads and indexes the chunk there: the import does not wait for embeddings or engine writes, and a failing document fails that job (retried with the `scout.queue` settings) instead of the import. Otherwise the flush indexes each chunk in the import process.

The command prints one line per flushed chunk: `Search: queued 500 Content record(s) for bulk indexing`, or `Search: indexed 500 Content record(s) in 8400ms` when the chunk is indexed in place. The count includes every searchable model the import saved (categories, tags, contributors, locations), so a flush can come sooner than `--index-batch` imported contents.

- A threshold flush never runs inside an open transaction: it waits for the commit, and a rollback leaves the keys pending for the next flush.
- When the importer throws, the records already committed are flushed before the exception propagates.
- Records become searchable in blocks, not one by one.
- Ctrl+C (SIGINT), when records are waiting to be indexed, asks what to do: index them and quit (the default; a flush already in progress is finished), quit at once, or resume the import. Indexing and quitting rolls back the record being imported at that moment and exits with status 130. SIGTERM, or a run started with `--no-interaction` or without a terminal, indexes and quits without asking (status 143 for SIGTERM). A second Ctrl+C while indexing quits at once. Quitting at once still prints the summary and writes the `--failure-report` file first. `Import\Support\ImportInterruptHandler` implements this; it needs the `pcntl` extension.
- Quitting at once, `kill -9`, or a fatal error (out of memory) leave up to `--index-batch` minus one records unindexed; recover them with `scout:import {Model}` (and `ai:embeddings:repair` when vectors are enabled).
- With `--no-search` or `--dry-run` the recorded calls are dropped instead. Removals (`unsearchable()`) are never deferred.

Other bulk code can use the same service: `app(DeferredSearchIndexing::class)->run($callback, $batchSize, discard: false, onFlush: null)`; `onFlush` receives the model class, the record count, whether the chunk was queued, and the milliseconds it took. A nested `run()` joins the outer one. `interrupt()` stops a run by throwing `Search\Exceptions\DeferredRunInterruptedException`, at once or right after the flush in progress; the run indexes what it recorded while the exception propagates. The exception deliberately extends `Exception`, not `RuntimeException`, so code wrapping runtime failures into row errors does not swallow it.

## Imports versus synchronization

This framework executes bounded, operator-triggered imports. Continuous external-system synchronization is a separate layer that may reuse importer pipelines but also requires explicit cursors, remote identity, idempotency, conflict policy, direction, retries, observability, and scheduling. Those concerns must not be added implicitly to `AbstractImportCommand`.

## External record identities

`RecordOriginRegistry` is the source-neutral persistence boundary for imported record identities. An identity is the tuple `(referable_type, source_key, external_id)`; adapters should qualify `source_key` by source instance or group when the upstream identifier is not globally unique. A malformed `url` from the source is stored as `null` rather than failing the record: `RecordOrigin::isValidUrl()` is the same rule the model applies to manual attributions.

`RecordOriginRegistry::origins()` reads the identities of a whole list of external ids at once, in chunks of 500, as `RecordOriginSnapshot` objects: the local id, the stored fingerprint, the source date in UTC and when the import last wrote the row. A destination module decides a re-run from them without one query per record.

Adapters compute a lowercase SHA-256 fingerprint from normalized source fields and may supply the source modification timestamp as evidence. The registry reports `Missing`, `Unchanged`, or `Changed`, stores provenance on the referable model's database connection, and never decides whether the destination record may be changed. Destination modules own that policy. Source timestamps never replace destination `created_at` or `updated_at` values.

## Interactive bulk import (upload → map → preview → run)

Distinct from the CLI framework above, Core also provides an **interactive**, entity-agnostic bulk import: a user uploads a file, maps its columns to a target entity's fields through dropdowns with a spreadsheet-like preview, and runs the import as a queued job. It is surfaced by the SPA (`/app/crud/imports`) and a Filament monitoring resource.

| Component | Responsibility |
|---|---|
| `EntityImporterInterface` + `EntityImporterRegistry` | The open, per-entity contract (`key`, `label`, `fields`, `import(row, ctx)`) and the singleton registry modules register into from their provider's `boot`. Only registered entities are importable. |
| `ImportField` | One mappable target field a source column can map to (`name`, `label`, `required`, `aliases`). |
| `SourceReaderInterface` + `SourceReaderFactory` | Streaming readers per `ImportSourceFormat`: CSV (`league/csv`), XLSX/ODS (`openspout`), JSON (in-process). SQL is deliberately deferred. |
| `ImportPreviewService` | Detected columns, sample rows, target fields and a header auto-matched mapping suggestion. |
| `ImportSession` / `ImportRowError` | The durable record (`core_import_sessions`): mapping, status, per-outcome counters; and the per-row failure report (`core_import_row_errors`). |
| `ImportRunner` + `ProcessImportSessionJob` | Streams the source, per-chunk commit (durable progress), each row in its own savepoint so a failing row rolls back only itself and lands in the report; fires `ImportSessionCompleted` / `ImportSessionFailed`. |
| `ImportLauncher` | The shared "every required field must be mapped before running, then queue" rule, used by both the API controller and the Filament run action. |
| `SendImportFinishedNotification` → `ImportFinishedNotification` | The listener on the two terminal events sends an in-app database notification to the user who launched the import (skipped when the session has no owner). |
| `ImportRelationField` + `RelationValueResolver` | Declares a mapped column that resolves to one or more **related** records by their natural key (slug/name/code), and the reusable engine that turns a possibly multi-value cell into a list of ids. The importer supplies only two domain callbacks — how to find a token, and (for `onMissing: create`) how to create it — while the framework owns splitting, trimming, de-duplication and the missing-token policy. |
| `ImportAuthorization` + `ImportTargetResolver` | Who may import an entity and who may open a session; finds the model an importer writes. |
| `ActingAs` + `ImportWriteGuard` | Sign the author in while a row is written, and hold the row to what the CRUD asks for that record. |

An entity importer validates the mapped row, upserts idempotently (typically via `RecordOriginRegistry`), and returns `Created`/`Updated`/`Skipped` or raises `RowImportException` for a per-row failure. Registered importers today:

| Key | Module | Natural key / dedupe | Notes |
|---|---|---|---|
| `core.user` | Core | email | Reference importer. |
| `sao.ticket` | SAO | `TicketLink` / `RecordOrigin` external id | The tracker "file-dump" path. |
| `cms.tag` | CMS | translated slug, the given one or that of the name | One tag per locale and slug, whatever its `type`: a row gives its type only to a tag that has none. |
| `cms.contributor` | CMS | name (unique) | Anchored to the `contributors` entity's default preset. |
| `cms.category` | CMS | slug | Hierarchy via an optional `parent` column (slug/name). |
| `cms.content` | CMS | translated slug | Attaches `tags` (by name, created on the fly), `categories` and `contributors` (by slug/name, must pre-exist) from multi-value columns via `RelationValueResolver`. |
| `erp.item` | ERP | `(company, sku)` | Materials/products; company from a column or the active company context. |
| `erp.party` | ERP | `(company, vat)` or `(company, name)` | Customers/suppliers via the `is_customer`/`is_supplier` flags. |

A module adds an importable entity by implementing `EntityImporterInterface` and registering it from its provider's `boot`; the framework never touches an arbitrary table.

### Permissions

Importing an entity asks **`insert` and `update` on the table of the model it writes**, the same permissions the CRUD asks (`{connection}.{table}.{operation}`), always on the guard `web`: also from the backoffice, whose people sign in on `admin`. A superadmin passes.

| Address | Who |
|---|---|
| `GET /imports/entities` | Lists the entities the person may import |
| `POST /imports` | Who may import the entity; otherwise 403, also for a key that is not registered (a superadmin gets the 422 of the validation) |
| `GET /imports/{id}`, `GET /imports/{id}/errors` | The author of the session and a superadmin; anybody else gets the 404 of a session that does not exist |
| `GET /imports/{id}/preview`, `PUT /imports/{id}/mapping`, `POST /imports/{id}/run` | The same people, who must also be allowed to import the entity (403) |

The `run` and the failure report buttons of the backoffice follow the same rule for the person who presses them. `ImportSession` and `ImportRowError` refuse the writes of the generic CRUD: only the import writes them.

**The job runs as the author of the session**, whoever launched it, with what the author holds at that moment. It asks again before each chunk of 200 rows. When the author may not import the entity any more, or can no longer sign in, the session is marked failed at once, the rows already committed stay, and the author is notified. A session without an author does not run: the file has to be uploaded again. Code of the system that wants to run a session with nobody signed in calls `ImportRunner::process()` itself; the console commands above ask nothing either.

While a row is written the author is signed in on `web`, and signed out right after. Whatever the CRUD refuses to that person for a record is a failed row, and the import goes on:

- the events of the models: `insert`, `update`, `select` for every record that is read, `delete`, `restore`, on the target and on any other model written along the way (`cms.content` needs `insert` on tags to create one, `erp.party` needs it on counterparties);
- the rows the ACL of `update` leaves out, and `restore` for a record that leaves the bin with a plain save;
- `publish` for a change of the validity dates;
- a related record attached or detached through a pivot model, when the author cannot read it;
- a record locked by somebody else, or whose deletion waits for approval;
- a change that needs an approval: an import does not send requests for approval.

The last two hold for the columns of a record, for its translations and for its relations through a pivot model. A translation and a pivot row live in tables of their own, so `ImportWriteGuard` asks the record they belong to before either is written: `update` and its ACL, the lock, the waiting deletion, and the approval rule of the model (`HasApprovals::partsWouldRequireApproval()`). A content that is live therefore needs `approve` for its title, its tags, its categories and its contributors alike; a draft does not, and a category asks an approval only for its validity dates, as in the CRUD. A row that changes nothing is imported, and the parts of a record the row creates belong to its insert.

What fires no model event is asked nothing: a write through the query builder, whether to the table of the importer or to another one, and a many-to-many relation without a pivot model (`using()`). The same goes for a translation saved on its own when its model names no parent (`IsPartOfParent`), such as the one of a taxonomy: write it with `setTranslation()`. An importer that needs one of these asks the permission itself.

The report says the same words for all of them, and nothing of the record. A broken validation rule is reported by field; an unexpected error is reported without SQL and without values, and so is the reason of an import that fails as a whole. When its message names a path, or something that looks like one, both say `Unexpected error: the details are in the log of the application.` and the message is a warning in the log. The report keeps the values of the failed row except the ones of the columns the model hides (`$hidden`), such as the password of a user: a field of an importer carries the name of its column for this to work.

An author therefore also needs `select` on the table to change existing records, and on the tables the importer reads: `cms.contributor`, `cms.category` and `cms.content` read entities and presets, as the CRUD does for the same records; `erp.item` and `erp.party` read companies; `sao.ticket` reads projects, ticket types, workflow schemes and ticket statuses.

#### The table of an importer

An importer names its model by implementing `ModelAwareEntityImporterInterface`:

```php
final readonly class WidgetImporter implements ModelAwareEntityImporterInterface
{
    public function targetModel(): string
    {
        return Widget::class;
    }

    // key(), label(), fields(), import()
}
```

One that does not is matched by name, when all three agree: the class `{Root}\Import\{Entity}Importer`, the key `{module}.{entity}` and the model `{Root}\Models\{Entity}`. When neither gives a model that exists and is not abstract, only a superadmin may use the importer and a warning in the log says how to open it; the other entities are not affected.

A module that writes a password, or any value its model transforms when it is set, validates it in the importer: the rules of the model see the transformed value.

### Relations by natural key

Foreign keys are never expressed as internal ids in a source file — a row references a related record by the same human-readable natural key an operator would type (a slug, name or code). A to-one relation resolves that key inline (e.g. `cms.category.parent`, `erp.item.company`). A to-many or cross-entity relation is declared as an `ImportRelationField` and resolved through `RelationValueResolver`, which splits a multi-value cell (`"news, politics"`), de-duplicates the tokens, and applies the field's `OnMissingRelation` policy to any token that matches nothing:

- `create` — provision the related record from the token (tags, cheap folksonomy);
- `error` — fail the row with a per-field message (categories, contributors: curated, so import them first);
- `skip` — silently drop the unmatched token.

`cms.content` is the reference implementation: it attaches tags, categories and contributors in the same row without the file ever carrying an id.

### In-app notifications

When a queued import ends, `SendImportFinishedNotification` (listening on `ImportSessionCompleted` / `ImportSessionFailed`) sends an `ImportFinishedNotification` to the user who launched it — a Laravel **database** notification, the same store two surfaces read:

- the **SPA** notification tray (`NotificationBell`, mounted once in the shared `AppShell`), and
- Filament's **native** database-notifications bell (`->databaseNotifications()`).

The notification payload is UI-locale-agnostic — a machine `type` (`import.finished`) plus a `meta` bag (per-outcome counts) the SPA localizes itself, with English `title`/`body` as a backoffice fallback — and carries the module `scope` (the imported entity's module) and a **semantic** `action` target (`{ target: 'import_session', id, view }`) that each surface resolves to its own route. The `notifications` table adds one derived column, `module_name` (mirrored from `data->scope` by the `Notification` model on save), so a module-scoped tray filters at the database level.

`GET /app/notifications` (optionally `?scope=`), `.../unread-count`, `POST .../{id}/read` and `.../read-all` back the SPA tray, each bound to the authenticated user. Both bells refresh by **polling** (SPA: unread-count on a ~30s interval, list on open; Filament: 30s) — real-time broadcast is a later, additive upgrade.
