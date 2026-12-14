<?php

declare(strict_types=1);

namespace App\Support\Charts;

use App\Models\Ensemble;
use App\Models\VoicePart;
use Illuminate\Support\Collection;

/**
 * "This season vs prior seasons" grouped columns for Ensemble Cut-offs'
 * Ensemble Breakdown card, drawn by <x-ensemble-season-comparison>. One
 * small multiple per Ensemble, all on one shared y-scale so Ensembles
 * compare honestly. Per Voice Part, one column per season, oldest first:
 * prior seasons in gray (older = fainter) and this season in the accent —
 * the emphasis form: this season is the point, prior ones are context.
 * Under each group, the signed change from the most recent prior season.
 *
 * Only prior seasons with any recorded EnsembleHistory are drawn. Their
 * counts come from EnsembleHistoryService::historyGrid(), so nothing
 * here reads scores.
 */
final class EnsembleSeasonComparison
{
    public const PLOT_HEIGHT = 120.0;

    public const TOP_PAD = 8.0;

    public const AXIS_WIDTH = 28.0;

    public const BAR_WIDTH = 12.0;

    public const BAR_GAP = 2.0;

    /** Air between neighboring Voice Part groups. */
    public const GROUP_PADDING = 12.0;

    /** Room under the baseline for the Voice Part label and the change. */
    public const BOTTOM_PAD = 36.0;

    /**
     * Column fill classes, light + dark as one literal each (Tailwind
     * must see them whole). Prior seasons, most recent first.
     */
    public const CURRENT_CLASS = 'fill-blue-500 dark:fill-blue-500';

    public const PRIOR_CLASSES = [
        'fill-zinc-400 dark:fill-zinc-500',
        'fill-zinc-300 dark:fill-zinc-600',
    ];

    /** Matching legend swatch classes. */
    public const CURRENT_SWATCH = 'bg-blue-500 dark:bg-blue-500';

    public const PRIOR_SWATCHES = [
        'bg-zinc-400 dark:bg-zinc-500',
        'bg-zinc-300 dark:bg-zinc-600',
    ];

    /**
     * @param  Collection<int, Ensemble>  $ensembles  in the Version's Ensemble order
     * @param  Collection<int, VoicePart>  $voiceParts  the Version's Voice Parts, in order
     * @param  array<int, array<int, int>>  $currentCounts  ensemble_id => voice_part_id => accepted count
     * @param  array<int, array<int, array<int, int>>>  $historyGrid  ensemble_id => season_year => voice_part_id => count
     * @param  list<int>  $priorSeasonYears  most recent first
     * @return array{seasons: list<array{year: int, current: bool, fillClass: string, swatchClass: string}>, changeFromYear: int, ensembles: list<array<string, mixed>>, ticks: list<array{value: int, y: float}>, groupWidth: float}|null
     */
    public static function build(Collection $ensembles, Collection $voiceParts, int $currentYear, array $currentCounts, array $historyGrid, array $priorSeasonYears): ?array
    {
        if (self::total($currentCounts) === 0) {
            return null;
        }

        // Prior seasons with History, most recent first, each keeping its
        // gray step by recency among the seasons drawn.
        $priors = [];
        foreach ($priorSeasonYears as $year) {
            $counts = [];
            foreach ($ensembles as $ensemble) {
                $counts[$ensemble->id] = $historyGrid[$ensemble->id][$year] ?? [];
            }

            if (self::total($counts) > 0 && count($priors) < count(self::PRIOR_CLASSES)) {
                $priors[] = ['year' => $year, 'counts' => $counts];
            }
        }

        if ($priors === []) {
            return null;
        }

        // Oldest first, this season last.
        $seasons = [];
        foreach (array_reverse($priors, true) as $index => $prior) {
            $seasons[] = [
                'year' => $prior['year'],
                'current' => false,
                'fillClass' => self::PRIOR_CLASSES[$index],
                'swatchClass' => self::PRIOR_SWATCHES[$index],
                'counts' => $prior['counts'],
            ];
        }
        $seasons[] = [
            'year' => $currentYear,
            'current' => true,
            'fillClass' => self::CURRENT_CLASS,
            'swatchClass' => self::CURRENT_SWATCH,
            'counts' => $currentCounts,
        ];

        $max = 0;
        foreach ($seasons as $season) {
            foreach ($season['counts'] as $counts) {
                $max = max($max, $counts === [] ? 0 : max($counts));
            }
        }
        $scaleMax = self::niceMax($max);

        $groupWidth = count($seasons) * self::BAR_WIDTH + (count($seasons) - 1) * self::BAR_GAP + self::GROUP_PADDING * 2;

        $charts = [];
        foreach ($ensembles as $ensemble) {
            $chart = self::chart($ensemble, $voiceParts, $seasons, $priors[0]['year'], $scaleMax, $groupWidth);

            if ($chart !== null) {
                $charts[] = $chart;
            }
        }

        return [
            'seasons' => array_map(fn (array $season): array => array_diff_key($season, ['counts' => true]), $seasons),
            'changeFromYear' => $priors[0]['year'],
            'ensembles' => $charts,
            'ticks' => array_map(
                fn (int $value): array => ['value' => $value, 'y' => self::y($value, $scaleMax)],
                [0, intdiv($scaleMax, 2), $scaleMax],
            ),
            'groupWidth' => $groupWidth,
        ];
    }

    /**
     * One Ensemble's grouped columns. Voice Parts with nothing in any
     * season are left out (Treble Chorus has no tenor/bass groups); an
     * Ensemble with nothing in any season draws no chart.
     *
     * @param  Collection<int, VoicePart>  $voiceParts
     * @param  list<array{year: int, current: bool, fillClass: string, swatchClass: string, counts: array<int, array<int, int>>}>  $seasons  oldest first, this season last
     * @return array<string, mixed>|null
     */
    private static function chart(Ensemble $ensemble, Collection $voiceParts, array $seasons, int $changeFromYear, int $scaleMax, float $groupWidth): ?array
    {
        $groups = [];
        $totals = array_fill_keys(array_column($seasons, 'year'), 0);
        $x = self::AXIS_WIDTH;

        foreach ($voiceParts as $voicePart) {
            $values = [];
            foreach ($seasons as $season) {
                $values[$season['year']] = (int) ($season['counts'][$ensemble->id][$voicePart->id] ?? 0);
            }

            if (array_sum($values) === 0) {
                continue;
            }

            $left = $x + self::GROUP_PADDING;
            $bars = [];
            foreach ($seasons as $season) {
                $value = $values[$season['year']];
                $totals[$season['year']] += $value;
                $bars[] = [
                    'year' => $season['year'],
                    'count' => $value,
                    'fillClass' => $season['fillClass'],
                    'path' => self::bar($left, $value, $scaleMax),
                ];
                $left += self::BAR_WIDTH + self::BAR_GAP;
            }

            $current = end($values);

            $groups[] = [
                'voicePart' => $voicePart,
                'bars' => $bars,
                'change' => self::signed($current - $values[$changeFromYear]),
                'centerX' => $x + $groupWidth / 2,
            ];

            $x += $groupWidth;
        }

        if ($groups === []) {
            return null;
        }

        $currentTotal = end($totals);

        return [
            'ensemble' => $ensemble,
            'totals' => $totals,
            'change' => self::signed($currentTotal - $totals[$changeFromYear]),
            'groups' => $groups,
            'width' => $x + 4,
            'height' => self::TOP_PAD + self::PLOT_HEIGHT + self::BOTTOM_PAD,
            'baselineY' => self::y(0, $scaleMax),
        ];
    }

    /**
     * @param  array<int, array<int, int>>  $counts  ensemble_id => voice_part_id => count
     */
    private static function total(array $counts): int
    {
        return array_sum(array_map('array_sum', $counts));
    }

    /**
     * A column path with a 4px rounded top and a square base. A zero
     * count draws nothing.
     */
    private static function bar(float $left, int $value, int $scaleMax): ?string
    {
        if ($value <= 0) {
            return null;
        }

        $base = self::y(0, $scaleMax);
        $top = self::y($value, $scaleMax);
        $w = self::BAR_WIDTH;
        $r = min(4.0, $w / 2, $base - $top);

        return sprintf(
            'M %.2f,%.2f L %.2f,%.2f Q %.2f,%.2f %.2f,%.2f L %.2f,%.2f Q %.2f,%.2f %.2f,%.2f L %.2f,%.2f Z',
            $left, $base,
            $left, $top + $r,
            $left, $top, $left + $r, $top,
            $left + $w - $r, $top,
            $left + $w, $top, $left + $w, $top + $r,
            $left + $w, $base,
        );
    }

    private static function y(int $value, int $scaleMax): float
    {
        return self::TOP_PAD + self::PLOT_HEIGHT * (1 - $value / $scaleMax);
    }

    /**
     * The smallest "clean" axis top at or above $max, even so the midpoint
     * tick is a whole number: 23 → 24, 38 → 40, 0 → 10.
     */
    public static function niceMax(int $max): int
    {
        if ($max <= 0) {
            return 10;
        }

        foreach ([2, 4, 6, 8, 10] as $step) {
            if ($max <= $step * 5) {
                return (int) (ceil($max / $step) * $step);
            }
        }

        return (int) (ceil($max / 20) * 20);
    }

    private static function signed(int $value): string
    {
        return match (true) {
            $value > 0 => '+'.$value,
            $value < 0 => '−'.abs($value),
            default => '0',
        };
    }
}
