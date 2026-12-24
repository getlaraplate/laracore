<?php

declare(strict_types=1);

namespace Laraplate\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Concerns\HasModerationMeta;
use Override;

/**
 * One vote in favour of a captured write.
 *
 * Derived from cloudcake/laravel-approval (MIT), see NOTICES/laravel-approval.md.
 *
 * @property int $id
 * @property int $modification_id The id of the modification
 * @property int $approver_id The id of the approver
 * @property string $approver_type The type of the approver
 * @property string|null $reason The reason for the approval
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property array<array-key, mixed>|null $meta The additional meta data for the approval
 */
final class Approval extends Model implements IsPartOfParent
{
    use HasModerationMeta;

    /**
     * @var string
     */
    #[Override]
    protected $table = CoreTables::Approvals->value;

    /**
     * @var list<string>
     */
    #[Override]
    protected $guarded = ['id'];

    /**
     * @return MorphTo<Model, $this>
     */
    public function approver(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'modification';
    }

    /**
     * @return BelongsTo<Modification, $this>
     */
    public function modification(): BelongsTo
    {
        return $this->belongsTo(Modification::class);
    }
}
