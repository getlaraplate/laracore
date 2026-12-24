<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IOptimisticLockableModel;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Locking\Traits\HasOptimisticLocking;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * A versioned record with translations and an optimistic lock, whose history carries its locales (D10, D23, D28).
 */
final class TranslatedDocument extends Model implements IOptimisticLockableModel, IVersionedModel
{
    use HasOptimisticLocking;
    use HasTranslations;
    use HasVersions;

    public const string TABLE = 'core_test_translated_documents';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    public function useVersionStrategy(VersionStrategy $strategy): void
    {
        $this->versionStrategy = $strategy;
    }

    protected static function getTranslationModelClass(): string
    {
        return TranslatedDocumentTranslation::class;
    }
}
