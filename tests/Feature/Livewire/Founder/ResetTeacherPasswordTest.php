<?php

declare(strict_types=1);

use App\Livewire\Founder\ResetTeacherPassword;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

test('a non-founder cannot view the reset teacher password page', function () {
    actingAs(User::factory()->create())
        ->get(route('founder.reset-teacher-password'))
        ->assertNotFound();
});

test('the founder can view the reset teacher password page', function () {
    actingAs(makeFounderUser())
        ->get(route('founder.reset-teacher-password'))
        ->assertOk()
        ->assertSeeText('Reset Teacher Password');
});

test('teachers are found by name words or email, and non-teachers are not', function () {
    $jamie = User::factory()->create(['first_name' => 'Jamie', 'middle_name' => 'Tywin', 'last_name' => 'Lannister', 'email' => 'jl@example.test']);
    Teacher::factory()->create(['user_id' => $jamie->id]);
    User::factory()->create(['first_name' => 'Jamie', 'last_name' => 'Lannister-Student']);

    Livewire::actingAs(makeFounderUser())
        ->test(ResetTeacherPassword::class)
        ->set('search', 'jamie lannister')
        ->assertSee('jl@example.test')
        ->assertDontSee('Lannister-Student')
        ->set('search', 'jl@example')
        ->assertSee('Jamie');
});

test('the founder can email a teacher the reset link', function () {
    Notification::fake();
    $teacherUser = User::factory()->create();
    Teacher::factory()->create(['user_id' => $teacherUser->id]);

    Livewire::actingAs(makeFounderUser())
        ->test(ResetTeacherPassword::class)
        ->call('sendResetLink', $teacherUser->id);

    Notification::assertSentTo($teacherUser, ResetPasswordNotification::class);
});

test('the founder can set a teacher password', function () {
    $teacherUser = User::factory()->create();
    Teacher::factory()->create(['user_id' => $teacherUser->id]);

    Livewire::actingAs(makeFounderUser())
        ->test(ResetTeacherPassword::class)
        ->call('openSetPassword', $teacherUser->id)
        ->set('newPassword', 'NewPassw0rd')
        ->call('savePassword')
        ->assertHasNoErrors();

    expect(Hash::check('NewPassw0rd', $teacherUser->fresh()->password))->toBeTrue();
});

test('a weak password is rejected', function () {
    $teacherUser = User::factory()->create();
    Teacher::factory()->create(['user_id' => $teacherUser->id]);
    $original = $teacherUser->password;

    Livewire::actingAs(makeFounderUser())
        ->test(ResetTeacherPassword::class)
        ->call('openSetPassword', $teacherUser->id)
        ->set('newPassword', 'short')
        ->call('savePassword')
        ->assertHasErrors('newPassword');

    expect($teacherUser->fresh()->password)->toBe($original);
});

test('a generated password passes validation', function () {
    $teacherUser = User::factory()->create();
    Teacher::factory()->create(['user_id' => $teacherUser->id]);

    Livewire::actingAs(makeFounderUser())
        ->test(ResetTeacherPassword::class)
        ->call('openSetPassword', $teacherUser->id)
        ->call('generatePassword')
        ->call('savePassword')
        ->assertHasNoErrors();
});

test('the new password defaults to the teacher email and can be saved as-is', function () {
    $teacherUser = User::factory()->create(['email' => 'Jamie.Lannister@Example.test']);
    Teacher::factory()->create(['user_id' => $teacherUser->id]);

    Livewire::actingAs(makeFounderUser())
        ->test(ResetTeacherPassword::class)
        ->call('openSetPassword', $teacherUser->id)
        ->assertSet('newPassword', 'jamie.lannister@example.test')
        ->call('savePassword')
        ->assertHasNoErrors();

    expect(Hash::check('jamie.lannister@example.test', $teacherUser->fresh()->password))->toBeTrue();
});

test('a non-teacher account cannot be reset from this page', function () {
    $student = User::factory()->create();

    Livewire::actingAs(makeFounderUser())
        ->test(ResetTeacherPassword::class)
        ->call('openSetPassword', $student->id);
})->throws(ModelNotFoundException::class);
