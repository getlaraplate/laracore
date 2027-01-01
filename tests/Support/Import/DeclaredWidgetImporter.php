<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support\Import;

use Closure;
use Laraplate\Core\Import\Contracts\ModelAwareEntityImporterInterface;
use Laraplate\Core\Import\Enums\ImportRowOutcome;
use Laraplate\Core\Import\Support\ImportRowContext;
use Laraplate\Core\Import\ValueObjects\ImportField;
use Override;

/**
 * An importer of a third party that names the model it writes and imports a row with the given closure, or as
 * {@see StubWidgetImporter} does when none is given.
 */
final readonly class DeclaredWidgetImporter implements ModelAwareEntityImporterInterface
{
    /**
     * @param  class-string  $model
     * @param  (Closure(array<string, string>, ImportRowContext): ImportRowOutcome)|null  $import
     */
    public function __construct(private string $model = StubWidget::class, private ?Closure $import = null) {}

    #[Override]
    public function key(): string
    {
        return 'stub.declared';
    }

    #[Override]
    public function label(): string
    {
        return 'Declared widgets';
    }

    #[Override]
    public function targetModel(): string
    {
        return $this->model;
    }

    /**
     * @return list<ImportField>
     */
    #[Override]
    public function fields(): array
    {
        return [new ImportField('code', 'Code', required: true), new ImportField('name', 'Name')];
    }

    /**
     * @param  array<string, string>  $row
     */
    #[Override]
    public function import(array $row, ImportRowContext $context): ImportRowOutcome
    {
        return $this->import instanceof Closure ? ($this->import)($row, $context) : new StubWidgetImporter()->import($row, $context);
    }
}
