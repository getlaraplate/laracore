<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Contracts\ProvidesSyncableRelations;
use Laraplate\Core\Enums\RelationOwnership;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersionedRelations;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\Concerns\ReturnsVersionedRelations;
use Laraplate\Core\Versioning\Data\RelationDescriptor;

final class VersionedRelationRoot extends Model implements IVersionedModel, ProvidesSyncableRelations
{
    use HasVersionedRelations;
    use HasVersions;
    use ReturnsVersionedRelations;

    public const string TABLE = 'core_test_versioned_relation_roots';

    public const string PIVOT_TABLE = 'core_test_versioned_relation_pivot';

    public const string UNREGISTERED_PIVOT_TABLE = 'core_test_unregistered_relation_pivot';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected array $versionable = ['title'];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    /**
     * @return BelongsToMany<VersionedRelationSubject, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(
            VersionedRelationSubject::class,
            self::PIVOT_TABLE,
            'root_id',
            'subject_id',
        )->using(VersionedRelationPivot::class)->withPivot('position');
    }

    /**
     * A relation the root does not register: its links are not part of the history.
     *
     * @return BelongsToMany<VersionedRelationSubject, $this>
     */
    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(
            VersionedRelationSubject::class,
            self::UNREGISTERED_PIVOT_TABLE,
            'root_id',
            'subject_id',
        )->using(VersionedRelationPivot::class);
    }

    /**
     * @return list<string>
     */
    public function syncableRelations(): array
    {
        return ['categories'];
    }

    /**
     * @return list<RelationDescriptor>
     */
    protected function versionedRelations(): array
    {
        return [
            new RelationDescriptor('categories', RelationOwnership::Reference, pivotColumns: ['position']),
        ];
    }
}
