<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Version;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Whether a cut-off line's results depend on which judges heard the
 * candidates, for the Selection tab's borderline band.
 *
 * Each Room's judges are a small sample of the judges who could have been
 * there. A "panel" redraws each Room's judges from that Room's own judges,
 * with replacement (so the same judge can fill two seats), and that panel
 * hears everyone in the Room: a candidate's total becomes their decided total
 * with each Room's judge subtotals replaced by the drawn judges' subtotals.
 * Under each panel the line is re-drawn by accepting the same number of
 * candidates from the pool, best first (ties at the last place all
 * accepted), and a candidate's result "holds" on that panel if it comes out
 * the same.
 *
 * Every possible panel is enumerated when there are at most MAX_PANELS of
 * them (two Rooms of three judges is 27 × 27 = 729); beyond that a fixed-seed
 * sample of MAX_PANELS is used, so the result never changes between refreshes.
 *
 * Re-drawing each line on its own is an approximation for strategies where
 * one Ensemble's pool depends on another's result (Sequential Fill), but it
 * answers the question an Event Manager asks: whose result here was close
 * enough that a different set of judges could have changed it. In v88 and
 * v93 this marked 6–9% of decisions.
 */
final class PanelSpreadService
{
    public const MAX_PANELS = 4096;

    /**
     * Each decided candidate's judge subtotals by Room, and the gap between
     * the decided total and the raw sum of their scores (non-zero only if
     * scores changed after the decision).
     *
     * @param  array<int, int>  $totals  candidate id => audition_results total
     * @return array<int, array{offset: int, rooms: array<int, array<int, int>>}> candidate id => (room id => (judge id => subtotal))
     */
    public function subtotals(Version $version, array $totals): array
    {
        if ($totals === []) {
            return [];
        }

        $rows = DB::table('scores as s')
            ->join('room_judges as rj', 'rj.id', '=', 's.judge_id')
            ->where('s.version_id', $version->id)
            ->whereIn('s.candidate_id', array_keys($totals))
            ->groupBy('s.candidate_id', 'rj.room_id', 's.judge_id')
            ->selectRaw('s.candidate_id, rj.room_id, s.judge_id, SUM(s.score) as subtotal')
            ->get();

        $candidates = [];
        foreach ($rows as $row) {
            $candidates[(int) $row->candidate_id]['rooms'][(int) $row->room_id][(int) $row->judge_id] = (int) $row->subtotal;
        }

        foreach ($candidates as $candidateId => $data) {
            $raw = array_sum(array_map('array_sum', $data['rooms']));
            $candidates[$candidateId]['offset'] = ($totals[$candidateId] ?? $raw) - $raw;
        }

        return $candidates;
    }

    /**
     * For each candidate in a line's pool, the share of judge panels on which
     * their result comes out the same.
     *
     * @param  array<int, int>  $pool  candidate id => decided total
     * @param  array<int, bool>  $accepted  candidate id => accepted on this line
     * @param  array<int, array{offset: int, rooms: array<int, array<int, int>>}>  $subtotals  from subtotals()
     * @return array<int, float> candidate id => share of panels (0–1); 1 for everyone when the line has nothing to decide
     */
    public function holdRates(array $pool, array $accepted, array $subtotals, bool $higherIsBetter, int $seed): array
    {
        $places = count(array_filter($accepted));
        if ($places === 0 || $places >= count($pool)) {
            return array_fill_keys(array_keys($pool), 1.0);
        }

        // The Rooms this pool was heard in, each with its judges in a fixed order.
        $roomJudges = [];
        foreach (array_keys($pool) as $candidateId) {
            foreach ($subtotals[$candidateId]['rooms'] ?? [] as $roomId => $judges) {
                foreach (array_keys($judges) as $judgeId) {
                    $roomJudges[$roomId][$judgeId] = true;
                }
            }
        }
        $roomJudges = array_map(fn (array $judges): array => array_keys($judges), $roomJudges);
        ksort($roomJudges);

        $held = array_fill_keys(array_keys($pool), 0);
        $panels = 0;
        foreach ($this->panels($roomJudges, $seed) as $panel) {
            $panels++;
            $totals = [];
            foreach ($pool as $candidateId => $decided) {
                $totals[$candidateId] = $this->panelTotal($candidateId, $decided, $subtotals, $panel);
            }

            $ordered = array_values($totals);
            $higherIsBetter ? rsort($ordered) : sort($ordered);
            $lastPlace = $ordered[$places - 1];

            foreach ($totals as $candidateId => $total) {
                $in = $higherIsBetter ? $total >= $lastPlace : $total <= $lastPlace;
                if ($in === ($accepted[$candidateId] ?? false)) {
                    $held[$candidateId]++;
                }
            }
        }

        return array_map(fn (int $count): float => $count / max(1, $panels), $held);
    }

    /**
     * A candidate's total under a panel: each Room they were heard in
     * contributes the drawn judges' subtotals for them. A drawn judge who
     * didn't score this candidate stands in at the candidate's average
     * subtotal in that Room.
     *
     * @param  array<int, array{offset: int, rooms: array<int, array<int, int>>}>  $subtotals
     * @param  array<int, list<int>>  $panel  room id => drawn judge ids
     */
    private function panelTotal(int $candidateId, int $decided, array $subtotals, array $panel): float
    {
        $data = $subtotals[$candidateId] ?? null;
        if ($data === null) {
            return (float) $decided;
        }

        $total = (float) $data['offset'];
        foreach ($data['rooms'] as $roomId => $judges) {
            $average = array_sum($judges) / count($judges);
            $drawn = array_slice($panel[$roomId] ?? array_keys($judges), 0, count($judges));
            foreach ($drawn as $judgeId) {
                $total += $judges[$judgeId] ?? $average;
            }
        }

        return $total;
    }

    /**
     * Every panel (each Room's judges redrawn with replacement), or a
     * fixed-seed sample of MAX_PANELS when there are more.
     *
     * @param  array<int, list<int>>  $roomJudges
     * @return iterable<array<int, list<int>>>
     */
    private function panels(array $roomJudges, int $seed): iterable
    {
        $count = 1;
        foreach ($roomJudges as $judges) {
            $count *= count($judges) ** count($judges);
            if ($count > self::MAX_PANELS) {
                break;
            }
        }

        if ($count > self::MAX_PANELS) {
            $randomizer = new Randomizer(new Mt19937($seed));
            for ($i = 0; $i < self::MAX_PANELS; $i++) {
                yield array_map(fn (array $judges): array => array_map(fn (): int => $judges[$randomizer->getInt(0, count($judges) - 1)], $judges), $roomJudges);
            }

            return;
        }

        // Odometer over every Room's draws.
        $rooms = array_keys($roomJudges);
        $seats = [];
        foreach ($roomJudges as $roomId => $judges) {
            $seats[$roomId] = array_fill(0, count($judges), 0);
        }

        while (true) {
            yield array_combine($rooms, array_map(fn (int $roomId): array => array_map(fn (int $index): int => $roomJudges[$roomId][$index], $seats[$roomId]), $rooms));

            // Advance the odometer.
            $advanced = false;
            foreach ($rooms as $roomId) {
                $size = count($roomJudges[$roomId]);
                for ($seat = 0; $seat < $size; $seat++) {
                    if (++$seats[$roomId][$seat] < $size) {
                        $advanced = true;
                        break 2;
                    }
                    $seats[$roomId][$seat] = 0;
                }
            }

            if (! $advanced) {
                return;
            }
        }
    }
}
