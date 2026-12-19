---
module: core
audience: developer
---
# Module namespaces: the two roots, the resolver and the legacy alias

Laraplate's eight modules live under the `Laraplate` root namespace: `Laraplate\Core`, `Laraplate\CMS`,
`Laraplate\AI`, `Laraplate\ERP`, `Laraplate\MES`, `Laraplate\SAO`, `Laraplate\Shop` and `Laraplate\CRM`. Until
the rename they lived under `Modules`, Nwidart's default root. This page says how code finds the namespace of a
module, what enforces it, and what keeps old class names loadable. To upgrade an existing installation, read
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
through it.

```php
public function rootOf(string $module): string;

public function classIn(string $module, string $relative): string;

public function moduleOfClass(string $class): ?string;

public function moduleOfPath(string $path): ?string;
```

| Method | Answers |
|---|---|
| `rootOf()` | The namespace root of a module, without a trailing separator. It reads the `psr-4` prefix that the module's `composer.json` maps to the app folder (`modules.paths.app_folder`, default `app/`). With no such entry, or no `composer.json`, it falls back to `config('modules.namespace')` followed by the studly module name. |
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

Roots and class lookups are memoised in the instance. They are facts about the installed code, not about a
request, so a long-lived worker shares them across requests.

The helpers are thin callers of the resolver:

- `class_module($class)` returns `moduleOfClass()`, or `App` when no installed module owns the class. The table
  prefix of a model (`HasPrefixedTableName`) comes from it, so table names did not change with the rename.
- `file_module($file)` returns `moduleOfPath()`, or `App`.
- `models()` and `controllers()` build the namespace of each module's folders with `classIn()`.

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
- a bare `'Modules'` or `'Laraplate'` compared with `===`, `!==`, `==` or `!=`, on either side: a namespace split on
  its separator and compared segment by segment is the same hand-built namespace.

It does not flag a `::class` constant, text with spaces (console output, a generated `use` line) or
`base_path('Modules')`. Two files may spell a root: the resolver itself and `LegacyModuleNamespace`. A file carrying
the skip-file marker is not scanned for literals.

A second test in the same file scans the same folders and fails on a string literal whose whole value is
`modules.namespace`, in any file but the resolver. A longer string that contains it is not matched. That check
ignores the marker.

The gate does not scan `tests/` or generator stubs, and it does not see a root inside `switch`, `match` or
`in_array()`.

## The legacy alias

Old class names survive the rename in places no migration can reach: jobs already on a queue, `failed_jobs`, cached
objects, sessions and published configuration that names a class. `Laraplate\Core\Support\LegacyClassAutoloader`
loads an old `Modules\<Name>\...` class as an alias of its `Laraplate\<Name>\...` counterpart, on demand.

- `CoreServiceProvider::register()` appends it to the autoload stack, after every other loader, so it runs only for
  a name nothing else could load. It is lazy: nothing is aliased at boot.
- It acts only on a name that starts with `Modules\` and whose next segment is one of the eight Laraplate module
  names. The module must be Laraplate's: `LegacyModuleNamespace::appliesTo()` is false for a module whose
  installed root is still under `Modules`, for example an application module named like a Laraplate one, or a
  Laraplate name with no installed module.
- It aliases the new name only when a class, interface, trait or enum of that name exists. `class_alias()` makes the
  old name the same class as the new one, so `instanceof` and type hints work. `get_class()` and `::class` give the
  new name.
- One loader per process: registering it again replaces the loader a previous application registered.
- A class needed before Core's provider registers cannot be aliased. Two such cases break the boot of an upgraded
  installation: a user model (`auth.providers.users.model`) that extends, implements or uses a Core class by its
  old name, because `CoreServiceProvider` loads the user class to check it before it registers the loader, and the
  activator classes of
  `config/modules.php`, which Nwidart builds before any module provider.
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
  length prefix of its token and make the value unreadable. Such a value is recognised by a token `a:`, `O:`, `C:`
  or `s:` followed by a length and a colon, at the start of the value or right after `{`, `;` or a double quote.
  That also catches a serialized command inside a JSON queue payload. Serialized values rely on the alias.

`Laraplate\Core\Database\StoredClassNameRewriter` applies `forward()` and `backward()` to a string column or, row
by row, to a JSON column. The Core, CMS and ERP migrations `2026_12_19_100000_rename_stored_*_class_names` use it
for the columns of their own tables. The upgrade guide lists the columns.

## The skip-file marker

A file that contains the text `rename-module-namespace: skip-file`, anywhere, is left alone by:

- `scripts/rename-module-namespace.php` in the host, the scripted text replacement that did the rename;
- `tests/Unit/NoLegacyModuleNamespaceTest.php`, which runs that script in dry-run mode over the host and its modules
  and expects `0 files changed, 0 replacements`;
- the literal scan of the architecture gate.

Why it exists. Some files must name old classes as data: the tests of the alias, of the rewriter and of the
migrations, the table of the gate's own test, the script and its test, the upgrade guide. Without the marker the
script would rewrite that data and change what those files test or say, and the residual test would fail on them.

The cost: the script skips the whole file, so the `namespace`, `use` and `::class` references of a marked file to
Laraplate classes are kept by hand. Mark only a file that must hold old names. In PHP the marker is a comment,
`// rename-module-namespace: skip-file`; in Markdown, an HTML comment.

## FAQ prompts for RAG

- How do I get the namespace of a module's models folder?
- Which module does a class belong to, and why does `class_module()` return `App`?
- Why does the architecture gate fail on a string that starts with a namespace root?
- Why does `config('modules.namespace')` still say `Modules`?
- Does a job queued before the rename still run after it?
- What does the `rename-module-namespace: skip-file` marker do?
- Is an application module named like a Laraplate module affected by the rename?
