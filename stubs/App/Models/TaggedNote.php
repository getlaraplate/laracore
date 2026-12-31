<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Contracts\Taggable;
use Laraplate\Core\Helpers\HasTags;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Overrides\Model;
use Override;

/**
 * Test-only App record that carries tags, so Core tests the tags without a module that has a taggable model.
 * Tests create its table with {@see self::createTable()}.
 *
 * @property int $id
 * @property string $title
 */
final class TaggedNote extends Model implements Taggable
{
    use HasTags;

    public const string TABLE = 'app_tagged_notes';

    /**
     * @var string
     */
    #[Override]
    protected $table = self::TABLE;

    #[Override]
    protected $fillable = [
        'title',
    ];

    public static function createTable(): void
    {
        Schema::create(self::TABLE, static function (Blueprint $table): void {
            $table->id();
            $table->string('title');

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: true,
            );
        });
    }

    public static function dropTable(): void
    {
        Schema::dropIfExists(self::TABLE);
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'datetime',
        ];
    }
}
