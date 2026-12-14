@props(['comparison'])

{{-- This season vs the prior seasons with History, per Ensemble and Voice
     Part (App\Support\Charts\EnsembleSeasonComparison). Columns run oldest
     to newest: gray for prior seasons (older = fainter), blue for this
     season. Every group's exact counts are on hover/focus and in its
     accessible name; the signed change under each group is printed, and
     the History table beside this carries the prior seasons' figures, so
     nothing rests on the gray columns alone. --}}
@if ($comparison !== null)
    @php
        $axisWidth = \App\Support\Charts\EnsembleSeasonComparison::AXIS_WIDTH;
        $currentYear = collect($comparison['seasons'])->firstWhere('current', true)['year'];
    @endphp
    <div x-data="{ hovered: null }">
        <div class="flex flex-wrap items-center gap-4 mb-3 text-sm text-zinc-600 dark:text-zinc-300">
            @foreach ($comparison['seasons'] as $season)
                <span class="inline-flex items-center gap-1.5">
                    <span class="inline-block size-3 rounded-sm {{ $season['swatchClass'] }}"></span>
                    {{ $season['year'] }}{{ $season['current'] ? ' (this season)' : '' }}
                </span>
            @endforeach
            <span class="text-zinc-500 dark:text-zinc-400">Change is from {{ $comparison['changeFromYear'] }}.</span>
        </div>

        {{-- Total accepted per Ensemble, one column per season, value on
             each cap. Its own scale: totals dwarf any one Voice Part. The x-axis
             uses ensembles.abbreviation, upper-cased (full name in the hover readout
             and accessible name), falling back to the name if blank. --}}
        @php $totals = $comparison['totals']; @endphp
        <div class="mb-6">
            <flux:text class="font-semibold mb-2">Total Accepted</flux:text>

            <div class="overflow-x-auto">
                <svg
                    viewBox="0 0 {{ $totals['width'] }} {{ $totals['height'] }}"
                    width="{{ $totals['width'] }}"
                    height="{{ $totals['height'] }}"
                    class="max-w-none"
                    role="img"
                    aria-label="Total accepted per ensemble, {{ collect($comparison['seasons'])->pluck('year')->implode(', ') }}"
                >
                    @foreach ($totals['ticks'] as $tick)
                        <line
                            x1="{{ $axisWidth }}"
                            x2="{{ $totals['width'] }}"
                            y1="{{ $tick['y'] }}"
                            y2="{{ $tick['y'] }}"
                            class="stroke-zinc-200 dark:stroke-zinc-700"
                            stroke-width="1"
                        />
                        <text
                            x="{{ $axisWidth - 6 }}"
                            y="{{ $tick['y'] }}"
                            text-anchor="end"
                            dominant-baseline="central"
                            class="fill-zinc-500 dark:fill-zinc-400 text-[11px] tabular-nums"
                        >{{ $tick['value'] }}</text>
                    @endforeach

                    @foreach ($totals['groups'] as $group)
                        @php
                            $readout = $group['ensemble']->name.': '
                                .collect($group['bars'])->map(fn ($bar) => "{$bar['count']} in {$bar['year']}")->implode(', ')
                                ." ({$group['change']})";
                            $groupKey = "total-{$group['ensemble']->id}";
                        @endphp
                        <g
                            class="transition-opacity"
                            :class="hovered && hovered.key !== @js($groupKey) ? 'opacity-50' : ''"
                        >
                            @foreach ($group['bars'] as $bar)
                                @if ($bar['path'])
                                    <path d="{{ $bar['path'] }}" class="{{ $bar['fillClass'] }}" />
                                @endif
                                <text
                                    x="{{ $bar['labelX'] }}"
                                    y="{{ $bar['labelY'] }}"
                                    text-anchor="middle"
                                    class="fill-zinc-600 dark:fill-zinc-300 text-[11px] tabular-nums"
                                >{{ $bar['count'] }}</text>
                            @endforeach
                        </g>

                        <text
                            x="{{ $group['centerX'] }}"
                            y="{{ $totals['baselineY'] + 14 }}"
                            text-anchor="middle"
                            class="fill-zinc-600 dark:fill-zinc-300 text-[11px] font-semibold"
                        >{{ $group['ensemble']->abbreviation ? mb_strtoupper($group['ensemble']->abbreviation) : $group['ensemble']->name }}</text>
                        <text
                            x="{{ $group['centerX'] }}"
                            y="{{ $totals['baselineY'] + 28 }}"
                            text-anchor="middle"
                            class="fill-zinc-500 dark:fill-zinc-400 text-[11px] tabular-nums"
                        >{{ $group['change'] }}</text>

                        <rect
                            x="{{ $group['centerX'] - $totals['groupWidth'] / 2 }}"
                            y="0"
                            width="{{ $totals['groupWidth'] }}"
                            height="{{ $totals['height'] }}"
                            fill="transparent"
                            tabindex="0"
                            role="img"
                            aria-label="{{ $readout }}"
                            class="outline-none"
                            x-on:mouseenter="hovered = { key: @js($groupKey), text: @js($readout) }"
                            x-on:mouseleave="hovered = null"
                            x-on:focus="hovered = { key: @js($groupKey), text: @js($readout) }"
                            x-on:blur="hovered = null"
                        ><title>{{ $readout }}</title></rect>
                    @endforeach

                    <line
                        x1="{{ $axisWidth }}"
                        x2="{{ $totals['width'] }}"
                        y1="{{ $totals['baselineY'] }}"
                        y2="{{ $totals['baselineY'] }}"
                        class="stroke-zinc-300 dark:stroke-zinc-600"
                        stroke-width="1"
                    />
                </svg>
            </div>
        </div>

        <flux:text class="font-semibold mb-2">By Voice Part</flux:text>
        <div class="flex flex-wrap gap-8">
            @foreach ($comparison['ensembles'] as $chart)
                <div wire:key="season-comparison-{{ $chart['ensemble']->id }}">
                    <flux:text class="font-semibold">{{ $chart['ensemble']->name }}</flux:text>
                    <flux:text size="sm" class="text-zinc-500 mb-2">
                        {{ collect($chart['totals'])->map(fn ($total, $year) => "{$year}: {$total}")->implode(' · ') }} ({{ $chart['change'] }})
                    </flux:text>

                    <div class="overflow-x-auto">
                        <svg
                            viewBox="0 0 {{ $chart['width'] }} {{ $chart['height'] }}"
                            width="{{ $chart['width'] }}"
                            height="{{ $chart['height'] }}"
                            class="max-w-none"
                            role="img"
                            aria-label="{{ $chart['ensemble']->name }}: accepted by voice part, {{ collect($comparison['seasons'])->pluck('year')->implode(', ') }}"
                        >
                            {{-- Gridlines + y-axis ticks --}}
                            @foreach ($comparison['ticks'] as $tick)
                                <line
                                    x1="{{ $axisWidth }}"
                                    x2="{{ $chart['width'] }}"
                                    y1="{{ $tick['y'] }}"
                                    y2="{{ $tick['y'] }}"
                                    class="stroke-zinc-200 dark:stroke-zinc-700"
                                    stroke-width="1"
                                />
                                <text
                                    x="{{ $axisWidth - 6 }}"
                                    y="{{ $tick['y'] }}"
                                    text-anchor="end"
                                    dominant-baseline="central"
                                    class="fill-zinc-500 dark:fill-zinc-400 text-[11px] tabular-nums"
                                >{{ $tick['value'] }}</text>
                            @endforeach

                            @foreach ($chart['groups'] as $group)
                                @php
                                    $readout = $group['voicePart']->abbr.': '
                                        .collect($group['bars'])->map(fn ($bar) => "{$bar['count']} in {$bar['year']}")->implode(', ')
                                        ." ({$group['change']})";
                                    $groupKey = "{$chart['ensemble']->id}-{$group['voicePart']->id}";
                                @endphp
                                <g
                                    class="transition-opacity"
                                    :class="hovered && hovered.key !== @js($groupKey) ? 'opacity-50' : ''"
                                >
                                    @foreach ($group['bars'] as $bar)
                                        @if ($bar['path'])
                                            <path d="{{ $bar['path'] }}" class="{{ $bar['fillClass'] }}" />
                                        @endif
                                    @endforeach
                                </g>

                                <text
                                    x="{{ $group['centerX'] }}"
                                    y="{{ $chart['baselineY'] + 14 }}"
                                    text-anchor="middle"
                                    class="fill-zinc-600 dark:fill-zinc-300 text-[11px] font-semibold"
                                >{{ $group['voicePart']->abbr }}</text>
                                <text
                                    x="{{ $group['centerX'] }}"
                                    y="{{ $chart['baselineY'] + 28 }}"
                                    text-anchor="middle"
                                    class="fill-zinc-500 dark:fill-zinc-400 text-[11px] tabular-nums"
                                >{{ $group['change'] }}</text>

                                {{-- Hit target: the whole group's column, taller than the marks. --}}
                                <rect
                                    x="{{ $group['centerX'] - $comparison['groupWidth'] / 2 }}"
                                    y="0"
                                    width="{{ $comparison['groupWidth'] }}"
                                    height="{{ $chart['height'] }}"
                                    fill="transparent"
                                    tabindex="0"
                                    role="img"
                                    aria-label="{{ $group['voicePart']->name }}: {{ collect($group['bars'])->map(fn ($bar) => "{$bar['count']} in {$bar['year']}")->implode(', ') }} ({{ $group['change'] }})"
                                    class="outline-none"
                                    x-on:mouseenter="hovered = { key: @js($groupKey), text: @js($readout) }"
                                    x-on:mouseleave="hovered = null"
                                    x-on:focus="hovered = { key: @js($groupKey), text: @js($readout) }"
                                    x-on:blur="hovered = null"
                                ><title>{{ $readout }}</title></rect>
                            @endforeach

                            {{-- Baseline over the column bases. --}}
                            <line
                                x1="{{ $axisWidth }}"
                                x2="{{ $chart['width'] }}"
                                y1="{{ $chart['baselineY'] }}"
                                y2="{{ $chart['baselineY'] }}"
                                class="stroke-zinc-300 dark:stroke-zinc-600"
                                stroke-width="1"
                            />
                        </svg>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="h-5 text-sm mt-1" x-text="hovered ? hovered.text : ''"></div>
    </div>
@endif
