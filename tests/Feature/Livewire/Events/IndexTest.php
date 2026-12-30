<?php

declare(strict_types=1);

use App\Livewire\Events\Index;
use App\Models\Event;
use App\Models\Organization;
use App\Models\RoomJudge;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Version;
use App\Models\VersionDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function makeIndexTestUser(): User
{
    $user = User::factory()->create();
    Teacher::factory()->create(['user_id' => $user->id, 'onboarding_completed_at' => now()]);

    return $user;
}

test('Founder sees every Event regardless of role assignments', function () {
    $founder = makeFounder();
    $eventA = Event::factory()->create(['name' => 'Event A']);
    $eventB = Event::factory()->create(['name' => 'Event B']);

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->assertSee('Event A')
        ->assertSee('Event B');
});

test('a non-Founder only sees Events where they hold a version-scoped role', function () {
    $user = makeIndexTestUser();
    $visibleEvent = Event::factory()->create(['name' => 'Visible Event']);
    $hiddenEvent = Event::factory()->create(['name' => 'Hidden Event']);
    $visibleVersion = Version::factory()->create(['event_id' => $visibleEvent->id]);
    Version::factory()->create(['event_id' => $hiddenEvent->id]);

    grantVersionRole($user, $visibleVersion, 'Tab Room Manager');

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Visible Event')
        ->assertDontSee('Hidden Event');
});

test('a non-Founder with no version-scoped roles sees no Events', function () {
    $user = makeIndexTestUser();
    Event::factory()->create(['name' => 'Some Event']);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertDontSee('Some Event');
});

test('the Adjudicate badge appears and links to the right route for a qualifying judge', function () {
    $user = makeIndexTestUser();
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);
    RoomJudge::factory()->create(['version_id' => $version->id, 'user_id' => $user->id]);
    VersionDate::create([
        'version_id' => $version->id,
        'date_type' => 'adjudication',
        'start_at' => now()->subDay(),
        'end_at' => now()->addDay(),
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSee('Adjudicate')
        ->assertSeeHtml(route('events.versions.adjudicate', $version));
});

test('the Adjudicate badge is absent when the judge is assigned but the adjudication window has not opened yet', function () {
    $user = makeIndexTestUser();
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id, 'status' => 'active']);
    RoomJudge::factory()->create(['version_id' => $version->id, 'user_id' => $user->id]);
    VersionDate::create([
        'version_id' => $version->id,
        'date_type' => 'adjudication',
        'start_at' => now()->addDay(),
        'end_at' => now()->addDays(2),
    ]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertDontSeeHtml(route('events.versions.adjudicate', $version));
});

test('the Versions button is hidden for a user whose only standing on the Event is a RoomJudge assignment', function () {
    $user = makeIndexTestUser();
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id]);
    RoomJudge::factory()->create(['version_id' => $version->id, 'user_id' => $user->id]);

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertDontSeeHtml(route('events.show', $event));
});

test('the Versions button appears for a user holding a version-scoped role on the Event', function () {
    $user = makeIndexTestUser();
    $event = Event::factory()->create();
    $version = Version::factory()->create(['event_id' => $event->id]);
    grantVersionRole($user, $version, 'Tab Room Manager');

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertSeeHtml(route('events.show', $event));
});

test('add aborts with 403 for a non-Founder', function () {
    $user = makeIndexTestUser();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('add')
        ->assertStatus(403);
});

test('edit aborts with 403 for a non-Founder', function () {
    $user = makeIndexTestUser();
    $event = Event::factory()->create();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->call('edit', $event->id)
        ->assertStatus(403);
});

test('save aborts with 403 for a non-Founder', function () {
    $user = makeIndexTestUser();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->set('edit_name', 'Should Not Exist')
        ->call('save')
        ->assertStatus(403);

    expect(Event::where('name', 'Should Not Exist')->exists())->toBeFalse();
});

test('add and save succeed for Founder', function () {
    $founder = makeFounder();
    $organization = Organization::factory()->create();

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Brand New Event')
        ->set('edit_organization_id', (string) $organization->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Event::where('name', 'Brand New Event')->exists())->toBeTrue();
});

test('the Add Event button is hidden for a non-Founder and visible for Founder', function () {
    $user = makeIndexTestUser();
    $founder = makeFounder();

    Livewire::actingAs($user)
        ->test(Index::class)
        ->assertDontSee('Add event');

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->assertSee('Add event');
});

test('the Take a tour button does not auto-start once the tour has already been taken', function () {
    $founder = makeFounder();
    $founder->update(['dismissed_events_index_orientation_at' => now()]);

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->assertSeeHtml('data-auto-start="0"');
});

test('dismissOrientation persists the dismissal for the acting user', function () {
    $founder = makeFounder();

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->call('dismissOrientation');

    expect($founder->fresh()->dismissed_events_index_orientation_at)->not->toBeNull();
});

// Founder approval for Web Registration impersonation (Event::allowsImpersonation()).

test('the Founder can turn impersonation approval on and off for an Event', function () {
    $founder = makeFounder();
    $event = Event::factory()->create(['impersonation_approved_at' => null]);

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->call('edit', $event->id)
        ->assertSet('edit_impersonation_approved', false)
        ->set('edit_impersonation_approved', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($event->refresh()->allowsImpersonation())->toBeTrue();

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->call('edit', $event->id)
        ->assertSet('edit_impersonation_approved', true)
        ->set('edit_impersonation_approved', false)
        ->call('save')
        ->assertHasNoErrors();

    expect($event->refresh()->allowsImpersonation())->toBeFalse();
});

test('re-saving an approved Event keeps its original approval time', function () {
    $founder = makeFounder();
    $approvedAt = now()->subMonth()->startOfSecond();
    $event = Event::factory()->create(['impersonation_approved_at' => $approvedAt]);

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->call('edit', $event->id)
        ->set('edit_name', 'Renamed Event')
        ->call('save')
        ->assertHasNoErrors();

    expect($event->refresh()->getRawOriginal('impersonation_approved_at'))->toBe($approvedAt->toDateTimeString());
});

test('a new Event starts without impersonation approval', function () {
    $founder = makeFounder();
    $organization = Organization::factory()->create();

    Livewire::actingAs($founder)
        ->test(Index::class)
        ->call('add')
        ->set('edit_name', 'Unapproved Event')
        ->set('edit_organization_id', (string) $organization->id)
        ->call('save')
        ->assertHasNoErrors();

    expect(Event::where('name', 'Unapproved Event')->firstOrFail()->allowsImpersonation())->toBeFalse();
});
