<?php

declare(strict_types=1);

use Filament\Tables\Contracts\HasTable as HasTableContract;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resources\Tags\Tables\TagsTable;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Translations\TagTranslation;
use Laraplate\Core\Tests\Stubs\Database\Db2PretendConnection;

it('orders by the shown slug through two locale joins instead of a per-row subquery', function (): void {
    $sql = (new ReflectionMethod(TagsTable::class, 'orderByShownSlug'))->invoke(null, Tag::query())->toSql();

    expect($sql)
        ->toContain('left join (select "tag_id" as "shown_tag_id", "slug" as "shown_slug" from "core_tags_translations" where "locale" = ? and "core_tags_translations"."is_deleted" = ?) as "tt_pref" on "tt_pref"."shown_tag_id" = "core_tags"."id"')
        ->toContain(') as "tt_def" on "tt_def"."shown_tag_id" = "core_tags"."id"')
        ->toContain('order by COALESCE("tt_pref"."shown_slug", "tt_def"."shown_slug"), "core_tags"."id" asc')
        ->not->toContain('limit 1');
});

it('orders tags by the content locale slug, then the default locale slug, then the id', function (): void {
    $default = LocaleContext::getDefault();
    $preferred = $default === 'it' ? 'fr' : 'it';
    LocaleContext::setContentLocale($preferred);

    $translate = static function (Tag $tag, string $locale, string $slug, bool $deleted = false): void {
        $translation = new TagTranslation();
        $translation->newQuery()->insert([
            'tag_id' => $tag->getKey(),
            'locale' => $locale,
            'name' => $slug,
            'slug' => $slug,
            'created_at' => now(),
            'updated_at' => now(),
            'deleted_at' => $deleted ? now() : null,
        ]);
    };

    $tags = Tag::factory()->count(6)->create();
    TagTranslation::query()->withTrashed()->whereIn('tag_id', $tags->modelKeys())->forceDelete();

    [$both, $tie_preferred, $preferred_only, $tie_default, $preferred_deleted, $other_locale] = $tags->all();

    $translate($both, $preferred, 'm');
    $translate($both, $default, 'a');
    $translate($tie_preferred, $preferred, 'c');
    $translate($preferred_only, $preferred, 'z');
    $translate($tie_default, $default, 'c');
    $translate($preferred_deleted, $preferred, 'a', deleted: true);
    $translate($preferred_deleted, $default, 'b');
    $translate($other_locale, 'xx', 'a');

    $ordered = (new ReflectionMethod(TagsTable::class, 'orderByShownSlug'))
        ->invoke(null, Tag::query()->withoutGlobalScopes()->whereIn('core_tags.id', $tags->modelKeys()))
        ->get()
        ->modelKeys();

    $expected = [
        $preferred_deleted->getKey(),
        $tie_preferred->getKey(),
        $tie_default->getKey(),
        $both->getKey(),
        $preferred_only->getKey(),
    ];

    expect(array_values(array_diff($ordered, [$other_locale->getKey()])))->toBe($expected)
        ->and($ordered)->toHaveCount(6);

    LocaleContext::setContentLocale(null);
});

it('quotes the reserved locale column of the shown slug joins on Db2', function (): void {
    $sql = '';

    Db2PretendConnection::capture(static function () use (&$sql): void {
        $sql = (new ReflectionMethod(TagsTable::class, 'orderByShownSlug'))->invoke(null, Tag::query())->toSql();
    });

    expect(mb_substr_count($sql, 'slug as shown_slug from core_tags_translations where "LOCALE" = ?'))->toBe(2);
});

it('applies the created_at filter after the shown slug sort without an ambiguous column', function (): void {
    $tags = Tag::factory()->count(2)->create();
    $old = $tags->first();
    $old->newQuery()->whereKey($old->getKey())->toBase()->update(['created_at' => now()->subYears(2)]);

    $livewire = Mockery::mock(HasTableContract::class)->shouldIgnoreMissing();
    $table = TagsTable::configure(Table::make($livewire)->query(Tag::query()->withoutGlobalScopes()));

    $query = (new ReflectionMethod(TagsTable::class, 'orderByShownSlug'))
        ->invoke(null, Tag::query()->withoutGlobalScopes()->whereIn('core_tags.id', $tags->modelKeys()));

    $filter = $table->getFilters()['created_at'];
    $filter->apply($query, ['value' => 'year']);

    expect($query->pluck('core_tags.id')->all())->toBe([$tags->last()->getKey()]);
});
