<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AdjudicationEventType;
use App\Enums\JudgeStatus;
use App\Enums\JudgeType;
use App\Enums\ScoreOrder;
use App\Models\AdjudicationEvent;
use App\Models\Recording;
use App\Models\RoomJudge;
use App\Models\Score;
use App\Models\ScoreCategory;
use App\Models\ScoreFactor;
use App\Models\Version;
use App\Models\VersionRoom;
use Illuminate\Support\Collection;

/**
 * How each Room's judges scored relative to one another
 * (docs/plans/version-analytics-report.md § Adjudication): judge-pair
 * agreement and tolerance, calibration (harsh or lenient against co-judges),
 * scale use, drift across a judge's roster, and review passes. Information
 * for Event Managers planning the next cycle, not a verdict on any judge.
 *
 * Every measure compares a judge with their co-judges on the same
 * candidates, never with raw totals: the roster runs in voice-part order,
 * so raw totals change as the voice parts change.
 *
 * Only full sheets count — a judge's scores for a candidate covering every
 * factor in the Room's rubric. Totals are plain sums of factor scores, the
 * same as AdjudicationService::candidateTolerances() and the Scorecard.
 *
 * No score history is kept, so review passes say which sheets were edited
 * later and how many recordings the judge replayed, not how far scores moved.
 * Both are judged per score category: a judge working by category on the
 * Adjudicate page saves a candidate's Scales, Solo and Swan hours apart, so
 * whole-sheet first/last save times would make every sheet look revised and
 * every later category look like a reopen.
 *
 * Time on task adds up the gaps between a judge's consecutive activity —
 * score saves and edits, plus Adjudicate-page events (candidate opened,
 * recording played/paused/ended) — counting only gaps of
 * AdjudicationProgressService::SITTING_BREAK_SECONDS or less, so breaks
 * between sittings drop out. Time after a sitting's last activity isn't
 * seen, and Versions judged before adjudication_events existed
 * (2026-11-17) only have saves, which misses the time spent on each
 * sitting's first candidate.
 */
final class JudgeMeasuresService
{
    /** Fewest shared candidates before a pair correlation means anything. */
    public const MIN_PAIR_CANDIDATES = 10;

    /** Fewest compared sheets before thirds of a roster are worth comparing. */
    public const MIN_DRIFT_SHEETS = 15;

    /** An edit this long after the first save counts as a later review, not a correction while scoring. */
    public const REVIEW_AFTER_SECONDS = 600;

    /** A tolerance this large a share of a judge's possible total range is treated as unlikely to ever trigger. */
    public const LOOSE_TOLERANCE_RATIO = 0.25;

    public function __construct(private readonly AdjudicationService $adjudication) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function forVersion(Version $version): array
    {
        $rooms = VersionRoom::where('version_id', $version->id)
            ->with(['voiceParts', 'roomJudges.user', 'scoreCategories.scoreFactors'])
            ->orderBy('order_by')
            ->orderBy('id')
            ->get();

        if ($rooms->isEmpty()) {
            return [];
        }

        $higherIsBetter = $version->getRawOriginal('score_order') === ScoreOrder::Desc->value;

        // judge id => candidate id => ['factors' => factor id => score, 'first' => ts, 'last' => ts,
        //   'categories' => category id => ['first' => ts, 'last' => ts]]
        $sheets = [];
        // judge id => list of activity timestamps, for time on task
        $activity = [];
        foreach (Score::where('version_id', $version->id)->toBase()->get(['judge_id', 'candidate_id', 'score_category_id', 'score_factor_id', 'score', 'created_at', 'updated_at']) as $row) {
            $judgeId = (int) $row->judge_id;
            $candidateId = (int) $row->candidate_id;
            $categoryId = (int) $row->score_category_id;
            $createdAt = (int) strtotime((string) $row->created_at);
            $updatedAt = (int) strtotime((string) $row->updated_at);
            $sheet = $sheets[$judgeId][$candidateId] ?? ['factors' => [], 'first' => PHP_INT_MAX, 'last' => 0, 'categories' => []];
            $sheet['factors'][(int) $row->score_factor_id] = (int) $row->score;
            $sheet['first'] = min($sheet['first'], $createdAt);
            $sheet['last'] = max($sheet['last'], $updatedAt);
            $category = $sheet['categories'][$categoryId] ?? ['first' => PHP_INT_MAX, 'last' => 0];
            $sheet['categories'][$categoryId] = ['first' => min($category['first'], $createdAt), 'last' => max($category['last'], $updatedAt)];
            $sheets[$judgeId][$candidateId] = $sheet;
            $activity[$judgeId][] = (int) strtotime((string) $row->created_at);
            $activity[$judgeId][] = (int) strtotime((string) $row->updated_at);
        }

        $events = AdjudicationEvent::where('version_id', $version->id)
            ->toBase()
            ->get(['room_judge_id', 'candidate_id', 'recording_id', 'score_category_id', 'event', 'created_at']);

        $tracked = [];
        foreach ($events as $row) {
            $activity[(int) $row->room_judge_id][] = (int) strtotime((string) $row->created_at);
            $tracked[(int) $row->room_judge_id] = true;
        }

        $reopened = $this->reopenedAfterSave($events, $sheets, $this->judgeCategories($rooms), $this->recordingTypes($version));
        $time = [];
        foreach ($activity as $judgeId => $timestamps) {
            $time[$judgeId] = $this->timeOnTask($timestamps, isset($tracked[$judgeId]));
        }

        return $rooms
            ->map(fn (VersionRoom $room): ?array => $this->room($room, $sheets, $reopened, $time, $higherIsBetter))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<int, array{factors: array<int, int>, first: int, last: int, categories: array<int, array{first: int, last: int}>}>>  $sheets
     * @param  array<int, array{candidates: int, plays: int}>  $reopened
     * @param  array<int, array{seconds: int, sittings: int, tracked: bool}>  $time
     * @return ?array<string, mixed>
     */
    private function room(VersionRoom $room, array $sheets, array $reopened, array $time, bool $higherIsBetter): ?array
    {
        $factors = $room->scoreCategories->flatMap(fn (ScoreCategory $category): Collection => $category->scoreFactors);
        $factorIds = $factors->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($factorIds === []) {
            return null;
        }

        $judges = $room->roomJudges
            ->filter(fn (RoomJudge $judge): bool => JudgeType::from($judge->getRawOriginal('judge_type')) !== JudgeType::Monitor
                && JudgeStatus::from($judge->getRawOriginal('status')) !== JudgeStatus::Exempt)
            ->values();

        $candidateIds = $this->adjudication->candidatesForRoom($room)->pluck('id')->flip();

        // judge id => candidate id => total, full sheets only
        $totals = [];
        foreach ($judges as $judge) {
            foreach ($sheets[$judge->id] ?? [] as $candidateId => $sheet) {
                if ($candidateIds->has($candidateId) && array_diff($factorIds, array_keys($sheet['factors'])) === []) {
                    $totals[$judge->id][$candidateId] = array_sum(array_intersect_key($sheet['factors'], array_flip($factorIds)));
                }
            }
        }

        if ($totals === []) {
            return null;
        }

        $judgeRange = $this->judgeTotalRange($factors);
        $tolerance = $room->tolerance === null ? null : (int) $room->tolerance;
        $gaps = $this->candidateGaps($totals);

        return [
            'room' => ['id' => $room->id, 'name' => (string) $room->name],
            'tolerance' => [
                'value' => $tolerance,
                'judgeTotalRange' => $judgeRange,
                'largestGap' => $gaps === [] ? null : max($gaps),
                'outside' => $tolerance === null ? 0 : count(array_filter($gaps, fn (int $gap): bool => $gap > $tolerance)),
                'loose' => $tolerance !== null && $judgeRange > 0 && $tolerance >= $judgeRange * self::LOOSE_TOLERANCE_RATIO,
            ],
            'pairs' => $this->pairs($judges, $totals),
            'judges' => $judges
                ->filter(fn (RoomJudge $judge): bool => isset($totals[$judge->id]))
                ->map(fn (RoomJudge $judge): array => $this->judge($judge, $totals, $sheets[$judge->id] ?? [], $factors, $candidateIds->all(), $reopened[$judge->id] ?? ['candidates' => 0, 'plays' => 0], $time[$judge->id] ?? ['seconds' => 0, 'sittings' => 0, 'tracked' => false], $higherIsBetter))
                ->values()
                ->all(),
        ];
    }

    /**
     * The spread between a judge's best and worst possible totals in this
     * Room: the sum of each factor's own best-to-worst span.
     *
     * @param  Collection<int, ScoreFactor>  $factors
     */
    private function judgeTotalRange(Collection $factors): int
    {
        return (int) $factors->sum(fn (ScoreFactor $factor): int => abs((int) $factor->best - (int) $factor->worst));
    }

    /**
     * Each candidate's widest gap between two judges' totals — the measure
     * a Room's tolerance is checked against.
     *
     * @param  array<int, array<int, int>>  $totals  judge id => candidate id => total
     * @return array<int, int> candidate id => gap
     */
    private function candidateGaps(array $totals): array
    {
        $byCandidate = [];
        foreach ($totals as $candidateTotals) {
            foreach ($candidateTotals as $candidateId => $total) {
                $byCandidate[$candidateId][] = $total;
            }
        }

        $gaps = [];
        foreach ($byCandidate as $candidateId => $values) {
            if (count($values) >= 2) {
                $gaps[$candidateId] = max($values) - min($values);
            }
        }

        return $gaps;
    }

    /**
     * Agreement for every pair of scoring judges, over the candidates both
     * fully scored.
     *
     * @param  Collection<int, RoomJudge>  $judges
     * @param  array<int, array<int, int>>  $totals
     * @return list<array{judges: list<string>, candidates: int, r: ?float, averageGap: ?float, largestGap: ?int}>
     */
    private function pairs(Collection $judges, array $totals): array
    {
        $pairs = [];
        $list = $judges->filter(fn (RoomJudge $judge): bool => isset($totals[$judge->id]))->values();

        for ($i = 0; $i < $list->count(); $i++) {
            for ($j = $i + 1; $j < $list->count(); $j++) {
                $a = $list[$i];
                $b = $list[$j];
                $shared = array_keys(array_intersect_key($totals[$a->id], $totals[$b->id]));
                $xs = array_map(fn (int $id): int => $totals[$a->id][$id], $shared);
                $ys = array_map(fn (int $id): int => $totals[$b->id][$id], $shared);
                $gaps = array_map(fn (int $x, int $y): int => abs($x - $y), $xs, $ys);

                $pairs[] = [
                    'judges' => [$this->judgeLabel($a), $this->judgeLabel($b)],
                    'candidates' => count($shared),
                    'r' => count($shared) < self::MIN_PAIR_CANDIDATES ? null : $this->roundedCorrelation($xs, $ys),
                    'averageGap' => $gaps === [] ? null : round(array_sum($gaps) / count($gaps), 2),
                    'largestGap' => $gaps === [] ? null : max($gaps),
                ];
            }
        }

        return $pairs;
    }

    /**
     * @param  array<int, array<int, int>>  $totals
     * @param  array<int, array{factors: array<int, int>, first: int, last: int, categories: array<int, array{first: int, last: int}>}>  $judgeSheets
     * @param  Collection<int, ScoreFactor>  $factors
     * @param  array<int, int>  $candidateIds  candidate id => index
     * @param  array{candidates: int, plays: int}  $reopened
     * @param  array{seconds: int, sittings: int, tracked: bool}  $time
     * @return array<string, mixed>
     */
    private function judge(RoomJudge $judge, array $totals, array $judgeSheets, Collection $factors, array $candidateIds, array $reopened, array $time, bool $higherIsBetter): array
    {
        // Lean per candidate: this judge's total against the co-judges'
        // average on the same candidate, positive when more favorable.
        $leans = [];
        foreach ($totals[$judge->id] as $candidateId => $total) {
            $others = [];
            foreach ($totals as $otherId => $otherTotals) {
                if ($otherId !== $judge->id && isset($otherTotals[$candidateId])) {
                    $others[] = $otherTotals[$candidateId];
                }
            }
            if ($others !== []) {
                $difference = $total - array_sum($others) / count($others);
                $leans[$candidateId] = $higherIsBetter ? $difference : -$difference;
            }
        }

        $factorIds = $factors->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $fullSheets = array_filter(
            $judgeSheets,
            fn (array $sheet, int $candidateId): bool => isset($candidateIds[$candidateId]) && array_diff($factorIds, array_keys($sheet['factors'])) === [],
            ARRAY_FILTER_USE_BOTH,
        );

        return [
            'id' => $judge->id,
            'name' => (string) $judge->user->name,
            'type' => JudgeType::from($judge->getRawOriginal('judge_type'))->label(),
            'sheets' => count($fullSheets),
            'calibration' => [
                'compared' => count($leans),
                'lean' => $leans === [] ? null : round(array_sum($leans) / count($leans), 2),
            ],
            'scaleUse' => $this->scaleUse($fullSheets, $factors),
            'drift' => $this->drift($leans, $fullSheets),
            'review' => [
                'revised' => count(array_filter($fullSheets, fn (array $sheet): bool => $this->revised($sheet))),
                'reopened' => $reopened['candidates'],
                'replays' => $reopened['plays'],
            ],
            'time' => $time,
        ];
    }

    /**
     * How much of each factor's scale the judge used, the share of their
     * factor scores on their two most-used values, and the share of sheets
     * with the same score on every factor.
     *
     * @param  array<int, array{factors: array<int, int>, first: int, last: int, categories: array<int, array{first: int, last: int}>}>  $fullSheets
     * @param  Collection<int, ScoreFactor>  $factors
     * @return array{valuesUsed: int, valuesPossible: int, topTwoShare: ?int, sameEveryFactor: ?int}
     */
    private function scaleUse(array $fullSheets, Collection $factors): array
    {
        $values = [];
        $flat = 0;
        foreach ($fullSheets as $sheet) {
            $scores = array_values($sheet['factors']);
            array_push($values, ...$scores);
            if (count(array_unique($scores)) === 1) {
                $flat++;
            }
        }

        $possible = (int) $factors->max(fn (ScoreFactor $factor): int => intdiv(abs((int) $factor->best - (int) $factor->worst), max(1, (int) $factor->interval_by)) + 1);

        if ($values === []) {
            return ['valuesUsed' => 0, 'valuesPossible' => $possible, 'topTwoShare' => null, 'sameEveryFactor' => null];
        }

        $counts = array_count_values($values);
        rsort($counts);

        return [
            'valuesUsed' => count(array_unique($values)),
            'valuesPossible' => $possible,
            'topTwoShare' => (int) round(array_sum(array_slice($counts, 0, 2)) / count($values) * 100),
            'sameEveryFactor' => (int) round($flat / count($fullSheets) * 100),
        ];
    }

    /**
     * The judge's lean against co-judges over the first and last thirds of
     * their roster, in the order they scored it. Measured against co-judges
     * rather than as raw totals, which change as the voice parts change.
     *
     * @param  array<int, float>  $leans  candidate id => lean
     * @param  array<int, array{factors: array<int, int>, first: int, last: int, categories: array<int, array{first: int, last: int}>}>  $fullSheets
     * @return array{sheets: int, firstThird: ?float, lastThird: ?float, change: ?float}
     */
    private function drift(array $leans, array $fullSheets): array
    {
        $ordered = array_keys(array_intersect_key($leans, $fullSheets));
        usort($ordered, fn (int $a, int $b): int => [$fullSheets[$a]['first'], $a] <=> [$fullSheets[$b]['first'], $b]);

        if (count($ordered) < self::MIN_DRIFT_SHEETS) {
            return ['sheets' => count($ordered), 'firstThird' => null, 'lastThird' => null, 'change' => null];
        }

        $third = intdiv(count($ordered), 3);
        $average = fn (array $ids): float => array_sum(array_map(fn (int $id): float => $leans[$id], $ids)) / count($ids);
        $first = round($average(array_slice($ordered, 0, $third)), 2);
        $last = round($average(array_slice($ordered, -$third)), 2);

        return ['sheets' => count($ordered), 'firstThird' => $first, 'lastThird' => $last, 'change' => round($last - $first, 2)];
    }

    /**
     * Whether any category of a sheet was edited long after its own first
     * save — a later review rather than a correction while scoring.
     *
     * @param  array{factors: array<int, int>, first: int, last: int, categories: array<int, array{first: int, last: int}>}  $sheet
     */
    private function revised(array $sheet): bool
    {
        foreach ($sheet['categories'] as $category) {
            if ($category['last'] - $category['first'] > self::REVIEW_AFTER_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each judge's Room rubric: judge id => lower-cased category description => category id.
     *
     * @param  Collection<int, VersionRoom>  $rooms
     * @return array<int, array<string, int>>
     */
    private function judgeCategories(Collection $rooms): array
    {
        $map = [];
        foreach ($rooms as $room) {
            $categories = $room->scoreCategories
                ->mapWithKeys(fn (ScoreCategory $category): array => [strtolower(trim($category->description)) => (int) $category->id])
                ->all();

            foreach ($room->roomJudges as $judge) {
                $map[(int) $judge->id] = $categories;
            }
        }

        return $map;
    }

    /**
     * recording id => lower-cased file_type, the score category it belongs
     * to (the same match as AdjudicationService::recordingsForCandidate()).
     *
     * @return array<int, string>
     */
    private function recordingTypes(Version $version): array
    {
        return Recording::where('version_id', $version->id)
            ->toBase()
            ->get(['id', 'file_type'])
            ->mapWithKeys(fn (object $row): array => [(int) $row->id => strtolower(trim((string) $row->file_type))])
            ->all();
    }

    /**
     * Candidates each judge reopened after their first save, and the
     * recordings they played again then — the listening side of a review
     * pass. Only tracked from 2026-11-17 (adjudication_events).
     *
     * "After the save" is per score category. An open logged in Category
     * mode (score_category_id set) is a reopen only once that category was
     * saved; a Student-mode open only once every category in the Room's
     * rubric was. A play is a replay only once the category its recording
     * belongs to was saved. In Student mode one save covers every category,
     * so this is the same as measuring from the sheet's first save.
     *
     * @param  Collection<int, \stdClass>  $events  the Version's adjudication_events rows
     * @param  array<int, array<int, array{factors: array<int, int>, first: int, last: int, categories: array<int, array{first: int, last: int}>}>>  $sheets
     * @param  array<int, array<string, int>>  $judgeCategories  judge id => category description => category id
     * @param  array<int, string>  $recordingTypes  recording id => category description
     * @return array<int, array{candidates: int, plays: int}>
     */
    private function reopenedAfterSave(Collection $events, array $sheets, array $judgeCategories, array $recordingTypes): array
    {
        $counted = [AdjudicationEventType::CandidateOpened->value, AdjudicationEventType::RecordingPlayed->value];

        $candidates = [];
        $plays = [];
        foreach ($events as $row) {
            if (! in_array($row->event, $counted, true)) {
                continue;
            }

            $judgeId = (int) $row->room_judge_id;
            $candidateId = (int) $row->candidate_id;
            $sheet = $sheets[$judgeId][$candidateId] ?? null;

            if ($sheet === null) {
                continue;
            }

            $savedAt = $this->savedBefore($row, $sheet, $judgeCategories[$judgeId] ?? [], $recordingTypes);

            if ($savedAt === null || (int) strtotime((string) $row->created_at) <= $savedAt + 60) {
                continue;
            }

            if ($row->event === AdjudicationEventType::CandidateOpened->value) {
                $candidates[$judgeId][$candidateId] = true;
            } else {
                $plays[$judgeId] = ($plays[$judgeId] ?? 0) + 1;
            }
        }

        $result = [];
        foreach (array_unique([...array_keys($candidates), ...array_keys($plays)]) as $judgeId) {
            $result[$judgeId] = ['candidates' => count($candidates[$judgeId] ?? []), 'plays' => $plays[$judgeId] ?? 0];
        }

        return $result;
    }

    /**
     * When the part of the sheet an event is about was first saved, or null
     * if it hasn't been.
     *
     * @param  array{factors: array<int, int>, first: int, last: int, categories: array<int, array{first: int, last: int}>}  $sheet
     * @param  array<string, int>  $categories  the judge's Room rubric, description => category id
     * @param  array<int, string>  $recordingTypes
     */
    private function savedBefore(\stdClass $row, array $sheet, array $categories, array $recordingTypes): ?int
    {
        $categoryId = null;

        if ($row->event === AdjudicationEventType::CandidateOpened->value && $row->score_category_id !== null) {
            $categoryId = (int) $row->score_category_id;
        } elseif ($row->event === AdjudicationEventType::RecordingPlayed->value && $row->recording_id !== null) {
            $categoryId = $categories[$recordingTypes[(int) $row->recording_id] ?? ''] ?? null;
        }

        if ($categoryId !== null) {
            return $sheet['categories'][$categoryId]['first'] ?? null;
        }

        // A Student-mode open: after every category in the rubric was saved.
        // Without a known rubric, fall back to the sheet's first save.
        if ($categories === []) {
            return $sheet['first'];
        }

        $latest = 0;
        foreach ($categories as $rubricCategoryId) {
            $first = $sheet['categories'][$rubricCategoryId]['first'] ?? null;
            if ($first === null) {
                return null;
            }
            $latest = max($latest, $first);
        }

        return $latest;
    }

    /**
     * Working time from a judge's activity timestamps: the sum of gaps
     * between consecutive activity, leaving out gaps long enough to be a
     * break between sittings.
     *
     * @param  list<int>  $timestamps
     * @return array{seconds: int, sittings: int, tracked: bool}
     */
    private function timeOnTask(array $timestamps, bool $tracked): array
    {
        $timestamps = array_values(array_unique(array_filter($timestamps, fn (int $at): bool => $at > 0)));
        sort($timestamps);

        if ($timestamps === []) {
            return ['seconds' => 0, 'sittings' => 0, 'tracked' => $tracked];
        }

        $seconds = 0;
        $sittings = 1;
        for ($i = 1; $i < count($timestamps); $i++) {
            $gap = $timestamps[$i] - $timestamps[$i - 1];
            if ($gap > AdjudicationProgressService::SITTING_BREAK_SECONDS) {
                $sittings++;
            } else {
                $seconds += $gap;
            }
        }

        return ['seconds' => $seconds, 'sittings' => $sittings, 'tracked' => $tracked];
    }

    private function judgeLabel(RoomJudge $judge): string
    {
        return (string) $judge->user->name;
    }

    /**
     * Pearson correlation rounded to 2 places, or null when either side never varies.
     *
     * @param  list<int>  $xs
     * @param  list<int>  $ys
     */
    private function roundedCorrelation(array $xs, array $ys): ?float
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

        return $varianceX > 0 && $varianceY > 0 ? round($covariance / sqrt($varianceX * $varianceY), 2) : null;
    }
}
