<?php

declare(strict_types=1);

use App\Models\Candidate;
use App\Models\CandidateFeeWaiver;
use App\Models\EmergencyContact;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionApplication;
use App\Models\VersionFee;
use App\Support\CandidateApplicationData;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

test('fromCandidate formats teacher, student, and emergency contact phone numbers as (###) ###-#### x###', function () {
    $version = Version::factory()->create();

    $teacherUser = User::factory()->create(['cell_phone' => '2015551234']);
    $teacher = Teacher::factory()->create(['user_id' => $teacherUser->id]);

    // CandidateObserver::created() writes a candidate_status_history row
    // with user_id = Auth::id(), which is NOT NULL — needs an authenticated
    // user in place before the insert.
    actingAs(User::factory()->create());

    $candidate = Candidate::factory()->create([
        'version_id' => $version->id,
        'teacher_id' => $teacher->id,
    ]);
    $candidate->student->user->update(['cell_phone' => '9735559876']);

    $emergencyContact = EmergencyContact::factory()->create([
        'student_id' => $candidate->student_id,
        // Raw digits plus an extension, exactly as PhoneNormalizer would
        // have stored it on save — fromCandidate() must format this for
        // display, not pass the normalized digits through untouched.
        'cell_phone' => '60155512341234',
    ]);
    $candidate->update(['emergency_contact_id' => $emergencyContact->id]);

    $data = CandidateApplicationData::fromCandidate($candidate->load([
        'student.user', 'student.emergencyContacts', 'teacher.user', 'school', 'voicePart', 'version.fees', 'version.dates', 'version.event.organization',
    ]));

    expect($data->teacherCellPhone)->toBe('(201) 555-1234');
    expect($data->studentCellPhone)->toBe('(973) 555-9876');
    expect($data->emergencyContactPhone)->toBe('(601) 555-1234 x1234');
});

test('fromCandidate falls back to an em dash when a phone number is missing', function () {
    $version = Version::factory()->create();

    $teacherUser = User::factory()->create(['cell_phone' => null]);
    $teacher = Teacher::factory()->create(['user_id' => $teacherUser->id]);

    actingAs(User::factory()->create());

    $candidate = Candidate::factory()->create([
        'version_id' => $version->id,
        'teacher_id' => $teacher->id,
    ]);
    $candidate->student->user->update(['cell_phone' => null]);

    $data = CandidateApplicationData::fromCandidate($candidate->load([
        'student.user', 'student.emergencyContacts', 'teacher.user', 'school', 'voicePart', 'version.fees', 'version.dates', 'version.event.organization',
    ]));

    expect($data->teacherCellPhone)->toBe('—');
    expect($data->studentCellPhone)->toBe('—');
    expect($data->emergencyContactPhone)->toBe('—');
});

test('tokenDescriptions keys exactly match toTokenMap keys', function () {
    $version = Version::factory()->create();
    $data = CandidateApplicationData::placeholder($version);

    expect(array_keys(CandidateApplicationData::tokenDescriptions()))
        ->toEqualCanonicalizing(array_keys($data->toTokenMap()));
});

test('tokenDescriptions is sorted by token name', function () {
    $keys = array_keys(CandidateApplicationData::tokenDescriptions());

    $sorted = $keys;
    sort($sorted);

    expect($keys)->toEqual($sorted);
});

test('fromCandidate shows a waived fee as 0.00 in tokens and flags it as waived', function () {
    $version = Version::factory()->create();
    VersionFee::create(['version_id' => $version->id, 'registration' => 2000, 'on_site_registration' => 2500, 'participation' => 500]);

    actingAs(User::factory()->create());
    $candidate = Candidate::factory()->create(['version_id' => $version->id]);
    CandidateFeeWaiver::factory()->create(['candidate_id' => $candidate->id]);

    $data = CandidateApplicationData::fromCandidate($candidate->load([
        'student.user', 'student.emergencyContacts', 'teacher.user', 'school', 'voicePart', 'version.fees', 'version.dates', 'version.event.organization', 'feeWaivers',
    ]));

    expect($data->registrationFeeWaived)->toBeTrue()
        ->and($data->registrationFee)->toBe('0.00')
        ->and($data->onSiteRegistrationFee)->toBe('0.00')
        ->and($data->participationFeeWaived)->toBeFalse()
        ->and($data->participationFee)->toBe('5.00')
        ->and($data->toTokenMap()['registrationFee'])->toBe('0.00');
});

test('VersionApplication::mergeTokens HTML-escapes values the student controls', function () {
    $version = Version::factory()->create();
    $teacher = Teacher::factory()->create();
    actingAs(User::factory()->create());

    $candidate = Candidate::factory()->create([
        'version_id' => $version->id,
        'teacher_id' => $teacher->id,
        'program_name' => '<script>alert("x")</script>',
    ]);
    $emergencyContact = EmergencyContact::factory()->create([
        'student_id' => $candidate->student_id,
        'name' => '<img src=x onerror=alert(2)>',
    ]);
    $candidate->update(['emergency_contact_id' => $emergencyContact->id]);

    $data = CandidateApplicationData::fromCandidate($candidate->load([
        'student.user', 'student.emergencyContacts', 'teacher.user', 'school', 'voicePart', 'version.fees', 'version.dates', 'version.event.organization',
    ]));

    $result = VersionApplication::mergeTokens('<p>{{candidateFullName}} | {{emergencyContactName}}</p>', $data);

    expect($result)->toBe('<p>&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt; | &lt;img src=x onerror=alert(2)&gt;</p>')
        ->and($result)->not->toContain('<script')
        ->and($result)->not->toContain('<img');
});

test('VersionApplication::mergeTokens does not expand a token typed into a student value', function () {
    $version = Version::factory()->create();
    $teacher = Teacher::factory()->create();
    actingAs(User::factory()->create());

    $candidate = Candidate::factory()->create([
        'version_id' => $version->id,
        'teacher_id' => $teacher->id,
        'program_name' => '{{teacherCellPhone}}',
    ]);

    $data = CandidateApplicationData::fromCandidate($candidate->load([
        'student.user', 'student.emergencyContacts', 'teacher.user', 'school', 'voicePart', 'version.fees', 'version.dates', 'version.event.organization',
    ]));

    expect(VersionApplication::mergeTokens('{{candidateFullName}}', $data))->toBe('{{teacherCellPhone}}');
});
