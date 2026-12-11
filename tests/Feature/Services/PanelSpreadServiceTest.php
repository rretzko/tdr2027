<?php

declare(strict_types=1);

use App\Services\PanelSpreadService;

/**
 * One Room (id 1) with judges 1 and 2; candidate id => [judge 1, judge 2].
 *
 * @param  array<int, array{int, int}>  $scores
 * @return array<int, array{offset: int, rooms: array<int, array<int, int>>}>
 */
function panelSpreadSubtotals(array $scores): array
{
    return array_map(fn (array $pair): array => ['offset' => 0, 'rooms' => [1 => [1 => $pair[0], 2 => $pair[1]]]], $scores);
}

test('a result holds on the share of judge panels that give the same outcome', function () {
    // Lower is better, one place. Panels: (1,1) A 20 / B 26, (1,2) and (2,1)
    // A 24 / B 25, (2,2) A 28 / B 24: A keeps the place on three of four.
    $subtotals = panelSpreadSubtotals([10 => [10, 14], 11 => [13, 12], 12 => [20, 20]]);

    $rates = app(PanelSpreadService::class)->holdRates([10 => 24, 11 => 25, 12 => 40], [10 => true, 11 => false, 12 => false], $subtotals, false, 1);

    expect($rates)->toBe([10 => 0.75, 11 => 0.75, 12 => 1.0]);
});

test('higher-is-better lines re-draw from the top', function () {
    $subtotals = panelSpreadSubtotals([10 => [14, 10], 11 => [12, 13], 12 => [1, 1]]);

    $rates = app(PanelSpreadService::class)->holdRates([10 => 24, 11 => 25, 12 => 2], [10 => false, 11 => true, 12 => false], $subtotals, true, 1);

    // (1,1) A 28 / B 24: A wins; (1,2),(2,1) A 24 / B 25: B; (2,2) A 20 / B 26: B.
    expect($rates)->toBe([10 => 0.75, 11 => 0.75, 12 => 1.0]);
});

test('a line with nothing to decide holds for everyone', function () {
    $subtotals = panelSpreadSubtotals([10 => [10, 30], 11 => [30, 10]]);
    $service = app(PanelSpreadService::class);

    expect($service->holdRates([10 => 40, 11 => 40], [10 => true, 11 => true], $subtotals, false, 1))->toBe([10 => 1.0, 11 => 1.0])
        ->and($service->holdRates([10 => 40, 11 => 40], [10 => false, 11 => false], $subtotals, false, 1))->toBe([10 => 1.0, 11 => 1.0]);
});

test('too many panels to enumerate are sampled with a fixed seed, so results repeat', function () {
    // Five Rooms of three judges: 27^5 panels, over MAX_PANELS.
    $subtotals = [];
    foreach (range(1, 6) as $candidate) {
        foreach (range(1, 5) as $room) {
            $subtotals[$candidate]['rooms'][$room] = [($room * 10) + 1 => ($candidate * 3 + $room) % 7, ($room * 10) + 2 => ($candidate + $room) % 5, ($room * 10) + 3 => ($candidate * 2) % 6];
        }
        $subtotals[$candidate]['offset'] = 0;
    }
    $totals = array_map(fn (array $data): int => array_sum(array_map('array_sum', $data['rooms'])), $subtotals);
    asort($totals);
    $accepted = array_fill_keys(array_keys($totals), false);
    foreach (array_slice(array_keys($totals), 0, 3, true) as $id) {
        $accepted[$id] = true;
    }

    $service = app(PanelSpreadService::class);

    expect($service->holdRates($totals, $accepted, $subtotals, false, 42))
        ->toBe($service->holdRates($totals, $accepted, $subtotals, false, 42));
});
