<?php

declare(strict_types=1);

use App\Models\Ensemble;
use App\Models\Event;
use App\Models\VoicePart;
use App\Support\Charts\EnsembleSeasonComparison;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

uses(RefreshDatabase::class);

/**
 * @return array{mixed: Ensemble, treble: Ensemble, sopranoI: VoicePart, tenorI: VoicePart, ensembles: Collection<int, Ensemble>, voiceParts: Collection<int, VoicePart>}
 */
function seasonComparisonFixture(): array
{
    $event = Event::factory()->create();
    $mixed = Ensemble::factory()->create(['event_id' => $event->id, 'name' => 'Mixed Chorus']);
    $treble = Ensemble::factory()->create(['event_id' => $event->id, 'name' => 'Treble Chorus']);
    $sopranoI = VoicePart::factory()->create(['name' => 'Soprano I', 'abbr' => 'SI', 'sort_order' => 1]);
    $tenorI = VoicePart::factory()->create(['name' => 'Tenor I', 'abbr' => 'TI', 'sort_order' => 5]);

    return [
        'mixed' => $mixed,
        'treble' => $treble,
        'sopranoI' => $sopranoI,
        'tenorI' => $tenorI,
        'ensembles' => collect([$mixed, $treble]),
        'voiceParts' => collect([$sopranoI, $tenorI]),
    ];
}

test('draws every prior season with History beside this season, oldest first', function () {
    ['mixed' => $mixed, 'treble' => $treble, 'sopranoI' => $sopranoI, 'tenorI' => $tenorI, 'ensembles' => $ensembles, 'voiceParts' => $voiceParts] = seasonComparisonFixture();

    $current = [
        $mixed->id => [$sopranoI->id => 18, $tenorI->id => 12],
        $treble->id => [$sopranoI->id => 21],
    ];
    $history = [
        $mixed->id => [
            2026 => [$sopranoI->id => 15, $tenorI->id => 15],
            2025 => [$sopranoI->id => 10, $tenorI->id => 9],
        ],
        $treble->id => [2026 => [$sopranoI->id => 22], 2025 => [$sopranoI->id => 20]],
    ];

    $comparison = EnsembleSeasonComparison::build($ensembles, $voiceParts, 2027, $current, $history, [2026, 2025]);

    expect(array_column($comparison['seasons'], 'year'))->toBe([2025, 2026, 2027]);
    expect(array_column($comparison['seasons'], 'current'))->toBe([false, false, true]);
    expect($comparison['changeFromYear'])->toBe(2026);

    [$mixedChart, $trebleChart] = $comparison['ensembles'];

    expect($mixedChart['totals'])->toBe([2025 => 19, 2026 => 30, 2027 => 30]);
    expect($mixedChart['change'])->toBe('0');
    expect(array_column($mixedChart['groups'], 'change'))->toBe(['+3', '−3']);
    expect(array_column($mixedChart['groups'][0]['bars'], 'count'))->toBe([10, 15, 18]);

    // Treble has no tenors in any season, so that group is left out.
    expect($trebleChart['groups'])->toHaveCount(1);
    expect($trebleChart['groups'][0]['change'])->toBe('−1');

    // Shared scale: max 22 rounds up to a clean 24 with a whole midpoint.
    expect(array_column($comparison['ticks'], 'value'))->toBe([0, 12, 24]);

    // Totals chart: one group per Ensemble, one column per season, oldest
    // first, on its own scale (max total 30 → 30).
    $totals = $comparison['totals'];
    expect($totals['groups'])->toHaveCount(2);
    expect(array_column($totals['groups'][0]['bars'], 'count'))->toBe([19, 30, 30]);
    expect(array_column($totals['groups'][1]['bars'], 'count'))->toBe([20, 22, 21]);
    expect(array_column($totals['groups'][1]['bars'], 'year'))->toBe([2025, 2026, 2027]);
    expect($totals['groups'][1]['change'])->toBe('−1');
    expect(array_column($totals['ticks'], 'value'))->toBe([0, 15, 30]);
});

test('a prior season without History is skipped, and the change is from the most recent one drawn', function () {
    ['mixed' => $mixed, 'sopranoI' => $sopranoI, 'ensembles' => $ensembles, 'voiceParts' => $voiceParts] = seasonComparisonFixture();

    $current = [$mixed->id => [$sopranoI->id => 12]];
    $history = [$mixed->id => [2025 => [$sopranoI->id => 9]]];

    $comparison = EnsembleSeasonComparison::build($ensembles, $voiceParts, 2027, $current, $history, [2026, 2025]);

    expect(array_column($comparison['seasons'], 'year'))->toBe([2025, 2027]);
    expect($comparison['changeFromYear'])->toBe(2025);
    expect($comparison['ensembles'][0]['groups'][0]['change'])->toBe('+3');
});

test('a zero count draws no column, but its group and change still show', function () {
    ['mixed' => $mixed, 'sopranoI' => $sopranoI, 'tenorI' => $tenorI, 'ensembles' => $ensembles, 'voiceParts' => $voiceParts] = seasonComparisonFixture();

    $current = [$mixed->id => [$sopranoI->id => 5]];
    $history = [$mixed->id => [2026 => [$tenorI->id => 4]]];

    $groups = EnsembleSeasonComparison::build($ensembles, $voiceParts, 2027, $current, $history, [2026])['ensembles'][0]['groups'];

    expect($groups[0]['bars'][0]['path'])->toBeNull(); // 2026 soprano
    expect($groups[0]['bars'][1]['path'])->not->toBeNull();
    expect($groups[1]['bars'][1]['path'])->toBeNull(); // 2027 tenor
    expect($groups[1]['change'])->toBe('−4');
});

test('nothing is built before this season has accepted candidates or without any History', function () {
    ['mixed' => $mixed, 'sopranoI' => $sopranoI, 'ensembles' => $ensembles, 'voiceParts' => $voiceParts] = seasonComparisonFixture();

    $history = [$mixed->id => [2026 => [$sopranoI->id => 15]]];

    expect(EnsembleSeasonComparison::build($ensembles, $voiceParts, 2027, [], $history, [2026]))->toBeNull();
    expect(EnsembleSeasonComparison::build($ensembles, $voiceParts, 2027, [$mixed->id => [$sopranoI->id => 3]], [], [2026]))->toBeNull();
});

test('niceMax rounds up to a clean axis top with a whole midpoint', function () {
    expect(EnsembleSeasonComparison::niceMax(0))->toBe(10);
    expect(EnsembleSeasonComparison::niceMax(7))->toBe(8);
    expect(EnsembleSeasonComparison::niceMax(22))->toBe(24);
    expect(EnsembleSeasonComparison::niceMax(38))->toBe(40);
    expect(EnsembleSeasonComparison::niceMax(57))->toBe(60);
});
