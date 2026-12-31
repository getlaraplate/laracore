---
module: core
audience: developer
---
# Interactive bulk import — developer and operator guide

Entity-agnostic, upload-driven bulk import: upload → map → preview → queued run → per-row failure report → in-app notification. Distinct from the CLI `AbstractImportCommand` framework. The human-facing design reference is `Modules/Core/docs/IMPORT_FRAMEWORK.md`; this file is the assistant-oriented summary.

## Pipeline

```text
upload  -> ImportSession (core_import_sessions, status=draft) + SourceReaderFactory column detection
map     -> ImportPreviewService (columns, sample rows, target fields, suggested mapping)
launch  -> ImportAuthorization (person and author) + ImportLauncher (every required field mapped) -> ProcessImportSessionJob (queued)
run     -> ImportRunner::processAsAuthor: author asked again per chunk, per-chunk commit, per-row savepoint
             each row written as the author (ActingAs, guard web) under ImportWriteGuard
             success -> EntityImporterInterface::import(row, ctx) -> Created|Updated|Skipped
             failure -> RowImportException, validation, refused record -> core_import_row_errors (report)
             author may not import any more -> session failed, no retry
done    -> ImportSessionCompleted | ImportSessionFailed
notify  -> SendImportFinishedNotification -> ImportFinishedNotification (database channel)
```

## Components

| Component | Responsibility |
|---|---|
| `EntityImporterInterface` + `EntityImporterRegistry` | Per-entity contract (`key`, `label`, `fields`, `import(row, ctx)`) and the open singleton registry modules register into from their provider `boot`. Only registered entities are importable. |
| `ImportField` / `ImportRelationField` | A mappable target field; the relation variant additionally carries `multiple`, `separator` and an `OnMissingRelation` policy, surfaced in the serialized field payload so the SPA renders relation columns distinctly. |
| `SourceReaderInterface` + `SourceReaderFactory` | Streaming readers per format: CSV (`league/csv`), XLSX/ODS (`openspout`), JSON. |
| `ImportPreviewService` | Detected columns, sample rows, target fields, header auto-match. |
| `ImportRunner` + `ProcessImportSessionJob` | Per-chunk commit (durable progress), each row in its own savepoint; fires the terminal events. |
| `ImportAuthorization` | `insert` + `update` on the table of the target model, on guard `web`; a session is for its author and for a superadmin. |
| `ImportTargetResolver` | The model of an importer: `ModelAwareEntityImporterInterface::targetModel()`, or the names of importer, key and model when they agree; no usable model (missing, abstract, no Eloquent model) means superadmin only. |
| `ActingAs` | Signs a person in for the length of a callback and restores the previous guard and person, also on failure. |
| `ImportWriteGuard` | Per record, what the CRUD asks around the save: ACL rows, `restore`, `publish`, readable related records, no request for approval. For a translation or a pivot row it asks the owner: `update` and its ACL, lock, waiting deletion, approval rule. |
| `RelationValueResolver` | Splits a multi-value cell, de-duplicates tokens, applies the missing-token policy; importer supplies find (and, for `create`, create) callbacks. |
| `RecordOriginRegistry` | Idempotent dedupe by external identity `(referable_type, source_key, external_id)`. |

## Permissions

- Listing, upload, preview, mapping and run ask `insert` and `update` on the target table, as the CRUD does (`AuthorizationService::userHolds`). Refused: 403. The session of another person: 404.
- The job runs with the permissions of the **author**, read again at the start and before each chunk, whoever launched it. Refused: the session is failed and the author notified. No author: it does not run.
- What the CRUD refuses to the author for one record is a failed row with one neutral message; the import goes on.
- Approval, lock and waiting deletion hold for the columns, the translations and the relations (through a pivot model) of a record. Writes that fire no model event (query builder, a relation without `using()`) are asked nothing: the importer asks.
- `raw` of a failed row, and its CSV, leave out the columns the target model hides. An unexpected error of a row and the reason of a failed session come from `ImportFailureClassifier::messageForReport()`: no SQL, values or URLs, and a fixed sentence plus a warning in the log when the message seems to name a path. The console imports use `message()`.
- Other models written along the way are asked by their own model events: `cms.content` creates tags (`insert` on tags), `erp.party` writes the counterparty.
- The author needs `select` on the target table to change existing records and on the tables the importer reads (entities and presets for the CMS importers with a preset, companies for ERP, projects and ticket configuration for SAO).
- `ImportRunner::process()` runs a session as the system, with nobody signed in; the console imports ask nothing.
- `ImportSession` and `ImportRowError` refuse the writes of the generic CRUD.

## Relations by natural key

Foreign keys never appear as internal ids in the source. To-one relations resolve inline (`cms.category.parent`, `erp.item.company`). To-many / cross-entity relations use `ImportRelationField` + `RelationValueResolver` with `OnMissingRelation`:

- `Create` — provision the related record from the token (needs a create callback);
- `Error` — fail the row with a per-field `RowImportException`;
- `Skip` — drop the unmatched token.

`cms.content` is the reference: it attaches tags (create), categories and contributors (error, must pre-exist) from multi-value columns. Lookups load the full related row (not a single column), so the dynamic-content models' auto-eager-loaded relations do not trip strict attribute access.

## Notifications

`SendImportFinishedNotification` listens on both terminal events (registered in `CoreServiceProvider::registerImportListeners`) and notifies `ImportSession::user` (skipped when null) with `ImportFinishedNotification` over the **database** channel.

- Table: framework-standard `notifications` (unprefixed) so Laravel's Notifiable and Filament's native bell both find it, plus one derived column `module_name`.
- `Laraplate\Core\Models\Notification extends DatabaseNotification` mirrors `data->scope` into `module_name` on save (portable pgsql/sqlite; no DB generated column) and adds a `forModule` scope. `User::notifications()` is overridden to read/write through it.
- Payload (`toArray`): `type=import.finished`, `level` (success|warning|danger), `scope` (module from `entity_key` prefix), English `title`/`body` fallback, a **semantic** `action` (`{ target: 'import_session', id, view }`), and a `meta` counts bag the SPA localizes.
- Endpoints (auth-bound, user-scoped): `GET /app/notifications` (optional `?scope=`) → `{ data, meta.unread }`, `GET .../unread-count`, `POST .../{id}/read`, `POST .../read-all`.
- Filament: `->databaseNotifications()->databaseNotificationsPolling('30s')` on the admin panel — same table, zero bespoke UI.
- SPA (ui-core): `createNotificationsClient` (wired into `createLaraplateClient` as `notifications`), `useNotifications` composable (list, unread badge, read mutations, ~30s unread poll auto-stopped on scope dispose), and `NotificationBell` mounted once in the shared `AppShell` (prop `notifications` + `notificationScope`, emits `notification-select` for the app to resolve to its own route).
- Delivery is **polling** on both surfaces; real-time broadcast (Echo + `ShouldBroadcast`) is an additive future upgrade.

## Adding an importable entity

Implement `ModelAwareEntityImporterInterface` (an `EntityImporterInterface` that names its model with `targetModel()`), declare its `fields()` (add `ImportRelationField::toField()` for relation columns), upsert idempotently in `import(row, ctx)` returning an `ImportRowOutcome` or raising `RowImportException`, and register it from the module provider's `boot`. Registered today: `core.user`, `sao.ticket`, `cms.tag`, `cms.contributor`, `cms.category`, `cms.content`, `erp.item`, `erp.party`.
