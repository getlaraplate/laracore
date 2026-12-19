<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Schema;

use InvalidArgumentException;
use Laraplate\Core\Search\Contracts\ISchemaTranslator;
use Laraplate\Core\Search\Translators\DatabaseTranslator;
use Laraplate\Core\Search\Translators\ElasticsearchTranslator;
use Laraplate\Core\Search\Translators\TypesenseTranslator;

class SchemaManager
{
    /**
     * @var ISchemaTranslator[]
     */
    private array $translators = [];

    public function __construct()
    {
        $this->registerDefaultTranslators();
    }

    public function registerTranslator(ISchemaTranslator $translator): void
    {
        $this->translators[$translator->getEngineName()] = $translator;
    }

    public function translateForEngine(SchemaDefinition $schema, string $engine): array
    {
        throw_unless(isset($this->translators[$engine]), InvalidArgumentException::class, 'No translator found for engine: ' . $engine);

        return $this->translators[$engine]->translate($schema);
    }

    public function getSupportedEngines(): array
    {
        return array_keys($this->translators);
    }

    private function registerDefaultTranslators(): void
    {
        $this->registerTranslator(new ElasticsearchTranslator());
        $this->registerTranslator(new TypesenseTranslator());
        $this->registerTranslator(new DatabaseTranslator());
    }
}
