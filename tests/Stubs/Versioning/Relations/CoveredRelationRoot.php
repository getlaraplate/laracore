<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\RelationCoverage;
use Laraplate\Core\Enums\RelationOwnership;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersionedRelations;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\Concerns\ReturnsVersionedRelations;
use Laraplate\Core\Versioning\Data\RelationDescriptor;

/**
 * A root whose one relation is declared complete (D57): it may be reverted completely. Every column of its table is versioned, so a column added to the table opens a new epoch. Stored in the tables of {@see VersionedRelationRoot}.
 */
final class CoveredRelationRoot extends Model implements IVersionedModel
{
    use HasVersionedRelations;
    use HasVersions;
    use ReturnsVersionedRelations;

    protected $table = VersionedRelationRoot::TABLE;

    protected $guarded = [];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    /**
     * @return BelongsToMany<VersionedRelationSubject, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            VersionedRelationSubject::class,
            VersionedRelationRoot::PIVOT_TABLE,
            'root_id',
            'subject_id',
        )->using(VersionedRelationPivot::class)->withPivot('position');
    }

    /**
     * @return list<RelationDescriptor>
     */
    protected function versionedRelations(): array
    {
        return [
            new RelationDescriptor('categories', RelationOwnership::Reference, RelationCoverage::Complete, pivotColumns: ['position']),
        ];
    }
}
