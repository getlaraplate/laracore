<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;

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

    /**
     * A JSON and an encrypted cast: a recovery writes their stored values as they are, never through the casts again.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['meta' => 'array', 'token' => 'encrypted'];
    }
}
