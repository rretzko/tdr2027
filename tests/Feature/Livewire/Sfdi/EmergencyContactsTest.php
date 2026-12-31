<?php

declare(strict_types=1);

use App\Livewire\Sfdi\EmergencyContacts;
use App\Models\EmergencyContact;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function makeEmergencyContactsUser(): User
{
    $user = User::factory()->create();
    Student::factory()->create(['user_id' => $user->id]);

    return $user;
}

test('a teacher without a student profile is forbidden', function () {
    $user = User::factory()->create();
    Teacher::factory()->create(['user_id' => $user->id]);

    Livewire::actingAs($user)->test(EmergencyContacts::class)->assertForbidden();
});

test('a student can add an emergency contact', function () {
    $user = makeEmergencyContactsUser();

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->call('addEmergencyContact')
        ->set('ec_name', 'Jane Doe')
        ->set('ec_relationship', 'mother')
        ->set('ec_cell_phone', '2015551234')
        ->call('save')
        ->assertHasNoErrors();

    expect(EmergencyContact::where('student_id', $user->student->id)->where('name', 'Jane Doe')->exists())->toBeTrue();
});

test('name and relationship are required', function () {
    $user = makeEmergencyContactsUser();

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->call('addEmergencyContact')
        ->call('save')
        ->assertHasErrors(['ec_name', 'ec_relationship']);
});

test('a student can edit their own emergency contact', function () {
    $user = makeEmergencyContactsUser();
    $ec = EmergencyContact::create([
        'student_id' => $user->student->id,
        'name' => 'Old Name',
        'relationship' => 'mother',
    ]);

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->call('editEmergencyContact', $ec->id)
        ->set('ec_name', 'New Name')
        ->call('save')
        ->assertHasNoErrors();

    expect($ec->fresh()->name)->toBe('New Name');
});

test('a student cannot edit another student\'s emergency contact', function () {
    $user = makeEmergencyContactsUser();
    $otherStudent = Student::factory()->create();
    $ec = EmergencyContact::create([
        'student_id' => $otherStudent->id,
        'name' => 'Not Mine',
        'relationship' => 'mother',
    ]);

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->call('editEmergencyContact', $ec->id)
        ->assertNotFound();
});

test('a student can remove their own emergency contact', function () {
    $user = makeEmergencyContactsUser();
    $ec = EmergencyContact::create([
        'student_id' => $user->student->id,
        'name' => 'Removable',
        'relationship' => 'other',
    ]);

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->call('remove', $ec->id);

    expect(EmergencyContact::find($ec->id))->toBeNull();
});

test('emergency contact phones are displayed formatted', function () {
    $user = makeEmergencyContactsUser();
    EmergencyContact::factory()->create([
        'student_id' => $user->student->id,
        'cell_phone' => '2015551234',
        'work_phone' => '9735556789',
        'home_phone' => '6095550000',
    ]);

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->assertSee('Cell: (201) 555-1234')
        ->assertSee('Work: (973) 555-6789')
        ->assertSee('Home: (609) 555-0000')
        ->assertDontSee('2015551234');
});

test('editing an emergency contact prefills its phones formatted', function () {
    $user = makeEmergencyContactsUser();
    $contact = EmergencyContact::factory()->create([
        'student_id' => $user->student->id,
        'cell_phone' => '2015551234',
        'work_phone' => null,
        'home_phone' => '6095550000',
    ]);

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->call('editEmergencyContact', $contact->id)
        ->assertSet('ec_cell_phone', '(201) 555-1234')
        ->assertSet('ec_work_phone', '')
        ->assertSet('ec_home_phone', '(609) 555-0000');
});

test('a Student Preview session cannot add, edit or remove emergency contacts', function () {
    $user = makeEmergencyContactsUser();
    $ec = EmergencyContact::create(['student_id' => $user->student->id, 'name' => 'Real Parent', 'relationship' => 'mother']);
    session(['impersonation_scope' => 'event_manager_student_preview']);

    Livewire::actingAs($user)
        ->test(EmergencyContacts::class)
        ->assertSee('previewing this student')
        ->call('addEmergencyContact')
        ->set('ec_name', 'Someone Else')
        ->set('ec_relationship', 'other')
        ->call('save')
        ->assertDispatched('toast-show')
        ->call('editEmergencyContact', $ec->id)
        ->set('ec_name', 'Renamed')
        ->call('save')
        ->call('remove', $ec->id);

    expect(EmergencyContact::where('student_id', $user->student->id)->pluck('name')->all())->toBe(['Real Parent']);
});
