<?php

declare(strict_types=1);

use App\Enums\CandidateStatus;
use App\Livewire\Events\Reports\ParticipatingTeachers;
use App\Models\Candidate;
use App\Models\CoRegistrationManagerCounty;
use App\Models\County;
use App\Models\School;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Version;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

/**
 * CandidateObserver::created() writes candidate_status_history.user_id from
 * Auth::id(), which is NOT NULL — callers must actingAs() someone before
 * creating Candidates via this helper (matches CandidateDetailTest's
 * established pattern).
 */
function makeParticipatingTeacher(Version $version, ?County $county = null, int $registeredCount = 1): Teacher
{
    $county ??= County::factory()->create();
    $school = School::factory()->create(['county_id' => $county->id]);
    $teacher = Teacher::factory()->create();

    Candidate::factory()->registered()->count($registeredCount)->create([
        'version_id' => $version->id,
        'school_id' => $school->id,
        'teacher_id' => $teacher->id,
    ]);

    return $teacher;
}

test('mount aborts with 403 for a user with no relevant role', function () {
    $user = User::factory()->create();
    $version = Version::factory()->create();

    Livewire::actingAs($user)
        ->test(ParticipatingTeachers::class, ['version' => $version])
        ->assertStatus(403);
});

test('lists a teacher with registered candidates and shows the correct count', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $teacher = makeParticipatingTeacher($version, registeredCount: 3);

    Livewire::actingAs($founder)
        ->test(ParticipatingTeachers::class, ['version' => $version])
        ->assertOk()
        ->assertSee($teacher->user->name)
        ->assertSee('3');
});

test('does not list a teacher whose candidates are only eligible, not registered', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $school = School::factory()->create();
    $teacher = Teacher::factory()->create();
    Candidate::factory()->create([
        'version_id' => $version->id,
        'school_id' => $school->id,
        'teacher_id' => $teacher->id,
    ]);

    Livewire::actingAs($founder)
        ->test(ParticipatingTeachers::class, ['version' => $version])
        ->assertOk()
        ->assertDontSee($teacher->user->name);
});

test('a Co-Registration Manager only sees participating teachers within their assigned county', function () {
    actingAs(makeFounder());
    $version = Version::factory()->create();
    $countyA = County::factory()->create();
    $countyB = County::factory()->create();

    $teacherInA = makeParticipatingTeacher($version, $countyA);
    $teacherInB = makeParticipatingTeacher($version, $countyB);

    $coRegManager = User::factory()->create();
    grantVersionRole($coRegManager, $version, 'Co-Registration Manager');
    CoRegistrationManagerCounty::create([
        'version_id' => $version->id,
        'user_id' => $coRegManager->id,
        'county_id' => $countyA->id,
    ]);

    Livewire::actingAs($coRegManager)
        ->test(ParticipatingTeachers::class, ['version' => $version])
        ->assertOk()
        ->assertSee($teacherInA->user->name)
        ->assertDontSee($teacherInB->user->name);
});

test('search filters the roster by teacher or school name', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $school = School::factory()->create(['name' => 'Riverside High School']);
    $teacher = Teacher::factory()->create();
    Candidate::factory()->registered()->create([
        'version_id' => $version->id,
        'school_id' => $school->id,
        'teacher_id' => $teacher->id,
    ]);

    makeParticipatingTeacher($version);

    Livewire::actingAs($founder)
        ->test(ParticipatingTeachers::class, ['version' => $version])
        ->set('search', 'riverside')
        ->assertSee($teacher->user->name);
});

test('sorting by Registered toggles ascending and descending order', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $teacherFew = makeParticipatingTeacher($version, registeredCount: 1);
    $teacherMany = makeParticipatingTeacher($version, registeredCount: 5);

    $component = Livewire::actingAs($founder)
        ->test(ParticipatingTeachers::class, ['version' => $version])
        ->call('sortBy', 'count');

    $component->assertSeeInOrder([$teacherFew->user->name, $teacherMany->user->name]);

    $component->call('sortBy', 'count');

    $component->assertSeeInOrder([$teacherMany->user->name, $teacherFew->user->name]);
});

test('PDF export returns a PDF for an authorized user', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    makeParticipatingTeacher($version);

    get(route('events.versions.reports.participating-teachers.pdf', $version))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');
});

test('PDF export aborts with 403 for a user with no relevant role', function () {
    $user = User::factory()->create();
    $version = Version::factory()->create();

    actingAs($user);

    get(route('events.versions.reports.participating-teachers.pdf', $version))
        ->assertForbidden();
});

test('filterAndSort finds a teacher by first and last name even with a middle name', function () {
    $user = (new User)->forceFill(['first_name' => 'Ann', 'middle_name' => 'Marie', 'last_name' => 'Smith-Jones']);
    $teacher = (new Teacher)->setRelation('user', $user);
    $school = (new School)->forceFill(['name' => 'Penns Grove High School']);
    $rows = collect([['teacher' => $teacher, 'school' => $school]]);

    foreach (['Ann Smith-Jones', 'jones ann', 'penns grove'] as $search) {
        expect(ParticipatingTeachers::filterAndSort($rows, $search, 'teacher', 'asc'))->toHaveCount(1, "search: {$search}");
    }

    expect(ParticipatingTeachers::filterAndSort($rows, 'Ann Penns', 'teacher', 'asc'))->toHaveCount(0);
});

test('lists a teacher whose candidates already have results, but not one whose candidates withdrew', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $school = School::factory()->create();
    $resultsTeacher = Teacher::factory()->create();
    $withdrawnTeacher = Teacher::factory()->create();

    Candidate::factory()->create(['version_id' => $version->id, 'school_id' => $school->id, 'teacher_id' => $resultsTeacher->id, 'status' => CandidateStatus::Accepted->value]);
    Candidate::factory()->create(['version_id' => $version->id, 'school_id' => $school->id, 'teacher_id' => $resultsTeacher->id, 'status' => CandidateStatus::NotAccepted->value]);
    Candidate::factory()->create(['version_id' => $version->id, 'school_id' => $school->id, 'teacher_id' => $withdrawnTeacher->id, 'status' => CandidateStatus::Withdrew->value]);

    $rows = ParticipatingTeachers::baseRows($version, null);

    expect($rows)->toHaveCount(1)
        ->and($rows->first()['teacher']->id)->toBe($resultsTeacher->id)
        ->and($rows->first()['count'])->toBe(2);
});

test('CSV export streams name, email, phone and school columns for each teacher', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $teacher = makeParticipatingTeacher($version, registeredCount: 2);
    $user = $teacher->user;

    $response = get(route('events.versions.reports.participating-teachers.csv', $version))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/csv; charset=utf-8')
        ->assertDownload("participating-teachers-{$version->id}.csv");

    $lines = array_map(str_getcsv(...), preg_split('/\R/', trim($response->streamedContent())));

    expect($lines[0])->toBe(['First Name', 'Last Name', 'Email', 'Cell Phone', 'Work Phone', 'School', 'Registered'])
        ->and($lines)->toHaveCount(2)
        ->and($lines[1][0])->toBe($user->first_name)
        ->and($lines[1][1])->toBe($user->last_name)
        ->and($lines[1][2])->toBe($user->email)
        ->and($lines[1][6])->toBe('2');
});

test('CSV export honors the search filter', function () {
    $founder = makeFounder();
    actingAs($founder);
    $version = Version::factory()->create();
    $school = School::factory()->create(['name' => 'Riverside High School']);
    $teacher = Teacher::factory()->create();
    Candidate::factory()->registered()->create(['version_id' => $version->id, 'school_id' => $school->id, 'teacher_id' => $teacher->id]);
    makeParticipatingTeacher($version);

    $content = get(route('events.versions.reports.participating-teachers.csv', ['version' => $version, 'search' => 'riverside']))
        ->assertOk()
        ->streamedContent();

    expect(preg_split('/\R/', trim($content)))->toHaveCount(2)
        ->and($content)->toContain($teacher->user->email);
});

test('CSV export aborts with 403 for a user with no relevant role', function () {
    $user = User::factory()->create();
    $version = Version::factory()->create();

    actingAs($user);

    get(route('events.versions.reports.participating-teachers.csv', $version))
        ->assertForbidden();
});
