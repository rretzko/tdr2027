<?php

declare(strict_types=1);

use App\Enums\TeacherRole;
use App\Livewire\Founder\TeacherVerification;
use App\Mail\FounderAlertMail;
use App\Mail\ReplacedTeacherNoticeMail;
use App\Models\Pivots\SchoolTeacher;
use App\Models\Pivots\StudentTeacher;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Support\ClassOfCalculator;
use App\Support\ReplacementTransferNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

use function Pest\Laravel\artisan;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travel;

uses(RefreshDatabase::class);

beforeEach(fn () => Mail::fake());

/**
 * A school where Pat (the replaced teacher) has one current student, and a
 * new teacher's verified link naming Pat — so the notice has gone out.
 *
 * @return array{school: School, replaced: Teacher, newLink: SchoolTeacher, student: Student}
 */
function affiliationReplacementScenario(): array
{
    $school = School::factory()->create();
    $replaced = Teacher::factory()->create(['user_id' => User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Former'])->id]);
    SchoolTeacher::create(['school_id' => $school->id, 'teacher_id' => $replaced->id, 'role' => TeacherRole::Primary->value, 'is_active' => true]);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => ClassOfCalculator::classOfFromGrade(11, $school->senior_year)]);
    StudentTeacher::create([
        'student_id' => $student->id, 'teacher_id' => $replaced->id, 'school_id' => $school->id,
        'subject' => 'chorus', 'role' => TeacherRole::Primary->value, 'is_active' => true,
    ]);

    $newLink = SchoolTeacher::create([
        'school_id' => $school->id,
        'teacher_id' => Teacher::factory()->create()->id,
        'role' => TeacherRole::Primary->value,
        'is_active' => true,
        'school_email' => 'new@school.edu',
        'replaced_teacher_id' => $replaced->id,
        'verified_at' => now(),
    ]);

    return ['school' => $school, 'replaced' => $replaced, 'newLink' => $newLink->refresh(), 'student' => $student];
}

function affiliationObjectionUrl(SchoolTeacher $link, Teacher $teacher): string
{
    return URL::temporarySignedRoute('school-replacement.objection', now()->addDays(30), ['schoolTeacher' => $link->id, 'teacher' => $teacher->id]);
}

test('opening the "I still teach here" link changes nothing (mail scanners prefetch links)', function () {
    ['replaced' => $replaced, 'newLink' => $newLink] = affiliationReplacementScenario();

    get(affiliationObjectionUrl($newLink, $replaced))->assertOk()->assertSee('Do you still teach at');

    expect($newLink->refresh()->replacement_objected_at)->toBeNull();
    Mail::assertNotSent(FounderAlertMail::class);
});

test('submitting the objection holds the transfer and alerts the Founder', function () {
    ['replaced' => $replaced, 'newLink' => $newLink, 'student' => $student] = affiliationReplacementScenario();
    $url = affiliationObjectionUrl($newLink, $replaced);

    get($url);
    post($url, ['_token' => csrf_token()])->assertOk()->assertSee('will stay with you');

    expect($newLink->refresh()->replacement_objected_at)->not->toBeNull();
    Mail::assertSent(FounderAlertMail::class, fn (FounderAlertMail $mail): bool => $mail->hasTo(config('billing.founder_email')));

    travel(ReplacementTransferNotice::WAITING_DAYS + 1)->days();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();

    expect((int) StudentTeacher::where('student_id', $student->id)->value('teacher_id'))->toBe($replaced->id);
});

test('the objection link is refused once the new teacher names someone else', function () {
    ['school' => $school, 'replaced' => $replaced, 'newLink' => $newLink] = affiliationReplacementScenario();
    $url = affiliationObjectionUrl($newLink, $replaced);

    $other = Teacher::factory()->create();
    SchoolTeacher::create(['school_id' => $school->id, 'teacher_id' => $other->id, 'role' => TeacherRole::Primary->value, 'is_active' => false]);
    $newLink->update(['replaced_teacher_id' => $other->id]);

    get($url)->assertNotFound();
});

test('the objection link is refused for a teacher it was not sent to, and unsigned', function () {
    ['newLink' => $newLink] = affiliationReplacementScenario();

    get(affiliationObjectionUrl($newLink, Teacher::factory()->create()))->assertNotFound();
    get(route('school-replacement.objection', ['schoolTeacher' => $newLink->id, 'teacher' => $newLink->replaced_teacher_id]))->assertForbidden();
});

test('the Founder can move a held transfer\'s students', function () {
    ['replaced' => $replaced, 'newLink' => $newLink, 'student' => $student] = affiliationReplacementScenario();
    ReplacementTransferNotice::object($newLink);

    Livewire::actingAs(makeFounder())
        ->test(TeacherVerification::class)
        ->assertSee('Held transfers')
        ->call('completeHeldTransfer', $newLink->id)
        ->assertDontSee('Held transfers');

    expect((int) StudentTeacher::where('student_id', $student->id)->value('teacher_id'))->toBe($newLink->teacher_id);
});

test('the Founder can cancel a held replacement so nobody moves', function () {
    ['replaced' => $replaced, 'newLink' => $newLink, 'student' => $student] = affiliationReplacementScenario();
    ReplacementTransferNotice::object($newLink);

    Livewire::actingAs(makeFounder())
        ->test(TeacherVerification::class)
        ->call('cancelReplacement', $newLink->id)
        ->assertDontSee('Held transfers');

    $newLink->refresh();
    expect($newLink->replaced_teacher_id)->toBeNull()
        ->and($newLink->is_active)->toBeTrue()
        ->and($newLink->verified_at)->not->toBeNull();

    travel(ReplacementTransferNotice::WAITING_DAYS + 1)->days();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();
    expect((int) StudentTeacher::where('student_id', $student->id)->value('teacher_id'))->toBe($replaced->id);
});

test('the Founder approving a link awaiting approval verifies it and its domain then vouches for colleagues', function () {
    $school = School::factory()->create();
    $link = SchoolTeacher::create([
        'school_id' => $school->id, 'teacher_id' => Teacher::factory()->create()->id, 'role' => TeacherRole::Primary->value,
        'is_active' => true, 'school_email' => 'first@district.org', 'school_email_confirmed_at' => now(),
    ]);
    expect($link->isAwaitingApproval())->toBeTrue();

    Livewire::actingAs(makeFounder())
        ->test(TeacherVerification::class)
        ->assertSee('Awaiting approval')
        ->assertSee('Approve')
        ->call('verifyTeacher', $link->id);

    $link->refresh();
    expect($link->verified_at)->not->toBeNull()
        ->and($link->approved_school_email)->toBe('first@district.org');

    $colleague = Teacher::factory()->create();
    expect(SchoolTeacher::trustsSchoolEmail($school->id, $colleague->id, 'second@DISTRICT.org', null, $colleague->user))->toBeTrue()
        ->and(SchoolTeacher::trustsSchoolEmail($school->id, $colleague->id, 'second@elsewhere.org', null, $colleague->user))->toBeFalse();
});

test('revoking a verification stops the address vouching for itself', function () {
    $link = SchoolTeacher::create([
        'school_id' => School::factory()->create()->id, 'teacher_id' => Teacher::factory()->create()->id, 'role' => TeacherRole::Primary->value,
        'is_active' => true, 'school_email' => 'me@district.org', 'verified_at' => now(),
    ]);
    expect($link->refresh()->approved_school_email)->toBe('me@district.org');

    Livewire::actingAs(makeFounder())->test(TeacherVerification::class)->call('revokeTeacherVerification', $link->id);

    $link->refresh();
    expect($link->approved_school_email)->toBeNull()
        ->and($link->schoolEmailIsTrusted())->toBeFalse();
});

test('a studio auto-trusts its owner\'s account email only while nobody else is approved there', function () {
    $studio = School::factory()->create(['type' => 'studio']);
    // Fixed personal-provider addresses, as studio owners typically use: the
    // factory's random example.com/.org/.net emails sometimes share a domain,
    // and a shared non-personal domain rightly counts as trusted.
    $owner = Teacher::factory()->create(['user_id' => User::factory()->create(['email' => 'studio.owner@gmail.com'])->id]);

    expect(SchoolTeacher::trustsSchoolEmail($studio->id, $owner->id, $owner->user->email, null, $owner->user))->toBeTrue();

    SchoolTeacher::create([
        'school_id' => $studio->id, 'teacher_id' => $owner->id, 'role' => TeacherRole::Primary->value,
        'is_active' => true, 'school_email' => $owner->user->email, 'verified_at' => now(),
    ]);

    $claimant = Teacher::factory()->create(['user_id' => User::factory()->create(['email' => 'claimant@gmail.com'])->id]);
    expect(SchoolTeacher::trustsSchoolEmail($studio->id, $claimant->id, $claimant->user->email, null, $claimant->user))->toBeFalse();
});

test('the command notifies a verified picked replacement that predates the notice flow, then moves after the wait', function () {
    ['replaced' => $replaced, 'newLink' => $newLink, 'student' => $student] = affiliationReplacementScenario();
    // As if verified before this release: no notice ever sent.
    DB::table('school_teacher')->where('id', $newLink->id)->update(['replacement_notified_at' => null]);
    Mail::fake();

    artisan('teachers:complete-replacement-transfers')->assertSuccessful();
    Mail::assertSent(ReplacedTeacherNoticeMail::class, fn (ReplacedTeacherNoticeMail $mail): bool => $mail->hasTo($replaced->user->email));
    expect((int) StudentTeacher::where('student_id', $student->id)->value('teacher_id'))->toBe($replaced->id);

    travel(ReplacementTransferNotice::WAITING_DAYS)->days();
    travel(1)->minutes();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();
    expect((int) StudentTeacher::where('student_id', $student->id)->value('teacher_id'))->toBe($newLink->teacher_id);
});
