<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Enums\VersionCaptureQuality;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Versioning\Data\VersionSetOptions;
use Laraplate\Core\Versioning\Data\VersionSetRoot;
use Laraplate\Core\Versioning\Exceptions\PendingVersionSequenceException;
use Laraplate\Core\Versioning\Exceptions\VersionSequenceMismatchException;
use LogicException;

/**
 * The version set of one root inside a scope of the version-set manager: its options, its row, written lazily on
 * the first version, and the sequence of its rows. A scope holds one of these per root it touches (D43).
 */
final class ActiveVersionSet
{
    private ?VersionSet $version_set = null;

    /**
     * The kind the set row is stored with when it differs from the scope's options (D53, D60).
     */
    private ?VersionSetKind $stored_kind = null;

    /**
     * The sequence of the first row of the aggregate image appended to a set stored as a baseline (D45).
     */
    private ?int $baseline_from_sequence = null;

    private int $sequence = 0;

    private bool $sequence_allocated = false;

    private bool $version_written = false;

    private bool $root_row_written = false;

    private bool $translation_row_written = false;

    /**
     * Whether the hard-delete coordinator is deleting the root: what the delete itself writes stays out of the
     * snapshot set (D54).
     */
    private bool $being_hard_deleted = false;

    public function __construct(
        private readonly VersionSetRoot $root,
        private readonly string $connection_name,
        private readonly VersionSetOptions $options,
        private readonly VersionCaptureQuality $capture = VersionCaptureQuality::Atomic,
        private readonly bool $locked = true,
    ) {}

    /**
     * Whether the scope locked the root's row when the set opened: a set opened by another root's write is not.
     */
    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function capture(): VersionCaptureQuality
    {
        return $this->capture;
    }

    public function root(): VersionSetRoot
    {
        return $this->root;
    }

    public function options(): VersionSetOptions
    {
        return $this->options;
    }

    /**
     * Whether this set is a revert: the context in which a change restores what was, so nothing derived from it, such
     * as an automatic translation, is redone (D36). It lives as long as the revert and ends with it, also on failure.
     */
    public function isRevert(): bool
    {
        return $this->options->kind === VersionSetKind::Revert;
    }

    /**
     * Whether this set is a revert of that very instance: its own save is then the revert writing, which a guard of
     * ordinary writes reads differently (a record in the bin may be reverted, and the revert has its own permission).
     */
    public function isRevertOf(Model $model): bool
    {
        return $this->isRevert() && $model === $this->root->model();
    }

    public function connectionName(): string
    {
        return $this->connection_name;
    }

    public function versionSet(): VersionSet
    {
        if ($this->version_set instanceof VersionSet) {
            return $this->version_set;
        }

        $version_set = new VersionSet;
        $version_set->setConnection($this->connection_name);
        // The actor is resolved here, once, and stored: the rows of the set copy it, so a set opened without an actor
        // still agrees with them.
        $resolver = resolve(VersionActorResolver::class);
        $actor_id = $this->options->actorId() ?? $resolver->resolve();
        $version_set->forceFill([
            'uuid' => (string) str()->uuid(),
            'root_type' => $this->root->type(),
            'root_id' => $this->root->id(),
            'root_connection_ref' => $this->root->connectionName(),
            'root_table_ref' => $this->root->tableName(),
            config('versionable.user_foreign_key', 'user_id') => $actor_id,
            'impersonator_id' => $resolver->impersonatorFor($actor_id),
            'kind' => $this->stored_kind ?? $this->options->kind,
            'capture' => $this->capture,
            'reason' => $this->options->reason,
            'reverted_from_set_id' => $this->options->revertedFromId(),
        ])->saveOrFail();
        $this->version_set = $version_set;

        return $version_set;
    }

    /**
     * Stores the set as a baseline: its first row is the creation of its root, a complete anchor (D53). The
     * scope's options keep their kind, so a nested run() with ordinary options still joins it (D60). Too late
     * once the set row exists, and never for a revert.
     */
    public function storeAsBaseline(): void
    {
        if (! $this->version_set instanceof VersionSet && $this->options->kind === VersionSetKind::Change) {
            $this->stored_kind = VersionSetKind::Baseline;
        }
    }

    /**
     * Stores the set as a baseline whose whole aggregate is appended from the next row on, after the set's own rows
     * (D45, D53). The set row may already exist: `finish()` writes the kind and the first sequence of the image.
     * Never for a revert or a set that is not a change.
     */
    public function storeAsBaselineFromNextRow(): void
    {
        if ($this->options->kind === VersionSetKind::Change) {
            $this->stored_kind = VersionSetKind::Baseline;
            $this->baseline_from_sequence = $this->sequence + 1;
        }
    }

    public function isStoredAsBaseline(): bool
    {
        return $this->stored_kind === VersionSetKind::Baseline;
    }

    public function hasWrittenVersions(): bool
    {
        return $this->version_written;
    }

    public function markBeingHardDeleted(bool $being_hard_deleted): void
    {
        $this->being_hard_deleted = $being_hard_deleted;
    }

    public function isBeingHardDeleted(): bool
    {
        return $this->being_hard_deleted;
    }

    public function nextSequence(): int
    {
        $this->versionSet();

        if ($this->sequence_allocated) {
            throw new LogicException('The allocated version sequence must be recorded before requesting another.');
        }

        $this->sequence_allocated = true;

        return $this->sequence + 1;
    }

    /**
     * Notes which stream a written row belongs to: the root's own columns, or a translation of it.
     */
    public function noteStream(?string $relationPath): void
    {
        if ($relationPath === null) {
            $this->root_row_written = true;
        } elseif ($relationPath === 'translations') {
            $this->translation_row_written = true;
        }
    }

    /**
     * Whether the revision changed the root's translations but not its own row: the form's lock version covers the
     * translations, so it must rise once all the same (D23). Membership changes do not count.
     */
    public function changedOnlyTranslations(): bool
    {
        return $this->translation_row_written && ! $this->root_row_written;
    }

    public function markVersionWritten(): void
    {
        if (! $this->version_set instanceof VersionSet || ! $this->sequence_allocated) {
            throw new LogicException('A version sequence must be allocated before recording a write.');
        }

        $this->sequence++;
        $this->sequence_allocated = false;
        $this->version_written = true;
    }

    /**
     * Checks the rows against the confirmed sequences, removes a set that received no row and stamps the root of a
     * set whose root was saved during the scope.
     */
    public function finish(): void
    {
        if ($this->sequence_allocated) {
            throw new PendingVersionSequenceException;
        }

        if (! $this->version_set instanceof VersionSet) {
            return;
        }

        $persisted_sequences = $this->version_set->versions()
            ->reorder('sequence')
            ->pluck('sequence')
            ->map(static fn (mixed $sequence): int => (int) $sequence)
            ->values()
            ->all();
        $confirmed_sequences = $this->sequence === 0 ? [] : range(1, $this->sequence);

        if ($persisted_sequences !== $confirmed_sequences) {
            throw new VersionSequenceMismatchException($confirmed_sequences, $persisted_sequences);
        }

        if (! $this->version_written) {
            $this->version_set->deleteOrFail();
            $this->version_set = null;

            return;
        }

        $root_id = $this->root->id();

        if ($root_id === null || $root_id === '') {
            throw new LogicException('A non-empty version set requires a persisted aggregate root.');
        }

        $this->version_set->forceFill([
            'kind' => $this->stored_kind ?? $this->options->kind,
            'root_type' => $this->root->type(),
            'root_id' => $root_id,
            'root_connection_ref' => $this->root->connectionName(),
            'root_table_ref' => $this->root->tableName(),
        ]);

        if ($this->baseline_from_sequence !== null) {
            $this->version_set->setAttribute('baseline_from_sequence', $this->baseline_from_sequence);
        }

        $this->version_set->saveOrFail();
    }
}
