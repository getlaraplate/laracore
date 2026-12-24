<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;

/**
 * A versioned record whose title is stored encrypted in its history: a summary of the deleted record must not show the
 * ciphertext.
 */
final class EncryptedTitleDocument extends Model implements IVersionedModel
{
    use HasVersions;

    public const string TABLE = 'core_test_encrypted_title_documents';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    /**
     * The trait owns the list, so a class using it sets it here rather than redeclaring it.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->encryptedVersionable = ['title'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['title' => 'encrypted'];
    }
}
