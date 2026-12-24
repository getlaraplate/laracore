<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

/**
 * What a rewrite of the class names in a JSON column did: the documents it changed, and the documents holding the
 * root that it left whole because a part of them looks PHP-serialized.
 */
final readonly class StoredDocumentsRewrite
{
    public function __construct(
        public int $changed,
        public int $skippedSerialized,
    ) {}
}
