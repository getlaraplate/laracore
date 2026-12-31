<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Tags\Schemas;

use Laraplate\Core\Models\Tag;
use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;

/**
 * The tag types the backoffice offers: every registered type, then the other types already in use.
 */
final class TagTypeOptions
{
    /**
     * @return array<string, string>
     */
    public static function all(): array
    {
        $registered = array_map(
            static fn (TagTypeDefinition $definition): string => $definition->type,
            resolve(TagTypeRegistry::class)->all(),
        );

        $others = Tag::getTypes()
            ->filter()
            ->reject(static fn (string $type): bool => in_array($type, $registered, true))
            ->unique()
            ->sort()
            ->values()
            ->all();
        $types = [...$registered, ...$others];

        return array_combine($types, $types);
    }

    /**
     * The types that contain what is typed, then what is typed as a new type when no type offered is it.
     *
     * @return array<string, string>
     */
    public static function search(string $search): array
    {
        $typed = Tag::normalizeType($search);

        if ($typed === null) {
            return self::all();
        }

        $results = array_filter(self::all(), static fn (string $type): bool => str_contains($type, $typed));
        $results[$typed] = $typed;

        return $results;
    }
}
