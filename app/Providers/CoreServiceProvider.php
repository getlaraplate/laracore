<?php

declare(strict_types=1);

namespace Laraplate\Core\Providers;

use Barryvdh\LaravelIdeHelper\IdeHelperServiceProvider;
use BladeUI\Icons\Factory as IconFactory;
use Carbon\CarbonImmutable;
use Closure;
use Easi\DB2\Database\ReservedWords;
use Elastic\Client\ClientBuilderInterface;
use Elastic\Elasticsearch\Client as ElasticsearchClient;
use Filament\Commands\FileGenerators\Resources\Pages\ResourceCreateRecordPageClassGenerator;
use Filament\Commands\FileGenerators\Resources\Pages\ResourceEditRecordPageClassGenerator;
use Filament\Commands\FileGenerators\Resources\Pages\ResourceListRecordsPageClassGenerator;
use Filament\Commands\FileGenerators\Resources\ResourceClassGenerator;
use Filament\Commands\FileGenerators\Resources\Schemas\ResourceFormSchemaClassGenerator;
use Filament\Commands\FileGenerators\Resources\Schemas\ResourceInfolistSchemaClassGenerator;
use Filament\Commands\FileGenerators\Resources\Schemas\ResourceTableClassGenerator;
use Filament\Forms\Components\Toggle;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\Column;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Table;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Application as ArtisanApplication;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Connection;
use Illuminate\Database\Console\Migrations\StatusCommand as LaravelStatusCommand;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes as BaseSoftDeletes;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migrator as LaravelMigrator;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Console\RouteListCommand as LaravelRouteListCommand;
use Illuminate\Http\Request;
use Illuminate\Queue\CallQueuedHandler as LaravelCallQueuedHandler;
use Illuminate\Queue\Console\MonitorCommand as LaravelQueueMonitorCommand;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use Laraplate\Core\Actions\Cron\LoadActiveCronJobsAction;
use Laraplate\Core\ApplicationContent\ApplicationContentRetrievalProviderRegistry;
use Laraplate\Core\ApplicationContent\Contracts\ApplicationContentRetrievalProviderRegistryInterface;
use Laraplate\Core\Authorization\PermissionManifest;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Cache\CacheManager as CoreCacheManager;
use Laraplate\Core\Cache\Labels\CacheLabel;
use Laraplate\Core\Cache\Labels\CacheLabelIndexFactory;
use Laraplate\Core\Cache\Labels\LabelledCache;
use Laraplate\Core\Cache\Labels\MeasuredLabelIndex;
use Laraplate\Core\Cache\Labels\PendingLabelFlushes;
use Laraplate\Core\Console\PruneCacheLabelsCommand;
use Laraplate\Core\Console\PruneMediaDraftsCommand;
use Laraplate\Core\Console\PruneNotificationsCommand;
use Laraplate\Core\Console\PruneSearchQueryStatsCommand;
use Laraplate\Core\Console\WarmCacheCommand;
use Laraplate\Core\Contracts\BootSampler;
use Laraplate\Core\Contracts\ICacheLabelIndex;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Contracts\OutboxPublisher;
use Laraplate\Core\Contracts\RefreshesConfigCache;
use Laraplate\Core\Database\BlueprintStatements;
use Laraplate\Core\Database\SqlServer\SqlServerConnection;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Exceptions\ConfigurationException;
use Laraplate\Core\Filament\Generators\LaraplateResourceClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceCreateRecordPageClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceEditRecordPageClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceFormSchemaClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceInfolistSchemaClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceListRecordsPageClassGenerator;
use Laraplate\Core\Filament\Generators\LaraplateResourceTableClassGenerator;
use Laraplate\Core\Filament\LaraplatePanelProvider;
use Laraplate\Core\Filament\ResourceSchemaContributorRegistry;
use Laraplate\Core\Filament\Support\CoolsamResourceStandIn;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Filament\Utils\AttributeLabelResolver;
use Laraplate\Core\Filament\Utils\HiddenToggleHydrator;
use Laraplate\Core\Graph\Contracts\GraphProviderRegistryInterface;
use Laraplate\Core\Graph\Contracts\GraphToolGatewayInterface;
use Laraplate\Core\Graph\GraphProviderRegistry;
use Laraplate\Core\Graph\GraphToolGateway;
use Laraplate\Core\Helpers\ContentLocale;
use Laraplate\Core\Http\Controllers\DocsController;
use Laraplate\Core\Http\Middleware\AddContext;
use Laraplate\Core\Http\Middleware\ApplyDatabaseSettingsOverlay;
use Laraplate\Core\Http\Middleware\AuthenticateApiRequest;
use Laraplate\Core\Http\Middleware\LocalizationMiddleware;
use Laraplate\Core\Http\Middleware\PreviewMiddleware;
use Laraplate\Core\Import\Events\ImportSessionCompleted;
use Laraplate\Core\Import\Events\ImportSessionFailed;
use Laraplate\Core\Import\Importers\UserImporter;
use Laraplate\Core\Import\Support\EntityImporterRegistry;
use Laraplate\Core\Import\Support\ImportFailureReport;
use Laraplate\Core\Import\Support\ImportTargetResolver;
use Laraplate\Core\Inspector\SchemaInspector;
use Laraplate\Core\Install\LaraplateBootstrapServiceProvider;
use Laraplate\Core\Listeners\LogoutOtherDevicesListener;
use Laraplate\Core\Listeners\SendImportFinishedNotification;
use Laraplate\Core\Locking\Console\ModelLockSweepCommand;
use Laraplate\Core\Locking\LockAwareUserProvider;
use Laraplate\Core\Locking\Locked;
use Laraplate\Core\Locking\LockingSettingConfirmation;
use Laraplate\Core\Logging\SlowQueryLogger;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\Place;
use Laraplate\Core\Models\User as CoreUser;
use Laraplate\Core\Overrides\CallQueuedHandler;
use Laraplate\Core\Overrides\ContextualValidator;
use Laraplate\Core\Overrides\ListCommand as InternalListCommand;
use Laraplate\Core\Overrides\Migrator;
use Laraplate\Core\Overrides\ModuleServiceProvider;
use Laraplate\Core\Overrides\QueueMonitorCommand;
use Laraplate\Core\Overrides\RouteListCommand;
use Laraplate\Core\Overrides\StatusCommand;
use Laraplate\Core\Performance\BootTime;
use Laraplate\Core\Performance\SubprocessBootSampler;
use Laraplate\Core\Privacy\PersonalDataMap;
use Laraplate\Core\Privacy\PersonalDataRegistry;
use Laraplate\Core\Privacy\PersonalDataStrategy;
use Laraplate\Core\Search\Contracts\IProfileVectorIndex;
use Laraplate\Core\Search\DeferredSearchIndexing;
use Laraplate\Core\Search\Engines\ElasticsearchEngine;
use Laraplate\Core\Search\Engines\TypesenseEngine;
use Laraplate\Core\Search\OwnerAuthorizerRegistry;
use Laraplate\Core\Search\SearchableContributorRegistry;
use Laraplate\Core\Search\Support\ElasticClientBuilder;
use Laraplate\Core\Search\Support\OracleTextIndexes;
use Laraplate\Core\Search\Support\PgvectorProfileIndex;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\CronParameters;
use Laraplate\Core\Services\Crud\Aggregate\AggregateLimits;
use Laraplate\Core\Services\Crud\DomainActionRegistry;
use Laraplate\Core\Services\DatabaseConfigOverlay;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Services\DynamicEntityService;
use Laraplate\Core\Services\ModerationAdapterRegistry;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Services\SettingChangeConfirmations;
use Laraplate\Core\Services\SettingsCacheCoordinator;
use Laraplate\Core\Services\StubOutboxPublisher;
use Laraplate\Core\Services\TagTypeRegistry;
use Laraplate\Core\SoftDeletes\SoftDeletes;
use Laraplate\Core\SoftDeletes\SoftDeletesSettingConfirmation;
use Laraplate\Core\Support\Db2Drivers;
use Laraplate\Core\Support\DisplayTimezone;
use Laraplate\Core\Support\Env\ConfigCacheRefresher;
use Laraplate\Core\Support\Hierarchy\ClosureTableMaintainer;
use Laraplate\Core\Support\Hierarchy\DynamicEntityCascade;
use Laraplate\Core\Support\Hierarchy\OwnerCascade;
use Laraplate\Core\Support\Hierarchy\OwnerCascadeRegistry;
use Laraplate\Core\Support\LegacyClassAutoloader;
use Laraplate\Core\Support\LegacyModuleNamespace;
use Laraplate\Core\Support\ModuleNamespaceResolver;
use Laraplate\Core\Support\OwnerTimestamp;
use Laraplate\Core\Versioning\Contracts\VersionSetManagerInterface;
use Laraplate\Core\Versioning\Contracts\VersionWriterInterface;
use Laraplate\Core\Versioning\VersionActorResolver;
use Laraplate\Core\Versioning\VersionEpochs;
use Laraplate\Core\Versioning\VersioningSettingConfirmation;
use Laraplate\Core\Versioning\VersionSetManager;
use Laraplate\Core\Versioning\VersionWriter;
use Laravel\Fortify\Features;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Scout\EngineManager;
use Nwidart\Modules\Constants\ModuleEvent;
use Nwidart\Modules\Module as NwidartModule;
use Override;
use PDO;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Typesense\Client as TypesenseClient;
use Wotz\SwaggerUi\Http\Controllers\OpenApiJsonController;

/**
 * @property Application $app
 */
final class CoreServiceProvider extends ModuleServiceProvider
{
    #[Override]
    protected string $name = 'Core';

    #[Override]
    protected string $nameLower = 'core';

    /**
     * Boot the application events.
     *
     * @throws BindingResolutionException
     */
    public function boot(): void
    {
        parent::boot();

        BootTime::recordBootedAt($this->app);

        // HTTP requests get the overlay from ApplyDatabaseSettingsOverlay instead: a
        // long-lived worker boots once, so an overlay applied here would freeze
        // database-backed config for the whole process lifetime. Console commands have
        // no middleware pipeline, so they still need it at boot.
        if ($this->app->runningInConsole()) {
            $this->app->make(DatabaseConfigOverlay::class)
                ->applyFromDatabase($this->app->make(PerModelSettingResolver::class));
        }

        $this->configureFortifyFeatures();

        // Switching a table's versioning off deletes its edit history: the settings page asks first (D22).
        $this->app->make(SettingChangeConfirmations::class)->register($this->app->make(VersioningSettingConfirmation::class));
        // Switching a table's soft deletes off deletes the rows in its bin for good: the settings page asks first.
        $this->app->make(SettingChangeConfirmations::class)->register($this->app->make(SoftDeletesSettingConfirmation::class));
        // Switching a table's record locking off releases every lock of the table: the settings page asks first.
        $this->app->make(SettingChangeConfirmations::class)->register($this->app->make(LockingSettingConfirmation::class));

        $this->registerAuths();
        $this->registerMiddlewares();

        Password::defaults(function (): Password {
            $rule = Password::min(8)
                ->letters()
                ->mixedCase()
                ->numbers()
                ->symbols();

            if ($this->app->environment('testing')) {
                return $rule;
            }

            return $rule->uncompromised();
        });

        $this->configureCommands();
        $this->configureModels();
        $this->configureDates();
        $this->configureUrls();
        $this->configureFilamentDefaults();
        $this->registerModuleMacros();
        BlueprintStatements::register();
        $this->registerValidationOverrides();
        $this->registerCacheWarmOnBoot();
        $this->registerImportEntities();
        $this->registerImportListeners();
        $this->registerSlowQueryLog();
        $this->registerTaxonomyOwnerCascades();
        $this->registerPersonalData();
        $this->registerModuleChangeListeners();
        $this->registerInstallConfigTemplates();
    }

    /**
     * The database drivers, for an application where neither the bootstrap provider nor the host's early hook
     * registered them before the module repository. Where one did, each provider is registered already and Laravel
     * returns it without registering it again. {@see LaraplateBootstrapServiceProvider::registerDatabaseDrivers()}.
     */
    public function registerDatabaseDrivers(): void
    {
        LaraplateBootstrapServiceProvider::registerDatabaseDrivers($this->app);
    }

    /**
     * Registers the backoffice panel provider when `laraplate.panel.enabled` is true.
     *
     * The provider is `laraplate.panel.provider`, so an application can replace the panel with a subclass of
     * {@see LaraplatePanelProvider}; any other value throws an `InvalidArgumentException`. It runs from `register()`
     * after the configuration merge, the first moment the flag holds the application's value, and before any provider
     * boots, as Filament needs.
     */
    public function registerPanel(): void
    {
        if (config('laraplate.panel.enabled') !== true) {
            return;
        }

        $provider = config('laraplate.panel.provider', LaraplatePanelProvider::class);

        if (! is_string($provider) || ! is_a($provider, LaraplatePanelProvider::class, true)) {
            throw new InvalidArgumentException(sprintf(
                'The "laraplate.panel.provider" key must name %s or a subclass of it, %s given.',
                LaraplatePanelProvider::class,
                is_string($provider) ? '"' . $provider . '"' : get_debug_type($provider),
            ));
        }

        $this->app->register($provider);
    }

    /**
     * Register the service provider.
     *
     * @throws BindingResolutionException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    #[Override]
    public function register(): void
    {
        // Bound before parent::register(): every module provider, this one first, derives its namespaces through it.
        // Roots and class lookups are facts about installed code, not about a request: safe to share. The base
        // provider binds the same singleton when a module registers first, so the order does not matter.
        $this->app->singletonIf(IModuleNamespaceResolver::class, ModuleNamespaceResolver::class);

        // Queued jobs and cached values may still name a class by the old root of a Laraplate module, and so may an
        // application user model: registered before the user class is loaded below.
        // Each new application replaces the loader the previous one appended: one per process. The loader reads the
        // namespace map through the current container, so it keeps no application reachable.
        $this->app->singleton(LegacyModuleNamespace::class);
        $this->app->singleton(LegacyClassAutoloader::class, static fn (): LegacyClassAutoloader => LegacyClassAutoloader::throughContainer());
        $this->app->make(LegacyClassAutoloader::class)->register();
        // A command queued before the rename keys its private state by old class names: forward them before unserialize.
        $this->app->bind(LaravelCallQueuedHandler::class, CallQueuedHandler::class);

        // Before the panel discovers the resources of the modules, which extend the class it stands in for.
        CoolsamResourceStandIn::register();

        throw_unless(is_subclass_of(user_class(), CoreUser::class), ConfigurationException::class, 'User class is not ' . CoreUser::class);

        parent::register();

        Connection::resolverFor('sqlsrv', static fn (Closure|PDO $pdo, string $database, string $prefix, array $config): SqlServerConnection => new SqlServerConnection($pdo, $database, $prefix, $config));

        // A provider that booted earlier may already have opened the connection with Laravel's own class.
        if ($this->app->resolved('db')) {
            $this->app->make('db')->purge('sqlsrv');
        }
        $this->registerCacheManager();
        $this->registerCacheLabelIndex();

        $this->registerIconSet();

        $this->app->bind(OpenApiJsonController::class, DocsController::class);

        $this->app->register(FortifyServiceProvider::class);

        // After parent::register(), which merged config/laraplate.php over the application's own file.
        $this->registerPanel();

        // Scoped, not singleton: both services memoize hydrated models for the current
        // request only (Entity/Preset collections, DynamicEntity instances built from the
        // Request). A singleton would carry that data into the next request when the app
        // is served by a long-lived worker.
        $this->app->scoped(DynamicContentsService::class);
        $this->app->scoped(DynamicEntityService::class);

        // The content locale a reader picked (the backoffice), for this request or job only.
        $this->app->scoped(ContentLocale::class);

        // Remembers the owners touched in the open transactions of this request or job only.
        $this->app->scoped(OwnerTimestamp::class);

        // Carries the password from Attempting to Login within one request, and never past it.
        $this->app->scoped(LogoutOtherDevicesListener::class);

        $this->app->register(GeocodingServiceProvider::class);

        // Singleton so every module registering at boot writes into the same
        // instance the dispatcher later reads.
        $this->app->singleton(DomainActionRegistry::class);

        // Declared, not registered: no module pushes into this at boot, and nothing
        // in a request reads it. Binding it only names the class — `permission:refresh`
        // is what actually builds it, so an HTTP request never pays for the discovery.
        $this->app->singleton(PermissionManifest::class);

        // Singleton so every module registering its importable entities at boot
        // writes into the same registry the import framework later resolves from.
        $this->app->singleton(EntityImporterRegistry::class);
        $this->app->singleton(ImportTargetResolver::class);

        // Singleton so the import command and the Searchable hook share one run.
        $this->app->singleton(DeferredSearchIndexing::class);

        // Singleton so the import command and the importer it runs share one report per run.
        $this->app->singleton(ImportFailureReport::class);

        // Singleton so every module registering a searchable-document contributor
        // at boot writes into the same registry the Searchable trait resolves from.
        $this->app->singleton(SearchableContributorRegistry::class);
        $this->app->singleton(OwnerAuthorizerRegistry::class);

        // Singleton so every module registering an owner cascade into its hierarchy at boot writes into the
        // registry the owners' observer reads, and the pending reads of a delete outlive one observer call.
        $this->app->singleton(OwnerCascadeRegistry::class);

        // Singleton so every module registering what is personal data at boot writes into the registry the export reads.
        $this->app->singleton(PersonalDataRegistry::class);

        // Singleton so every module registering its tag types at boot writes into the registry the tags page reads.
        $this->app->singleton(TagTypeRegistry::class);

        // Singleton so every module registering a setting-change confirmation at boot
        // writes into the registry the settings edit page reads.
        $this->app->singleton(SettingChangeConfirmations::class);

        // Singleton so every module registering a Filament resource-schema
        // contributor at boot writes into the same registry a resource resolves from (M22).
        $this->app->singleton(ResourceSchemaContributorRegistry::class);

        $this->app->singleton(GraphProviderRegistryInterface::class, GraphProviderRegistry::class);
        $this->app->bind(GraphToolGatewayInterface::class, GraphToolGateway::class);
        $this->app->bind(RefreshesConfigCache::class, ConfigCacheRefresher::class);
        $this->app->singleton(
            ApplicationContentRetrievalProviderRegistryInterface::class,
            ApplicationContentRetrievalProviderRegistry::class,
        );
        $this->app->bind(OutboxPublisher::class, StubOutboxPublisher::class);
        $this->app->bind(BootSampler::class, SubprocessBootSampler::class);

        // Read from `core.aggregate.*` each time an aggregate engine is built: the constructor holds the values only.
        $this->app->bind(AggregateLimits::class, static fn (): AggregateLimits => AggregateLimits::fromConfig());

        $this->app->scoped(VersionSetManagerInterface::class, VersionSetManager::class);
        $this->app->scoped(VersionWriterInterface::class, VersionWriter::class);
        $this->app->scoped(VersionActorResolver::class);
        $this->app->singleton(SlowQueryLogger::class);
        // Per process on purpose: the shape of a root class is read at its first write, and a deploy that migrates
        // restarts the workers (D33).
        $this->app->singleton(VersionEpochs::class);

        // Register search clients
        $this->registerSearchClients();

        // Registration of custom search engines
        $this->registerSearchEngines();

        // Search contracts, the database engine and the fallbacks the AI module overrides.
        $this->app->register(SearchServiceProvider::class);

        $this->registerDatabaseDrivers();

        $this->registerMigrationOverrides();
        $this->registerConsoleCommandOverrides();
    }

    public function registerAuths(): void
    {
        // bypass all other checks if the user is super admin
        Gate::before(static fn (?CoreUser $user): ?true => $user instanceof CoreUser && $user->isSuperAdmin() ? true : null);

        // The pages of the backoffice ask the permission of the record: a rule of its own, after the one above.
        Gate::before(PanelAbilities::answer(...));

        Auth::provider('eloquent', static fn (Application $app, array $config): LockAwareUserProvider => new LockAwareUserProvider($app['hash'], $config['model']));
    }

    /**
     * Register commands in the format of Command::class.
     */
    protected function registerCommands(): void
    {
        $module_commands_subpath = config('modules.paths.generator.command.path');

        if (! is_string($module_commands_subpath) || $module_commands_subpath === '') {
            return;
        }

        $this->commands($this->cachedCommandClasses(function () use ($module_commands_subpath): array {
            $commands = $this->commandClassesIn($module_commands_subpath);

            foreach (['Locking', 'Search', 'SoftDeletes'] as $folder) {
                $subpath = Str::replace('Console', $folder . '/Console', $module_commands_subpath);
                array_push($commands, ...$this->commandClassesIn($subpath));
            }

            return $commands;
        }));
    }

    /**
     * Register command Schedules.
     *
     * @throws BindingResolutionException
     */
    protected function registerCommandSchedules(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->app->booted(function (): void {
            $schedule = $this->app->make(Schedule::class);

            $schedule->command(PruneMediaDraftsCommand::class)->daily()->onOneServer();
            $schedule->command(PruneSearchQueryStatsCommand::class)->daily()->onOneServer();
            $schedule->command(PruneNotificationsCommand::class)->daily()->onOneServer();
            $schedule->command('queue:prune-failed', ['--hours' => 168])->daily()->onOneServer();
            $schedule->command('queue:prune-batches', ['--hours' => 48])->daily()->onOneServer();
            $schedule->command('sanctum:prune-expired', ['--hours' => 24])->daily()->onOneServer();
            $schedule->command('horizon:snapshot')->everyFiveMinutes()->onOneServer();

            // Housekeeping only: expiry is evaluated on read, so a missed run changes nothing.
            $schedule->command(ModelLockSweepCommand::class)->everyFiveMinutes()->onOneServer();
            $schedule->command(PruneCacheLabelsCommand::class)->hourly()->onOneServer();

            $cache_key = new ReflectionClass(CronJob::class)->newInstanceWithoutConstructor()->getTable();

            // An empty list is not stored: the next schedule run reads the table again.
            $crons = $this->normalizeCronJobs($this->app->make(LabelledCache::class)->remember(
                $cache_key,
                [CacheLabel::table($cache_key)],
                (int) config('cache.duration.long'),
                fn (): array => $this->loadCronJobsFromDatabase(),
                static fn (mixed $crons): bool => $crons !== [],
            ));

            foreach ($crons as $cron) {
                try {
                    // The parameters go as an array, not appended to the command, so that Laravel escapes them.
                    $parameters = CronParameters::toScheduleParameters($cron['parameters']);
                } catch (InvalidArgumentException $exception) {
                    report(new InvalidArgumentException("Cron job {$cron['command']} is not scheduled: {$exception->getMessage()}", previous: $exception));

                    continue;
                }

                $event = $schedule->command($cron['command'], $parameters)->cron($cron['schedule']);

                if ($cron['on_one_server']) {
                    $event->onOneServer();
                }

                if ($cron['without_overlapping']) {
                    $event->withoutOverlapping();
                }
            }
        });
    }

    /**
     * Whether a Filament column searches case-insensitively by Filament's `lower()` expression: true on a Db2
     * model, null (Filament's default) everywhere else.
     *
     * Filament builds `lower({column})` from the raw column name, bypassing the grammar. On Db2 that loses the
     * quoting of a reserved word, breaks a `->` JSON path, and applies `lower()` to an integer key, so those
     * columns keep the default search.
     */
    private static function forcesDb2CaseInsensitiveSearch(Column $column): ?bool
    {
        $model = $column->hasTable() ? $column->getTable()->getModel() : null;

        if (! is_string($model) || ! is_a($model, Model::class, true)) {
            return null;
        }

        $instance = new $model;

        if (! Db2Drivers::is($instance->getConnection()->getDriverName())) {
            return null;
        }

        $name = $column->getName();
        $last_segment = Str::afterLast($name, '.');

        if (str_contains($name, '->') || (class_exists(ReservedWords::class) && ReservedWords::contains($last_segment)) || $last_segment === $instance->getKeyName()) {
            return null;
        }

        return true;
    }

    /**
     * Register Core's own importable entities into the shared registry. Other
     * modules register theirs the same way from their providers' boot.
     */
    private function registerImportEntities(): void
    {
        $this->app->make(EntityImporterRegistry::class)
            ->register($this->app->make(UserImporter::class));
    }

    /**
     * What is personal data in Core, for the export of a subject: a user. A user's name, email and username identify
     * the person; the id at the social login provider links the account to that person. Passwords, tokens and
     * two-factor secrets are credentials, not data about the person, and are never exported.
     */
    private function registerPersonalData(): void
    {
        $registry = $this->app->make(PersonalDataRegistry::class);
        $registry->registerModel(Place::class, new PersonalDataMap(columns: ['address' => ['strategy' => PersonalDataStrategy::Clear]]));
        $registry->register('user', CoreUser::class, new PersonalDataMap(
            columns: [
                'name' => ['strategy' => PersonalDataStrategy::Replace],
                'email' => ['strategy' => PersonalDataStrategy::Replace],
                'username' => ['strategy' => PersonalDataStrategy::Replace],
                'social_id' => ['strategy' => PersonalDataStrategy::Clear],
            ],
        ));
    }

    /**
     * The hard delete of an entity, preset, presettable or template removes taxonomies by cascading foreign keys,
     * with no event on them: the registry keeps their closure in step.
     */
    private function registerTaxonomyOwnerCascades(): void
    {
        $cascades = $this->app->make(OwnerCascadeRegistry::class);

        foreach (DynamicEntityCascade::OWNERS as $owner => $owner_table) {
            $cascades->register(new OwnerCascade(
                $owner,
                $owner_table,
                CoreTables::Taxonomies->value,
                static fn (Model $deleted): ClosureTableMaintainer => new ClosureTableMaintainer(
                    $deleted->getConnection(),
                    CoreTables::Taxonomies->value,
                    CoreTables::TaxonomiesClosure->value,
                ),
                static fn (Builder $taxonomies, Model $deleted): Builder => DynamicEntityCascade::rowsTakenBy($taxonomies, $deleted),
            ));
        }
    }

    /**
     * Listens to the queries of the database connections only when the slow query log is on, so a disabled log adds no
     * listener and costs nothing per query. The logger is one instance for the process, which keeps its re-entrancy
     * guard and its once-reported failure between queries. The switch is read here, at boot: a long-lived worker needs
     * a restart after a change.
     */
    private function registerSlowQueryLog(): void
    {
        if (config('core.slow_query_log.enabled') !== true) {
            return;
        }

        Event::listen(QueryExecuted::class, [SlowQueryLogger::class, 'handle']);
    }

    /**
     * A module created by `module:make` or deleted through Nwidart changes the installed modules in this process: the
     * namespace resolver forgets what it memoised about them. Nwidart fires no event when its repository is only
     * rescanned (resetModules()), so a module folder added by hand needs a new process.
     */
    private function registerModuleChangeListeners(): void
    {
        Event::listen(['modules.*.' . ModuleEvent::CREATED, 'modules.*.' . ModuleEvent::DELETED], function (): void {
            if ($this->app->resolved(IModuleNamespaceResolver::class)) {
                $this->app->make(IModuleNamespaceResolver::class)->flush();
            }
        });
    }

    /**
     * Fan the terminal import events out to the in-app notification listener, so the
     * user who launched an import is told when it finishes or fails.
     */
    private function registerImportListeners(): void
    {
        Event::listen(ImportSessionCompleted::class, [SendImportFinishedNotification::class, 'handle']);
        Event::listen(ImportSessionFailed::class, [SendImportFinishedNotification::class, 'handle']);
    }

    /**
     * @return array<int, array{command: string, schedule: string, parameters: array<int|string, mixed>, on_one_server: bool, without_overlapping: bool}>
     */
    private function loadCronJobsFromDatabase(): array
    {
        return $this->app->make(LoadActiveCronJobsAction::class)();
    }

    /**
     * @return array<int|string, mixed>
     */
    private function cronParameters(mixed $parameters): array
    {
        return LoadActiveCronJobsAction::parameters($parameters);
    }

    /**
     * @return array<int, array{command: string, schedule: string, parameters: array<int|string, mixed>, on_one_server: bool, without_overlapping: bool}>
     */
    private function normalizeCronJobs(mixed $crons): array
    {
        if (! is_array($crons)) {
            return [];
        }

        $normalized = [];

        foreach ($crons as $cron) {
            if (! is_array($cron)) {
                continue;
            }

            $command = $cron['command'] ?? null;
            $schedule = $cron['schedule'] ?? null;

            if (! is_string($command) || ! is_string($schedule)) {
                continue;
            }

            // An entry cached before these keys existed runs as it always did: on one server, and now without overlapping.
            $normalized[] = [
                'command' => $command,
                'schedule' => $schedule,
                'parameters' => $this->cronParameters($cron['parameters'] ?? []),
                'on_one_server' => (bool) ($cron['on_one_server'] ?? true),
                'without_overlapping' => (bool) ($cron['without_overlapping'] ?? true),
            ];
        }

        return $normalized;
    }

    /**
     * Registers the search clients in the container.
     */
    private function registerSearchClients(): void
    {
        // One builder for every Elasticsearch client, the Scout driver's included: the testing hack of
        // ElasticsearchCompatibilityHeader reaches them all, and changes nothing unless its option is set.
        $this->app->singleton(ClientBuilderInterface::class, ElasticClientBuilder::class);

        // Register Elasticsearch client
        $this->app->singleton(static function (Application $app): ElasticsearchClient {
            $default_connection = config('elastic.client.default', 'default');
            $default_connection = is_string($default_connection) ? $default_connection : 'default';

            return $app->make(ClientBuilderInterface::class)->connection($default_connection);
        });

        // Register Typesense client
        $this->app->singleton(static function (Application $app): TypesenseClient {
            $config = config('scout.typesense.client-settings');

            return new TypesenseClient((array) $config);
        });
    }

    /**
     * Registers the custom search engines.
     *
     * @throws BindingResolutionException
     */
    private function registerSearchEngines(): void
    {
        // Extend Laravel Scout with custom engines
        $this->app->make(EngineManager::class)->extend('elasticsearch', function (Application $app) {
            $config = config('search.engines.elasticsearch');

            // Get the Elasticsearch client from the container
            $client = $app->make(ElasticsearchClient::class);

            // Create the engine with proper dependency injection
            return $app->make(ElasticsearchEngine::class, [
                'client' => $client,
                'config' => $config,
            ]);
        });

        $this->app->make(EngineManager::class)->extend('typesense', function (Application $app) {
            $config = config('search.engines.typesense');

            // Get the Typesense client from the container
            $client = $app->make(TypesenseClient::class);

            // Create the engine with proper dependency injection
            return $app->make(TypesenseEngine::class, [
                'client' => $client,
                'config' => $config,
                'maxTotalResults' => config('scout.typesense.max_total_results', 1000),
            ]);
        });

        $this->app->singleton(IProfileVectorIndex::class, PgvectorProfileIndex::class);
        $this->app->singleton(OracleTextIndexes::class);

        $this->app->singleton(Locked::class, static fn (): Locked => new Locked());
        $this->app->alias(Locked::class, 'locked');

        $this->app->singleton(SchemaInspector::class, static fn (): SchemaInspector => SchemaInspector::getInstance());

        // Scoped, not singleton: the resolver holds an in-memory layer over a persistent
        // cache that only the writing process invalidates, so a process-wide instance
        // serves stale settings on every other worker until restart.
        $this->app->scoped(PerModelSettingResolver::class);
        $this->app->singleton(SettingsCacheCoordinator::class);
        $this->app->singleton(DatabaseConfigOverlay::class);

        // Scoped so that one request shares one instance: once() binds its memo to $this,
        // and a dozen collaborators resolve this service during a single CRUD request.
        $this->app->scoped(AuthorizationService::class);
        $this->app->scoped(PrivilegeGuard::class);

        $this->app->singleton(ModerationAdapterRegistry::class);

        $this->app->alias(BaseSoftDeletes::class, SoftDeletes::class);

        if ($this->app->isLocal() && class_exists(IdeHelperServiceProvider::class)) {
            $this->app->register(IdeHelperServiceProvider::class);
        }
    }

    /**
     * Configure the commands.
     */
    private function configureCommands(): void
    {
        DB::prohibitDestructiveCommands($this->app->isProduction());
    }

    private function configureFilamentDefaults(): void
    {
        Toggle::configureUsing(
            static fn (Toggle $toggle): Toggle => $toggle->inline(false),
        );

        Table::configureUsing(
            static fn (Table $table): Table => $table->filtersLayout(FiltersLayout::AfterContentCollapsible),
        );

        Column::configureUsing(
            static fn (Column $column): Column => $column->forceSearchCaseInsensitive(
                static fn (): ?bool => self::forcesDb2CaseInsensitiveSearch($column),
            ),
        );

        // Filament reads this for every date-time column, entry and picker that sets no timezone of its own;
        // date-only fields keep using app.timezone, which is UTC. The closure runs per read, so it sees the
        // user of the request.
        FilamentTimezone::set(static fn (): string => DisplayTimezone::current());

        $this->app->singleton(AttributeLabelResolver::class);
        $this->app->make(AttributeLabelResolver::class)->register();
        $this->app->make(HiddenToggleHydrator::class)->register();

        $this->bindLaraplateFilamentGenerators();
    }

    private function bindLaraplateFilamentGenerators(): void
    {
        $this->app->bind(
            ResourceClassGenerator::class,
            LaraplateResourceClassGenerator::class,
        );
        $this->app->bind(
            ResourceTableClassGenerator::class,
            LaraplateResourceTableClassGenerator::class,
        );
        $this->app->bind(
            ResourceFormSchemaClassGenerator::class,
            LaraplateResourceFormSchemaClassGenerator::class,
        );
        $this->app->bind(
            ResourceInfolistSchemaClassGenerator::class,
            LaraplateResourceInfolistSchemaClassGenerator::class,
        );
        $this->app->bind(
            ResourceListRecordsPageClassGenerator::class,
            LaraplateResourceListRecordsPageClassGenerator::class,
        );
        $this->app->bind(
            ResourceCreateRecordPageClassGenerator::class,
            LaraplateResourceCreateRecordPageClassGenerator::class,
        );
        $this->app->bind(
            ResourceEditRecordPageClassGenerator::class,
            LaraplateResourceEditRecordPageClassGenerator::class,
        );
    }

    private function registerModuleMacros(): void
    {
        if (NwidartModule::hasMacro('isLaraplateOwned')) {
            return;
        }

        NwidartModule::macro(
            'isLaraplateOwned',
            fn (): bool => is_laraplate_owned_module($this->getName()),
        );
    }

    /**
     * The configuration files an application needs before Laraplate can boot in it, published by `laraplate:install`
     * only where the application has none: the module scan, the Filament module settings and the Horizon supervisors.
     */
    private function registerInstallConfigTemplates(): void
    {
        $templates = module_path($this->name, 'resources/install/config');

        $this->publishes([
            $templates . '/modules.php' => config_path('modules.php'),
            $templates . '/filament-modules.php' => config_path('filament-modules.php'),
            $templates . '/horizon.php' => config_path('horizon.php'),
        ], 'laraplate-install-config');
    }

    private function configureFortifyFeatures(): void
    {
        $features = [
            Features::resetPasswords(),
            Features::updateProfileInformation(),
            Features::updatePasswords(),
        ];

        if (config('core.auth.registration.enabled')) {
            $features[] = Features::registration();
        }

        if (config('core.auth.email_verification.enabled')) {
            $features[] = Features::emailVerification();
        }

        if (config('core.auth.two_factor.enabled')) {
            $features[] = Features::twoFactorAuthentication([
                'confirm' => true,
                'confirmPassword' => true,
            ]);
        }

        if (config('core.auth.passkeys.enabled')) {
            $features[] = Features::passkeys();
        }

        config()->set('fortify.features', $features);
    }

    private function registerMigrationOverrides(): void
    {
        $this->app->booted(function (): void {
            $this->app->loadDeferredProvider('migrator');

            $this->app->singleton('migrator', static function (Application $app): Migrator {
                return new Migrator(
                    $app['migration.repository'],
                    $app['db'],
                    $app['files'],
                    $app['events'] ?? null,
                );
            });

            $this->app->singleton(LaravelStatusCommand::class, static function (Application $app): StatusCommand {
                return new StatusCommand($app['migrator']);
            });

            $this->app->bind(LaravelMigrator::class, static fn (Application $app): Migrator => $app['migrator']);
        });
    }

    private function registerConsoleCommandOverrides(): void
    {
        ArtisanApplication::starting(static function (ArtisanApplication $artisan): void {
            $artisan->addCommand(new InternalListCommand());
        });

        $this->app->booted(function (): void {
            $this->app->loadDeferredProvider(LaravelRouteListCommand::class);

            $this->app->singleton(LaravelRouteListCommand::class, static function (Application $app): RouteListCommand {
                return new RouteListCommand($app['router']);
            });

            $this->app->singleton(LaravelQueueMonitorCommand::class, static function (Application $app): QueueMonitorCommand {
                return new QueueMonitorCommand($app['queue'], $app['events']);
            });
        });
    }

    /**
     * Configure the models.
     */
    private function configureModels(): void
    {
        // TODO: should be strict prevents also eager loading. App is not yet ready for this
        // Model::shouldBeStrict();
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        Model::preventAccessingMissingAttributes(! $this->app->isProduction());

        License::creating(function (License $license): void {
            if ($license->uuid === null || $license->uuid === '') {
                $license->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * Configure the dates.
     */
    private function configureDates(): void
    {
        Date::use(CarbonImmutable::class);
    }

    /**
     * Configure the urls.
     */
    private function configureUrls(): void
    {
        if ($this->app->isProduction() && config('core.force_https')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Replace Laravel's cache manager so Cache:: resolves Core Repository
     * (clearByEntity, clearByUser, …) for every configured store including failover.
     */
    /**
     * Register the platform's own Blade icon set.
     *
     * Holds the icons the panel needs and Heroicons does not carry. Kept to the Heroicons
     * grammar, a 24 by 24 box with a 1.5 stroke in `currentColor`, so the two sets can sit in the
     * same column without one looking heavier than the other.
     */
    private function registerIconSet(): void
    {
        $this->callAfterResolving(IconFactory::class, static function (IconFactory $factory): void {
            // Adding a set whose prefix is taken throws, and this provider is registered twice in
            // the same container by its own test, so the set has to be claimed only once. `all()`
            // is the only way to ask, and the package marks it internal; the alternative is to
            // catch the collision, which would also swallow a genuinely broken path.
            if (array_key_exists('laraplate', $factory->all())) {
                return;
            }

            $factory->add('laraplate', [
                'path' => __DIR__ . '/../../resources/svg',
                'prefix' => 'laraplate',
            ]);
        });
    }

    private function registerCacheLabelIndex(): void
    {
        // Scoped: labels left by a rolled back write do not outlive the request or job that collected them.
        $this->app->scoped(PendingLabelFlushes::class, static fn (): PendingLabelFlushes => new PendingLabelFlushes());

        $this->app->singleton(ICacheLabelIndex::class, static function (): ICacheLabelIndex {
            $cache = Cache::store();

            return new MeasuredLabelIndex(
                CacheLabelIndexFactory::forStore($cache),
                CacheLabelIndexFactory::statsRepository($cache),
            );
        });
    }

    private function registerCacheManager(): void
    {
        $this->app->singleton('cache', static fn (Application $app): CoreCacheManager => new CoreCacheManager($app));
        $this->app->singleton('cache.store', static fn (Application $app) => $app['cache']->driver());
        Cache::clearResolvedInstance();
    }

    /**
     * Register the cache warm-on-boot hook.
     *
     * When `core.cache.warm_on_boot` is true, the cache warming command is
     * executed after all service providers have been registered, ensuring
     * all bindings are available before warming begins.
     */
    private function registerCacheWarmOnBoot(): void
    {
        if (! config('core.cache.warm_on_boot', false)) {
            return;
        }

        $this->app->booted(function (): void {
            $this->app->make(WarmCacheCommand::class)->handle();
        });
    }

    private function registerValidationOverrides(): void
    {
        Validator::resolver(static fn (Translator $translator, array $data, array $rules, array $messages, array $attributes) => new ContextualValidator(
            $translator,
            $data,
            $rules,
            $messages,
            $attributes,
        ));
    }

    private function registerMiddlewares(): void
    {
        $router = resolve(Router::class);

        // The order inside each group is load-bearing. The overlay copies dotted
        // settings onto config, app.locale included, so it has to run before the locale
        // is resolved; AddContext records the resolved locale, so it runs last.
        // /admin declares its own stack and is wired in LaraplatePanelProvider instead.
        $surfaces = ['web' => 'app', 'api' => 'api'];

        foreach ($surfaces as $group => $scope) {
            // pushMiddlewareToGroup, not $router->middleware(): Router has no
            // middleware() method, so that call resolves through __call into a
            // RouteRegistrar which is built, never bound to a route, and discarded —
            // which is why these middleware had never run outside the panel.
            $router->pushMiddlewareToGroup($group, ApplyDatabaseSettingsOverlay::class);

            if ($group === 'api') {
                // Right after the overlay, which supplies the switch it reads, and ahead of route model
                // binding (moved to the end below): a refused request must not learn whether a record exists.
                $router->pushMiddlewareToGroup($group, AuthenticateApiRequest::class);
            }

            $router->pushMiddlewareToGroup($group, LocalizationMiddleware::class);
            // Request-scoped: ?preview=true arms HasApprovals for this call only.
            // The SPA re-sends the param when it wants the overlay; the session is
            // never touched on these surfaces.
            $router->pushMiddlewareToGroup($group, PreviewMiddleware::class . ':request');
            $router->pushMiddlewareToGroup($group, AddContext::class . ':' . $scope);
        }

        $router->middlewareGroup('api', [
            ...array_filter($router->getMiddlewareGroups()['api'] ?? [], static fn (string $middleware): bool => $middleware !== SubstituteBindings::class),
            SubstituteBindings::class,
        ]);

        $router->aliasMiddleware('role', RoleMiddleware::class);
        $router->aliasMiddleware('permission', PermissionMiddleware::class);
        $router->aliasMiddleware('role_or_permission', RoleOrPermissionMiddleware::class);
        $router->aliasMiddleware('api_access', AuthenticateApiRequest::class);

        // One limiter for the whole /api surface: per token once a token authenticated, else per client address.
        RateLimiter::for('api', static function (Request $request): Limit {
            $user = $request->user();
            $token = $user instanceof CoreUser ? $user->currentAccessToken() : null;
            $key = $token instanceof PersonalAccessToken ? 'token:' . $token->id : 'ip:' . $request->ip();

            return Limit::perMinute(config()->integer('core.api.rate_limit_per_minute', 600))->by($key);
        });

        // The aggregate route, on top of the one above: per signed-in user, else per client address. The anonymous
        // user is one shared account that an `/api` call is authenticated as, so it counts as a guest here, or
        // every visitor would spend the same allowance; a user of another kind than the Core user, which cannot say
        // whether it is a guest, counts as one too. The ceiling is read when a request arrives.
        RateLimiter::for('aggregate', static function (Request $request): Limit {
            $user = $request->user();
            $limit = Limit::perMinute(AggregateLimits::fromConfig()->ratePerMinute);

            return $user instanceof CoreUser && ! $user->isGuest() ? $limit->by($user->getAuthIdentifier()) : $limit->by($request->ip());
        });
    }
}
