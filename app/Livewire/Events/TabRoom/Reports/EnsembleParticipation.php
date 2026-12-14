<?php

declare(strict_types=1);

namespace App\Livewire\Events\TabRoom\Reports;

use App\Enums\CandidateStatus;
use App\Models\Candidate;
use App\Models\Ensemble;
use App\Models\User;
use App\Models\Version;
use App\Services\EnsembleCutoffService;
use App\Services\TabRoomReportService;
use App\Services\VersionRoleAssignmentService;
use App\Support\Reports\EnsembleParticipationColumns;
use App\Support\Reports\TabRoomReportCache;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Tab Room Module.docx's "Ensemble Participation" report: every accepted
 * member of one Ensemble, with contact info for rehearsal/logistics use.
 * Also the Rehearsal Manager's page: they see only the Ensembles they cover
 * (rehearsal_manager_ensembles), and only from Close until the Rehearsal
 * date ends. Once the Version is Closed, a member's status can be moved
 * between the post-selection states (Accepted, Declined, Withdrew, Removed).
 */
#[Layout('components.layouts.app')]
class EnsembleParticipation extends Component
{
    public Version $version;

    #[Url]
    public ?int $ensembleId = null;

    public function mount(Version $version, VersionRoleAssignmentService $roles): void
    {
        abort_unless($roles->canViewEnsembleParticipation($this->user(), $version), 403);

        $this->version = $version;

        if ($this->selectedEnsemble($roles) === null) {
            $this->ensembleId = null;
        }

        $ensembles = $this->visibleEnsembles($roles);

        if ($this->ensembleId === null && $ensembles->count() === 1) {
            $this->ensembleId = $ensembles->first()->id;
        }
    }

    public function setStatus(int $candidateId, string $status, VersionRoleAssignmentService $roles): void
    {
        $newStatus = CandidateStatus::tryFrom($status);
        abort_unless($newStatus !== null && in_array($newStatus, CandidateStatus::postSelectionStates(), true), 400);

        $ensemble = $this->selectedEnsemble($roles);
        abort_unless($ensemble !== null && $roles->canChangeParticipantStatus($this->user(), $this->version, $ensemble), 403);

        $candidate = Candidate::where('version_id', $this->version->id)
            ->where('accepted_ensemble_id', $ensemble->id)
            ->whereIn('status', CandidateStatus::postSelectionStates())
            ->with('student.user')
            ->findOrFail($candidateId);

        if ($candidate->getRawOriginal('status') === $newStatus->value) {
            return;
        }

        $candidate->update(['status' => $newStatus->value]);
        TabRoomReportCache::forget($this->version);

        Flux::toast("{$candidate->student->user->name} is now {$newStatus->label()}.", variant: 'success');
    }

    public function render(TabRoomReportService $reports, EnsembleCutoffService $cutoffs, VersionRoleAssignmentService $roles): View
    {
        $ensemble = $this->selectedEnsemble($roles);

        return view('livewire.events.tab-room.reports.ensemble-participation', [
            'ensembles' => $this->visibleEnsembles($roles),
            'rows' => $ensemble !== null ? $reports->ensembleParticipationRows($this->version, $ensemble, $cutoffs, includeLeft: true) : collect(),
            'extraColumns' => EnsembleParticipationColumns::for($this->version),
            'canOpenTabRoomReports' => $roles->canManageTabRoomReports($this->user(), $this->version),
            'canChangeStatus' => $ensemble !== null && $roles->canChangeParticipantStatus($this->user(), $this->version, $ensemble),
            'statusOptions' => CandidateStatus::postSelectionStates(),
        ]);
    }

    /**
     * The Version's Ensembles this user may see, in the Version's order.
     *
     * @return Collection<int, Ensemble>
     */
    private function visibleEnsembles(VersionRoleAssignmentService $roles): Collection
    {
        $allowed = $roles->ensembleParticipationEnsembleIds($this->user(), $this->version);

        return $this->version->ensembleOrder
            ->map(fn ($order) => $order->ensemble)
            ->filter(fn (?Ensemble $ensemble): bool => $ensemble !== null
                && ($allowed === null || in_array($ensemble->id, $allowed, true)))
            ->values();
    }

    private function selectedEnsemble(VersionRoleAssignmentService $roles): ?Ensemble
    {
        if ($this->ensembleId === null) {
            return null;
        }

        $allowed = $roles->ensembleParticipationEnsembleIds($this->user(), $this->version);

        if ($allowed !== null && ! in_array($this->ensembleId, $allowed, true)) {
            return null;
        }

        return Ensemble::where('event_id', $this->version->event_id)->find($this->ensembleId);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
