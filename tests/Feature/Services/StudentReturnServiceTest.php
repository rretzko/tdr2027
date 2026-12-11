<?php

declare(strict_types=1);

use App\Enums\CandidateStatus;
use App\Enums\VersionDateType;
use App\Models\Candidate;
use App\Models\Event;
use App\Models\School;
use App\Models\Student;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionDate;
use App\Services\StudentReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

beforeEach(function () {
    // CandidateObserver writes candidate_status_history rows keyed by Auth::id().
    actingAs(User::factory()->create());
});

/**
 * Last year's (seniors class of 2026) and this year's Versions of one event.
 *
 * @return array{prior: Version, current: Version}
 */
function studentReturnVersions(): array
{
    $event = Event::factory()->create();

    return [
        'prior' => Version::factory()->create(['event_id' => $event->id, 'senior_class_of' => 2026, 'name' => 'Honor Choir 2026']),
        'current' => Version::factory()->create(['event_id' => $event->id, 'senior_class_of' => 2027]),
    ];
}

/**
 * A candidate on $version for $student at $school, with the student's class
 * year recorded at that school.
 */
function studentReturnCandidate(Version $version, Student $student, School $school, int $classOf, CandidateStatus $status): Candidate
{
    DB::table('school_student')->updateOrInsert(
        ['student_id' => $student->id, 'school_id' => $school->id],
        ['class_of' => $classOf, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
    );

    return Candidate::factory()->create([
        'version_id' => $version->id,
        'student_id' => $student->id,
        'school_id' => $school->id,
        'status' => $status,
    ]);
}

test('there is nothing to compare without an earlier Version of the event', function () {
    $version = Version::factory()->create(['senior_class_of' => 2027]);

    expect(app(StudentReturnService::class)->forVersion($version))->toBeNull();
});

test('last year\'s registrants are split by result into registered again, on a roster only, and not on a roster', function () {
    ['prior' => $prior, 'current' => $current] = studentReturnVersions();
    $school = School::factory()->create();

    // Accepted last year: one back and accepted again, one on a roster but not registered.
    $back = Student::factory()->create();
    studentReturnCandidate($prior, $back, $school, 2028, CandidateStatus::Accepted);
    studentReturnCandidate($current, $back, $school, 2028, CandidateStatus::Accepted);
    $rosterOnly = Student::factory()->create();
    studentReturnCandidate($prior, $rosterOnly, $school, 2028, CandidateStatus::Declined);
    studentReturnCandidate($current, $rosterOnly, $school, 2028, CandidateStatus::Eligible);

    // Not accepted last year: one back and not accepted again, two gone entirely.
    $tryAgain = Student::factory()->create();
    studentReturnCandidate($prior, $tryAgain, $school, 2029, CandidateStatus::NotAccepted);
    studentReturnCandidate($current, $tryAgain, $school, 2029, CandidateStatus::NotAccepted);
    foreach (range(1, 2) as $i) {
        studentReturnCandidate($prior, Student::factory()->create(), $school, 2029, CandidateStatus::NotAccepted);
    }

    // A senior last year graduated, so isn't counted as able to return.
    studentReturnCandidate($prior, Student::factory()->create(), $school, 2026, CandidateStatus::NotAccepted);
    // Never registered last year, so not part of the comparison.
    studentReturnCandidate($prior, Student::factory()->create(), $school, 2028, CandidateStatus::Pending);
    // New this year.
    studentReturnCandidate($current, Student::factory()->create(), $school, 2030, CandidateStatus::Registered);

    $result = app(StudentReturnService::class)->forVersion($current);

    expect($result['prior']->is($prior))->toBeTrue()
        ->and($result['couldReturn'])->toBe(5)
        ->and($result['graduated'])->toBe(1)
        ->and($result['registered'])->toBe(2)
        ->and($result['registeredPercent'])->toBe(40)
        ->and($result['resultsReleased'])->toBeTrue()
        ->and($result['current'])->toBe(['registrants' => 3, 'returning' => 2, 'newSinceLastYear' => 1])
        ->and($result['outcomes'])->toBe([
            ['key' => 'accepted', 'label' => 'Accepted', 'students' => 2, 'registered' => 1, 'registeredPercent' => 50, 'onRosterOnly' => 1, 'notOnRoster' => 0, 'decided' => 1, 'acceptedAgain' => 1],
            ['key' => 'notAccepted', 'label' => 'Not accepted', 'students' => 3, 'registered' => 1, 'registeredPercent' => 33, 'onRosterOnly' => 0, 'notOnRoster' => 2, 'decided' => 1, 'acceptedAgain' => 0],
        ]);
});

test('return is broken down by last year\'s grade', function () {
    ['prior' => $prior, 'current' => $current] = studentReturnVersions();
    $school = School::factory()->create();

    // Class of 2029 was in 9th grade when seniors were class of 2026.
    $ninth = Student::factory()->create();
    studentReturnCandidate($prior, $ninth, $school, 2029, CandidateStatus::NotAccepted);
    studentReturnCandidate($current, $ninth, $school, 2029, CandidateStatus::Registered);
    studentReturnCandidate($prior, Student::factory()->create(), $school, 2029, CandidateStatus::Accepted);
    studentReturnCandidate($prior, Student::factory()->create(), $school, 2027, CandidateStatus::Accepted);

    expect(app(StudentReturnService::class)->forVersion($current)['grades'])->toBe([
        ['grade' => 9, 'accepted' => ['students' => 1, 'registered' => 0], 'notAccepted' => ['students' => 1, 'registered' => 1]],
        ['grade' => 11, 'accepted' => ['students' => 1, 'registered' => 0], 'notAccepted' => ['students' => 0, 'registered' => 0]],
    ]);
});

test('a student who changed schools still counts as back', function () {
    ['prior' => $prior, 'current' => $current] = studentReturnVersions();
    $student = Student::factory()->create();
    studentReturnCandidate($prior, $student, School::factory()->create(), 2030, CandidateStatus::Accepted);
    studentReturnCandidate($current, $student, School::factory()->create(), 2030, CandidateStatus::Registered);

    $result = app(StudentReturnService::class)->forVersion($current);

    expect($result['registered'])->toBe(1)
        ->and($result['resultsReleased'])->toBeFalse()
        ->and($result['outcomes'][0]['decided'])->toBe(0);
});

test('the panel is final only once the Postmark Deadline has passed', function () {
    ['prior' => $prior, 'current' => $current] = studentReturnVersions();
    studentReturnCandidate($prior, Student::factory()->create(), School::factory()->create(), 2028, CandidateStatus::Accepted);
    VersionDate::create(['version_id' => $current->id, 'date_type' => VersionDateType::PostmarkDeadline, 'start_at' => '2026-12-01 05:00:00']);

    $service = app(StudentReturnService::class);

    expect($service->forVersion($current, Carbon::parse('2026-11-20'))['final'])->toBeFalse()
        ->and($service->forVersion($current, Carbon::parse('2026-12-02'))['final'])->toBeTrue();
});

test('the student return panel renders each result row and the grade table', function () {
    ['prior' => $prior, 'current' => $current] = studentReturnVersions();
    $school = School::factory()->create();
    $student = Student::factory()->create();
    studentReturnCandidate($prior, $student, $school, 2029, CandidateStatus::NotAccepted);
    studentReturnCandidate($current, $student, $school, 2029, CandidateStatus::Accepted);
    studentReturnCandidate($prior, Student::factory()->create(), $school, 2028, CandidateStatus::Accepted);

    $html = view('livewire.events.version-scorecard-student-return', [
        'studentReturn' => app(StudentReturnService::class)->forVersion($current),
    ])->render();

    expect($html)->toContain('Student return')
        ->toContain('Honor Choir 2026')
        ->toContain('Not accepted')
        ->toContain('Accepted this year')
        ->toContain('On a roster, not registered yet')
        ->toContain('Registered again, by grade last year')
        ->toContain('Grade 9');
});
