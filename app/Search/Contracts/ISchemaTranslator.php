<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Contracts;

use Laraplate\Core\Search\Schema\SchemaDefinition;

interface ISchemaTranslator
{
    /**
     * Translate a generic schema definition to engine-specific format.
     */
    public function translate(SchemaDefinition $schema): array;

    /**
     * Get the engine name this translator supports.
     */
    public function getEngineName(): string;
}
