<?php

declare(strict_types=1);

namespace App\Livewire\Events;

use App\Enums\ApplicationType;
use App\Enums\AuditionType;
use App\Enums\EventStatus;
use App\Enums\Frequency;
use App\Enums\PitchFileVisibility;
use App\Enums\ScoreOrder;
use App\Enums\UploadType;
use App\Models\Event;
use App\Models\Organization;
use App\Models\User;
use App\Models\Version;
use App\Services\VersionRoleAssignmentService;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('components.layouts.app')]
class Index extends Component
{
    public ?int $editingEventId = null;

    public string $edit_name = '';

    public string $edit_short_name = '';

    public string $edit_organization_id = '';

    public string $edit_status = '';

    public string $edit_frequency = '';

    public string $edit_audition_count = '1';

    public string $edit_ensemble_count = '1';

    // Founder-only: lets this Event's managers use Web Registration's
    // "Impersonate teacher" / "Preview as student" (Event::allowsImpersonation()).
    public bool $edit_impersonation_approved = false;

    // Event Managers picker — only meaningful when adding a new Event, since
    // "Event Manager" is always stored scoped to a Version and a brand-new
    // Event has none yet; save() creates a first Version for the picks to
    // attach to (see save() below). Editing an existing Event shows its
    // current managers read-only instead — see the "existingEventManagers"
    // render() data and event-version-orientation.md's Version-scoping note.
    public string $event_manager_search = '';

    /**
     * @var list<int>
     */
    public array $event_manager_ids = [];

    public function add(): void
    {
        abort_unless(Auth::user()->isFounder(), 403);

        $this->editingEventId = null;
        $this->edit_name = '';
        $this->edit_short_name = '';
        $this->edit_organization_id = '';
        $this->edit_status = EventStatus::Sandbox->value;
        $this->edit_frequency = Frequency::Annual->value;
        $this->edit_audition_count = '1';
        $this->edit_ensemble_count = '1';
        $this->edit_impersonation_approved = false;
        $this->event_manager_search = '';
        $this->event_manager_ids = [];
        $this->resetValidation();
    }

    public function edit(int $id): void
    {
        abort_unless(Auth::user()->isFounder(), 403);

        $event = Event::findOrFail($id);
        $this->editingEventId = $id;
        $this->edit_name = $event->name;
        $this->edit_short_name = $event->short_name ?? '';
        $this->edit_organization_id = (string) $event->organization_id;
        $this->edit_status = $event->getRawOriginal('status');
        $this->edit_frequency = $event->getRawOriginal('frequency');
        $this->edit_audition_count = (string) $event->audition_count;
        $this->edit_ensemble_count = (string) $event->ensemble_count;
        $this->edit_impersonation_approved = $event->allowsImpersonation();
        $this->event_manager_search = '';
        $this->event_manager_ids = [];
        $this->resetValidation();
    }

    public function addEventManager(int $userId): void
    {
        if ($userId === Auth::id() || in_array($userId, $this->event_manager_ids, true)) {
            $this->event_manager_search = '';

            return;
        }

        $exists = User::query()->whereHas('teacher')->whereKey($userId)->exists();

        if (! $exists) {
            return;
        }

        $this->event_manager_ids[] = $userId;
        $this->event_manager_search = '';
    }

    public function removeEventManager(int $userId): void
    {
        $this->event_manager_ids = array_values(array_diff($this->event_manager_ids, [$userId]));
    }

    /**
     * @return Collection<int, User>
     */
    public function eventManagerSearchResults(): Collection
    {
        $term = trim($this->event_manager_search);

        if ($term === '') {
            return collect();
        }

        return User::query()
            ->whereHas('teacher')
            ->where('id', '!=', Auth::id())
            ->whereNotIn('id', $this->event_manager_ids)
            ->where('name', 'like', "%{$term}%")
            ->orderBy('name')
            ->limit(8)
            ->get();
    }

    public function save(VersionRoleAssignmentService $service): void
    {
        abort_unless(Auth::user()->isFounder(), 403);

        $validated = $this->validate([
            'edit_name' => ['required', 'string', 'max:255'],
            'edit_short_name' => ['nullable', 'string', 'max:100'],
            'edit_organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'edit_status' => ['required', 'string', 'in:'.implode(',', array_column(EventStatus::cases(), 'value'))],
            'edit_frequency' => ['required', 'string', 'in:'.implode(',', array_column(Frequency::cases(), 'value'))],
            'edit_audition_count' => ['required', 'integer', 'min:1', 'max:10'],
            'edit_ensemble_count' => ['required', 'integer', 'min:1', 'max:20'],
        ]);

        $data = [
            'name' => $validated['edit_name'],
            'short_name' => $validated['edit_short_name'] ?: null,
            'organization_id' => (int) $validated['edit_organization_id'],
            'status' => $validated['edit_status'],
            'frequency' => $validated['edit_frequency'],
            'audition_count' => (int) $validated['edit_audition_count'],
            'ensemble_count' => (int) $validated['edit_ensemble_count'],
        ];

        // Keeps the original approval time when the box stays checked.
        $existing = $this->editingEventId !== null ? Event::find($this->editingEventId) : null;
        $data['impersonation_approved_at'] = match (true) {
            ! $this->edit_impersonation_approved => null,
            $existing?->allowsImpersonation() === true => $existing->impersonation_approved_at,
            default => now(),
        };

        if ($this->editingEventId === null) {
            $event = DB::transaction(function () use ($data, $service) {
                $event = Event::create($data);

                // A brand-new Event needs a Version for "Event Manager" to be
                // scoped to (see the picker's docblock above) — mirrors the
                // no-prior-version branch of Show::createVersion().
                $version = Version::create([
                    'event_id' => $event->id,
                    'name' => $data['name'],
                    'short_name' => $data['short_name'],
                    'senior_class_of' => (int) date('Y') + 1,
                    'status' => EventStatus::Sandbox->value,
                    'application_type' => ApplicationType::Pdf->value,
                    'audition_timeslot' => 0,
                    'audition_type' => AuditionType::Remote->value,
                    'birthday' => false,
                    'emergency_contact_name' => true,
                    'emergency_contact_cell' => true,
                    'emergency_contact_email' => false,
                    'height' => false,
                    'home_address' => false,
                    'judge_count' => 1,
                    'pitch_file_visibility' => PitchFileVisibility::Both->value,
                    'score_order' => ScoreOrder::Asc->value,
                    'shirt_size' => false,
                    'teacher_cell' => true,
                    'upload_type' => UploadType::None->value,
                    // PDF applications are usually mailed — same rule as the mail_required backfill.
                    'mail_required' => true,
                ]);

                foreach (User::query()->whereKey($this->event_manager_ids)->get() as $manager) {
                    $service->assignRole(Auth::user(), $version, $manager, 'Event Manager');
                }

                return $event;
            });

            Flux::toast("{$event->name} has been created.");
        } else {
            $event = Event::findOrFail($this->editingEventId);

            // The inverse of VersionObserver's auto-promote: an Event can't
            // drop below Active while one of its Versions is still Active.
            if ($data['status'] !== EventStatus::Active->value) {
                $activeVersions = $event->versions()
                    ->where('status', EventStatus::Active->value)
                    ->pluck('name');

                if ($activeVersions->isNotEmpty()) {
                    $this->addError('edit_status', 'This Event must stay Active while it has an Active Version ('
                        .$activeVersions->implode(', ').'). Change the Version status first.');

                    return;
                }
            }

            $event->update($data);
            Flux::toast("{$event->name} has been updated.");
        }

        // Flux's <flux:modal> Alpine component listens for a document-level
        // "modal-close" event carrying {name}, not "close-modal" — see
        // handleClose() in vendor/livewire/flux-pro/dist/flux.js.
        $this->dispatch('modal-close', name: 'edit-event');
    }

    /**
     * Marks the first-visit spotlight tour as seen for this user — a single
     * flag covers the Events index, mirroring Events\Show::dismissOrientation().
     * Called from the client-side tour engine (resources/views/livewire/events/index.blade.php)
     * via a hidden wire:click trigger when the tour finishes or is skipped; the
     * always-visible "Take a tour" button ignores this flag entirely.
     */
    public function dismissOrientation(): void
    {
        Auth::user()->update(['dismissed_events_index_orientation_at' => now()]);
    }

    public function render(VersionRoleAssignmentService $service): View
    {
        $user = Auth::user();

        $events = Event::with(['organization', 'versions'])
            ->when(
                ! $user->isFounder(),
                fn ($query) => $query->whereIn('id', $service->eventIdsVisibleTo($user)),
            )
            ->orderBy('name')
            ->get();

        $adjudicatableVersions = $events->mapWithKeys(
            fn (Event $event) => [$event->id => $service->adjudicatableVersionFor($user, $event)],
        );

        $hasVersionRole = $events->mapWithKeys(
            fn (Event $event) => [$event->id => $service->holdsAnyVersionScopedRoleForEvent($user, $event)],
        );

        $existingEventManagers = $this->editingEventId !== null
            ? $service->eventManagersForEvent(Event::findOrFail($this->editingEventId))
            : collect();

        return view('livewire.events.index', [
            'events' => $events,
            'adjudicatableVersions' => $adjudicatableVersions,
            'hasVersionRole' => $hasVersionRole,
            'organizations' => Organization::orderBy('name')->get(),
            'statuses' => EventStatus::cases(),
            'frequencies' => Frequency::cases(),
            'isFounder' => $user->isFounder(),
            'selectedEventManagers' => User::query()->whereKey($this->event_manager_ids)->orderBy('name')->get(),
            'eventManagerSearchResults' => $this->eventManagerSearchResults(),
            'existingEventManagers' => $existingEventManagers,
        ]);
    }
}
