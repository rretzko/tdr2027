<?php

declare(strict_types=1);

use App\Models\Ensemble;
use App\Models\Event;
use App\Models\VoicePart;
use App\Support\Charts\EnsemblePieCharts;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('each pie colors its own Voice Parts, so a small Ensemble in a many-part Version never repeats a color', function () {
    $event = Event::factory()->create();

    // Ten Voice Parts in the Version: more than the palette holds.
    $voiceParts = collect(range(1, 10))->map(fn (int $i): VoicePart => VoicePart::factory()->create(['abbr' => "V{$i}", 'sort_order' => $i]));

    // A four-part Ensemble spread across the Version's list, at positions
    // that collided when colors were assigned Version-wide (1 and 7).
    $middle = Ensemble::factory()->create(['event_id' => $event->id]);
    $middle->voiceParts()->attach($voiceParts->only([0, 3, 6, 9])->pluck('id'));

    // An eight-part Ensemble: exactly the palette's size.
    $high = Ensemble::factory()->create(['event_id' => $event->id]);
    $high->voiceParts()->attach($voiceParts->slice(1, 8)->pluck('id'));

    $counts = [
        $middle->id => [$voiceParts[0]->id => 5, $voiceParts[3]->id => 4, $voiceParts[6]->id => 3, $voiceParts[9]->id => 2],
        $high->id => $voiceParts->slice(1, 8)->mapWithKeys(fn (VoicePart $vp): array => [$vp->id => 6])->all(),
    ];

    [$middlePie, $highPie] = EnsemblePieCharts::build(collect([$middle->fresh(), $high->fresh()]), $voiceParts, $counts);

    $middleColors = array_column($middlePie['slices'], 'color');
    expect($middleColors)->toHaveCount(4);
    expect(array_unique($middleColors))->toHaveCount(4);
    expect($middleColors)->toBe(array_slice(EnsemblePieCharts::PALETTE, 0, 4));

    $highColors = array_column($highPie['slices'], 'color');
    expect(array_unique($highColors))->toHaveCount(8);
});

test('a Voice Part keeps its pie color in a year where an earlier Voice Part has no count', function () {
    $event = Event::factory()->create();
    $voiceParts = collect(range(1, 3))->map(fn (int $i): VoicePart => VoicePart::factory()->create(['abbr' => "V{$i}", 'sort_order' => $i]));
    $ensemble = Ensemble::factory()->create(['event_id' => $event->id]);
    $ensemble->voiceParts()->attach($voiceParts->pluck('id'));

    // The first Voice Part has nobody this year; the third still gets the
    // third color, not the second.
    $pie = EnsemblePieCharts::build(collect([$ensemble->fresh()]), $voiceParts, [
        $ensemble->id => [$voiceParts[1]->id => 4, $voiceParts[2]->id => 4],
    ])->first();

    expect(array_column($pie['slices'], 'color'))->toBe([EnsemblePieCharts::PALETTE[1], EnsemblePieCharts::PALETTE[2]]);
});
