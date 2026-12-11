<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AdjudicationEventType;
use App\Enums\JudgeStatus;
use App\Enums\JudgeType;
use App\Enums\ScoreOrder;
use App\Enums\VersionDateType;
use App\Models\AdjudicationEvent;
use App\Models\Candidate;
use App\Models\Recording;
use App\Models\RoomJudge;
use App\Models\Score;
use App\Models\ScoreCategory;
use App\Models\Teacher;
use App\Models\Version;
use App\Models\VersionDate;
use App\Models\VersionRoom;
use App\Support\Adjudication\JudgeSave;
use App\Support\Adjudication\ListeningEstimate;
use App\Support\Adjudication\PlaybackEvent;
use App\Support\Adjudication\SaveEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Live adjudication progress for the Scorecard's Adjudication tab: where
 * every Room and judge stands right now, and roughly how much work is left.
 *
 * Timing is derived from scores timestamps alone. Adjudicate::save() writes
 * a judge's whole rubric for one Candidate in a single request, so the
 * earliest created_at of a (judge, candidate) pair is one "save event", and
 * the gap between a judge's consecutive save events approximates the time
 * spent on a Candidate. A gap longer than SITTING_BREAK_SECONDS starts a new
 * sitting; only in-sitting gaps feed the pace.
 *
 * A judge working by category on the Adjudicate page saves one category at
 * a time, so a sheet is built from several saves (JudgeSave::$saves). Pace
 * and sittings use every save, with each gap scaled up to a whole sheet
 * (gap × factors in the rubric / factors in that save), and listening is
 * measured per save against that save's recordings only. Working by
 * student there is one save per sheet, so the numbers are unchanged.
 * Progress still counts full sheets, so a judge working by category shows
 * few completed until their last category.
 */
final class AdjudicationProgressService
{
    public const SITTING_BREAK_SECONDS = 1200;

    /** A judge with less than this share of their Room scored has only sampled it. */
    public const JUST_STARTED_RATIO = 0.10;

    /** A started-but-unfinished judge quiet for this long is flagged idle. */
    public const IDLE_HOURS = 48;

    /** A just-started judge who scored within this many hours is left alone — they're working. */
    public const RECENT_HOURS = 24;

    /** The recent scoring rate looks back at most this far... */
    public const RATE_WINDOW_HOURS = 72;

    /** ...and never over less than this, so a busy first hour doesn't project a sprint. */
    private const MIN_RATE_SPAN_HOURS = 24;

    /** A recent rate at or above this share of the needed rate is "at risk" rather than "behind". */
    public const AT_RISK_RATIO = 0.75;

    /** A save made before this share of the Candidate's recordings had played is a short listen. */
    public const SHORT_LISTEN_RATIO = 0.75;

    /** Full score sheets a judge needs in a Room before their halo measure is shown. */
    public const HALO_MIN_SHEETS = 10;

    /** An average inter-factor correlation at or above this reads as one overall impression. */
    public const HALO_HIGH = 0.80;

    /** Candidates heard in two Rooms needed before the Rooms' agreement is summarized. */
    public const AGREEMENT_MIN_CANDIDATES = 10;

    /** A candidate whose percentiles in two Rooms differ by at least this many points is listed. */
    public const AGREEMENT_GAP_PERCENTILE = 50;

    /** In-sitting gaps needed before a judge's own pace is trusted over the Version's. */
    private const MIN_PACE_SAMPLES = 3;

    /** Categories first saved this close together came from one Save Scores. */
    private const SAME_SAVE_SECONDS = 5;

    public function __construct(private AdjudicationService $adjudication) {}

    /**
     * @return array{
     *     window: array{start: ?Carbon, end: ?Carbon, status: string, daysLeft: ?int},
     *     totals: array{expected: int, completed: int, percent: int, candidates: int, candidatesComplete: int, judges: int, judgesComplete: int, judgesNotStarted: int, judgesNeedingAttention: int, paceSeconds: ?int, remainingMinutes: ?int},
     *     schedule: array{status: string, remaining: int, neededPerDay: ?int, recentPerDay: ?int, rateDays: ?int, projectedFinish: ?Carbon},
     *     rooms: list<array{room: VersionRoom, candidates: int, candidatesComplete: int, expected: int, completed: int, percent: int, flag: ?string, judgesNotStarted: int, judges: list<array<string, mixed>>}>,
     *     listeningTracked: bool,
     *     agreement: array{candidates: int, r: ?float, gaps: list<array{candidate: Candidate, gap: int, rooms: list<array{name: string, percentile: int, mean: float, judges: int, of: int}>}>},
     *     daily: list<array{date: string, x: string, heading: string, saves: int}>,
     * }
     */
    public function forVersion(Version $version, ?Carbon $now = null): array
    {
        $now ??= Carbon::now();
        $window = $this->window($version, $now);

        $rooms = VersionRoom::where('version_id', $version->id)
            ->with(['voiceParts', 'roomJudges.user', 'scoreCategories.scoreFactors'])
            ->orderBy('order_by')
            ->orderBy('id')
            ->get();

        $pairs = $this->savePairs($version);
        $versionPace = $this->medianPace($pairs, $this->judgeFactorCounts($rooms));
        $rateSince = $this->rateSince($window, $now);
        $playback = $this->playbackEvents($version, $pairs);
        $factorScores = $this->factorScores($version);
        $recordingLengths = $playback === [] ? [] : $this->recordingLengths($version);

        $judgeTeachers = $this->judgeTeachers($rooms);
        $higherIsBetter = $version->getRawOriginal('score_order') === ScoreOrder::Desc->value;

        $roomRows = $rooms->map(fn (VersionRoom $room): array => $this->roomRow($room, $pairs, $playback, $recordingLengths, $versionPace, $now, $window['status'], $rateSince, $judgeTeachers, $higherIsBetter, $factorScores))->values();
        $completedSince = (int) $roomRows->sum('completedSince');
        $agreement = $this->agreement($roomRows->all(), $higherIsBetter);
        $roomRows = $roomRows->map(function (array $room): array {
            unset($room['completedSince'], $room['candidateMeans'], $room['candidateJudges'], $room['scoringJudges'], $room['candidateModels']);

            return $room;
        });

        $judgeRows = $roomRows->flatMap(fn (array $room): array => $room['judges'])->filter(fn (array $judge): bool => $judge['scoring']);
        $expected = (int) $roomRows->sum('expected');
        $completed = (int) $roomRows->sum('completed');
        $remainingMinutes = $judgeRows->sum(fn (array $judge): int => $judge['remainingMinutes'] ?? 0);

        return [
            'window' => $window,
            'totals' => [
                'expected' => $expected,
                'completed' => $completed,
                'percent' => $this->percent($completed, $expected),
                'candidates' => (int) $roomRows->sum('candidates'),
                'candidatesComplete' => (int) $roomRows->sum('candidatesComplete'),
                'judges' => $judgeRows->count(),
                'judgesComplete' => $judgeRows->where('status', 'complete')->count(),
                'judgesNotStarted' => $judgeRows->where('status', 'not_started')->count(),
                'judgesNeedingAttention' => $judgeRows->filter(fn (array $judge): bool => $judge['needsAttention'])->count(),
                'paceSeconds' => $versionPace,
                'remainingMinutes' => $versionPace === null ? null : (int) $remainingMinutes,
            ],
            'schedule' => $this->schedule($window, $expected, $expected - $completed, $completedSince, $rateSince, $now),
            'rooms' => $roomRows->all(),
            'listeningTracked' => $playback !== [],
            'daily' => $this->daily($pairs, $window),
            'agreement' => $agreement,
        ];
    }

    /**
     * Start of the span the recent scoring rate is measured over: the last
     * RATE_WINDOW_HOURS, but no earlier than the window opening and never
     * shorter than MIN_RATE_SPAN_HOURS. Null when no projection applies.
     *
     * @param  array{start: ?Carbon, end: ?Carbon, status: string, daysLeft: ?int}  $window
     */
    private function rateSince(array $window, Carbon $now): ?Carbon
    {
        if ($window['status'] !== 'open' || $window['start'] === null || $window['end'] === null) {
            return null;
        }

        $since = $now->copy()->subHours(self::RATE_WINDOW_HOURS)->max($window['start']);

        return $since->min($now->copy()->subHours(self::MIN_RATE_SPAN_HOURS));
    }

    /**
     * Will the open window finish at the recent pace? Compares the judge
     * scorings needed per day until the window closes with the scorings
     * completed per day over the recent span.
     *
     * @param  array{start: ?Carbon, end: ?Carbon, status: string, daysLeft: ?int}  $window
     * @return array{status: string, remaining: int, neededPerDay: ?int, recentPerDay: ?int, rateDays: ?int, projectedFinish: ?Carbon}
     */
    private function schedule(array $window, int $expected, int $remaining, int $completedSince, ?Carbon $rateSince, Carbon $now): array
    {
        $empty = ['remaining' => $remaining, 'neededPerDay' => null, 'recentPerDay' => null, 'rateDays' => null, 'projectedFinish' => null];

        if ($expected > 0 && $remaining === 0) {
            return ['status' => 'complete', ...$empty];
        }

        if ($expected === 0 || $rateSince === null || $window['end'] === null) {
            return ['status' => 'not_applicable', ...$empty];
        }

        $daysLeft = max($now->diffInSeconds($window['end']) / 86400, 1 / 24);
        $spanDays = $rateSince->diffInSeconds($now) / 86400;
        $needed = $remaining / $daysLeft;
        $recent = $completedSince / $spanDays;

        $status = match (true) {
            $recent >= $needed => 'on_track',
            $recent >= $needed * self::AT_RISK_RATIO => 'at_risk',
            default => 'behind',
        };

        return [
            'status' => $status,
            'remaining' => $remaining,
            'neededPerDay' => (int) ceil($needed),
            'recentPerDay' => (int) round($recent),
            'rateDays' => max(1, (int) round($spanDays)),
            'projectedFinish' => $recent > 0 ? $now->copy()->addSeconds((int) ceil($remaining / $recent * 86400)) : null,
        ];
    }

    /**
     * @return array{start: ?Carbon, end: ?Carbon, status: string, daysLeft: ?int}
     */
    private function window(Version $version, Carbon $now): array
    {
        $date = VersionDate::where('version_id', $version->id)
            ->where('date_type', VersionDateType::Adjudication)
            ->first();

        $start = $date?->start_at === null ? null : Carbon::parse($date->getRawOriginal('start_at'));
        $end = $date?->end_at === null ? null : Carbon::parse($date->getRawOriginal('end_at'));

        $status = match (true) {
            $start === null => 'unscheduled',
            $now->lt($start) => 'upcoming',
            $end !== null && $now->gt($end) => 'closed',
            default => 'open',
        };

        $daysLeft = $end === null || $status === 'closed' ? null : (int) ceil($now->diffInHours($end) / 24);

        return ['start' => $start, 'end' => $end, 'status' => $status, 'daysLeft' => $daysLeft];
    }

    /**
     * One row per (judge, candidate) with any score in this Version.
     *
     * @return Collection<int, JudgeSave>
     */
    private function savePairs(Version $version): Collection
    {
        $saves = $this->saveEvents($version);

        return Score::where('version_id', $version->id)
            ->select(
                'judge_id',
                'candidate_id',
                DB::raw('count(*) as cnt'),
                DB::raw('min(created_at) as first_at'),
                DB::raw('max(updated_at) as last_at'),
                DB::raw('sum(score) as total'),
            )
            ->groupBy('judge_id', 'candidate_id')
            ->toBase()
            ->get()
            ->map(fn (object $row): JudgeSave => new JudgeSave(
                judgeId: (int) $row->judge_id,
                candidateId: (int) $row->candidate_id,
                factorsEntered: (int) $row->cnt,
                firstAt: Carbon::parse($row->first_at),
                lastAt: Carbon::parse($row->last_at),
                total: (int) $row->total,
                saves: $saves[$row->judge_id.':'.$row->candidate_id] ?? [],
            ));
    }

    /**
     * Each (judge, candidate) sheet's separate saves, keyed "judgeId:candidateId":
     * the first save time of each category, with categories first saved
     * within SAME_SAVE_SECONDS of each other merged into one save.
     *
     * @return array<string, list<SaveEvent>>
     */
    private function saveEvents(Version $version): array
    {
        $rows = Score::where('version_id', $version->id)
            ->select('judge_id', 'candidate_id', 'score_category_id', DB::raw('count(*) as cnt'), DB::raw('min(created_at) as first_at'))
            ->groupBy('judge_id', 'candidate_id', 'score_category_id')
            ->toBase()
            ->get();

        // key => list of [at, factors, category id]
        $byPair = [];
        foreach ($rows as $row) {
            $at = strtotime((string) $row->first_at);
            if ($at === false) {
                continue;
            }
            $byPair[$row->judge_id.':'.$row->candidate_id][] = [$at, (int) $row->cnt, (int) $row->score_category_id];
        }

        $events = [];
        foreach ($byPair as $key => $categories) {
            usort($categories, fn (array $a, array $b): int => $a[0] <=> $b[0]);

            $merged = [];
            foreach ($categories as [$at, $factors, $categoryId]) {
                $last = count($merged) - 1;
                if ($last >= 0 && $at - $merged[$last]['last'] <= self::SAME_SAVE_SECONDS) {
                    $merged[$last]['factors'] += $factors;
                    $merged[$last]['categoryIds'][] = $categoryId;
                    $merged[$last]['last'] = $at;
                } else {
                    $merged[] = ['at' => $at, 'last' => $at, 'factors' => $factors, 'categoryIds' => [$categoryId]];
                }
            }

            $events[$key] = array_map(fn (array $save): SaveEvent => new SaveEvent($save['at'], $save['factors'], $save['categoryIds']), $merged);
        }

        return $events;
    }

    /**
     * judge id => their Room's rubric size in factors.
     *
     * @param  Collection<int, VersionRoom>  $rooms
     * @return array<int, int>
     */
    private function judgeFactorCounts(Collection $rooms): array
    {
        $counts = [];
        foreach ($rooms as $room) {
            $factorCount = (int) $room->scoreCategories->sum(fn (ScoreCategory $category): int => $category->scoreFactors->count());
            foreach ($room->roomJudges as $judge) {
                $counts[(int) $judge->id] = $factorCount;
            }
        }

        return $counts;
    }

    /**
     * Gaps between a judge's consecutive saves, as [raw seconds, seconds
     * scaled to a whole sheet]. The raw gap decides whether it's a break
     * between sittings; the scaled one feeds the pace.
     *
     * @param  Collection<int, JudgeSave>  $pairs  one judge's sheets
     * @return Collection<int, array{0: int, 1: int}>
     */
    private function saveGaps(Collection $pairs, int $factorCount): Collection
    {
        $saves = $pairs
            ->flatMap(fn (JudgeSave $pair): array => $pair->saves !== [] ? $pair->saves : [new SaveEvent($pair->firstAt->getTimestamp(), $pair->factorsEntered, [])])
            ->sortBy('at')
            ->values();

        return $saves->sliding(2)->map(function (Collection $pair) use ($factorCount): array {
            $gap = $pair->last()->at - $pair->first()->at;
            $factors = $pair->last()->factors;
            $scaled = $factorCount > 0 && $factors > 0 && $factors < $factorCount ? (int) round($gap * $factorCount / $factors) : $gap;

            return [$gap, $scaled];
        })->values();
    }

    /**
     * The Version's tracked Adjudicate-page activity, keyed "judgeId:candidateId".
     *
     * Only events up to a judge's first save on a Candidate (of each
     * category, working by category) can affect how much they heard before
     * scoring, so everything else — replays after
     * saving, review passes, Candidates not yet scored — is skipped before
     * any object is built. That filter runs here rather than as a SQL join
     * against scores: without an index on (room_judge_id, candidate_id,
     * created_at), MariaDB plans that join as a nested loop over each
     * judge's whole history and took ~10s on an all-state-sized Version.
     * Ordering by the (version_id, room_judge_id, created_at) index keeps
     * each pair's events chronological without a sort.
     *
     * @param  Collection<int, JudgeSave>  $pairs
     * @return array<string, list<PlaybackEvent>>
     */
    private function playbackEvents(Version $version, Collection $pairs): array
    {
        $firstSaves = [];
        foreach ($pairs as $pair) {
            $firstSaves[$pair->judgeId.':'.$pair->candidateId] = $pair->lastSaveAt();
        }

        if ($firstSaves === []) {
            return [];
        }

        $rows = AdjudicationEvent::where('version_id', $version->id)
            ->orderBy('room_judge_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->toBase()
            ->get(['room_judge_id', 'candidate_id', 'recording_id', 'event', 'position_seconds', 'created_at']);

        $events = [];
        foreach ($rows as $row) {
            $key = $row->room_judge_id.':'.$row->candidate_id;
            $at = strtotime((string) $row->created_at);

            if ($at === false || ! isset($firstSaves[$key]) || $at > $firstSaves[$key]) {
                continue;
            }

            $events[$key][] = new PlaybackEvent(
                event: AdjudicationEventType::from($row->event),
                recordingId: $row->recording_id === null ? null : (int) $row->recording_id,
                positionSeconds: $row->position_seconds === null ? null : (int) $row->position_seconds,
                at: $at,
            );
        }

        return $events;
    }

    /**
     * Known lengths of the Version's approved recordings, by Candidate, in
     * one query. Each Room keeps the ones whose file_type matches one of its
     * score categories — the same rule as AdjudicationService::recordingsForCandidate().
     *
     * @return array<int, list<array{id: int, type: string, seconds: int}>>
     */
    private function recordingLengths(Version $version): array
    {
        $rows = Recording::where('version_id', $version->id)
            ->whereNotNull('approved_at')
            ->whereNotNull('approved_by')
            ->where('duration_seconds', '>', 0)
            ->toBase()
            ->get(['id', 'candidate_id', 'file_type', 'duration_seconds']);

        $lengths = [];
        foreach ($rows as $row) {
            $lengths[(int) $row->candidate_id][] = [
                'id' => (int) $row->id,
                'type' => strtolower(trim((string) $row->file_type)),
                'seconds' => (int) $row->duration_seconds,
            ];
        }

        return $lengths;
    }

    /**
     * @param  Collection<int, JudgeSave>  $pairs
     * @param  array<string, list<PlaybackEvent>>  $playback
     * @param  array<int, list<array{id: int, type: string, seconds: int}>>  $recordingLengths
     * @param  Collection<int, Teacher>  $judgeTeachers  keyed by user_id
     * @param  array<int, array<int, array<int, int>>>  $factorScores  judge id => candidate id => factor id => score
     * @return array{room: VersionRoom, candidates: int, candidatesComplete: int, expected: int, completed: int, completedSince: int, candidateMeans: array<int, float>, candidateJudges: array<int, int>, scoringJudges: int, candidateModels: Collection<int, Candidate>, percent: int, flag: ?string, judgesNotStarted: int, judges: list<array<string, mixed>>}
     */
    private function roomRow(VersionRoom $room, Collection $pairs, array $playback, array $recordingLengths, ?int $versionPace, Carbon $now, string $windowStatus, ?Carbon $rateSince, Collection $judgeTeachers, bool $higherIsBetter, array $factorScores): array
    {
        $candidates = $this->adjudication->candidatesForRoom($room);
        $candidateIds = $candidates->pluck('id')->flip();

        // The rubric is eager-loaded with the Rooms; AdjudicationService::factorCount()
        // would query it again for every Room.
        $factorCount = (int) $room->scoreCategories->sum(fn (ScoreCategory $category): int => $category->scoreFactors->count());
        $categoryNames = $room->scoreCategories
            ->mapWithKeys(fn (ScoreCategory $category): array => [strtolower(trim($category->description)) => (int) $category->id])
            ->all();

        // candidate id => category id => recording id => length, for this Room's recordings of each Candidate.
        $durations = [];
        foreach ($candidateIds->keys() as $candidateId) {
            foreach ($recordingLengths[$candidateId] ?? [] as $recording) {
                if (isset($categoryNames[$recording['type']])) {
                    $durations[$candidateId][$categoryNames[$recording['type']]][$recording['id']] = $recording['seconds'];
                }
            }
        }
        $candidateCount = $candidateIds->count();

        // Each of this Room's judges' full-rubric totals: judge id => candidate id => total.
        // Limited to this Room's judges, since a Candidate heard in two Rooms
        // also has pairs from the other Room's judges on a different rubric.
        $roomJudgeIds = $room->roomJudges->pluck('id')->flip();
        $completeTotals = [];
        foreach ($pairs as $pair) {
            if ($factorCount > 0 && $pair->factorsEntered >= $factorCount && $candidateIds->has($pair->candidateId) && $roomJudgeIds->has($pair->judgeId)) {
                $completeTotals[$pair->judgeId][$pair->candidateId] = $pair->total;
            }
        }

        $judges = $room->roomJudges
            ->sortBy(fn (RoomJudge $judge): int => $this->judgeTypeRank($judge->getRawOriginal('judge_type')))
            ->values()
            ->map(fn (RoomJudge $judge): array => [...$this->judgeRow(
                $judge,
                $pairs->where('judgeId', $judge->id)->filter(fn (JudgeSave $pair): bool => $candidateIds->has($pair->candidateId))->values(),
                $candidateCount,
                $factorCount,
                $versionPace,
                $now,
                $rateSince,
                $playback,
                $durations,
            ),
                'ownStudents' => $this->ownStudents($judge, $judgeTeachers->get($judge->user_id), $candidates, $completeTotals, $higherIsBetter),
                'halo' => $this->halo($factorScores[$judge->id] ?? [], $candidateIds->all(), $room),
            ]);

        $scoring = $judges->filter(fn (array $judge): bool => $judge['scoring']);

        // A Candidate is complete in this Room once every scoring judge has
        // entered the full rubric for them.
        $completeByCandidate = $scoring
            ->flatMap(fn (array $judge): array => $judge['completedCandidateIds'])
            ->countBy();
        $candidatesComplete = $scoring->isEmpty()
            ? 0
            : $completeByCandidate->filter(fn (int $count): bool => $count === $scoring->count())->count();

        $expected = $candidateCount * $scoring->count();
        $completed = (int) $scoring->sum('completed');

        // Room-level stalls only matter once judges are expected to be working:
        // "stalled" = no scoring judge has begun; "uneven" = some have, but no
        // candidate can be fully scored until the rest do.
        $notStarted = $scoring->where('status', 'not_started')->count();
        $flag = match (true) {
            ! in_array($windowStatus, ['open', 'closed'], true), $notStarted === 0 => null,
            $notStarted === $scoring->count() => 'stalled',
            default => 'uneven',
        };

        return [
            'room' => $room,
            'candidates' => $candidateCount,
            'candidatesComplete' => $candidatesComplete,
            'expected' => $expected,
            'completed' => $completed,
            'completedSince' => (int) $scoring->sum('completedSince'),
            'candidateMeans' => $this->candidateMeans($completeTotals),
            // How many judges' full sheets each mean rests on, so a gap row
            // can say "1 of 3 judges" while the Room is still scoring.
            'candidateJudges' => array_count_values(array_merge(...array_map(array_keys(...), array_values($completeTotals)))),
            'scoringJudges' => $scoring->count(),
            'candidateModels' => $candidates->keyBy('id'),
            'percent' => $this->percent($completed, $expected),
            'flag' => $flag,
            'judgesNotStarted' => $notStarted,
            'judges' => $judges->map(function (array $judge): array {
                unset($judge['completedCandidateIds'], $judge['completedSince']);

                return $judge;
            })->all(),
        ];
    }

    /**
     * @param  Collection<int, JudgeSave>  $pairs
     * @param  array<string, list<PlaybackEvent>>  $playback
     * @param  array<int, array<int, array<int, int>>>  $durations  candidate id => category id => recording id => length
     * @return array<string, mixed>
     */
    private function judgeRow(RoomJudge $judge, Collection $pairs, int $candidateCount, int $factorCount, ?int $versionPace, Carbon $now, ?Carbon $rateSince, array $playback, array $durations): array
    {
        $judgeType = JudgeType::from($judge->getRawOriginal('judge_type'));
        $judgeStatus = JudgeStatus::from($judge->getRawOriginal('status'));

        // Monitors don't score, and an exempted judge isn't expected to.
        $scoring = $judgeType !== JudgeType::Monitor && $judgeStatus !== JudgeStatus::Exempt;

        $completedPairs = $factorCount === 0 ? collect() : $pairs->filter(fn (JudgeSave $pair): bool => $pair->factorsEntered >= $factorCount);
        $completed = $completedPairs->count();
        // Share of the rubric entered across the roster, so a judge working
        // by category — few full sheets until their last category — isn't
        // taken for one who has only sampled the Room.
        $entered = (int) $pairs->sum(fn (JudgeSave $pair): int => min($pair->factorsEntered, $factorCount));
        $partial = $pairs->count() - $completed;

        $saves = $pairs->pluck('firstAt')->sort()->values();
        $gaps = $this->saveGaps($pairs, $factorCount);
        $inSitting = $gaps->filter(fn (array $gap): bool => $gap[0] <= self::SITTING_BREAK_SECONDS)->map(fn (array $gap): int => $gap[1])->values();
        $sittings = $saves->isEmpty() ? 0 : $gaps->filter(fn (array $gap): bool => $gap[0] > self::SITTING_BREAK_SECONDS)->count() + 1;

        $ownPace = $inSitting->count() >= self::MIN_PACE_SAMPLES ? $this->median($inSitting->all()) : null;
        $pace = $ownPace ?? $versionPace;
        $remaining = max(0, $candidateCount - $completed);
        $lastActivity = $pairs->max('lastAt');

        $status = match (true) {
            ! $scoring => 'not_scoring',
            $candidateCount === 0 => 'no_candidates',
            $remaining === 0 => 'complete',
            $pairs->isEmpty() => 'not_started',
            $entered < $candidateCount * $factorCount * self::JUST_STARTED_RATIO => 'just_started',
            default => 'in_progress',
        };

        $idle = in_array($status, ['just_started', 'in_progress'], true)
            && $lastActivity instanceof Carbon
            && $lastActivity->lt($now->copy()->subHours(self::IDLE_HOURS));

        // A judge with only a few candidates done who scored recently is
        // working through their Room, not stuck — don't nudge them yet.
        $recentlyActive = $lastActivity instanceof Carbon && $lastActivity->gte($now->copy()->subHours(self::RECENT_HOURS));

        // One measure per save, against that save's recordings only, so a
        // judge working by category isn't counted as stopping the Solo
        // early when they saved Scales.
        $heard = $pairs
            ->flatMap(fn (JudgeSave $pair): array => $this->heardPerSave($pair, $playback[$judge->id.':'.$pair->candidateId] ?? [], $durations[$pair->candidateId] ?? []))
            ->filter(fn (?float $ratio): bool => $ratio !== null)
            ->values();

        return [
            'judge' => $judge,
            'name' => $judge->user->name,
            'email' => $judge->user->email,
            'type' => $judgeType->label(),
            'scoring' => $scoring,
            'status' => $status,
            'idle' => $idle,
            'needsAttention' => $scoring && ($status === 'not_started' || ($status === 'just_started' && ! $recentlyActive) || $idle),
            'completed' => $completed,
            'partial' => $partial,
            'remaining' => $scoring ? $remaining : 0,
            'percent' => $this->percent($completed, $candidateCount),
            'sittings' => $sittings,
            'paceSeconds' => $ownPace,
            'paceIsEstimate' => $ownPace === null,
            'remainingMinutes' => $scoring && $pace !== null && $remaining > 0 ? (int) ceil($remaining * $pace / 60) : null,
            'listening' => [
                'measured' => $heard->count(),
                'heardPercent' => $heard->isEmpty() ? null : (int) floor((float) $heard->avg() * 100),
                'short' => $heard->filter(fn (float $ratio): bool => $ratio < self::SHORT_LISTEN_RATIO)->count(),
            ],
            'firstActivity' => $saves->first(),
            'lastActivity' => $lastActivity,
            'completedCandidateIds' => $completedPairs->pluck('candidateId')->all(),
            'completedSince' => $scoring && $rateSince !== null
                ? $completedPairs->filter(fn (JudgeSave $pair): bool => $pair->firstAt->gte($rateSince))->count()
                : 0,
        ];
    }

    /**
     * Each Room judge's Teacher record (when they have one), keyed by user_id,
     * with the schools they actively and verifiably teach at: the same
     * school_teacher gate as student access.
     *
     * @param  Collection<int, VersionRoom>  $rooms
     * @return Collection<int, Teacher>
     */
    private function judgeTeachers(Collection $rooms): Collection
    {
        $userIds = $rooms->flatMap(fn (VersionRoom $room): Collection => $room->roomJudges->pluck('user_id'))->unique()->values();

        if ($userIds->isEmpty()) {
            return collect();
        }

        return Teacher::whereIn('user_id', $userIds)
            ->with(['schools' => function ($query): void {
                $query->wherePivot('is_active', true)->whereNotNull('school_teacher.verified_at');
            }])
            ->get()
            ->keyBy('user_id');
    }

    /**
     * Candidates in this Room taught by the judge ("own teacher") or enrolled
     * at a school the judge teaches at ("same school"), and how the judge's
     * totals for them compare with their co-judges' totals for the same
     * candidates. Lean is in rubric points, positive when the judge was more
     * favorable than the co-judges' average, whichever way the Version scores.
     *
     * @param  Collection<int, Candidate>  $candidates
     * @param  array<int, array<int, int>>  $completeTotals  judge id => candidate id => total
     * @return array{count: int, ownTeacher: int, sameSchool: int, compared: int, lean: ?float}
     */
    private function ownStudents(RoomJudge $judge, ?Teacher $teacher, Collection $candidates, array $completeTotals, bool $higherIsBetter): array
    {
        if ($teacher === null) {
            return ['count' => 0, 'ownTeacher' => 0, 'sameSchool' => 0, 'compared' => 0, 'lean' => null];
        }

        $schoolIds = $teacher->schools->pluck('id')->map(fn (mixed $id): int => (int) $id)->flip();

        $relation = [];
        foreach ($candidates as $candidate) {
            if ((int) $candidate->teacher_id === (int) $teacher->id) {
                $relation[(int) $candidate->id] = 'teacher';
            } elseif ($schoolIds->has((int) $candidate->school_id)) {
                $relation[(int) $candidate->id] = 'school';
            }
        }

        $diffs = [];
        foreach (array_keys($relation) as $candidateId) {
            $mine = $completeTotals[$judge->id][$candidateId] ?? null;
            if ($mine === null) {
                continue;
            }

            $others = [];
            foreach ($completeTotals as $judgeId => $totals) {
                if ($judgeId !== $judge->id && isset($totals[$candidateId])) {
                    $others[] = $totals[$candidateId];
                }
            }
            if ($others === []) {
                continue;
            }

            $gap = array_sum($others) / count($others) - $mine;
            $diffs[] = $higherIsBetter ? -$gap : $gap;
        }

        $ownTeacher = count(array_filter($relation, fn (string $kind): bool => $kind === 'teacher'));

        return [
            'count' => count($relation),
            'ownTeacher' => $ownTeacher,
            'sameSchool' => count($relation) - $ownTeacher,
            'compared' => count($diffs),
            'lean' => $diffs === [] ? null : round(array_sum($diffs) / count($diffs), 1),
        ];
    }

    /**
     * @param  list<PlaybackEvent>  $events
     * @param  array<int, array<int, int>>  $durations  category id => recording id => length
     * @return list<?float>
     */
    private function heardPerSave(JudgeSave $pair, array $events, array $durations): array
    {
        if ($pair->saves === []) {
            $all = $durations === [] ? [] : array_replace(...array_values($durations));

            return [ListeningEstimate::heardRatio($events, $pair->firstAt, $all)];
        }

        $ratios = [];
        foreach ($pair->saves as $save) {
            $lengths = [];
            foreach ($save->categoryIds as $categoryId) {
                $lengths += $durations[$categoryId] ?? [];
            }

            $ratios[] = ListeningEstimate::heardRatio($events, Carbon::createFromTimestamp($save->at), $lengths);
        }

        return $ratios;
    }

    /**
     * Median in-sitting gap across every judge in the Version — the fallback
     * pace for judges who haven't scored enough to have their own.
     *
     * @param  Collection<int, JudgeSave>  $pairs
     * @param  array<int, int>  $factorCounts  judge id => Room rubric size
     */
    private function medianPace(Collection $pairs, array $factorCounts): ?int
    {
        $gaps = $pairs->groupBy('judgeId')
            ->flatMap(fn (Collection $judgePairs, int $judgeId): Collection => $this->saveGaps($judgePairs, $factorCounts[$judgeId] ?? 0))
            ->filter(fn (array $gap): bool => $gap[0] <= self::SITTING_BREAK_SECONDS)
            ->map(fn (array $gap): int => $gap[1])
            ->values();

        return $gaps->count() >= self::MIN_PACE_SAMPLES ? $this->median($gaps->all()) : null;
    }

    /**
     * Candidates saved per display-timezone day, spanning the adjudication
     * window (or just the days with activity when no window is set).
     *
     * @param  Collection<int, JudgeSave>  $pairs
     * @param  array{start: ?Carbon, end: ?Carbon, status: string, daysLeft: ?int}  $window
     * @return list<array{date: string, x: string, heading: string, saves: int}>
     */
    private function daily(Collection $pairs, array $window): array
    {
        $byDay = $pairs->countBy(fn (JudgeSave $pair): string => $pair->firstAt->copy()->forDisplay()->toDateString());

        $days = $byDay->keys();
        if ($window['start'] !== null) {
            $days = $days->push($window['start']->copy()->forDisplay()->toDateString());
        }
        if ($window['end'] !== null) {
            $days = $days->push($window['end']->copy()->forDisplay()->toDateString());
        }

        if ($days->isEmpty()) {
            return [];
        }

        $sorted = $days->unique()->sort()->values();
        $rows = [];

        for ($day = Carbon::parse($sorted->first()); $day->lte(Carbon::parse($sorted->last())); $day->addDay()) {
            $key = $day->toDateString();
            $rows[] = [
                'date' => $key,
                'x' => $day->format('D j'),
                'heading' => $day->format('l, M j'),
                'saves' => (int) ($byDay[$key] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * @param  list<int>  $values
     */
    private function median(array $values): int
    {
        return (int) round((float) collect($values)->median());
    }

    /**
     * Each candidate's average full-rubric total across the Room's judges
     * who have scored them.
     *
     * @param  array<int, array<int, int>>  $completeTotals  judge id => candidate id => total
     * @return array<int, float> candidate id => mean total
     */
    private function candidateMeans(array $completeTotals): array
    {
        $sums = [];
        $counts = [];
        foreach ($completeTotals as $totals) {
            foreach ($totals as $candidateId => $total) {
                $sums[$candidateId] = ($sums[$candidateId] ?? 0) + $total;
                $counts[$candidateId] = ($counts[$candidateId] ?? 0) + 1;
            }
        }

        $means = [];
        foreach ($sums as $candidateId => $sum) {
            $means[$candidateId] = $sum / $counts[$candidateId];
        }

        return $means;
    }

    /**
     * Do Rooms that hear the same candidates (e.g. Scales and Solo) rank
     * them alike? Each candidate's percentile within each Room (100 = best
     * in the Room, by their average total so far; ties share a percentile),
     * correlated across every pair of Rooms the candidate was scored in,
     * plus the candidates whose percentiles differ by
     * AGREEMENT_GAP_PERCENTILE or more: their result leans on one round.
     * Each standing carries how many of the Room's scoring judges it rests
     * on, since a standing from one judge can move as the rest score.
     *
     * @param  array<int, array{room: VersionRoom, candidateMeans: array<int, float>, candidateJudges: array<int, int>, scoringJudges: int, candidateModels: Collection<int, Candidate>}>  $roomRows
     * @return array{candidates: int, r: ?float, gaps: list<array{candidate: Candidate, gap: int, rooms: list<array{name: string, percentile: int, mean: float, judges: int, of: int}>}>}
     */
    private function agreement(array $roomRows, bool $higherIsBetter): array
    {
        // candidate id => list of [room name, percentile, average total, judges]
        $byCandidate = [];
        $models = [];
        foreach ($roomRows as $row) {
            foreach ($this->percentiles($row['candidateMeans'], $higherIsBetter) as $candidateId => $percentile) {
                $byCandidate[$candidateId][] = [
                    'name' => $row['room']->name,
                    'percentile' => $percentile,
                    'mean' => round($row['candidateMeans'][$candidateId], 2),
                    'judges' => $row['candidateJudges'][$candidateId] ?? 0,
                    'of' => $row['scoringJudges'],
                ];
                $models[$candidateId] = $row['candidateModels']->get($candidateId);
            }
        }

        $xs = [];
        $ys = [];
        $gaps = [];
        foreach ($byCandidate as $candidateId => $rooms) {
            if (count($rooms) < 2) {
                continue;
            }

            $widest = 0;
            for ($i = 0; $i < count($rooms); $i++) {
                for ($j = $i + 1; $j < count($rooms); $j++) {
                    $xs[] = $rooms[$i]['percentile'];
                    $ys[] = $rooms[$j]['percentile'];
                    $widest = max($widest, abs($rooms[$i]['percentile'] - $rooms[$j]['percentile']));
                }
            }

            $candidate = $models[$candidateId] ?? null;
            if ($widest >= self::AGREEMENT_GAP_PERCENTILE && $candidate instanceof Candidate) {
                $gaps[] = ['candidate' => $candidate, 'gap' => $widest, 'rooms' => $rooms];
            }
        }

        usort($gaps, fn (array $a, array $b): int => [$b['gap'], $a['candidate']->id] <=> [$a['gap'], $b['candidate']->id]);

        $candidates = count(array_filter($byCandidate, fn (array $rooms): bool => count($rooms) >= 2));

        return [
            'candidates' => $candidates,
            'r' => $candidates < self::AGREEMENT_MIN_CANDIDATES || $xs === [] ? null : $this->roundedCorrelation($xs, $ys),
            'gaps' => $gaps,
        ];
    }

    /**
     * @param  list<int>  $xs
     * @param  list<int>  $ys
     */
    private function roundedCorrelation(array $xs, array $ys): ?float
    {
        $r = $this->correlation($xs, $ys);

        return $r === null ? null : round($r, 2);
    }

    /**
     * Percentile within the Room, 100 = best and 0 = worst, ties sharing
     * the average of their positions. A Room with one ranked candidate
     * has nothing to rank against and returns nothing.
     *
     * @param  array<int, float>  $means  candidate id => mean total
     * @return array<int, int> candidate id => percentile
     */
    private function percentiles(array $means, bool $higherIsBetter): array
    {
        if (count($means) < 2) {
            return [];
        }

        // Best first.
        $higherIsBetter ? arsort($means) : asort($means);
        $ids = array_keys($means);
        $values = array_values($means);
        $last = count($values) - 1;

        $percentiles = [];
        for ($i = 0; $i <= $last;) {
            $j = $i;
            while ($j < $last && abs($values[$j + 1] - $values[$i]) < 1e-9) {
                $j++;
            }
            $position = ($i + $j) / 2;
            for ($k = $i; $k <= $j; $k++) {
                $percentiles[$ids[$k]] = (int) round(100 * (1 - $position / $last));
            }
            $i = $j + 1;
        }

        return $percentiles;
    }

    /**
     * Every factor score in the Version: judge id => candidate id => factor id => score.
     *
     * @return array<int, array<int, array<int, int>>>
     */
    private function factorScores(Version $version): array
    {
        $scores = [];
        foreach (Score::where('version_id', $version->id)->toBase()->get(['judge_id', 'candidate_id', 'score_factor_id', 'score']) as $row) {
            $scores[(int) $row->judge_id][(int) $row->candidate_id][(int) $row->score_factor_id] = (int) $row->score;
        }

        return $scores;
    }

    /**
     * Halo effect: how closely a judge's factor scores move together on the
     * same sheet. The average correlation between each pair of factors in the
     * same score category, over the judge's full sheets in this Room. Pairs
     * across categories (a Room hearing both Scales and a Solo) are left out,
     * since a candidate's real ability links those. Near 1 means the judge is
     * giving one overall impression rather than scoring each factor.
     *
     * @param  array<int, array<int, int>>  $sheets  candidate id => factor id => score
     * @param  array<int, int>  $candidateIds  candidate id => index
     * @return array{sheets: int, r: ?float}
     */
    private function halo(array $sheets, array $candidateIds, VersionRoom $room): array
    {
        $categories = $room->scoreCategories
            ->map(fn (ScoreCategory $category): array => $category->scoreFactors->pluck('id')->map(fn (mixed $id): int => (int) $id)->all())
            ->all();
        $factorIds = array_merge(...array_values($categories));

        $full = [];
        foreach ($sheets as $candidateId => $sheet) {
            if (isset($candidateIds[$candidateId]) && $factorIds !== [] && array_diff($factorIds, array_keys($sheet)) === []) {
                $full[] = $sheet;
            }
        }

        if (count($full) < self::HALO_MIN_SHEETS) {
            return ['sheets' => count($full), 'r' => null];
        }

        $correlations = [];
        foreach ($categories as $ids) {
            for ($i = 0; $i < count($ids); $i++) {
                for ($j = $i + 1; $j < count($ids); $j++) {
                    $r = $this->correlation(
                        array_map(fn (array $sheet): int => $sheet[$ids[$i]], $full),
                        array_map(fn (array $sheet): int => $sheet[$ids[$j]], $full),
                    );
                    if ($r !== null) {
                        $correlations[] = $r;
                    }
                }
            }
        }

        return [
            'sheets' => count($full),
            'r' => $correlations === [] ? null : round(array_sum($correlations) / count($correlations), 2),
        ];
    }

    /**
     * Pearson correlation, or null when either side never varies.
     *
     * @param  list<int>  $xs
     * @param  list<int>  $ys
     */
    private function correlation(array $xs, array $ys): ?float
    {
        $n = count($xs);
        $meanX = array_sum($xs) / $n;
        $meanY = array_sum($ys) / $n;

        $covariance = 0.0;
        $varianceX = 0.0;
        $varianceY = 0.0;
        for ($k = 0; $k < $n; $k++) {
            $dx = $xs[$k] - $meanX;
            $dy = $ys[$k] - $meanY;
            $covariance += $dx * $dy;
            $varianceX += $dx * $dx;
            $varianceY += $dy * $dy;
        }

        return $varianceX > 0 && $varianceY > 0 ? $covariance / sqrt($varianceX * $varianceY) : null;
    }

    private function percent(int $part, int $whole): int
    {
        return $whole === 0 ? 0 : (int) floor($part * 100 / $whole);
    }

    private function judgeTypeRank(string $judgeType): int
    {
        $values = array_map(fn (JudgeType $case): string => $case->value, JudgeType::cases());
        $rank = array_search($judgeType, $values, true);

        return $rank === false ? 0 : $rank;
    }
}
