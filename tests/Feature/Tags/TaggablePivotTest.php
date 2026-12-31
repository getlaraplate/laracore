<?php

declare(strict_types=1);

use App\Models\TaggedNote;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Models\Pivot\Taggable;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Support\OwnerTimestamp;

beforeEach(function (): void {
    TaggedNote::createTable();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    TaggedNote::dropTable();
});

test('tagging a record yields a Taggable morph pivot carrying timestamps', function (): void {
    $note = TaggedNote::query()->create(['title' => 'Jazz']);
    $tag = Tag::factory()->create();

    $note->tags()->attach($tag->id);

    $pivot = $note->tags()->first()->pivot;
    expect($pivot)->toBeInstanceOf(Taggable::class);
    expect($pivot->created_at)->not->toBeNull();
});

test('a link resolves the tag and the tagged record', function (): void {
    $note = TaggedNote::query()->create(['title' => 'Jazz']);
    $tag = Tag::factory()->create();
    $note->tags()->attach($tag->id);

    $link = Taggable::query()->sole();

    expect($link->tag->is($tag))->toBeTrue()
        ->and($link->taggable->is($note))->toBeTrue();
});

test('attaching and detaching a tag moves the updated_at of the tagged record', function (): void {
    CarbonImmutable::setTestNow('2026-10-19 09:00:00');
    $note = TaggedNote::query()->create(['title' => 'Jazz']);
    $tag = Tag::factory()->create();
    $updated_at = static fn (): string => $note->fresh()->updated_at->format('H:i:s');

    // RefreshDatabase wraps the test in one transaction, in which a record is touched once: a fresh helper stands
    // for the separate request that makes each change.
    CarbonImmutable::setTestNow('2026-10-19 10:00:00');
    app()->forgetInstance(OwnerTimestamp::class);
    $note->tags()->attach($tag->id);
    $after_attach = $updated_at();

    CarbonImmutable::setTestNow('2026-10-19 11:00:00');
    app()->forgetInstance(OwnerTimestamp::class);
    $note->tags()->detach($tag->id);

    expect($after_attach)->toBe('10:00:00')
        ->and($updated_at())->toBe('11:00:00');
});

test('the link table is the one of Core and its morph index carries the table name', function (): void {
    $indexes = collect(Schema::getIndexes((new Taggable)->getTable()))->pluck('columns', 'name');

    expect((new Taggable)->getTable())->toBe('core_taggables')
        ->and($indexes->get('core_taggables_morph_idx'))->toBe(['taggable_type', 'taggable_id']);
});
