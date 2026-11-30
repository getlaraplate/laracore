<?php

declare(strict_types=1);

namespace Modules\Core\Versioning;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Models\Concerns\HasApprovals;
use Modules\Core\Models\Concerns\HasVersions;
use Modules\Core\Models\RecordOrigin;
use Modules\Core\Models\Version;
use Modules\Core\Models\VersionSet;
use Modules\Core\Versioning\Contracts\VersionSetManagerInterface;
use Modules\Core\Versioning\Data\RecoveryReport;
use Modules\Core\Versioning\Data\VersionSetOptions;
use Modules\Core\Versioning\Data\VersionSetRoot;
use Modules\Core\Versioning\Exceptions\RecoveryRefusedException;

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
            $rows = $snapshot->versions()->reorder('sequence')->get()->all();
            $image = $this->rootImage($prototype, $rows);
            $missing = $this->missingRequiredColumns($prototype, $image);

            throw_if($missing !== [], new RecoveryRefusedException(RecoveryRefusedException::MISSING_REQUIRED_VALUE, $missing));

            /** @var Model&HasVersions $record */
            $record = new $rootClass;
            $record->forceFill([...$image, $record->getKeyName() => $rootId]);

            $skipped = [];
            $revision = $this->manager->run(
                VersionSetRoot::forModel($record),
                function () use ($record, $rows, &$skipped): ?int {
                    $this->recreate($record, $rows, $skipped);
                    $active = $this->manager->current();

                    return $active?->hasWrittenVersions() === true ? (int) $active->versionSet()->getKey() : null;
                },
                new VersionSetOptions(reason: HardDeleteCoordinator::RECOVERED_REASON),
            );

            VersionSet::query()->whereKey($snapshot->getKey())->delete();

            return new RecoveryReport($record->refresh(), is_int($revision) ? $revision : null, $skipped);
        });
    }

    /**
     * @param  list<Version>  $rows
     * @param  array<string, list<int|string>>  $skipped
     */
    private function recreate(Model $record, array $rows, array &$skipped): void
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

            if ($path === 'translations' && is_string($key['locale'] ?? null) && method_exists($record, 'setTranslation')) {
                $record->setTranslation($key['locale'], $image);
            } elseif ($path === 'origin') {
                $origin = new RecordOrigin;
                $origin->setConnection($record->getConnectionName());
                $origin->forceFill([...$image, 'referable_type' => $record->getMorphClass(), 'referable_id' => $record->getKey()])->save();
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

        $record->{$relation}()->attach($subjectId, $pivot);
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
     * The columns the table requires that the image does not hold: not nullable, with no default, not generated and
     * not auto-incremented, the model's timestamps aside, which the insert fills.
     *
     * @param  array<string, mixed>  $image
     * @return list<string>
     */
    private function missingRequiredColumns(Model $prototype, array $image): array
    {
        $filled = [$prototype->getKeyName(), $prototype->getCreatedAtColumn(), $prototype->getUpdatedAtColumn()];
        $missing = [];

        foreach ($prototype->getConnection()->getSchemaBuilder()->getColumns($prototype->getTable()) as $column) {
            $name = $column['name'];

            if ($column['nullable'] || $column['default'] !== null || $column['auto_increment'] || ($column['generation'] ?? null) !== null) {
                continue;
            }

            if (! array_key_exists($name, $image) && ! in_array($name, $filled, true)) {
                $missing[] = $name;
            }
        }

        return $missing;
    }
}
