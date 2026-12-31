<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Candidate;
use App\Support\LivewireOrigin;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the Event Manager Student Preview flow's restriction
 * (session('impersonation_scope') === 'event_manager_student_preview'):
 * the session may only reach the student-facing (sfdi.*) surface plus the
 * handful of routes shared by every portal, and sfdi.events.candidate is
 * further locked to the one Candidate the preview was started for — an
 * Event Manager previewing one student must not be able to browse to a
 * different real student's data by editing the URL. Every other route
 * (teacher/Event/Registrations/settings pages) is blocked outright. Other
 * impersonation scopes (none, or 'web_registration_manager') are untouched.
 *
 * The verification.* routes are allowed so that a student whose email
 * genuinely isn't verified sends the previewing Event Manager to the same
 * "verify your email" page the real student would hit (Laravel's `verified`
 * middleware redirects there on its own) — without this, that legitimate
 * redirect was itself blocked by this middleware, producing a dead-end 403
 * with no visible way back (2026-09-10 incident: the destination page never
 * rendered, so the "Return to Web Registration" banner never appeared
 * either — the session was only recoverable by clearing cookies). `logout`
 * is allowed for the same reason: always leave at least one guaranteed way
 * out that doesn't depend on this list being exhaustive.
 *
 * Livewire's update endpoint carries component interactions from any page,
 * so it is judged by the page each component was rendered on
 * (LivewireOrigin) under the same rules as a page load: sfdi.* (with the
 * candidate lock) or the shared routes. Allowing it outright let a tab
 * opened before the preview began keep running as the previewed student.
 * Saves on the student pages themselves are refused inside each component
 * (App\Livewire\Sfdi\Concerns\RespectsEventManagerPreview): the preview
 * can open every page but change nothing on the real student's record.
 */
class RestrictEventManagerStudentImpersonation
{
    private const ALLOWED_ROUTES = [
        'dashboard', 'feedback.index', 'guides.show', 'founder.stop-impersonating',
        'verification.notice', 'verification.verify', 'verification.send', 'logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (session('impersonation_scope') !== 'event_manager_student_preview') {
            return $next($request);
        }

        $route = $request->route();
        $routeName = $route instanceof Route ? $route->getName() : null;

        if (LivewireOrigin::isUpdateRequest($routeName)) {
            $origins = LivewireOrigin::routes($request);

            abort_unless($origins !== [] && collect($origins)->every(
                fn (?Route $origin): bool => $origin !== null && $this->isAllowed($origin),
            ), 403);

            return $next($request);
        }

        if (! $route instanceof Route || $routeName === null) {
            return $next($request);
        }

        abort_unless($this->isAllowed($route), 403);

        return $next($request);
    }

    private function isAllowed(Route $route): bool
    {
        $routeName = $route->getName();

        if ($routeName === null
            || (! str_starts_with($routeName, 'sfdi.') && ! in_array($routeName, self::ALLOWED_ROUTES, true))) {
            return false;
        }

        if ($routeName === 'sfdi.events.candidate') {
            $routeCandidate = $route->parameter('candidate');
            $candidateId = $routeCandidate instanceof Candidate ? $routeCandidate->id : (int) $routeCandidate;

            return $candidateId === (int) session('impersonation_candidate_id');
        }

        return true;
    }
}
