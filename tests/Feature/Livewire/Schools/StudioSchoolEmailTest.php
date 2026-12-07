<?php

declare(strict_types=1);

use App\Livewire\Schools\Index;
use App\Mail\SchoolEmailVerificationMail;
use App\Models\County;
use App\Models\Geostate;
use App\Models\Pivots\SchoolTeacher;
use App\Models\School;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/*
 * Studios rarely have a domain of their own, so a studio's school email may use a
 * personal provider (Gmail etc.) when it is the teacher's own account email.
 * Real schools keep the personal-provider ban.
 */

beforeEach(function () {
    Mail::fake();
});

function makeStudioEmailDirector(): User
{
    $user = User::factory()->create(['email' => 'director@gmail.com']);
    Teacher::factory()->create(['user_id' => $user->id, 'onboarding_completed_at' => now()]);

    return $user;
}

test('a studio accepts the teacher\'s own personal-provider account email and auto-verifies it', function () {
    $user = makeStudioEmailDirector();
    $studio = School::factory()->create(['type' => 'studio']);
    $user->teacher->schools()->attach($studio, ['role' => 'primary', 'school_email' => null, 'verified_at' => null]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $studio->id)
        ->set('edit_school_email', 'Director@Gmail.com')
        ->assertDontSee('personal email provider')
        ->call('saveEdit')
        ->assertHasNoErrors();

    Mail::assertNothingSent();

    $pivot = SchoolTeacher::where('school_id', $studio->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->verified_at)->not->toBeNull();
});

test('a studio still rejects a personal-provider email that is not the account email', function () {
    $user = makeStudioEmailDirector();
    $studio = School::factory()->create(['type' => 'studio']);
    $user->teacher->schools()->attach($studio, ['role' => 'primary']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $studio->id)
        ->set('edit_school_email', 'someone.else@gmail.com')
        ->assertSee('only accepted if it is the same as your account email')
        ->call('saveEdit')
        ->assertHasErrors('edit_school_email');
});

test('a school still rejects the teacher\'s personal-provider account email', function () {
    $user = makeStudioEmailDirector();
    $school = School::factory()->create(['type' => 'school']);
    $user->teacher->schools()->attach($school, ['role' => 'primary']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_school_email', 'director@gmail.com')
        ->call('saveEdit')
        ->assertHasErrors('edit_school_email');
});

test('switching a school to studio in the same save does not unlock the exemption', function () {
    $user = makeStudioEmailDirector();
    $school = School::factory()->create(['type' => 'school']);
    $user->teacher->schools()->attach($school, ['role' => 'primary']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('edit_type', 'studio')
        ->set('edit_school_email', 'director@gmail.com')
        ->call('saveEdit')
        ->assertHasErrors('edit_school_email');

    expect($school->refresh()->getRawOriginal('type'))->toBe('school');
});

test('a tampered linkingSchoolId pointing at a studio does not exempt an edit of a real school', function () {
    $user = makeStudioEmailDirector();
    $school = School::factory()->create(['type' => 'school']);
    $studio = School::factory()->create(['type' => 'studio']);
    $user->teacher->schools()->attach($school, ['role' => 'primary']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $school->id)
        ->set('linkingSchoolId', $studio->id)
        ->set('edit_school_email', 'director@gmail.com')
        ->call('saveEdit')
        ->assertHasErrors('edit_school_email');
});

test('adding a new studio accepts the account email', function () {
    $user = makeStudioEmailDirector();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Brand New Voice Studio')
        ->set('edit_type', 'studio')
        ->set('edit_city', 'Newville')
        ->set('edit_zip_code', '54321')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_role', 'primary')
        ->set('edit_school_email', 'director@gmail.com')
        ->call('saveAdd')
        ->assertHasNoErrors();

    $studio = School::where('name', 'Brand New Voice Studio')->firstOrFail();
    $pivot = SchoolTeacher::where('school_id', $studio->id)->where('teacher_id', $user->teacher->id)->first();
    expect($pivot->verified_at)->not->toBeNull();
    Mail::assertNotSent(SchoolEmailVerificationMail::class);
});

test('adding a new school (not studio) still rejects the account email', function () {
    $user = makeStudioEmailDirector();
    $geostate = Geostate::factory()->create();
    $county = County::factory()->create(['geostate_id' => $geostate->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Brand New High School')
        ->set('edit_type', 'school')
        ->set('edit_city', 'Newville')
        ->set('edit_zip_code', '54321')
        ->set('edit_geostate_id', (string) $geostate->id)
        ->set('edit_county_id', (string) $county->id)
        ->set('edit_role', 'primary')
        ->set('edit_school_email', 'director@gmail.com')
        ->call('saveAdd')
        ->assertHasErrors('edit_school_email');
});
