<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISoftDeletableModel;
use Laraplate\Core\Services\Translation\Definitions\ITranslated;
use Laraplate\Core\SoftDeletes\SoftDeletes;

/**
 * The translation of {@see TranslatedListing}, with a bin of its own.
 */
final class TranslatedListingTranslation extends Model implements ISoftDeletableModel, ITranslated
{
    use SoftDeletes;

    public const string TABLE = 'core_test_translated_listing_translations';

    protected $table = self::TABLE;

    protected $fillable = [
        'translated_listing_id',
        'locale',
        'title',
    ];
}
