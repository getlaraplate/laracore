<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Pages\Page;
use Override;

/**
 * A page that does not say who may open it.
 */
final class UndeclaredPage extends Page
{
    #[Override]
    protected static ?string $slug = 'undeclared-page';

    #[Override]
    protected static ?string $title = 'An undeclared page';
}
