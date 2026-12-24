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
 * A root that registers an owned relation other than its translations: no revert puts such a relation back, so a complete revert is refused. Stored in the tables of {@see VersionedRelationRoot}.
 */
final class OwnedRelationRoot extends Model implements IVersionedModel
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
            new RelationDescriptor('categories', RelationOwnership::Owned, RelationCoverage::Complete, pivotColumns: ['position']),
        ];
    }
}
