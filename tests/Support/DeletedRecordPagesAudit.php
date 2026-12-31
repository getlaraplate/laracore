<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
use Filament\Resources\Resource;
use Laraplate\Core\Filament\Utils\IsReadOnlyForDeletedOwner;
use Laraplate\Core\Filament\Utils\KeepsDeletedRecordsReadOnly;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;

/**
 * What a resource needs so that the page of a deleted record opens and writes nothing.
 */
final class DeletedRecordPagesAudit
{
    /**
     * @param  class-string<\Filament\Resources\Resource>  $resource
     * @return list<string> the classes that miss their trait
     */
    public static function missingOn(string $resource): array
    {
        $needed = [$resource => OpensDeletedRecords::class];

        foreach ($resource::getPages() as $page) {
            if ($page instanceof PageRegistration && is_a($page->getPage(), EditRecord::class, true)) {
                $needed[$page->getPage()] = KeepsDeletedRecordsReadOnly::class;
            }
        }

        foreach (self::relationManagersOf($resource::getRelations()) as $manager) {
            $needed[$manager] = IsReadOnlyForDeletedOwner::class;
        }

        return array_keys(array_filter(
            $needed,
            static fn (string $trait, string $class): bool => ! in_array($trait, class_uses_recursive($class), true),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * @param  array<mixed>  $managers
     * @return list<class-string>
     */
    private static function relationManagersOf(array $managers): array
    {
        $classes = [];

        foreach ($managers as $manager) {
            array_push($classes, ...match (true) {
                $manager instanceof RelationGroup => self::relationManagersOf($manager->getManagers()),
                $manager instanceof RelationManagerConfiguration => [$manager->relationManager],
                default => [$manager],
            });
        }

        return $classes;
    }
}
