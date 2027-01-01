<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Concerns;

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes as EloquentSoftDeletes;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Approvals\PendingDeletionLock;
use Laraplate\Core\Approvals\PendingDeletionStrategy;
use Laraplate\Core\Authorization\ActingAs;
use Laraplate\Core\Cache\Labels\CacheLabelInvalidator;
use Laraplate\Core\Casts\CrudExecutor;
use Laraplate\Core\Contracts\ITranslatableModel;
use Laraplate\Core\Enums\RevertMode;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Helpers\ModelKey;
use Laraplate\Core\Models\Approval;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\Crud\RelationAuthorizer;
use Laraplate\Core\Services\ModificationVoteService;
use Laraplate\Core\SoftDeletes\SoftDeletes;
use Laraplate\Core\Support\PermissionName;
use LogicException;
use TypeError;

/**
 * Captures a write that its author may not apply alone, as a Modification waiting for approval.
 *
 * Derived from cloudcake/laravel-approval (MIT), see NOTICES/laravel-approval.md: the capture
 * body, the modifications relation and applyModificationChanges() were the package's.
 *
 * @phpstan-require-extends \Illuminate\Database\Eloquent\Model
 *
 * @phpstan-type HasApprovalsType HasApprovals
 */
trait HasApprovals
{
    /**
     * The key of a captured change that holds the staged translations, `{locale: {field: value}}`.
     */
    public const string TRANSLATIONS_KEY = 'translations';

    /**
     * The key of a captured change that holds the membership of the relations, `{relation: [ids]}`.
     */
    public const string RELATIONS_KEY = 'relations';

    /**
     * The membership a relation sync is about to give the relations, staged so that the capture sees it.
     *
     * @var array<string, list<int>>
     */
    protected array $pending_relation_sync = [];

    /**
     * How many approvals mark the captured write as accepted.
     */
    protected int $approversRequired = 1;

    /**
     * How many disapprovals mark it as rejected.
     */
    protected int $disapproversRequired = 1;

    /**
     * Whether an approved diff is written to the model.
     */
    protected bool $updateWhenApproved = true;

    /**
     * Set while an approved modification is being written, so the listener lets it through.
     */
    private bool $forcedApprovalUpdate = false;

    /**
     * The request the last intercepted operation was turned into, so the caller can tell a
     * captured write from one that happened.
     */
    private ?Modification $pendingModification = null;

    /**
     * Intercept every save, delete and restore, and capture it when the writer may not apply
     * it alone. Laravel's forceDelete() fires `deleting` too (with isForceDeleting() true), so
     * listening to `deleting` covers both kinds of deletion; a restore refused by `restoring`
     * never reaches the save it would have made. A model without soft deletes has no restore.
     * While a deletion waits, a Block model refuses to save and a Hide model is filtered out
     * for the users who cannot decide on it.
     *
     * Derived from cloudcake/laravel-approval (MIT), see NOTICES/laravel-approval.md.
     */
    public static function bootHasApprovals(): void
    {
        static::saving(static function (self $item): ?bool {
            if ($item->exists && ! $item->isForcedApprovalUpdate() && $item->pendingDeletionStrategy() === PendingDeletionStrategy::Block) {
                $blocked = array_diff(array_keys($item->getDirty()), $item->attributesWritableWhilePendingDeletion(), [$item->getUpdatedAtColumn()]);

                if ($blocked !== [] && $item->modifications()->activeOnly()->whereIn('operation', [Operation::Delete->value, Operation::ForceDelete->value])->exists()) {
                    throw PendingDeletionLock::for($item::class, ModelKey::of($item));
                }
            }

            if ($item->shouldCapture($item->exists ? Operation::Update : Operation::Create) && $item->requiresApprovalWhen($item->getDirtyForApproval()) === true) {
                // Model validation runs on creating/updating, which a captured write never reaches:
                // validate here so a pending request only ever carries data the model accepts.
                if (method_exists($item, 'validateWithRules') && ! $item->shouldSkipValidation()) {
                    $item->validateWithRules($item->exists ? CrudExecutor::UPDATE : CrudExecutor::INSERT);
                }

                return static::captureSave($item);
            }

            $item->setForcedApprovalUpdate(false);

            return null;
        });

        // A record deleted for good can no longer receive the changes still waiting for approval, so they are
        // closed. The rows stay, with their votes: they are the record of who asked and who approved, the
        // deletion itself included when it was approved. A move to the bin changes nothing.
        static::deleted(static function (self $item): void {
            if (! $item->exists) {
                $modifications = $item->modifications();
                $modifications->activeOnly()->toBase()->update(['active' => false]);
                // A mass update fires no model event: flush the modifications table after its commit.
                app(CacheLabelInvalidator::class)->flushTable($modifications->getRelated()->getTable(), $item);
            }
        });

        static::deleting(static function (self $item): ?bool {
            $operation = $item->deletionOperation();

            return $item->shouldCapture($operation) && $item->requiresApprovalForOperation($operation)
                ? static::captureOperation($item, $operation)
                : null;
        });

        static::addGlobalScope(PendingDeletionStrategy::HIDE_SCOPE, static function (Builder $query): void {
            $model = $query->getModel();

            if ($model->pendingDeletionStrategy() !== PendingDeletionStrategy::Hide) {
                return;
            }

            $user = Auth::user();

            // Nobody authenticated in the console: commands, queue workers, search indexing,
            // exports. They see everything, exactly as capture is skipped in console. Hide answers
            // "who may not see a record they cannot decide on", which is a question about a person;
            // a pending deletion must not quietly change what background work reads.
            if (! $user instanceof User && App::runningInConsole()) {
                return;
            }

            // Nobody authenticated inside a request is an anonymous visitor read before the anonymous
            // account was put on the guard: the web surface resolves it at its first permission check,
            // so an earlier read (route model binding, a page that skips the CRUD) has no user yet. A
            // visitor cannot decide on a deletion, so the record is hidden, as for the anonymous account.
            if ($user instanceof User && resolve(AuthorizationService::class)->userHolds($user, PermissionName::forModel($model, 'approve'))) {
                return;
            }

            $query->withoutPendingDeletion();
        });

        if (! method_exists(static::class, 'restoring')) {
            return;
        }

        static::restoring(static function (self $item): ?bool {
            if (! $item->trashed()) {
                return null;
            }

            return $item->shouldCapture(Operation::Restore) && $item->requiresApprovalForOperation(Operation::Restore)
                ? static::captureOperation($item, Operation::Restore)
                : null;
        });
    }

    /**
     * Turn a delete, force delete or restore into a request waiting for approval. The request
     * carries no diff, only the operation. A record has at most one pending request per
     * operation: repeating it, by anybody, joins the pending one, whose author and quorum stay
     * as they are (two pending deletions would leave the second one acting on a record the
     * first already removed).
     *
     * @param  Model&self  $item
     */
    public static function captureOperation(Model $item, Operation $operation): bool
    {
        $existing = $item->pendingOperationRequest($operation);

        $modification = $existing ?? new Modification();
        $modification->active = true;
        $modification->operation = $operation;
        $modification->modifications = [];
        $modification->md5 = md5($operation->value . '|' . $item::class . '|' . ModelKey::of($item));

        if ($existing === null) {
            $modification->approvers_required = $item->approversRequired;
            $modification->disapprovers_required = $item->disapproversRequired;

            $modifier = $item->modifier();

            if ($modifier !== null) {
                $modification->modifier()->associate($modifier);
            }

            $item->modifications()->save($modification);
        } else {
            $modification->save();
        }

        $item->applyAuthorApproveCredit($modification);
        $item->pendingModification = $modification->active ? $modification : null;

        // What waits for approval must not be written by a later save of this instance.
        if ($item instanceof ITranslatableModel) {
            $item->clearPendingTranslations();
        }

        $item->clearStagedRelationSync();

        return false;
    }

    /**
     * Capture a pending modification, then apply the writer's approve-permission credit when N > 1.
     *
     * Saving the same diff again reuses the author's own pending request and leaves its quorum
     * as it is: the quorum may have been set after capture (AI moderation does), and resetting
     * it would leave a decision the votes already reach unapplied. Another author saving the
     * same diff gets a request of their own, so nobody takes over a request others voted on.
     *
     * @param  Model&self  $item
     */
    public static function captureSave($item): bool
    {
        $diff = collect($item->getDirtyForApproval())
            ->transform(static function ($change, $key) use ($item): array {
                if ($key === self::TRANSLATIONS_KEY && $item instanceof ITranslatableModel) {
                    return ['original' => $item->storedTranslationsFor($change), 'modified' => $change];
                }

                if ($key === self::RELATIONS_KEY) {
                    return ['original' => $item->currentRelationMembership(array_keys($change)), 'modified' => $change];
                }

                return [
                    'original' => $item->getOriginal($key),
                    'modified' => $item->{$key},
                ];
            })->all();
        $md5 = md5(json_encode($diff, JSON_THROW_ON_ERROR));
        $modifier = $item->modifier();

        $pending_request = $item->modifications()->activeOnly()->where('md5', $md5);

        if ($modifier !== null) {
            $pending_request->where('modifier_type', $modifier::class)->where('modifier_id', $modifier->getKey());
        } else {
            $pending_request->whereNull('modifier_id');
        }

        $has_modification_pending = $pending_request->first();

        $modification = $has_modification_pending ?? new Modification();
        $modification->active = true;
        $modification->modifications = $diff;
        $modification->md5 = $md5;
        $modification->operation = $item->{$item->getKeyName()} === null ? Operation::Create : Operation::Update;

        if ($has_modification_pending === null) {
            $modification->approvers_required = $item->approversRequired;
            $modification->disapprovers_required = $item->disapproversRequired;

            if ($modifier !== null) {
                $modifier_key = ModelKey::of($modifier);
                $modification->modifier_id = is_int($modifier_key) ? $modifier_key : null;
                $modification->modifier_type = $modifier::class;
            }

            $item->modifications()->save($modification);
        } else {
            $modification->save();
        }

        $item->applyAuthorApproveCredit($modification);
        $item->pendingModification = $modification->active ? $modification : null;

        return false;
    }

    /**
     * @return list<Operation>
     */
    public function approvalOperations(): array
    {
        return Operation::cases();
    }

    /**
     * How the record behaves while its deletion waits for approval. Block by default: the
     * record stays visible and refuses changes.
     */
    public function pendingDeletionStrategy(): PendingDeletionStrategy
    {
        return PendingDeletionStrategy::Block;
    }

    /**
     * Attributes that system writes may still change on a Block record whose deletion waits,
     * such as counters or sync timestamps. `updated_at` is always writable.
     *
     * @return list<string>
     */
    public function attributesWritableWhilePendingDeletion(): array
    {
        return [];
    }

    /**
     * The request the last intercepted operation on this instance became, or null when the
     * operation ran, including when the author's own credit completed the quorum at once.
     */
    public function pendingModification(): ?Modification
    {
        return $this->pendingModification;
    }

    /**
     * Whether the operation would be sent for approval, without running it.
     */
    public function wouldRequireApproval(Operation $operation): bool
    {
        return $this->shouldCapture($operation) && $this->requiresApprovalForOperation($operation);
    }

    /**
     * Turn a revert into a request waiting for approval (D62): one request per record and revert asked (revision,
     * expected revision, mode, force), joined by whoever asks for the same revert again, its author and quorum kept. Approving it runs the revert with the
     * expected revision it carries.
     *
     * @param  array{revision: int, expected_revision: int, mode: string, force: bool}  $request
     * @return Modification|null the pending request, or null when the author's own credit completed the quorum and the
     *                           revert already ran
     */
    public function captureRevertRequest(array $request): ?Modification
    {
        // The whole request is the key: asking again for the same revert joins it, a different one (another mode,
        // force, or expected revision) is a request of its own, so nobody rewrites a request others voted on.
        $md5 = md5(implode('|', [Operation::Revert->value, static::class, ModelKey::of($this), $request['revision'], $request['expected_revision'], $request['mode'], $request['force'] ? 'force' : '']));
        $existing = $this->modifications()->activeOnly()->where('operation', Operation::Revert->value)->where('md5', $md5)->first();

        $modification = $existing ?? new Modification();
        $modification->active = true;
        $modification->operation = Operation::Revert;
        $modification->modifications = $request;
        $modification->md5 = $md5;

        if ($existing === null) {
            $modification->approvers_required = $this->approversRequired;
            $modification->disapprovers_required = $this->disapproversRequired;

            $modifier = $this->modifier();

            if ($modifier !== null) {
                $modification->modifier()->associate($modifier);
            }

            $this->modifications()->save($modification);
        } else {
            $modification->save();
        }

        $this->applyAuthorApproveCredit($modification);
        $this->pendingModification = $modification->active ? $modification : null;

        return $this->pendingModification;
    }

    public function pendingOperationRequest(Operation $operation): ?Modification
    {
        return $this->modifications()->activeOnly()->where('operation', $operation->value)->first();
    }

    public function isForcedApprovalUpdate(): bool
    {
        return $this->forcedApprovalUpdate;
    }

    public function setForcedApprovalUpdate(bool $forced = true): void
    {
        $this->forcedApprovalUpdate = $forced;
    }

    /**
     * Whoever is writing, recorded on the modification as its author.
     */
    public function modifier(): ?Model
    {
        $user = Auth::user();

        return $user instanceof Model ? $user : null;
    }

    /**
     * Declared again over RequiresApproval, which returns a bare MorphMany against a
     * configurable class: nothing downstream knew what was on the other end, and the
     * scopes the Modification model carries (activeOnly, inactiveOnly) resolved against
     * Model instead. The class is no longer configurable because the model is ours.
     *
     * @return MorphMany<Modification, $this>
     */
    public function modifications(): MorphMany
    {
        return $this->morphMany(Modification::class, 'modifiable');
    }

    /**
     * Apply a decided modification to the model, or record the decision when nothing is
     * applied. An approved delete, force delete or restore runs the operation; an approved
     * create or update writes its diff. Either way the modification is deactivated and kept.
     * Called only by ModificationVoteService, which wraps it in the vote's transaction.
     *
     * Derived from cloudcake/laravel-approval (MIT), see NOTICES/laravel-approval.md.
     */
    public function applyModificationChanges(Modification $modification, bool $approved): void
    {
        if ($approved && ! $modification->operation->carriesDiff()) {
            $this->setForcedApprovalUpdate(true);

            try {
                match ($modification->operation) {
                    Operation::Delete => $this->delete(),
                    Operation::ForceDelete => method_exists($this, 'forceDelete') ? $this->forceDelete() : $this->delete(),
                    Operation::Restore => $this->restore(),
                    Operation::Revert => $this->applyApprovedRevert($modification),
                    default => null,
                };
            } finally {
                $this->setForcedApprovalUpdate(false);
            }

            $this->settleModification($modification);

            return;
        }

        if ($approved && $this->updateWhenApproved) {
            $this->setForcedApprovalUpdate(true);

            // The record, its translations and its relations are one revision of it, as when they are written directly.
            $apply = function () use ($modification): void {
                foreach ($modification->modifications as $key => $change) {
                    if ($key === self::TRANSLATIONS_KEY && $this instanceof ITranslatableModel) {
                        $this->fillTranslations($change['modified']);

                        continue;
                    }

                    if ($key === self::RELATIONS_KEY) {
                        foreach ($change['modified'] as $name => $ids) {
                            $relation = $this->{$name}();

                            if ($relation instanceof BelongsToMany) {
                                $relation->sync($ids);
                            }
                        }

                        continue;
                    }

                    $this->{$key} = $change['modified'];
                }

                $this->save();
            };

            method_exists($this, 'withinRevision') ? $this->withinRevision($apply) : $apply();

            $this->settleModification($modification);

            return;
        }

        if ($approved === false) {
            $this->settleModification($modification);
        }
    }

    public function initializeHasApprovals(): void
    {
        if (preview()) {
            $this->append('preview');
            $this->makeHidden('preview');
        }
    }

    public function toArray(?array $parsed = null): array
    {
        if (! $this->preview) {
            return parent::toArray();
        }

        $preview = array_merge($this->preview, $this->relationsToArray());
        $preview['_'] = array_merge($this->attributesToArray());

        foreach ($preview['_'] as $key => $value) {
            if ($preview[$key] === $value) {
                unset($preview['_'][$key]);
            }
        }

        return $preview;
    }

    /**
     * Stages the membership a relation sync is about to give the many-to-many relations of this record. A pivot
     * dirties no attribute, so without this a sync is invisible to the capture: it joins the change set under
     * {@see self::RELATIONS_KEY}, and a write that needs approval is captured with it instead of being applied.
     *
     * @param  array<string, list<int>>  $membership
     */
    public function stageRelationSync(array $membership): void
    {
        foreach ($membership as $name => $ids) {
            sort($ids);
            $this->pending_relation_sync[$name] = array_values($ids);
        }
    }

    public function clearStagedRelationSync(): void
    {
        $this->pending_relation_sync = [];
    }

    /**
     * The ids now attached to the named many-to-many relations, in the shape of a staged membership.
     *
     * @param  list<string>  $names
     * @return array<string, list<int>>
     */
    public function currentRelationMembership(array $names): array
    {
        $current = [];

        foreach ($names as $name) {
            $relation = $this->{$name}();

            if (! $relation instanceof BelongsToMany) {
                continue;
            }

            $ids = $this->exists ? $relation->pluck($relation->getRelated()->getQualifiedKeyName())->map(static fn (mixed $id): int => (int) $id)->all() : [];
            sort($ids);
            $current[$name] = array_values($ids);
        }

        return $current;
    }

    /**
     * Refuses a relation sync that the save guards of this model would have refused had the sync been a save: they
     * hang on a dirty attribute, and a sync dirties none. The approval is not among them: a sync that needs it is
     * staged with {@see self::stageRelationSync()} and captured by the save like any other change.
     *
     * @throws PendingDeletionLock when the record's deletion waits and the model blocks changes meanwhile
     */
    public function assertRelationSyncAllowed(): void
    {
        if (! $this->exists || $this->isForcedApprovalUpdate() || ! $this->shouldCapture(Operation::Update)) {
            return;
        }

        if (
            $this->pendingDeletionStrategy() === PendingDeletionStrategy::Block
            && $this->modifications()->activeOnly()->whereIn('operation', [Operation::Delete->value, Operation::ForceDelete->value])->exists()
        ) {
            throw PendingDeletionLock::for(static::class, ModelKey::of($this));
        }
    }

    /**
     * Whether the record would send for approval a change of its text or of its relations that is about to be written
     * to their own tables, where no save of the record sees it. The change is staged on a copy, so the rule finds it
     * where a save would have it; of a relation it finds that it changes, not its new members. A locale the application
     * does not have cannot be staged, and the rule finds it all the same: refusing it is up to who writes it.
     *
     * @param  array<string, array<string, mixed>>  $translations  `{locale: {field: value}}`
     * @param  list<string>  $relations  what names the relations that change
     */
    public function partsWouldRequireApproval(array $translations = [], array $relations = []): bool
    {
        $staged = clone $this;
        $staged->stageRelationSync(array_fill_keys($relations, []));

        if ($staged instanceof ITranslatableModel) {
            $staged->fillTranslations(array_intersect_key($translations, array_flip(LocaleContext::getAvailable())));
        }

        $changes = $staged->getDirtyForApproval();

        if ($translations !== []) {
            $changes[self::TRANSLATIONS_KEY] ??= $translations;
        }

        return $staged->shouldCapture(Operation::Update) && $staged->requiresApprovalWhen($changes);
    }

    /**
     * The change set a capture decides on. `getDirty()` for most models; a model whose write
     * goes through a staging area (translations, pending scores) folds it in here, as
     * {@see \Laraplate\CMS\Models\Comment::getDirtyForApproval()} does.
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForApproval(): array
    {
        $dirty = $this->getDirty();

        // The translations wait in a staging area outside the attribute bag, so getDirty() misses them: a write of
        // the text alone would change nothing the capture can see, and a mixed write would lose the text.
        if ($this instanceof ITranslatableModel && $this->pendingTranslations() !== []) {
            $dirty[self::TRANSLATIONS_KEY] = $this->pendingTranslations();
        }

        if ($this->pending_relation_sync !== []) {
            $dirty[self::RELATIONS_KEY] = $this->pending_relation_sync;
        }

        return $dirty;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function getPreviewAttribute(): ?array
    {
        // preview(), not session('preview'): on app/api the flag is request-scoped and
        // the session is deliberately unread.
        if (! preview()) {
            return null;
        }

        // The preview shows the values somebody proposed and nobody approved yet: only to a caller who may change
        // or approve the record.
        if (! resolve(RelationAuthorizer::class)->actingUserMaySeePendingChanges($this)) {
            return null;
        }

        $preview = $this->attributesToArray();

        /** @var Modification $modification */
        foreach ($this->modifications()->activeOnly()->oldest()->select(['operation', 'modifications'])->cursor() as $modification) {
            // Only creates and updates carry a diff: a revert request carries what it reverts to.
            if (! $modification->operation->carriesDiff()) {
                continue;
            }

            /** @phpstan-ignore property.notFound */
            foreach ($modification->modifications as $key => $mod) {
                $preview[$key] = $mod['modified'];
            }
        }

        return $preview;
    }

    /**
     * Records with no deletion waiting for approval.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withoutPendingDeletion(Builder $query): void
    {
        $query->whereDoesntHave('modifications', static fn (Builder $modifications): Builder => $modifications
            ->where('active', true)
            ->whereIn('operation', [Operation::Delete->value, Operation::ForceDelete->value]));
    }

    /**
     * @param  array<string, mixed>  $modifications
     *
     * @throws BindingResolutionException
     * @throws InvalidArgumentException
     * @throws TypeError
     */
    protected function requiresApprovalWhen($modifications): bool
    {
        return $modifications !== [] && $this->approvalGate();
    }

    /**
     * Whether this operation needs approval. Default: the shared rule, which knows nothing
     * about fields, so an operation without a diff needs no special case. A model overrides
     * this to exempt some states, as Content does for drafts.
     */
    protected function requiresApprovalForOperation(Operation $operation): bool
    {
        return $this->approvalGate();
    }

    /**
     * The shared write rule, with no change set in it: console never needs approval (unless it
     * writes on behalf of a person, {@see ActingAs}, who is held to the rule of a request), a
     * superadmin never does, and a writer holding `approve` does not when one approval is
     * enough. Extracted so requiresApprovalWhen() and requiresApprovalForOperation() share
     * it without either having to fake the other's argument.
     */
    protected function approvalGate(): bool
    {
        if (App::runningInConsole() && ! ActingAs::inProgress()) {
            return false;
        }

        /** @var User|null $user */
        $user = Auth::user();

        // Whatever a superadmin writes is approved by definition.
        if ($user instanceof User && $user->isSuperAdmin()) {
            return false;
        }

        return ! ($user instanceof User && $this->writerHasApproveCredit($user) && $this->approversRequired <= 1);
    }

    protected function shouldCapture(Operation $operation): bool
    {
        return ! $this->isForcedApprovalUpdate() && in_array($operation, $this->approvalOperations(), true);
    }

    /**
     * Soft delete unless the model has none, the caller forces the deletion, or the table's
     * soft delete is switched off in settings: then the row would really go.
     */
    protected function deletionOperation(): Operation
    {
        $traits = class_uses_recursive($this);
        $soft = isset($traits[EloquentSoftDeletes::class]) || isset($traits[SoftDeletes::class]);

        if (! $soft || (method_exists($this, 'isForceDeleting') && $this->isForceDeleting())) {
            return Operation::ForceDelete;
        }

        if (method_exists($this, 'softDeletesEnabledBySettings') && ! $this->softDeletesEnabledBySettings()) {
            return Operation::ForceDelete;
        }

        return Operation::Delete;
    }

    /**
     * One write-time approve credit from `approve.{connection}.{table}`, held on the request's guard and within
     * the abilities of the writer's token.
     */
    protected function writerHasApproveCredit(User $user): bool
    {
        return resolve(AuthorizationService::class)->userHolds($user, PermissionName::forModel($this, 'approve'));
    }

    /**
     * When N > 1 and the writer holds approve permission, record one automatic Approval
     * (meta source: author_approve_permission). Does not apply when N = 1 (no mod created).
     */
    protected function applyAuthorApproveCredit(Modification $modification): void
    {
        if ((int) $modification->approvers_required <= 1) {
            return;
        }

        /** @var User|null $user */
        $user = Auth::user();

        if (! $user instanceof User || ! $this->writerHasApproveCredit($user)) {
            return;
        }

        $connection = $modification->getConnectionName() ?? $this->getConnectionName();

        (new Approval())->setConnection($connection)->newQuery()->updateOrCreate([
            'approver_id' => $user->getKey(),
            'approver_type' => $user::class,
            'modification_id' => $modification->getKey(),
        ], [
            'reason' => null,
            'meta' => ['source' => 'author_approve_permission'],
        ]);

        $modification->refresh();

        if ((int) $modification->approversRemaining <= 0) {
            resolve(ModificationVoteService::class)->applyAuthorCredit($modification, $this);
        }
    }

    /**
     * Runs an approved revert with what its request carries. A record changed since the request refuses it with a
     * conflict, which rolls the vote back: the request stays pending.
     */
    private function applyApprovedRevert(Modification $modification): void
    {
        $request = $modification->modifications;

        throw_unless(
            method_exists($this, 'revertToRevision') && is_array($request) && is_numeric($request['revision'] ?? null) && is_numeric($request['expected_revision'] ?? null),
            LogicException::class,
            'A revert request names a revision and an expected revision of a versioned record.',
        );

        $this->revertToRevision(
            (int) $request['revision'],
            (int) $request['expected_revision'],
            RevertMode::tryFrom(is_string($request['mode'] ?? null) ? $request['mode'] : '') ?? RevertMode::Complete,
            (bool) ($request['force'] ?? false),
        );
    }

    /**
     * A decided modification is deactivated and kept, so the decision stays on record.
     */
    private function settleModification(Modification $modification): void
    {
        $modification->active = false;
        $modification->save();
    }
}
