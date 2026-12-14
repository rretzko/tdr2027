<?php

declare(strict_types=1);

use App\Enums\CandidateStatus;
use App\Livewire\Events\Show;
use App\Livewire\Events\TabRoom\Reports\EnsembleParticipation;
use App\Livewire\Events\VersionEdit;
use App\Models\Candidate;
use App\Models\Ensemble;
use App\Models\Event;
use App\Models\RehearsalManagerEnsemble;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionDate;
use App\Models\VoicePart;
use App\Services\VersionRoleAssignmentService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

/**
 * A closed Version with two Ensembles, one accepted Candidate in each, and a
 * Rehearsal Manager covering only Mixed.
 *
 * @return array{version: Version, mixed: Ensemble, treble: Ensemble, mixedCandidate: Candidate, trebleCandidate: Candidate, manager: User, founder: User}
 */
function makeRehearsalManagerScenario(string $status = 'closed'): array
{
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => $status]);
    $mixed = Ensemble::factory()->create(['event_id' => $event->id, 'name' => 'Mixed Chorus']);
    $treble = Ensemble::factory()->create(['event_id' => $event->id, 'name' => 'Treble Chorus']);
    $version->ensembleOrder()->create(['ensemble_id' => $mixed->id, 'order_by' => 1]);
    $version->ensembleOrder()->create(['ensemble_id' => $treble->id, 'order_by' => 2]);
    $voicePart = VoicePart::factory()->create();

    $mixedCandidate = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::Accepted, 'accepted_ensemble_id' => $mixed->id]);
    $trebleCandidate = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::Accepted, 'accepted_ensemble_id' => $treble->id]);

    $founder = makeFounder();
    $manager = Teacher::factory()->create(['onboarding_completed_at' => now()])->user;
    app(VersionRoleAssignmentService::class)->assignRehearsalManager($founder, $version, $manager, [$mixed->id]);

    return compact('version', 'mixed', 'treble', 'mixedCandidate', 'trebleCandidate', 'manager', 'founder');
}

test('assigning a Rehearsal Manager without a choice covers every ensemble', function () {
    ['version' => $version, 'founder' => $founder] = makeRehearsalManagerScenario();
    $other = Teacher::factory()->create()->user;
    $service = app(VersionRoleAssignmentService::class);

    $service->assignRole($founder, $version, $other, 'Rehearsal Manager');

    expect($service->rehearsalManagerEnsembleIds($other, $version))->toBeNull();
});

test('ensembles can be changed without changing the role, and removing the role clears them', function () {
    ['version' => $version, 'mixed' => $mixed, 'treble' => $treble, 'manager' => $manager, 'founder' => $founder] = makeRehearsalManagerScenario();
    $service = app(VersionRoleAssignmentService::class);

    expect($service->rehearsalManagerEnsembleIds($manager, $version))->toBe([$mixed->id]);

    $service->updateRehearsalManagerEnsembles($founder, $version, $manager, [$mixed->id, $treble->id]);
    expect($service->rehearsalManagerEnsembleIds($manager, $version))->toEqualCanonicalizing([$mixed->id, $treble->id]);

    $service->updateRehearsalManagerEnsembles($founder, $version, $manager, null);
    expect($service->rehearsalManagerEnsembleIds($manager, $version))->toBeNull()
        ->and($service->isRehearsalManager($manager, $version))->toBeTrue();

    $service->revokeRole($founder, $version, $manager, 'Rehearsal Manager');
    expect(RehearsalManagerEnsemble::where('user_id', $manager->id)->exists())->toBeFalse();
});

test('an ensemble can have more than one Rehearsal Manager', function () {
    ['version' => $version, 'mixed' => $mixed, 'founder' => $founder] = makeRehearsalManagerScenario();
    $second = Teacher::factory()->create()->user;

    app(VersionRoleAssignmentService::class)->assignRehearsalManager($founder, $version, $second, [$mixed->id]);

    expect(RehearsalManagerEnsemble::where('version_id', $version->id)->where('ensemble_id', $mixed->id)->count())->toBe(2);
});

test('an ensemble from another event is rejected', function () {
    ['version' => $version, 'manager' => $manager, 'founder' => $founder] = makeRehearsalManagerScenario();
    $foreign = Ensemble::factory()->create();

    expect(fn () => app(VersionRoleAssignmentService::class)->updateRehearsalManagerEnsembles($founder, $version, $manager, [$foreign->id]))
        ->toThrow(HttpException::class);
});

test('a Rehearsal Manager sees only their ensembles once the Version is closed', function () {
    ['version' => $version, 'treble' => $treble, 'mixedCandidate' => $mixedCandidate, 'trebleCandidate' => $trebleCandidate, 'manager' => $manager] = makeRehearsalManagerScenario();

    // One ensemble covered: it is picked automatically.
    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->assertSet('ensembleId', $mixedCandidate->accepted_ensemble_id)
        ->assertSee($mixedCandidate->student->user->sort_name)
        ->assertDontSee('Treble Chorus')
        ->assertDontSee($trebleCandidate->student->user->sort_name)
        // Asking for an ensemble they don't cover falls back to none.
        ->set('ensembleId', $treble->id)
        ->assertDontSee($trebleCandidate->student->user->sort_name);
});

test('a Rehearsal Manager is refused before the Version closes and after the rehearsal ends', function () {
    ['version' => $version, 'manager' => $manager] = makeRehearsalManagerScenario('active');

    Livewire::actingAs($manager)->test(EnsembleParticipation::class, ['version' => $version])->assertStatus(403);

    $version->update(['status' => 'closed']);
    VersionDate::create(['version_id' => $version->id, 'date_type' => 'rehearsal', 'start_at' => now()->subMonth(), 'end_at' => now()->addDay()]);
    Livewire::actingAs($manager)->test(EnsembleParticipation::class, ['version' => $version->fresh()])->assertOk();

    VersionDate::where('version_id', $version->id)->where('date_type', 'rehearsal')->update(['end_at' => now()->subMinute()]);
    Livewire::actingAs($manager)->test(EnsembleParticipation::class, ['version' => $version->fresh()])->assertStatus(403);
});

test('a Rehearsal Manager can move a member between post-selection statuses and back', function () {
    ['version' => $version, 'mixedCandidate' => $candidate, 'manager' => $manager] = makeRehearsalManagerScenario();

    $page = Livewire::actingAs($manager)->test(EnsembleParticipation::class, ['version' => $version]);

    $page->call('setStatus', $candidate->id, CandidateStatus::Removed->value)
        ->assertSee($candidate->student->user->sort_name);
    expect($candidate->fresh()->getRawOriginal('status'))->toBe('removed');

    $page->call('setStatus', $candidate->id, CandidateStatus::Accepted->value);
    expect($candidate->fresh()->getRawOriginal('status'))->toBe('accepted');

    $page->call('setStatus', $candidate->id, CandidateStatus::NotAccepted->value)->assertStatus(400);
});

test('a Rehearsal Manager cannot change a member of an ensemble they do not cover', function () {
    ['version' => $version, 'trebleCandidate' => $candidate, 'manager' => $manager] = makeRehearsalManagerScenario();

    $page = Livewire::actingAs($manager)->test(EnsembleParticipation::class, ['version' => $version]);

    expect(fn () => $page->call('setStatus', $candidate->id, CandidateStatus::Removed->value))
        ->toThrow(ModelNotFoundException::class);

    expect($candidate->fresh()->getRawOriginal('status'))->toBe('accepted');
});

test('the roster exports list Accepted members of covered ensembles only', function () {
    ['version' => $version, 'mixed' => $mixed, 'treble' => $treble, 'mixedCandidate' => $candidate, 'manager' => $manager] = makeRehearsalManagerScenario();
    $removed = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $candidate->voice_part_id, 'status' => CandidateStatus::Removed, 'accepted_ensemble_id' => $mixed->id]);
    actingAs($manager);

    $csv = get(route('events.versions.tab-room.reports.ensemble-participation.export', ['version' => $version, 'format' => 'csv', 'ensemble_id' => $mixed->id]))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain($candidate->student->user->sort_name)
        ->and(str_contains((string) $csv, $removed->student->user->sort_name))->toBeFalse();

    get(route('events.versions.tab-room.reports.ensemble-participation.export', ['version' => $version, 'format' => 'csv', 'ensemble_id' => $treble->id]))
        ->assertForbidden();
});

test('the Roles tab asks for ensembles and can edit them later', function () {
    ['version' => $version, 'mixed' => $mixed, 'treble' => $treble, 'manager' => $manager, 'founder' => $founder] = makeRehearsalManagerScenario();
    $newManager = Teacher::factory()->create()->user;
    $service = app(VersionRoleAssignmentService::class);

    Livewire::actingAs($founder)
        ->test(VersionEdit::class, ['version' => $version])
        ->set('assign_user_id', $newManager->id)
        ->set('assign_role', 'Rehearsal Manager')
        ->call('assignRole')
        ->assertHasErrors('assign_rehearsal_ensemble_ids')
        ->set('assign_rehearsal_ensemble_ids', [(string) $treble->id])
        ->call('assignRole')
        ->assertHasNoErrors();

    expect($service->rehearsalManagerEnsembleIds($newManager, $version))->toBe([$treble->id]);

    Livewire::actingAs($founder)
        ->test(VersionEdit::class, ['version' => $version])
        ->call('editRehearsalEnsembles', $manager->id)
        ->assertSet('rehearsal_ensemble_ids', [(string) $mixed->id])
        ->set('rehearsal_all', true)
        ->call('saveRehearsalEnsembles')
        ->assertHasNoErrors();

    expect($service->rehearsalManagerEnsembleIds($manager, $version))->toBeNull()
        ->and($service->isRehearsalManager($manager, $version))->toBeTrue();
});

test('the Event page shows the Rehearsal button to Event staff and to a Rehearsal Manager in the window', function () {
    ['version' => $version, 'manager' => $manager, 'founder' => $founder] = makeRehearsalManagerScenario();

    Livewire::actingAs($founder)
        ->test(Show::class, ['event' => $version->event])
        ->assertSee(route('events.versions.tab-room.reports.ensemble-participation', $version));

    Livewire::actingAs($manager)
        ->test(Show::class, ['event' => $version->event])
        ->assertSee(route('events.versions.tab-room.reports.ensemble-participation', $version));
});
