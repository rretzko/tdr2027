<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The pages a Livewire update request's components were rendered on.
 *
 * A Livewire update (POST …/livewire/update) carries interactions for
 * components from any page, so a route-name check on the update itself
 * proves nothing: a tab opened before an impersonation began keeps
 * working under the impersonated user, on pages the impersonation lock
 * would refuse to load. Each component's snapshot records the path it was
 * rendered on (memo.path); the snapshot is checksummed and Livewire
 * rejects a tampered one, so that path is trustworthy here.
 */
final class LivewireOrigin
{
    public static function isUpdateRequest(?string $routeName): bool
    {
        return $routeName !== null && str_ends_with($routeName, 'livewire.update');
    }

    /**
     * One entry per component in the request: the matched GET route of the
     * page it was rendered on, or null when that path isn't a known page.
     * An empty list means the request named no components.
     *
     * @return list<Route|null>
     */
    public static function routes(Request $request): array
    {
        $components = $request->input('components');

        if (! is_array($components)) {
            return [];
        }

        $routes = [];

        foreach ($components as $component) {
            $snapshot = is_array($component) && is_string($component['snapshot'] ?? null)
                ? json_decode($component['snapshot'], true)
                : null;
            $path = is_array($snapshot) ? data_get($snapshot, 'memo.path') : null;

            $routes[] = is_string($path) ? self::match($path) : null;
        }

        return $routes;
    }

    private static function match(string $path): ?Route
    {
        try {
            return RouteFacade::getRoutes()->match(Request::create('/'.ltrim($path, '/'), 'GET'));
        } catch (HttpException) {
            return null;
        }
    }
}
