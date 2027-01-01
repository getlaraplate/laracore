<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Approvals;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Models\Concerns\RecordsChangesOnOwner;
use Laraplate\Core\Services\Translation\Definitions\ITranslated;

/**
 * The text of {@see TranslatedApprovalModel} in one locale.
 */
final class TranslatedApprovalModelTranslation extends Model implements IsPartOfParent, ITranslated
{
    use RecordsChangesOnOwner;

    public const string TABLE = 'core_test_translated_approval_translations';

    protected $table = self::TABLE;

    protected $fillable = ['translated_approval_model_id', 'locale', 'title'];

    public function parentRelation(): string
    {
        return 'record';
    }

    /**
     * @return BelongsTo<TranslatedApprovalModel, $this>
     */
    public function record(): BelongsTo
    {
        return $this->belongsTo(TranslatedApprovalModel::class, 'translated_approval_model_id');
    }
}
