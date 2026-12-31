<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Translations;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Concerns\HasSlug;
use Laraplate\Core\Models\Concerns\RecordsChangesOnOwner;
use Laraplate\Core\Models\Concerns\TouchesOwnerOnChange;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Overrides\Model;
use Laraplate\Core\Services\Translation\Definitions\ITranslated;
use Override;

/**
 * @property int $id
 * @property int $tag_id
 * @property string $locale
 * @property string $name
 * @property string $slug
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property int|null $is_live 1 on a live row, null on a deleted one, for unique keys over live rows (MySQL and MariaDB)
 * @property int $live_key 0 on a live row, the row id on a deleted one, for unique keys over live rows (Db2)
 */
final class TagTranslation extends Model implements IsPartOfParent, ITranslated
{
    use HasSlug;
    use RecordsChangesOnOwner;
    use TouchesOwnerOnChange;

    /**
     * @var string
     */
    #[Override]
    protected $table = CoreTables::TagsTranslations->value;

    /**
     * The attributes that are mass assignable.
     */
    #[Override]
    protected $fillable = [
        'tag_id',
        'locale',
        'name',
        'slug',
    ];

    /**
     * The slug a tag named `$name` gets: the one `generateSlug()` gives a translation with that name, so a lookup
     * by name meets the slug the translation was saved with ("Web 2.0" is `web-2-0`).
     */
    public static function slugFromName(string $name): string
    {
        $name = mb_trim($name);

        // generateSlug() keeps the placeholder of an empty value, which would turn no name into the slug "name".
        return $name === '' ? '' : (new self(['name' => $name]))->generateSlug();
    }

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'tag';
    }

    /**
     * The tag that belongs to the translation.
     *
     * @return BelongsTo<Tag, $this>
     */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(Tag::class);
    }

    protected function casts(): array
    {
        return [];
    }

    /**
     * The record this translation belongs to: its `updated_at` moves when the translation changes (D30).
     *
     * @return array{0: \Illuminate\Database\Eloquent\Model, 1: int|string}|null
     */
    protected function ownerToTouch(): ?array
    {
        return $this->ownerThrough($this->tag());
    }
}
