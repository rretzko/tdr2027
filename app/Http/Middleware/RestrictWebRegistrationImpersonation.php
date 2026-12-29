<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Version;
use Closure;
use Illuminate\Http\Request;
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
 * Livewire's update/upload endpoints carry every component interaction
 * regardless of page, so they can't be scoped by route name; they're
 * allowed, and the page-level lock decides which components can be loaded
 * in the first place. payments.paypal.return is allowed so a payment made
 * on the teacher's behalf can complete.
 */
class RestrictWebRegistrationImpersonation
{
    private const ALLOWED_ROUTES = [
        'dashboard', 'feedback.index', 'guides.show', 'founder.stop-impersonating',
        'verification.notice', 'verification.verify', 'verification.send', 'logout',
        'payments.paypal.return',
    ];

    private const ALLOWED_ROUTE_SUFFIXES = ['livewire.update', 'livewire.upload-file', 'livewire.preview-file'];

    public function handle(Request $request, Closure $next): Response
    {
        if (session('impersonation_scope') !== 'web_registration_manager') {
            return $next($request);
        }

        $routeName = $request->route()?->getName();

        if ($routeName === null || $this->isAllowed($request, $routeName)) {
            return $next($request);
        }

        return response()->view('impersonation-blocked', [], 403);
    }

    private function isAllowed(Request $request, string $routeName): bool
    {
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
        $routeVersion = $request->route('version');

        if ($routeVersion === null) {
            return false;
        }

        $versionId = $routeVersion instanceof Version ? $routeVersion->id : (int) $routeVersion;

        return $versionId === (int) session('impersonation_version_id');
    }
}
