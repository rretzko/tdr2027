<?php

declare(strict_types=1);

namespace App\Livewire\Events;

use App\Enums\ApplicationType;
use App\Enums\AuditionType;
use App\Enums\EventStatus;
use App\Enums\PitchFileVisibility;
use App\Enums\ScoreOrder;
use App\Enums\UploadType;
use App\Models\Ensemble;
use App\Models\EnsembleGrade;
use App\Models\Event;
use App\Models\Version;
use App\Models\VoicePart;
use App\Services\Readiness\VersionReadiness;
use App\Services\VersionCloningService;
use App\Services\VersionRoleAssignmentService;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
class Show extends Component
{
    #[Locked]
    public Event $event;

    #[Url(as: 'tab')]
    public string $activeTab = 'versions';

    // Version creation
    public string $new_name = '';

    public string $new_short_name = '';

    public string $new_senior_class_of = '';

    // Ensemble creation/editing. Set only by openEditEnsemble(), never from
    // the browser: saveEnsemble() writes to whatever ensemble this names.
    #[Locked]
    public ?int $editingEnsembleId = null;

    public string $ens_name = '';

    public string $ens_short_name = '';

    public string $ens_abbreviation = '';

    /** @var array<int, list<int>> grades per ensemble id */
    public array $ens_grades = [];

    /** @var array<int, list<int>> voice_part ids per ensemble id */
    public array $ens_voice_parts = [];

    public function mount(Event $event, VersionRoleAssignmentService $service): void
    {
        abort_unless($service->canViewEvent(Auth::user(), $event), 403);

        $this->event = $event;
        $this->new_senior_class_of = (string) ((int) date('Y') + 1);
        $this->loadEnsembleData();
    }

    // --- Versions ---

    public function openAddVersion(): void
    {
        $latest = $this->latestVersion();

        $this->new_name = '';
        $this->new_short_name = '';
        $this->new_senior_class_of = (string) ($latest ? $latest->senior_class_of + 1 : (int) date('Y') + 1);
        $this->resetValidation(['new_name', 'new_short_name', 'new_senior_class_of']);
    }

    public function createVersion(VersionRoleAssignmentService $service, VersionCloningService $cloningService): void
    {
        abort_unless($service->canManageEvent(Auth::user(), $this->event), 403);

        $validated = $this->validate([
            'new_name' => ['required', 'string', 'max:255'],
            'new_short_name' => ['nullable', 'string', 'max:100'],
            'new_senior_class_of' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        $overrides = [
            'name' => $validated['new_name'],
            'short_name' => $validated['new_short_name'] ?: null,
            'senior_class_of' => (int) $validated['new_senior_class_of'],
        ];

        $latest = $this->latestVersion();

        if ($latest) {
            $version = $cloningService->cloneFrom($latest, $overrides, Auth::user());
        } else {
            $version = Version::create([
                ...$overrides,
                'event_id' => $this->event->id,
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
        }

        $service->inheritEventManagers(Auth::user(), $version, $latest);

        Flux::toast("{$version->name} has been created.");

        // An Event's first Version → the setup questions; a clone already
        // carries last year's answers forward, so it stays on this page.
        if ($latest === null) {
            $this->redirectRoute('events.versions.setup-questions', ['version' => $version->id], navigate: true);

            return;
        }

        // Flux's <flux:modal> Alpine component listens for a document-level
        // "modal-close" event carrying {name}, not "close-modal" — see
        // handleClose() in vendor/livewire/flux-pro/dist/flux.js.
        $this->dispatch('modal-close', name: 'add-version');
    }

    private function latestVersion(): ?Version
    {
        return $this->event->versions()->orderByDesc('senior_class_of')->first();
    }

    /**
     * Marks the first-visit spotlight tour as seen for this user — a single
     * flag covers every Event's Show page, mirroring
     * VersionDashboard::dismissOrientation(). Called from the client-side
     * tour engine (resources/views/livewire/events/show.blade.php) via a
     * hidden wire:click trigger when the tour finishes or is skipped; the
     * always-visible "Take a tour" button ignores this flag entirely.
     */
    public function dismissOrientation(): void
    {
        Auth::user()->update(['dismissed_event_orientation_at' => now()]);
    }

    // --- Ensembles ---

    public function openAddEnsemble(): void
    {
        $this->editingEnsembleId = null;
        $this->ens_name = '';
        $this->ens_short_name = '';
        $this->ens_abbreviation = '';
        $this->resetValidation(['ens_name', 'ens_short_name', 'ens_abbreviation']);
    }

    public function openEditEnsemble(int $id): void
    {
        $ensemble = $this->eventEnsemble($id);
        $this->editingEnsembleId = $ensemble->id;
        $this->ens_name = $ensemble->name;
        $this->ens_short_name = $ensemble->short_name ?? '';
        $this->ens_abbreviation = $ensemble->abbreviation ?? '';
        $this->resetValidation(['ens_name', 'ens_short_name', 'ens_abbreviation']);
    }

    public function saveEnsemble(VersionRoleAssignmentService $service): void
    {
        abort_unless($service->canManageEvent(Auth::user(), $this->event), 403);

        $validated = $this->validate([
            'ens_name' => ['required', 'string', 'max:255'],
            'ens_short_name' => ['nullable', 'string', 'max:100'],
            'ens_abbreviation' => ['nullable', 'string', 'max:20'],
        ]);

        $data = [
            'event_id' => $this->event->id,
            'name' => $validated['ens_name'],
            'short_name' => $validated['ens_short_name'] ?: null,
            'abbreviation' => $validated['ens_abbreviation'] ?: null,
        ];

        if ($this->editingEnsembleId === null) {
            $ensemble = Ensemble::create($data);
            $this->ens_grades[$ensemble->id] = [];
            $this->ens_voice_parts[$ensemble->id] = [];
            Flux::toast("{$ensemble->name} has been created.");
        } else {
            $ensemble = $this->eventEnsemble($this->editingEnsembleId);
            $ensemble->update($data);
            Flux::toast("{$ensemble->name} has been updated.");
        }

        // Flux's <flux:modal> Alpine component listens for a document-level
        // "modal-close" event carrying {name}, not "close-modal" — see
        // handleClose() in vendor/livewire/flux-pro/dist/flux.js.
        $this->dispatch('modal-close', name: 'edit-ensemble');
        $this->editingEnsembleId = null;
    }

    public function saveEnsembleGrades(int $ensembleId, VersionRoleAssignmentService $service): void
    {
        abort_unless($service->canManageEvent(Auth::user(), $this->event), 403);

        $this->validate([
            "ens_grades.{$ensembleId}" => ['array'],
            "ens_grades.{$ensembleId}.*" => ['integer', 'min:1', 'max:12'],
        ]);

        $ensembleId = $this->eventEnsemble($ensembleId)->id;

        EnsembleGrade::where('ensemble_id', $ensembleId)->delete();

        foreach ($this->ens_grades[$ensembleId] ?? [] as $grade) {
            EnsembleGrade::create(['ensemble_id' => $ensembleId, 'grade' => (int) $grade]);
        }

        Flux::toast('Grades saved.');
    }

    public function saveEnsembleVoiceParts(int $ensembleId, VersionRoleAssignmentService $service): void
    {
        abort_unless($service->canManageEvent(Auth::user(), $this->event), 403);

        $this->validate([
            "ens_voice_parts.{$ensembleId}" => ['array'],
            "ens_voice_parts.{$ensembleId}.*" => ['integer', 'exists:voice_parts,id'],
        ]);

        $ensemble = $this->eventEnsemble($ensembleId);
        $ensemble->voiceParts()->sync($this->ens_voice_parts[$ensembleId] ?? []);

        Flux::toast('Voice parts saved.');
    }

    /**
     * One of this Event's own ensembles. Every ensemble action takes an id
     * from the browser; looking it up by bare id let a manager of any Event
     * read, re-grade, re-voice or (via saveEnsemble(), which also writes
     * event_id) take over another Event's ensemble.
     */
    private function eventEnsemble(int $id): Ensemble
    {
        return $this->event->ensembles()->findOrFail($id);
    }

    public function render(VersionRoleAssignmentService $service, VersionReadiness $readiness): View
    {
        $ensembles = $this->event->ensembles()->with(['grades', 'voiceParts'])->get();
        $versions = $this->event->versions()->orderByDesc('senior_class_of')->get();

        return view('livewire.events.show', [
            'versions' => $versions,
            'ensembles' => $ensembles,
            'allVoiceParts' => VoicePart::ordered()->get(),
            'gradeOptions' => range(4, 12),
            'canManageEvent' => $service->canManageEvent(Auth::user(), $this->event),
            // Rooms/Scoring Rubric are version-scoped (Registration/Co-Registration
            // Manager included, per-Version) — distinct from canManageEvent above.
            'versionAuditionAccess' => $versions->mapWithKeys(
                fn (Version $version): array => [$version->id => $service->canManageAuditionEnvironment(Auth::user(), $version)],
            ),
            // Co-Registration Managers screen: Registration Manager only
            // (not Co-Registration Manager itself) — narrower than the
            // audition-environment access above.
            'versionCoRegAccess' => $versions->mapWithKeys(
                fn (Version $version): array => [$version->id => $service->canManageCoRegistrationManagers(Auth::user(), $version)],
            ),
            // Registration Manager Reporting Module (§5.10): same gate as
            // versionAuditionAccess above (Event Manager, or Registration/
            // Co-Registration Manager per-Version) — kept as its own map
            // since canManageReports() is its own named method.
            'versionReportsAccess' => $versions->mapWithKeys(
                fn (Version $version): array => [$version->id => $service->canManageReports(Auth::user(), $version)],
            ),
            // Tab Room Module: Event Manager, or "Tab Room Manager" held
            // specifically on this Version — its own gate, see
            // VersionRoleAssignmentService::canManageTabRoom().
            'versionTabRoomAccess' => $versions->mapWithKeys(
                fn (Version $version): array => [$version->id => $service->canManageTabRoom(Auth::user(), $version)],
            ),
            // Rehearsal button (Ensemble Participation): everyone who can open
            // it — Founder/Event Manager/Tab Room Manager any time, a
            // Rehearsal Manager only while the rehearsal window is open.
            'versionRehearsalAccess' => $versions->mapWithKeys(
                fn (Version $version): array => [$version->id => $service->canViewEnsembleParticipation(Auth::user(), $version)],
            ),
            // Web Registration button: everyone who can open the page —
            // full access (Event Manager / Web Registration Manager, §5.11)
            // plus Registration / Co-Registration Managers, who see only its
            // Registration History and Voice Part Audit tabs (canAuditVoiceParts()).
            'versionWebRegistrationAccess' => $versions->mapWithKeys(
                fn (Version $version): array => [$version->id => $service->canAuditVoiceParts(Auth::user(), $version)],
            ),
            // Setup-progress bar per Version (version-readiness.md) — skipped
            // for Closed Versions, whose setup no longer matters.
            // evaluateMany(): one batch of queries for all Versions, not ~35 each.
            'versionReadiness' => $readiness->evaluateMany($versions
                ->filter(fn (Version $version): bool => $version->getRawOriginal('status') !== EventStatus::Closed->value
                    && $service->canManageReadiness(Auth::user(), $version)))
                ->map(fn ($results) => $readiness->summary($results)),
        ]);
    }

    private function loadEnsembleData(): void
    {
        $ensembles = $this->event->ensembles()->with(['grades', 'voiceParts'])->get();

        foreach ($ensembles as $ensemble) {
            $this->ens_grades[$ensemble->id] = $ensemble->grades->pluck('grade')->map(fn ($g) => (int) $g)->all();
            $this->ens_voice_parts[$ensemble->id] = $ensemble->voiceParts->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
    }
}
