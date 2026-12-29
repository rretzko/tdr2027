<?php

declare(strict_types=1);

use App\Enums\TeacherRole;
use App\Livewire\Events\WebRegistration;
use App\Models\Candidate;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Pivots\StudentTeacher;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeWebRegVersion(bool $impersonationApproved = true): Version
{
    $event = Event::factory()->create([
        'organization_id' => Organization::factory()->create()->id,
        'impersonation_approved_at' => $impersonationApproved ? now() : null,
    ]);

    return Version::factory()->create(['event_id' => $event->id]);
}

function inviteWebRegTeacher(Version $version, Teacher $teacher): VersionInvitation
{
    return VersionInvitation::create([
        'version_id' => $version->id,
        'teacher_id' => $teacher->id,
        'status' => 'invited',
        'invited_at' => now(),
        'invited_by_user_id' => User::factory()->create()->id,
    ]);
}

test('mount aborts with 403 for a user with no version-scoped role on the Version', function () {
    $user = User::factory()->create();
    $version = makeWebRegVersion();

    Livewire::actingAs($user)
        ->test(WebRegistration::class, ['version' => $version])
        ->assertStatus(403);
});

test('a Registration Manager can open the page but sees only the Voice Part Audit tab', function () {
    $user = User::factory()->create();
    $version = makeWebRegVersion();
    grantVersionRole($user, $version, 'Registration Manager');

    Livewire::actingAs($user)
        ->test(WebRegistration::class, ['version' => $version])
        ->assertSet('fullAccess', false)
        ->assertSet('activeTab', 'voice-parts')
        ->assertSee('Voice Part Audit')
        ->assertDontSee('Impersonate Teacher')
        ->assertDontSee('Preview Student')
        ->assertDontSee('Transfer Students');
});

test('a Registration Manager still cannot impersonate, preview or transfer (source doc names only Web Registration Manager)', function () {
    $user = User::factory()->create();
    $version = makeWebRegVersion();
    grantVersionRole($user, $version, 'Registration Manager');
    $teacher = Teacher::factory()->create();
    inviteWebRegTeacher($version, $teacher);

    Livewire::actingAs($user)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('impersonate', $teacher->user_id)
        ->assertStatus(403);

    Livewire::actingAs($user)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('transferStudents')
        ->assertStatus(403);
});

test('full-access users see every tab including the Voice Part Audit', function () {
    $version = makeWebRegVersion();
    $webRegManager = User::factory()->create();
    grantVersionRole($webRegManager, $version, 'Web Registration Manager');

    Livewire::actingAs($webRegManager)
        ->test(WebRegistration::class, ['version' => $version])
        ->assertSet('fullAccess', true)
        ->assertSee('Impersonate Teacher')
        ->assertSee('Transfer Students')
        ->assertSee('Voice Part Audit');
});

test('mount allows Founder, Event Manager, and Web Registration Manager', function () {
    $version = makeWebRegVersion();

    Livewire::actingAs(makeFounder())
        ->test(WebRegistration::class, ['version' => $version])
        ->assertOk();

    $eventManager = User::factory()->create();
    grantVersionRole($eventManager, $version, 'Event Manager');
    Livewire::actingAs($eventManager)
        ->test(WebRegistration::class, ['version' => $version])
        ->assertOk();

    $webRegManager = User::factory()->create();
    grantVersionRole($webRegManager, $version, 'Web Registration Manager');
    Livewire::actingAs($webRegManager)
        ->test(WebRegistration::class, ['version' => $version])
        ->assertOk();
});

test('selecting a From school with exactly one invited teacher auto-selects that teacher and checks all their current students', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacher = Teacher::factory()->create();
    $teacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    $studentA = Student::factory()->create();
    $studentB = Student::factory()->create();
    foreach ([$studentA, $studentB] as $student) {
        $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
        StudentTeacher::create([
            'student_id' => $student->id,
            'teacher_id' => $teacher->id,
            'school_id' => $school->id,
            'subject' => 'chorus',
            'role' => TeacherRole::Primary->value,
            'is_active' => true,
        ]);
    }

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->assertSet('fromTeacherId', $teacher->id)
        ->assertSet('selectedStudentIds', fn (array $ids): bool => collect($ids)->sort()->values()->all() === collect([$studentA->id, $studentB->id])->sort()->values()->all());
});

test('selecting a From school with more than one invited teacher does not auto-select a teacher', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacherOne = Teacher::factory()->create();
    $teacherOne->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherOne);
    $teacherTwo = Teacher::factory()->create();
    $teacherTwo->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherTwo);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->assertSet('fromTeacherId', null)
        ->assertSet('selectedStudentIds', []);
});

test('selecting a To school with exactly one invited teacher auto-selects that teacher', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacher = Teacher::factory()->create();
    $teacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('toSchoolId', $school->id)
        ->assertSet('toTeacherId', $teacher->id);
});

test('selecting a To school with more than one invited teacher does not auto-select a teacher', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacherOne = Teacher::factory()->create();
    $teacherOne->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherOne);
    $teacherTwo = Teacher::factory()->create();
    $teacherTwo->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherTwo);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('toSchoolId', $school->id)
        ->assertSet('toTeacherId', null);
});

test('unchecking all From students resets the To selection back to its disabled/empty state', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $fromSchool = School::factory()->create();
    $fromTeacher = Teacher::factory()->create();
    $fromTeacher->schools()->attach($fromSchool->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $fromTeacher);

    $toSchool = School::factory()->create();
    $toTeacher = Teacher::factory()->create();
    $toTeacher->schools()->attach($toSchool->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $toTeacher);

    $student = Student::factory()->create();
    $fromSchool->students()->attach($student->id, ['is_active' => true, 'class_of' => $fromSchool->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $fromTeacher->id,
        'school_id' => $fromSchool->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $fromSchool->id)
        ->set('fromTeacherId', $fromTeacher->id) // auto-selected anyway (only teacher), set explicitly for clarity
        ->assertSet('selectedStudentIds', [$student->id])
        ->set('toSchoolId', $toSchool->id)
        ->assertSet('toTeacherId', $toTeacher->id) // auto-selected (only teacher at toSchool)
        ->set('selectedStudentIds', [])
        ->assertSet('toSchoolId', null)
        ->assertSet('toTeacherId', null);
});

test('the To teacher list excludes the From teacher when the same school is picked on both sides', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $fromTeacher = Teacher::factory()->create();
    $fromTeacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $fromTeacher);
    $otherTeacher = Teacher::factory()->create();
    $otherTeacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $otherTeacher);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $fromTeacher->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $fromTeacher->id)
        ->set('toSchoolId', $school->id)
        // Only one selectable teacher remains (otherTeacher) once fromTeacher
        // is excluded, so it should auto-select rather than staying null.
        ->assertSet('toTeacherId', $otherTeacher->id);
});

test('a previously-picked To teacher is cleared if a From change makes it collide', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacherA = Teacher::factory()->create();
    $teacherA->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherA);
    $teacherB = Teacher::factory()->create();
    $teacherB->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherB);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $teacherA->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);
    StudentTeacher::create([
        'student_id' => Student::factory()->create()->id,
        'teacher_id' => $teacherB->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    $component = Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $teacherB->id)
        ->set('toSchoolId', $school->id)
        ->set('toTeacherId', $teacherA->id)
        ->assertSet('toTeacherId', $teacherA->id);

    // Switching From to teacherA (the currently-picked To teacher) collides — clear it.
    $component->set('fromTeacherId', $teacherA->id)
        ->assertSet('toTeacherId', null);
});

test('transferStudents rejects the same teacher on both sides even if submitted directly', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacher = Teacher::factory()->create();
    $teacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $teacher->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $teacher->id)
        ->set('toSchoolId', $school->id)
        ->set('toTeacherId', $teacher->id)
        ->set('selectedStudentIds', [$student->id])
        ->call('transferStudents')
        ->assertHasErrors(['toTeacherId']);
});

test('the "Transfer To" prompt shows only until From is fully selected', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacher = Teacher::factory()->create();
    $teacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $teacher->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->assertSee('Select a school, teacher, and at least one student on the left first.')
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $teacher->id)
        ->assertDontSee('Select a school, teacher, and at least one student on the left first.');
});

test('manually selecting a From teacher checks all of their current students', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $teacherOne = Teacher::factory()->create();
    $teacherOne->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherOne);
    $teacherTwo = Teacher::factory()->create();
    $teacherTwo->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherTwo);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $teacherTwo->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $teacherTwo->id)
        ->assertSet('selectedStudentIds', [$student->id]);
});

test('switching the From teacher back and forth always reflects that teacher\'s real current roster (no stale query state)', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $teacherA = Teacher::factory()->create();
    $teacherA->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherA);
    $teacherAStudents = collect(range(1, 5))->map(function () use ($school, $teacherA) {
        $student = Student::factory()->create();
        $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
        StudentTeacher::create([
            'student_id' => $student->id,
            'teacher_id' => $teacherA->id,
            'school_id' => $school->id,
            'subject' => 'chorus',
            'role' => TeacherRole::Primary->value,
            'is_active' => true,
        ]);

        return $student->id;
    })->sort()->values()->all();

    $teacherB = Teacher::factory()->create();
    $teacherB->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacherB);

    $component = Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->assertSet('fromTeacherId', null)
        ->set('fromTeacherId', $teacherA->id)
        ->assertSet('selectedStudentIds', fn (array $ids): bool => collect($ids)->sort()->values()->all() === $teacherAStudents)
        ->set('fromTeacherId', $teacherB->id)
        ->assertSet('selectedStudentIds', []);

    $component->set('fromTeacherId', $teacherA->id)
        ->assertSet('selectedStudentIds', fn (array $ids): bool => collect($ids)->sort()->values()->all() === $teacherAStudents);
});

test('teachersForImpersonation only returns invited teachers matching the search term', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $invitedUser = User::factory()->create(['first_name' => 'Jamie', 'last_name' => 'Lannister']);
    $invitedTeacher = Teacher::factory()->create(['user_id' => $invitedUser->id]);
    inviteWebRegTeacher($version, $invitedTeacher);

    $uninvitedUser = User::factory()->create(['first_name' => 'Arya', 'last_name' => 'Stark']);
    Teacher::factory()->create(['user_id' => $uninvitedUser->id]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('impersonateSearch', 'Lannister')
        ->assertSee('Jamie')
        ->set('impersonateSearch', 'Stark')
        ->assertDontSee('Arya');
});

test('impersonate logs the manager in as an invited teacher, scoped to this Version', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $teacherUser = User::factory()->create();
    $teacher = Teacher::factory()->create(['user_id' => $teacherUser->id, 'onboarding_completed_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('impersonate', $teacherUser->id)
        ->assertRedirect(route('registrations.version', $version));

    expect(auth()->id())->toBe($teacherUser->id);
    expect(session('impersonator_id'))->toBe($manager->id);
    expect(session('impersonation_scope'))->toBe('web_registration_manager');
    expect(session('impersonation_version_id'))->toBe($version->id);
});

test('impersonate rejects a teacher not invited to this Version', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $teacherUser = User::factory()->create();
    Teacher::factory()->create(['user_id' => $teacherUser->id]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('impersonate', $teacherUser->id)
        ->assertStatus(403);
});

test('candidatesForStudentPreview only returns candidates on this Version matching the search term', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');
    actingAs($manager);

    $matchingUser = User::factory()->create(['first_name' => 'Jamie', 'last_name' => 'Lannister']);
    $matchingStudent = Student::factory()->create(['user_id' => $matchingUser->id]);
    Candidate::factory()->create(['student_id' => $matchingStudent->id, 'version_id' => $version->id]);

    $otherVersionUser = User::factory()->create(['first_name' => 'Jamie', 'last_name' => 'Stark']);
    $otherVersionStudent = Student::factory()->create(['user_id' => $otherVersionUser->id]);
    Candidate::factory()->create(['student_id' => $otherVersionStudent->id]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('previewStudentSearch', 'Lannister')
        ->assertSee('Jamie Lannister')
        ->set('previewStudentSearch', 'Stark')
        ->assertDontSee('Jamie Stark');
});

test('candidatesForStudentPreview matches every search word across first, middle and last names', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $user = User::factory()->create(['first_name' => 'Eve', 'middle_name' => 'Faith', 'last_name' => 'Raisch']);
    $student = Student::factory()->create(['user_id' => $user->id]);
    Candidate::factory()->create(['student_id' => $student->id, 'version_id' => $version->id]);

    $component = Livewire::actingAs($manager)->test(WebRegistration::class, ['version' => $version]);

    foreach (['eve', 'Eve Raisch', 'raisch eve', 'ai', 'Eve  Faith Raisch'] as $search) {
        expect($component->set('previewStudentSearch', $search)->viewData('candidatesForStudentPreview'))
            ->toHaveCount(1, "search: {$search}");
    }

    foreach (['Eva', 'Eve Smith', '%'] as $search) {
        expect($component->set('previewStudentSearch', $search)->viewData('candidatesForStudentPreview'))
            ->toHaveCount(0, "search: {$search}");
    }
});

test('previewAsStudent logs the manager in as the candidate\'s student, scoped to this Version and candidate', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');
    actingAs($manager);

    $studentUser = User::factory()->create();
    $student = Student::factory()->create(['user_id' => $studentUser->id]);
    $candidate = Candidate::factory()->create(['student_id' => $student->id, 'version_id' => $version->id]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('previewAsStudent', $candidate->id)
        ->assertRedirect(route('sfdi.events.candidate', $candidate));

    expect(auth()->id())->toBe($studentUser->id);
    expect(session('impersonator_id'))->toBe($manager->id);
    expect(session('impersonation_scope'))->toBe('event_manager_student_preview');
    expect(session('impersonation_version_id'))->toBe($version->id);
    expect(session('impersonation_candidate_id'))->toBe($candidate->id);
});

test('previewAsStudent rejects a candidate not on this Version', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');
    actingAs($manager);

    $candidate = Candidate::factory()->create();

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('previewAsStudent', $candidate->id)
        ->assertStatus(404);
});

test('transferStudents moves an invited-teacher-owned student to another invited teacher', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $fromTeacher = Teacher::factory()->create();
    $fromTeacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $fromTeacher);

    $toTeacher = Teacher::factory()->create();
    $toTeacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $toTeacher);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $fromTeacher->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $fromTeacher->id)
        ->set('toSchoolId', $school->id)
        ->set('toTeacherId', $toTeacher->id)
        ->set('selectedStudentIds', [$student->id])
        ->call('transferStudents')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    expect(StudentTeacher::where('student_id', $student->id)->where('teacher_id', $toTeacher->id)->exists())->toBeTrue();
});

test('transferStudents rejects a toTeacher who is not invited to this Version', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $fromTeacher = Teacher::factory()->create();
    $fromTeacher->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $fromTeacher);

    $toTeacher = Teacher::factory()->create();

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $fromTeacher->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $fromTeacher->id)
        ->set('toSchoolId', $school->id)
        ->set('toTeacherId', $toTeacher->id)
        ->set('selectedStudentIds', [$student->id])
        ->call('transferStudents')
        ->assertStatus(403);
});

function attachWebRegCurrentStudent(School $school, Teacher $teacher): Student
{
    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => $school->senior_year + 1]);
    StudentTeacher::create([
        'student_id' => $student->id,
        'teacher_id' => $teacher->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
    ]);

    return $student;
}

test('the From teacher list includes an uninvited teacher whose school link is inactive but who still has current students, labeled inactive', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $current = Teacher::factory()->create();
    $current->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $current);

    $former = Teacher::factory()->create();
    $former->schools()->attach($school->id, ['is_active' => false, 'verified_at' => now()]);
    attachWebRegCurrentStudent($school, $former);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->assertViewHas('fromTeacherOptions', fn ($teachers) => $teachers->pluck('id')->sort()->values()->all() === collect([$current->id, $former->id])->sort()->values()->all())
        ->assertViewHas('inactiveFromTeacherIds', [$former->id])
        ->assertSee($former->user->name.' (inactive)');
});

test('the From teacher list excludes an inactive teacher with no current students', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $current = Teacher::factory()->create();
    $current->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $current);

    $former = Teacher::factory()->create();
    $former->schools()->attach($school->id, ['is_active' => false, 'verified_at' => null]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->assertViewHas('fromTeacherOptions', fn ($teachers) => $teachers->pluck('id')->all() === [$current->id]);
});

test('the From teacher list excludes an active, verified teacher who simply was not invited', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $invited = Teacher::factory()->create();
    $invited->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $invited);

    $uninvited = Teacher::factory()->create();
    $uninvited->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    attachWebRegCurrentStudent($school, $uninvited);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->assertViewHas('fromTeacherOptions', fn ($teachers) => $teachers->pluck('id')->all() === [$invited->id]);
});

test('the From school list keeps a school whose only invited teacher has gone inactive there, but the To list does not', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $oldSchool = School::factory()->create();
    $newSchool = School::factory()->create();

    $teacher = Teacher::factory()->create();
    $teacher->schools()->attach($oldSchool->id, ['is_active' => false, 'verified_at' => null]);
    $teacher->schools()->attach($newSchool->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->assertViewHas('fromSchoolOptions', fn ($schools) => $schools->contains('id', $oldSchool->id) && $schools->contains('id', $newSchool->id))
        ->assertViewHas('schoolOptions', fn ($schools) => ! $schools->contains('id', $oldSchool->id) && $schools->contains('id', $newSchool->id));
});

test('transferStudents moves an orphaned student from an inactive, uninvited teacher to an invited teacher', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $former = Teacher::factory()->create();
    $former->schools()->attach($school->id, ['is_active' => false, 'verified_at' => null]);
    $student = attachWebRegCurrentStudent($school, $former);

    $current = Teacher::factory()->create();
    $current->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $current);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $former->id)
        ->set('toSchoolId', $school->id)
        ->set('toTeacherId', $current->id)
        ->set('selectedStudentIds', [$student->id])
        ->call('transferStudents')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show');

    expect(StudentTeacher::where('student_id', $student->id)->where('teacher_id', $current->id)->where('is_active', true)->exists())->toBeTrue()
        ->and(StudentTeacher::where('student_id', $student->id)->where('teacher_id', $former->id)->exists())->toBeFalse();
});

test('transferStudents rejects an active, uninvited From teacher even if submitted directly', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();

    $uninvited = Teacher::factory()->create();
    $uninvited->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    $student = attachWebRegCurrentStudent($school, $uninvited);

    $current = Teacher::factory()->create();
    $current->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $current);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $uninvited->id)
        ->set('toSchoolId', $school->id)
        ->set('toTeacherId', $current->id)
        ->set('selectedStudentIds', [$student->id])
        ->call('transferStudents')
        ->assertStatus(403);
});

test('transferStudents rejects an invited To teacher who is not active at the chosen To school', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $school = School::factory()->create();
    $otherSchool = School::factory()->create();

    $from = Teacher::factory()->create();
    $from->schools()->attach($school->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $from);
    $student = attachWebRegCurrentStudent($school, $from);

    $to = Teacher::factory()->create();
    $to->schools()->attach($otherSchool->id, ['is_active' => true, 'verified_at' => now()]);
    inviteWebRegTeacher($version, $to);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->set('fromSchoolId', $school->id)
        ->set('fromTeacherId', $from->id)
        ->set('toSchoolId', $school->id)
        ->set('toTeacherId', $to->id)
        ->set('selectedStudentIds', [$student->id])
        ->call('transferStudents')
        ->assertStatus(403);
});

// Impersonation gate: an Event any teacher can create must be approved by the
// Founder before its managers can log in as other users.

test('impersonate refuses when the Founder has not approved the Event', function () {
    $version = makeWebRegVersion(impersonationApproved: false);
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Event Manager');

    $teacherUser = User::factory()->create();
    $teacher = Teacher::factory()->create(['user_id' => $teacherUser->id, 'onboarding_completed_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('impersonate', $teacherUser->id)
        ->assertNoRedirect();

    expect(auth()->id())->toBe($manager->id)
        ->and(session()->has('impersonator_id'))->toBeFalse();
});

test('previewAsStudent refuses when the Founder has not approved the Event', function () {
    $version = makeWebRegVersion(impersonationApproved: false);
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Event Manager');

    $student = Student::factory()->create();
    $candidate = Candidate::factory()->create(['student_id' => $student->id, 'version_id' => $version->id]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('previewAsStudent', $candidate->id)
        ->assertNoRedirect();

    expect(auth()->id())->toBe($manager->id)
        ->and(session()->has('impersonator_id'))->toBeFalse();
});

test('impersonate refuses to nest inside an existing impersonation session', function () {
    $version = makeWebRegVersion();
    $manager = User::factory()->create();
    grantVersionRole($manager, $version, 'Web Registration Manager');

    $teacherUser = User::factory()->create();
    $teacher = Teacher::factory()->create(['user_id' => $teacherUser->id, 'onboarding_completed_at' => now()]);
    inviteWebRegTeacher($version, $teacher);

    $originalImpersonator = User::factory()->create();
    session(['impersonator_id' => $originalImpersonator->id]);

    Livewire::actingAs($manager)
        ->test(WebRegistration::class, ['version' => $version])
        ->call('impersonate', $teacherUser->id)
        ->assertNoRedirect();

    expect(auth()->id())->toBe($manager->id)
        ->and(session('impersonator_id'))->toBe($originalImpersonator->id);
});
