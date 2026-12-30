<?php

declare(strict_types=1);

use App\Http\Middleware\RestrictEventManagerStudentImpersonation;
use App\Http\Middleware\RestrictWebRegistrationImpersonation;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withSession;

uses(RefreshDatabase::class);

/*
 * The middleware is called directly with a standalone, never-registered
 * Route object named like Livewire's update route — registering a fake
 * '*.livewire.update' route would collide with Livewire's own for the rest
 * of the run (see RestrictEventManagerStudentImpersonationTest).
 *
 * Each component's snapshot carries memo.path, the page it was rendered on.
 * A path the impersonation lock would refuse to load must be refused here
 * too, or a tab opened before the impersonation keeps acting as the
 * impersonated user.
 */

/**
 * @param  list<string>  $pagePaths
 */
function livewireOriginUpdateRequest(array $pagePaths): Request
{
    $components = array_map(fn (string $path): array => [
        'snapshot' => (string) json_encode(['data' => [], 'memo' => ['id' => 'x', 'name' => 'any', 'path' => $path, 'method' => 'GET'], 'checksum' => 'c']),
        'updates' => [],
        'calls' => [],
    ], $pagePaths);

    $request = Request::create('/never-registered', 'POST', ['components' => $components]);
    $route = (new RoutingRoute(['POST'], '/never-registered', fn () => null))->name('default-livewire.update');
    $request->setRouteResolver(fn () => $route);

    return $request;
}

function livewireOriginRun(object $middleware, Request $request): int
{
    try {
        return $middleware->handle($request, fn () => response('ok'))->getStatusCode();
    } catch (HttpException $e) {
        return $e->getStatusCode();
    }
}

function webRegistrationScope(int $versionId): void
{
    // The refusal renders inside the app layout, which needs a signed-in user.
    actingAs(User::factory()->create());
    session(['impersonator_id' => 1, 'impersonation_scope' => 'web_registration_manager', 'impersonation_version_id' => $versionId]);
}

test('a Web Registration impersonation runs updates from its locked Version\'s pages and the dashboard', function () {
    webRegistrationScope(42);

    expect(livewireOriginRun(new RestrictWebRegistrationImpersonation, livewireOriginUpdateRequest(['registrations/42'])))->toBe(200)
        ->and(livewireOriginRun(new RestrictWebRegistrationImpersonation, livewireOriginUpdateRequest(['registrations/42/obligations', 'dashboard'])))->toBe(200);
});

test('a Web Registration impersonation refuses updates from a page it could not load (a tab opened before impersonating)', function (array $paths) {
    webRegistrationScope(42);

    expect(livewireOriginRun(new RestrictWebRegistrationImpersonation, livewireOriginUpdateRequest($paths)))->toBe(403);
})->with([
    'the Students page' => [['students']],
    'another Version' => [['registrations/43']],
    'the all-Versions index' => [['registrations']],
    'one blocked component among allowed ones' => [['registrations/42', 'students']],
    'an unknown path' => [['no/such/page']],
    'no components at all' => [[]],
]);

test('a session that is not impersonating is unaffected', function () {
    expect(livewireOriginRun(new RestrictWebRegistrationImpersonation, livewireOriginUpdateRequest(['students'])))->toBe(200)
        ->and(livewireOriginRun(new RestrictEventManagerStudentImpersonation, livewireOriginUpdateRequest(['students'])))->toBe(200);
});

test('a student preview runs updates only from its own candidate\'s student pages', function () {
    session(['impersonator_id' => 1, 'impersonation_scope' => 'event_manager_student_preview', 'impersonation_candidate_id' => 7]);
    $middleware = new RestrictEventManagerStudentImpersonation;

    expect(livewireOriginRun($middleware, livewireOriginUpdateRequest(['sfdi/events/7'])))->toBe(200)
        ->and(livewireOriginRun($middleware, livewireOriginUpdateRequest(['sfdi/events'])))->toBe(200)
        ->and(livewireOriginRun($middleware, livewireOriginUpdateRequest(['sfdi/events/8'])))->toBe(403)
        ->and(livewireOriginRun($middleware, livewireOriginUpdateRequest(['students'])))->toBe(403)
        ->and(livewireOriginRun($middleware, livewireOriginUpdateRequest([])))->toBe(403);
});

function livewireOriginSnapshotFrom(string $path): string
{
    preg_match('/wire:snapshot="([^"]+)"/', (string) get($path)->getContent(), $match);

    return html_entity_decode($match[1] ?? '');
}

test('end to end: a real stale-tab component from before the impersonation is refused, the dashboard still works', function () {
    $user = User::factory()->create();
    Teacher::factory()->create(['user_id' => $user->id, 'onboarding_completed_at' => now()]);
    $user->assignRole('Teacher');
    actingAs($user);

    // Rendered before the impersonation started — the "old tab".
    $schoolsSnapshot = livewireOriginSnapshotFrom('/schools');
    $dashboardSnapshot = livewireOriginSnapshotFrom('/dashboard');
    expect($schoolsSnapshot)->not->toBe('')->and($dashboardSnapshot)->not->toBe('');

    $update = fn (string $snapshot) => withSession(['impersonator_id' => 1, 'impersonation_scope' => 'web_registration_manager', 'impersonation_version_id' => 42])
        ->postJson(route('default-livewire.update'), ['components' => [['snapshot' => $snapshot, 'updates' => [], 'calls' => []]]], ['X-Livewire' => 'true']);

    $update($schoolsSnapshot)->assertForbidden();
    $update($dashboardSnapshot)->assertOk();
});
