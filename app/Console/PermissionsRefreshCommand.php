<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use function class_uses_trait;
use function config;
use function models;
use function user_class;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Laraplate\Core\Authorization\PermissionManifest;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Locking\Traits\HasLocks;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Concerns\HasValidity;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Overrides\Command;
use Laraplate\Core\Services\Translation\Definitions\ITranslated;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Versioning\NeverVersionedModels;
use Override;
use ReflectionClass;
use Throwable;

final class PermissionsRefreshCommand extends Command
{
    /**
     * The guards every permission is created for, same names on each. The first one is the
     * stack's default guard and the only one whose creation messages carry no guard label.
     *
     * @var list<string>
     */
    private const array GUARDS = ['web', 'api'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    #[Override]
    protected $signature = 'permission:refresh { --p|pretend : prevent changes }';

    /**
     * The console command description.
     *
     * @var string
     */
    #[Override]
    protected $description = 'Refresh the Permission table with inspected rules <fg=green>(⚡ Laraplate\Core)</fg=green>';

    /**
     * Models the enabled modules keep out of generation, read once from the manifest.
     *
     * @var list<class-string>
     */
    private array $excluded_models = [];

    /**
     * @var array<int,string>
     */
    private static array $MODELS_BLACKLIST = [
        Version::class,
        Modification::class,
        DynamicEntity::class,
        License::class,
        ModelEmbedding::class,
        Pivot::class,
        ITranslated::class,
    ];

    /**
     * Whether a model is deliberately kept out of permission generation by the core list or the
     * `permission.models_blacklist` setting: an entity with no permission by design (modifications,
     * versions, licenses, pivots, translations). The models a module manifest excludes are not counted:
     * they have no permission because their reads go through a dedicated route, not by design of the
     * permission scheme.
     */
    public static function isOutsidePermissionScheme(string $model): bool
    {
        /** @var list<class-string> $config_blacklist */
        $config_blacklist = config('permission.models_blacklist', []);

        return self::matchesBlacklist($model, array_merge(self::$MODELS_BLACKLIST, $config_blacklist));
    }

    /**
     * Whether soft deletes belong in this model's vocabulary at all.
     *
     * `delete` and `restore` are the soft-delete pair on this CRUD surface: the delete
     * endpoint authorizes against `forceDelete` and destroys the row, while `delete`
     * gates the inactivate operation and `restore` the activate one. A model that
     * cannot be soft-deleted has neither operation, so it gets neither name.
     *
     * The condition used to read `! usesTrait || $instance->softDeletesEnabled ?? true`,
     * which PHP parses as `(! usesTrait || $instance->softDeletesEnabled) ?? true`,
     * because `??` binds looser than `||`. An OR never yields null, so the fallback was
     * dead, the property arm was inverted, and reading a private property from out here
     * would have been an error rather than a default. The model is asked instead.
     *
     * The `soft_deletes_{table}` setting is deliberately not consulted, for the same
     * reason locking's is not: it is a runtime switch, and a switch must not destroy
     * grants and ACLs by cascade.
     *
     * @param  class-string<Model>  $model
     */
    public static function canBeSoftDeleted(string $model): bool
    {
        if (! class_uses_trait($model, SoftDeletes::class)) {
            return false;
        }

        $instance = new ReflectionClass($model)->newInstanceWithoutConstructor();

        // The trait checked above is Laravel's, which Core's own soft deletes build on.
        // A model carrying only Laravel's has no word of its own to give.
        if (! method_exists($instance, 'softDeletesEnabledInCode')) {
            return true;
        }

        /** @var bool|null $in_code */
        $in_code = $instance->softDeletesEnabledInCode();

        return $in_code ?? true;
    }

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $quiet_mode = $this->option('quiet');
        $pretend_mode = $this->option('pretend');

        // Drop stale persistent discovery (e.g. Media moved CMS → Core) but keep
        // in-memory injections used by tests via HelpersCache::setModels().
        HelpersCache::forgetPersistentModels();

        $all_models = models();
        $user_class = user_class();

        $common_permissions = [
            ActionEnum::Select,
            ActionEnum::Insert,
            ActionEnum::Lock,
            ActionEnum::Unlock,
            ActionEnum::Update,
            ActionEnum::Delete,
            ActionEnum::ForceDelete,
            ActionEnum::Restore,
            ActionEnum::Approve,
            // ActionEnum::Disapprove,
            ActionEnum::Publish,
            // ActionEnum::Unpublish,
            ActionEnum::History,
            ActionEnum::Revert,
        ];

        $changes = false;
        $all_permissions = [];

        /** @var class-string<Permission> $permission_class */
        $permission_class = config('permission.models.permission');
        $permission_model = new $permission_class();
        $connection = $permission_model->getConnection();

        // Resolved here and nowhere else: the manifest exists for this command, so
        // the container binding stays unbuilt for the whole HTTP lifecycle.
        $manifest = app(PermissionManifest::class);
        $this->excluded_models = $manifest->excludedModels();

        // A module may claim a generic verb as a domain operation of its own:
        // `approve` on an ERP return order is a domain step, not the approval
        // workflow the trait provides. Dropping it here because the model lacks
        // the trait, and recreating it from the manifest a moment later, would
        // take its grants and ACLs down with it.
        $declared_permissions = $manifest->names();

        if ($pretend_mode) {
            $this->info('Running in pretend mode, no changes will be made');
            $this->newLine();
        }

        $connection->beginTransaction();

        foreach ($all_models as $model) {
            if (! is_string($model)) {
                continue;
            }

            if (! $this->modelClassExists($model)) {
                continue;
            }
            $need_bypass = $this->checkIfBlacklisted($model);

            if ($need_bypass) {
                if (! $quiet_mode) {
                    $this->line(sprintf("Bypassing '%s' class", $model));
                }

                continue;
            }

            $reflection = new ReflectionClass($model);

            if (! $reflection->isSubclassOf(Model::class)) {
                continue;
            }

            $instance = $reflection->newInstance();

            // Models without an explicit connection live on whatever `database.default`
            // resolves to, which changes per environment. Naming their permissions after
            // the resolved driver ("mysql.…") would make the same permission unmatchable
            // elsewhere, so the convention pins them to the literal `default` prefix,
            // exactly as PermissionName does for every runtime check.
            $connection_name = $instance->getConnectionName() ?? 'default';
            $table = $instance->getTable();
            $permission_class::flushEventListeners();

            $found_rows = $permission_class::query()->where(['connection_name' => $connection_name, 'table_name' => $table])->get(['name', 'guard_name']);

            /** @var array<int,string> $found_permissions */
            $found_permissions = $found_rows->pluck('name')->unique()->values()->all();

            /** @var array<string,array<int,string>> $found_by_guard */
            $found_by_guard = $found_rows->groupBy('guard_name')->map(static fn (Collection $rows): array => $rows->pluck('name')->all())->all();
            $new_model_suffix = $found_permissions !== [] ? ' for new model ' . $model : '';

            foreach ($common_permissions as $permission) {
                $permission_name = PermissionName::build($connection_name, $table, $permission->value);
                $all_permissions[] = $permission_name;

                // permessi di cancellazione logica
                if (($permission === ActionEnum::Delete || $permission === ActionEnum::Restore) && ! self::canBeSoftDeleted($model)) {
                    if (! in_array($permission_name, $declared_permissions, true) && in_array($permission_name, $found_permissions, true) && $permission_class::query()->where('name', $permission_name)->delete()) {
                        if (! $quiet_mode) {
                            $this->line(sprintf("<fg=red>Deleted</> '%s' permission", $permission_name));
                        }

                        $changes = true;
                    }

                    continue;
                }

                // permessi di blocco record
                if (($permission === ActionEnum::Lock || $permission === ActionEnum::Unlock) && ! $this->canBeLocked($model, $instance)) {
                    if (! in_array($permission_name, $declared_permissions, true) && in_array($permission_name, $found_permissions, true) && $permission_class::query()->where('name', $permission_name)->delete()) {
                        if (! $quiet_mode) {
                            $this->line(sprintf("<fg=red>Deleted</> '%s' permission", $permission_name));
                        }

                        $changes = true;
                    }

                    continue;
                }

                // permessi di approvazione
                if ($permission === ActionEnum::Approve && ! class_uses_trait($model, HasApprovals::class)) {
                    if (! in_array($permission_name, $declared_permissions, true) && in_array($permission_name, $found_permissions, true) && $permission_class::query()->where('name', $permission_name)->delete()) {
                        if (! $quiet_mode) {
                            $this->line(sprintf("<fg=red>Deleted</> '%s' permission", $permission_name));
                        }

                        $changes = true;
                    }

                    continue;
                }

                // The history and its revert belong to a model versioned in code. The `versioning.strategy.{table}`
                // setting is a runtime switch and is not read here, as for locking: dropping the permission when it is
                // off would take every grant down with it (D26, D27).
                if (($permission === ActionEnum::History || $permission === ActionEnum::Revert) && ! $this->canBeVersioned($model)) {
                    if (! in_array($permission_name, $declared_permissions, true) && in_array($permission_name, $found_permissions, true) && $permission_class::query()->where('name', $permission_name)->delete()) {
                        if (! $quiet_mode) {
                            $this->line(sprintf("<fg=red>Deleted</> '%s' permission", $permission_name));
                        }

                        $changes = true;
                    }

                    continue;
                }

                // permessi di pubblicazione
                if ($permission === ActionEnum::Publish && ! class_uses_trait($model, HasValidity::class)) {
                    if (! in_array($permission_name, $declared_permissions, true) && in_array($permission_name, $found_permissions, true) && $permission_class::query()->where('name', $permission_name)->delete()) {
                        if (! $quiet_mode) {
                            $this->line(sprintf("<fg=red>Deleted</> '%s' permission", $permission_name));
                        }

                        $changes = true;
                    }

                    continue;
                }

                if ($this->ensureForEveryGuard($permission_class, $permission_name, $found_by_guard, 'permission', $new_model_suffix, $quiet_mode)) {
                    $changes = true;
                }
            }

            if ($model === $user_class) {
                // solo per gli utenti aggiungo l'impersonificazione
                $permission_name = PermissionName::build($connection_name, $table, ActionEnum::Impersonate->value);
                $all_permissions[] = $permission_name;

                if ($this->ensureForEveryGuard($permission_class, $permission_name, $found_by_guard, 'permission', $new_model_suffix, $quiet_mode)) {
                    $changes = true;
                }
            }

            gc_collect_cycles();
        }

        // Domain operations Core cannot infer: posting an invoice, releasing a
        // production order, overriding a workflow. Each module declares its own.
        $permission_class::flushEventListeners();

        foreach ($manifest->names() as $permission_name) {
            $all_permissions[] = $permission_name;

            if ($this->ensureForEveryGuard($permission_class, $permission_name, null, 'declared permission', '', $quiet_mode)) {
                $changes = true;
            }
        }

        // mappare classi (commentato perché i modelli creati su file system verrebbero eliminati durante un deploy)
        // Permission::firstOrCreate(['name' => 'map_model'], ['name' => 'map_model']);
        // eliminare cache di un modello (commentato perché da decidere in che modo renderla fattibile)
        // Permission::firstOrCreate(['name' => 'flush_cache'], ['name' => 'flush_cache']);

        // Only the verbs this command owns are pruned. A permission name can also
        // come from data a user typed — `sao_workflow_transitions.required_permission`
        // is a free-text column checked with `Gate::allows()` — and deleting one of
        // those would silently forbid the transition forever. Anything whose
        // operation segment this command does not generate is left where it is.
        $managed_operations = array_map(
            static fn (ActionEnum $action): string => $action->value,
            [...$common_permissions, ActionEnum::Impersonate],
        );

        // Compared in PHP, not with whereNotIn(): with every module on there are more names than the 2100 parameters
        // SQL Server binds in one statement. Each row is decided for its own guard and deleted by its key. A
        // case-insensitive collation (MySQL and MariaDB `_ci`, SQL Server's default) let firstOrCreate() above take a
        // stored name that differs from a kept one only by letter case or trailing blanks for that guard, and created
        // none: such a row is the kept permission of its guard and stays. Where the kept spelling is stored for the
        // guard too, as a case-sensitive engine stores it, the other spelling is an orphan. A delete by name would
        // also take, on such a collation, the kept spelling of another guard.
        $kept = array_flip($all_permissions);
        $kept_by_folded_name = [];

        foreach ($all_permissions as $permission_name) {
            $kept_by_folded_name[self::foldedName($permission_name)] = $permission_name;
        }

        /** @var list<array{id: int|string, name: string, guard: string}> $stored_rows the name and guard columns are strings */
        $stored_rows = $permission_class::query()->toBase()->get(['id', 'name', 'guard_name'])
            ->map(static fn (object $row): array => ['id' => $row->id, 'name' => $row->name, 'guard' => $row->guard_name])
            ->all();
        $stored = [];

        foreach ($stored_rows as $row) {
            $stored[$row['guard']][$row['name']] = true;
        }

        $to_be_deleted = array_values(array_filter(
            $stored_rows,
            static function (array $row) use ($kept, $stored, $kept_by_folded_name, $managed_operations): bool {
                $name = $row['name'];

                if (isset($kept[$name])) {
                    return false;
                }

                $kept_spelling = $kept_by_folded_name[self::foldedName($name)] ?? null;

                if ($kept_spelling !== null && ! isset($stored[$row['guard']][$kept_spelling])) {
                    return false;
                }

                $operation = mb_substr($name, (int) mb_strrpos($name, '.') + 1);

                return in_array($operation, $managed_operations, true);
            },
        ));

        if ($to_be_deleted !== []) {
            foreach (array_chunk(array_column($to_be_deleted, 'id'), 500) as $chunk) {
                $permission_class::query()->whereKey($chunk)->delete();
            }

            $changes = true;

            if (! $quiet_mode) {
                foreach ($to_be_deleted as $row) {
                    $this->info(sprintf("Deleted '%s' permission", $row['name']));
                }
            }
        }

        if (! $changes && ! $quiet_mode) {
            $this->newLine();
            $this->info('No changes needed');
        }

        if (! $pretend_mode) {
            $connection->commit();
        } else {
            $connection->rollBack();
        }
    }

    /**
     * A permission name as a case-insensitive, PAD SPACE collation compares it.
     */
    private static function foldedName(string $name): string
    {
        return mb_strtolower(mb_rtrim($name, ' '));
    }

    /**
     * @param  list<string>  $blacklist
     */
    private static function matchesBlacklist(string $model, array $blacklist): bool
    {
        return array_any($blacklist, fn (string $blacklisted): bool => $model === $blacklisted || is_subclass_of($model, $blacklisted));
    }

    /**
     * Make a permission exist once for every guard in {@see self::GUARDS}, same name on each.
     *
     * Existing does not mean granted: the twin on another guard starts with no role attached.
     * Only the default guard keeps the historical message, the others name their guard.
     *
     * @param  class-string<Permission>  $permission_class
     * @param  array<string,array<int,string>>|null  $found_by_guard  Names already known per guard; null looks each one up.
     * @return bool Whether a permission was created.
     */
    private function ensureForEveryGuard(
        string $permission_class,
        string $permission_name,
        ?array $found_by_guard,
        string $kind,
        string $suffix,
        bool $quiet_mode,
    ): bool {
        $created = false;

        foreach (self::GUARDS as $guard) {
            if ($found_by_guard !== null && in_array($permission_name, $found_by_guard[$guard] ?? [], true)) {
                continue;
            }

            $permission = $permission_class::query()->firstOrCreate(
                ['name' => $permission_name, 'guard_name' => $guard],
            );

            if (! $permission->wasRecentlyCreated) {
                continue;
            }

            if (! $quiet_mode) {
                $guard_label = $guard === self::GUARDS[0] ? '' : $guard . ' ';
                $this->line(mb_rtrim(sprintf("<fg=green>Created</> '%s' %s%s %s", $permission_name, $guard_label, $kind, $suffix)));
            }

            $created = true;
        }

        return $created;
    }

    /**
     * Whether locking belongs in this model's vocabulary at all.
     *
     * The trait puts the columns on the table and the optional `locksEnabled` property
     * is the model's own last word on them. The `lock_{table}` setting is deliberately
     * not consulted here: it is a runtime switch, and dropping the permission when it
     * is off would take every grant and every ACL written on that name down with it,
     * leaving the roles to be rebuilt by hand the day somebody switches locking back
     * on. {@see \Laraplate\Core\Locking\Locked::usesHasLocks()} reads the setting at
     * the point of use, which is where a runtime switch belongs.
     *
     * @param  class-string<Model>  $model
     */
    private function canBeLocked(string $model, Model $instance): bool
    {
        if (! class_uses_trait($model, HasLocks::class)) {
            return false;
        }

        /** @var bool|null $in_code */
        $in_code = $instance->locksEnabledInCode();

        return $in_code ?? true;
    }

    /**
     * Whether the model keeps a history at all: it has `HasVersions` and is not one of the models never versioned
     * (translations, comments, ratings).
     *
     * @param  class-string<Model>  $model
     */
    private function canBeVersioned(string $model): bool
    {
        return class_uses_trait($model, HasVersions::class) && ! NeverVersionedModels::includes($model);
    }

    private function checkIfBlacklisted(string $model): bool
    {
        return self::isOutsidePermissionScheme($model) || self::matchesBlacklist($model, $this->excluded_models);
    }

    /**
     * Autoload may emit a Warning (converted to ErrorException by Laravel) when a
     * cached FQCN points at a moved/deleted file — treat that as "missing".
     */
    private function modelClassExists(string $model): bool
    {
        try {
            return class_exists($model);
        } catch (Throwable) {
            return false;
        }
    }
}
