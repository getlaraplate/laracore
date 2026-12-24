<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;

final class HasFormHarness
{
    use HasForm;

    public static function run(Schema $schema): Schema
    {
        return self::configureForm($schema);
    }
}
