<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Support;

use Coolsam\Modules\Resource as CoolsamResource;
use Coolsam\Modules\Traits\CanAccessTrait;
use Filament\Clusters\Cluster;
use Filament\Pages\Concerns\CanAuthorizeAccess;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Laraplate\Core\Filament\Resource;
use ReflectionClass;
use ReflectionMethod;

/**
 * The resources, the pages and the widgets that do not say who may open them.
 *
 * Filament lets everybody of the panel open a page without a `canAccess()` of its own and see a widget without a
 * `canView()`; Coolsam's trait, and its resource with it, only asks whether the module is enabled, where {@see Resource}
 * asks the permission of the list too. A dashboard and a cluster have nothing of their own: their widgets and pages answer for themselves.
 */
final class UndeclaredComponents
{
    /**
     * @var array<string, bool>
     */
    private static array $known = [];

    public static function contains(string $class): bool
    {
        return self::$known[$class] ??= self::isUndeclared($class);
    }

    private static function isUndeclared(string $class): bool
    {
        if (str_starts_with($class, 'Filament\\')) {
            return false;
        }

        return match (true) {
            is_subclass_of($class, FilamentResource::class) => in_array(self::fileOf($class, 'canAccess'), self::filesOf(CoolsamResource::class, CanAccessTrait::class), true),
            is_a($class, Dashboard::class, true), is_a($class, Cluster::class, true) => false,
            is_subclass_of($class, Page::class) => in_array(self::fileOf($class, 'canAccess'), self::filesOf(CanAuthorizeAccess::class, CanAccessTrait::class), true),
            is_subclass_of($class, Widget::class) => in_array(self::fileOf($class, 'canView'), self::filesOf(Widget::class), true),
            default => false,
        };
    }

    /**
     * Where the method is written: for the method of a trait, the file of the trait.
     */
    private static function fileOf(string $class, string $method): string|false
    {
        return new ReflectionMethod($class, $method)->getFileName();
    }

    /**
     * @param  class-string  ...$classes
     * @return list<string|false>
     */
    private static function filesOf(string ...$classes): array
    {
        return array_map(static fn (string $class): string|false => new ReflectionClass($class)->getFileName(), array_values($classes));
    }
}
