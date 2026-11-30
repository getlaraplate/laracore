<?php

declare(strict_types=1);

namespace Modules\Core\Models\Concerns;

use function property_exists;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
// use Thiagoprz\CompositeKey\HasCompositeKey;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Arr;
use Modules\Core\Contracts\ILockableModel;
use Modules\Core\Contracts\IOptimisticLockableModel;
use Modules\Core\Database\Seeders\CoreDatabaseSeeder;
use Modules\Core\Enums\RevertMode;
use Modules\Core\Enums\VersionChangeType;
use Modules\Core\Enums\VersionStrategy;
use Modules\Core\Models\RecordOrigin;
use Modules\Core\Models\Version;
use Modules\Core\Services\PerModelSettingResolver;
use Modules\Core\Versioning\Contracts\VersionSetManagerInterface;
use Modules\Core\Versioning\Contracts\VersionWriterInterface;
use Modules\Core\Versioning\Data\RevertReport;
use Modules\Core\Versioning\Data\VersionChange;
use Modules\Core\Versioning\Data\VersionSetOptions;
use Modules\Core\Versioning\Data\VersionSetRoot;
use Modules\Core\Versioning\Exceptions\RevertRefusedException;
use Modules\Core\Versioning\HardDeleteCoordinator;
use Modules\Core\Versioning\NeverVersionedModels;
use Modules\Core\Versioning\RevisionReverter;
use Modules\Core\Versioning\VersionStrategyCache;

// use Illuminate\Database\Eloquent\Relations\Pivot;
// use Illuminate\Database\Eloquent\Relations\MorphMany;
// use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * The history of a model: its version rows, written by Core's writer from the model events.
 *
 * Derived from overtrue/laravel-versionable (MIT), see NOTICES/laravel-versionable.md: the versioning
 * switch, the version relations and the attribute helpers were the package's.
 *
 * @phpstan-require-extends \Illuminate\Database\Eloquent\Model
 *
 * @phpstan-require-implements \Modules\Core\Contracts\IVersionedModel
 *
 * @phpstan-type HasVersionsType HasVersions
 */
trait HasVersions
{
    protected static bool $versioning = true;

    protected ?User $_creator;

    protected ?User $_modifier;

    // protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    /**
     * @var list<string>
     */
    protected array $dontVersionable = ['created_at', 'updated_at'/* , 'deleted_at' */, 'last_login_at'];

    protected bool $asyncVersioning = true;

    /**
     * Attribute names whose value is stored encrypted in the version row. A list
     * of column names, which is what VersionChange::encryptSelected() expects.
     *
     * @var list<string>
     */
    protected array $encryptedVersionable = [];

    /**
     * @var array{strategy: VersionStrategy, keys: list<string>, original: array<string, mixed>, type: VersionChangeType}|null
     */
    private ?array $pending_version_update = null;

    /**
     * The delete captured on `deleting`, written on `deleted`. A hard delete keeps
     * the whole image, a SNAPSHOT tombstone; a soft delete records the one column
     * that moved, always as a DIFF whatever the model's strategy, since a row
     * labelled SNAPSHOT is taken for a complete image by the reconstruction (C08).
     *
     * @var array{mode: 'hard', original: array<string, mixed>}|array{mode: 'soft', deleted_at_column: string, original: array<string, mixed>}|null
     */
    private ?array $pending_version_delete = null;

    /**
     * Reset the L1 version strategy cache of every model, whichever class it is called on.
     * Used in tests and long-running processes to clear stale state.
     */
    public static function resetVersionStrategyCache(): void
    {
        VersionStrategyCache::flush();
    }

    public static function getVersioning(): bool
    {
        return static::$versioning;
    }

    public static function disableVersioning(): void
    {
        static::$versioning = false;
    }

    public static function enableVersioning(): void
    {
        static::$versioning = true;
    }

    /**
     * Saves the model, inside the revision scope of its root when the save writes more than the root's own row: a
     * versioned root that owns translations or registers relations opens its scope before its SQL, so the root, its
     * pending translations and their history are one revision committed together (D28, D34). Any other save, and a
     * save with nothing to write, runs as Eloquent's.
     *
     * @param  array{touch?: bool|null}  $options
     */
    public function save(array $options = []): bool
    {
        if (! $this->opensRevisionScopeOnSave()) {
            return parent::save($options);
        }

        $manager = app(VersionSetManagerInterface::class);

        // Inside an open scope the save joins it as it is (a revert, an explicit revision): options of its own
        // would be refused as a different operation.
        return (bool) $manager->run(
            VersionSetRoot::forModel($this),
            fn (): bool => parent::save($options),
            $manager->current() === null ? new VersionSetOptions(actor: $this->getVersionUserId()) : null,
        );
    }

    /**
     * @return MorphMany<Version, $this>
     */
    public function versions(): MorphMany
    {
        return $this->morphMany($this->getVersionModel(), 'versionable');
    }

    /**
     * The versions, latest first, without the aggregate image a baseline appends after its own rows: it restates the
     * record, it is no change. Declared with its relation type: a relation a request names is called only when its
     * declaration says it returns a relation.
     *
     * @return MorphMany<Version, $this>
     */
    public function history(): MorphMany
    {
        return $this->latestVersions()->withoutBaselineImage();
    }

    /**
     * @return MorphMany<Version, $this>
     */
    public function latestVersions(): MorphMany
    {
        return $this->versions()->orderLatestFirst();
    }

    /**
     * @return MorphMany<Version, $this>
     */
    public function oldestVersions(): MorphMany
    {
        return $this->versions()->orderOldestFirst();
    }

    /**
     * @return MorphOne<Version, $this>
     */
    public function latestVersion(): MorphOne
    {
        return $this->morphOne($this->getVersionModel(), 'versionable')->orderLatestFirst();
    }

    /**
     * @return MorphOne<Version, $this>
     */
    public function lastVersion(): MorphOne
    {
        return $this->latestVersion();
    }

    /**
     * @return MorphOne<Version, $this>
     */
    public function firstVersion(): MorphOne
    {
        return $this->morphOne($this->getVersionModel(), 'versionable')->orderOldestFirst();
    }

    /**
     * @return list<string>
     */
    public function getVersionable(): array
    {
        return property_exists($this, 'versionable') ? $this->versionable : [];
    }

    public function getRefreshedModel(Model $model): Model
    {
        return $model->newQueryWithoutScopes()->whereKey($model->getKey())->firstOrFail();
    }

    /**
     * @return class-string<Version>
     */
    public function getVersionModel(): string
    {
        return $this->versionModel ?? config('versionable.version_model', Version::class);
    }

    public function getUserForeignKeyName(): string
    {
        return $this->userForeignKeyName ?? config('versionable.user_foreign_key', 'user_id');
    }

    /**
     * The optimistic locking column is concurrency plumbing, not model state, and so are the lock columns.
     * Leaving it in a SNAPSHOT image would make a restore write back a stale
     * token, and every later update on that record would fail as if another
     * user had touched it.
     *
     * @return list<string>
     */
    public function getDontVersionable(): array
    {
        $columns = $this->dontVersionable;

        // Only models that version their writes carry the column, and the contract
        // is what says so. Called through $this rather than static: the narrowing
        // applies to the instance, and static:: would be read as the bare trait
        // user again.
        if ($this instanceof IOptimisticLockableModel) {
            $columns[] = $this::lockVersionColumn();
        }

        // The lock columns are coordination state, written without events: in a snapshot they would let a
        // revert bring back a stale lock or drop a live one (D21).
        if ($this instanceof ILockableModel) {
            array_push($columns, $this->getLockedAtColumn(), $this->getLockedByColumn(), $this->getLockedUntilColumn());
        }

        return array_values(array_unique($columns));
    }

    public function shouldBeVersioning(): bool
    {
        $version_strategy = $this->getVersionStrategy();

        if ($version_strategy === false) {
            return false;
        }

        // Three ERP models declare their own rule; the method is protected, so it
        // cannot live on a contract and method_exists is what asks for it.
        if (method_exists($this, 'shouldVersioning')) {
            return (bool) $this->shouldVersioning();
        }

        $versionableAttributes = $this->getVersionableAttributes($version_strategy);

        // no need to count already existent versions
        return Arr::hasAny($this->getDirty(), array_keys($versionableAttributes));
    }

    /**
     * The versionable attributes of the row as stored: the changed columns for a `DIFF`, every column for a
     * `SNAPSHOT`, read back from the database so that casts and unsynced attributes do not leak into the image.
     * Derived from overtrue/laravel-versionable (MIT), see NOTICES/laravel-versionable.md; typed on Core's enum.
     *
     * @param  array<string, mixed>  $replacements
     * @return array<string, mixed>
     */
    public function getVersionableAttributes(VersionStrategy $strategy, array $replacements = []): array
    {
        $versionable = $this->getVersionable();
        $refreshed = $this->getRefreshedModel($this);

        $keys = match ($strategy) {
            VersionStrategy::DIFF => array_keys($this->getDirty()),
            VersionStrategy::SNAPSHOT => array_keys($refreshed->attributesToArray()),
        };

        $attributes = Arr::only($refreshed->getRawOriginal(), $keys);

        if ($versionable !== []) {
            $attributes = Arr::only($attributes, $versionable);
        }

        return Arr::except(array_merge($attributes, $replacements), $this->getDontVersionable());
    }

    /**
     * @param  array<string, mixed>  $replacements
     * @return array<string, mixed>
     */
    public function getOriginalVersionableAttributes(VersionStrategy $strategy, array $replacements = []): array
    {
        $versionable = $this->getVersionable();
        $dontVersionable = $this->getDontVersionable();

        $refreshed = $this->getRefreshedModel($this);
        $originalRaw = $refreshed->getRawOriginal();

        $keys = match ($strategy) {
            VersionStrategy::DIFF => array_keys($this->getDirty()),
            VersionStrategy::SNAPSHOT => array_keys($refreshed->attributesToArray()),
        };

        $attributes = Arr::only($originalRaw, $keys);

        if (count($versionable) > 0) {
            $attributes = Arr::only($attributes, $versionable);
        }

        return Arr::except(array_merge($attributes, $replacements), $dontVersionable);
    }

    /**
     * @param  array<string, mixed>  $replacements
     * @param  string|DateTimeInterface|null  $time
     * @param  bool  $purgeOldVersionsAfterCreate  When true, removes all other version rows for this record after the new version is stored (used with snapshot checkpoints).
     *
     * @throws \Carbon\Exceptions\InvalidFormatException
     */
    public function createVersion(array $replacements = [], $time = null, bool $force = false, ?VersionStrategy $strategyForThisVersion = null, bool $purgeOldVersionsAfterCreate = false): ?Version
    {
        if ($this->getVersionStrategy() === false) {
            return null;
        }

        $effective_strategy = $strategyForThisVersion ?? $this->getVersionStrategy();

        if (! $force && ! $this->shouldBeVersioning() && $replacements === []) {
            return null;
        }

        return resolve(VersionWriterInterface::class)->write(VersionChange::forModel(
            model: $this,
            replacements: $replacements,
            time: $time,
            strategy: $effective_strategy,
            userId: $this->getVersionUserId(),
            encryptedAttributes: $this->encryptedVersionable,
        ));
    }

    /**
     * Persist a full SNAPSHOT of the current database row as a new version row (even when there are no dirty attributes).
     * Use for checkpoints when the model normally uses DIFF, or on a schedule.
     *
     * @param  array<string, mixed>  $replacements
     * @param  string|DateTimeInterface|null  $time
     * @param  bool  $purgeOldVersions  When true, deletes every other version row for this record after the snapshot is stored (full history compaction).
     *
     * @throws \Carbon\Exceptions\InvalidFormatException
     */
    public function createSnapshotVersion(array $replacements = [], mixed $time = null, bool $purgeOldVersions = false): ?Version
    {
        if ($this->getVersionStrategy() === false) {
            return null;
        }

        $this->refresh();

        return $this->createVersion($replacements, $time, true, VersionStrategy::SNAPSHOT, $purgeOldVersions);
    }

    /**
     * @param  self  $model
     */
    public function createInitialVersion(Model $model): ?Version
    {
        $version_strategy = $this->getVersionStrategy();

        if ($version_strategy === false) {
            return null;
        }

        // if ($model->has('versions')) {
        //     return $model->firstVersion()->first();
        // }

        // Read back after the insert: the attributes assigned in PHP miss every column that took a database
        // default, and the creation row is the anchor a revert rebuilds from (C09).
        /** @var self $model */
        $contents = $model->filterVersionableImage($model->getRefreshedModel($model)->getRawOriginal());

        return resolve(VersionWriterInterface::class)->write(new VersionChange(
            model: $model,
            type: VersionChangeType::Created,
            originalContents: [],
            contents: VersionChange::encryptSelected($contents, $model->encryptedVersionable),
            strategy: VersionStrategy::SNAPSHOT,
            time: $model->getAttribute('updated_at') instanceof DateTimeInterface ? $model->getAttribute('updated_at') : null,
            userId: $model->getVersionUserId(),
            encryptedAttributes: $model->encryptedVersionable,
        ));
    }

    /**
     * The user a version is attributed to, or null when the record carries no such
     * column. Deliberately not falling back to auth()->id() the way the package
     * does: a version written by a queue worker or a seeder has no user behind it,
     * and naming whoever happens to be logged in would be a lie.
     */
    public function getVersionUserId(): ?int
    {
        $user_key = $this->getUserForeignKeyName();

        // Was isset($this['attributes'][$user_key]), which reads an attribute
        // literally named "attributes" through ArrayAccess: it does not exist, so
        // the branch never ran and every version was stored with no author.
        if (! array_key_exists($user_key, $this->getAttributes())) {
            return null;
        }

        // VersionChange stores it as ?int, which is what every user key in this
        // application is; anything else means the column holds something a version
        // row cannot reference.
        $user_id = $this->getAttribute($user_key);

        return is_numeric($user_id) ? (int) $user_id : null;
    }

    /**
     * Deletes the model inside its revision scope: the lock check, the delete, the events it fires and their history
     * commit together, and a delete refused or failed leaves everything as it was (D44). A pivot returns the number of
     * rows it deleted, as Eloquent's pivot does.
     */
    public function delete(): bool|int|null
    {
        return $this->deleteInRevisionScope($this->deleteRecord(...), force: false);
    }

    /**
     * Force-deletes the model inside its revision scope, as {@see self::delete()}.
     */
    public function forceDelete(): ?bool
    {
        $deleted = $this->deleteInRevisionScope($this->forceDeleteRecord(...), force: true);

        return is_int($deleted) ? $deleted > 0 : $deleted;
    }

    /**
     * Groups several writes of this root in one revision: the importers, a loop over locales (D28). The options name
     * the revision's reason and actor; by default the actor is the record's own author.
     */
    public function withinRevision(Closure $operation, ?VersionSetOptions $options = null): mixed
    {
        return app(VersionSetManagerInterface::class)->run(
            VersionSetRoot::forModel($this),
            $operation,
            $options ?? new VersionSetOptions(actor: $this->getVersionUserId()),
        );
    }

    public function getVersionStrategy(): VersionStrategy|false
    {
        if (NeverVersionedModels::includes(static::class)) {
            return false;
        }

        if (property_exists($this, 'versionStrategy')) {
            $configured = $this->versionStrategy;

            if ($configured !== null && $configured !== '') {
                return $configured instanceof VersionStrategy ? $configured : VersionStrategy::from((string) $configured);
            }
        }

        // L1: process-wide in-memory map, zero-cost after the first resolution of each class
        return VersionStrategyCache::remember(static::class, function (): VersionStrategy|false {
            $settings_name = PerModelSettingResolver::nameFor(CoreDatabaseSeeder::VERSIONING_NAME_PREFIX, $this->getTable());

            return VersionStrategy::fromSetting(app(PerModelSettingResolver::class)->value($settings_name, false));
        });
    }

    /**
     * History rows that represent a soft delete: the `trashed` rows. The restore that later clears the
     * deleted-at column is a `restored` row and is not one of them.
     *
     * @return Builder<Version>
     */
    public function trashingVersions(): Builder
    {
        return $this->versions()
            ->getQuery()
            ->where('change_type', VersionChangeType::Trashed);
    }

    /**
     * The attributes stored encrypted in the history, read back in clear by a recovery.
     *
     * @return list<string>
     */
    public function encryptedVersionableAttributes(): array
    {
        return array_values($this->encryptedVersionable);
    }

    /**
     * The current revision of the record: the latest version set that wrote a row of it, its own columns, its
     * translations or its links. A revert takes it back as the expected revision, so a change made since the caller
     * read it is refused instead of overwritten.
     */
    public function currentRevision(): ?int
    {
        $max = $this->versions()->max('version_set_id');

        return $max === null ? null : (int) $max;
    }

    /**
     * Revert the record to revision `$revision` as one `Revert` set pointing at it, append-only (D56). The checks run
     * under the record's lock: the lock of D39, `$expectedRevision` against the current revision, the mode's own
     * checks (D48). `$force` skips a referenced record that no longer exists and reports it.
     */
    public function revertToRevision(int $revision, int $expectedRevision, RevertMode $mode = RevertMode::Complete, bool $force = false): RevertReport
    {
        return resolve(RevisionReverter::class)->revert($this, $revision, $expectedRevision, $mode, $force);
    }

    /**
     * A scalar revert to the revision of one row of the record's own columns (D56). A row of a translation or a link
     * is refused: its fields are not the record's columns.
     */
    public function revertToVersion(int|string $versionId, int $expectedRevision): RevertReport
    {
        $version = $this->versions()->whereKey($versionId)->firstOrFail();

        throw_if($version->getAttribute('relation_path') !== null, RevertRefusedException::class, RevertRefusedException::NOT_A_ROOT_ROW);

        $revision = $version->getAttribute('version_set_id');

        throw_unless(is_numeric($revision), RevertRefusedException::class, RevertRefusedException::NOT_A_REVISION_OF_THIS_RECORD);

        return $this->revertToRevision((int) $revision, $expectedRevision, RevertMode::Scalar);
    }

    /**
     * The aggregate as rows, read back from the database: the root's image, one row per locale, one per link of a
     * registered relation with its authoritative pivot columns. Each image is in `contents`. A root whose row is gone has
     * no image. The hard-delete snapshot
     * (D55) and the baseline (D45) are both written from it.
     *
     * @return list<VersionChange>
     */
    public function aggregateImage(VersionChangeType $rootType, VersionChangeType $partType, VersionChangeType $linkType): array
    {
        $stored = $this->newQueryWithoutScopes()->whereKey($this->getKey())->toBase()->first();

        if ($stored === null) {
            return [];
        }

        $image = [
            $this->imageRow($rootType, VersionChange::encryptSelected($this->filterVersionableImage((array) $stored), $this->encryptedVersionable)),
        ];

        if (method_exists($this, 'translations')) {
            $translations = $this->translations();
            $parent_key = $translations->getForeignKeyName();

            // Every scope off but the bin: a locale removed earlier is not part of the record (it would come back alive
            // on a recovery).
            $locales = $translations->withoutGlobalScopes()->orderBy($translations->getRelated()->getKeyName())->get()
                ->reject(static fn (Model $translation): bool => method_exists($translation, 'trashed') && $translation->trashed());

            foreach ($locales as $translation) {
                $locale_image = $translation instanceof Model && method_exists($translation, 'imageOnOwner')
                    ? $translation->imageOnOwner()
                    : Arr::except($translation->getAttributes(), [$translation->getKeyName(), $parent_key, 'locale', 'created_at', 'updated_at']);
                $image[] = $this->imageRow($partType, $locale_image, 'translations', ['locale' => $translation->getAttribute('locale')]);
            }
        }

        if (method_exists($this, 'currentVersionedMembership')) {
            foreach ($this->currentVersionedMembership() as $link) {
                $image[] = $this->imageRow($linkType, $link['pivot'], $link['relation'], ['id' => $link['id']]);
            }
        }

        return $image;
    }

    protected static function bootHasVersions(): void
    {
        static::created(function (Model $model): void {
            /** @var self $model */
            if (static::$versioning) {
                $model->createInitialVersion($model);
            }
        });

        static::updating(function (Model $model): void {
            /** @var self $model */
            $model->capturePendingVersionUpdate();
        });

        static::updated(function (Model $model): void {
            /** @var self $model */
            $model->writePendingVersionUpdate();
        });

        static::deleting(function (Model $model): void {
            /** @var self $model */
            $model->capturePendingVersionDelete();
        });

        static::deleted(function (Model $model): void {
            /** @var self $model */
            $model->writePendingVersionDelete();
        });
    }

    // public function getCreatorAttribute(): ?User
    // {
    //     if (! isset($this->creator)) {
    //         $this->creator = $this->created_by;
    //     }

    //     return $this->creator;
    // }

    /**
     * alias for created_by.
     *
     * @return Attribute<Model|null, never>
     */
    protected function creator(): Attribute
    {
        return $this->createdBy();
    }

    /**
     * @return Attribute<Model|null, never>
     */
    protected function createdBy(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (! isset($this->_creator)) {
                    $first_version = $this->firstVersion?->{$this->getUserForeignKeyName()};
                    $this->_creator = $first_version ? $this->getUser($first_version) : null;
                }

                return $this->_creator;
            },
        );
    }

    /**
     * @return Attribute<Model|null, never>
     */
    protected function modifiedBy(): Attribute
    {
        return Attribute::make(
            get: function () {
                if (! isset($this->_modifier)) {
                    $last_version = $this->lastVersion?->{$this->getUserForeignKeyName()};
                    $this->_modifier = $last_version ? $this->getUser($last_version) : null;
                }

                return $this->_modifier;
            },
        );
    }

    /**
     * The delete the revision scope wraps: Eloquent's own. A model with a bin takes the trait's `delete()` instead of
     * its bin's, aliases the bin's method and overrides this to call it.
     */
    protected function deleteRecord(): bool|int|null
    {
        return parent::delete();
    }

    /**
     * The force delete the revision scope wraps, overridden by a model with a bin as {@see self::deleteRecord()}.
     */
    protected function forceDeleteRecord(): ?bool
    {
        return parent::forceDelete();
    }

    private function capturePendingVersionUpdate(): void
    {
        $this->pending_version_update = null;
        $strategy = $this->getVersionStrategy();

        if (! static::$versioning || ! $strategy instanceof VersionStrategy) {
            return;
        }

        if (method_exists($this, 'shouldVersioning') && ! $this->shouldVersioning()) {
            return;
        }

        $keys = $this->filterVersionableKeys(array_keys($this->getDirty()), includeDeletedAt: true);

        if ($keys === []) {
            return;
        }

        $original = $strategy === VersionStrategy::SNAPSHOT
            ? $this->filterVersionableImage($this->getRawOriginal())
            : Arr::only($this->getRawOriginal(), $keys);
        $type = $this->isLeavingTheBin($keys) ? VersionChangeType::Restored : VersionChangeType::Updated;

        $this->pending_version_update = compact('strategy', 'keys', 'original', 'type');
    }

    private function writePendingVersionUpdate(): void
    {
        $pending = $this->pending_version_update;
        $this->pending_version_update = null;

        if ($pending === null) {
            return;
        }

        $contents = $pending['strategy'] === VersionStrategy::SNAPSHOT
            ? $this->filterVersionableImage($this->getAttributes())
            : Arr::only($this->getAttributes(), $pending['keys']);

        resolve(VersionWriterInterface::class)->write(new VersionChange(
            model: $this,
            type: $pending['type'],
            originalContents: VersionChange::encryptSelected($pending['original'], $this->encryptedVersionable),
            contents: VersionChange::encryptSelected($contents, $this->encryptedVersionable),
            strategy: $pending['strategy'],
            userId: $this->getVersionUserId(),
            encryptedAttributes: $this->encryptedVersionable,
        ));
    }

    private function capturePendingVersionDelete(): void
    {
        $this->pending_version_delete = null;
        $strategy = $this->getVersionStrategy();

        if (! static::$versioning || ! $strategy instanceof VersionStrategy) {
            return;
        }

        if ($this->isHardDelete()) {
            $this->pending_version_delete = [
                'mode' => 'hard',
                'original' => $this->filterVersionableImage($this->getRawOriginal()),
            ];

            return;
        }

        $deleted_at_column = $this->getVersionDeletedAtColumn();

        if ($deleted_at_column === null) {
            return;
        }

        $this->pending_version_delete = [
            'mode' => 'soft',
            'deleted_at_column' => $deleted_at_column,
            'original' => [$deleted_at_column => $this->getRawOriginal($deleted_at_column)],
        ];
    }

    private function writePendingVersionDelete(): void
    {
        $pending = $this->pending_version_delete;
        $this->pending_version_delete = null;

        if ($pending === null) {
            return;
        }

        if ($pending['mode'] === 'hard') {
            // The coordinator writes the root's row of the snapshot set itself (D54).
            if (app(VersionSetManagerInterface::class)->isBeingHardDeleted($this)) {
                return;
            }

            resolve(VersionWriterInterface::class)->write(new VersionChange(
                model: $this,
                type: VersionChangeType::Deleted,
                originalContents: VersionChange::encryptSelected($pending['original'], $this->encryptedVersionable),
                contents: [],
                strategy: VersionStrategy::SNAPSHOT,
                userId: $this->getVersionUserId(),
                encryptedAttributes: $this->encryptedVersionable,
            ));

            return;
        }

        $deleted_at_column = $pending['deleted_at_column'];

        resolve(VersionWriterInterface::class)->write(new VersionChange(
            model: $this,
            type: VersionChangeType::Trashed,
            originalContents: VersionChange::encryptSelected($pending['original'], $this->encryptedVersionable),
            contents: VersionChange::encryptSelected(
                [$deleted_at_column => $this->getRawOriginal($deleted_at_column)],
                $this->encryptedVersionable,
            ),
            strategy: VersionStrategy::DIFF,
            userId: $this->getVersionUserId(),
            encryptedAttributes: $this->encryptedVersionable,
        ));
    }

    /**
     * A hard delete removes the live row, so its tombstone must be a self-contained
     * SNAPSHOT: it cannot rely on a diff chain that the deletion itself breaks.
     * A soft delete is only an update of the deleted-at column and the row survives.
     * With soft deletes switched off for the model, a delete removes the row too, though
     * it is not flagged as forced while `deleting` runs.
     */
    private function isHardDelete(): bool
    {
        if (! method_exists($this, 'isForceDeleting')) {
            return true;
        }

        if ($this->isForceDeleting()) {
            return true;
        }

        return method_exists($this, 'softDeletesEnabledBySettings') && ! $this->softDeletesEnabledBySettings();
    }

    /**
     * An update that clears the deleted-at column takes the record out of the bin.
     *
     * @param  list<string>  $keys
     */
    private function isLeavingTheBin(array $keys): bool
    {
        $deleted_at_column = $this->getVersionDeletedAtColumn();

        return $deleted_at_column !== null
            && in_array($deleted_at_column, $keys, true)
            && $this->getRawOriginal($deleted_at_column) !== null
            && $this->getAttributes()[$deleted_at_column] === null;
    }

    /**
     * Runs a delete inside the root's revision scope; a delete that removes the row goes through the hard-delete
     * coordinator, which reads the aggregate first (D44). The `delete()` a bin's force delete calls in turn is
     * already inside the coordinator and runs as it is.
     *
     * @param  Closure(): (bool|int|null)  $delete
     */
    private function deleteInRevisionScope(Closure $delete, bool $force): bool|int|null
    {
        if (! $this->exists || ! static::$versioning || $this->getVersionStrategy() === false) {
            return $delete();
        }

        $manager = app(VersionSetManagerInterface::class);

        if ($manager->isBeingHardDeleted($this)) {
            return $delete();
        }

        $hard = $force || $this->isHardDelete();
        $operation = $hard
            ? fn (): bool|int|null => app(HardDeleteCoordinator::class)->delete($this, $this->hardDeleteSnapshot(), $delete)
            : $delete;

        return $manager->run(
            VersionSetRoot::forModel($this),
            $operation,
            $manager->current() === null
                ? new VersionSetOptions(reason: $hard ? HardDeleteCoordinator::MANUAL_REASON : null, actor: $this->getVersionUserId())
                : null,
        );
    }

    /**
     * The aggregate as the hard delete finds it, in the rows of the snapshot set (D55): the aggregate image as
     * `deleted` rows with the image in `original_contents`, and one row per origin. Read after the scope locked the
     * root, before the delete and its cascades remove the parts.
     *
     * @return list<VersionChange>
     */
    private function hardDeleteSnapshot(): array
    {
        $snapshot = array_map(
            fn (VersionChange $row): VersionChange => $this->imageRow(VersionChangeType::Deleted, [], $row->relationPath, $row->subjectKey, $row->contents),
            $this->aggregateImage(VersionChangeType::Deleted, VersionChangeType::Deleted, VersionChangeType::Deleted),
        );

        $origin = new RecordOrigin;
        $origin->setConnection($this->getConnectionName());
        $origin_fields = array_values(array_diff($origin->getFillable(), ['referable_type', 'referable_id']));

        foreach ($origin->newQuery()->where('referable_type', $this->getMorphClass())->where('referable_id', $this->getKey())->orderBy('id')->get() as $record_origin) {
            $snapshot[] = $this->imageRow(VersionChangeType::Deleted, [], 'origin', ['id' => $record_origin->getKey()], Arr::only($record_origin->getAttributes(), $origin_fields));
        }

        return $snapshot;
    }

    /**
     * @param  array<string, mixed>  $contents
     * @param  array<string, mixed>|null  $subjectKey
     * @param  array<string, mixed>  $originalContents
     */
    private function imageRow(VersionChangeType $type, array $contents, ?string $relationPath = null, ?array $subjectKey = null, array $originalContents = []): VersionChange
    {
        return new VersionChange(
            model: $this,
            type: $type,
            originalContents: $originalContents,
            contents: $contents,
            strategy: VersionStrategy::SNAPSHOT,
            userId: $this->getVersionUserId(),
            encryptedAttributes: $relationPath === null ? $this->encryptedVersionable : [],
            relationPath: $relationPath,
            subjectKey: $subjectKey,
        );
    }

    /**
     * Whether a save of this model opens its revision scope: a root whose history is on, that owns translations or
     * registers relations, with something to write (D34). The others keep Eloquent's save and no extra transaction.
     */
    private function opensRevisionScopeOnSave(): bool
    {
        if (! static::$versioning || $this->getVersionStrategy() === false) {
            return false;
        }

        $owns_parts = method_exists($this, 'translations')
            || (method_exists($this, 'hasRegisteredRelations') && $this->hasRegisteredRelations());

        if (! $owns_parts) {
            return false;
        }

        return ! $this->exists
            || $this->isDirty()
            || (property_exists($this, 'pending_translations') && $this->pending_translations !== []);
    }

    private function getVersionDeletedAtColumn(): ?string
    {
        return method_exists($this, 'getDeletedAtColumn')
            ? $this->getDeletedAtColumn()
            : null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function filterVersionableImage(array $attributes): array
    {
        return Arr::only($attributes, $this->filterVersionableKeys(array_keys($attributes)));
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private function filterVersionableKeys(array $keys, bool $includeDeletedAt = false): array
    {
        $versionable = $this->getVersionable();

        if ($versionable !== []) {
            $allowed = $includeDeletedAt ? [...$versionable, 'deleted_at'] : $versionable;
            $keys = array_values(array_intersect($keys, $allowed));
        }

        return array_values(array_diff($keys, $this->getDontVersionable()));
    }

    private function getUser(int $userId): ?User
    {
        $user_class = user_class();

        /** @var User $user */
        $user = new $user_class;

        return $user->newQueryWithoutScopes()->find($userId);
    }

    // // TODO: sarà sicuramente da overridare per via delle primary key multiple
    // public function versions(): MorphMany
    // {
    // 	$version_model = $this->getVersionModel();
    // 	if (class_uses_trait($version_model, HasCompositeKey::class) || is_a($version_model, Pivot::class)) {
    // 		//TODO: da finire di scrivere, devo in qualche modo
    // 		return $this->morphMany($version_model, 'versionable', 'versionable_type', 'versionable_id');
    // 	}
    // 	return $this->morphMany($version_model, 'versionable');
    // }
}
