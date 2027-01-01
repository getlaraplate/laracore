<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament;

use Filament\Panel;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laraplate\Core\Filament\Support\UndeclaredComponents;
use Override;

/**
 * The panel {@see LaraplatePanelProvider} builds. The rules of the backoffice hold inside it, whatever its id, and in no
 * other panel of the application.
 *
 * A resource, a page or a widget that does not say who may open it ({@see UndeclaredComponents}) is for the superadmin:
 * for anybody else it is as if it were not registered. Its route is refused by
 * {@see \Laraplate\Core\Http\Middleware\RefuseUndeclaredPages}.
 */
final class LaraplatePanel extends Panel
{
    #[Override]
    public function getResources(): array
    {
        return $this->declared(parent::getResources());
    }

    #[Override]
    public function getPages(): array
    {
        return $this->declared(parent::getPages());
    }

    #[Override]
    public function getWidgets(): array
    {
        return $this->declared(parent::getWidgets());
    }

    /**
     * Tells the log which components nobody but the superadmin opens, once a day for the same ones.
     */
    public function warnAboutUndeclaredComponents(): void
    {
        $undeclared = array_values(array_filter(
            array_map(self::classOf(...), [...parent::getResources(), ...parent::getPages(), ...parent::getWidgets()]),
            UndeclaredComponents::contains(...),
        ));

        if ($undeclared !== [] && Cache::add('filament.undeclared_components.' . hash('sha256', implode('|', $undeclared)), true, now()->addDay())) {
            Log::warning('Components of the backoffice that do not say who may open them: only the superadmin does.', ['components' => $undeclared]);
        }
    }

    private static function classOf(string|WidgetConfiguration $component): string
    {
        return $component instanceof WidgetConfiguration ? $component->widget : $component;
    }

    /**
     * All of them while nobody is signed in: the routes are registered then.
     *
     * @template TComponent of string|WidgetConfiguration
     *
     * @param  array<array-key, TComponent>  $components
     * @return array<array-key, TComponent>
     */
    private function declared(array $components): array
    {
        $guard = Auth::guard($this->getAuthGuard());
        $user = $guard->hasUser() ? $guard->user() : null;

        if ($user === null || $user->isSuperAdmin()) {
            return $components;
        }

        return array_filter($components, static fn (string|WidgetConfiguration $component): bool => ! UndeclaredComponents::contains(self::classOf($component)));
    }
}
