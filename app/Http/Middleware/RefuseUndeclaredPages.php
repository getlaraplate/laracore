<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Middleware;

use Closure;
use Filament\Resources\Pages\Page as ResourcePage;
use Illuminate\Http\Request;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Filament\Support\UndeclaredComponents;
use Symfony\Component\HttpFoundation\Response;

/**
 * Leaves to the superadmin the pages of the backoffice that do not say who may open them. A page of a resource is
 * judged by its resource.
 */
final class RefuseUndeclaredPages
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $page = $request->route()?->getControllerClass();

        if (is_string($page)) {
            $component = is_subclass_of($page, ResourcePage::class) ? $page::getResource() : $page;

            abort_if(UndeclaredComponents::contains($component) && ! PanelAbilities::isSuperAdmin(), 403);
        }

        return $next($request);
    }
}
