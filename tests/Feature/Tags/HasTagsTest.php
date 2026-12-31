<?php

declare(strict_types=1);

use App\Models\TaggedNote;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\Core\Models\Pivot\Taggable;
use Laraplate\Core\Models\Tag;

beforeEach(function (): void {
    TaggedNote::createTable();
    $this->note = TaggedNote::query()->create(['title' => 'Kind of Blue']);
    $this->tagNames = static fn (TaggedNote $note): array => $note->tags()->get()->pluck('name')->sort()->values()->all();
});

afterEach(function (): void {
    TaggedNote::dropTable();
});

it('attaches tags by name, creating the missing ones, and never twice', function (): void {
    $jazz = Tag::findOrCreateFromString('Jazz');

    $this->note->attachTags(['Jazz', 'Blues']);
    $this->note->attachTags(['Jazz']);

    expect(($this->tagNames)($this->note))->toBe(['Blues', 'Jazz'])
        ->and($this->note->hasTag($jazz->id))->toBeTrue()
        ->and(Tag::query()->count())->toBe(2);
});

it('attaches the tags of a collection', function (): void {
    $this->note->attachTags(collect(['Jazz', Tag::findOrCreateFromString('Blues')]));

    expect(($this->tagNames)($this->note))->toBe(['Blues', 'Jazz']);
});

it('attaches one tag with its type', function (): void {
    $this->note->attachTag('Jazz', 'Genre');

    expect($this->note->tags()->sole()->type)->toBe('genre');
});

it('detaches only the tags asked for', function (): void {
    $this->note->attachTags(['Jazz', 'Blues', 'Modal']);

    $this->note->detachTags(['Jazz']);
    $this->note->detachTag('Modal');

    expect(($this->tagNames)($this->note))->toBe(['Blues'])
        ->and(Tag::query()->count())->toBe(3);
});

it('refuses to detach a tag as one of another type', function (): void {
    $jazz = Tag::findOrCreateFromString('Jazz', 'genre');
    $this->note->attachTag($jazz);

    expect(fn (): TaggedNote => $this->note->detachTag($jazz, 'era'))->toThrow(InvalidArgumentException::class)
        ->and(($this->tagNames)($this->note))->toBe(['Jazz']);
});

it('replaces every tag on a sync', function (): void {
    $this->note->attachTags(['Jazz', 'Blues']);

    $this->note->syncTags(['Blues', 'Modal']);

    expect(($this->tagNames)($this->note))->toBe(['Blues', 'Modal']);
});

it('replaces only the tags of the type on a sync with type', function (): void {
    $this->note->attachTags(['Jazz', 'Blues'], 'genre');
    $this->note->attachTag('Fifties', 'era');

    $this->note->syncTagsWithType(['Blues', 'Modal'], 'Genre');

    expect(($this->tagNames)($this->note))->toBe(['Blues', 'Fifties', 'Modal']);
});

it('changes nothing when it attaches or detaches no tag', function (): void {
    $this->note->attachTags(['Jazz', 'Blues']);

    $this->note->attachTags([]);
    $after_attach = ($this->tagNames)($this->note);
    $this->note->detachTags([]);

    expect($after_attach)->toBe(['Blues', 'Jazz'])
        ->and(($this->tagNames)($this->note))->toBe(['Blues', 'Jazz'])
        ->and(Tag::query()->count())->toBe(2);
});

it('takes every tag away on a sync with none', function (): void {
    $this->note->attachTags(['Jazz', 'Blues']);

    $this->note->syncTags([]);

    expect(($this->tagNames)($this->note))->toBe([])
        ->and(Tag::query()->count())->toBe(2);
});

it('keeps the tags given to a new record until it is saved', function (): void {
    $note = new TaggedNote(['title' => 'Blue Train']);
    $note->tags = ['Jazz', 'Blues'];

    expect($note->getQueuedTags())->toBe(['Jazz', 'Blues']);

    $note->save();

    expect($note->getQueuedTags())->toBe([])
        ->and(($this->tagNames)($note))->toBe(['Blues', 'Jazz']);
});

it('syncs the tags assigned to a saved record', function (): void {
    $this->note->attachTag('Jazz');

    $this->note->tags = ['Blues'];

    expect(($this->tagNames)($this->note))->toBe(['Blues']);
});

it('keeps the tags of a record in the bin and drops the links of a record deleted for good', function (): void {
    $this->note->attachTag('Jazz');

    $this->note->delete();
    $links_in_the_bin = Taggable::query()->count();
    $this->note->forceDelete();

    expect($links_in_the_bin)->toBe(1)
        ->and(Taggable::query()->count())->toBe(0)
        ->and(Tag::query()->count())->toBe(1);
});

it('finds the contents of a tag from the tagged side', function (): void {
    $jazz = Tag::findOrCreateFromString('Jazz');
    $this->note->attachTag($jazz);
    TaggedNote::query()->create(['title' => 'Untagged']);
    TaggedNote::query()->create(['title' => 'Tagged otherwise'])->attachTag('Blues');

    $found = TaggedNote::query()->whereHas('tags', static fn (Builder $query): Builder => $query->whereKey($jazz->id))->get();

    expect($found->modelKeys())->toBe([$this->note->id]);
});
