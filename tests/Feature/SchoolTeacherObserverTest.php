<?php

declare(strict_types=1);

use App\Enums\TeacherRole;
use App\Mail\FounderAlertMail;
use App\Mail\ReplacedTeacherNoticeMail;
use App\Models\CoTeacherGrant;
use App\Models\Pivots\SchoolTeacher;
use App\Models\Pivots\StudentTeacher;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Support\ClassOfCalculator;
use App\Support\ReplacementTransferNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\artisan;
use function Pest\Laravel\travel;

uses(RefreshDatabase::class);

/**
 * A replaced teacher at $school with one current student, plus the new
 * teacher's (unverified) replacement link naming them.
 *
 * @return array{replaced: Teacher, newLink: SchoolTeacher, student: Student}
 */
function replacementScenarioForObserver(School $school, array $newLinkAttributes = []): array
{
    $replaced = Teacher::factory()->create(['user_id' => User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Former'])->id]);
    SchoolTeacher::create(['school_id' => $school->id, 'teacher_id' => $replaced->id, 'role' => TeacherRole::Primary->value, 'is_active' => false]);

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
        ...$newLinkAttributes,
    ]);

    return ['replaced' => $replaced, 'newLink' => $newLink, 'student' => $student];
}

function makeCoTeacherGrant(School $school, Teacher $granting, Teacher $coTeacher): CoTeacherGrant
{
    return CoTeacherGrant::create([
        'school_id' => $school->id,
        'granting_teacher_id' => $granting->id,
        'co_teacher_id' => $coTeacher->id,
        'granted_by_user_id' => User::factory()->create()->id,
    ]);
}

test('deactivating the granting teacher\'s school link deletes their outgoing grants at that school', function () {
    $school = School::factory()->create();
    $granting = Teacher::factory()->create();
    $coTeacher = Teacher::factory()->create();

    $pivot = SchoolTeacher::factory()->create([
        'school_id' => $school->id,
        'teacher_id' => $granting->id,
        'is_active' => true,
        'verified_at' => now(),
    ]);

    $grant = makeCoTeacherGrant($school, $granting, $coTeacher);

    $pivot->update(['is_active' => false]);

    expect(CoTeacherGrant::find($grant->id))->toBeNull();
});

test('deactivating the recipient co-teacher\'s school link deletes their incoming grants at that school', function () {
    $school = School::factory()->create();
    $granting = Teacher::factory()->create();
    $coTeacher = Teacher::factory()->create();

    $pivot = SchoolTeacher::factory()->create([
        'school_id' => $school->id,
        'teacher_id' => $coTeacher->id,
        'is_active' => true,
        'verified_at' => now(),
    ]);

    $grant = makeCoTeacherGrant($school, $granting, $coTeacher);

    $pivot->update(['is_active' => false]);

    expect(CoTeacherGrant::find($grant->id))->toBeNull();
});

test('unverifying a school link (verified_at cleared) also revokes grants at that school', function () {
    $school = School::factory()->create();
    $granting = Teacher::factory()->create();
    $coTeacher = Teacher::factory()->create();

    $pivot = SchoolTeacher::factory()->create([
        'school_id' => $school->id,
        'teacher_id' => $granting->id,
        'is_active' => true,
        'verified_at' => now(),
    ]);

    $grant = makeCoTeacherGrant($school, $granting, $coTeacher);

    $pivot->update(['verified_at' => null]);

    expect(CoTeacherGrant::find($grant->id))->toBeNull();
});

test('deactivating a school link at an unrelated school does not touch a grant elsewhere', function () {
    $grantSchool = School::factory()->create();
    $otherSchool = School::factory()->create();
    $granting = Teacher::factory()->create();
    $coTeacher = Teacher::factory()->create();

    $otherPivot = SchoolTeacher::factory()->create([
        'school_id' => $otherSchool->id,
        'teacher_id' => $granting->id,
        'is_active' => true,
        'verified_at' => now(),
    ]);

    $grant = makeCoTeacherGrant($grantSchool, $granting, $coTeacher);

    $otherPivot->update(['is_active' => false]);

    expect(CoTeacherGrant::find($grant->id))->not->toBeNull();
});

test('re-activating a school link does not auto-restore a previously revoked grant', function () {
    $school = School::factory()->create();
    $granting = Teacher::factory()->create();
    $coTeacher = Teacher::factory()->create();

    $pivot = SchoolTeacher::factory()->create([
        'school_id' => $school->id,
        'teacher_id' => $granting->id,
        'is_active' => true,
        'verified_at' => now(),
    ]);

    $grant = makeCoTeacherGrant($school, $granting, $coTeacher);

    $pivot->update(['is_active' => false]);
    $pivot->update(['is_active' => true]);

    expect(CoTeacherGrant::find($grant->id))->toBeNull();
});

test('a save with no is_active/verified_at change leaves grants untouched', function () {
    $school = School::factory()->create();
    $granting = Teacher::factory()->create();
    $coTeacher = Teacher::factory()->create();

    $pivot = SchoolTeacher::factory()->create([
        'school_id' => $school->id,
        'teacher_id' => $granting->id,
        'is_active' => true,
        'verified_at' => now(),
    ]);

    $grant = makeCoTeacherGrant($school, $granting, $coTeacher);

    $pivot->update(['school_email' => 'someone@example.com']);

    expect(CoTeacherGrant::find($grant->id))->not->toBeNull();
});

test('verifying an inactive school link reactivates it', function () {
    $pivot = SchoolTeacher::factory()->create([
        'school_email' => 'teacher@school.edu',
        'is_active' => false,
        'verified_at' => null,
    ]);

    $pivot->update(['verified_at' => now()]);

    expect($pivot->refresh()->is_active)->toBeTrue();
});

test('clearing verification on an active link does not reactivate anything or flip is_active', function () {
    $pivot = SchoolTeacher::factory()->create([
        'is_active' => true,
        'verified_at' => now(),
    ]);

    $pivot->update(['verified_at' => null, 'is_active' => false]);

    expect($pivot->refresh()->is_active)->toBeFalse();
});

test('updating an already-verified inactive link without touching verified_at leaves it inactive', function () {
    $pivot = SchoolTeacher::factory()->create([
        'is_active' => false,
        'verified_at' => now(),
    ]);

    $pivot->update(['role' => $pivot->role]);
    $pivot->update(['replacing_teacher_name' => 'Someone']);

    expect($pivot->refresh()->is_active)->toBeFalse();
});

function ownerOfObserverStudent(Student $student): int
{
    return (int) StudentTeacher::where('student_id', $student->id)->value('teacher_id');
}

test('verifying a replacement link emails the replaced teacher and moves nobody yet', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['replaced' => $replaced, 'newLink' => $newLink, 'student' => $student] = replacementScenarioForObserver($school);

    // The path the email link, Founder approve, AddTeacher and Director Upload all share.
    $newLink->update(['verified_at' => now()]);

    Mail::assertSent(ReplacedTeacherNoticeMail::class, fn (ReplacedTeacherNoticeMail $mail): bool => $mail->hasTo($replaced->user->email)
        && $mail->transferDate->format('Y-m-d') === now()->addDays(ReplacementTransferNotice::WAITING_DAYS)->format('Y-m-d'));
    expect(ownerOfObserverStudent($student))->toBe($replaced->id)
        ->and($newLink->refresh()->replacement_notified_at)->not->toBeNull()
        ->and($newLink->replacement_transferred_at)->toBeNull();
});

test('creating an already-verified replacement link sends the notice', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['replaced' => $replaced, 'student' => $student] = replacementScenarioForObserver($school, ['verified_at' => now()]);

    Mail::assertSent(ReplacedTeacherNoticeMail::class, 1);
    expect(ownerOfObserverStudent($student))->toBe($replaced->id);
});

test('an unverified replacement link sends no notice and moves nobody', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['replaced' => $replaced, 'newLink' => $newLink, 'student' => $student] = replacementScenarioForObserver($school);

    $newLink->update(['role' => TeacherRole::Coteacher->value]);

    Mail::assertNotSent(ReplacedTeacherNoticeMail::class);
    expect(ownerOfObserverStudent($student))->toBe($replaced->id)
        ->and($newLink->refresh()->replacement_notified_at)->toBeNull();
});

test('the students move once the waiting period passes with no objection', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['newLink' => $newLink, 'student' => $student, 'replaced' => $replaced] = replacementScenarioForObserver($school, ['verified_at' => now()]);

    travel(ReplacementTransferNotice::WAITING_DAYS - 1)->days();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();
    expect(ownerOfObserverStudent($student))->toBe($replaced->id);

    travel(1)->days();
    travel(1)->minutes();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();

    expect(ownerOfObserverStudent($student))->toBe($newLink->teacher_id)
        ->and($newLink->refresh()->replacement_transferred_at)->not->toBeNull();
});

test('an objection holds the transfer past the waiting period', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['newLink' => $newLink, 'student' => $student, 'replaced' => $replaced] = replacementScenarioForObserver($school, ['verified_at' => now()]);

    ReplacementTransferNotice::object($newLink->refresh());
    Mail::assertSent(FounderAlertMail::class);

    travel(ReplacementTransferNotice::WAITING_DAYS + 1)->days();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();

    expect(ownerOfObserverStudent($student))->toBe($replaced->id)
        ->and(ReplacementTransferNotice::isHeld($newLink->refresh()))->toBeTrue();
});

test('re-verifying after the annual reset does not send a second notice or re-run a completed transfer', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['replaced' => $replaced, 'newLink' => $newLink] = replacementScenarioForObserver($school, ['verified_at' => now()]);
    travel(ReplacementTransferNotice::WAITING_DAYS + 1)->days();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();

    // The replaced teacher later gains a student here (e.g. they came back).
    $later = Student::factory()->create();
    $school->students()->attach($later->id, ['is_active' => true, 'class_of' => ClassOfCalculator::classOfFromGrade(10, $school->senior_year)]);
    StudentTeacher::create([
        'student_id' => $later->id, 'teacher_id' => $replaced->id, 'school_id' => $school->id,
        'subject' => 'chorus', 'role' => TeacherRole::Primary->value, 'is_active' => true,
    ]);

    $newLink->refresh()->update(['verified_at' => null, 'is_active' => false]);
    $newLink->update(['verified_at' => now()]);
    travel(ReplacementTransferNotice::WAITING_DAYS + 1)->days();
    artisan('teachers:complete-replacement-transfers')->assertSuccessful();

    Mail::assertSent(ReplacedTeacherNoticeMail::class, 1);
    expect(ownerOfObserverStudent($later))->toBe($replaced->id);
});

test('picking a different replaced teacher on a verified link notifies that teacher instead', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['newLink' => $newLink] = replacementScenarioForObserver($school, ['verified_at' => now()]);

    $other = Teacher::factory()->create();
    SchoolTeacher::create(['school_id' => $school->id, 'teacher_id' => $other->id, 'role' => TeacherRole::Primary->value, 'is_active' => false]);

    $newLink->refresh()->update(['replaced_teacher_id' => $other->id]);

    Mail::assertSent(ReplacedTeacherNoticeMail::class, fn (ReplacedTeacherNoticeMail $mail): bool => $mail->hasTo($other->user->email));
    Mail::assertSent(ReplacedTeacherNoticeMail::class, 2);
});

test('verifying an inactive replacement link reactivates it and sends the notice', function () {
    Mail::fake();
    $school = School::factory()->create();
    ['newLink' => $newLink] = replacementScenarioForObserver($school, ['is_active' => false]);

    // updating() reactivates on verification, so the notice sees an active link.
    $newLink->update(['verified_at' => now()]);

    expect($newLink->refresh()->is_active)->toBeTrue();
    Mail::assertSent(ReplacedTeacherNoticeMail::class, 1);
});
