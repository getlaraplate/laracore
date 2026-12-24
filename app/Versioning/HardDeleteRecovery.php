<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\RecordOrigin;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Versioning\Contracts\VersionSetManagerInterface;
use Laraplate\Core\Versioning\Data\RecoveryReport;
use Laraplate\Core\Versioning\Data\VersionSetOptions;
use Laraplate\Core\Versioning\Data\VersionSetRoot;
use Laraplate\Core\Versioning\Exceptions\RecoveryRefusedException;

/**
 * Recreates a record deleted for good from its snapshot (D29, D55): the same key, its columns, each locale, each link
 * whose record still exists, and its import origins, in one revision of reason `recovered` stored as `baseline`, the
 * new creation anchor of the record (D60); then the snapshot is removed. Comments, ratings and media files left with
 * the record and do not come back.
 *
 * It checks no permission: recovering a record deleted for good is for superadmins and the console only (D63), and
 * its callers are the backoffice page and `versions:recover`.
 */
final readonly class HardDeleteRecovery
{
    public function __construct(
        private VersionSetManagerInterface $manager,
        private HardDeleteSnapshots $snapshots,
    ) {}

    /**
     * @param  class-string<Model>  $rootClass
     *
     * @throws RecoveryRefusedException when the record cannot be recovered, before any write
     */
    public function recover(string $rootClass, int|string $rootId): RecoveryReport
    {
        throw_unless(in_array(HasVersions::class, class_uses_recursive($rootClass), true), new RecoveryRefusedException(RecoveryRefusedException::NOT_VERSIONED));

        $prototype = new $rootClass;

        return $prototype->getConnection()->transaction(function () use ($prototype, $rootClass, $rootId): RecoveryReport {
            $snapshot = $this->lockedSnapshot($prototype, $rootId);

            throw_unless($snapshot instanceof VersionSet, new RecoveryRefusedException(RecoveryRefusedException::NO_SNAPSHOT));
            throw_if($prototype->newQueryWithoutScopes()->whereKey($rootId)->exists(), new RecoveryRefusedException(RecoveryRefusedException::KEY_TAKEN));

            /** @var list<Version> $rows */
            $rows = $snapshot->versions()->without('versionable')->reorder('sequence')->get()->all();
            $columns = $prototype->getConnection()->getSchemaBuilder()->getColumns($prototype->getTable());
            [$image, $skipped_columns] = $this->writableImage($prototype, $this->rootImage($prototype, $rows), $columns);
            $missing = $this->missingRequiredColumns($prototype, $image, $columns);

            throw_if($missing !== [], new RecoveryRefusedException(RecoveryRefusedException::MISSING_REQUIRED_VALUE, $missing));

            $record = new $rootClass;
            // Values as the table stores them: a fill would run casts and mutators on them a second time.
            $record->setRawAttributes([...$image, $record->getKeyName() => $rootId]);

            $skipped = [];
            $skipped_origins = [];
            $revision = $this->manager->run(
                VersionSetRoot::forModel($record),
                function () use ($record, $rows, &$skipped, &$skipped_origins): ?int {
                    $this->recreate($record, $rows, $skipped, $skipped_origins);
                    $active = $this->manager->current();

                    return $active?->hasWrittenVersions() === true ? (int) $active->versionSet()->getKey() : null;
                },
                new VersionSetOptions(reason: HardDeleteCoordinator::RECOVERED_REASON),
            );

            VersionSet::query()->whereKey($snapshot->getKey())->delete();

            return new RecoveryReport($record->refresh(), is_int($revision) ? $revision : null, $skipped, $skipped_columns, $skipped_origins);
        });
    }

    /**
     * @param  list<Version>  $rows
     * @param  array<string, list<int|string>>  $skipped
     * @param  list<array{source_key: mixed, external_id: mixed}>  $skippedOrigins
     */
    private function recreate(Model $record, array $rows, array &$skipped, array &$skippedOrigins): void
    {
        $forced = in_array(HasApprovals::class, class_uses_recursive($record), true);

        if ($forced) {
            // A superadmin and the console never need approval; the flag only makes that explicit for the insert.
            $record->setForcedApprovalUpdate(true);
        }

        try {
            $record->save();
        } finally {
            if ($forced) {
                $record->setForcedApprovalUpdate(false);
            }
        }

        foreach ($rows as $row) {
            $path = $row->getAttribute('relation_path');
            $key = is_array($row->subject_key) ? $row->subject_key : [];
            $image = is_array($row->original_contents) ? $row->original_contents : [];

            if ($path === 'translations' && is_string($key['locale'] ?? null) && method_exists($record, 'writeTranslationImage')) {
                $record->writeTranslationImage($key['locale'], $image);
            } elseif ($path === 'origin') {
                $this->restoreOrigin($record, $image, $skippedOrigins);
            } elseif (is_string($path) && (is_int($key['id'] ?? null) || is_string($key['id'] ?? null))) {
                $this->restoreLink($record, $path, $key['id'], $image, $skipped);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $pivot
     * @param  array<string, list<int|string>>  $skipped
     */
    private function restoreLink(Model $record, string $relation, int|string $subjectId, array $pivot, array &$skipped): void
    {
        $registered = method_exists($record, 'versionedRelationDescriptor') && $record->versionedRelationDescriptor($relation) !== null;

        if (! $registered || ! $record->referenceSubjectExists($relation, $subjectId)) {
            $skipped[$relation][] = $subjectId;

            return;
        }

        // A link the delete left in a pivot with no foreign key is still there: it is not attached twice.
        $related_key = $record->{$relation}()->getRelatedPivotKeyName();

        if ($record->{$relation}()->newPivotQuery()->where($related_key, $subjectId)->exists()) {
            return;
        }

        $record->{$relation}()->attach($subjectId, $pivot);
    }

    /**
     * Recreates an import origin, unless another record holds its identity now (an import that created the record
     * again after the delete): then it is skipped and reported.
     *
     * @param  array<string, mixed>  $image
     * @param  list<array{source_key: mixed, external_id: mixed}>  $skippedOrigins
     */
    private function restoreOrigin(Model $record, array $image, array &$skippedOrigins): void
    {
        $origin = new RecordOrigin;
        $origin->setConnection($record->getConnectionName());
        $taken = $origin->newQuery()
            ->where('referable_type', $record->getMorphClass())
            ->where('source_key', $image['source_key'] ?? null)
            ->where('external_id', $image['external_id'] ?? null)
            ->exists();

        if ($taken) {
            $skippedOrigins[] = ['source_key' => $image['source_key'] ?? null, 'external_id' => $image['external_id'] ?? null];

            return;
        }

        $origin->setRawAttributes([...$image, 'referable_type' => $record->getMorphClass(), 'referable_id' => $record->getKey()]);
        $origin->save();
    }

    private function lockedSnapshot(Model $prototype, int|string $rootId): ?VersionSet
    {
        $found = $this->snapshots->forRoot($prototype->getMorphClass(), (string) $rootId, $prototype->getTable());

        return $found instanceof VersionSet ? VersionSet::query()->whereKey($found->getKey())->lockForUpdate()->first() : null;
    }

    /**
     * The root's columns as the snapshot holds them, its encrypted attributes read back in clear.
     *
     * @param  list<Version>  $rows
     * @return array<string, mixed>
     */
    private function rootImage(Model $prototype, array $rows): array
    {
        foreach ($rows as $row) {
            if ($row->getAttribute('relation_path') === null) {
                $image = is_array($row->original_contents) ? $row->original_contents : [];
                $encrypted = method_exists($prototype, 'encryptedVersionableAttributes') ? $prototype->encryptedVersionableAttributes() : [];

                foreach ($encrypted as $attribute) {
                    if (is_string($image[$attribute] ?? null)) {
                        $image[$attribute] = decrypt($image[$attribute]);
                    }
                }

                return $image;
            }
        }

        throw new RecoveryRefusedException(RecoveryRefusedException::NO_SNAPSHOT);
    }

    /**
     * The image the table can take: the columns it no longer has are left out and named (D44), a generated column is
     * left to the database, and the deleted-at column is cleared, so the record comes back alive and out of the bin,
     * where `model:clear-expired` would delete it again.
     *
     * @param  array<string, mixed>  $image
     * @param  list<array<string, mixed>>  $columns
     * @return array{array<string, mixed>, list<string>}
     */
    private function writableImage(Model $prototype, array $image, array $columns): array
    {
        $writable = [];

        foreach ($columns as $column) {
            if (($column['generation'] ?? null) === null && is_string($column['name'] ?? null)) {
                $writable[] = $column['name'];
            }
        }

        $all = array_map(static fn (array $column): mixed => $column['name'] ?? null, $columns);
        $skipped = array_values(array_filter(array_keys($image), static fn (string $name): bool => ! in_array($name, $all, true)));
        $image = array_intersect_key($image, array_flip($writable));

        if (method_exists($prototype, 'getDeletedAtColumn')) {
            unset($image[$prototype->getDeletedAtColumn()]);
        }

        return [$image, $skipped];
    }

    /**
     * The columns the table requires that the image does not hold: not nullable, with no default, not generated and
     * not auto-incremented, the model's timestamps aside when it keeps them, which the insert fills.
     *
     * @param  array<string, mixed>  $image
     * @param  list<array<string, mixed>>  $columns
     * @return list<string>
     */
    private function missingRequiredColumns(Model $prototype, array $image, array $columns): array
    {
        $filled = [$prototype->getKeyName()];

        if ($prototype->usesTimestamps()) {
            $filled[] = $prototype->getCreatedAtColumn();
            $filled[] = $prototype->getUpdatedAtColumn();
        }

        $missing = [];

        foreach ($columns as $column) {
            $name = (string) ($column['name'] ?? '');

            if (($column['nullable'] ?? true) || ($column['default'] ?? null) !== null || ($column['auto_increment'] ?? false) || ($column['generation'] ?? null) !== null) {
                continue;
            }

            if (! array_key_exists($name, $image) && ! in_array($name, $filled, true)) {
                $missing[] = $name;
            }
        }

        return $missing;
    }
}
