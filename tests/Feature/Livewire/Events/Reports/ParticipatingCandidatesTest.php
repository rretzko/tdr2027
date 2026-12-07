<?php

declare(strict_types=1);

use App\Enums\CandidateStatus;
use App\Enums\FeeType;
use App\Enums\PhoneType;
use App\Livewire\Events\Reports\ParticipatingCandidates;
use App\Models\Candidate;
use App\Models\CandidateFeeWaiver;
use App\Models\CandidateStatusHistory;
use App\Models\CoRegistrationManagerCounty;
use App\Models\County;
use App\Models\EmergencyContact;
use App\Models\Ensemble;
use App\Models\Phone;
use App\Models\School;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionFee;
use App\Models\VoicePart;
use App\Services\CandidateFeeWaiverService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

/**
 * Attaches a new VoicePart to a new Ensemble under $version's Event, so it
 * appears in Version::availableVoiceParts() and can be selected on the edit
 * form.
 */
function makeAvailableVoicePart(Version $version): VoicePart
{
    $ensemble = Ensemble::factory()->create(['event_id' => $version->event_id]);
    $voicePart = VoicePart::factory()->create();
    $ensemble->voiceParts()->attach($voicePart->id);

    return $voicePart;
}

function makeParticipatingCandidate(Version $version, ?County $county = null): Candidate
{
    $county ??= County::factory()->create();
    $school = School::factory()->create(['county_id' => $county->id]);
    $teacher = Teacher::factory()->create();
    $voicePart = makeAvailableVoicePart($version);

    return Candidate::factory()->registered()->create([
        'version_id' => $version->id,
        'school_id' => $school->id,
        'teacher_id' => $teacher->id,
        'voice_part_id' => $voicePart->id,
    ]);
}

test('mount aborts with 403 for a user with no relevant role', function () {
    $user = User::factory()->create();
    $version = Version::factory()->create();

    Livewire::actingAs($user)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->assertStatus(403);
});

test('lists a registered candidate', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);

    Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->assertOk()
        ->assertSee($candidate->student->user->name);
});

test('school and teacher are rendered once per group, not repeated per candidate row', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $voicePart = makeAvailableVoicePart($version);

    $school = School::factory()->create(['name' => 'Riverside Chorale Academy']);
    $teacher = Teacher::factory()->create();
    $teacher->user->update(['first_name' => 'Priya', 'last_name' => 'Patel']);

    Candidate::factory()->registered()->count(3)->create([
        'version_id' => $version->id,
        'school_id' => $school->id,
        'teacher_id' => $teacher->id,
        'voice_part_id' => $voicePart->id,
    ]);

    $html = Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->html();

    // The page legitimately mentions the school/teacher name more than once
    // overall (the school filter dropdown, and the separate cards-vs-table
    // responsive layouts) — isolate the desktop table itself, where a
    // per-row repeat would be the actual regression.
    $tableSection = Str::before(Str::after($html, 'class="hidden lg:block"'), 'candidate-edit-form');

    expect(substr_count($tableSection, 'Riverside Chorale Academy'))->toBe(1);
    expect(substr_count($tableSection, 'Priya Patel'))->toBe(1);
});

test('default listing groups candidates by school, then teacher, then lists them alphabetically', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $voicePart = makeAvailableVoicePart($version);

    $schoolAlpha = School::factory()->create(['name' => 'Alpha High School']);
    $schoolZephyr = School::factory()->create(['name' => 'Zephyr High School']);

    $teacherBaker = Teacher::factory()->create();
    $teacherBaker->user->update(['first_name' => 'Bob', 'last_name' => 'Baker']);

    $teacherAdams = Teacher::factory()->create();
    $teacherAdams->user->update(['first_name' => 'Alex', 'last_name' => 'Adams']);

    $teacherYoung = Teacher::factory()->create();
    $teacherYoung->user->update(['first_name' => 'Yara', 'last_name' => 'Young']);

    // In School Alpha, alone — should sort first regardless of candidate name.
    $candidateCarl = Candidate::factory()->registered()->create([
        'version_id' => $version->id,
        'school_id' => $schoolAlpha->id,
        'teacher_id' => $teacherBaker->id,
        'voice_part_id' => $voicePart->id,
    ]);
    $candidateCarl->student->user->update(['first_name' => 'Zed', 'last_name' => 'Zephyrson']);

    // Both in School Zephyr — Adams' candidate should sort before Young's
    // candidate even though "Marcus" > "Amy" alphabetically, since teacher
    // grouping outranks candidate name.
    $candidateUnderYoung = Candidate::factory()->registered()->create([
        'version_id' => $version->id,
        'school_id' => $schoolZephyr->id,
        'teacher_id' => $teacherYoung->id,
        'voice_part_id' => $voicePart->id,
    ]);
    $candidateUnderYoung->student->user->update(['first_name' => 'Amy', 'last_name' => 'Amherst']);

    $candidateUnderAdams = Candidate::factory()->registered()->create([
        'version_id' => $version->id,
        'school_id' => $schoolZephyr->id,
        'teacher_id' => $teacherAdams->id,
        'voice_part_id' => $voicePart->id,
    ]);
    $candidateUnderAdams->student->user->update(['first_name' => 'Marcus', 'last_name' => 'Marlowe']);

    Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->assertSeeInOrder([
            $candidateCarl->student->user->name,
            $candidateUnderAdams->student->user->name,
            $candidateUnderYoung->student->user->name,
        ]);
});

test('a Co-Registration Manager only sees candidates within their assigned county', function () {
    actingAs(makeFounder());
    $version = Version::factory()->create();
    $countyA = County::factory()->create();
    $countyB = County::factory()->create();
    $candidateInA = makeParticipatingCandidate($version, $countyA);
    $candidateInB = makeParticipatingCandidate($version, $countyB);

    $coRegManager = User::factory()->create();
    grantVersionRole($coRegManager, $version, 'Co-Registration Manager');
    CoRegistrationManagerCounty::create(['version_id' => $version->id, 'user_id' => $coRegManager->id, 'county_id' => $countyA->id]);

    Livewire::actingAs($coRegManager)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->assertOk()
        ->assertSee($candidateInA->student->user->name)
        ->assertDontSee($candidateInB->student->user->name);
});

test('edit populates the form fields from the candidate', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);
    $studentUser = $candidate->student->user;
    $studentUser->update(['first_name' => 'Jamie', 'last_name' => 'Rivera']);
    Phone::create(['user_id' => $studentUser->id, 'type' => PhoneType::Home->value, 'raw_number' => '5551234567']);

    Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('edit', $candidate->id)
        ->assertSet('edit_first_name', 'Jamie')
        ->assertSet('edit_last_name', 'Rivera')
        ->assertSet('edit_home_phone', '(555) 123-4567');
});

test('save updates the candidate\'s name, voice part, phones, and emergency contact', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);
    $newVoicePart = makeAvailableVoicePart($version);
    $contact = EmergencyContact::factory()->create(['student_id' => $candidate->student_id]);

    Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('edit', $candidate->id)
        ->set('edit_first_name', 'Morgan')
        ->set('edit_last_name', 'Lee')
        ->set('edit_voice_part_id', (string) $newVoicePart->id)
        ->set('edit_home_phone', '5559876543')
        ->set('edit_cell_phone', '5551112222')
        ->set('edit_emergency_contact_id', (string) $contact->id)
        ->call('save')
        ->assertHasNoErrors();

    $candidate->refresh();
    $studentUser = $candidate->student->user->refresh();

    expect($studentUser->first_name)->toBe('Morgan');
    expect($studentUser->last_name)->toBe('Lee');
    expect($studentUser->cell_phone)->toBe('5551112222');
    expect(Phone::where('user_id', $studentUser->id)->where('type', PhoneType::Home->value)->value('raw_number'))->toBe('5559876543');
    expect($candidate->voice_part_id)->toBe($newVoicePart->id);
    expect($candidate->emergency_contact_id)->toBe($contact->id);
});

test('remove transitions the candidate to withdrew and records status history', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);

    Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('remove', $candidate->id, 'withdrew');

    expect($candidate->refresh()->status)->toBe(CandidateStatus::Withdrew);
    expect(CandidateStatusHistory::where('candidate_id', $candidate->id)->where('to_status', 'withdrew')->exists())->toBeTrue();
});

test('remove transitions the candidate to teacher_withdrawn', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);

    Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('remove', $candidate->id, 'teacher_withdrawn');

    expect($candidate->refresh()->status)->toBe(CandidateStatus::TeacherWithdrawn);
});

test('remove rejects a status other than withdrew or teacher_withdrawn', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);

    Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('remove', $candidate->id, 'accepted')
        ->assertStatus(400);
});

test('edit aborts with 404 for a candidate outside the acting user\'s county scope', function () {
    actingAs(makeFounder());
    $version = Version::factory()->create();
    $countyA = County::factory()->create();
    $countyB = County::factory()->create();
    $candidateInB = makeParticipatingCandidate($version, $countyB);

    $coRegManager = User::factory()->create();
    grantVersionRole($coRegManager, $version, 'Co-Registration Manager');
    CoRegistrationManagerCounty::create(['version_id' => $version->id, 'user_id' => $coRegManager->id, 'county_id' => $countyA->id]);

    // A mid-action firstOrFail() doesn't convert to an HTTP response inside
    // Livewire::test()->call() the way a mount-time abort does (see
    // VersionScoringRubricTest for the same pattern) — assert the thrown
    // exception directly instead of the HTTP status.
    $component = Livewire::actingAs($coRegManager)
        ->test(ParticipatingCandidates::class, ['version' => $version]);

    expect(fn () => $component->call('edit', $candidateInB->id))
        ->toThrow(ModelNotFoundException::class);
});

test('baseRows query count stays flat as candidate count grows (grade lookup N+1 regression)', function () {
    actingAs(makeFounder());
    $version = Version::factory()->create();

    makeParticipatingCandidate($version);

    DB::enableQueryLog();
    ParticipatingCandidates::baseRows($version, null);
    $oneCandidateQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    makeParticipatingCandidate($version);
    makeParticipatingCandidate($version);
    makeParticipatingCandidate($version);
    makeParticipatingCandidate($version);

    DB::enableQueryLog();
    ParticipatingCandidates::baseRows($version, null);
    $fiveCandidateQueryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($fiveCandidateQueryCount)->toBe($oneCandidateQueryCount);
});

test('PDF export returns a PDF for an authorized user', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    makeParticipatingCandidate($version);

    get(route('events.versions.reports.participating-candidates.pdf', $version))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

test('PDF export aborts with 403 for a user with no relevant role', function () {
    $user = User::factory()->create();
    $version = Version::factory()->create();

    actingAs($user);

    get(route('events.versions.reports.participating-candidates.pdf', $version))
        ->assertForbidden();
});

/*
|--------------------------------------------------------------------------
| Fee waivers (docs/plans/student-fee-waivers.md)
|--------------------------------------------------------------------------
*/

function makeFeeWaiverEventManager(Version $version): User
{
    $eventManager = User::factory()->create();
    grantVersionRole($eventManager, $version, 'Event Manager');

    return $eventManager;
}

test('an Event Manager can waive a fee for a candidate with a reason', function () {
    $version = Version::factory()->create();
    VersionFee::create(['version_id' => $version->id, 'registration' => 2000, 'housing' => 7500]);
    $candidate = makeParticipatingCandidate($version);
    $eventManager = makeFeeWaiverEventManager($version);

    Livewire::actingAs($eventManager)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->assertSee('Waive fees')
        ->call('openWaivers', $candidate->id)
        ->assertSet('waivingCandidateName', $candidate->student->user->name)
        ->set('waive_fee_types', [FeeType::Registration->value])
        ->set('waive_reason', 'Financial hardship')
        ->call('saveWaivers')
        ->assertHasNoErrors()
        ->assertSee('Fee waived');

    $waiver = CandidateFeeWaiver::sole();
    expect($waiver->candidate_id)->toBe($candidate->id)
        ->and($waiver->getRawOriginal('fee_type'))->toBe(FeeType::Registration->value)
        ->and($waiver->reason)->toBe('Financial hardship')
        ->and($waiver->waived_by_user_id)->toBe($eventManager->id);
});

test('waiving a fee requires a reason', function () {
    $version = Version::factory()->create();
    VersionFee::create(['version_id' => $version->id, 'registration' => 2000]);
    $candidate = makeParticipatingCandidate($version);

    Livewire::actingAs(makeFeeWaiverEventManager($version))
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('openWaivers', $candidate->id)
        ->set('waive_fee_types', [FeeType::Registration->value])
        ->set('waive_reason', '')
        ->call('saveWaivers')
        ->assertHasErrors(['waive_reason' => 'required']);

    expect(CandidateFeeWaiver::count())->toBe(0);
});

test('opening the modal prefills existing waivers and unchecking removes them', function () {
    $version = Version::factory()->create();
    VersionFee::create(['version_id' => $version->id, 'registration' => 2000]);
    $candidate = makeParticipatingCandidate($version);
    CandidateFeeWaiver::factory()->create(['candidate_id' => $candidate->id, 'reason' => 'Scholarship']);

    Livewire::actingAs(makeFeeWaiverEventManager($version))
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('openWaivers', $candidate->id)
        ->assertSet('waive_fee_types', [FeeType::Registration->value])
        ->assertSet('waive_reason', 'Scholarship')
        ->set('waive_fee_types', [])
        ->call('saveWaivers')
        ->assertHasNoErrors();

    expect(CandidateFeeWaiver::count())->toBe(0);
});

test('a fee type the Version charges nothing for cannot be waived', function () {
    $version = Version::factory()->create();
    VersionFee::create(['version_id' => $version->id, 'registration' => 2000, 'housing' => 0]);
    $candidate = makeParticipatingCandidate($version);

    Livewire::actingAs(makeFeeWaiverEventManager($version))
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('openWaivers', $candidate->id)
        ->set('waive_fee_types', [FeeType::Housing->value])
        ->set('waive_reason', 'Lives nearby')
        ->call('saveWaivers')
        ->assertHasErrors(['waive_fee_types.0']);

    expect(CandidateFeeWaiver::count())->toBe(0);
});

test('a Registration Manager sees the waiver badge but cannot open or save waivers', function () {
    $version = Version::factory()->create();
    VersionFee::create(['version_id' => $version->id, 'registration' => 2000]);
    $candidate = makeParticipatingCandidate($version);
    CandidateFeeWaiver::factory()->create(['candidate_id' => $candidate->id]);

    $registrationManager = User::factory()->create();
    grantVersionRole($registrationManager, $version, 'Registration Manager');

    Livewire::actingAs($registrationManager)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->assertSee('Fee waived')
        ->assertDontSee('Waive fees')
        ->call('openWaivers', $candidate->id)
        ->assertForbidden();

    Livewire::actingAs($registrationManager)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('saveWaivers')
        ->assertForbidden();

    expect(CandidateFeeWaiver::count())->toBe(1);
});

test('the waiver filter shows only candidates with a fee waived', function () {
    $version = Version::factory()->create();
    VersionFee::create(['version_id' => $version->id, 'registration' => 2000]);
    $waived = makeParticipatingCandidate($version);
    $charged = makeParticipatingCandidate($version);
    CandidateFeeWaiver::factory()->create(['candidate_id' => $waived->id]);

    Livewire::actingAs(makeFeeWaiverEventManager($version))
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->set('waiverFilter', 'waived')
        ->assertSee($waived->student->user->name)
        ->assertDontSee($charged->student->user->name);
});

test('syncing waivers leaves fee types outside the manageable set untouched', function () {
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);
    CandidateFeeWaiver::factory()->forFeeType(FeeType::Housing)->create(['candidate_id' => $candidate->id]);

    $result = app(CandidateFeeWaiverService::class)->sync(
        $candidate,
        [FeeType::Registration],
        [FeeType::Registration, FeeType::Participation],
        'Hardship',
        User::factory()->create(),
    );

    expect($result['added'])->toBe([FeeType::Registration])
        ->and($result['removed'])->toBe([])
        ->and(CandidateFeeWaiver::where('candidate_id', $candidate->id)->count())->toBe(2);
});

test('save stores a masked cell phone as digits and rejects one already used by another account', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $candidate = makeParticipatingCandidate($version);
    User::factory()->create(['cell_phone' => '6095551234']);

    $component = Livewire::actingAs($founder)
        ->test(ParticipatingCandidates::class, ['version' => $version])
        ->call('edit', $candidate->id)
        ->set('edit_cell_phone', '(609) 555-1234')
        ->call('save')
        ->assertHasErrors(['edit_cell_phone']);

    $component->set('edit_cell_phone', '(609) 555-9999')
        ->call('save')
        ->assertHasNoErrors();

    expect($candidate->student->user->refresh()->cell_phone)->toBe('6095559999');
});
