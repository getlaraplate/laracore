<?php

declare(strict_types=1);

namespace Laraplate\Core\Providers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laraplate\Core\Authorization\PermissionDecisionMemo;
use Laraplate\Core\Authorization\PermissionExistenceMemo;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Events\ModificationPreProcessingCompleted;
use Laraplate\Core\Events\ModificationRequiresModeration;
use Laraplate\Core\Import\Support\ImportWriteGuard;
use Laraplate\Core\Listeners\FlushCacheLabelsOnModelWrite;
use Laraplate\Core\Listeners\RemoveOriginOfDeletedRecord;
use Laraplate\Core\Locking\LockedModelSubscriber;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Entity;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Pivot\Fieldable;
use Laraplate\Core\Models\Pivot\ModelHasRole;
use Laraplate\Core\Models\Preset;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Support\OwnerTimestamp;
use Laravel\Passkeys\Passkeys;
use Laravel\Sanctum\Sanctum;
use Override;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

final class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the application.
     *
     * @var array<string, array<int, string>>
     */
    #[Override]
    protected $listen = [
        \Laraplate\Core\Events\ModelRequiresIndexing::class => [
            \Laraplate\Core\Listeners\IndexModelFallbackListener::class, // Executes after AI listeners
        ],
        \Laraplate\Core\Events\ModelPreProcessingCompleted::class => [
            \Laraplate\Core\Listeners\FinalizeModelIndexingListener::class, // Handles finalization
        ],
        ModificationRequiresModeration::class => [
            \Laraplate\Core\Listeners\ModificationModerationFallbackListener::class,
        ],
        ModificationPreProcessingCompleted::class => [
            \Laraplate\Core\Listeners\FinalizeModificationModerationListener::class,
        ],
        // Listed by hand: event discovery only scans the application's own app/Listeners, never a
        // module's, so these never ran while they relied on it.
        Attempting::class => [
            \Laraplate\Core\Listeners\LogoutOtherDevicesListener::class . '@handleAttempting',
        ],
        JobProcessing::class => [
            \Laraplate\Core\Listeners\ApplySettingsOverlayBeforeJob::class,
            \Laraplate\Core\Listeners\FlushIndexExistenceBeforeJob::class,
            \Laraplate\Core\Listeners\FlushAuthorizationMemosBeforeJob::class,
        ],
        \Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent::class => [
            \Laraplate\Core\Listeners\WriteMediaMetadataWhenAdded::class,
        ],
        Login::class => [
            \Laraplate\Core\Listeners\AfterLoginListener::class,
            \Laraplate\Core\Listeners\LogoutOtherDevicesListener::class . '@handleLogin',
        ],
    ];

    /**
     * Indicates if events should be discovered.
     *
     * @var bool
     */
    #[Override]
    protected static $shouldDiscoverEvents = true;

    #[Override]
    public function boot(): void
    {
        // Before the lock guard: it answers `true`, and the first answer to a `saving` or a `deleting` ends the event.
        Event::listen('eloquent.saving: *', [ImportWriteGuard::class, 'saving']);
        Event::listen('eloquent.deleting: *', [ImportWriteGuard::class, 'deleting']);
        Event::listen('eloquent.creating: ' . Modification::class, [ImportWriteGuard::class, 'requesting']);

        // The lock guard was written but never wired up, so `locking.prevent_modifications`
        // enforced nothing: a record locked by one user could be saved, deleted or replicated by
        // anybody. Subscribing it here is what makes the setting mean something. It stays off by
        // default, so nothing changes for a deployment that has not asked for it.
        Event::subscribe(LockedModelSubscriber::class);

        // The remembered select decisions are made of permissions, roles and their assignments: any change to
        // one of them drops both maps so the next hydration asks again. Spatie's attach and detach events are
        // enabled in config/permission.php for exactly this.
        $flushAuthorizationMemos = static function (): void {
            PermissionExistenceMemo::flush();
            PermissionDecisionMemo::flush();
        };
        Event::listen([
            'eloquent.saved: ' . config('permission.models.permission'),
            'eloquent.deleted: ' . config('permission.models.permission'),
            'eloquent.saved: ' . config('permission.models.role'),
            'eloquent.deleted: ' . config('permission.models.role'),
            'eloquent.saved: ' . ModelHasRole::class,
            'eloquent.deleted: ' . ModelHasRole::class,
            RoleAttachedEvent::class,
            RoleDetachedEvent::class,
            PermissionAttachedEvent::class,
            PermissionDetachedEvent::class,
        ], $flushAuthorizationMemos);

        $this->guardTheKeysOfTheAccounts();

        Event::listen('eloquent.deleted: *', [RemoveOriginOfDeletedRecord::class, 'handle']);

        Event::listen([
            'eloquent.created: *',
            'eloquent.updated: *',
            'eloquent.deleted: *',
            'eloquent.restored: *',
            'eloquent.forceDeleted: *',
        ], FlushCacheLabelsOnModelWrite::class . '@handle');

        // Only an instance that touched something has state to keep in step with the transactions.
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event): void {
            if ($this->app->resolved(OwnerTimestamp::class)) {
                $this->app->make(OwnerTimestamp::class)->committed($event->connection);
            }
        });
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            if ($this->app->resolved(OwnerTimestamp::class)) {
                $this->app->make(OwnerTimestamp::class)->rolledBack($event->connection);
            }
        });

        Event::listen('eloquent.saved: ' . Modification::class, function (Modification $modification): void {
            if (! $modification->active || ! $modification->wasRecentlyCreated) {
                return;
            }

            event(new ModificationRequiresModeration($modification));
        });

        Event::listen([
            'eloquent.saved: ' . CronJob::class,
            'eloquent.deleted: ' . CronJob::class,
        ], function (Model $model): void {
            if ($model instanceof CronJob) {
                Cache::forget($model->getTable());
            } elseif ($model instanceof Fieldable || $model instanceof Preset) {
                $this->clearPresetCache($model);
            } elseif ($model instanceof Entity) {
                $this->clearEntityCache($model);
            }
        });
    }

    /**
     * Configure the proper event listeners for email verification.
     */
    #[Override]
    protected function configureEmailVerification(): void
    {
        //
    }

    /**
     * The tokens and the passkeys of an account are models of their packages, without the checks of Core's models: the
     * rules of the account are asked here. The last use of a token is not a change of it, and is written while Sanctum
     * finds out who is calling.
     */
    private function guardTheKeysOfTheAccounts(): void
    {
        $this->app->booted(static function (): void {
            foreach ([Sanctum::personalAccessTokenModel(), Passkeys::passkeyModel()] as $class) {
                foreach (['creating' => 'insert', 'updating' => 'update', 'deleting' => 'delete'] as $event => $operation) {
                    Event::listen('eloquent.' . $event . ': ' . $class, static function (Model $key) use ($operation): void {
                        if ($operation === 'update' && array_diff(array_keys($key->getDirty()), ['last_used_at', 'updated_at']) === []) {
                            return;
                        }

                        throw_unless(
                            resolve(PrivilegeGuard::class)->allows($key, $operation),
                            AuthorizationException::class,
                            'User cannot ' . $operation . ' ' . $key->getTable(),
                        );
                    });
                }
            }
        });
    }

    private function clearEntityCache(Entity $model): void
    {
        Cache::forget($model->getCacheKey());
        DynamicContentsService::getInstance()->clearEntitiesCache($model);
        $this->clearPresetCache($model);
    }

    private function clearPresetCache(Model $model): void
    {
        Cache::forget('presets');
        Cache::memo()->forget('presets');
        DynamicContentsService::getInstance()->clearPresetsCache($model);
        DynamicContentsService::getInstance()->clearPresettablesCache($model);
    }
}
