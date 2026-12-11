<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\CandidateStatus;
use App\Enums\VersionDateType;
use App\Models\Candidate;
use App\Models\Version;
use App\Models\VersionDate;
use App\Support\ClassOfCalculator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Year-over-year student return for the Scorecard's Registration tab: of the
 * previous Version's registrants who could audition again (everyone but its
 * seniors), how many registered again, split by last year's outcome. In
 * v88 and v93 not-accepted students came back at about half the rate of
 * accepted ones, and nearly all of those who didn't come back were still on
 * a teacher's roster, so leaving was a choice rather than eligibility.
 *
 * The previous Version is the one SchoolRetentionService compares with:
 * the same event, the next-lower senior_class_of. "Registered" is
 * CandidateStatus::registrantStates() on both sides. Students are matched
 * by student id, so a student who changed schools still counts as back.
 */
final class StudentReturnService
{
    /** Last year's outcome groups, in display order. Declined counts as accepted, as in SelectionAnalysisService. */
    private const OUTCOME_GROUPS = [
        'accepted' => ['label' => 'Accepted', 'statuses' => [CandidateStatus::Accepted, CandidateStatus::Declined]],
        'notAccepted' => ['label' => 'Not accepted', 'statuses' => [CandidateStatus::NotAccepted]],
        'didNotFinish' => ['label' => 'No show or incomplete', 'statuses' => [CandidateStatus::NoShow, CandidateStatus::Incomplete]],
        'undecided' => ['label' => 'No result recorded', 'statuses' => [CandidateStatus::Registered, CandidateStatus::Adjudicated]],
    ];

    /** This year's statuses that count as a decided result, and the accepted ones among them. */
    private const DECIDED = [CandidateStatus::Accepted, CandidateStatus::Declined, CandidateStatus::NotAccepted, CandidateStatus::NoShow, CandidateStatus::Incomplete];

    private const ACCEPTED = [CandidateStatus::Accepted, CandidateStatus::Declined];

    /**
     * Null when the event has no earlier Version, or the earlier Version had
     * no registrants who could come back.
     *
     * @return ?array{
     *     prior: Version,
     *     final: bool,
     *     resultsReleased: bool,
     *     couldReturn: int,
     *     graduated: int,
     *     registered: int,
     *     registeredPercent: int,
     *     outcomes: list<array{key: string, label: string, students: int, registered: int, registeredPercent: int, onRosterOnly: int, notOnRoster: int, decided: int, acceptedAgain: int}>,
     *     grades: list<array{grade: ?int, accepted: array{students: int, registered: int}, notAccepted: array{students: int, registered: int}}>,
     *     current: array{registrants: int, returning: int, newSinceLastYear: int},
     * }
     */
    public function forVersion(Version $version, ?Carbon $now = null): ?array
    {
        $now ??= Carbon::now();

        $prior = Version::where('event_id', $version->event_id)
            ->where('senior_class_of', '<', $version->senior_class_of)
            ->orderByDesc('senior_class_of')
            ->first();
        if ($prior === null) {
            return null;
        }

        $registrantStates = $this->values(CandidateStatus::registrantStates());

        $priorRows = $this->withClassOf(
            Candidate::where('candidates.version_id', $prior->id)->whereIn('candidates.status', $registrantStates)
        );

        // A senior last year has graduated and can't come back, so they
        // aren't part of the return rate. A student with no class year on
        // record is kept, since nothing says they graduated.
        [$graduated, $eligible] = $priorRows->partition(
            fn (stdClass $row): bool => $row->class_of !== null && (int) $row->class_of <= $prior->senior_class_of
        );

        if ($eligible->isEmpty()) {
            return null;
        }

        $current = Candidate::where('version_id', $version->id)->toBase()->get(['student_id', 'status']);
        $currentByStudent = $current->keyBy('student_id');
        $registeredNow = $current->whereIn('status', $registrantStates)->pluck('student_id')->flip();

        $decided = array_flip($this->values(self::DECIDED));
        $accepted = array_flip($this->values(self::ACCEPTED));

        $outcomes = [];
        foreach (self::OUTCOME_GROUPS as $key => $group) {
            $rows = $eligible->whereIn('status', $this->values($group['statuses']));
            if ($rows->isEmpty()) {
                continue;
            }

            $back = $rows->filter(fn (stdClass $row): bool => $registeredNow->has($row->student_id));
            $onRosterOnly = $rows->filter(fn (stdClass $row): bool => ! $registeredNow->has($row->student_id) && $currentByStudent->has($row->student_id));
            $statusesNow = $back->map(fn (stdClass $row): string => (string) $currentByStudent[$row->student_id]->status);

            $outcomes[] = [
                'key' => $key,
                'label' => $group['label'],
                'students' => $rows->count(),
                'registered' => $back->count(),
                'registeredPercent' => $this->percent($back->count(), $rows->count()),
                'onRosterOnly' => $onRosterOnly->count(),
                'notOnRoster' => $rows->count() - $back->count() - $onRosterOnly->count(),
                'decided' => $statusesNow->filter(fn (string $status): bool => isset($decided[$status]))->count(),
                'acceptedAgain' => $statusesNow->filter(fn (string $status): bool => isset($accepted[$status]))->count(),
            ];
        }

        $registeredCount = $eligible->filter(fn (stdClass $row): bool => $registeredNow->has($row->student_id))->count();
        $priorStudentIds = $priorRows->pluck('student_id')->flip();
        $returning = $registeredNow->keys()->filter(fn (int $id): bool => $priorStudentIds->has($id))->count();

        return [
            'prior' => $prior,
            'final' => $this->deadlinePassed($version, $now),
            'resultsReleased' => $current->contains(fn (stdClass $row): bool => isset($decided[$row->status])),
            'couldReturn' => $eligible->count(),
            'graduated' => $graduated->count(),
            'registered' => $registeredCount,
            'registeredPercent' => $this->percent($registeredCount, $eligible->count()),
            'outcomes' => $outcomes,
            'grades' => $this->byGrade($eligible, $prior, $registeredNow),
            'current' => [
                'registrants' => $registeredNow->count(),
                'returning' => $returning,
                'newSinceLastYear' => $registeredNow->count() - $returning,
            ],
        ];
    }

    /**
     * Accepted and not-accepted students by their grade last year, with how
     * many registered again. Younger students turned away are the pipeline
     * an event loses for the most years.
     *
     * @param  Collection<int, stdClass>  $eligible
     * @param  Collection<int|string, int>  $registeredNow
     * @return list<array{grade: ?int, accepted: array{students: int, registered: int}, notAccepted: array{students: int, registered: int}}>
     */
    private function byGrade(Collection $eligible, Version $prior, Collection $registeredNow): array
    {
        $acceptedStatuses = $this->values(self::OUTCOME_GROUPS['accepted']['statuses']);
        $notAcceptedStatuses = $this->values(self::OUTCOME_GROUPS['notAccepted']['statuses']);

        $tally = fn (Collection $rows): array => [
            'students' => $rows->count(),
            'registered' => $rows->filter(fn (stdClass $row): bool => $registeredNow->has($row->student_id))->count(),
        ];

        return $eligible
            ->whereIn('status', [...$acceptedStatuses, ...$notAcceptedStatuses])
            ->groupBy(fn (stdClass $row): string => $row->class_of === null
                ? 'unknown'
                : (string) ClassOfCalculator::gradeFromClassOf((int) $row->class_of, (int) $prior->senior_class_of))
            ->map(fn (Collection $rows, string $grade): array => [
                'grade' => $grade === 'unknown' ? null : (int) $grade,
                'accepted' => $tally($rows->whereIn('status', $acceptedStatuses)),
                'notAccepted' => $tally($rows->whereIn('status', $notAcceptedStatuses)),
            ])
            ->sortBy(fn (array $row): int => $row['grade'] ?? PHP_INT_MAX)
            ->values()
            ->all();
    }

    /**
     * Candidates with the class year from their school_student row at the
     * candidate's school (the lowest, should a student have two).
     *
     * @param  Builder<Candidate>  $query
     * @return Collection<int, stdClass>
     */
    private function withClassOf($query): Collection
    {
        return $query->toBase()
            ->select('candidates.student_id', 'candidates.status')
            ->selectSub(
                DB::table('school_student')
                    ->whereColumn('school_student.student_id', 'candidates.student_id')
                    ->whereColumn('school_student.school_id', 'candidates.school_id')
                    ->selectRaw('MIN(class_of)'),
                'class_of'
            )
            ->get();
    }

    private function deadlinePassed(Version $version, Carbon $now): bool
    {
        $deadlineAt = VersionDate::where('version_id', $version->id)
            ->where('date_type', VersionDateType::PostmarkDeadline)
            ->value('start_at');

        return $deadlineAt !== null && Carbon::parse($deadlineAt)->lte($now);
    }

    private function percent(int $part, int $whole): int
    {
        return $whole === 0 ? 0 : (int) round(100 * $part / $whole);
    }

    /**
     * @param  list<CandidateStatus>  $statuses
     * @return list<string>
     */
    private function values(array $statuses): array
    {
        return array_map(fn (CandidateStatus $status): string => $status->value, $statuses);
    }
}
