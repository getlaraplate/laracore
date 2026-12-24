<?php

declare(strict_types=1);

namespace Laraplate\Core\Enums\Concerns;

use Exception;
use Illuminate\Support\Str;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;

trait HasModuleTablesUtils
{
    public static function getModelClassName(self $case): string
    {
        $current_module = class_module($case);
        $prefix = '';

        if (Str::endsWith($case->name, 'Translation')) {
            $prefix = 'Translations\\';
        } elseif (Str::startsWith($case->name, 'Has') || Str::endsWith($case->name, 'les')) {
            $prefix = 'Pivot\\';
        }

        $class_name = resolve(IModuleNamespaceResolver::class)->classIn($current_module, 'Models\\' . $prefix . Str::singular($case->name));

        if (! class_exists($class_name)) {
            throw new Exception("Not a {$current_module} module table: {$case->value}, model: {$class_name}");
        }

        return $class_name;
    }
}
