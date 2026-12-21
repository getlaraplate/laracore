<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Panel;
use Laraplate\Core\Providers\Filament\LaraplatePanelProvider;
use Override;

/**
 * An application's own panel provider: the stock panel with another brand name.
 */
final class StubPanelProvider extends LaraplatePanelProvider
{
    #[Override]
    public function panel(Panel $panel): Panel
    {
        return parent::panel($panel)->brandName('Stub');
    }
}
