<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISoftDeletableModel;
use Laraplate\Core\Contracts\ITranslatableModel;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\SoftDeletes\SoftDeletes;

/**
 * A translated record with a bin, for the tables of the backoffice.
 */
final class TranslatedListing extends Model implements ISoftDeletableModel, ITranslatableModel
{
    use HasTranslations;
    use SoftDeletes;

    public const string TABLE = 'core_test_translated_listings';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected static function getTranslationModelClass(): string
    {
        return TranslatedListingTranslation::class;
    }
}
