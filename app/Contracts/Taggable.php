<?php

declare(strict_types=1);

namespace Laraplate\Core\Contracts;

use ArrayAccess;
use Laraplate\Core\Models\Tag;

/**
 * Implemented by models using {@see \Laraplate\Core\Helpers\HasTags} so lifecycle callbacks are typed.
 *
 * @property list<string|Tag> $queuedTags
 */
interface Taggable
{
    /**
     * @return list<string|Tag>
     */
    public function getQueuedTags(): array;

    public function clearQueuedTags(): void;

    /**
     * @param  array<int|string, string|Tag>|ArrayAccess<int|string, string|Tag>|string|Tag  $tags
     */
    public function attachTags(array|ArrayAccess|string|Tag $tags, ?string $type = null): static;

    public function attachTag(string|Tag $tag, ?string $type = null): static;

    /**
     * @param  array<int|string, string|Tag>|ArrayAccess<int|string, string|Tag>  $tags
     */
    public function detachTags(array|ArrayAccess $tags, ?string $type = null): static;
}
