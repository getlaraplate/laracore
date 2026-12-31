<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Generators;

use Coolsam\Modules\Resource as CoolsamResource;
use Filament\Commands\FileGenerators\Resources\ResourceClassGenerator;
use Filament\Resources\Resource as FilamentResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\FilamentTraitResolver;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;
use Nette\PhpGenerator\ClassType;
use Override;

final class LaraplateResourceClassGenerator extends ResourceClassGenerator
{
    #[Override]
    public function getExtends(): string
    {
        return CoolsamResource::class;
    }

    /**
     * @return array<string>
     */
    #[Override]
    public function getImports(): array
    {
        $imports = array_map(
            static fn (mixed $import): mixed => $import === FilamentResource::class ? CoolsamResource::class : $import,
            parent::getImports(),
        );

        $imports[] = FilamentTraitResolver::resolve($this->getFqn(), 'HasTranslatedResourceLabels');

        if ($this->isSoftDeletable()) {
            $imports[] = OpensDeletedRecords::class;
        }

        return array_diff($imports, [Builder::class, SoftDeletingScope::class]);
    }

    /**
     * Generated resources name themselves from the module lang file (`{group}.entities.{table}`).
     */
    #[Override]
    protected function addTraitsToClass(ClassType $class): void
    {
        $class->addTrait(FilamentTraitResolver::resolve($this->getFqn(), 'HasTranslatedResourceLabels'));

        if ($this->isSoftDeletable()) {
            $class->addTrait(OpensDeletedRecords::class);
        }
    }

    /**
     * Filament's own method removes `SoftDeletingScope`, which is not the scope Core's models carry: the trait
     * {@see OpensDeletedRecords} takes its place.
     */
    #[Override]
    protected function addGetRecordRouteBindingEloquentQueryMethodToClass(ClassType $class): void {}
}
