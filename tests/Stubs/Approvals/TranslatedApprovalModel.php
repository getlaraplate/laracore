<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Approvals;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Laraplate\Core\Approvals\Operation;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Contracts\ITranslatableModel;
use Laraplate\Core\Locking\Traits\HasLocks;
use Laraplate\Core\Models\Concerns\HasApprovals;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Models\Role;

/**
 * A record with a lock, whose changes need approval and whose text and related records live in tables of their own.
 *
 * @property int $id
 * @property string|null $title The title in the current locale
 */
final class TranslatedApprovalModel extends Model implements ILockableModel, ITranslatableModel
{
    use HasApprovals;
    use HasLocks;
    use HasTranslations {
        HasTranslations::toArray insteadof HasApprovals;
    }

    public const string TABLE = 'core_test_translated_approvals';

    /**
     * @var list<Operation>|null
     */
    public static ?array $operations = null;

    protected $table = self::TABLE;

    protected $guarded = [];

    /**
     * @return BelongsToMany<Role, $this, TranslatedApprovalRole>
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, TranslatedApprovalRole::TABLE, 'record_id', 'role_id')->using(TranslatedApprovalRole::class);
    }

    /**
     * @return list<Operation>
     */
    public function approvalOperations(): array
    {
        return self::$operations ?? Operation::cases();
    }

    protected static function getTranslationModelClass(): string
    {
        return TranslatedApprovalModelTranslation::class;
    }
}
