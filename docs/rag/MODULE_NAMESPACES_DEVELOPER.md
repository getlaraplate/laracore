---
module: core
audience: developer
---
# Module namespaces: the two roots, the resolver, the vendor layout and the legacy alias

<!-- rename-module-namespace: skip-file -->

Laraplate's eight modules live under the `Laraplate` root namespace: `Laraplate\Core`, `Laraplate\CMS`,
`Laraplate\AI`, `Laraplate\ERP`, `Laraplate\MES`, `Laraplate\SAO`, `Laraplate\Shop` and `Laraplate\CRM`. Until
the rename they lived under `Modules`, Nwidart's default root. This page says how code finds the namespace of a
module, what enforces it, how code finds a module installed under `vendor/`, and what keeps old class names
loadable. To upgrade an existing installation, read
`Modules/Core/docs/UPGRADING_TO_LARAPLATE_NAMESPACE.md`.

## The two roots

| Laraplate's | The application author's |
|---|---|
| `Laraplate\*` | `App\*` in `app/`, and `Modules\*` for the author's own Nwidart modules |

- Only the root changed. Module names, table prefixes, configuration keys, class names, package names and routes
  are the same as before.
- `config('modules.namespace')` stays `Modules` (`config/modules.php`). It is the root `module:make` gives the
  author's generated modules, and it is not where Laraplate's modules are.
- A module's root is the one its own `composer.json` declares. Laraplate's modules map `Laraplate\<Name>\` to
  `app/`; an application module keeps whatever it declares, usually `Modules\<Name>\`.
- An application module may be named like a Laraplate one, for example its own `Shop` under the `Modules` root
  while Laraplate's Shop is not installed. Its classes stay its own: nothing aliases or rewrites them.

## The resolver

`Laraplate\Core\Contracts\IModuleNamespaceResolver` answers every question about where a module's code lives in
the namespace tree. `Laraplate\Core\Support\ModuleNamespaceResolver` implements it. `CoreServiceProvider` binds it
as a singleton before any module provider registers, because every module provider derives its own namespaces
through it. The base `ModuleServiceProvider::register()` binds the same singleton with `singletonIf()`, and so does
Core, so an application module that registers before Core finds it too.

```php
public function rootOf(string $module): string;

public function classIn(string $module, string $relative): string;

public function moduleOfClass(string $class): ?string;

public function moduleOfPath(string $path): ?string;
```

| Method | Answers |
|---|---|
| `rootOf()` | The namespace root of a module, without a trailing separator. It reads the `psr-4` prefix that the module's `composer.json` maps to the app folder (`modules.paths.app_folder`, default `app/`), whether the prefix maps to that one folder or to a list that holds it. With no such entry, or no `composer.json`, it falls back to `config('modules.namespace')` followed by the studly module name. |
| `classIn()` | A class name relative to the root of a module, as a fully qualified name without a leading separator. |
| `moduleOfClass()` | The installed module (enabled or not) whose root is the longest prefix of the class, or `null`. A leading separator on the class is ignored. |
| `moduleOfPath()` | The installed module whose directory contains the path, or `null`. The path need not exist. |

```php
use Laraplate\CMS\Models\Content;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;

$resolver = app(IModuleNamespaceResolver::class);

$resolver->rootOf('CMS');                                                 // 'Laraplate\CMS'
$resolver->classIn('CMS', 'Models\Content');                              // 'Laraplate\CMS\Models\Content'
$resolver->moduleOfClass(Content::class);                                 // 'CMS'
$resolver->moduleOfPath(base_path('Modules/CMS/app/Models/Content.php')); // 'CMS'
$resolver->rootOf('Inventory');                                           // 'Modules\Inventory' when not installed
```

Roots, class lookups and the module directories `moduleOfPath()` compares are memoised in the instance. They are
facts about the installed code, not about a request, so a long-lived worker shares them across requests. A root is
memoised under the name of the installed module, so `rootOf('cms')` and `rootOf('CMS')` give the same answer.
`ModuleNamespaceResolver::flush()` forgets everything; Core calls it when Nwidart fires `modules.<name>.created`
(`module:make`) or `modules.<name>.deleted`. Nwidart fires nothing when its repository only rescans, so a module
folder copied in by hand is seen by the next process.

The helpers are thin callers of the resolver:

- `class_module($class)` returns `moduleOfClass()`, or `App` when no installed module owns the class. The table
  prefix of a model (`HasPrefixedTableName`) comes from it, so table names did not change with the rename.
- `file_module($file)` returns `moduleOfPath()`, or `App`.
- Both return `App` while no resolver is bound yet, without throwing: the GELF log processors call them for every
  record, also before Core has registered.
- `models()` and `controllers()` build the namespace of each module's folders with
  `Laraplate\Core\Support\ModuleClassNames::classFromPath()`.

`ModuleClassNames` holds the two derivations built on the resolver:

- `classFromPath($module, $path, $name = '')`: the class a folder of a module holds, or the folder's namespace. The
  configured app folder is dropped from the start of the path and every other segment is studly-cased: `app/Models`
  gives `{root}\Models`, `database/seeders` gives `{root}\Database\Seeders`. The module providers name their
  providers, components and commands with it, `module:seed` its seeder, `models()` and `controllers()` their
  namespaces, and the approval notifications the models of each enabled module.
- `counterpartOfCoreClass($module, $coreClass)`: the class that holds, in a module or in `App`, the place a Core class
  holds under Core's root, such as the module's own `Models\Pivot\Presettable` of a concrete preset.

### The rule: no module namespace built from a string

No code spells a module namespace by hand. Ask the resolver: `classIn($module, 'Models\Entity')`, not a string
that joins a root, a module name and a folder. Compare `moduleOfClass($class)` with a module name, not the first
segment of the class with a root. A root written into code is wrong for one of the two roots.

### The architecture gate

`Modules/Core/tests/Unit/Architecture/ModuleNamespaceLiteralsTest.php` enforces the rule. It parses the PHP files
under `app/`, `database/`, `routes/` and `config/` of the host and of every `Modules/*`, and fails with the file
and the literal for:

- a string literal, interpolated strings included, whose value contains a root followed by an escaped separator
  (`Modules\\` or `Laraplate\\`, the form a regular expression uses);
- a string literal with no whitespace whose value starts with `Modules\` or `Laraplate\`;
- a bare `'Modules'` or `'Laraplate'` compared with `===`, `!==`, `==` or `!=`, on either side, or used as a `case`
  of a `switch`, a condition of a `match` arm or an element of the haystack of `in_array()`: a namespace split on its
  separator and compared segment by segment is the same hand-built namespace.

It does not flag a `::class` constant, text with spaces (console output, a generated `use` line) or
`base_path('Modules')`. Two files may spell a root: the resolver itself and `LegacyModuleNamespace`. A file carrying
the skip-file marker in its first 20 lines is not scanned for literals.

A second test in the same file scans the same folders and fails on a string literal whose whole value is
`modules.namespace`, in any file but the resolver. A longer string that contains it is not matched. That check
ignores the marker.

The gate does not scan `tests/` or generator stubs. A bare root as the needle of `in_array()` or inside any other
function's arguments is not flagged.

## The vendor layout

In an application Laraplate's modules live in `vendor/getlaraplate/<package>`, found by the module scan of
`config/modules.php` (`base_path('vendor/getlaraplate/*')`). In the development host they are submodules under
`Modules/`. Two assumptions fail in `vendor/`: that every module sits under `Modules/`, and that the directory name
is the module name. The directory is `laracore`, the module is `Core`. Code that must work in both layouts follows
three rules.

### Names come from `module.json`

- A module's name is the `name` of its `module.json`, never the name of its directory.
- Paths come from the module repository (`module_path()`, `Module::getPath()`), never from
  `base_path('Modules/<Name>')` or `config('modules.paths.modules')`. That setting is where the application's own
  modules go.
- `ModuleDatabaseActivator::getAllModulesNames()` reads the names from the repository's `getModuleJsonFiles()`,
  which is safe while the activator is built, in both the `database` and the `multi` mode. A module without a row
  in the `modules` table counts as disabled, so a directory name there would disable every vendor module after the
  first migration.
- `moduleOfPath()` of the resolver tells whether a file belongs to a Laraplate module before any `/vendor/` test:
  `ComputedColumnGuard`, `ListCommand` and AI's documentation prefix use it.
- `Laraplate\Core\Filament\Support\ModuleFilamentPlugins::forEnabledModules()` gives one instance of every
  `*Plugin.php` in the Filament folder of each enabled module. Coolsam's own plugin discovery globs `Modules/` and is
  switched off (`filament-modules.auto-register-plugins` false). The Core panel registers these plugins, and so
  does an application panel that calls the method.

`Modules/Core/tests/Support/UsesVendorLayoutFixture.php` points the scan at a fixture module whose directory,
`tests/Stubs/VendorLayout/vendor/getlaraplate/laraprobe`, differs from its module name, `Probe`. The tests under
`Modules/Core/tests/Feature/VendorLayout/` use it.

### The write guard

A file written into `vendor/` is lost on the next `composer update`. `Laraplate\Core\Support\ModuleWriteGuard`:

- `isInsideVendor(string $path): bool` is true when the path, existing or not, has a `vendor` directory among its
  segments below the application root. The nearest existing parent is resolved with `realpath` first, so a
  symlinked or relative path is judged by where it really is. An application inside a directory called `vendor` is
  still writable.
- `assertWritable(string $path): void` throws `Laraplate\Core\Exceptions\ModuleNotWritableException`, whose message
  names the module and says to copy or extend the class in the application.

Every generator that writes into a module calls it on each target before its first write: `make:translation`,
`make:model-translatable`, `make:model`, `model:locked-add`, `model:soft-deletes-add`, `model:soft-deletes-remove`,
`models:declare-columns` and `lang:check-translations`. The command exits non-zero with the message and writes
nothing. `filament:make-resources` keeps its own refusal of Laraplate's modules. An application module under
`Modules/` stays writable.

### Swagger documents

`Laraplate\Core\Support\SwaggerDocumentPaths`:

| Method | For `App` | For a module in `Modules/` | For a module in `vendor/` |
|---|---|---|---|
| `write($module)` | `resources/swagger/App-swagger.json` | the module's `resources/swagger/<Name>-swagger.json` | the application's `resources/swagger/<Name>-swagger.json` |
| `read($module)` | the application file | the application copy when it exists, else the module's own | the application copy when it exists, else the document the module ships |

`swagger_doc_path($module)` returns `read()`. `laravel-swagger:generate` writes to `write()` and compares with
`read()`. The documents committed in the module repositories keep shipping and stay readable. Only generation into
`vendor/` moves to the application, so the development host keeps committing its documents in the modules.

## The legacy alias

Old class names survive the rename in places no migration can reach: jobs already on a queue, `failed_jobs`, cached
objects, sessions and published configuration that names a class. `Laraplate\Core\Support\LegacyClassAutoloader`
loads an old `Modules\<Name>\...` class as an alias of its `Laraplate\<Name>\...` counterpart, on demand.

- `CoreServiceProvider::register()` appends it to the autoload stack, after every other loader, so it runs only for
  a name nothing else could load. It is lazy: nothing is aliased at boot. It is the first thing Core registers,
  before it loads the configured user model to check it.
- It acts only on a name that starts with `Modules\` and whose next segment is one of the eight Laraplate module
  names. The module must be Laraplate's: `LegacyModuleNamespace::appliesTo()` is false for a module whose
  installed root is still under `Modules`, for example an application module named like a Laraplate one, or a
  Laraplate name with no installed module.
- It aliases the new name only when a class, interface, trait or enum of that name exists. `class_alias()` makes the
  old name the same class as the new one, so `instanceof` and type hints work. `get_class()` and `::class` give the
  new name.
- One loader per process: registering it again replaces the loader a previous application registered. It holds no
  container: at each lookup it reads `LegacyModuleNamespace` from the current container, so it keeps no old
  application reachable.
- A class needed before Core's provider registers cannot be aliased. One such case breaks the boot of an upgraded
  installation: the activator classes of `config/modules.php`, which Nwidart builds before any module provider. A
  user model (`auth.providers.users.model`) that extends, implements or uses a Core class by its old name boots,
  because the loader is registered before the user class is checked.
- An alias cannot restore the private properties of a serialized object. PHP keys a private property by the class
  that declares it (`\0Modules\Core\Jobs\Sync\0id`); once the old name is an alias, that key matches no property and
  the property stays uninitialized. Queued commands are therefore rewritten, see below; cached objects and sessions
  are not, and the upgrade guide has them flushed.
- The alias goes in a later major version. Code and configuration must move to the new names; the alias only
  covers data written before the upgrade.

### LegacyModuleNamespace

`Laraplate\Core\Support\LegacyModuleNamespace` holds the map between the two roots and is shared by the autoloader
and by the data migrations.

- `NAMES` lists the eight Laraplate module names, `OLD_ROOT` is `Modules`, `NEW_ROOT` is `Laraplate`. Both roots
  are constants built into patterns at runtime, so the scripted rename finds no namespace literal to rewrite.
- `appliesTo(string $module): bool` is true for one of the eight names whose installed root no longer starts with
  `Modules\`.
- `forward(string $value): string` rewrites every old class name in a value to the new one; `backward()` is its
  inverse. Only the names `appliesTo()` accepts change.
- Three separator spellings are rewritten: one backslash (a plain value), two (a JSON string) and four (a JSON
  string inside a JSON string, such as a versioned attribute holding JSON). The separator after the module name
  must repeat the one after the root, and the root must not end a longer name.
- A value carrying PHP-serialized data is returned unchanged, in both directions: a longer name would break the
  length prefix of its token and make the value unreadable. Such a value is recognised by a token `a:`, `O:`, `C:`,
  `E:`, `s:` or `S:` followed by a length and a colon, at the start of the value or right after `{`, `;` or a double
  quote (`carriesSerializedData()`). That also catches a serialized command inside a JSON queue payload.
- `appliesToAny(): bool` is true while at least one Laraplate module has left the old root; with none, there is
  nothing to rewrite anywhere.

`Laraplate\Core\Database\StoredClassNameRewriter` applies `forward()` and `backward()` to a string column or, row
by row, to a JSON column. The Core, CMS and ERP migrations `2026_12_19_100000_rename_stored_*_class_names` use it
for the columns of their own tables. The upgrade guide lists the columns. `forward()` and `backward()` return the
number of rows changed; `forwardJson()` and `backwardJson()` return a `StoredDocumentsRewrite` with the rows
changed (`changed`) and the documents left whole because a part of them looks serialized (`skippedSerialized`). The
Core migration logs a warning for each JSON column with such documents.

### Queued commands

A command queued before the rename names its classes under the old root, the keys of its private properties
included. `Laraplate\Core\Overrides\CallQueuedHandler` extends Laravel's `CallQueuedHandler`, and
`CoreServiceProvider` binds it in Laravel's place. The queue resolves the handler from the container for every
`Illuminate\Queue\CallQueuedHandler@call` job, on every driver (sync, database, Redis and Horizon, SQS), and for
`failed()`; a retried row of `failed_jobs` goes through the same path. Its `getCommand()` passes the serialized
command, after decryption for an encrypted job, through `Laraplate\Core\Support\LegacySerializedPayload::forward()`
before `unserialize()`.

`LegacySerializedPayload` walks the serialize format token by token, not with a pattern on the raw text:

- it rewrites the class of `O:`, `C:` (data kept as it is) and `E:` tokens, the class part of private property keys
  (`\0<class>\0<name>`; the protected marker `\0*\0` stays), and `s:` or `S:` strings, keys included, that are a
  whole class name, such as the class `SerializesModels` keeps for a model. Text that only mentions a name is kept,
  and a string is never parsed as nested serialized data, so a signed closure keeps its signature;
- it rewrites only what `LegacyModuleNamespace::forward()` would, so an application module named like a Laraplate one
  keeps its names;
- it recomputes every length prefix in bytes, and writes a rewritten `S:` string back as `s:`;
- anything it cannot parse in full, trailing bytes included, comes back unchanged, so `unserialize()` behaves as it
  did before; while no Laraplate module has left the old root it changes nothing.

`queue:retry` itself also unserializes the command, to read `retryUntil()` before it pushes the job again; that read
does not go through the handler. The job then runs through the handler as above.

The later jobs of a `Bus::chain` travel inside the first job as serialized strings, and Laravel unserializes them
outside the handler when it dispatches the next link. A chain queued before the deploy therefore loses the private
state of its later links. Drain chains before the deploy.

The rows in `jobs` and `failed_jobs` keep their old names; only the command a worker takes is rewritten. Draining
the queues before the deploy is still the simplest path.

## The skip-file marker

A file that contains the text `rename-module-namespace: skip-file` in its first 20 lines is left alone by:

- `scripts/rename-module-namespace.php` in the host, the scripted text replacement that did the rename;
- `tests/Unit/NoLegacyModuleNamespaceTest.php`, which runs that script in dry-run mode over the host and its modules
  and expects `0 files changed, 0 replacements`;
- the literal scan of the architecture gate.

Why it exists. Some files must name old classes as data: the tests of the alias, of the rewriter and of the
migrations, the table of the gate's own test, the script and its test, the upgrade guide and this page. Without the
marker the script would rewrite that data and change what those files test or say, and the residual test would fail
on them.

The cost: the script skips the whole file, so the `namespace`, `use` and `::class` references of a marked file to
Laraplate classes are kept by hand. Mark only a file that must hold old names. In PHP the marker is a comment,
`// rename-module-namespace: skip-file`; in Markdown, an HTML comment. Put it at the top: further down, as in this
section, the text is only a mention and the file is scanned and rewritten like any other.

## FAQ prompts for RAG

- How do I get the namespace of a module's models folder?
- Which module does a class belong to, and why does `class_module()` return `App`?
- Why does the architecture gate fail on a string that starts with a namespace root?
- Why does `config('modules.namespace')` still say `Modules`?
- Does a job queued before the rename still run after it, with its private properties?
- Why must the cache and the sessions be flushed when the queues need not be?
- What does the `rename-module-namespace: skip-file` marker do?
- Is an application module named like a Laraplate module affected by the rename?
- Why is a module's name read from `module.json` and not from its directory?
- Why does a generator refuse to write into a module under `vendor/`?
- Where does `laravel-swagger:generate` write the document of a module installed by Composer?
