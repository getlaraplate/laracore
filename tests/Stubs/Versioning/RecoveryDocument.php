<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\IVersionedModel;
use Modules\Core\Enums\VersionStrategy;
use Modules\Core\Models\Concerns\HasVersions;

/**
 * A versioned record with an attribute stored encrypted in its history and a column its history never keeps: what a
 * recovery reads back in clear, and what it cannot restore.
 */
final class RecoveryDocument extends Model implements IVersionedModel
{
    use HasVersions;

    public const string TABLE = 'core_test_recovery_documents';

    protected $table = self::TABLE;

    protected $guarded = [];

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    /**
     * The trait owns both lists, so a class using it sets them here rather than redeclaring them.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->encryptedVersionable = ['secret'];
        $this->dontVersionable = [...$this->dontVersionable, 'internal_code'];
    }
}
