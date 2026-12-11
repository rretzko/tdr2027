<?php

declare(strict_types=1);

namespace App\Livewire\Events;

use App\Enums\CandidateStatus;
use App\Enums\VersionDateType;
use App\Models\Candidate;
use App\Models\Ensemble;
use App\Models\Version;
use App\Models\VersionAnalyticsSnapshot;
use App\Models\VersionDate;
use App\Models\VersionScorecardSnapshot;
use App\Models\VoicePart;
use App\Services\AdjudicationProgressService;
use App\Services\EnsembleCutoffService;
use App\Services\JudgeMeasuresService;
use App\Services\JudgeSurveySummaryService;
use App\Services\RegistrationTimingService;
use App\Services\SchoolRetentionService;
use App\Services\ScorecardSummaryService;
use App\Services\SelectionAnalysisService;
use App\Services\StudentReturnService;
use App\Services\VersionRoleAssignmentService;
use App\Services\VersionScorecardService;
use App\Support\Charts\EnsemblePieCharts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The Monday Morning Scorecard as a page: this moment's numbers (computed
 * live, same as the email) above weekly trend charts drawn from
 * VersionScorecardSnapshot rows, which only exist from the first Monday the
 * snapshot job ran — there's no backfill.
 */
#[Layout('components.layouts.app')]
class VersionScorecard extends Component
{
    public Version $version;

    /** summary | registration | adjudication | selection */
    #[Url(as: 'tab')]
    public string $tab = '';

    public function mount(Version $version, VersionRoleAssignmentService $roles): void
    {
        abort_unless($roles->canManageEvent(Auth::user(), $version->event), 403);

        $this->version = $version;

        if (! in_array($this->tab, ['summary', 'registration', 'adjudication', 'selection'], true)) {
            $this->tab = 'summary';
        }
    }

    /**
     * Recompute a live summary now instead of waiting out its cache.
     */
    public function refreshSummary(ScorecardSummaryService $summary): void
    {
        $summary->forVersion($this->version, fresh: true);
    }

    public function render(VersionScorecardService $scorecard, AdjudicationProgressService $adjudication, SchoolRetentionService $retention, JudgeSurveySummaryService $judgeSurvey, RegistrationTimingService $registrationTiming, SelectionAnalysisService $selection, EnsembleCutoffService $cutoffs, JudgeMeasuresService $judgeMeasures, StudentReturnService $studentReturn, ScorecardSummaryService $summary): View
    {
        $snapshots = $this->version->scorecardSnapshots()->orderBy('captured_on')->get();
        $deadline = $this->postmarkDeadline();

        $rows = $snapshots->map(fn (VersionScorecardSnapshot $snapshot): array => [
            'date' => Carbon::parse($snapshot->getRawOriginal('captured_on'))->toDateString(),
            ...$this->chartLabels(Carbon::parse($snapshot->getRawOriginal('captured_on')), $deadline),
            'invited_teachers' => $snapshot->invited_teachers,
            'obligated_teachers' => $snapshot->obligated_teachers,
            'registered_teachers' => $snapshot->registered_teachers,
            'invited_schools' => $snapshot->invited_schools,
            'obligated_schools' => $snapshot->obligated_schools,
            'registered_schools' => $snapshot->registered_schools,
            'eligible_students' => $snapshot->eligible_students,
            'engaged_students' => $snapshot->engaged_students,
            'registered_students' => $snapshot->registered_students,
            'fees_due' => $snapshot->registration_fees_due_cents / 100,
            'fees_paid' => $snapshot->registration_fees_paid_cents / 100,
            'fees_outstanding' => $snapshot->registration_fees_outstanding_cents / 100,
        ])->values()->all();

        $selectionAnalysis = $this->tab === 'selection' ? $selection->forVersion($this->version) : null;

        return view('livewire.events.version-scorecard', [
            'metrics' => $scorecard->metricsFor($this->version),
            'rows' => $rows,
            'deadline' => $deadline,
            'strandedPending' => $this->strandedPending(),
            // Only computed for the tab on screen; the tabs switch via wire:model.live.
            'summary' => $this->tab === 'summary' ? $summary->forVersion($this->version) : null,
            'progress' => $this->tab === 'adjudication' ? $adjudication->forVersion($this->version) : null,
            'judgeSurvey' => $this->tab === 'adjudication' ? $judgeSurvey->forVersion($this->version, withJudges: Auth::user()?->isFounder() === true) : null,
            'judgeMeasures' => $this->tab === 'adjudication' ? $judgeMeasures->forVersion($this->version) : [],
            'retention' => $this->tab === 'registration' ? $retention->forVersion($this->version) : null,
            'studentReturn' => $this->tab === 'registration' ? $studentReturn->forVersion($this->version) : null,
            'registrationTiming' => $this->tab === 'registration' ? $registrationTiming->forVersion($this->version) : null,
            'selection' => $selectionAnalysis,
            'borderlineStudents' => $this->borderlineStudents($selectionAnalysis),
            'hasAnalyticsSnapshot' => VersionAnalyticsSnapshot::where('version_id', $this->version->id)->exists(),
            'pieCharts' => $this->tab === 'selection' ? $this->pieCharts($cutoffs) : collect(),
        ]);
    }

    /**
     * Names and schools for the Selection tab's borderline band. The
     * analysis carries candidate ids only, since the Close snapshot stores
     * it and keeps no student names; the live tab looks them up here.
     *
     * @param  ?array<string, mixed>  $analysis
     * @return array<int, array{name: string, school: string}>
     */
    private function borderlineStudents(?array $analysis): array
    {
        $ids = collect($analysis['lines'] ?? [])->flatMap(fn (array $line): array => array_column($line['borderline'] ?? [], 'candidateId'))->unique();
        if ($ids->isEmpty()) {
            return [];
        }

        return Candidate::whereIn('id', $ids)
            ->with(['student.user', 'school'])
            ->get()
            ->mapWithKeys(fn (Candidate $candidate): array => [$candidate->id => [
                'name' => (string) $candidate->student->user->name,
                'school' => (string) $candidate->school->name,
            ]])
            ->all();
    }

    /**
     * The Selection tab's per-Ensemble pies: the same pies and Voice Part
     * colors as Ensemble Cut-offs' "Ensemble Breakdown" card.
     *
     * @return Collection<int, array{ensemble: Ensemble, total: int, slices: list<array{voicePart: VoicePart, count: int, percent: string, color: string, path: string, labelX: float, labelY: float, showLabel: bool, labelColor: string}>}>
     */
    private function pieCharts(EnsembleCutoffService $cutoffs): Collection
    {
        $counts = [];
        foreach ($cutoffs->acceptedCounts($this->version) as $row) {
            $counts[$row['ensemble']->id][$row['voice_part_id']] = $row['count'];
        }

        return EnsemblePieCharts::build(
            $this->version->ensembleOrder->map(fn ($order): Ensemble => $order->ensemble),
            $this->version->availableVoiceParts(),
            $counts,
        );
    }

    /**
     * Candidates still Pending once the Postmark Deadline has passed, grouped
     * by teacher. They can't be adjudicated, yet Engaged Students counts
     * them. Null before the deadline (or when none is set), when Pending is
     * just a step on the way to Registered.
     *
     * @return ?array{total: int, teachers: list<array{name: string, email: string, count: int}>}
     */
    private function strandedPending(): ?array
    {
        $deadlineAt = VersionDate::where('version_id', $this->version->id)
            ->where('date_type', VersionDateType::PostmarkDeadline)
            ->value('start_at');

        if ($deadlineAt === null || Carbon::parse($deadlineAt)->gt(Carbon::now())) {
            return null;
        }

        $candidates = Candidate::where('version_id', $this->version->id)
            ->where('status', CandidateStatus::Pending->value)
            ->with('teacher.user')
            ->get(['id', 'teacher_id']);

        $teachers = $candidates
            ->groupBy('teacher_id')
            ->map(function (Collection $group): array {
                $user = $group->first()?->teacher?->user;

                return [
                    'name' => $user === null ? 'Unknown teacher' : $user->name,
                    'email' => $user === null ? '' : $user->email,
                    'count' => $group->count(),
                ];
            })
            ->sortBy(fn (array $teacher): array => [-$teacher['count'], $teacher['name']])
            ->values()
            ->all();

        return ['total' => $candidates->count(), 'teachers' => $teachers];
    }

    /**
     * The Postmark Deadline as a display-timezone calendar day, or null when
     * the Version hasn't configured one.
     */
    private function postmarkDeadline(): ?Carbon
    {
        $startAt = VersionDate::where('version_id', $this->version->id)
            ->where('date_type', VersionDateType::PostmarkDeadline)
            ->value('start_at');

        // Re-parsed from its display-timezone date string so it's midnight in
        // the app timezone, same as captured_on — whole-day diffs between them.
        return $startAt === null ? null : Carbon::parse(Carbon::parse($startAt)->forDisplay()->toDateString());
    }

    /**
     * Pre-formatted strings, since Flux draws non-date x values as categorical
     * labels verbatim. With a deadline, the x label counts weeks down to it:
     * 0 is the snapshot whose Monday falls in the deadline's week (deadline
     * within the next 6 days), −1 the Monday before, +1 the Monday after.
     * U+2212 rather than a hyphen, which Flux's date sniffing would treat as a
     * date. Without a deadline it falls back to the snapshot's month and day.
     *
     * @return array{x: string, heading: string}
     */
    private function chartLabels(Carbon $capturedOn, ?Carbon $deadline): array
    {
        $date = $capturedOn->format('M j, Y');

        if ($deadline === null) {
            return ['x' => $capturedOn->format('M j'), 'heading' => $date];
        }

        $week = (int) ceil($deadline->diffInDays($capturedOn) / 7);
        $label = match (true) {
            $week < 0 => "\u{2212}".abs($week),
            $week > 0 => '+'.$week,
            default => '0',
        };

        return ['x' => $label, 'heading' => "Week {$label} · {$date}"];
    }
}
