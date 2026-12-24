<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Cache;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laraplate\Core\Models\Role;

/**
 * A model whose default eager loads name a `belongsTo` and the model itself, a cycle the cache dependency resolver
 * must expand once, and whose default counts name a `hasMany` under an alias. It has no table: the resolver never
 * queries.
 */
final class CacheDependencyEagerStubModel extends Model
{
    public const string TABLE = 'cache_dependency_eager_stub_models';

    protected $table = self::TABLE;

    /**
     * @var list<string>
     */
    protected $with = ['role', 'previous'];

    /**
     * @var list<string>
     */
    protected $withCount = ['notes as notes_total'];

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_id');
    }

    /**
     * @return HasMany<CacheDependencyStubChild, $this>
     */
    public function notes(): HasMany
    {
        return $this->hasMany(CacheDependencyStubChild::class, 'eager_id');
    }
}
