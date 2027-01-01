# Core module — platform runtime and cross-cutting capabilities

## Purpose

`Core` is the platform runtime for Laraplate. It owns identity and authentication (Fortify + Sanctum + social + 2FA + impersonation + license), authorization (Spatie roles/permissions + row-level ACLs), the record lifecycle stack (`SoftDeletes`, `HasVersions`, `HasApprovals`, `HasValidity`, `HasLocks`, `HasOptimisticLocking`), the dynamic-entity infrastructure (`Entity`/`Preset`/`Presettable`/`Field`), the schema inspector + `DynamicEntity` runtime, the CRUD pipeline (`CrudService` + `AuthorizationService` + `QueryBuilder`), the translations stack (`HasTranslations` + `LocaleContext` + `LocaleScope`), the search abstractions (`Searchable` + `SchemaDefinition` + `ISearchEngine`), the Core Graph framework (`GraphService`, graph requests, traversal, providers, and stats), the canonical `Place` + geocoding contracts, and the table-backed module activator. Other modules (`AI`, `CMS`, `ERP`, `MES`) consume these primitives instead of reinventing them.

### Module boundaries

Every other module in Laraplate depends on Core. HTTP/Filament/Artisan entry points pass through Fortify/Sanctum and Core middleware; controllers and services use `CrudService` (or directly Eloquent on `Core\Overrides\Model`) which consumes `AuthorizationService` + `AclResolverService` + `QueryBuilder` to enforce permissions and ACL filters. The dynamic-entity stack (`Entity`/`Preset`/`Presettable`/`Field`) is shared across CMS/ERP. Search routes through `Searchable` + `ISearchEngine`, with optional AI overrides (`IReranker`, `ISearchPlanner`, `IQueryIntentParser`). Graph routes live under `/crud/graph/*` and reuse CRUD entity resolution, request semantics, authorization, and response conventions. Geocoding goes via `IGeocodingService` (Nominatim or Google Maps). Module activation is driven by `ModuleDatabaseActivator` reading the `core_modules` table.

```mermaid
flowchart TB
  subgraph entry [Entry points]
    Http[Http controllers]
    Filament[Filament panels]
    Artisan[Artisan commands]
  end
  subgraph identity [Identity stack]
    Fortify[Fortify + 2FA]
    Sanctum[Sanctum]
    Social[Socialite]
    Impersonate[Impersonate]
    License[License model]
  end
  subgraph authz [Authorization]
    Roles[Spatie Role]
    Perms[Spatie Permission]
    Acls[ACL rows]
    AclSvc[AclResolverService]
    AuthSvc[AuthorizationService]
  end
  subgraph crud [CRUD pipeline]
    CrudSvc[CrudService]
    QB[QueryBuilder]
  end
  subgraph lifecycle [Lifecycle traits]
    Soft[SoftDeletes]
    Vers[HasVersions]
    App[HasApprovals]
    Val[HasValidity]
    Locks[HasLocks plus HasOptimisticLocking]
  end
  subgraph dyn [Dynamic entities]
    Entity[Entity abstract]
    Preset[Preset abstract]
    Presettable[Presettable snapshot]
    Field[Field]
    Inspect[SchemaInspector]
    DynEnt[DynamicEntity]
  end
  subgraph i18n [Translations]
    HasTrans[HasTranslations]
    Locale[LocaleContext + LocaleScope]
  end
  subgraph search [Search]
    SearchTrait[Searchable trait]
    Schema[SchemaDefinition]
    Engines[ISearchEngine impls]
  end
  subgraph graph [Graph]
    GraphSvc[GraphService]
    Traversal[GraphTraversal]
    Providers[GraphProviderRegistry]
  end
  subgraph place [Geo]
    PlaceM[Place]
    Geo[IGeocodingService]
  end
  Settings[Setting + ModuleDatabaseActivator]
  Modules[(AI / CMS / ERP / MES)]

  entry --> Fortify
  entry --> CrudSvc
  CrudSvc --> AuthSvc --> AclSvc --> Acls
  AuthSvc --> Perms --> Roles
  CrudSvc --> QB
  Modules --> CrudSvc
  Modules --> lifecycle
  Modules --> dyn
  Modules --> i18n
  Modules --> search
  Modules --> GraphSvc
  GraphSvc --> Traversal
  GraphSvc --> Providers
  Modules --> place
  Settings -.->|toggles| lifecycle
  Settings -.->|active_modules| Modules
```

## Capability map

### Identity, authentication and license

`Core\Models\User` extends Laravel's base auth user and stacks `HasRoles` (Spatie), `ApprovesChanges` (Approval), `HasVersions`, `HasValidity`, `HasLocks`, `SoftDeletes`, `TwoFactorAuthenticatable`, and `Impersonate`. Login flows are wired through Fortify (with optional 2FA via the `core.auth.two_factor.enabled` runtime setting) and optional Socialite providers. The `License` model is one-to-one with users (`users.license_id`) and joins on validity windows; commands `auth:licenses`, `auth:free-all-licenses`, and `auth:free-expired-licenses` reconcile state. `Impersonate` is gated by `User::canImpersonate()` (super-admin or `users.impersonate` permission); Filament panel access is decided by `canAccessPanel()` which short-circuits for super-admins.

**Login methods and the second factor.** Password, social and passkey logins are independent runtime switches (`auth.social_login.enabled`, `auth.passkeys.enabled`; the password login is always on). Each login method declares through `IAuthenticationProvider::satisfiesSecondFactor()` whether it already carries a second factor, and `RedirectIfSecondFactorRequired` (Fortify's two-factor redirect, replaced) asks for the TOTP only when it does not:

| Method | Switch | Creates users | TOTP challenge |
|---|---|---|---|
| Password | always on | only through `auth.registration.enabled` | yes, when the user confirmed a TOTP and `auth.two_factor.enabled` is on |
| Social | `auth.social_login.enabled` | only when `auth.registration.enabled` is on; a known `social_id` always logs in; a known email on another account type is refused. The user row keeps `social_id` and `social_service`; the provider's tokens (`social_token`, `social_refresh_token`, `social_token_secret`) are stored encrypted and never serialized | no (the provider owns it) |
| Passkey | `auth.passkeys.enabled` | never (registered by a logged-in user, with password confirmation) | no (device possession plus biometric or PIN) |

**Sign in attempts.** `auth.login.max_attempts` (integer, group `auth`, default `5`) is how many sign in attempts a minute one account may take from one address; the next one is answered `429`. `0` turns the limit off, and nothing else does: a missing row (a database not reseeded yet), `null`, a negative number or anything that is not a whole number counts as `5`. With `0` nothing in Core slows down someone who tries passwords, so use it only when something in front of the application does. A change holds from the next request once it is approved: without the permission to approve settings, saving only creates a pending change.

- Who is counted: `Auth\LoginIdentifier` reads the identifier for the limiter and for `FortifyCredentialsProvider` alike, the `username` when the request has one, else the `email`, and the body before the query string. Case, accents, spaces and invisible characters do not make a new account. A database may match more spellings than that (a `_ci` collation of MySQL or MariaDB holds a one in a circle equal to `1`): the provider refuses an account whose stored username or email is not counted under the key of what was typed, so a password succeeds only where its attempt was counted. A request that names nobody (a list, nothing, text no database reads) is counted for its address and gets the ordinary refusal.
- `Auth\LoginAttemptLimit` reads the setting through `PerModelSettingResolver`, not with `config()`: Laravel sorts the throttle middleware before `ApplyDatabaseSettingsOverlay`, so a named limiter on a `web` route does not see the settings of its own request in the configuration.
- The username and the email of one account are counted apart, and the backoffice apart from the sign in address. One address can therefore reach three times the number on one account: by email, by username and in the backoffice (15 a minute with the default).
- Attempts are counted by the address Laravel sees. Behind a proxy without trusted proxies configured that is the proxy for every visitor: attempts are counted together, and one visitor can lock the others out.
- The backoffice sign in (`Filament\Pages\Login`) follows the same setting, `0` included. As Filament does, it counts every attempt of an address together, whatever the account. An application that replaces the page with its own `->login()` keeps the limit of that page.
- The codes of the second factor keep their own fixed limit (`two-factor`, five a minute), also with `0`, because six digits without a limit can be guessed. The `im-still-here` limiter (six a minute) does not follow the setting either.

A passkey login runs the account checks of the password flow before the session starts (`PasskeyLoginAuthorizer`: active account, at least one role, verified email when required, license) plus the optional module `scope`. Passkeys live in `core_passkeys` (`Core\Models\Passkey` on the `laravel/passkeys` package, pre-1.0). The relying party id is the host of `APP_URL`, so changing the domain invalidates the registered passkeys. Listing and revoking passkeys is a UI concern; the Fortify routes (`/passkeys/...`, `/user/passkeys`) exist when the switch is on.

**Usernames.** A username is public, so it comes from the name and never from the email. A user created without one (registration, an import row without one, a social login whose nickname is missing or taken, code that leaves it out) gets the slug of its name when the name gives one, holds no `@` and the slug is free; otherwise `user-{id}`, and a taken result gets `-{id}` until it is free. Taken names are compared in any letter case and soft-deleted users count. `UserObserver` sets the slug on `saving`, before the model's validation, and when the id is needed it leaves a `pending-{uuid}` placeholder that a `created` listener the model registers before its traits replaces with an UPDATE of the username alone, so the creation version never holds it and the listeners of the creating save see no other attribute as changed. A slug that was free when checked but that a user created meanwhile took makes the insert fail on the unique index: `User::insertAndSetId()` retries that insert alone once with the placeholder (in a savepoint on PostgreSQL, so an open transaction stays usable; the `engines` group proves it). A username given explicitly is kept, and a clash on it fails. The user importer keeps the username a row gives when it is free, and the social login gives the provider nickname only to a user it creates and only when it is free; a known social user keeps its username on every later login. When Core is installed into an application whose `users` table already has rows, the users migration adds `username` nullable, fills it with the same rule by ascending id (`Database\UsernameBackfill`, chunked, portable queries only), then makes it required and adds the unique index `users_username_UN`; a run interrupted after the column was added completes on the next one. Each column the migration adds is claimed first in `core_added_columns` (`Database\AddedColumns`), so its rollback drops only those, with the keys it gave them: the columns the application had before, such as Fortify's two-factor columns, its soft deletes or a `license_id`, keep their data. The first claim also writes a `migrated` row (column `*`), so a run that found every column in place, such as on a table restored from another Laraplate database, is recorded and its rollback drops nothing. A database migrated before the claims existed has no such table, and one loaded from a schema dump has it without rows: there the rollback drops the explicit columns, which only Laraplate could have added, and keeps the soft delete, lock and validity columns, which the application may have had, naming them in a warning. A record table created by the branch before the change kinds existed is read as claims only and gets its `change_kind` column on the next write. Each existing row's `valid_from` is its `created_at`, or the time of the migration when it has none; a `valid_from` the application had keeps its values, and one an interrupted run added is filled on the rerun. On SQLite, which cannot add a STORED column or a column with a non-constant default to a table with rows, `is_deleted` is added VIRTUAL and `valid_from` nullable and filled, then both get their fresh-install shape through a table rebuild; the other engines add `valid_from` required with the current time as default and then set it from `created_at` in one UPDATE. `UsernameBackfill::plan()` counts the rows it would fill and how many get an id suffix. On Db2, whose grammar cannot change a column, `UsernameBackfill::makeRequired()` runs `ALTER TABLE ... ALTER COLUMN username SET NOT NULL`, followed on Db2 for LUW by `CALL SYSPROC.ADMIN_CMD('REORG TABLE ...')`, since the alter leaves the table reorg-pending; Db2 for i needs no REORG. The REORG commits the open unit of work before it starts, so on Db2 for LUW the migration is not atomic: the claims, the column and the backfill are committed there, and a failure after it leaves them. Every step checks what is done, so a rerun completes the migration, and a rollback after it drops what was claimed.

**Scoped login (module SPAs).** The login accepts an optional `scope` (a module slug, e.g. `sao`) which module UIs send from their app config. When present, `Fortify::authenticateUsing` calls `AuthorizationService::userHasModuleAccess($user, $scope)` and rejects the login (validation error `auth.module_scope_denied`) unless the user holds at least one permission on that module's entities; no scope means an ordinary login. The check is a single indexed lookup on the `permissions.module_name` generated column (the table prefix before the first underscore, e.g. `sao_tickets` → `sao`; generated via STORED expressions on Postgres/MySQL, VIRTUAL columns on Oracle and triggers on SQLite and Db2, alongside `connection_name`/`table_name`), covering direct permissions and permissions granted via the user's roles. Super admins always pass. **Every module SPA logs in scoped to its own module** — this is a shared frontend convention (see the UI monorepo `CLAUDE.md`).

**After a login.** Two listeners on `Illuminate\Auth\Events\Login`, registered explicitly in Core's `EventServiceProvider` (event discovery does not scan module folders). `AfterLoginListener` stamps `users.last_login_at` and, with the `core.auth.licenses.enabled` setting on, assigns a free license to a user who has none; an impersonation session only logs who is impersonating whom. `LogoutOtherDevicesListener` ends the user's sessions on every other device when licenses are on, since a license is one seat; super admins hold no seat and are exempt, as they are from every license check. It needs the password in clear, so it only acts on password logins (it reads the password from the `Attempting` event of the same request and holds it in a scoped instance); social login, impersonation and remember-me cookies leave other sessions alone. Other sessions are detected through the `AuthenticateSession` middleware.

**Locked user accounts.** A lock on a user row blocks edits to the account, not the account's use. `User::attributesWritableWhileLocked()` lets `remember_token` and `last_login_at` through; the `eloquent` user provider is replaced by `Locking\LockAwareUserProvider`, which suspends the lock guard for the password rehash done after credentials are validated (a hash of the same secret, not a password change).

#### User temporal validity (temporary accounts)

The `users` table includes `valid_from` and `valid_to` (via `MigrateUtils::timestamps(..., hasValidity: true)`). `User` composes `HasValidity` so accounts can be **time-boxed**: a temporary user stops being valid when `valid_to` is in the past, without soft-delete or manual intervention.

| Pattern | `valid_from` | `valid_to` | Runtime helpers |
| --- | --- | --- | --- |
| Permanent (seeded system users) | `now()` | `null` | `isValid()` while `valid_from <= today` |
| Temporary / contractor | start datetime | end datetime | `isValid()` inside window; `isExpired()` after `valid_to` |
| Scheduled (not yet active) | future | optional end | `isScheduled()` |
| Unset / draft | `null` | `null` | `isDraft()` — treat as inactive for access decisions |

Set the window with mass assignment, Filament, or `User::publish(?Carbon $valid_from, ?Carbon $valid_to)` / `unpublish()` from `HasValidity`. Query helpers: `User::query()->valid()`, `->expired()`, `->scheduled()`, `->draft()`.

Unlike CMS `Content`, `User` does **not** register a `valid` global scope in `booted()`; scopes and `isValid()` must be applied explicitly (e.g. `FortifyCredentialsProvider`, `SocialiteProvider`, or auth middleware calling `! $user->isValid()`). Sessions started before `valid_to` may remain active until expiry unless a middleware re-checks validity on each request.

Seeded accounts in `CoreDatabaseSeeder` use `valid_from => now()` and `valid_to => null` so built-in superadmin/admin/guest/system users stay perpetual.

```mermaid
flowchart LR
  Login[Login or Social login]
  Fortify[Fortify guard]
  Sanctum[Sanctum tokens]
  TwoFA["2FA (optional)"]
  User[User model]
  License[License]
  Pano[Filament panel]
  Imp[Impersonator]

  Login --> Fortify
  Login --> Sanctum
  Fortify --> TwoFA
  TwoFA --> User
  Sanctum --> User
  User -->|belongsTo| License
  User --> Pano
  User -->|canImpersonate| Imp
  Imp -->|getImpersonator| User
```

### Authorization: roles, permissions and ACLs

Authorization is a two-layer stack. Layer 1 is **Spatie roles + permissions** (`Core\Models\Role` and `Core\Models\Permission`, the latter with `acls()` HasMany). Layer 2 is **row-level ACLs** (`Core\Models\ACL`) tied to a permission and carrying a `FiltersGroup` (JSON query-builder filters), plus an `unrestricted` flag and a `priority`. `AclResolverService::getEffectiveAcls()` resolves ACLs per role with parent-role inheritance (it walks the `ancestors` closure relation of each role, closest first, and takes the first ACL found; the closure survives a soft-deleted role, so a trashed middle role does not cut the chain, as `RoleTest` pins for permissions; see `HIERARCHIES_DEVELOPER.md`), super-admin bypass, OR-composition across non-hierarchical roles, and a 1-hour cache (`acl:resolved:user:{id}:perm:{id}`). `AuthorizationService` is the single entry point used by `CrudService` to enforce permissions and inject ACL filters into request data.

**Guards and the API surface.** Every permission exists for the `web` and the `api` guard, same names, and a role holds the permissions of its own guard only (roles are identified by `(name, guard)`). `AuthorizationService` checks the guard of the request: `/app` runs on `web`, and `/api` runs on `api` behind `AuthenticateApiRequest`, which owns the `expose_api` switch, the optional bearer token (invalid is `401`, never anonymous), the anonymous fallback, the per-token network list and the rate limit. The `guest` role of `web` holds no permission; the `guest` role of `api` holds the public list. Related records obey their own permission and ACL in select, detail and search, attributes hidden from the anonymous user are removed, and media are returned in a safe projection on the `api` guard. Personal tokens and service accounts carry `api` permission names as abilities. See [API_ACCESS_CONTROL.md](API_ACCESS_CONTROL.md).

Beside that stack sits a per-row check: `HasValidations` verifies the table-level permission for
every hydrated row, named `{connection}.{table}.{operation}` with `default` standing in for the
default connection. A permission that is not registered reads as "operation allowed". The CRUD read
engine suppresses the check for the class it is hydrating, having already ensured the table-level
permission and injected the ACL filters. **Roles and permissions are exempt from it outright**:
they are the material an authorization answer is made of, so reading one cannot require an answer,
and `Core\Authorization\ResolvingAuthorization` marks the window in which an answer is being
worked out so nested reads inside it pass.

**SPA profile surface.** `GET /app/auth/user/profile-information` (`UserInfoResponse`) returns the session user's `permissions` (grouped by guard — a SPA builds its menu from these, no server-side menu), `groups`, `canImpersonate`, `lang`, plus `isFirstLogin` (onboarding flag) and `preferences` (the server-persisted UI-chrome bag). It also returns `apps`: the frontend apps the session user may open, one `{ slug, name, logoMark, url }` per active `core_modules` row that has a `url` (the Core module excluded), ordered by name and narrowed to the modules the user holds at least one permission on, the rule that gates a scoped login (`AuthorizationService::accessibleModules`, two queries whatever the number of modules). A super admin gets every such app and a guest gets `[]`. The SPA's app switcher reads it; the address is whatever was stored on the module row. Self-service writes let a signed-in user update **their own** row without holding CRUD `update` on `users`: `PATCH /app/auth/user/preferences`, `DELETE /app/auth/user/preferences`, `DELETE /app/auth/user/preferences/{namespace}` and `PATCH /app/auth/user/first-login-complete` (clears `isFirstLogin`). The preferences bag is one JSON object whose top-level keys are namespaces (`^[a-z][a-z0-9_.-]{0,39}$`), one per client, so a client never overwrites another's. `PATCH` replaces each namespace it receives, removes one sent as `null` and leaves the rest, so two devices cannot erase each other; `DELETE` clears the whole bag or one namespace. `Laraplate\Core\Rules\PreferencesBag` holds the generic limits, in code and not in env: 64 KiB serialized, array depth 6 counting the bag itself, JSON-compatible values only; the 64 KiB is checked on the payload and again on the bag it merges into. A breach answers 422. Preferences are cosmetic and never read for authorization. All of them operate strictly on `Auth::user()` (no id accepted) and persist via `saveQuietly()`, deliberately bypassing the CRUD authorization/versioning events that gate admins editing other accounts; both echo the refreshed profile. Columns: `users.is_first_login` (bool, default true) and `users.preferences` (nullable json).

```mermaid
flowchart TB
  Req[Request]
  Auth[AuthorizationService]
  ChkPerm["ensurePermission(entity, op)"]
  Resolve["AclResolverService.getEffectiveAcls"]
  Cache["Label index 1h: labels acl, user:id"]
  Roles[user.roles]
  Inherit[Parent role ancestors]
  Direct["ACL on role.permission"]
  Combine[Combine with OR if multiple roles]
  Filters[FiltersGroup]
  Inject[injectAclFilters into ListRequestData]
  Crud[CrudService.list]

  Req --> Auth --> ChkPerm
  ChkPerm --> Resolve
  Resolve --> Cache
  Cache --> Roles
  Roles --> Direct
  Roles --> Inherit
  Inherit --> Direct
  Direct --> Combine
  Combine --> Filters
  Filters --> Inject
  Inject --> Crud
```

**Caching.** Cached values are stored under a plain key through `ICacheLabelIndex`; labels (`table:{table}`, `row:{table}:{id}`, `rows:{table}`, `user:{id}`, `role:{id}`, `crud`, `stored`, `acl` and the named `docs`, `translations`, `inspector`, `geocoding`) only record which entries to delete on a write, and are not part of the key. Laravel cache tags are not used. ACL resolutions (1 hour, labels `acl` and `user:{id}`) and CRUD read responses of `HasCache` models (key from path, sorted input, user, roles, token and locale; looked up before the service runs; a hit still checks the permissions; 200 only; never for search or `no_cache=1`) both go through it. A write flushes the labels it can affect after the commit, once per transaction: the Eloquent events through one listener, pivot writes through the relation overrides, ACL writes through `AclObserver`, role hierarchy changes through `RoleObserver`, with no `Cache::flush()`. Redis (alone or as the first store of `failover`) keeps a membership index with row labels, guarded so that a Redis outage caches nothing and lets writes succeed, then flushes `stored` on recovery; `array` an in-memory twin, other stores version counters (row flushes become table flushes), `null` nothing. `cache:prune-labels` runs hourly, `cache:label-stats` shows hit, miss and flush counters per label. A module writing outside Eloquent events must flush the labels itself: see `CACHE_LABELS_DEVELOPER.md`.

### Record lifecycle traits stack

A Core model can compose any subset of: `SoftDeletes` (`deleted_at` + `is_deleted` runtime toggleable via `soft_deletes.enabled.{table}` setting), `HasVersions` (Core's own history, toggled by `versioning.strategy.{table}` in group `versioning` and supports DIFF or SNAPSHOT), `HasApprovals` (captures creates, updates, deletes, force deletes and restores as `Modification` requests, plus a `preview` flag), `HasValidity` (`valid_from`/`valid_to` columns plus scopes `valid()`, `expired()`, `scheduled()`, `draft()`; some models such as CMS `Content` also add a `valid` global scope in `booted()`), `HasLocks` (`locked_at`/`locked_user_id`/`locked_until`; `is_locked` is computed, not stored — see `RECORD_LOCKING_DEVELOPER.md`), and `HasOptimisticLocking` (`lock_version`). The state diagram below summarises how a row moves through these phases when traits are stacked together (e.g. as on `User` or CMS `Content`).

```mermaid
stateDiagram-v2
  [*] --> Created
  Created --> Versioned: HasVersions creates initial snapshot
  Versioned --> PendingApproval: edit triggers requiresApprovalWhen
  Versioned --> Live: edit not requiring approval
  PendingApproval --> Live: Modification approved
  PendingApproval --> Live: Modification disapproved or withdrawn (row unchanged)
  Live --> PendingDeletion: delete captured for approval
  PendingDeletion --> Trashed: deletion approved
  PendingDeletion --> Live: deletion disapproved or withdrawn
  Live --> Locked: HasLocks acquired
  Locked --> Live: released by its holder, lifted with `unlock`, or lapsed at `locked_until`
  Live --> StaleConflict: lock_version mismatch
  StaleConflict --> Live: client retries with fresh version
  Live --> Trashed: SoftDeletes deleted_at set
  Trashed --> Live: restore() if enabled by setting
  Trashed --> [*]: forceDelete or expiration window
  Live --> ValidityHidden: now > valid_to
  ValidityHidden --> Live: extend validity
```

### Versioning flow

To read, list or restore the versions of a record (`versions`, `history`, `latestVersion`, `revertToRevision`, `revertToVersion`, the `history` HTTP route), see `VERSIONING_DEVELOPER.md`. What follows is how the history is written.

The author of a version comes from `VersionActorResolver` (the actor of the version set, else the signed-in user, else the system service account, else nobody): no model attribute takes part, and `impersonator_id` records the real user behind an impersonation (details in `VERSIONING_DEVELOPER.md`, *Who a version is attributed to*). `HasVersions` controls whether a save creates a new version using `getVersionStrategy()`. Versioning is part of Core: `overtrue/laravel-versionable` was absorbed (its `VersionStrategy` enum is `Laraplate\Core\Enums\VersionStrategy`, its model and trait members live in `Core\Models\Version` and `HasVersions`; license in `NOTICES/laravel-versionable.md`) and is no longer a dependency. The strategy is read with two-level caching: an L1 in-memory map per request and an L2 persistent cache fed by the `versioning.strategy.{table}` setting in group `versioning`. When versioning is enabled, the model hooks of `HasVersions` (`created`, `updating`, `updated`, `deleting`, `deleted`) write synchronously through `VersionWriterInterface`: one `Core\Models\Version` row with `contents` (DIFF) or a full snapshot (SNAPSHOT), inside a version set. The history tables are `core_versions` and `core_versions_sets`, append-only: no `updated_at`, no soft delete; a version row is removed only for real, and `compacted_at` is reserved for compaction. A set has a `kind` (`change`, `revert`, `baseline`) and a `capture` quality (`atomic`, `best_effort`, `incomplete`); its `reverted_from_set_id` is set to null by the database when the target set is removed. **The version-set manager** (`VersionSetManagerInterface`) opens one scope per outermost `run()`: one transaction on one connection, with one set per root touched inside it. A nested `run()` for the same root on the same instance joins its set (another instance of the same root is refused); a `run()` for another root opens that root's own set, its row locked `FOR UPDATE` at that moment, with the options given or the outer operation's actor; a write of another root without a `run()` goes to that root's set through `setFor()`, never to the set of the operation that caused it. `current()` is the set of the root named by the innermost `run()`. Every set is finished when the outermost `run()` returns, and a set that received no row is removed. Locking a root keeps the relations its caller loaded and refuses an instance whose optimistic `lock_version` is behind the locked row (`StaleModelLockingException`). The capture is recorded per set: `atomic` for a set opened by `run()` or inside its scope, since the transaction is open before the operation's SQL; the writer's fallback, used when a model event writes with no scope open, goes through `runAfterTheFact()`, whose sets are `atomic` only when the application had a transaction open on the root's connection and `best_effort` otherwise. The transaction `RefreshDatabase` wraps around each test does not count (`ApplicationTransactions`, which reads the transactions Laravel's after-commit callbacks apply to). `incomplete` is not written yet. **Saves and translations.** A versioned root that owns translations or registers relations saves inside its own scope when it has something to write, so the root, its pending translations and their history are one revision; inside an open scope (a revert, an explicit revision) the save joins it. Translations have no history of their own: `RecordsChangesOnOwner` writes each change of a translation as a row of its owner, `relation_path = translations` and `subject_key = {locale}`, with the changed fields or the full image by the owner's strategy and a complete image read back for a new locale; the owner is the instance that writes the translation (`HasTranslations` hands itself over), so a category or location translation lands on the concrete taxonomy. A translation saved or deleted on its own opens its owner's scope, so its row is `atomic`. A revision that changed only translations raises the owner's `lock_version` once, so a form loaded before is refused. `withinRevision(Closure, ?VersionSetOptions)` groups several writes of a root in one revision (an import, a loop over locales). A revert rebuilds the root's columns with `Version::stateAsOf()`: the state of the record as of that row, rebuilt from the latest `SNAPSHOT` of the record at or before it with every later row of the record applied forward in revision order (set, then sequence), each by the strategy stored on it. With no snapshot at or before the row the rebuild is refused (`MissingVersionAnchorException`). A revert never moves the record into or out of the bin: the deleted-at column keeps its live value, and a record in the bin can be reverted and stays there. The creation row is read back from the database after the insert, so it is a complete image that includes the columns filled by database defaults, and the set holding it is stored with kind `baseline`; a soft delete is always a `DIFF` of the deleted-at column. **Baselines of the whole aggregate.** A root has a complete anchor when its latest `baseline` set was captured `atomic` and no set captured less than atomically (`best_effort` or `incomplete`) came after it; a `baseline` that was itself `best_effort`, such as the creation of a plain model outside a transaction, is no complete anchor (D47). When a root has none, the next atomic `change` set of the root that writes rows of its own and locked the root when it opened carries one: after its own rows, through the writer, it appends the aggregate read back from the database (`HasVersions::aggregateImage()`): one `updated` `SNAPSHOT` row of the root, one `updated` `SNAPSHOT` row per locale (`relation_path = translations`, `subject_key = {locale}`), one `created` row per link of each registered relation with its declared pivot columns. The set is stored with kind `baseline` and `baseline_from_sequence` naming the first row of that image. `Laraplate\Core\Versioning\BaselinePolicy` decides with one query on `core_versions_sets` (by root class, key and table) per such set, so a plain versioned model's atomic write costs one query more. A revert set never carries the baseline and leaves it due; neither does a `best_effort` set, a set opened for a root by another root's write (`setFor()`, the root is not locked, so its next own scope carries it), a set whose root row is gone, or a creation set, which is already whole. The first atomic write of a plain model created outside a transaction, a move to the bin included, therefore carries the root's image. `history()` leaves the baseline image out: it restates the record, it is no change. **Schema epochs.** A root class has one epoch per versioned shape of its table (`core_versions_epochs`, `Laraplate\Core\Versioning\VersionEpochs`; a class whose table varies per instance, like `DynamicEntity`, has epochs per table): its versioned columns (the declared `versionable` ones, or every column but the `dontVersionable` ones) with their declared type and nullability, the columns of its translations that are its state, and its registered relations with ownership, coverage, pivot columns and the table and key columns that store their links. Defaults, columns left out of the history, the inside of JSON columns and a type's length, precision or sign (`varchar(255)` and `varchar(100)` are one type) are not part of it, so a database upgrade that reports `int` for `int(11)` keeps the epochs; a change of the declared type itself, such as a database moved to another driver, opens a new epoch for every class, and so one baseline per record at its next write. The shape is hashed (`EpochFingerprint`, sha256 of the sorted definition) at the first write of the class in a process and kept for the rest of it; every version row carries the epoch of its root class in `epoch_id`, and a shape seen before gets its epoch back. Epochs are never removed. An epoch inserted inside a transaction is kept by the process only once that transaction commits. Two classes on one table have an epoch each. When a class has known more than one epoch, a root whose complete anchor (its latest atomic baseline) was written in another epoch, or before epochs existed, is due a baseline, written by its next atomic change set as above; a revert or a write through another root's scope leaves it due; a class with one epoch is asked nothing more. A migration run flushes the epochs of the process (`MigrationsEnded`); **long-lived workers (queue workers, Horizon) must restart after a deploy that migrates**, or they keep writing the previous epoch until they do. The first write of a class in a process costs three queries more than the next ones (its table's columns, the epochs of the class, the epoch row on a new shape), pinned in `VersionEpochTest`. Under Octane, which this project does not install, a singleton first resolved inside a request lives in that request's sandbox: list `VersionEpochs` in `octane.warm` so the epochs are read once per worker. The hard-delete snapshot is read from the same aggregate image. The lock columns (`locked_at`, `locked_user_id`, `locked_until`) are outside the history like `lock_version`. Comments and ratings (models implementing `INeverVersionedModel`) and the translation models (`ITranslated`) are never versioned, whatever their setting says (`Laraplate\Core\Versioning\NeverVersionedModels`): the seeder creates no `versioning.strategy.*` row for them and the settings panel hides a stale one. **Reverting to a revision.** `revertToRevision(int $revision, int $expectedRevision, RevertMode $mode = Complete, bool $force = false)` is the only implementation (`Laraplate\Core\Versioning\RevisionReverter`, D56); `revertToVersion(int|string $versionId, int $expectedRevision)` is a shorthand for a `Scalar` revert to the revision of a row of the root's own columns, and refuses a translation or link row (`RevertRefusedException`, `not-a-root-row`). Both open one `Revert` set whose `reverted_from_set_id` points at the target, so a rollback is append-only and can itself be reverted; `currentRevision()` (the latest set with a row of the record) is the expected revision a caller passes back. The revision belonging to the record is checked before the set opens (what a set belongs to never changes); everything else that decides whether the revert may run happens inside that set, after the root is locked: the lock of `HasLocks` (D39), the expected revision against the current one (`RevisionConflictException`), a deletion of the record waiting for approval on a `Block` model (`PendingDeletionLock`), the mode's own checks; only then does it write (D48). Inside its own revert the record's save is governed by `revert`, not `update` (the write guard of `HasValidations` asks the permission of the operation), and a record in the bin takes it (Core's soft deletes refuse any other update of a trashed record). **The revert context (D36).** While a revert runs, the version set in progress is of kind `Revert` (`ActiveVersionSet::isRevert()`), and the `TranslatedModelSaved` that `HasTranslations` emits carries `fromRevert`, read at emission (`TranslatedModelSaved::ofCurrentSave()`): the AI module does not translate such a save, since that would overwrite the translations the revert put back. Every other listener, indexing and embeddings included, still runs; the context ends with the set, also when the revert fails. A revert started inside another scope of the same root (`withinRevision()`) is refused, a revert to the current revision writes nothing (`RevertReport::$revision` is null), and with versioning off for the table, or switched off for the process (`disableVersioning()`), it is refused (`not-versioned`). A revision before the record's compaction cut-off is refused (`compacted`, D46). The modes (`RevertMode`): `Scalar`, the root's columns, a column the table no longer has skipped and named in `skippedColumns`; `Link`, the membership of every registered `reference` relation, compared with the live pivot rows, never the related records, a referenced record that no longer exists refusing the revert (`MissingRevertSubjectException`) or, with `$force`, skipped and named in `skippedSubjects` (the report is then `isPartial()`); `OwnedPart`, the translations by locale, one changed after the revision getting its fields back, one added after it removed, one deleted after it recreated, each through the record so its row lands on this instance; `Complete`, all three. The links and the translations are replayed from the record's latest complete anchor at or before the revision, an `atomic` set of kind `baseline` (its creation or a baseline image) in the revision's epoch; with none the revert is refused (`no-complete-anchor`, D45 rule 2), never rebuilt as empty. A complete revert is offered only when every registered relation is `complete` and none is owned, every set from the anchor to the revision was captured `atomic`, and the revision is in the current epoch of the class; `RevisionReverter::completeRevertBlockers()` lists what refuses it (`incomplete-coverage`, `unsupported-relation`, `no-complete-anchor`, `not-atomic`, `epoch-changed`). A record with neither translations nor registered relations reverts completely as its columns alone. **The owner's `updated_at` follows its parts.** A translation or a link (tags, categories, locations, contributors of a content) changes rows of its own and leaves the owner's row as it was, yet the incremental search sync and the freshness fingerprint of the lists read the owner's `updated_at`. Models that are part of another record use `TouchesOwnerOnChange`: on `created`, `updated` and `deleted` they move the owner's `updated_at` through `Laraplate\Core\Support\OwnerTimestamp`, a direct UPDATE of that column alone, with no event of the owner, no `lock_version` and no version row, so it works with versioning off. Laravel fires those pivot events for `attach`, `detach` (also without ids), `sync`, `toggle` and `updateExistingPivot` when the relation uses a custom pivot class. Inside a transaction an owner is touched once (a `sync()` of ten tags in a transaction runs one UPDATE); the owners touched are remembered per transaction level and forgotten when that level rolls back, a savepoint included, so a later change is never skipped. The related contents (`related()`) do not touch the content. The translation of the shared taxonomy table touches its row by table and key, the owner class being abstract.

**Children without a foreign key.** A polymorphic column points at a record with nothing to follow it, so a record deleted for good removes its children on the `deleted` event once the row is gone (the model no longer `exists`; a move to the bin keeps them): its embeddings (`RemovesEmbeddingsWithRecord`, used by `Searchable`), its import origin (`RemoveOriginOfDeletedRecord` on `eloquent.deleted: *`, pivots skipped; an orphan origin would point an external id at a missing record and break the next import), and for a user its access tokens and notifications (`UserObserver`). Tag links and media are removed by `HasTags` and Spatie's `InteractsWithMedia`. Its modifications are kept, with their votes, as the record of who asked and who approved (an approved deletion included); `HasApprovals` closes the ones still pending, which can no longer be applied. `Modules/Core/tests/Unit/Architecture/PolymorphicColumnsAreClassifiedTest.php` classifies every polymorphic column of the migrations as a child (with the code that removes it), a kept reference, the version history or a transient log, and fails on a new one until it is classified. `core_versions` has no generated permission (`Version` is excluded like `VersionSet`): history is read only through its root. **Compacting the history (D18, D64).** `Versioning\HistoryCompactor::compact($record, $cutoff, $snapshot = false)` shortens the history of a live record at a cut-off revision R, in one transaction with the record locked, every check made before any write (`Versioning\CompactionPlanner`). The anchor it keeps whole is the record's complete anchor at or before R, the same one a revert replays from: its latest `baseline` set captured `atomic` (`Versioning\AggregateAnchors`). Every set before the anchor is deleted. By default (merged diff) each stream of the stretch between the anchor and R, the root's columns, each locale and each link, keeps one row, its last up to R, rewritten in place and marked `compacted_at`: the changed values, the latest in `contents` and the earliest in `original_contents`, or the whole image when the stretch holds a complete image or a removal; a locale or link absent at the anchor gets a `created` `SNAPSHOT` row, one present at the anchor and gone at R keeps its `deleted` row, one that came and went inside the stretch leaves no row (unless its last row is in set R, which always survives). The sets of the stretch left with no row are deleted; a revert set pointing at a deleted set keeps a null link. With `$snapshot` set R is rewritten as the image of the record as of R (its first row the root's columns, then one row per locale and one per link, no original values, all marked `compacted_at`), stored as a `baseline` whose whole is the image, the record's new anchor, and every set before R is deleted. Either way the state rebuilt at R and at every later revision is unchanged, `currentRevision()` does not move, and the cut-off (the highest set with a row marked `compacted_at`, `AggregateAnchors::compactedBefore()`) is the earliest revision a revert may target: one before it is refused (`compacted`, D46); the history route answers it as `compacted_before`. It is refused before any write (`CompactionRefusedException::$reason`) when R is not a revision of the record (`not-a-revision-of-this-record`), the record was deleted for good (`deleted-record`: its snapshot belongs to the purge), there is no complete anchor at or before R (`no-anchor`), a set of the stretch was captured less than atomically (`not-atomic`, the sets named, D59), or a row of the stretch is in another schema epoch than the anchor (`epoch-changed`). A plain model written outside an application transaction has `best_effort` sets, so its history can only be compacted from its first atomic baseline on. A compaction is manual, nothing schedules it: `versions:compact` chooses R per record, `--older-than=<days>` (the record's latest revision older than that) or `--keep=<n>` (the revision that leaves n newer ones after it), exactly one of them; `--model` (a class or a morph alias) and `--id` (with `--model`) narrow it, `--snapshot` picks the rewrite, `--dry-run` reports what would change and writes nothing. It reads the records from the roots of the history sets, leaves out the records deleted for good, reports a refused record with its reason and goes on, and ends with the counts compacted, refused and left as they were. `versions:check-anchors {--model=}` lists the live records whose earliest set left is not a `baseline`, was not captured `atomic` (no compaction starts from it) or holds no image of the record's columns, and fails when it lists any. Running `versions:compact` again at the same cut-off changes nothing, and `Version::revert()` on a row before the cut-off is refused too (`compacted`). The translations and links rebuilt at a revision are keyed by locale and by linked key, in that order. `createSnapshotVersion()` writes a snapshot of the current row and its `purgeOldVersions` flag is accepted and ignored. **Deletes run inside the revision scope.** `HasVersions` wraps `delete()` and `forceDelete()`: the root is locked and the delete runs in its scope, so an exception after the DELETE rolls the history back with it. Models with a bin resolve the trait conflict with `insteadof`, keep the bin's methods under the aliases `deleteWithTheBin`/`forceDeleteWithTheBin`, and return them from the `deleteRecord()`/`forceDeleteRecord()` hooks the wrapper calls (`Core\Overrides\Model`, `User`, `Role`, `Media`). A **soft delete** is recorded as a `Trashed` change on the `deleted_at` column and the restore that clears it as a `Restored` change; `trashingVersions()` returns the `Trashed` rows. A **hard delete** (`forceDelete()`, or any `delete()` on a model without `SoftDeletes`) goes through `Laraplate\Core\Versioning\HardDeleteCoordinator`: the aggregate is read before the delete, the delete runs with the root's set flagged as being hard-deleted, so the writes the delete makes itself (its detaches, the translations leaving by cascade, the fallback `Deleted` row) stay out of the history, and only once the row is really gone does the set receive the snapshot and are the root's other sets removed (their rows by cascade; a `Revert` set pointing at one of them keeps a null link). A delete cancelled by a listener or failing after its statement keeps the history as it was. **The snapshot set** is then the record's only history: every row is a `deleted` `SNAPSHOT` with the image in `original_contents` and `contents` empty; the root row has no `relation_path`, then one row per locale (`relation_path = translations`, `subject_key = {locale}`), one per link of a registered relation with its declared pivot columns (`relation_path` = the relation, `subject_key = {id}`), and one per import origin (`relation_path = origin`). Its `reason` is `manual` for a delete a user asked for and `expired` for the purge. **`model:clear-expired`** force-deletes each record of the bin older than `core.soft_deletes.expiration_days` on its own, in chunks by id, through `HardDeleteCoordinator::purge()`: its `deleted` events remove its origin and embeddings, and a versioned record keeps its snapshot set with reason `expired`; a model without versioning is just force-deleted. Since the soft delete reads the row back, the generated `is_deleted` column is realigned on the instance after it, so `trashed()` answers true at once. **Recovering a record deleted for good (D29, D63).** `Versioning\HardDeleteRecovery::recover($class, $id)` recreates the record from its snapshot, in one transaction with the snapshot locked: the same key, its columns (the encrypted versionable ones read back in clear), each locale, each link whose record still exists, and its import origins, in one revision of reason `recovered` stored as `baseline`, its new creation anchor; then the snapshot is removed. A link to a record gone since is skipped and named in the report (`RecoveryReport::$skippedSubjects`, `isPartial()`), never a refusal. It is refused before any write (`RecoveryRefusedException::$reason`) when no snapshot is left (`no-snapshot`), another record took the key (`key-taken`), the table requires a column the history never kept, a `$dontVersionable` column that is not nullable and has no default, like a user's password (`missing-required-value`, the columns named), or the model keeps no history (`not-versioned`). The stored values are written as they are, never through the model's casts or mutators again (a JSON or encrypted column keeps its value); the deleted-at column is cleared, so a record purged from the bin comes back alive instead of being deleted again by `model:clear-expired`; a column the table dropped since is skipped and named (`skippedColumns`), and so is an import origin another record holds now (`skippedOrigins`); a link left in a pivot with no foreign key is not attached twice. The snapshot leaves out the locales in the bin. With the table's versioning switched off it still recovers and writes no set. Comments, ratings and media files left with the record and do not come back. It checks no permission: a delete for good is often meant, so bringing a record back is a rescue for superadmins and the console only, through `versions:recover {model} {id}` (a class or a morph alias) and the backoffice page **Deleted records** (`Filament\Pages\DeletedRecords`, group Core, superadmins only): one row per snapshot, the root `deleted` row, with the entity, the key, a summary of the record (its `title`, `name`, `code`, `slug` or `email`), who deleted it, the reason (`manual`, `expired`), when it was deleted and until when it can be recovered, a filter by entity, and a **Recover** action whose confirmation says what does not come back; a refusal is a notice naming its reason. No permission, approval or CRUD route serves the recovery, and the bin's `restore` is unchanged. **The history tables are not served by the generic CRUD.** `Version`, `VersionSet` and `VersionEpoch` implement `Contracts\NotServedByCrud`, and every CRUD request on them answers 404, superadmin included (`Services\Crud\CrudEntityGuard`, run where a CRUD request resolves its entity), by table too, so a dynamic entity built on one of their tables is refused as well: the history of a record is read through the record (the history route), the snapshots only from the page above. Not yet available: a delete for good that leaves no snapshot, for an erasure that must not be recoverable; today every delete for good keeps one until it expires. **The snapshots expire (D35).** `versions:purge-deleted` removes the snapshot sets older than `hard_deletes.expiration_days` (setting, group `hard_deletes`, seeded at 30, 0 = never), in chunks, their rows per locale, link and origin by cascade (`Versioning\HardDeleteSnapshots::expiredBefore()`, the limit computed in PHP); after that the record can no longer be recovered. It does not read the table's versioning setting. Nothing schedules it in code: `CoreDatabaseSeeder::defaultCrons()` seeds two active rows of `core_cron_jobs`, created only when the name does not exist so an administrator's edit survives a reseed: `clearExpiredModels` (`model:clear-expired`, `0 3 * * *`, a no-op while `soft_deletes.expiration_days` is 0) and `purgeDeletedVersions` (`versions:purge-deleted`, `30 3 * * *`). The root `deleted` row of a snapshot set exposes `expires_at` (its time plus the setting's days) and `expires_in` (seconds left, 0 once passed and until the purge runs); both are null on any other row and with the setting at 0, and are not appended by default.

`HasVersionedRelations` is the foundation of the aggregate membership vector: a model declares its versioned relations with `RelationDescriptor` via `versionedRelations()` (no automatic discovery): the relation, its `RelationOwnership` (`reference`/`owned`), its `RelationCoverage` (`partial` unless its module declares `complete`, read later by the epochs and the revert gate) and the pivot columns that are part of a link's state (`pivotColumns`, none by default: the membership alone). A relation between records of the root's own class (like `Content::related()`) touches two roots and is refused. **Membership comes from the pivot events.** A custom pivot (`->using()`) that uses `RecordsMembershipOnRoot` writes, for a link made, removed, or changed in a declared column, a `created`, `deleted` or `updated` row on the root: `relation_path` = the relation, `subject_key` = `{id}`, `contents` = the declared pivot columns. It works from either side: on the root's side the root is the pivot's parent, on the other side it is named by the pivot's key. Laravel fires those events for `attach`, `detach` (also without ids), `sync`, `toggle` and `updateExistingPivot`; a raw query on the pivot table or a foreign-key cascade writes nothing. **One call, one revision.** `Core\Overrides\Model` returns Core's `BelongsToMany` and `MorphToMany` (`ReturnsVersionedRelations`), whose mutators open the revision scope of the parent before their SQL when the relation is versioned on either side: a `sync()` from the root is one set, a `sync()` from the inverse side one set per root it touches; a relation no root registers runs as Eloquent's. `CrudService::update()` writes each record and its relations inside `withinRevision()`, one revision per record. `versionedRelationMembership()` reconstructs current membership by replaying the membership rows in revision order. The revert of the links is one mode of `revertToRevision()` (see **Reverting to a revision** below). Owned children (`subject_version_id`) and shared-subject `uuid` are not implemented. The CMS relations of `Content` are registered in Slice 10 of `docs/superpowers/plans/2026-10-20-core-versioning-rebuild.md`.

If a concrete model declares its own `versionStrategy = VersionStrategy::DIFF`, that class property takes precedence and is not runtime-configurable. `ForcedVersionStrategySettings` discovers those models across active/inactive modules; `SettingResource`, tabs, filters, and form validation hide/reject matching historical `versioning.strategy.{table}` rows without deleting them.

**What a permission does after a capability is switched off.** `Authorization\PermissionEnforcement` tells the role
editor when a granted `lock`, `unlock`, `restore` or `delete` does nothing or changes meaning. A missing per-table
setting reads as on, since the trait decides and the row is only an off switch, so the note follows the model: a
table whose models (`Support\TableModels`, every concrete model of `models()` on that table) no longer declare
`HasLocks` or `SoftDeletes` is off whatever its setting says, as after `model:locked-remove` or
`model:soft-deletes-remove`; a table with such a model follows the model's own reading of the setting; a table no
model reads follows the setting alone.

**Switching soft deletes off and on.** A `soft_deletes.enabled.{table}` setting moved from on to off deletes the rows
of the table in the bin for good: the scope that hides them does not read the setting, so they would otherwise stay
hidden forever. Any save that switches it off (the settings page, the CRUD API, an approved modification, a command)
makes `SettingObserver` queue `PurgeTrashedRowsJob` after the commit; the job reads the setting again and does nothing
when soft deletes are back on, so switching on before it runs keeps the rows. It is tried up to 5 times, 30 seconds
apart: a large bin killed at the worker timeout resumes where it stopped, since each row is deleted for good on its own.
Its timeout is the worker's on purpose: one longer than the queue's `retry_after` would let two workers purge at once.
Two jobs of one table never run together (`WithoutOverlapping` keyed by table, released for a minute when taken,
expiring after three): switching off, on and off queues two, and their row events must not fire twice. `ReleaseLocksJob`
does the same. Otherwise `SoftDeletes\TrashedRowsPurger`
deletes each row in the bin (`deleted_at` set or `is_deleted` true) on its own, through the table's model, in chunks of
100: `forceDelete()`, so `forceDeleted` runs and the row's media and embeddings leave with it, and a versioned record
keeps its snapshot set. Live rows and other tables are untouched; switching back on purges nothing. A table whose
model pins soft deletes on in code (`softDeletesEnabledInCode()`) keeps its bin: the setting has no effect on it, so
neither the warning nor the purge applies. The settings page
asks first through `SoftDeletesSettingConfirmation` (registered by `CoreServiceProvider`), which shows the number of
rows in the bin; cancelling saves nothing. From the terminal, `model:soft-deletes-refresh` shows the same warning
before it aligns the setting of a model without the trait to off, and a refusal changes nothing;
`model:soft-deletes-remove` asks before it purges (see the command list). No other command writes the setting.
Pinned in `tests/Integration/SoftDeletes/SoftDeletesSwitchTest.php` and
`tests/Feature/Filament/SoftDeletesSwitchConfirmationTest.php`.

**Switching versioning off and on.** A `versioning.strategy.{table}` setting with no value, `false` or an empty string means the table is not versioned (`VersionStrategy::fromSetting()`); any other value must be `DIFF` or `SNAPSHOT`. Switching a table off deletes its edit history: when a save moves the value from a strategy to off, from the settings page, the CRUD API or an approved modification, `SettingObserver` queues `PurgeVersionHistoryJob` after the commit. The job reads the setting again and does nothing when it is back on, so switching on before it runs keeps the history; otherwise `VersionHistoryPurger` deletes, by chunks of 500, every version set of the table (`root_table_ref`) except the hard-delete snapshot sets (a set with a `deleted` row of the root itself, `relation_path` null), and their rows go with them. Records deleted for good can therefore still be recovered; every other revision of the table, translations and links included, is gone and cannot be restored. Only the settings page asks first: `VersioningSettingConfirmation`, registered by `CoreServiceProvider` in `SettingChangeConfirmations`, shows how many revisions and version rows will be deleted and that the snapshots of deleted records are kept. Switched back on, the table starts a new history with no backfill: a record gets a baseline at its first save (the creation set of a new record, otherwise a `baseline` set carrying the image of the aggregate, since `BaselinePolicy` finds no complete anchor), and a record never saved since has no versions and no current revision. Moving from `DIFF` to `SNAPSHOT` or back deletes nothing. Pinned in `tests/Integration/Versioning/VersioningSwitchTest.php`.

```mermaid
flowchart LR
  Save[Model.save]
  Should["shouldBeVersioning()"]
  Strat["getVersionStrategy()<br/>L1 in-memory + L2 cache"]
  Setting["Setting versioning.strategy.{table}"]
  Writer["VersionWriterInterface (synchronous)"]
  Set["version set (core_versions_sets)"]
  Vers["Version row (core_versions)"]
  DIFF[DIFF contents]
  SNAP[SNAPSHOT contents]
  Revert["revertToRevision (RevisionReverter)"]
  Anchor["stateAsOf(): latest SNAPSHOT at or before the row"]
  Replay["later rows applied forward"]

  Save --> Should
  Should --> Strat
  Strat --> Setting
  Should --> Writer --> Set --> Vers
  Vers --> DIFF
  Vers --> SNAP
  Vers --> Revert
  Revert --> Anchor --> Replay
```

### Approvals and preview

`HasApprovals` (Core's own trait, derived from `cloudcake/laravel-approval`, see `NOTICES/laravel-approval.md`) intercepts every write its author may not apply alone and turns it into a `Modification` request instead of touching the row. It listens to `saving` (create, update), `deleting` (delete and force delete: Laravel's `forceDelete()` fires `deleting` too) and, on soft-deletable models, `restoring`. Each request records its `operation` (`Operation::Create|Update|Delete|ForceDelete|Restore|Revert`); creates and updates carry a diff, deletions and restores carry none, and a revert carries what it reverts to (`revision`, `expected_revision`, `mode`, `force`). **A revert that needs approval is one request (D62).** `revertToRevision()` asks `wouldRequireApproval()` before it opens anything, for `Operation::Revert`, or for `Update` on a model whose `approvalOperations()` names updates and not reverts (so a revert never slips past the approval its updates ask): when the writer may not revert alone it runs the same checks as the revert, read-only (lock, expected revision, pending deletion, mode, references), so no request is made that could never be applied, and stores one request per record and revert asked, its revision, expected revision, mode and force (`captureRevertRequest()`; asking again for the same revert joins it), and returns a pending `RevertReport`. Approving it runs the revert with the expected revision the request carries, under the approver's vote, on the record found in the bin too; a record changed since the request refuses the approval with `RevisionConflictException`, which rolls the vote back, so the request stays pending. The revert's own writes ask nothing more. Repeating a write never resets the quorum of the request it reuses, since moderation may have set it after capture. A delete, force delete or restore has at most one pending request per record: whoever repeats it joins that request, whose author stays the same. A create or update reuses only the author's own pending request with the same diff; another author saving the same diff gets a request of their own, so nobody takes over a request others have voted on.

**Who is captured.** Nothing in the console (seeders, queues, commands). Nothing a superadmin writes. A writer holding the table's `approve` permission writes directly when one approval is enough; with more approvals required, their write is captured and credited with one automatic approval (`meta.source = author_approve_permission`), applied at once when that completes the quorum. Everybody else is captured. Models narrow the rule: `requiresApprovalWhen(array $diff)` for saves (CMS `Content` only on validity changes; Core `Setting` on any field other than `description` and `group_name`), `requiresApprovalForOperation(Operation)` for deletes and restores (CMS `Content` deletes drafts and expired contents directly), and `approvalOperations()` for which operations are captured at all (CMS `Comment` captures only creates and updates: an author deletes their own comment).

**While a deletion waits.** `pendingDeletionStrategy()` decides: `Block` (default) keeps the record visible and refuses every save with `PendingDeletionLock`, except the attributes listed by `attributesWritableWhilePendingDeletion()` and `updated_at`; `Hide` filters the record out for authenticated users who hold neither `approve` nor `disapprove` on its table (global scope `PendingDeletionStrategy::HIDE_SCOPE`; local scope `withoutPendingDeletion()`). With nobody authenticated in the console (commands, queue workers, indexing, exports) nothing is hidden. With nobody authenticated inside an HTTP request the record is hidden: that is an anonymous visitor read before the anonymous account (`permission.users.guest`) was put on the guard, which `/api/v1` does at the start of the request and the web surface only at its first permission check.

**Validation.** A write is validated with the model's rules before it is captured, since model validation otherwise runs on `creating`/`updating`, which a captured write never reaches: a pending request only ever holds data the model accepts.

**Deciding.** Votes go through `ModificationVoteService`, the only place a decision is applied. `cast()` records the vote and, when it completes the quorum, applies the decision in the same transaction: an approved create or update writes its diff, an approved delete, force delete or restore runs it, and an approved deletion rejects the record's pending updates (`reason = record deleted`). If applying fails, the vote is rolled back and the request stays pending. A decided request is deactivated and kept, with its votes, as the trail. The author never votes on their own request. A side is reached when its votes meet or exceed its quorum. `castWithQuorum()` sets the quorum and casts the vote in the same transaction, for callers that change the quorum (AI moderation): the new quorum counts the votes already cast, so lowering it applies whichever side it completes (the side just voted for wins when both are). Never change `approvers_required` or `disapprovers_required` with a plain save on a pending request: a quorum it completes would stay unapplied. For the same reason `Modification` implements `RestrictsCrudWrites` and denies every generic CRUD write: the panel and the API vote on modifications, they never edit them.

**Withdrawing.** `ModificationVoteService::withdraw()` lets the author, and only the author, drop a request before its decision: the request and its votes are deleted and the record stays as it was.

**Events.** After the transaction commits the service fires `ModificationApproved`, `ModificationRejected` or `ModificationWithdrawn` (see `EVENT_ORCHESTRATION.md`). `ModificationRequiresModeration` still fires when a request is created.

**Outcome on each surface.** `pendingModification()` on the instance returns the request its last write became, or `null` when the write ran; `wouldRequireApproval(Operation)` answers without writing. The Filament edit pages of approval models (trait `Filament\Utils\ReportsApprovalOutcome`) label delete, force delete and restore as requests when they would be captured, report "sent for approval" instead of a save or delete that did not happen, and explain a save refused by a pending deletion. Modifications is read-only apart from Approve and Disapprove (voters, never the author) and Withdraw (the author, while the request is active). The CRUD API answers `202` with `{modification, operation}` for a captured write, `409` for a save refused by a pending deletion, and exposes `PATCH /app/crud/withdraw/{module}/{entity}` (see `CRUD_SYSTEM.md`). AI CRUD tools answer `status: pending_approval` with the request id.

**Limit.** Only model events are intercepted: mass query updates and deletes (`Model::query()->update()`, `->delete()`) bypass approvals.

While `preview()` is true (request middleware + session), the trait appends a `preview` accessor that overlays pending modifications on top of stored attributes via `toArray()`.

```mermaid
flowchart TB
  Write["save / delete / forceDelete / restore"]
  Gate["console? superadmin? approve credit with N = 1?<br/>model rule?"]
  ApplyDirect[Persist directly]
  Mod["Modification (operation, diff)"]
  Vote["ModificationVoteService.cast()"]
  Apply["Apply in the vote's transaction<br/>write diff or run the operation"]
  Keep["Deactivate and keep the request"]
  Withdraw["withdraw() by the author<br/>request and votes deleted"]
  Events["ModificationApproved / Rejected / Withdrawn<br/>after commit"]

  Write --> Gate
  Gate -->|no approval needed| ApplyDirect
  Gate -->|captured| Mod
  Mod --> Vote
  Vote -->|approved| Apply --> Keep
  Vote -->|disapproved| Keep
  Mod --> Withdraw
  Keep --> Events
  Withdraw --> Events
```

### Dynamic entities, presets and fields

The dynamic-entity stack lets modules describe domain objects without writing one table per type. `Core\Models\Entity` is **abstract**: each module subclass pins an `EntityType` enum (CMS uses `CONTENTS|CONTRIBUTORS|CATEGORIES`). `Core\Models\Preset` is also abstract and hosts `BelongsToMany Field` via the `fieldables` pivot (with `is_required`, `default`, `order_column`). When a preset's fields change, `Preset::createFieldsVersion()` (delegated to `PresetVersioningService`) writes a new `Presettable` row with a `fields_snapshot` and an incremented `version`. Each domain row carries `entity_id` + `presettable_id`, so schema changes do not break older rows: `Preset::migrateRelatedModelsToLastVersion()` reassigns related rows to the active presettable when ready.

```mermaid
flowchart LR
  EntityT[Module Entity subclass]
  Preset[Preset abstract]
  Field[Field row]
  Fieldable[fieldables pivot is_required, default]
  PresetSvc[PresetVersioningService]
  Presettable[Presettable row fields_snapshot + version]
  Domain[Domain row entity_id + presettable_id]
  Migrate[migrateRelatedModelsToLastVersion]

  EntityT --> Preset
  Preset --> Fieldable --> Field
  Preset -->|attach/detach/sync fields| PresetSvc
  PresetSvc --> Presettable
  Presettable --> Domain
  Migrate --> Domain
```

### Extended entities: hosts and extenders

A model can be extended by models of other modules, each in its own table keyed to the row it extends: CMS `Content` is extended by Shop `Product`. Core owns both sides of the contract and knows no module (spec `docs/superpowers/specs/2026-11-17-extended-entity-search-design.md`).

- **Host** (`Contracts\IExtendableModel`, implemented by `Models\Concerns\HasExtensions`): a type column holding, on a row an extender owns, its alias (`extended_type = 'shop.product'`), null on a plain row. `HidesExtendedRows` hides the extended rows from every default read, `withExtended()` / `queryWithExtensions()` open to them, `upcastExtensions()` replaces each extended row of a page by its extender (one query per alias), and the `extension` part of the search document and mapping is composed from the extenders. The host declares only its type column. Every search and list of a host keeps extended rows out, derived from the contract: no default search filter is declared for it.
- **Extender** (`Contracts\IExtendsModel`): its host model, alias, host key and host relation, its own columns, the preset entity its host rows use, and its `extension` document and mapping.
- **Registry.** `Search\Extensions\ExtensionRegistry`, a singleton keyed per host: a module registers its extenders at boot (`register(Content::class, 'shop.product', Product::class)`).
- **Reading extenders.** An extender is searched through the index of its host with its own permission and ACL, and a host list opened with `with_extended` includes the extended rows the user may read: see [SEARCH_RETRIEVAL_PIPELINE.md](./SEARCH_RETRIEVAL_PIPELINE.md) and `Modules/Core/docs/CRUD_SYSTEM.md`.

**Two naming rules, chosen on 2026-11-17 (each check names its decision in its message).**

- **A preset field is refused when it would hide an extender column (XS17).** A dynamic field named like a column of an extender (native keys included) cannot be attached to a preset of that extender's entity, and a field attached to such a preset cannot be renamed to such a name: the save fails with a validation error naming the field, the entity, the extender and XS17. For whoever configures presets: on the Shop product entity a field cannot be called `featured`, `kind`, `company_id` or any other product column; choose another name. Why: the extender merges its host row by name, so a field with a column's name would be unreachable through the extender, silently. Checked by `ExtenderColumnGuard` in `FieldableObserver` and `FieldObserver`.
- **Extenders share an `extension` field only with one definition (XS16).** Composing the mapping fails with `ExtensionFieldConflict` when two extenders of a host declare a field with different type or flags; rename it in one of them. `ExtensionDocumentCheck` lists where an extender writes a key it does not declare, declares one it does not write, or uses `extension.type` (the alias): a host module runs it over every registered extender in its tests.

### Schema inspector and DynamicEntity

`SchemaInspector` reads columns/indexes/foreign keys from the live DB and keeps a shared in-memory cache (plus persistent cache via Laravel cache for cross-request reuse). `DynamicEntityService` is a singleton that resolves a table name to either a concrete model (`User` for `users`) or to a `Core\Models\DynamicEntity` instance whose `inspect()` method populates `fillable`, `casts`, validation rules (`type`, `min:0`, `required`, `exists:`, `unique:`), primary key info, and HasMany / BelongsToMany dynamic relations from foreign keys + indexes. The CRUD layer reuses this metadata so adding a column to a table is reflected in routes/forms without re-deploying code. Cache invalidation is exposed via `clearAllCaches()` and the `inspector:warm` command.

The fallback to a raw table works only with the `crud.dynamic_entities` setting on, which is off by default; without it, or when no table has that name, the request is a `404`. What the option opens is in [CRUD_SYSTEM.md](../CRUD_SYSTEM.md#raw-tables). `{module}/tags` resolves to Core's `Tag`, limited to the module: see *Tags* below.

```mermaid
flowchart LR
  Req[Crud request entity = table]
  Svc[DynamicEntityService.resolve]
  Concrete[Concrete model<br/>e.g. User]
  Fallback[DynamicEntity.inspect]
  Inspector[SchemaInspector]
  DB[(Live DB schema)]
  Out[Resolved Eloquent Model]
  Crud[CrudService]

  Req --> Svc
  Svc --> Concrete
  Svc -->|no concrete model| Fallback
  Fallback --> Inspector --> DB
  Fallback --> Out
  Concrete --> Out
  Out --> Crud
```

### CRUD pipeline

`CrudService` is the unified entry for list/detail/history/tree/search/insert/update/delete. Each read operation runs in this order: (1) `AuthorizationService::ensurePermission()` (super-admin bypass + `hasPermissionTo`), (2) `AuthorizationService::injectAclFilters()` which merges the resolved `FiltersGroup` (AND with caller filters) into request data, (3) `QueryBuilder::prepareQuery()` builds the Eloquent query (filters/sort/relations/cursor), (4) execution either by pagination, range, or others, with optional `applyComputedMethods` and `applyGroupBy`, returning a `CrudResult` with `CrudMeta`. Write operations stack lock checks (`HasLocks`/`HasOptimisticLocking`) and approval routing (`HasApprovals`: a captured write answers `202`, a save refused by a pending deletion `409`).

Write-path integrity: a save is guarded on dirty attributes, so the CRUD stages what a save would not see (the `translations` of a `HasTranslations` model and the `relations` membership of a sync) and `HasApprovals` folds both into the captured change set under the reserved keys `translations` and `relations`; approving applies them in one revision. `valid_from`/`valid_to` writes need the `publish` permission. The list `relation` filter node (`{relation, negate?, filters}`) matches one related record, or none when negated, and a list sorted on `translation.*` is bound to the current locale. `DynamicEntity` adds `min:0` only to unsigned columns and survives serialization with its inspected rules. The `delete` route stays a permanent delete (`forceDelete`); soft delete is `inactivate`.

**List counting modes.** A paginated list (`page`) defaults to **look-ahead**: it skips the `COUNT(*)`, over-fetches one row (`pagination + 1`), trims it, and returns `hasMore` — `totalRecords`/`totalPages` are omitted. Pass `totals=true` to opt into the **counted** mode, which computes the exact total and returns `totalRecords`/`totalPages`. Look-ahead is sort-agnostic (works for any ordering, unlike keyset cursors) and suits infinite-scroll / "load more" UIs; numbered-page UIs pass `totals=true`. `CrudMeta.mode` (`counted`|`lookahead`, surfaced as `meta.mode`) advertises which one applied, so the client renders the right footer without inferring it from field presence. In the counted mode a page past the middle is read from the end (`HasCrudOperations::listByPagination()`): the order is reversed, the offset counts from the last row and the page is reversed back, so the database skips at most half of the rows; the orders the global scopes add (the default order of a model, the primary key that ends every list) are applied to a copy and reversed with the others, the primary key keeps the rows identical, and a raw order, a union or a join keeps the forward offset. A full `get` (no `page`/`from`/`limit`/`count`) still derives the total from the fetched rows without a `COUNT(*)`. Facet distribution counts (`facetCounts`) group real base-table columns in SQL and fall back to an in-memory count only for computed accessors.

**Row abilities.** A list opted in with `abilities[]=update&abilities[]=delete` (`ListRequest` validates them against those two names, `ListRequestData::$abilities`) adds `_abilities: {update?: bool, delete?: bool}` to each row (the underscore keeps a real `abilities` column of a model untouched) and `meta.abilities` naming the evaluated operations; absent option, no key and no query. `CrudService::list()` calls `Services\Crud\RowAbilities::for()` after the page is read: per operation the table permission (`AuthorizationService::userHolds()`), the model's `RestrictsCrudWrites::deniedCrudWrites()` and the row ACL, asked with `applyAclFiltersToQuery()` on `whereKey($pageKeys)`, so a page costs at most one query by key per operation with a row filter, none otherwise, whatever its size. An ACL that no longer applies (`AuthorizationException`) reads as `false`. The flag never speaks for a lock or an approval (indicative, the write stays the authority); `delete` follows the `delete` permission (the `inactivate` route), not `forceDelete` (the `/delete` route). A grouped list and a `with_extended` host list ignore the option (no `meta.abilities`); `/search`, `/facets`, `/aggregate` and `/freshness` refuse it with a validation error. See `Modules/Core/docs/CRUD_SYSTEM.md`.

**Writing many records.** `insert`, `update`, `delete` and (on `/app`) `activate`, `inactivate`, `lock`, `unlock` take many records, told apart by the body: a JSON array of single-record bodies, or an object whose key field holds a list plus the patch each receives (`ModifyRequest::isMany()` / `parsedMany()` -> `ManyRecordsData`; an entity with a composite key takes the array form only; a scalar key is the single request, answered as ever). `422` with nothing written for a list of scalars, a repeated key (`5` and `"5"` are one), more than `core.crud.bulk_max_ids` records (default `200`, `CrudReadCaps::bulkIds()`) and a list of keys on `insert`; a shared patch no key accepts is one `422` (`CrudService::assertSharedPatchValid()`: it validates keys until one accepts it or fails only `unique`, so a rule that reads the record refuses key by key whatever the order). `CrudService::many()` checks the table permission and `RestrictsCrudWrites` once (`403` for the request; a lock asks its permission per record), then runs each record through the single `insert()`/`update()`/`delete()`/`activate()`/`inactivate()`/`lock()`/`unlock()` in its own transaction on a `ModifyRequest` built by `ManyRecordsData::forRecord()` (validated by the key only for every verb but insert and update), so validation, row ACL, locks and approval capture are those of the single write; no all-or-nothing mode. The answer is a list of `BulkOutcome` (`{index, id, status, error?}`, status `applied`, `captured`, `refused` or `not_found`): a key the caller cannot read, or an update/delete that found nothing, is `not_found`; a mapped refusal (`Services\Crud\BulkRefusal`: locks, freezes, validation, revision and membership conflicts, unique keys, authorization, `DomainException`) is `refused` with its message; an unmapped fault is reported and refused with a generic message; an insert reports the key it created, `null` when captured or refused. The Filament bulk actions of `HasTable` use the same classification through `Filament\Utils\ReportsBulkOutcome`: per record write (and per record authorization where the action asks for it), one notification with the counts and the first ten refusals. Reference: [CRUD_SYSTEM.md](../CRUD_SYSTEM.md#writing-many-records).

**Read caps.** HTTP reads are bounded. `pagination`, `limit` and a `from`-`to` range wider than `core.crud.max_page_size` (default `500`) are `422`. A history read returns at most `core.crud.max_history` versions (default `200`), and an explicit `limit` above it is `422`. A tree read without a key returns at most `core.crud.max_page_size` roots, ordered by key, with `meta.truncated`. A facet on a computed attribute over more than `core.crud.max_facet_rows` rows (default `5000`) is `422`. In-process callers (assistant tools, exporters) are not bound by the HTTP validation. Reference: [CRUD_SYSTEM.md](../CRUD_SYSTEM.md#read-caps).

**Aggregate route.** `GET|POST /app/crud/aggregate/{module}/{entity}` (`core.crud.aggregate`) and `/api/v1/aggregate/{module}/{entity}` (`core.api.aggregate`) answer counts, sums, averages, minima and maxima over one entity, as one series per group (an own column, a single-hop `BelongsTo` column such as `customer.country`, a foreign key with a `label`) or per time bucket (`day`, `week`, `month`, `quarter`, `year`), with a `total`, an optional `other` (the groups past a `limit`), an optional `compare` with the previous period, and a `meta` (`row_count`, `group_count`, `truncated`, `generated_at`, `resolved_period`, `bucket`, `currency`, `currencies`, `warnings`). It needs the `select` permission on the entity like the list (`403`, `401` for the anonymous user), and the row-level ACL and the list `filters` bound every figure; a relation it names obeys the related entity's `select` and ACL, and every field must be a column the caller receives (`422` `UNREADABLE_FIELD`, not `400`). It is exposed on `/api/v1` under `expose_api` like the other CRUD routes and is never cached. `CrudService::aggregate()` builds an `AggregateScope` over the facets' helpers and hands an `AggregateQuery` (the validated request, built by `AggregateRequest` and `AggregateQuery::fromArray()`) to `AggregateEngine`. Days are days of the application time zone; SQL groups by day with one expression per driver (`Support\DayTruncation`) and PHP rolls the days up with decimal-safe arithmetic. A `sum`, `avg`, `min` or `max` over an amount whose rows hold more than one currency (`currency` or `currency_<suffix>` column beside it) is `null` with a `MIXED_CURRENCY` warning; nothing is converted. When the caller cannot read the currency column paired with an amount, a `sum`, `avg`, `min` or `max` over a numeric non-key column paired with it is refused with `UNREADABLE_FIELD` on `measures.N.field` (a `count` is not affected), and a `relation` filter node (`{ relation, filters }`, which the list would read as a group of the main record) with `INVALID_FIELD` on `filters`. Errors are `422` `{ error: { code, message, field? } }` (`INVALID_FIELD`, `UNREADABLE_FIELD`, `NOT_MEASURABLE`, `UNSUPPORTED_FUNCTION`, `TOO_MANY_GROUPS`, `PERIOD_TOO_LONG`), any other failure a generic `500` with no exception text, and the rate limiter `aggregate` answers `429`. The ceilings are `core.aggregate.*` (`CORE_AGGREGATE_MAX_MEASURES` 3, `CORE_AGGREGATE_MAX_GROUPS` 50, `CORE_AGGREGATE_MAX_POINTS` 400, `CORE_AGGREGATE_MAX_PERIOD_DAYS` 1096, `CORE_AGGREGATE_RATE_PER_MINUTE` 60). Only SQLite is exercised in CI; the other drivers' day expressions are covered as strings. Reference: [CRUD_SYSTEM.md](../CRUD_SYSTEM.md#aggregate-route).

**Write-restricted models.** A model that implements `Laraplate\Core\Contracts\RestrictsCrudWrites` (usually through the `DeniesGenericCrudWrites` trait) lists in `deniedCrudWrites()` the generic write operations it refuses: `insert`, `update`, `delete`, `forceDelete`, `restore`, `approve`, `disapprove`, `withdraw`, `lock`, `unlock`. The trait denies all of them except `withdraw`, which a model adds itself. `CrudService` checks it before the permission check and throws `CrudWriteNotAllowedException`, which `CrudController` answers with `403`. Services and domain actions that write the model directly are not subject to it. ERP uses it on posted accounting rows (journal entries and lines, VAT register entries) and stock rows (movements, levels, cost layers), Core on the tags read through `{module}/tags`. With the `crud.dynamic_entities` setting on, the name of the table reaches the same rows without this check: see [CRUD_SYSTEM.md](../CRUD_SYSTEM.md#raw-tables).

**One permission for both votes.** Casting an approval or a disapproval needs the single `approve` permission on the table; `ActionEnum` declares no `disapprove` ability, so none is ever created. The author of a request never votes on it. AI moderation votes as the seeded system user (`permission.users.system`), which therefore needs `approve` on the moderated table.
```mermaid
flowchart LR
  Req[CrudService.list req data]
  Auth[AuthorizationService]
  Ensure[ensurePermission]
  Inject[injectAclFilters]
  QB[QueryBuilder.prepareQuery]
  Exec[Execute paginated or range or other]
  Comp[applyComputedMethods]
  Group[applyGroupBy]
  Result[CrudResult plus CrudMeta]

  Req --> Auth
  Auth --> Ensure --> Inject --> QB --> Exec --> Comp --> Group --> Result
```

### Graph framework

Core Graph is a CRUD extension, not a CMS-only subsystem. Routes are mounted under `/crud/graph`: `expand/{module}/{entity}/{id}` extends detail, `search/{module}/{entity}` extends CRUD search, and `stats/{module}/{entity}/{id}` derives analytics from the same authorized expansion returned by `expand`. `ExpandGraphRequest` extends `DetailRequest`; `SearchGraphRequest` extends `SearchRequest` and keeps `qs`, `mode`, pagination, filters, sorts, and `limit` with their CRUD meanings. Graph adds only `relations[]`, `depth`, `relation_limit`, and `node_detail`.

Traversal is explicit. Requested `relations[]` are the only traversed paths; without explicit relations Core asks an optional provider for defaults, otherwise it returns only the center/search seed nodes. Authorization uses `AuthorizationService`: inaccessible centers fail like CRUD detail, while inaccessible neighbor nodes are omitted and reported through `graphMeta.filteredByAcl`. Cross-module nodes keep their own `{module}:{entity}:{id}` identity and their own CRUD permission checks.

Providers are optional. `GraphProviderInterface` supplies default relations, summary fields, edge labels, and exclusions. `GraphProviderRulesInterface` can narrow allowed paths, max depth, and per-relation limits. Runtime traversal remains the source of truth for `expand`, `search`, and `stats`; materialized edges were evaluated on 2026-09-30 and not built, since request cost tracks query count rather than graph size (see Performance Boundary in GRAPH_SYSTEM.md). Stable developer reference: [GRAPH_SYSTEM.md](../GRAPH_SYSTEM.md).

### Media API

Core exposes a generic media HTTP API for any media-enabled owner entity (any model that uses `Core\Helpers\HasMedia` and implements Spatie's `HasMedia` contract). Routes are session-authenticated and mounted inside the `/crud` web group. `GET /app/crud/media/{module}/{entity}/{id}` (`core.crud.media.list`) lists the record's media grouped by collection name, and `DELETE /app/crud/media/{module}/{entity}/{id}/{media}` (`core.crud.media.delete`) removes one media item by id or uuid after verifying it belongs to the record. Upload is a **single endpoint with an optional `{id}`** — `POST /app/crud/media/{module}/{entity}/{id?}` (`core.crud.media.upload`): with an `{id}` the uploaded `file` binds to that record's `collection` (validated against the model's registered collections; unknown collection → 422; optional `name`, optional `custom_properties[]`); **without an id** the file is staged in the caller's pending bucket (see below). The client never invents a token — the server mints one on the first id-less upload.

Authorization **reuses the owner entity's CRUD permissions** — no media-specific permissions exist: LIST requires the entity's `select`; a bound UPLOAD (with id) and DELETE require the entity's `update`; an id-less (pending) UPLOAD requires the entity's `insert`. Enforced through `AuthorizationService::ensurePermission()` against the owner model's table + connection (same check as the CRUD pipeline). An `AuthorizationException` maps to a 403 envelope for an authenticated user and a 401 envelope for the anonymous user, like sibling CRUD endpoints; an entity whose model is not media-enabled returns 404. `MediaResource` serializes `id`, `uuid`, `collection_name`, `name`, `file_name`, `mime_type`, `size`, `order_column`, `custom_properties`, `url`, a `conversions` map (generated conversion name → url) derived generically from the media's own generated conversions, and `draft_token` (the owning draft's token while the asset is still staged, else `null`).

The per-id endpoints resolve the owner record **through the caller's row-level ACL**: the controller captures the permission name returned by `ensurePermission()`, fetches `AuthorizationService::getAclFilters()`, and applies them (via `QueryBuilder::applyFilters()`) on top of a `whereKey({id})` query before `firstOrFail()`. A row hidden by ACL therefore surfaces as a 404 — a user with the entity permission but no ACL visibility of that row cannot list/upload/delete against it. Super-admin/unrestricted callers (`getAclFilters()` returns `null`) resolve the record as a plain lookup.

**Pending bucket + claim (CREATE forms).** During a create form the owner record has no id yet, so the id-less upload stages files in a token-keyed bucket (`Core\Models\MediaDraft`, table `core_media_drafts`, one media collection `pending`) that is later moved onto the freshly created record:

-   `POST /app/crud/media/{module}/{entity}` (the id-less form of `core.crud.media.upload`): auth = the entity's **`insert`** permission. Body: `file` (required), `collection` (required, validated against the *target* model's registered collections → 422 if unknown), `token` (optional uuid), optional `name`, optional `custom_properties[]`. With no `token` the server opens a fresh `MediaDraft` for `(auth user, module, entity)` and **mints a uuid token**; with a `token` it reuses that existing draft. The file is stored in the `pending` collection with the intended `target_collection` recorded as a custom property, and the response is a `MediaResource` with `201` whose `draft_token` carries the token for the client to reuse and later claim.
-   `GET /app/crud/media/pending/{module}/{entity}?token={uuid}` (`pending.list`): auth = `insert`. Returns the user's pending media grouped by the stored `target_collection` (fallback bucket `pending`) — same envelope shape as `list`.
-   `DELETE /app/crud/media/pending/{module}/{entity}/{media}?token={uuid}` (`pending.delete`): auth = `insert`. Deletes a single pending media that belongs to the user's draft for that token; `404` if not found.
-   `POST /app/crud/media/claim/{module}/{entity}/{id}` (`claim`): auth = the entity's **`update`** permission **plus the row-level ACL** on the target `{id}` record. Body: `token` (required uuid). Moves every pending media of the user's draft onto the real record (Spatie `move()`), targeting each media's stored `target_collection` (fallback `images`), then deletes the emptied draft and returns the moved media grouped by collection. A missing/foreign token moves nothing and returns empty `data` (not an error).

The literal-prefixed `pending`/`claim` routes are registered **before** the generic `{module}/{entity}/{id?}` routes so they win by registration order. Stale drafts (and their staged media) are pruned by the `core:prune-media-drafts` command, scheduled daily; the TTL is the `media.draft_ttl_hours` setting (`config('core.media.draft_ttl_hours')`, group `media`, default `24`, `0` or a negative value disables pruning).

### Media search

`Laraplate\Core\Models\Media` (Spatie media, table `vend_media`) is `Searchable` and embeddable once claimed onto a real owner: a media still owned by a `MediaDraft` is never indexed. Its document carries facets (`mime`, `track`, `collection`, `keywords`, `description`) and its vector source is `searchable_embed_text`: the Core display fields in `custom_properties` (`description`, `keywords`) plus any text a module contributes.

- **Deterministic metadata.** On create, `MediaMetadataService` fills `custom_properties` from the file (EXIF/IPTC, getID3, PDF details) and stores `content_hash` (sha256 of the file), with a `_provenance` map so it only overwrites values it wrote itself. The hash is also mirrored into the indexed `content_hash` column of `vend_media`, which the AI refcount and analysis lookups use. Spatie saves the row before copying the file, so the `created` observer only covers a file already in place; the `WriteMediaMetadataWhenAdded` listener on `MediaHasBeenAddedEvent` writes the metadata and the hash once the file is stored (both writes are quiet).
- **Contributor seam.** `SearchableContributorRegistry` lets a module add fields, mapping and embeddable text to another module's searchable model without Core referencing it (the AI module contributes its media analysis this way).
- **Owner surrogate.** Every searchable owner implementing Spatie's `HasMedia` gets a `media_surrogate` text field: each media's `Media::ownerSurrogateText()`, i.e. description, keywords and the compact fields contributors add to the media document. Heavy tracks (transcripts, OCR) stay in the media's own vector.
- **Owner visibility.** A media hit is shown only to users who may see its owner. `CrudService` applies `IAuthorizesSearchRehydration` when it turns search hits back into models, and `Media` implements it by grouping hits by owner type and delegating to the `IOwnerAuthorizer` registered for that type in `OwnerAuthorizerRegistry` (CMS registers `Content`: valid and `select` ACL; SAO registers `Ticket`: `TicketQueryService::visible()`). An owner type without an authorizer falls back to the owner's own `select` ACL; one that cannot be evaluated is dropped. The Core setting `media.search_visibility` (`owner` default, `open` for an owner-agnostic gallery) turns this off. Engine totals are counted before rehydration, so a page can hold fewer media than its size when owners are hidden.
- **Lifecycle.** `MediaLifecycleObserver` reindexes the owner when a media is edited (the claim included), soft-deleted or restored; a force delete also drops the media's `ModelEmbedding` rows.
- **Vector reuse.** `core_model_embeddings` is indexed on `(content_hash, model_key)` so the embedding pipeline can reuse the vectors of an identical text instead of embedding it again.
- **Native vector column.** `embedding` is a pgvector `vector` on PostgreSQL with the extension, JSON elsewhere. On Oracle 23ai and later (the migration reads the version from `product_component_version`, not from the connection's `server_version`) the table also gets `embedding_vector`, an INVISIBLE `VECTOR` without dimension that a trigger fills with `TO_VECTOR(JSON_SERIALIZE(embedding RETURNING CLOB))` on insert and on update of `embedding`. The application keeps reading and writing the JSON `embedding`: PHP's OCI8 fetches a VECTOR as text into a fixed buffer of about 24,600 characters and returns `false` without an error past it, which with ordinary float values is about 1,560 dimensions, so 1536 still reads and 3072 does not ([php/pecl-database-oci8#51](https://github.com/php/pecl-database-oci8/issues/51); a query that must read one selects `JSON_SERIALIZE(FROM_VECTOR(embedding_vector RETURNING CLOB) RETURNING CLOB)`, since `FROM_VECTOR(... RETURNING CLOB)` alone also comes back shortened). Writing is fine: yajra binds a long string as a CLOB; `embedding_vector` serves SQL such as `VECTOR_DISTANCE`. The database engine searches it with `VECTOR_DISTANCE(..., COSINE)`: the score is the cosine, cut at the profile floor or 0.7 as on MySQL and SQLite, rows of another length get no score instead of an error, and the query vector is bound as its JSON text in one `TO_VECTOR(?)`, which yajra sends as a CLOB past 3999 characters (checked up to 8192 dimensions). There is no vector index: an exact scan of the model's rows. Without the column (Oracle before 23ai) the vectors are compared in PHP, as on SQLite. A database upgraded to 23ai after the migration has no such column until the table is rebuilt.

### Permissions of the backoffice

The panel of Laraplate asks the permission of the record on every page and action. `Filament\Support\PanelAbilities` answers the abilities of Filament (`viewAny`, `view`, `create`, `replicate`, `update`, `reorder`, `delete`, `restore`, `forceDelete` and their `Any` forms) with the permission `{connection}.{table}.{operation}` of the guard `web`, held through a role or one above it; `CoreServiceProvider::registerAuths()` registers it as a `Gate::before`, after the one of the superadmin. An answer is kept for the request, so a list asks once and not once per row.

- **The entry.** `User::canAccessPanel()` asks `default.users.backoffice` (`CorePermissions::BACKOFFICE`) on `web`. A service account, the anonymous account and a token are refused whatever they hold.
- **Where it speaks.** Only while the panel Core builds (`LaraplatePanel`, whatever its id) serves the request, for every Eloquent model, and only for the abilities above. A model without permissions is the superadmin's. Elsewhere, and for `publish`, `lock`, `approve` and the actions of a module, the gate is unchanged. A second panel of an application, built on Filament's own `Panel`, is not covered: its resources need policies. The entry is asked there too, because `canAccessPanel()` is of the user.
- **The guard of the records.** `AuthorizationService::guardOfRecords()` is `web` while the default guard is the one of the panel, and the guard of the request everywhere else. What asks a permission of a record uses it, and `userHolds()` does when no guard is given: the model events, the approvals, the policies of the modules, the actions. A policy never asks on the guard of the panel: `resolve(AuthorizationService::class)->userHolds($user, $permission)`.
- **Resources.** Extend `Laraplate\Core\Filament\Resource`: reached while the module is enabled, by who may read the list. A list that is refused has no menu entry and no global search. Its `getEloquentQuery()` applies the row filters of the ACLs of `select`, and the list, the pages of a record and the global search start from it: one that overrides it calls the parent. The row filters of another operation (`update`, `delete`) are the CRUD's alone, and the options of a select field and the rows of a relation manager are not filtered. Nor are the options of a select field checked against the `select` of the table they come from: who opens the form reads the names it offers.
- **Pages and widgets.** A page declares `canAccess()`, a widget `canView()`: `PanelAbilities::may(ActionEnum::Select, Model::class)` for the records it shows, `PanelAbilities::isSuperAdmin()` for what is about the installation. What declares nothing (`UndeclaredComponents`: the method is still the one of Filament or of Coolsam, for a resource too) is left out of the panel for everybody but the superadmin, its route is refused by `RefuseUndeclaredPages`, and the log names it once a day. Dashboards and clusters are exempt: their widgets and pages answer for themselves.
- **Relation managers.** In a relation manager and in a `ManageRelatedRecords` page, attach and detach ask `update` on the owner; associate and dissociate ask `update` on the other record. Create, edit and delete ask the permission of the related table. A manager whose records belong to the owner overrides `canViewForRecord()` and `get…AuthorizationResponse()`, as the media one does.
- **Actions of your own.** An `Action::make()` states its permission with `->authorize()`, for example `->authorize(static fn (Order $record): bool => PanelAbilities::may('approve', $record))`.
- **Without a permission of their own.** Licenses: superadmin only. Requests for approval: listed to who may `approve` the entity and to who sent them.
- **Beyond the permission of the table.** `Authorization\PrivilegeGuard` says what `update` on a table is not enough for: of an account anything but its preferences (`PREFERENCES`), the roles one gives and takes, the permissions of a role, names and guards, the ACLs that narrow oneself, the cron jobs (table in the README, "The backoffice panel"). `HasValidations` asks it at every write of a model, the many-to-many relations at every `attach` and `detach` (`assertMayTie()`), tokens and passkeys when they are saved or deleted, a lock when its columns are written (`HasLocks::writeLockColumns()`), so the CRUD, the API, an import and the backoffice answer the same. It lets through the superadmin, and code with nobody signed in: the console, a job without an author, the reset of a password by its link. The forms of users and roles offer only what may be given (`rolesInReach()`, `permissionsInReach()`), close the fields of an account that holds more (`mayManage()`) and refuse the rest at the field. The answers about the accounts are kept with those of `PermissionDecisionMemo` and dropped with them; a list of accounts calls `prepareFor()`, which answers for all its rows in the queries of one. The CRUD and the API do not write these relations at all.
- **Restore and deletion for good.** A model asks `restore` when a record only comes back from the bin, and `forceDelete` when it leaves for good. A restore that changes other columns asks `update` too.
- **Transactions.** The panel runs each save and action in a transaction of the default connection. A refusal by the lock (`ReportsLockRefusal`) or by the rules of the model (`ShowsModelValidation`: at the field, or in a notification when the form has no such field) leaves nothing written and what was typed stays in the form. The versions of a save are one atomic set, so the first save of a record without a complete anchor also writes its full snapshot. A bulk action keeps the records that succeeded. `halt()` after a write must be `halt(shouldRollbackDatabaseTransaction: true)`. An action that runs a command calls `->databaseTransaction(false)`.

`tests/Feature/Filament/BackofficePermissionsTest.php` goes through every resource of Core and of the modules present: a new one is covered by itself. `EveryPageOfTheBackofficeTest.php` lists by hand who opens each page of Core: a new page is added there.

### Media gallery and curation (Filament)

The backoffice exposes claimed media through Filament, gated by the same seeded `core.media.*` permissions as any other resource (no bespoke media policy; policies here are reserved for domain actions):

- **Gallery (`MediaResource`).** A read-only, filterable list (by `mime_type`, `collection_name`, owner `model_type`) of claimed media with a read-only View page; draft-staged media are excluded via `getEloquentQuery`. It offers no create and no edit — media are born from an owner's upload. This realizes the owner-agnostic view that the `media.search_visibility=open` mode anticipates.
- **Owner curation (`MediaRelationManager`).** A reusable relation manager on the `media` relationship, attached to owner resources (CMS `Content`, SAO `Ticket`) via `getRelations()`. An owner's editor curates the display fields (`description`, `alt_text`, `keywords`) inside `custom_properties`; `applyDisplayEdit()` merges them back preserving technical metadata, `content_hash` and other fields' provenance, and marks each edited field `human` so the AI layer never overwrites it. Reading it asks `select` on the owner, editing it `update` on the owner.
- **Resource-schema seam (`ResourceSchemaContributorRegistry`).** The UI twin of the searchable-contributor seam: a module contributes read-only infolist sections and record actions for a model without Core referencing it. The media View renders the contributed sections and its header shows the contributed actions (the AI module adds its analysis panel and a "Re-analyze" action this way).

```mermaid
flowchart LR
  Req[Graph request]
  Crud[CRUD request semantics]
  Auth[AuthorizationService]
  Service[GraphService]
  Registry[GraphProviderRegistry]
  Rules[GraphProviderRuleEnforcer]
  Traversal[GraphTraversal]
  Serializer[GraphNodeSerializer]
  Response[GraphData / stats / search graph]

  Req --> Crud --> Auth --> Service
  Service --> Registry
  Service --> Rules
  Service --> Traversal --> Serializer --> Response
```

### Application content retrieval contract

Application content retrieval is a neutral Core extension boundary for read-only, AI-consumable evidence. It is separate from documentation RAG and Core Graph. `ApplicationContentRetrievalProviderInterface` exposes a typed source descriptor and a retrieval method; `ApplicationContentRetrievalProviderRegistryInterface` stores explicitly registered providers under deterministic normalized source keys. Duplicate sources fail during registration. Core does not discover providers through events, reflection, class names, or container scans, and it does not depend on the AI module.

`ApplicationContentRetrievalService` is the only production gateway. It requires the same authenticated, non-guest Core user in both the request resolver and the active guard, verifies that the provider module is enabled, enforces the source entity's `select` permission, resolves row ACL filters, calls the provider, and validates result invariants. `User::isGuest()` recognizes both an account whose name or username matches `permission.users.guest` and the legacy missing-email shape. Missing or inconsistent guest configuration fails classification; the gateway normalizes that failure and rejects the request before provider lookup. Unknown sources, identity disagreement, permission denial, provider failure, invalid locale, and malformed evidence all become the same generic unavailable failure.

The public DTO boundary is deliberately small:

- source descriptors contain module/entity identity, supported locales, bounded capabilities, and intent categories;
- queries contain only source, natural-language query, locale, and a bounded limit;
- authorization contains the server-resolved permission and optional `FiltersGroup` and never enters an AI payload;
- hits contain safe plain-text evidence, a user-facing label, a canonical `/app/...` reference, locale, strategy, revision, and truncation state.

Three optional provider contracts sit beside `ProvidesPermissionModel` and support analysis of content from several perspectives. A provider opts in by implementing any of them; Core stays AI-agnostic and has no default perspective list.

- `ProvidesVariantRetrieval::retrieveWithVariants()` runs the original query with reworded `QueryVariant`s under `VariantFusionOptions`. `ApplicationContentRetrievalService::retrieveWithVariants()` runs the same identity, descriptor, permission and ACL steps as `retrieve()` (one shared private method) and the same result invariants; a provider without the contract makes it throw `ApplicationContentUnavailableException`.
- `ProvidesEvidenceEntities::evidenceEntities()` returns `EvidenceEntity` values (name, type `people|locations|organizations|events`, count of contents carrying it) for record keys already returned. `ApplicationContentRetrievalService::evidenceEntities()` authorizes like `retrieve()` and throws the same unavailable exception without the contract.
- `ProvidesAnalysisPerspectives::analysisPerspectives()` returns `AnalysisPerspective` values (slug-normalized key, label, description; an empty key or label is rejected). `ApplicationContentRetrievalService::analysisPerspectives()` takes no request and returns `[]` for a provider without the contract or an unknown source.

Providers must apply ACL constraints before or during candidate lookup, rehydrate candidates through an authorized query, and project allowlisted fields. They must never return raw engine `_source`, Eloquent arrays, storage paths, permission names, ACL expressions, class names, table names, or connection/index identifiers. Events remain suitable for indexing, invalidation, deletion, and freshness notifications after explicit registration; they are not a provider injection mechanism.

### Translations and locale

`HasTranslations` keeps translatable fields in a sibling table (auto-resolved as `Models\Translations\{Model}Translation` and required to implement `ITranslated`). A model that uses it declares `implements ITranslatableModel`, the contract the trait fulfils (`translations()`, `getTranslation()`, `setTranslation()`, `hasTranslation()`, `getTranslatableFields()`, `autoTranslateEnabledBySettings()`, and `getOriginalTranslation()`, the earliest translation by `created_at` then `id`); see Trait contracts under Built-in abstractions. Setting a translatable attribute stores it under `pending_translations[locale][field]` until the model fires `saved`, at which point translations are upserted in batch. Reads consult: pending values, the loaded `translation` relation, then the loaded `translations` collection, then a targeted DB query — with optional fallback to default locale when `LocaleContext::isFallbackEnabled()` is true. A `LocaleScope` global scope eagerly loads the right `translation` per the active `LocaleContext`. The default locale is `LocaleContext::getDefault()`: the `default_language` setting (group `core`, overlaid as `core.default_language`) when it names an available locale, else `app.default_locale` (`APP_LOCALE`), which also seeds the setting. Web requests, console commands and queued jobs all see a change (the settings overlay runs on each), and the resolved value is cached per configured value, so a change is picked up without a reset. Changing it with content in place moves the fallback and the source language of automatic translations to the new locale; content translated only in the old default loses its fallback. It is not `app.locale`: that key is the language of the request, and `LocalizationMiddleware` rewrites it through `App::setLocale()` for every user whose language is another one, so reading it as the default made the current and default locales always equal and switched the fallback off. `Modules/Core/tests/Unit/Architecture/DefaultLocaleReadsTest.php` fails on any read of `app.locale` in application code. After create/update of the default-locale translation the trait emits `TranslatedModelSaved`, which the AI module listens to in order to enqueue automatic translations for other locales.

```mermaid
flowchart LR
  Set["set fieldName = value"]
  Pending[pending_translations locale.field]
  Save[Model.save]
  Persist["Upsert in *_translations<br/>(locale, fields)"]
  Get["read fieldName"]
  Pend2["pending<br/>(this locale)"]
  Rel[loaded translation relation]
  Coll[translations collection]
  Q[Targeted DB query]
  Fallback[Default locale fallback]
  Event[TranslatedModelSaved]
  AI["AI module job<br/>(other locales)"]

  Set --> Pending --> Save --> Persist
  Save --> Event --> AI
  Get --> Pend2
  Get --> Rel
  Get --> Coll
  Get --> Q
  Q --> Fallback
```

### Interface labels (lang files)

Interface labels live in PHP lang files registered on Laravel's default namespace, so the file name is the group. Generic, module-agnostic labels (actions, form, fields, login, import, states) are in `Modules/Core/lang/{locale}/app.php` (`app.*`). Domain labels of a module (entities, fields, statuses, domain actions and messages) are in that module's own file, `Modules/{Module}/lang/{locale}/{module}.php` (`cms.*`, `mes.*`, `sao.*`, `erp.*`). Every locale file (en, it, de, es, sl) is standalone, with the same keys as the others: none merges another locale at load time. Missing keys fall back through Laravel's `fallback_locale`.

Keys that label an attribute use the database column name, snake_case: `mes.fields.actual_start_at`, and `app.fields.created_at` for Core's own models and the attributes every module shares. Entities are `{group}.entities.{table}` with `singular` and `plural`, the table named without its module prefix (`mes.entities.production_orders.plural`); a role over a table that has no table of its own (ERP `customers` over parties) takes a snake_case name of its own. `Modules/Core/tests/Feature/Translation/LangKeyParityTest.php` fails when a locale misses a key another locale has, or when a `fields` or `entities` key is not snake_case. The Vue UI asks for the same keys, so renaming one means renaming its UI references in the same change.

In the Filament backoffice these keys label the components by themselves. `Laraplate\Core\Filament\Utils\AttributeLabelResolver`, registered by `CoreServiceProvider`, gives every form field, infolist entry, table column and table filter a label closure that reads the lang group of the module owning the model (`Laraplate\MES\...` reads `mes`; Core, `App\` and models outside a module read `app`) and tries, in order: `{group}.fields.{path}` with a relation path's dots turned into underscores (`customer.name` → `customer_name`); `{group}.fields.{segment}`, where the segment is the part Filament labels by (the relation for a column or filter, the last part for a field or entry); `app.fields.{segment}`. With no key the closure answers null and Filament labels from the attribute name. A `->label()` written in the code replaces the closure, so a hand-written label always wins; a label that only repeats what the keys give can be deleted.

Resources name themselves the same way. A resource that uses `Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels` (every resource does, and `LaraplateResourceClassGenerator` adds it to generated ones) reads its model label from `{group}.entities.{table}.singular`, its plural and navigation label from `.plural`, the table named without its `{module}_`, `core_` or `vend_` prefix; a resource showing a role over a table overrides `getEntityLabelKey()` (CMS categories read `cms.entities.categories`). A `$modelLabel` written on the resource wins, a missing key leaves Filament's label, and translated labels are not title-cased. Navigation groups are registered under a key, `{group}.navigation.{key}`, with a closure label translated in the request locale: Core's three in `LaraplatePanelProvider`, each module's in its Filament plugin. Resources and pages name their group by that key (`$navigationGroup = 'erp.navigation.sales'`), and Filament matches a group by key before label. `tests/Feature/AdminNavigationGroupsTest.php` fails when an item names a group no one registered.

The strings that do not name an attribute or an entity live in fixed sections of the same file: `actions` (button and action labels), `messages` (notification titles and bodies, modal headings and descriptions, empty states), `help` (helper texts, placeholders, tooltips), `sections` (form sections, tabs, fieldsets), `pages` (page navigation labels and titles, relation manager titles), `widgets` (stat labels and descriptions), and in ERP `reports` (the report views). Core adds `filters` (shared filter options) and `welcome`; SAO adds `conditions`. A value inside a message is a placeholder (`__('erp.messages.reference', ['reference' => $ref])`), never a concatenation. Pages override `getNavigationLabel()` and `getTitle()`, relation managers `getTitle(Model $ownerRecord, string $pageClass)`, because a static property cannot call `__()`; for the same reason options kept in a class constant hold the keys and are translated where the options are built (MES weekdays through `app.day.*`, SAO closure conditions). A relation named in camelCase (`productionOrder`) cannot become a key, since the naming test refuses camelCase: its column takes an explicit label with the snake_case key (`__('mes.fields.production_order')`). Components of one module shown on another module's model, such as the AI analysis entries on Core's `Media`, keep explicit labels from their own module (`ai.fields.*`). Codes and product names (`EUR`, `CAMT.053`, `Laravel Horizon`, setting value types) are written as they are.

Lang files are PHP and follow Pint like the rest of the code, `declare(strict_types=1)` included. `php artisan lang:check-translations` rewrites them as `var_export` output without that declaration; run Pint on the files it touched before committing.

`GET /app/translations/{lang?}` (`TranslationCatalogService`) returns every group of every active module as dotted keys (`app.form.save`, `mes.entities.work_centers.plural`). It merges all module lang directories of the same locale, then fills a non-default locale's missing keys from the default locale. The Vue UI loads this payload over its own Vue-only `ui.*` catalogs. A label goes in the backend when the backend could use it too (Filament, notifications, exports); Vue-only interaction copy stays in the UI catalogs.

### Interface language

The language a user sees is `users.lang`, the single source of truth. `LocalizationMiddleware` applies it on every request of the Filament panel and the `/app` surface; a guest gets the browser's `Accept-Language`. In the backoffice the user changes it from the **Language** item of the user menu (`Laraplate\Core\Filament\Plugins\LanguageSwitchPlugin`, registered in `LaraplatePanelProvider`): a modal lists the available locales, each labelled with its own `app.language` string, writes `lang` and reloads the page. Available locales are `app.available_locales` when configured, otherwise every lang directory of the active modules (`translations()`); the item is hidden when only one is available. The switch keeps nothing in session or cookies, so the SPA, other devices and notifications follow the same value. `User` implements `HasLocalePreference`, so notifications and mailables addressed to a user are rendered in that user's `lang`.

The backoffice has a content language of its own, apart from `users.lang`. `ApplyBackofficeContentLocale`, persistent panel middleware so Livewire updates and form saves get it too, reads it from the session key `backoffice.content_locale` (written by the **Content language** item of the user menu, `ContentLanguageSwitchPlugin`) and falls back to the default locale; a value outside the available locales is ignored. It sets `LocaleContext::setContentLocale()`, held by the scoped `ContentLocale` binding: it lives as long as the request or job, a long-running worker carries nothing over, and unlike Laravel's `Context` it does not travel into dispatched jobs. While it is set, `LocaleContext::get()` returns it, so translated fields are read and written in that locale while labels keep `app.locale`; `LocaleContext::set()` moves only the content locale, so code that switches locale to read a translation and restores it never changes the interface language; and `LocaleScope` stops filtering records by translation, so the backoffice lists every record and a missing translation can be opened and created. For display the `translation` relation then falls back to the default locale whatever the model's fallback setting, so a list never shows an empty cell; `HasTable` marks a translated text column whose row shows another locale (`app.tables.shownInLocale`) and adds the **Without a translation in this language** filter (`missing_translation`). Its filter by language (`translations.locale`) lists the records that have a translation, not in the bin, in any of the chosen locales; the options are keyed by locale, and a filter kept in session from before, which held positions in the list, is read as the languages at those positions. Forms never write from that relation: `AssignsAttributesOwnedByTheForm` fills them from `getTranslation($locale, false)`, so a missing translation opens empty. API and SPA requests set no content locale and keep following the language of the request.

### Search abstractions and engines

`Searchable` extends Elastic Scout Plus and adds: a `SchemaDefinition` driven by `FieldDefinition` + `IndexType` enums, a `SchemaManager` that synchronises engine schemas, and event-based indexing (`ModelRequiresIndexing` → `ReindexSearchJob` / `IndexInSearchJob` / `BulkIndexSearchJob` / `FinalizeReindexJob`) so listeners can pre-process embeddings or translations before the document is sent to the engine. `ISearchEngine` is bound to the active Scout engine (Typesense or Elasticsearch); database fallback is also provided. Optional AI overrides bind `IReranker`, `ISearchPlanner`, and `IQueryIntentParser` (Core ships heuristic fallbacks via `HeuristicReranker`, `FallbackSearchPlanner`, `SimpleQueryIntentParser`).


**An unreachable search engine.** Indexing is a side effect of a domain write, so on the synchronous path `Searchable` tolerates an unreachable engine (`SearchEngineAvailability::isUnreachable()`: transport failures such as `NoNodeAvailableException`): the write succeeds, a `Search engine unreachable, skipped …` warning is logged and the document is not indexed. Nothing reindexes it by itself: run `scout:reindex` or `scout:queue-import` once the engine is back. A queued search job is not a domain write, it exists only to reach the engine, so every `CommonSearchJob` runs under `FailWhenSearchEngineUnreachable`, a strict scope (`SearchEngineAvailability::strictly()`) in which the same condition fails the job: it is retried with the `scout.queue` backoff and, once the attempts are spent, lands among the failed jobs (Horizon, `failed_jobs`). Other failures (schema, payload, authentication) always propagate. Whatever indexes in place, outside a queued job (a synchronous import or flush), still only logs the warning, so check the log or the index count after such a run.
For durable cross-system integration, `OutboxRecorder` writes `core_outbox_events` in the same transaction as the domain operation and schedules `PublishOutboxEventJob` after commit. Delivery uses the replaceable `OutboxPublisher`; the default stub performs no external I/O. Event UUIDs are the consumer idempotency keys.

For operator-triggered bulk imports, Core provides `AbstractImportCommand`, `BulkImporterInterface`, optional `ConnectionAwareBulkImporterInterface`, module-injected resolver/discovery contracts, `ContainerBulkImporterResolver`, `FilesystemImportPluginDiscovery`, and `BulkImportRunner`. Core intentionally registers no `core:import`: concrete modules expose destination-specific commands and marker interfaces. Shared options are inherited through `getOptions()` (`--importer`, `--bootstrap`, repeatable `--arg`, `--dry-run`, `--limit`, `--no-search`, `--index-batch`). The import runs inside `Search\DeferredSearchIndexing::run()`: `searchable()` calls record keys instead of indexing, and the records are indexed through the bulk path (batched embeddings, adaptive engine writes) every `--index-batch` distinct records (default `scout.chunk.searchable`) and at the end, queued as `IndexDeferredSearchChunkJob` chunks when `scout.queue` is on and the queue is not `sync`, in place otherwise, with one output line per chunk; `--no-search` and dry-run drop them, so nothing is indexed or embedded. Dry-run rolls back only the importer-declared connection, or the default connection when none is declared; importers must suppress files, queues, HTTP calls, other connections, and other non-transactional side effects. Continuous synchronization remains a separate design requiring cursors, identities, conflicts, retries, and scheduling.

**Null and `extension.*` on every engine.** An equality on null reaches Elasticsearch as `must_not exists` (it takes no null term), and Typesense, which indexes no null, as an equality on `TypesenseEngine::NULL_PLACEHOLDER`, the value a null top-level string field is indexed with. **Dates on Typesense.** Typesense filters ranges on numbers only, so a top-level date is an `int64` there (`TypesenseTranslator`): `TypesenseEngine` indexes it as seconds since the epoch, writes a date filter value (a date, `@now`, a date string) as a timestamp, indexes a null date as `TypesenseEngine::NULL_TIMESTAMP` and filters an equality on a null date on it, and keeps that value out of every range, so a null date matches no range, as on the other engines (`valid_to >= now OR valid_to IS NULL` finds a content with no end). A null number has no placeholder, and a date nested in an object stays a string. `TypesenseEngine` also writes the wheres of a search itself: Scout's own filter refused a null (`extended_type IS NULL`) and wrote no date. A Typesense collection created before these rules needs a rebuild (`scout:rebuild`). On an engine that reads the table (database, collection), a filter on `extension.<field>` of a host becomes an `EXISTS` on the tables of the extenders that declare the field. Core registers its own collection engine: Scout's ignores `newScoutQuery()` and the builder's query callback, where Core's advanced filters live.

Advanced search filters are engine-owned before pagination. Scalar filters are allowed only on schema-declared filterable/facetable fields when a searchable schema exists. Indexed relation-field filters use dot paths such as `tags.id`, but only when the searchable schema declares the parent field and marks the nested property filterable/facetable. Elasticsearch receives nested queries, Typesense receives nested-field dot notation, and database search translates the same request to `whereHas` / `whereDoesntHave` through the schema field option `relation`. For relation fields, `!=` and `not in` mean anti-exists: no related indexed row may match the value/list.

Portable text matching is represented by granular `TextMatchOptions`; named profiles are presets rather than engine-level types. Elasticsearch and Typesense translate typo tolerance, prefix matching, term-length thresholds, and exact-match preference into native parameters. `ISearchEngine::textMatchCapabilities()` publishes native and degraded behavior. Database search always has a case-insensitive prefix or substring fallback. PostgreSQL can opt into `pg_trgm` `strict_word_similarity()` with `SEARCH_DATABASE_PG_TRGM_ENABLED=true`. Oracle adds Oracle Text `FUZZY` matching (`CONTAINS`) on the columns with a `CONTEXT` index, the ones `MigrateUtils::fuzzyIndex()` declares; other columns stay portable.

Retrieval orchestration itself (how many strategies run, the fusion formula, reranking, response metadata, and which configuration keys are actually consumed) is documented in [SEARCH_RETRIEVAL_PIPELINE.md](./SEARCH_RETRIEVAL_PIPELINE.md). In short: the planner runs either keyword only or keyword + vector + hybrid (never two), sequentially; fusion combines min-max normalized per-strategy scores, an RRF rank term and an agreement bonus; the reranker then reorders the fused top-K and degrades to the fused order on failure. Core has no vector setting: it defines the `VectorProfile` contract (`IVectorProfileProvider`, default `NullVectorProfileProvider` returning `null`, `VectorProfileContext`), so vector retrieval needs a module that provides a profile and an `ITextEmbedder`: the AI module, which owns both bindings. Without a profile search is keyword-only. The profile can carry an optional similarity floor (`minSimilarity`, on the scale of the similarity function, not the engine score), applied by the Elasticsearch and database engines to `cosine` and `dot_product` profiles; engines that can turn a vector score back into a similarity implement `IReportsVectorSimilarity`. The orchestrated search also reads dates in the query (`DateExpressionResolver`) and turns them into a filter on the date column a model declares with `$searchDateField` (read through `Searchable::searchDateField()`, widened when the interval finds too little, reported in `meta['date_filter']`), removes request words (`core.search.request_words`) from the keyword query only, and queries stemmed text fields together with their unstemmed `exact` sub-field. A model can also declare an embedding context header with `Searchable::embedHeader()` (null by default). Details, configuration keys and the upgrade steps (rebuild the indexes, re-embed after a header) are in [SEARCH_RETRIEVAL_PIPELINE.md](./SEARCH_RETRIEVAL_PIPELINE.md).

Adaptive query matching analyzes individual tokens before engine translation. Short names remain exact-first with limited typo tolerance; acronyms, codes, UUIDs, emails, numbers, and short tokens are protected. Two meaningful words use strict token coverage, while longer natural-language queries lower the required token percentage. Public `qs` syntax also supports mandatory exact phrases with quotes and mandatory position-independent terms with `+`; both remain non-fuzzy. Optional request preferences, syntax, and granular overrides are documented in [SEARCH_MATCHING_USER.md](./SEARCH_MATCHING_USER.md); internal parsing, resolution, engine mapping, PostgreSQL prerequisites, and Oracle constraints are documented in [SEARCH_MATCHING_DEVELOPER.md](./SEARCH_MATCHING_DEVELOPER.md).

**Event orchestration (indexing + moderation):** Core emits `ModelRequiresIndexing` and `ModificationRequiresModeration`; the AI module registers optional pre-processing (embeddings, translation, `ai_approval`); Core finalize/fallback listeners complete indexing or leave moderation to humans. Per-model toggles: `translations.auto.{table}` via `PerModelSettingResolver`; AI moderation per entity is the AI module's `ai.features.moderation.entities.{table}`, offered for models with a registered `ModerationAdapter`. Full RAG-oriented flow: [EVENT_ORCHESTRATION.md](./EVENT_ORCHESTRATION.md) in this folder; extended diagrams: `Modules/Core/docs/EVENT_ORCHESTRATION.md`.

```mermaid
flowchart LR
  Model[Model with Searchable]
  Schema[SchemaDefinition + FieldDefinition]
  Manager[SchemaManager]
  Event[ModelRequiresIndexing]
  Jobs[Reindex / Index / Bulk / Finalize jobs]
  Engine[ISearchEngine binding]
  ES[ElasticsearchEngine]
  TS[TypesenseEngine]
  DB[DatabaseEngine]
  AIBind[Optional AI overrides]
  Rerank[IReranker]
  Planner[ISearchPlanner]
  Intent[IQueryIntentParser]

  Model --> Schema --> Manager --> Engine
  Model --> Event --> Jobs --> Engine
  Engine --> ES
  Engine --> TS
  Engine --> DB
  AIBind --> Rerank
  AIBind --> Planner
  AIBind --> Intent
  Engine -.->|search planning + rerank| AIBind
```

### Place and geocoding

`Core\Models\Place` is the canonical postal/geographic row shared across modules (CMS `Location.place_id`, ERP `Site.place_id`). It uses `HasSpatial` for a `geolocation` Point and exposes `searchDocumentGeographyFields()` so consumers can flatten the same shape into search documents. **Db2** has no spatial column either: `places` has no `geolocation`, and the point lives in `latitude`/`longitude`, as on SQLite. `Place::saving` keeps decimal `latitude`/`longitude` and the binary `geolocation` Point in sync on spatial drivers (MySQL, MariaDB, PostgreSQL): a point changed without touching the decimals (a geocoded point written through `HasPlace`) wins, so a new point rewrites the decimals and a cleared point (`null`) clears them; otherwise changed decimals rebuild the point, so a version rollback or a decimal edit wins over stale geometry; `geolocation` is excluded from version snapshots (binary WKB breaks JSON encoding on `Version`). **Oracle.** The places table has no `geolocation` column: PHP's OCI8 cannot fetch an `SDO_GEOMETRY` (ORA-00932), and Oracle refuses to make such a column INVISIBLE (ORA-54041), so any geometry column would break `SELECT *`. The migration creates a deterministic function `core_places_point(longitude, latitude)` returning the SRID 4326 point, registers it in `user_sdo_geom_metadata` and puts a spatial index on it; `SDO_WITHIN_DISTANCE(core_places_point(longitude, latitude), ...)` uses the index. `latitude`/`longitude` are the only stored coordinates: `Place::saving` moves a point set alone (a geocoded point written through `HasPlace`) into them and keeps it off the row, and `HasPlace` rebuilds the point from them on read. The `HasSpatial` scopes (`whereDistance` and the like) emit `ST_*` functions and do not work on Oracle. Geocoding is delegated to `IGeocodingService` (Core), with concrete providers (`NominatimService` and `GoogleMapsService`) selected by config.

```mermaid
flowchart LR
  Caller[Place creation or address edit]
  Action[Module geocode action]
  Iface[IGeocodingService]
  Nominatim[NominatimService]
  Google[GoogleMapsService]
  Result[GeocodingResult]
  PlaceM[Place row]
  Sync[Place.saving syncGeolocationFromDecimal]
  SearchDoc[searchDocumentGeographyFields]
  Versioning[HasVersions excludes geolocation]

  Caller --> Action --> Iface
  Iface --> Nominatim
  Iface --> Google
  Nominatim --> Result
  Google --> Result
  Result --> PlaceM
  PlaceM --> Sync
  PlaceM --> SearchDoc
  PlaceM --> Versioning
```

### Tags

Core owns the tags that every module shares: `Core\Models\Tag` (`core_tags`), its translations (`core_tags_translations`: `name` and `slug` per locale) and the polymorphic pivot `core_taggables` (`tag_id`, `taggable_id`, `taggable_type`). A module that wants tags on a model gets them with one trait; it adds no table, permission, page or route.

```mermaid
flowchart LR
  Record["Record of any module<br/>HasTags"]
  Pivot[core_taggables]
  Tag[core_tags]
  Tr["core_tags_translations<br/>name, slug per locale"]
  All["core/tags<br/>every tag, reads and writes"]
  One["{module}/tags<br/>tags the module uses, reads only"]
  Registry["TagTypeRegistry<br/>label and icons of a type"]

  Record --> Pivot --> Tag --> Tr
  Tag --> All
  Pivot --> One
  Tag -.->|type| Registry
```

**Making a model taggable.** Implement `Laraplate\Core\Contracts\Taggable` and use `Laraplate\Core\Helpers\HasTags`:

```php
use Laraplate\Core\Contracts\Taggable;
use Laraplate\Core\Helpers\HasTags;

final class Recipe extends Model implements Taggable
{
    use HasTags;
}
```

The trait gives the `tags()` relation, `attachTag`, `attachTags`, `detachTag`, `detachTags`, `syncTags`, `syncTagsWithType`, `hasTag`, and the scopes `withAllTags`, `withAnyTags`, `withoutTags`, `withAllTagsOfAnyType` and `withAnyTagsOfAnyType`. `attachTags()` and `syncTags()` take names as well as tags, and create the ones that do not exist. A record in the bin keeps its tags for the restore; a hard delete detaches them. The relation goes from the record to its tags only, because Core does not know who uses a tag: for the records of a tag write `Recipe::query()->whereHas('tags', ...)`. To let the generic `update` set the tags of a record, name `tags` in its `syncableRelations()` (see [CRUD_SYSTEM.md](../CRUD_SYSTEM.md)).

**Identity.** A tag is one per locale and slug, whatever its type and whoever uses it: a unique key on `(locale, slug)` covers the translations that are not soft-deleted. `Tag::findByIdentity($name, $locale)` is the lookup every writer goes through: the tag, trashed included, whose live translation in that locale (the default one when omitted) has the slug of the name. `findOrCreateFromString()` restores a trashed match instead of creating a second tag; `findFromString()` returns only live tags. The form and the rules of the CRUD refuse a slug another tag has in the same locale, also when it comes from the name.

**Type.** A tag has an optional free-text `type` that groups it (genre, instrument, ...). It is one value for every locale and not part of the identity. It is stored as a slug (`Tag::normalizeType()`), and every lookup slugs its argument the same way, so "Musical Instrument" and "musical-instrument" name one type. A lookup that asks for a type gives it to a tag that has none; for a tag of another type `findOrCreateFromString()` throws `InvalidArgumentException` and `findFromString()` returns null.

**Registering tag types.** `Laraplate\Core\Services\TagTypeRegistry` (singleton) gives a type a translated label, a Heroicon for the backoffice and a Lucide icon name for a frontend. Core registers none. A module adds its own while its service provider boots:

```php
app(TagTypeRegistry::class)->register(
    new TagTypeDefinition('brands', 'mymodule.tag_types.brands', 'heroicon-o-star', 'Star'),
);
```

Registering a type again replaces its definition in place. A type nobody registered stays valid: `heroiconFor()` is null for it and `letterFor()` gives its upper-case first letter instead. A tag with no type gets `heroicon-o-tag`. `GET /app/core/tag-types` (`core.tag-types.index`) lists the registered types as `{type, label, heroicon, lucide}`, with the label in the language of the request. Any signed-in user may call it, without a permission on the tags.

**Addresses and permissions.** `core/tags` reads and writes every tag. `{module}/tags` reads the tags the records of that module carry and refuses every write with `403`. Both ask for the same `default.core_tags.select` with its ACLs: **the limit is not a permission**. Details and limits: [CRUD_SYSTEM.md](../CRUD_SYSTEM.md#the-tags-of-one-module).

**Backoffice.** The tags have one page, `/admin/core/tags`, for the tags of every module. The list shows the icon of the type or its letter, finds a tag by name or slug in any language, and sorts by the slug each row shows. The type field suggests the types already in use.

An installation that kept its tags in the CMS follows [UPGRADING_TAGS_TO_CORE.md](../UPGRADING_TAGS_TO_CORE.md).

### Settings and module activation

Runtime configuration lives in `Setting` (`Core\Models\Setting` with `HasApprovals` + `HasCache`). A setting name never carries its module: the declaring module is stored in the `module` column (filterable in the panel), and `DatabaseConfigOverlay` copies each row into the runtime config as `{module}.{name}`, so module `Core` + `auth.two_factor.enabled` is read with `config('core.auth.two_factor.enabled')`. Names start with their domain so related rows sort together, and the group is usually that first segment (`auth`, `locking`, `notifications`, `search`, `soft_deletes`, `translations`, `versioning`, `modules`); the `crud.*` settings sit in the `core` group. Per-model settings are `{domain}.{capability}.{table}` (`soft_deletes.enabled.cms_contents`, `versioning.strategy.users`, `locking.optimistic.sao_tickets`, `translations.auto.cms_contents`, `notifications.threshold.cms_comments`) through `PerModelSettingResolver::nameFor()` and the seeder prefix constants. Keys backed by a setting have no config or env default: seeders declare the conservative default. Two setting groups drive behaviour: `soft_deletes` (toggles `SoftDeletes` per table via `soft_deletes.enabled.{table}`), and `versioning` (`versioning.strategy.{table}`). Module activation is not a setting: `ModuleDatabaseActivator` implements the Nwidart `ActivatorInterface` over `core_modules` (`Module` model, one row per module on disk with `name`, `is_active`, nullable frontend `url`), reading/writing via the query builder (so it works during boot when Eloquent isn't ready), with optional cache flushed by the model on save. A row the table lacks is created on first read, with its status in `modules_statuses.json` when that file exists, active otherwise (`syncModules()`); `Core` can never be disabled or deleted (model hooks and activator). `ModuleResource` edits `is_active` and `url` in the panel, never creates or deletes. Editing `Setting` triggers `SettingObserver` and Approval flows on any field other than `description` and `group_name`. In the Filament panel settings cannot be created or deleted (seeders own them; `SettingResource` denies create, delete and force delete): the edit form keeps `name`, `type` and `encrypted` read-only, lets `group_name` pick an existing group or take a new one, and renders `value` with an input matching `type` and `choices`. A `json` setting whose choices hold booleans lists them as `true` and `false` and saves them as booleans, so `false` among the versioning strategies is a choice like the others. The model validates `value` against the same two on every save and in the CRUD API (rule `Rules\SettingValue`): boolean, integer, numeric (`float`), date, string, and for `json` any shape; with `choices`, a string must be one of them and a json value one of them or a list of them, except the value already saved: a refresh that rewrites the choices keeps it, and `Setting::isValueOutsideChoices()` flags it. A partial API update that sends neither `type` nor `choices` is checked against the stored setting. `null` is always accepted. The `encrypted` flag does not encrypt the stored value: besides the panel column and filter, its only effect is that `SettingActionRunner` refuses to pass the value to a setting action command. The `is_internal` flag marks settings shipped by a first-party module seeder: it defaults to `false`, and `Seeder::internalSettingsDefinition()` stamps it as a structural column from the declaring module's ownership, `is_laraplate_owned_module($module)` (`module.json` `laraplate_owned`, or a `getlaraplate/lara*` composer name) — `true` for the native modules, `false` for a third-party module shipping settings through the same definition. Being structural, every reseed realigns it, ownership changes included. `group_name` is written only when the row is created: operators regroup settings freely and reseeds keep their choice. The panel shows it read-only in the form, as a hidden-by-default check column and as a filter. The `is_public` flag (default `false`) is operator-editable in the form, shown as a visible check column and a filter, and is not touched by seeders. `CoreDatabaseSeeder` seeds a `guest`-scoped ACL on `settings.select` filtering `is_public = true`, so guests read only public settings while staff roles stay unrestricted.

Settings are cached **per group**, not as one blob. `PerModelSettingResolver` stores each
`group_name` under its own key and keeps a lightweight `name => group_name` index so the read API
stays name-based. `SettingsCacheCoordinator` exposes `flushGroup()`, `flushGroups()` and
`registerGroupInvalidator()` alongside the wholesale `flushAll()`, and `SettingObserver` calls
`flushSetting()` on save and delete. So an ordinary edit invalidates the one group it touched, and
saving a row also syncs runtime config. Reach for `flushAll()` only when a change genuinely crosses
every group.

Three timing values are settings, seeded by `CoreDatabaseSeeder`, all integers. The first two are read with a floor of 1 (a stored `0` or negative reads as `1`, never as a disabled window or an instant expiry); `media.draft_ttl_hours` keeps its retention meaning, `0` or a negative value disables pruning: `validity.expiring_within_hours` (group `validity`, default `48`: window of the `HasValidity::expiring()` scope when neither the argument nor the model's `$expiring_within_hours` names one), `filament.tabs_counts_ttl_seconds` (group `filament`, default `60`: cache TTL of the tab counts of the Modifications list and of the filter options of the Permissions and Settings lists) and `media.draft_ttl_hours` (group `media`, default `24`: pending-media draft lifetime).

The Settings UI exposes only genuinely configurable rows. Class-forced DIFF strategies are intentionally absent even if stale rows remain in the database.

```mermaid
flowchart LR
  SettingsTable["settings table"]
  SoftG[soft_deletes group]
  VerG[versioning group]
  ModG[core group: active_modules]
  Cache[App cache]
  SoftTrait[SoftDeletes trait]
  VerTrait[HasVersions trait]
  Activator[ModuleDatabaseActivator]
  ModulesEnabled[Active modules registry]

  SettingsTable --> SoftG
  SettingsTable --> VerG
  SettingsTable --> ModG
  SoftG --> SoftTrait
  VerG --> VerTrait
  ModG --> Activator
  Activator --> ModulesEnabled
  Cache -.-> SoftTrait
  Cache -.-> VerTrait
  Cache -.-> Activator
```

### Module namespaces

Laraplate's modules live under the `Laraplate` root (`Laraplate\Core`, `Laraplate\CMS` and the others); the application author's code lives under `App` and their own Nwidart modules under `Modules`, which stays the value of `config('modules.namespace')`. Every module root is read from the module's own `composer.json` by `IModuleNamespaceResolver` (`rootOf()`, `classIn()`, `moduleOfClass()`, `moduleOfPath()`), and `class_module()` and `file_module()` call it. No code builds a module namespace from a string: the architecture test `ModuleNamespaceLiteralsTest` fails on a namespace literal in host or module code. `LegacyClassAutoloader` loads a class by the name it had under the old root, for queued jobs, cached values and published configuration, until a later major version. Details: [MODULE_NAMESPACES_DEVELOPER.md](./MODULE_NAMESPACES_DEVELOPER.md). Upgrading an existing installation, with the rewrite of stored class names and the rollback: [UPGRADING_TO_LARAPLATE_NAMESPACE.md](../UPGRADING_TO_LARAPLATE_NAMESPACE.md).

### Slow query log

`Laraplate\Core\Logging\SlowQueryLogger` is a listener on `QueryExecuted`, registered by `CoreServiceProvider::registerSlowQueryLog()` only when `core.slow_query_log.enabled` is true (env `SLOW_QUERY_LOG_ENABLED`, off by default), so a disabled log adds no listener. A query over `core.slow_query_log.threshold_ms` (env `SLOW_QUERY_LOG_THRESHOLD_MS`, default 500) is written at `warning` level to the `slow_queries` channel (a daily file declared in Core's `config/logging.php`). Entry keys: `connection`, `time_ms`, `sql` (placeholders), `binding_count`, `fingerprint`, `origin`.

- **No bindings, ever.** The values of a query can be personal data or secrets: only their count is logged. A literal written into the SQL string itself (a raw expression) is kept as the framework reports it.
- **`fingerprint`** is 16 hex characters of a SHA-256 over the query shape: case folded, strings and numbers replaced by `?`, a list of placeholders (`in (?, ?, ?)`, the rows of a multi-row insert) reduced to one, whitespace collapsed. Same shape, same fingerprint: count the repeats of one slow query without storage or a dashboard.
- **`origin`** is the route name (its URI when the route has no name) for an HTTP request, the artisan command otherwise (`queue:work` for a queued job; the arguments of any other script are never named, the origin is then `console`). The model that issued the query is not known to the event and is not logged.
- **It never breaks the query.** A failing channel is mentioned once per process in the default log, by the class of its exception only (the exception's trace can carry the values the query ran with), and then ignored; a query issued while an entry is being written is not logged. The switch is read at boot, so a long-lived worker needs a restart after a change.

### Database connection affinity

The native modules (`Core`, `CMS`, `AI`, `ERP`, `MES`, `SAO`) share one schema on one connection: cross-module foreign keys, `whereHas` and joins are allowed, and no module can be moved to a database of its own (decided 2026-09-04, rationale in `docs/database-connection-affinity-audit.md`). Each connection points at one host: Laravel does no read/write split, and read replicas, when needed, sit behind a database load balancer in front of `DB_HOST`. `core.model_connections` and `erp.model_connections` are frozen with no entries, and new code must not use `ConnectionScoped*` or `ErpConnectionContext`.

Code still derives every query and transaction from the model that owns the data, never from the implicit `DB::` default: `$model->getConnection()->transaction(...)`, `$model->newQuery()`, the parent model's connection for its pivot and translation tables. `Modules/Core/tests/Unit/Architecture/DatabaseConnectionAffinityTest.php` scans the application code (not the tests) and fails on implicit default-connection calls; its baseline is empty. Services that write through a model (closure tables, ACL resolution, CRUD, preset versioning) have tests proving they follow a model moved to a secondary connection. Tests may still use `DB::` directly: under a single connection they are default-connection tests on purpose.

### Microsoft SQL Server

The `sqlsrv` connection (`pdo_sqlsrv` and the ODBC Driver 18) runs every migration. Core replaces the connection class (`Laraplate\Core\Database\SqlServer\SqlServerConnection`) and the schema grammar (`SqlServerSchemaGrammar`) for the `sqlsrv` driver; the user-facing summary is in the Core README, *Microsoft SQL Server*.

What differs on SQL Server:

- **Foreign keys.** `restrict` is written as `no action`. A cascading action (`cascade`, `set null`) SQL Server refuses with error 1785 (a key to its own table, the two columns of a closure table, a table reached by two paths or in a cycle) is emulated by `ForeignKeyEmulation`: the key is created `no action` and disabled (`nocheck`), an `after delete` trigger `{key}_ad` on the parent deletes or nulls the children, and an `after insert, update` trigger `{key}_ck` on the child refuses a row whose key columns are all set and that has no parent. Keys SQL Server accepts stay real. Trigger names over 128 characters are cut and hashed (`ForeignKeyEmulation::triggerNames()`). Measured on 2026-12-17 with every native module enabled: 76 of 281 cascading keys emulated, 205 real.
- **Error 50547.** Everything that leaves an emulation trigger is rethrown with number 50547, so the connection can recognise it.
- **Locking reads.** The triggers read with the `readcommittedlock` hint, so under `READ_COMMITTED_SNAPSHOT` a child insert and a parent delete that run at the same time wait for each other instead of both committing. Checked on the container on 2026-12-17 under read committed snapshot and under `SNAPSHOT` isolation: orphans refused, children cascaded, concurrent insert and delete blocked (lock timeout 1222) with no orphan left; without the hint one orphan was committed.
- **Drops and enabling.** `dropForeign` drops both triggers before the key; `drop` and `dropIfExists` drop the delete triggers that live on the parents of the table's keys. `Schema::enableForeignKeyConstraints()` re-validates every key, so it fails with error 547 if an emulated key has orphans; it then disables the emulated keys again, in the same batch. `Schema::disableForeignKeyConstraints()` and `withoutForeignKeyConstraints()` leave the triggers on: orphans are still refused with 50547 and deletes still cascade.
- **Transaction guard.** SQL Server rolls back the whole transaction on a trigger error, unlike a real key violation. After an error 50547 the connection refuses every statement, the commit and the end of `DB::transaction()` with `Laraplate\Core\Exceptions\SqlServerTransactionLostException`, until the caller rolls back to level 0. The caller must roll back and start again, never carry on in the same transaction.

Known limits of the emulation:

- A disabled key is not trusted by the query optimizer, so it gives up the join elimination a trusted key allows.
- A self-referencing `cascade` is refused at migration time with a `LogicException` (it would need `recursive_triggers`); a self-referencing `set null` is emulated.
- Schema introspection reports an emulated key's delete rule as `no action`.
- An update of a parent column referenced by an emulated key is not checked (on the current schema only `ai_write_proposals.turn_id` to `ai_assistant_turns.id`, a uuid).
- Renaming a table or a column an emulated key depends on is refused with a `LogicException` naming the keys (the triggers name tables and columns as text): drop the foreign key, rename, add it back.
- An emulated key declared with a cascading `on update` is refused with a `LogicException`, because the update action would be lost.
- `db:copy` disables the triggers while it loads and enables them again (`LoadMode`). It only touches enabled keys, so the emulated ones stay disabled and an orphan on them is not reported.
- A SQL Server database migrated by an earlier Laraplate keeps its `no action` keys and needs a rebuild: no migration converts them.

`CascadingKeysEnginesTest` (group `engines`) proves the cascades, the self-referencing `set null` and the refused orphan on every engine, and the catalog state on SQL Server.

### IBM Db2 for i (experimental)

The `db2` connection runs Laraplate on Db2 for i through the `easi-power/laravel-db2` fork (`swolley/laravel-db2`, branch `laraplate`), over `pdo_odbc` and the IBM i Access ODBC driver. `Laraplate\Core\Support\Db2Drivers` names the driver family: code that branches on the driver calls `Db2Drivers::family($driver)` (which folds `db2_ibmi_odbc`, `db2_ibmi_ibm` and `db2_expressc_odbc` into `db2`) or `Db2Drivers::is($driver)`, never the three names. Installation and the `DB2_*` variables are in the Core README.

Status: experimental. Connection, commit, rollback, the UTF-8 round trip, table creation, the catalog queries and `dropAllTables`/`dropAllViews` are verified on IBM i 7.5. The full `db2` test group has not passed on a real system: the only test instance available refuses `CREATE TRIGGER` (`SQL0552`, no `*USE` on `QSYS/ADDPFTRG`), and the migrations create triggers. The Db2 SQL of every arm is pinned by tests in the default suite through `Db2PretendConnection`.

What differs on Db2:

- Derived columns are triggers, one `BEFORE INSERT` and one `BEFORE UPDATE` each, because Db2 for LUW refuses `BEFORE INSERT OR UPDATE`. Two columns follow the `<table>_<column>_insert_trigger` / `_update_trigger` naming (`MigrateUtils`): `is_deleted` and `live_key`. When `is_deleted` is added to a table that has rows, an `UPDATE` after its triggers sets it on those rows, a soft-deleted row included. The permission columns `connection_name`, `table_name` and `module_name` share one pair of triggers (`<table>_name_parts_insert_trigger`, `_update_trigger`) that also refuses a name that is not `connection.table.action`, SQLSTATE `75001`. Other triggers have their own names: the presettable versioning triggers (`trg_presets_insert`, `trg_presets_update`, `trg_presets_delete`, `trg_presettables_version`) and ERP's lock guards (`*_lock_guard_*`, `*_lock_chain_*`).
- `liveUniqueIndex()` adds a `live_key` column (0 on a live row, the row id on a deleted one, kept by the two triggers) and a plain unique index over the key and `live_key`.
- Reserved words used as columns are quoted upper case (`quote_reserved_words` on the connection); Laraplate's raw SQL wraps such columns through the grammar.
- Not supported, following the Oracle and SQLite precedents: semantic and hybrid search, full-text and fuzzy indexes (the database engine uses the portable `LIKE` match), and spatial columns (`places` has no `geolocation`; the point lives in `latitude`/`longitude`). Neuron's database chat and workflow stores emit `ON CONFLICT` upserts that Db2 refuses: do not configure them on Db2.
- Filament table search is forced case-insensitive when the default connection is Db2.
- Use the Redis queue: the database queue has no `SKIP LOCKED` on Db2, so its workers block each other.
- `composer test:db2` runs the `db2` Pest group against the configured Db2 library; the group and its tests are listed in the Core README, *Code Quality and Testing*.

### IBM Db2 for LUW

Experimental. The `db2_luw` connection (driver `db2_expressc_odbc`, `Db2Drivers::isLuw()`) runs the same code on Db2 for Linux, Unix and Windows. `migrate:fresh --seed --database=db2_luw` and the `db2` group pass on Db2 12.1 Community Edition in a container on a local run; the workflow `.github/workflows/db2-luw.yml` is defined but does not run while GitHub Actions is disabled on the repository. It needs a `pdo_odbc` built with PHP's `ibm-db2` flavour against IBM's public Data Server Driver (unixODBC and `pdo_ibm` do not work: wrong lengths for NULL strings, crashing LOB streams); the build, the container one-liner and the `PHP_INI_SCAN_DIR` setup are in the Core README, section *IBM Db2 for LUW*. Settings: the `DB_*` keys, `DB_PORT` defaulting to 50000, and `DB2_LUW_ODBC_DRIVER` (optional, ignored by that build).

What differs from Db2 for i:

- `is_deleted` triggers: `NO CASCADE BEFORE INSERT` and `BEFORE UPDATE OF deleted_at` (an unscoped `BEFORE UPDATE` is refused on a table reached through two `set null` keys, `SQL20253N`; an `AFTER` trigger fails inside a `MERGE`, `SQL0907N`). An `UPDATE` that writes `is_deleted` without touching `deleted_at` is not corrected. Db2 for i keeps unscoped triggers. The `live_key` update trigger is unscoped on both, so on LUW a table with `liveUniqueIndex()` must not be reached through two `set null` keys.
- `set null` keys that LUW refuses (`42915`: `SQL20255N` self-reference on a cascade-reached table, `SQL20254N` delete cycle) are emulated by the driver: the key is created `NOT ENFORCED` with `<key>_SN_DEL`, `_SN_INS` and `_SN_UPD` triggers; an orphan fails with SQLSTATE `7F503`, not `23503`. Migrations keep `nullOnDelete()`. Emulated today: `core_taxonomies.parent_id`, `cms_comments.parent_id`, `mes_machine_sources.active_config_id`. Limits: not race-proof, parent key updates unchecked, introspection reports `NOT ENFORCED` and `NO ACTION`, and `dropForeign()` must drop the key or its triggers stay inoperative. `Db2SetNullForeignKeyTest` proves the emulation on `core_taxonomies.parent_id`.
- Unique keys over nullable columns are unique indexes with `EXCLUDE NULL KEYS`: a single nullable column takes any number of NULLs, a compound key with NULL beside a value is compared. Live unique keys use `live_key`.
- `timestamp` is `TIMESTAMP(0)`; `date` and `immutable_date` casts are stored as `Y-m-d` on every driver (`StoresDatesInApplicationTimezone`, applied by `Overrides\Model`, `Overrides\Pivot` and `User`); JSON path keys are bare; `whereJsonContains` and `whereJsonLength` do not work yet; `truncate()` must be the first statement of a transaction (`SQL0428N`, `25001`); the DSN carries `IgnoreWarnings=1`; `->change()` is not supported.
- `pdo_odbc` (like Oracle) returns integer columns as strings: a model with `$incrementing = false` and integer columns compared strictly need an `integer` cast.
- A dropped column leaves the table reorg-pending (`SQL0668N` reason code 7): the driver follows `dropColumn()` (consecutive drops of one blueprint once) with `CALL SYSPROC.ADMIN_CMD('REORG TABLE ...')`, which commits the open unit of work, so a `down()` that drops columns is not atomic on LUW. The `ALTER COLUMN ... SET NOT NULL` of `UsernameBackfill` keeps its own REORG.
- The `is_deleted` triggers of `MigrateUtils` are a blueprint command (`Database\BlueprintStatements`) and the validity indexes plain blueprint indexes, so both run after their columns exist with or without a migration transaction. The triggers run as prepared statements: verified on LUW, not yet on Db2 for i.
- A Db2 connection resolves whatever its name and whenever it is declared: the driver registers its resolvers by driver name (copies such as `db:copy`'s `<name>__copy_source` included).

## Built-in abstractions used by other modules

Core exposes reusable primitives for module authors:

- UI/resource helpers (`HasTable`, `HasRecords`, `HasSlug`, `HasActivation`, `SortableTrait`). A sortable record is created last whatever position it carries (`sort_when_creating`); a writer that owns the order, such as an import mirroring its source, calls `keepPositionWhenCreating()` on the instance to create it at the position it set.
- Data lifecycle traits (`HasVersions`, `SoftDeletes`, `HasLocks`, `HasOptimisticLocking`, `HasApprovals`, `HasValidity`).
- Translation primitives (`HasTranslations`, `HasTranslatedDynamicContents`, `LocaleContext`, `LocaleScope`).
- Dynamic-entity primitives (`Entity`, `Preset`, `Presettable`, `Field`, `DynamicEntity`).
- CRUD request DTOs and `CrudService`/`AuthorizationService`/`AclResolverService`.
- Searchable trait + `SchemaDefinition` + `ISearchEngine`/`IReranker`/`ISearchPlanner`/`IQueryIntentParser`.
- Tags (`Tag`, the `HasTags` trait with its `Taggable` contract, `TagTypeRegistry`): see *Tags* above.
- Graph providers and traversal services (`GraphService`, `GraphTraversal`, `GraphProviderInterface`, `GraphProviderRulesInterface`).
- Geocoding contracts and providers (`IGeocodingService`, `NominatimService`, `GoogleMapsService`).
- Tabular exporters (`TabularCsvExporter`, `TabularPdfExporter`) — serialize an explicit `{key, label, format?}` column spec plus a row iterable to CSV or a minimal self-contained PDF, sharing one column contract. `TabularPdfExporter`'s PDF plumbing is `protected` so a module exporter with a custom row layout can extend it instead of duplicating the byte-offset bookkeeping (ERP's `ReportPdfExporter` does this).
- Settings infrastructure and module activation.
- Laraplate's version. `version()` answers the `version` of Core's own `composer.json`, wherever Core is installed: the version of Laraplate is Core's. The host application's `composer.json` is not read, since an application need not declare a version and the development host declares none. Swagger's `appVersion`, the GELF `application_version` and the documentation pages read it.
- Trait contracts. Three traits require their interface, declared with `@phpstan-require-implements`, so a model that uses the trait must also say `implements`: `HasTranslations` requires `ITranslatableModel`, `HasVersions` requires `IVersionedModel` (`getVersioning()`, `getVersionStrategy()`, `getVersionUserId()`), and `Search\Traits\Searchable` requires `ISearchableModel`, which extends `IEmbeddableModel` and carries the Scout methods callers use (`search()`, `makeSearchableUsing()`, `toSearchableArray()`, `getLastIndexedTimestamp()`). Code that works on any model asks for the contract (`instanceof IVersionedModel`, `class-string<Model&ISearchableModel>`) instead of probing with `method_exists()`. The traits supply the methods; the `implements` line is what the analyser and the callers read. The app tests `TranslatableModelsImplementTheContractTest`, `VersionedModelsImplementTheContractTest` and `SearchableModelsImplementTheContractTest` fail for a model that uses a trait without its contract.
- Migration helpers (`MigrateUtils`): timestamps, soft deletes (`is_deleted` is a generated column: STORED on PostgreSQL, MySQL, MariaDB and SQLite, a persisted computed column on SQL Server, whose grammar ignores `storedAs()` (a SQL Server database created before that change keeps a plain `bit` with no default and an always-null `is_live`, and needs a rebuild: no migration converts it), VIRTUAL on Oracle, which has no other kind; on Db2 a plain column kept by a `BEFORE INSERT` and a `BEFORE UPDATE` trigger, the latter `BEFORE UPDATE OF deleted_at` on LUW, both dropped with the column), locks and validity columns per driver; `dropTimestamps()` removes their indexes before their columns and `is_deleted` before `deleted_at`, and `dropPrefixIndex()` undoes `prefixIndex()`, search indexes, and `liveUniqueIndex($table, $columns, $name)`, a unique key over the rows that are not soft-deleted. Use it for a business key on a soft-deleted table: `unique([..., 'deleted_at'])` does not constrain live rows, because `deleted_at` is null on all of them and a null makes a row distinct. PostgreSQL and SQLite get a partial index, SQL Server a filtered one, Oracle a function-based index, MySQL and MariaDB a stored `is_live` column (1, or null when deleted) added to the key, Db2 a `live_key` column (0 when live, the row id when deleted) kept by two triggers and added to a plain unique index. Call it after `Schema::create()`.
- Oracle millisecond columns. yajra/laravel-oci8 compiles every `dateTime()` as a DATE, which holds whole seconds and refuses a value with a fraction (ORA-01830), and sets the session's `NLS_TIMESTAMP_FORMAT` without a fraction. Core wraps the `oracle` connection resolver (`Laraplate\Core\Database\Oracle\OracleConnectionResolver`, installed where Core registers the oci8 driver, before any connection opens): migrations compile with `OracleSchemaGrammar`, so a `dateTime($column, $precision)` with a precision above 0 is a `timestamp(p)` (a `dateTime()` without one stays a DATE, the other engines compile what they did), and the session's `NLS_TIMESTAMP_FORMAT` is `YYYY-MM-DD HH24:MI:SS.FF3`. Under it Oracle reads a timestamp string with up to three fraction digits or none, refuses more digits, and prints three: a `timestamp(0)` (the `timestamps()` and `softDeletes()` columns) reads as `2026-01-02 10:11:12.000`, which Eloquent parses as it parses any date, while a DATE prints no fraction, so raw values of the two compare as text only on their first 19 characters. DATE columns keep `NLS_DATE_FORMAT`. A fraction written to a `timestamp(0)` is rounded, as on MySQL and PostgreSQL; SQL Server compiles a `timestamp(0)` as a `datetime`, which keeps the fraction, and SQLite keeps the text. A connection's own `sessionVars` or `session` entry for `NLS_TIMESTAMP_FORMAT` still wins, so a connection configured from yajra's `config/oracle.php`, packaged or published with `vendor:publish --tag=oracle`, keeps whole seconds: its `sessionVars` set `NLS_TIMESTAMP_FORMAT` to `YYYY-MM-DD HH24:MI:SS`. Drop that key from the connection's `sessionVars` and `session`, or set it to `YYYY-MM-DD HH24:MI:SS.FF3`. With `skip_session_vars` yajra sets no session variable, the grammar still compiles `timestamp(p)`, and the database's own format (`DD-MON-RR HH.MI.SSXFF AM` on a stock instance) refuses Laravel's date strings; remove the key or set the format on the database. `InstallPreflight::warnings()` warns about both on the default connection when MES is installed, and `laraplate:install` prints the warning without stopping. Two Oracle connections with the same credentials share one session, because the driver's `oci_connect()` caches it unless the connection's `options` set `cached` to `false`: the session variables set last apply to both, so a second connection configured from yajra's file turns the default connection's format back to whole seconds. The grammar is set on the connection instance, so a clone (`Connection::__clone()`) compiles with yajra's grammar again; nothing clones a connection today. Accepted costs on Oracle: a model with the default `$dateFormat` reads a `timestamp(0)` value (`...12.000`) through the fallback of `HasAttributes::asDateTime()`, a failed `createFromFormat()` and then `Date::parse()`, on every read of `created_at`, `updated_at` and `deleted_at`; and `db:copy` passes date strings through, so a copy from Oracle into SQLite stores `2026-01-02 10:11:12.000` as text, which a `where()` on the whole second no longer matches, and a copy of Db2 for i's six fraction digits into an Oracle timestamp is refused (ORA-01830). A model that writes milliseconds (`$dateFormat = 'Y-m-d H:i:s.v'`, the MES machine data models) needs every date column it writes to be a `dateTime($column, 3)` or a `timestamp()`: Oracle refuses the fraction in a DATE. On Db2 a `dateTime()` is a `timestamp` (IBM i: precision 6, the given one ignored; LUW: the given precision), with `default current_timestamp` when not nullable, so the milliseconds are kept there too.
- Engine-portable writes. `InsertIfMissing` (`Laraplate\Core\Database`) inserts a row unless its unique key already holds one, and says whether it did: the engine's insert-or-ignore where the grammar compiles one, a check and an insert in a transaction (retried on a deadlock) on SQL Server and Db2, whose grammars have none. Use it instead of `insertOrIgnore()`, which fails on SQL Server and on easi-power's Db2 gateway grammar and, on Oracle, raises on a row that differs from the existing one. easi-power's Db2 query builder emulates `insertOrIgnore()` by an insert that falls back to rows one at a time on a unique violation, so it works on Db2 LUW; `InsertIfMissing` still runs its own check there, because the Db2 grammars compile no insert-or-ignore. `HasSequenceColumn` is for a model whose table has a `sequence` column: the Oracle driver would read that value as the name of the key's sequence (ORA-02289). `SequenceColumnModelsTest` fails for a model with the column and without the trait. `HasInsertTrigger` is for a model whose table has an insert trigger that writes a row with an identity key, as the presets one does: pdo_sqlsrv reads the new key with `@@IDENTITY`, which then names the trigger's row, so on SQL Server the model reads `SCOPE_IDENTITY()` in the batch of its insert. A NULL `SCOPE_IDENTITY()`, as an INSTEAD OF trigger gives, throws a `LogicException` instead of giving the model key 0; under `pretend()` the model gets no key. `permission:refresh` diffs the stored permission names in PHP: a `whereNotIn()` over every name would pass SQL Server's 2100 bound parameters with all modules on. Each stored row is decided for its own guard and deleted by its key. A stored name that differs from a generated one only by letter case or trailing blanks stays when the exact spelling is not stored for the same guard: a case-insensitive collation (MySQL, MariaDB, SQL Server) matched it when the command looked for the permission, so it is that permission. A delete by name would also take, on such a collation, the exact spelling of another guard.

When building new module features, reuse these primitives instead of re-implementing lifecycle logic.

## Core command catalog (developer operations)

### Identity, permissions, approvals

- `auth:create-user`
- `auth:reset-password` — search a user by email or username, confirm, then either type a new password (blank generates and prints one; the remember token is rotated, API tokens are kept) or send the password reset email through the `users` password broker. Service accounts are refused.
- `permission:refresh`
- `approvals:check-pending`

### Licenses

- `auth:licenses`: shows the licenses grouped by expiry, each group `perpetual` (no expiry), `active` or `expired`, then renews, adds or closes them.
- `auth:free-all-licenses`
- `auth:free-expired-licenses`

### Personal data

- `privacy:export {subject} --user=<key>`: exports the personal data of one subject (`user:12`, `crm_contact:7`) to a zip under `storage/app/privacy-exports`, reading as the user named by `--user`. `PersonalDataRegistry` (a Core singleton filled by each module's provider) holds, per model, a `PersonalDataMap`: the personal `columns` with their `PersonalDataStrategy` (`Clear`, `Replace`, `Keep` with a reason), the relation `paths` that lead to more of the subject's rows and the media `files` collections. `PersonalDataExporter` writes `data.json` (subject, rows by path, files, `skipped`) and the files; a path whose model the user may not `select`, or that has no map, is skipped and named in `skipped`. One `core_privacy_exports` row records who exported whom and when, with no personal value. History and search indexes are not exported. `Tests\Integration\Architecture\PersonalColumnsAreClassifiedTest` fails when a column named like a name, email, phone, address, birth date, tax code or IP is neither classified nor in its reasoned allowlist.

### Locking and concurrency

- `model:lock-refresh`
- `model:lock-sweep {--limit=1000}`
- `model:locked-add {model} {--namespace=}` / `model:locked-remove {model} {--namespace=}`
- `model:optimistic-lock-add {model} {--namespace=}` / `model:optimistic-lock-remove {model} {--namespace=}`

### Soft delete lifecycle

- `model:clear-expired`
- `versions:purge-deleted`: removes the snapshots of records deleted for good older than `hard_deletes.expiration_days`
- `model:soft-deletes-add`
- `model:soft-deletes-remove`: when the table has rows in the bin (`deleted_at` set or `is_deleted` true), asks
  before anything else and changes nothing on a refusal (no record, trait, migration or setting); confirmed, it
  deletes those rows for good through the model (`SoftDeletes\TrashedRowsPurger`: each row force deleted on its own,
  so `forceDeleted` runs and its media and embeddings leave), removes the trait, writes the migration and deletes the
  `soft_deletes.enabled.{table}` setting: a setting left for a feature the model no longer has would let an
  administrator switch on something that does nothing. The migration runs the same purge before it drops the
  columns, for rows a worker still running the old class moved to the bin in between (through the table's model when
  the application still has one, with a plain delete otherwise). That purge runs at deploy, on the production bin, with
  no confirmation there and the model's events (media and embeddings removed): the confirmation was the one given when
  the command ran. On a database whose migrations run inside a transaction (PostgreSQL), a failed migration rolls the
  rows back, but not the files the events already deleted.
- `model:soft-deletes-refresh`

### Version history

- `versions:compact {--older-than=} {--keep=} {--model=} {--id=} {--snapshot} {--dry-run}`: compacts the history of live
  records at a cut-off chosen per record, by age or by count (exactly one of the two); see *Compacting the history*.
- `versions:check-anchors {--model=}`: lists the live records whose history does not start from a complete anchor, and
  fails when it lists any.
- `versions:recover {model} {id}`: recovers a record deleted for good from its snapshot.

### Translation and translatable conversion

- `make:model-translatable`
- `make:translation`
- `lang:check-translations`

### Static analysis

- `models:declare-columns {--module=*} {--from=} {--dry-run}`: writes an `@property` tag for each column of each model's table into the model's own class docblock, with the type ide-helper infers from the schema and the casts (a column cast to `decimal` is declared `numeric-string`). It runs `ide-helper:models --nowrite` by name, or reads the file given with `--from`, so it imports nothing from ide-helper, a development dependency. It keeps every existing docblock line and every column tag already written by hand, adds only the missing ones, and writes on the topmost model that owns a shared table (`Taxonomy`, `Entity`, `Preset`, `Presettable`) instead of on each subclass. Run it against the development database once a migration adds a column, then read the diff: from then on the tags are maintained by hand. With `--module`, the app models are left out; without it, only the app models are written.

### Dynamic entities

- `model:create-entity {entity?} {--module=} {--content-model}`: creates an entity and its default `standard` preset, with the chosen fields, in a module that defines its own `Entity` model (CMS, ERP). The module comes from `--module`, or is the only one installed, or is chosen at the prompt; Core names no module, and the preset model is the module's own, resolved by `Entity::presets()`.

### Environment

- `env:fill {--file=} {--example=}`: aligns a `.env` with `.env.example` after an update. Missing = a name of the example (active or commented) with no active line in the `.env`; an empty `NAME=` is defined, a commented line is not. A `suggest` prompt autocompletes the missing names (an empty answer ends the loop; a name that is not missing is refused and asked again), then the value is asked (default: the example value; hint: the comments above it; masked prompt for names with an underscore-separated word `KEY`, `SECRET`, `PASSWORD`, `PASS`, `TOKEN` or `CREDENTIAL`, `AWS_ACCESS_KEY_ID` included) and appended at once through `Support\Env\EnvFile` (atomic, keeps the file mode and line endings, quotes values Dotenv would read differently, never rewrites other lines). On exit, after a write to the application's own `.env`, it offers `config:clear` and `config:cache` through `Contracts\RefreshesConfigCache` (bound to `Support\Env\ConfigCacheRefresher`; the default answer is yes in production). `--no-interaction`, or no terminal on standard input, writes nothing and exits `1`. `EnvFile::write()` follows a symlink to its target, works on the content the file has at that moment, checks every filesystem call (no PHP warning can escape with the value in its trace) flushes the temporary file to the disk before the rename (a plain file only), compares the bytes written, and keeps the mode and, for a superuser, the owner; a quoted example value that runs over several lines offers no default; an answer equal to the default offered writes the example's own text (`EnvFile::appendRaw()`). A value is never printed or logged.

### Inspector and dynamic schema cache

- `inspector:warm`
- entity cache clear via CRUD route (`cache-clear/{entity}`)

### API docs

- Swagger generation command (module-specific command wiring in Core console)

### Filament scaffolding

- `filament:make-resources {module?}` — scaffolds Filament resources for Eloquent models in `App` (default) or a **custom** module. Official Laraplate modules (`laraplate_owned` in `module.json`, or composer `getlaraplate/lara*` fallback) are rejected. Pivot / MorphPivot models are skipped. Existing resource files: interactive overwrite prompt; under `--no-interaction`, skip and continue the batch. Always passes Filament `--generate` so form schemas and table domain columns come from DB inspect; table stubs pass generated columns into `HasTable`’s `$columns` callback while stripping trait-owned grezzi (`created_at`/`updated_at`/`deleted_at`, `valid_from`/`valid_to`) at generate + runtime. Generated table / form / list-page classes inject Core (or module-local) `HasTable` / `HasForm` / `HasRecords`, and generated create / edit pages inject `HasCloseOrCancelFormAction`, and generated resources of a soft-deleted model inject `OpensDeletedRecords`, via permanent ClassGenerator container rebinds. App resources are discovered by `LaraplatePanelProvider` under `app/Filament/{Resources,Pages}`.
- `HasForm::configureForm($schema)` — call as `return self::configureForm($schema->components([...]));`. For models implementing `IDynamicContentModel` (the ones that use `HasDynamicContents`), prepends Entity → Preset selects (`dehydrated(false)`) and a required hidden `presettable_id` resolved from `Preset::activePresettable()`. Domain forms must not submit `entity_id` as the save key; `entity_id` is synced when `presettable_id` is set.

## How to use Core capabilities correctly

### For product/admin teams

- Every Filament list built on `HasTable::configureTable()` carries two toolbar buttons: **Reload** re-queries the rows keeping page, sort and filters; **Clear all filters** removes every removable filter plus the global and per-column searches, and overwrites the filters persisted in session. Relation managers that build their table without `configureTable()` do not get them.
- The list of a sortable model can be reordered by drag or with the row buttons, by who holds the `update` permission of the table: without it the list does not offer it and the server does not accept it. The row filters of the user's ACLs are not applied, as in the lists and the edit pages of the backoffice. The positions are written with one query, so no model event runs: no version, no approval, no lock check, no reindexing. A table that calls `reorderable()` without `configureTable()` must add its own `authorizeReorder()`.
- Create and edit pages stay on the record after saving (Filament's default). Their grey form button is the way out: it reads **Close** while the form matches what was last loaded or saved, and **Cancel** once something is unsaved, flipping back to **Close** after a save. The check is the one behind the panel's unsaved-changes alert, so it needs `unsavedChangesAlerts()` on the panel; without it the button keeps Filament's plain "Cancel". Every create/edit page carries `HasCloseOrCancelFormAction`; `tests/Feature/Filament/ResourceFormPagesCloseOrCancelTest.php` fails for a page that forgets it.
- The page of a deleted record opens for who reads the list (`select`) and holds the `restore` or the `forceDelete` permission of its table, unless a policy refuses both on that record; for anybody else it is not found. It is there to look, to restore and to delete for good: **Restore** and **Delete for good** in its header each follow their own permission. Filament's own ways to write are closed: the form is disabled and has no save button, a save is refused before anything is written, the relation managers are read-only, and opening the page takes no lease. The server decides it from the record it loads, not from the state of the page. Once the record is restored, from the page or by somebody else, the same page goes on as for a live record: the form is filled again and the lease taken. The list shows deleted records only through its filter.
  - A lock held by somebody else refuses the restore and the delete for good, and a freeze refuses them to everybody: the page, and a list with `HasRecords`, say who holds the record. Who deletes a record from its page leaves the lease with it, see `RECORD_LOCKING_USER.md`.
  - Resource: the trait `Filament\Utils\OpensDeletedRecords`, on every Core resource whose model has a bin and that has a page per record (fields, ACL, cron jobs, roles, users, settings, media, tags) and in what the resource generator writes. For a deleted record `canEdit()` and `canView()` answer whether the user may restore it or delete it for good; for a live one nothing changes. A deleted setting is restored only, never deleted for good from the panel.
  - Page: create and edit pages have it from `HasCloseOrCancelFormAction` (`KeepsDeletedRecordsReadOnly`). An edit page without that trait must not use a resource with `OpensDeletedRecords`: it would open and save. A page must not declare its own `callHook()`, `getFormActions()` or `defaultForm()`, nor a `save()` that does not call the parent's, nor call `->disabled()` on the root schema: each of them replaces a part of the rule. To change the save button, override `getSaveFormAction()`.
  - Relation manager: the trait `Filament\Utils\IsReadOnlyForDeletedOwner`. A manager without it is left out of the edit page of a deleted record; a view page shows it, read-only only as far as Filament makes it so.
  - What a module writes by itself is not closed and must ask for the record: an `Action::make()` inside the form or in the header of the page, on an edit page as on a view page; in a relation manager with the trait, an `Action::make()`, a `BulkAction::make()` and an editable column. In a relation manager add `->visible(fn (): bool => ! $this->isReadOnly())` to an action, and `->disabled(fn (): bool => $this->isReadOnly())` to a column.
  - `tests/Feature/Filament/DeletedRecordPagesTest.php` fails for a Core resource, page or relation manager that forgets its trait. Filament's `withoutGlobalScopes([SoftDeletingScope::class])` does nothing here, because Eloquent removes a scope by its class name and the models carry `CustomSoftDeletingScope`.
- Manage users/roles/ACL/settings in Filament resources. The ACL form edits `filters` as JSON in a code editor (the nested `FiltersGroup` shape, validated by `Rules\QueryBuilder` before save) and `sort` as a repeater of property/direction rows; the list orders by `priority` descending.
- Use approval queues and preview when moderation is enabled.
- Keep module activation and runtime settings under change-control.
- Super-admins see a Filament topbar environment badge; click it for App + installed module Composer versions (disabled modules appear muted). A Debug Mode badge appears when production runs with debug enabled.

### For API/front-end teams

- Use `/crud` with permission-aware query behavior.
- `/api/v1` answers `403` until the `expose_api` setting is on. It then runs as the anonymous user, or as the owner of a bearer token; an invalid token is `401` and never falls back to anonymous. A denied permission is `401` for the anonymous user and `403` for an authenticated one. A relation you request but may not read is refused; a `method` column the model does not declare in `crudComputedDependencies()` is `400`. A detail answer declares partial relations in `meta.relations.{name}.hidden`. See [API_ACCESS_CONTROL.md](API_ACCESS_CONTROL.md).
- Use `/crud/graph/expand`, `/crud/graph/search`, and `/crud/graph/stats` when clients need graph-shaped entity data; request relations explicitly unless a module provider defines defaults.
- Handle lock/version conflicts explicitly in UX (retry/reload patterns).
- Consume Swagger docs generated by Core as source of API contract.

### For module developers

- Prefer Core lifecycle traits over custom ad-hoc implementations.
- Use settings groups for runtime switches when behavior must be configurable per table/module.
- Reuse inspector-driven metadata and avoid hardcoded schema assumptions.
- Ask `IModuleNamespaceResolver` for a module's namespace or for the module of a class; never join a root and a module name by hand (see `MODULE_NAMESPACES_DEVELOPER.md`).
- Declare every column of a new model as an `@property` tag (`@property-read` for a column the model never writes) in its class docblock, or run `models:declare-columns --module=<Name>`. Relations, relation counts and accessors are not declared: Larastan reads them from the methods. Translatable fields (`getTranslatableFields()`) are declared like columns, so their reads are typed. PHPStan checks column names passed as strings (`where()`, `pluck()`, `create()`) against these tags, and the app test `ModelsDeclareTheirColumnsTest` fails for a column with no tag or a tag that names nothing the model has. A model that uses `HasTranslations`, `HasVersions` or `Searchable` also declares the trait's contract (see Built-in abstractions).

## Locking

Full treatment in `RECORD_LOCKING_USER.md` and `RECORD_LOCKING_DEVELOPER.md`. In short: a lock carries
two axes, an owner (`locked_user_id`) and a deadline (`locked_until`). An owned lock is a **lease**
when it expires and a **hold** when it does not; an ownerless one is a **freeze**, meaning nobody may
write. Expiry is evaluated on read, so a lapsed lock is free at once and `model:lock-sweep` is only
housekeeping. Leases are taken by opening an edit form and cost no permission beyond `update`; holds
and freezes need `lock`, and releasing somebody else's lock needs `unlock`, deliberately a separate
permission.

The guard (`LockedModelSubscriber`) is on by default and refuses writes from anybody but the holder.
It has no acting user outside a request, so queues and console commands cannot write to a leased
record unless they say so with `Locked::withoutGuard()`. A model whose lock was never meant to cover
everything states that instead through `attributesWritableWhileLocked()`, empty by default: a write
confined to the attributes it lists goes through for any caller, one that strays outside them does
not.

The platform already supports runtime toggles for soft deletes and versioning per table. A similar
runtime toggle for locking (`locking_{table}`) is under evaluation to provide parity, with strict
safeguards to avoid accidental concurrency regressions.

## Troubleshooting quick guide

- Permission mismatch despite role assignment: refresh permissions and verify ACL chain/inheritance.
- Unexpected missing records: check soft-delete scopes and preview mode.
- Revert/rollback confusion: verify version strategy (`DIFF` vs `SNAPSHOT`) for the table.
- Concurrent update failures: inspect lock status and `lock_version` mismatch path.
- Dynamic entity metadata stale: warm or clear inspector caches.
- API docs outdated: regenerate Swagger/OpenAPI and verify version merge outputs.
- Translation fallback not kicking in: check `LocaleContext::isFallbackEnabled()` and confirm the default-locale translation row exists.

## Releases

Releases are cut by the maintainers with private tooling; do not bump versions or edit `CHANGELOG.md` by hand.

## FAQ prompts for RAG

- How do ACL filters merge when a user has multiple roles?
- How does a request to `/api/v1` get authenticated, and what does the anonymous user hold? (See `API_ACCESS_CONTROL.md`.)
- How do personal API tokens and service accounts work, and what limits a token's abilities?
- What is the difference between record lock and optimistic lock in Core?
- How do I rollback a record to a previous version?
- How can I disable soft deletes for one specific table at runtime?
- How are pending approvals previewed before final approval?
- How does module activation through settings work?
- How do I regenerate and publish Swagger docs after route changes?
- How do license checks affect login for normal users versus superadmins?
- How do I create a temporary user account with `valid_from` / `valid_to` on `users`?
- What is the difference between `User::isExpired()`, `isScheduled()`, and `isDraft()`?
- Should login providers check `User::isValid()` for time-boxed accounts?
- How do I convert an existing model to translation-table architecture?
- How do I find the namespace of a module, and how do I upgrade an installation from the `Modules` root to `Laraplate`?
- How do I put tags on a model of my module, and how do I register a tag type?
- What is the difference between `core/tags` and `cms/tags`, and which permission do they need?
- How do I upgrade an installation whose tags were in the CMS?
- What should I clear when dynamic entity metadata looks outdated?
- When is `Presettable.fields_snapshot` updated and how do related rows migrate?
- How do `IReranker` / `ISearchPlanner` / `IQueryIntentParser` interact with the AI module?
- Why does `Place` exclude `geolocation` from version snapshots?
