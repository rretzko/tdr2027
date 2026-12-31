<?php

declare(strict_types=1);

use App\Livewire\Schools\Index;
use App\Mail\FounderAlertMail;
use App\Mail\ReplacedTeacherNoticeMail;
use App\Mail\SchoolEmailVerificationMail;
use App\Models\CoTeacherGrant;
use App\Models\County;
use App\Models\Geostate;
use App\Models\Pivots\SchoolTeacher;
use App\Models\Pivots\SchoolTeacherSubject;
use App\Models\Pivots\StudentTeacher;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Support\ClassOfCalculator;
use App\Support\ReplacementTransferNotice;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

uses(RefreshDatabase::class);

function makeOnboardedTeacherUser(): User
{
    $user = User::factory()->create();
    Teacher::factory()->create(['user_id' => $user->id, 'onboarding_completed_at' => now()]);

    return $user;
}

/**
 * Another teacher at $school whose address the Founder (or the old rules)
 * approved — its domain then vouches for new teachers on the same domain.
 */
function seedApprovedSchoolDomain(School $school, string $emailOnDomain): void
{
    $domain = Str::afterLast($emailOnDomain, '@');

    SchoolTeacher::create([
        'school_id' => $school->id,
        'teacher_id' => Teacher::factory()->create()->id,
        'role' => 'primary',
        'is_active' => true,
        'school_email' => "colleague@{$domain}",
        'verified_at' => now(),
    ]);
}

test('the schools index page lists schools in a table', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create(['name' => 'Zzyzx Unique Academy']);

    $user->teacher->schools()->attach($school);

    actingAs($user)->get(route('schools.index', ['search' => $school->name]))
        ->assertOk()
        ->assertSee($school->name);
});

test('the schools index only lists schools the teacher is attached to', function () {
    $user = makeOnboardedTeacherUser();
    $ownSchool = School::factory()->create(['name' => 'Lincoln High School']);
    $otherSchool = School::factory()->create(['name' => 'Roosevelt High School']);

    $user->teacher->schools()->attach($ownSchool);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Lincoln High School')
        ->assertDontSee('Roosevelt High School');
});

test('schools can be searched by name', function () {
    $user = makeOnboardedTeacherUser();
    $lincoln = School::factory()->create(['name' => 'Lincoln High School']);
    $roosevelt = School::factory()->create(['name' => 'Roosevelt High School']);

    $user->teacher->schools()->attach([$lincoln->id, $roosevelt->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->set('search', 'Lincoln')
        ->assertSee('Lincoln High School')
        ->assertDontSee('Roosevelt High School');
});

test('schools can be sorted by name', function () {
    $user = makeOnboardedTeacherUser();
    $roosevelt = School::factory()->create(['name' => 'Roosevelt High School']);
    $lincoln = School::factory()->create(['name' => 'Lincoln High School']);

    $user->teacher->schools()->attach([$roosevelt->id, $lincoln->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('sortBy', 'name')
        ->assertSet('sortColumn', 'name')
        ->assertSet('sortDirection', 'desc');
});

test('deactivate sets the school_teacher pivot is_active to false', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'school_email' => 'teacher@school.edu', 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('deactivate', $school->id);

    expect($user->teacher->schools()->find($school->id)->pivot->is_active)->toBeFalse();
});

test('activate sets the school_teacher pivot is_active to true', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => false, 'school_email' => 'teacher@school.edu', 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('activate', $school->id);

    expect($user->teacher->schools()->find($school->id)->pivot->is_active)->toBeTrue();
});

test('a school with no school_email shows a Pending status and hides the activate/deactivate toggle', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'school_email' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Pending')
        ->assertDontSee('Deactivate')
        ->assertDontSee('Activate');
});

test('a school with an unverified school_email shows a Pending status and hides the activate/deactivate toggle', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'school_email' => 'teacher@school.edu', 'verified_at' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Pending')
        ->assertDontSee('Deactivate')
        ->assertDontSee('Activate');
});

test('an active, verified school shows an Active status and a Deactivate action', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'school_email' => 'teacher@school.edu', 'verified_at' => now()]);

    // Not checking assertDontSee('Activate') here — "Deactivate" contains
    // "Activate" as a substring, so that assertion would be a false negative.
    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Active')
        ->assertSee('Deactivate');
});

test('an inactive, verified school shows an Inactive status and an Activate action', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => false, 'school_email' => 'teacher@school.edu', 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Inactive')
        ->assertSee('Activate')
        ->assertDontSee('Deactivate');
});

test('a school can be removed when no students are linked to the teacher there', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('remove', $school->id)
        ->assertHasNoErrors();

    expect($user->teacher->schools()->find($school->id))->toBeNull();
});

test('a school cannot be removed while a student is linked to the teacher there', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    $student = Student::factory()->create();

    $user->teacher->schools()->attach($school);

    StudentTeacher::factory()->create([
        'teacher_id' => $user->teacher->id,
        'student_id' => $student->id,
        'school_id' => $school->id,
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('remove', $school->id)
        ->assertHasErrors('remove');

    expect($user->teacher->schools()->find($school->id))->not->toBeNull();
});

test('a school can be removed when the teacher has subjects recorded there and no students are linked', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school);
    $pivot = SchoolTeacher::where('teacher_id', $user->teacher->id)->where('school_id', $school->id)->first();

    SchoolTeacherSubject::factory()->create(['school_teacher_id' => $pivot->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('remove', $school->id)
        ->assertHasNoErrors();

    expect($user->teacher->schools()->find($school->id))->toBeNull();
    expect(SchoolTeacherSubject::where('school_teacher_id', $pivot->id)->exists())->toBeFalse();
});

test('add resets the form to a blank state and defaults role and type', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'coteacher']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->call('add')
        ->assertSet('editingSchoolId', null)
        ->assertSet('isAdding', true)
        ->assertSet('edit_name', '')
        ->assertSet('edit_role', 'primary')
        ->assertSet('edit_type', 'school')
        ->assertSet('edit_is_replacing_teacher', false)
        ->assertSet('edit_school_email', '');
});

test('saveAdd creates a school and links the teacher with the chosen role', function () {
    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Brand New School')
        ->set('edit_type', 'studio')
        ->set('edit_city', 'Newville')
        ->set('edit_zip_code', '54321')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_role', 'coteacher')
        ->set('edit_school_email', 'teacher@newville.edu')
        ->call('saveAdd')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: ['text' => 'Brand New School added successfully.']);

    $school = School::where('name', 'Brand New School')->firstOrFail();
    expect($school->city)->toBe('Newville');
    expect($school->county_id)->toBe($county->id);
    expect($school->getRawOriginal('type'))->toBe('studio');

    $pivot = $user->teacher->schools()->find($school->id)->pivot;
    expect($pivot->getRawOriginal('role'))->toBe('coteacher');
    expect($pivot->is_active)->toBeTrue();
});

test('saveAdd rejects a school name already used at the same zip code', function () {
    $user = makeOnboardedTeacherUser();
    School::factory()->create(['name' => 'Taken Name', 'zip_code' => '12345']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Taken Name')
        ->set('edit_zip_code', '12345')
        ->call('saveAdd')
        ->assertHasErrors('edit_name');
});

test('saveAdd sends a verification email when school_email is provided', function () {
    Mail::fake();

    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Mailed School')
        ->set('edit_city', 'Somewhere')
        ->set('edit_zip_code', '11111')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_school_email', 'teacher@newschool.edu')
        ->call('saveAdd')
        ->assertHasNoErrors();

    Mail::assertSent(SchoolEmailVerificationMail::class, fn ($mail) => $mail->hasTo('teacher@newschool.edu'));

    $school = School::where('name', 'Mailed School')->firstOrFail();
    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->school_email)->toBe('teacher@newschool.edu');
    expect($pivot->verified_at)->toBeNull();
});

test('the Add-school form shows an existing school with a matching name in the same area', function () {
    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);
    School::factory()->create([
        'name' => 'Lincoln High School',
        'geostate_id' => $geostate->id,
        'county_id' => $county->id,
        'zip_code' => '08901',
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Lincoln High School')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_zip_code', '99999')
        ->assertSee('This looks like it may already exist')
        ->assertSee('This is my school');
});

test('saveAdd blocks creating a duplicate-looking school until confirmed', function () {
    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);
    School::factory()->create([
        'name' => 'Lincoln High School',
        'geostate_id' => $geostate->id,
        'county_id' => $county->id,
        'zip_code' => '08901',
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Lincoln High School')
        ->set('edit_city', 'Lincoln')
        ->set('edit_zip_code', '99999')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_school_email', 'teacher@lincoln.edu')
        ->call('saveAdd')
        ->assertHasErrors('edit_name');

    expect(School::where('zip_code', '99999')->exists())->toBeFalse();
});

test('saveAdd creates the school anyway once the teacher confirms past the duplicate suggestion', function () {
    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);
    School::factory()->create([
        'name' => 'Lincoln High School',
        'geostate_id' => $geostate->id,
        'county_id' => $county->id,
        'zip_code' => '08901',
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Lincoln High School')
        ->set('edit_city', 'Lincoln')
        ->set('edit_zip_code', '99999')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_school_email', 'teacher@lincoln.edu')
        ->set('confirmedNewSchool', true)
        ->call('saveAdd')
        ->assertHasNoErrors();

    expect(School::where('zip_code', '99999')->exists())->toBeTrue();
});

test('linkExistingSchool links the teacher to the suggested school instead of creating a new one', function () {
    $user = makeOnboardedTeacherUser();
    $existing = School::factory()->create(['name' => 'Lincoln High School']);
    $schoolCountBefore = School::count();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_role', 'coteacher')
        ->set('edit_school_email', 'teacher@lincoln.edu')
        ->call('linkExistingSchool', $existing->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: ['text' => 'You\'re now linked to Lincoln High School.']);

    $pivot = $user->teacher->schools()->find($existing->id)->pivot;
    expect($pivot->getRawOriginal('role'))->toBe('coteacher');
    expect($pivot->is_active)->toBeTrue();
    expect(School::count())->toBe($schoolCountBefore);
});

test('linkExistingSchool requires a role', function () {
    $user = makeOnboardedTeacherUser();
    $existing = School::factory()->create();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_role', '')
        ->call('linkExistingSchool', $existing->id)
        ->assertHasErrors('edit_role');

    expect($user->teacher->schools()->find($existing->id))->toBeNull();
});

test('saveAdd requires a school_email', function () {
    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Brand New School')
        ->set('edit_city', 'Newville')
        ->set('edit_zip_code', '54321')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_school_email', '')
        ->call('saveAdd')
        ->assertHasErrors('edit_school_email');

    expect(School::where('name', 'Brand New School')->exists())->toBeFalse();
});

test('saveEdit requires a school_email', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => 'teacher@school.edu']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', '')
        ->call('saveEdit')
        ->assertHasErrors('edit_school_email');
});

test('clicking a suggested school only selects it — it does not save until Save is clicked', function () {
    $user = makeOnboardedTeacherUser();
    $existing = School::factory()->create(['name' => 'Lincoln High School']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Lincoln High School')
        ->call('selectSuggestedSchool', $existing->id)
        ->assertSet('linkingSchoolId', $existing->id)
        ->assertSee('Selected')
        ->assertNotDispatched('toast-show');

    expect($user->teacher->schools()->find($existing->id))->toBeNull();
});

test('saving after selecting a suggested school links to it instead of creating a new one', function () {
    $user = makeOnboardedTeacherUser();
    $existing = School::factory()->create(['name' => 'Lincoln High School']);
    $schoolCountBefore = School::count();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Lincoln High School')
        ->set('edit_role', 'coteacher')
        ->set('edit_school_email', 'teacher@lincoln.edu')
        ->call('selectSuggestedSchool', $existing->id)
        ->call('linkExistingSchool', $existing->id)
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: ['text' => 'You\'re now linked to Lincoln High School.']);

    $pivot = $user->teacher->schools()->find($existing->id)->pivot;
    expect($pivot->getRawOriginal('role'))->toBe('coteacher');
    expect(School::count())->toBe($schoolCountBefore);
});

test('saveAdd records no replacement for a brand-new school, since there is no one there to replace', function () {
    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Brand New School')
        ->set('edit_city', 'Newville')
        ->set('edit_zip_code', '54321')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_school_email', 'teacher@newville.edu')
        ->set('edit_is_replacing_teacher', true)
        ->set('edit_replacing_teacher_name', 'Some Former Teacher')
        ->call('saveAdd')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: ['text' => 'Brand New School added successfully.']);

    $pivot = SchoolTeacher::where('teacher_id', $user->teacher->id)->sole();
    expect($pivot->replacing_teacher_name)->toBeNull();
    expect($pivot->replaced_teacher_id)->toBeNull();
});

test('picking a replaced teacher on a trusted school email emails them and says when their students move', function () {
    Mail::fake();
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    $formerUser = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Former']);
    $former = Teacher::factory()->create(['user_id' => $formerUser->id]);
    $former->schools()->attach($school, ['role' => 'primary', 'is_active' => false]);
    seedApprovedSchoolDomain($school, $user->email);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => ClassOfCalculator::classOfFromGrade(11, $school->senior_year)]);
    StudentTeacher::create([
        'student_id' => $student->id, 'teacher_id' => $former->id, 'school_id' => $school->id,
        'subject' => 'chorus', 'role' => 'primary', 'is_active' => true,
    ]);

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'is_active' => true]);
    $date = now()->addDays(ReplacementTransferNotice::WAITING_DAYS)->format('F j, Y');

    // School email == the teacher's verified login email on a domain already
    // approved here → verified on save, which starts the notice.
    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', $user->email)
        ->set('edit_is_replacing_teacher', true)
        ->set('edit_replaced_teacher_id', (string) $former->id)
        ->call('saveEdit')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: [
            'text' => "{$school->name} updated successfully. We've let the teacher you replaced know. Their current students will move to you on {$date} unless they tell us they still teach there.",
        ]);

    Mail::assertSent(ReplacedTeacherNoticeMail::class, fn (ReplacedTeacherNoticeMail $mail): bool => $mail->hasTo($formerUser->email));
    expect(StudentTeacher::where('student_id', $student->id)->value('teacher_id'))->toBe($former->id);

    $pivot = SchoolTeacher::where('teacher_id', $user->teacher->id)->sole();
    expect($pivot->replaced_teacher_id)->toBe($former->id);
    expect($pivot->replacing_teacher_name)->toBe($formerUser->name);
});

test('selecting a suggested school disables the school fields and reveals the replacing-teacher question', function () {
    $user = makeOnboardedTeacherUser();
    $existing = School::factory()->create(['name' => 'Lincoln High School']);

    $component = Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Lincoln High School')
        ->call('selectSuggestedSchool', $existing->id)
        ->assertSee("I'm replacing a teacher who is no longer at this school");

    $nameInputTag = Str::match('/<input[^>]*wire:model\.live\.debounce\.300ms="edit_name"[^>]*>/', $component->html());
    expect($nameInputTag)->toContain('disabled');
});

test('edit populates the form with the school and pivot data', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create(['name' => 'Lincoln High School', 'city' => 'Lincoln']);

    $user->teacher->schools()->attach($school, [
        'role' => 'coteacher',
        'replacing_teacher_name' => 'Mr. Smith',
        'school_email' => 'teacher@lincoln.edu',
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->assertSet('edit_name', 'Lincoln High School')
        ->assertSet('edit_city', 'Lincoln')
        ->assertSet('edit_role', 'coteacher')
        ->assertSet('edit_is_replacing_teacher', true)
        ->assertSet('edit_replacing_teacher_name', 'Mr. Smith')
        ->assertSet('edit_school_email', 'teacher@lincoln.edu');
});

test('saveEdit updates both the school record and the school_teacher pivot', function () {
    $user = makeOnboardedTeacherUser();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);
    $school = School::factory()->create(['name' => 'Old Name', 'city' => 'Old City']);

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => 'teacher@oldname.edu']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_name', 'New Name')
        ->set('edit_city', 'New City')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_role', 'coteacher')
        ->call('saveEdit')
        ->assertHasNoErrors();

    $school->refresh();
    expect($school->name)->toBe('New Name');
    expect($school->city)->toBe('New City');
    expect($school->county_id)->toBe($county->id);

    $pivot = $user->teacher->schools()->find($school->id)->pivot;
    expect($pivot->getRawOriginal('role'))->toBe('coteacher');
});

test('saveEdit shows a personalized success toast', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create(['name' => 'Old Name']);

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => 'teacher@oldname.edu']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_name', 'New Name')
        ->call('saveEdit')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: ['text' => 'New Name updated successfully.']);
});

test('saveEdit requires picking the replaced teacher when replacing a teacher', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_is_replacing_teacher', true)
        ->set('edit_replacing_teacher_name', '')
        ->call('saveEdit')
        ->assertHasErrors('edit_replaced_teacher_id');
});

test('the replacing-teacher select lists other teachers at the school but not the current teacher', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    $otherUser = User::factory()->create(['first_name' => 'Alex', 'last_name' => 'Rivera']);
    $otherTeacher = Teacher::factory()->create(['user_id' => $otherUser->id]);

    $user->teacher->schools()->attach($school, ['role' => 'primary']);
    $otherTeacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_is_replacing_teacher', true)
        ->assertSee('Select a teacher...')
        ->assertSee($otherUser->name)
        ->assertDontSee($user->name);
});

test('the replacing-teacher question is hidden while adding a brand-new school', function () {
    $user = makeOnboardedTeacherUser();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->assertDontSee("I'm replacing a teacher who is no longer at this school");
});

test('the replacing-teacher question appears once an existing school is opened for editing', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->assertSee("I'm replacing a teacher who is no longer at this school");
});

test('picking a listed teacher to replace records their id and name', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    $otherUser = User::factory()->create(['first_name' => 'Alex', 'last_name' => 'Rivera']);
    $otherTeacher = Teacher::factory()->create(['user_id' => $otherUser->id]);

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => 'teacher@school.edu']);
    $otherTeacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_is_replacing_teacher', true)
        ->set('edit_replaced_teacher_id', (string) $otherTeacher->id)
        ->call('saveEdit')
        ->assertHasNoErrors();

    $pivot = $user->teacher->schools()->find($school->id)->pivot;
    expect($pivot->replacing_teacher_name)->toBe($otherUser->name);
    expect($pivot->replaced_teacher_id)->toBe($otherTeacher->id);
});

test('the replacing-teacher dropdown shows "No teachers found" and is disabled when the school has no other teachers', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary']);

    $component = Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_is_replacing_teacher', true)
        ->assertSee('No teachers found')
        ->assertDontSee('Select a teacher...');

    $selectTag = Str::match('/<select[^>]*wire:model\.live="edit_replaced_teacher_id"[^>]*>/', $component->html());
    expect($selectTag)->toContain('disabled');
});

test('a school with no school_email shows the missing-email message', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['school_email' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('No school email found');
});

test('a school with an unverified school_email shows a Pending badge', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['school_email' => 'teacher@school.edu', 'verified_at' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('teacher@school.edu')
        ->assertSee('Pending')
        ->assertDontSee('Verified');
});

test('a school with a verified school_email shows a Verified badge', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['school_email' => 'teacher@school.edu', 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Verified');
});

test('schoolEmailDomainWarning flags a commercial provider while typing', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', 'teacher@gmail.com')
        ->assertSee('personal email provider');
});

test('schoolEmailDomainWarning is silent for a non-commercial domain', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', 'teacher@theschool.edu')
        ->assertDontSee('personal email provider');
});

test('saveEdit rejects a commercial email domain for school_email', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', 'teacher@yahoo.com')
        ->call('saveEdit')
        ->assertHasErrors('edit_school_email');
});

test('saveEdit sends a verification email when school_email is newly added', function () {
    Mail::fake();

    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', 'teacher@theschool.edu')
        ->call('saveEdit')
        ->assertHasNoErrors();

    Mail::assertSent(SchoolEmailVerificationMail::class, fn ($mail) => $mail->hasTo('teacher@theschool.edu'));

    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->school_email)->toBe('teacher@theschool.edu');
    expect($pivot->verified_at)->toBeNull();
});

test('saveEdit does not send mail when school_email is unchanged', function () {
    Mail::fake();

    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => 'teacher@theschool.edu', 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_city', 'Somewhere Else')
        ->call('saveEdit')
        ->assertHasNoErrors();

    Mail::assertNothingSent();

    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->verified_at)->not->toBeNull();
});

test('saveEdit leaves an unchanged school_email as-is and sends no mail', function () {
    Mail::fake();

    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => 'teacher@school.edu', 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_city', 'Somewhere Else')
        ->call('saveEdit')
        ->assertHasNoErrors();

    Mail::assertNothingSent();

    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->verified_at)->not->toBeNull();
});

test('saveEdit auto-verifies school_email when it matches the teacher\'s own verified account email on a domain approved at the school', function () {
    Mail::fake();

    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    seedApprovedSchoolDomain($school, $user->email);

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', $user->email)
        ->call('saveEdit')
        ->assertHasNoErrors();

    Mail::assertNothingSent();

    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->school_email)->toBe($user->email);
    expect($pivot->verified_at)->not->toBeNull();
    expect($pivot->approved_school_email)->toBe($user->email);
});

test('saveEdit leaves a confirmed account email on a domain new to the school awaiting Founder approval', function () {
    Mail::fake();

    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', $user->email)
        ->call('saveEdit')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: [
            'text' => "{$school->name} updated successfully. Your school email is confirmed. TheDirectorsRoom.com will approve the link, usually within a day.",
        ])
        ->assertSee('Awaiting approval');

    Mail::assertNotSent(SchoolEmailVerificationMail::class);
    Mail::assertSent(FounderAlertMail::class, 1);

    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->verified_at)->toBeNull()
        ->and($pivot->school_email_confirmed_at)->not->toBeNull()
        ->and($pivot->isPending())->toBeTrue();
});

test('saveEdit does not auto-verify when it matches the account email but that email is unverified', function () {
    Mail::fake();

    $user = User::factory()->unverified()->create();
    Teacher::factory()->create(['user_id' => $user->id, 'onboarding_completed_at' => now()]);
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['role' => 'primary', 'school_email' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', $user->email)
        ->call('saveEdit')
        ->assertHasNoErrors();

    Mail::assertSent(SchoolEmailVerificationMail::class);

    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->verified_at)->toBeNull();
});

test('visiting a valid signed verification link marks the pivot verified when its domain is approved at the school', function () {
    Mail::fake();
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    seedApprovedSchoolDomain($school, 'x@theschool.edu');

    $user->teacher->schools()->attach($school, ['school_email' => 'teacher@theschool.edu']);
    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();

    $url = URL::temporarySignedRoute(
        'school-email.verify',
        now()->addDays(3),
        ['schoolTeacher' => $pivot->id, 'email' => 'teacher@theschool.edu'],
    );

    post($url)->assertOk()->assertSee('School email verified');

    expect($pivot->refresh()->verified_at)->not->toBeNull();
    Mail::assertNotSent(FounderAlertMail::class);
});

test('visiting the verification link for a domain new to the school confirms it but waits for the Founder', function () {
    Mail::fake();
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    // A colleague on a different domain proves nothing for this one.
    seedApprovedSchoolDomain($school, 'x@realdistrict.k12.nj.us');

    $user->teacher->schools()->attach($school, ['school_email' => 'teacher@mydomain.org', 'is_active' => true]);
    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();

    $url = URL::temporarySignedRoute(
        'school-email.verify',
        now()->addDays(3),
        ['schoolTeacher' => $pivot->id, 'email' => 'teacher@mydomain.org'],
    );

    post($url)->assertOk()->assertSee('School email confirmed')->assertSee('review and');

    $pivot->refresh();
    expect($pivot->verified_at)->toBeNull()
        ->and($pivot->school_email_confirmed_at)->not->toBeNull()
        ->and($pivot->isAwaitingApproval())->toBeTrue();
    Mail::assertSent(FounderAlertMail::class, fn (FounderAlertMail $mail): bool => $mail->hasTo(config('billing.founder_email')));

    // A second click doesn't alert again.
    post($url)->assertOk();
    Mail::assertSent(FounderAlertMail::class, 1);
});

test('a personal-provider domain never vouches for another teacher at the school', function () {
    $school = School::factory()->create();
    seedApprovedSchoolDomain($school, 'x@gmail.com');
    $teacher = Teacher::factory()->create();

    expect(SchoolTeacher::trustsSchoolEmail($school->id, $teacher->id, 'someone@gmail.com', null, $teacher->user))->toBeFalse();
});

test('visiting the verification link reactivates a link deactivated by the annual reset, without Founder approval', function () {
    Mail::fake();
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    // Approved before the reset: the same address re-verifies on its own.
    $user->teacher->schools()->attach($school, ['school_email' => 'teacher@theschool.edu', 'is_active' => false, 'approved_school_email' => 'teacher@theschool.edu']);
    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();

    $url = URL::temporarySignedRoute(
        'school-email.verify',
        now()->addDays(30),
        ['schoolTeacher' => $pivot->id, 'email' => 'teacher@theschool.edu'],
    );

    post($url)->assertOk();

    expect($pivot->refresh()->is_active)->toBeTrue()
        ->and($pivot->verified_at)->not->toBeNull();
    Mail::assertNotSent(FounderAlertMail::class);
});

test('visiting the verification link emails the identified replaced teacher and moves nobody yet', function () {
    Mail::fake();
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    $replacedUser = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Former']);
    $replacedTeacher = Teacher::factory()->create(['user_id' => $replacedUser->id]);

    SchoolTeacher::create([
        'school_id' => $school->id,
        'teacher_id' => $replacedTeacher->id,
        'role' => 'primary',
        'is_active' => true,
        'school_email' => 'pat@theschool.edu',
        'verified_at' => now(),
    ]);

    $user->teacher->schools()->attach($school, [
        'role' => 'primary',
        'school_email' => 'teacher@theschool.edu',
        'replacing_teacher_name' => $replacedUser->name,
    ]);
    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();

    $currentStudent = Student::factory()->create();
    $classOf = ClassOfCalculator::classOfFromGrade(11, $school->senior_year);
    $school->students()->attach($currentStudent->id, ['is_active' => true, 'class_of' => $classOf]);
    StudentTeacher::create([
        'student_id' => $currentStudent->id,
        'teacher_id' => $replacedTeacher->id,
        'school_id' => $school->id,
        'subject' => 'chorus',
        'role' => 'primary',
        'is_active' => true,
    ]);

    $url = URL::temporarySignedRoute(
        'school-email.verify',
        now()->addDays(3),
        ['schoolTeacher' => $pivot->id, 'email' => 'teacher@theschool.edu'],
    );

    post($url)
        ->assertOk()
        ->assertSee("We've let the teacher you replaced know", false)
        ->assertSee(now()->addDays(ReplacementTransferNotice::WAITING_DAYS)->format('F j, Y'));

    Mail::assertSent(ReplacedTeacherNoticeMail::class, fn (ReplacedTeacherNoticeMail $mail): bool => $mail->hasTo($replacedUser->email));

    $row = StudentTeacher::where('student_id', $currentStudent->id)->where('school_id', $school->id)->first();
    expect($row->teacher_id)->toBe($replacedTeacher->id);
});

test('a verification link for a stale email no longer matches and is rejected', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['school_email' => 'teacher@theschool.edu']);
    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();

    $url = URL::temporarySignedRoute(
        'school-email.verify',
        now()->addDays(3),
        ['schoolTeacher' => $pivot->id, 'email' => 'old-address@theschool.edu'],
    );

    get($url)->assertNotFound();

    expect($pivot->refresh()->verified_at)->toBeNull();
});

test('saveEdit rejects a school name already used at the same zip code', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create(['zip_code' => '12345']);
    School::factory()->create(['name' => 'Taken Name', 'zip_code' => '12345']);

    $user->teacher->schools()->attach($school);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_name', 'Taken Name')
        ->call('saveEdit')
        ->assertHasErrors('edit_name');
});

test('manageCoTeachers aborts with 403 for a school not active+verified for this teacher', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => false, 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('manageCoTeachers', $school->id)
        ->assertStatus(403);
});

test('manageCoTeachers opens the modal scoped to that school\'s grantable teachers and existing grants', function () {
    $user = makeOnboardedTeacherUser();
    $coTeacherUser = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);
    $coTeacherUser->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);

    // A grant at a different school must not appear here.
    $user->teacher->schools()->attach($otherSchool, ['is_active' => true, 'verified_at' => now()]);
    $elsewhereCoTeacherUser = makeOnboardedTeacherUser();
    $elsewhereCoTeacherUser->teacher->schools()->attach($otherSchool, ['is_active' => true, 'verified_at' => now()]);
    CoTeacherGrant::create([
        'school_id' => $otherSchool->id,
        'granting_teacher_id' => $user->teacher->id,
        'co_teacher_id' => $elsewhereCoTeacherUser->teacher->id,
        'granted_by_user_id' => $user->id,
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('manageCoTeachers', $school->id)
        ->assertSee('Co-Teachers at '.$school->name)
        ->assertSee($coTeacherUser->name)
        ->assertDontSee($elsewhereCoTeacherUser->name);
});

test('grantCoTeacher creates a grant to an active+verified teacher at the same school', function () {
    $user = makeOnboardedTeacherUser();
    $coTeacherUser = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);
    $coTeacherUser->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('manageCoTeachers', $school->id)
        ->set('newCoTeacherId', (string) $coTeacherUser->teacher->id)
        ->call('grantCoTeacher')
        ->assertHasNoErrors();

    expect(CoTeacherGrant::where('school_id', $school->id)
        ->where('granting_teacher_id', $user->teacher->id)
        ->where('co_teacher_id', $coTeacherUser->teacher->id)
        ->exists())->toBeTrue();
});

test('grantCoTeacher rejects a teacher who is not active+verified at that school', function () {
    $user = makeOnboardedTeacherUser();
    $notEligibleUser = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);
    // Not attached to $school at all.

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('manageCoTeachers', $school->id)
        ->set('newCoTeacherId', (string) $notEligibleUser->teacher->id)
        ->call('grantCoTeacher')
        ->assertHasErrors('newCoTeacherId');

    expect(CoTeacherGrant::where('school_id', $school->id)->exists())->toBeFalse();
});

test('grantCoTeacher rejects granting to self', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('manageCoTeachers', $school->id)
        ->set('newCoTeacherId', (string) $user->teacher->id)
        ->call('grantCoTeacher')
        ->assertHasErrors('newCoTeacherId');
});

test('revokeCoTeacherGrant deletes a grant this teacher made', function () {
    $user = makeOnboardedTeacherUser();
    $coTeacherUser = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $user->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);
    $coTeacherUser->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);

    $grant = CoTeacherGrant::create([
        'school_id' => $school->id,
        'granting_teacher_id' => $user->teacher->id,
        'co_teacher_id' => $coTeacherUser->teacher->id,
        'granted_by_user_id' => $user->id,
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('manageCoTeachers', $school->id)
        ->call('revokeCoTeacherGrant', $grant->id);

    expect(CoTeacherGrant::find($grant->id))->toBeNull();
});

test('revokeCoTeacherGrant cannot revoke a grant made by another teacher', function () {
    $granting = makeOnboardedTeacherUser();
    $coTeacherUser = makeOnboardedTeacherUser();
    $bystander = makeOnboardedTeacherUser();
    $school = School::factory()->create();

    $granting->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);
    $coTeacherUser->teacher->schools()->attach($school, ['is_active' => true, 'verified_at' => now()]);

    $grant = CoTeacherGrant::create([
        'school_id' => $school->id,
        'granting_teacher_id' => $granting->teacher->id,
        'co_teacher_id' => $coTeacherUser->teacher->id,
        'granted_by_user_id' => $granting->id,
    ]);

    expect(function () use ($bystander, $grant) {
        Livewire::actingAs($bystander)
            ->test(Index::class)
            ->call('revokeCoTeacherGrant', $grant->id);
    })->toThrow(ModelNotFoundException::class);

    expect(CoTeacherGrant::find($grant->id))->not->toBeNull();
});

test('editing a school whose replacement was already processed does not re-run the transfer', function () {
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    $formerUser = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Former']);
    $former = Teacher::factory()->create(['user_id' => $formerUser->id]);
    $former->schools()->attach($school, ['role' => 'primary', 'is_active' => false]);

    $student = Student::factory()->create();
    $school->students()->attach($student->id, ['is_active' => true, 'class_of' => ClassOfCalculator::classOfFromGrade(11, $school->senior_year)]);
    StudentTeacher::create([
        'student_id' => $student->id, 'teacher_id' => $former->id, 'school_id' => $school->id,
        'subject' => 'chorus', 'role' => 'primary', 'is_active' => true,
    ]);

    // As the migration leaves prod's existing replacement rows: legacy typed
    // name, verified, stamped as already processed.
    $user->teacher->schools()->attach($school, [
        'role' => 'primary',
        'is_active' => true,
        'school_email' => $user->email,
        'verified_at' => now()->subMonth(),
        'replacing_teacher_name' => $formerUser->name,
        'replacement_transferred_at' => now()->subMonth(),
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_city', 'Elsewhere')
        ->call('saveEdit')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', slots: ['text' => "{$school->name} updated successfully."]);

    expect(StudentTeacher::where('student_id', $student->id)->value('teacher_id'))->toBe($former->id);
});

test('opening the school email link only asks: a mail scanner opening it confirms nothing', function () {
    Mail::fake();
    $user = makeOnboardedTeacherUser();
    $school = School::factory()->create();
    seedApprovedSchoolDomain($school, 'x@theschool.edu');

    $user->teacher->schools()->attach($school, ['school_email' => 'teacher@theschool.edu']);
    $pivot = SchoolTeacher::where('school_id', $school->id)->where('teacher_id', $user->teacher->id)->first();

    $url = URL::temporarySignedRoute('school-email.verify', now()->addDays(3), ['schoolTeacher' => $pivot->id, 'email' => 'teacher@theschool.edu']);

    get($url)->assertOk()->assertSee('Confirm your school email')->assertSee('Confirm school email');

    $pivot->refresh();
    expect($pivot->verified_at)->toBeNull()
        ->and($pivot->school_email_confirmed_at)->toBeNull();
});
