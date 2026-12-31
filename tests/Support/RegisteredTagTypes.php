<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;

/**
 * Core registers no tag type of its own, and an installed module may register some. A test that reads the registry
 * puts its own in place, so it passes with any set of modules.
 */
final class RegisteredTagTypes
{
    /**
     * The registry holds these types and no other for the rest of the test. No type at all is Core installed alone.
     */
    public static function only(TagTypeDefinition ...$definitions): void
    {
        $registry = new TagTypeRegistry;

        foreach ($definitions as $definition) {
            $registry->register($definition);
        }

        app()->instance(TagTypeRegistry::class, $registry);
    }

    /**
     * Two types with an icon each, in this order: people, then topics.
     */
    public static function peopleAndTopics(): void
    {
        self::only(
            new TagTypeDefinition('people', 'tag_type_fixtures.people', 'heroicon-o-users', 'Users'),
            new TagTypeDefinition('topics', 'tag_type_fixtures.topics', 'heroicon-o-hashtag', 'Hash'),
        );
    }
}
