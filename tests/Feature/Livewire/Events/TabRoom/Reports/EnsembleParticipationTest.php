<?php

declare(strict_types=1);

use App\Enums\CandidateStatus;
use App\Enums\ShirtSize;
use App\Livewire\Events\TabRoom\Reports\EnsembleParticipation;
use App\Models\Candidate;
use App\Models\EmergencyContact;
use App\Models\Ensemble;
use App\Models\Event;
use App\Models\User;
use App\Models\Version;
use App\Models\VoicePart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

test('mount succeeds for a Tab Room Manager', function () {
    $manager = User::factory()->create();
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->assertOk();
});

test('mount aborts with 403 for a user with no Tab Room Manager role', function () {
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);
    $user = User::factory()->create();

    Livewire::actingAs($user)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->assertStatus(403);
});

test('choosing an Ensemble lists only its accepted members with contact info', function () {
    $manager = User::factory()->create();
    actingAs($manager);
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    $ensemble = Ensemble::factory()->create(['event_id' => $event->id, 'name' => 'Mixed Chorus']);
    $voicePart = VoicePart::factory()->create();

    $accepted = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::Accepted, 'accepted_ensemble_id' => $ensemble->id]);
    $notAccepted = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::NotAccepted]);

    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->set('ensembleId', $ensemble->id)
        ->assertSee($accepted->student->user->sort_name)
        ->assertDontSee($notAccepted->student->user->sort_name);
});

test('adds a column for each requirement flag enabled on the Version, and none for disabled ones', function () {
    $manager = User::factory()->create();
    actingAs($manager);
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active', 'shirt_size' => true, 'height' => false]);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    $ensemble = Ensemble::factory()->create(['event_id' => $event->id]);
    $voicePart = VoicePart::factory()->create();
    $candidate = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::Accepted, 'accepted_ensemble_id' => $ensemble->id]);
    $candidate->student->update(['shirt_size' => ShirtSize::XL, 'height' => 70]);

    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->set('ensembleId', $ensemble->id)
        ->assertSee('Shirt Size')
        ->assertSee('X-Large')
        ->assertDontSee('Height')
        // Escaped (the default), matching how the cell renders it: Blade
        // outputs 70&quot;. Unescaped, '70"' matched any attribute ending
        // in 70 (a wire:id, value="170"), so this failed at random, and it
        // could never have matched the real cell text anyway.
        ->assertDontSee('70"');
});

test('shows the height column with its inch mark when the Version requires height', function () {
    $manager = User::factory()->create();
    actingAs($manager);
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active', 'height' => true]);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    $ensemble = Ensemble::factory()->create(['event_id' => $event->id]);
    $voicePart = VoicePart::factory()->create();
    $candidate = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::Accepted, 'accepted_ensemble_id' => $ensemble->id]);
    $candidate->student->update(['height' => 70]);

    // Guards the escaped-match assertion in the test above: proves the
    // rendered height really is the escaped 70&quot; that it looks for.
    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->set('ensembleId', $ensemble->id)
        ->assertSee('Height')
        ->assertSee('70"');
});

test('formats the emergency contact phone and teacher cell as phone numbers on the page and CSV', function () {
    $manager = User::factory()->create();
    actingAs($manager);
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active', 'teacher_cell' => true]);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    $ensemble = Ensemble::factory()->create(['event_id' => $event->id]);
    $voicePart = VoicePart::factory()->create();
    $candidate = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::Accepted, 'accepted_ensemble_id' => $ensemble->id]);
    $contact = EmergencyContact::factory()->create(['student_id' => $candidate->student_id, 'cell_phone' => '2017554083']);
    $candidate->update(['emergency_contact_id' => $contact->id]);
    $candidate->teacher->user->update(['cell_phone' => '6095551234']);

    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->set('ensembleId', $ensemble->id)
        ->assertSee('(201) 755-4083')
        ->assertSee('(609) 555-1234')
        ->assertSee('Score')
        ->assertDontSee('2017554083');

    $csv = get(route('events.versions.tab-room.reports.ensemble-participation.export', ['version' => $version, 'format' => 'csv', 'ensemble_id' => $ensemble->id]))
        ->assertOk()
        ->streamedContent();

    expect($csv)->toContain('Score')
        ->toContain('(201) 755-4083')
        ->toContain('(609) 555-1234')
        ->and(str_contains($csv, '2017554083'))->toBeFalse();
});

test('shows student email/cell under the name, teacher cell under the teacher only when collected, and Score after Voice Part', function () {
    $manager = User::factory()->create();
    actingAs($manager);
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active', 'teacher_cell' => false]);
    grantVersionRole($manager, $version, 'Tab Room Manager');

    $ensemble = Ensemble::factory()->create(['event_id' => $event->id]);
    $voicePart = VoicePart::factory()->create();
    $candidate = Candidate::factory()->create(['version_id' => $version->id, 'voice_part_id' => $voicePart->id, 'status' => CandidateStatus::Accepted, 'accepted_ensemble_id' => $ensemble->id]);
    $candidate->student->user->update(['email' => 'singer@example.com', 'cell_phone' => '7325550199']);
    $candidate->teacher->user->update(['cell_phone' => '6095551234']);

    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version])
        ->set('ensembleId', $ensemble->id)
        ->assertSee('singer@example.com')
        ->assertSee('(732) 555-0199')
        ->assertDontSee('(609) 555-1234')
        ->assertDontSee('Teacher Cell')
        ->assertSeeInOrder(['Voice Part', 'Score', 'School', 'Teacher']);

    $csvRoute = route('events.versions.tab-room.reports.ensemble-participation.export', ['version' => $version, 'format' => 'csv', 'ensemble_id' => $ensemble->id]);
    $header = str_getcsv((string) strtok(get($csvRoute)->assertOk()->streamedContent(), "\n"));
    expect(array_slice($header, 1, 7))->toBe(['Student', 'Student Email', 'Student Cell', 'Grade', 'Voice Part', 'Score', 'School'])
        ->and(in_array('Teacher Cell', $header, true))->toBeFalse();

    $version->update(['teacher_cell' => true]);

    Livewire::actingAs($manager)
        ->test(EnsembleParticipation::class, ['version' => $version->fresh()])
        ->set('ensembleId', $ensemble->id)
        ->assertSee('(609) 555-1234')
        ->assertDontSee('Teacher Cell');

    expect(get($csvRoute)->assertOk()->streamedContent())->toContain('"Teacher Email","Teacher Cell"')
        ->toContain('(609) 555-1234');
});
