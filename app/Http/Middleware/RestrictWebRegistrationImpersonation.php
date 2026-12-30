<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Version;
use App\Support\LivewireOrigin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks a Web-Registration-Manager-initiated impersonation session
 * (session('impersonation_scope') === 'web_registration_manager') to the one
 * Version it was started from: only that Version's registrations.* pages,
 * plus the handful of routes every session needs. Everything else — the
 * teacher's Students, Schools, Events (including any Event Manager powers
 * they hold elsewhere), Settings, and other Versions — is refused.
 * Founder-initiated impersonation (no impersonation_scope) is untouched.
 *
 * A refused page renders inside the app layout rather than as a bare 403,
 * so the impersonation banner's "Return to Web Registration" button is
 * always on screen — a bare 403 stranded an Event Manager Student Preview
 * session with no way back (2026-09-10 incident; see
 * RestrictEventManagerStudentImpersonation). verification.* and logout are
 * allowed for the same reason.
 *
 * Livewire's update endpoint carries component interactions from any page,
 * so it is judged by the page each component was rendered on
 * (LivewireOrigin): the same rules as a page load. Allowing it outright let
 * a tab opened before the impersonation began (the manager's own Students
 * page, say) keep running as the impersonated teacher. Upload/preview
 * endpoints are signed URLs issued by an update that passed this check.
 * payments.paypal.return is allowed so a payment made on the teacher's
 * behalf can complete.
 */
class RestrictWebRegistrationImpersonation
{
    private const ALLOWED_ROUTES = [
        'dashboard', 'feedback.index', 'guides.show', 'founder.stop-impersonating',
        'verification.notice', 'verification.verify', 'verification.send', 'logout',
        'payments.paypal.return',
    ];

    private const ALLOWED_ROUTE_SUFFIXES = ['livewire.upload-file', 'livewire.preview-file'];

    public function handle(Request $request, Closure $next): Response
    {
        if (session('impersonation_scope') !== 'web_registration_manager') {
            return $next($request);
        }

        $route = $request->route();
        $routeName = $route instanceof Route ? $route->getName() : null;

        if (LivewireOrigin::isUpdateRequest($routeName)) {
            $origins = LivewireOrigin::routes($request);
            $allowed = $origins !== [] && collect($origins)->every(
                fn (?Route $origin): bool => $origin !== null && $this->isAllowed($origin),
            );
        } else {
            $allowed = ! $route instanceof Route || $routeName === null || $this->isAllowed($route);
        }

        return $allowed ? $next($request) : response()->view('impersonation-blocked', [], 403);
    }

    private function isAllowed(Route $route): bool
    {
        $routeName = $route->getName();

        if ($routeName === null) {
            return false;
        }

        if (in_array($routeName, self::ALLOWED_ROUTES, true)) {
            return true;
        }

        foreach (self::ALLOWED_ROUTE_SUFFIXES as $suffix) {
            if (str_ends_with($routeName, $suffix)) {
                return true;
            }
        }

        if (! str_starts_with($routeName, 'registrations.')) {
            return false;
        }

        // registrations.* routes without a {version} (the index pages, which
        // list every Version the teacher is in) are refused along with the rest.
        $routeVersion = $route->parameter('version');

        if ($routeVersion === null) {
            return false;
        }

        $versionId = $routeVersion instanceof Version ? $routeVersion->id : (int) $routeVersion;

        return $versionId === (int) session('impersonation_version_id');
    }
}
