@php
    $groups = [
        \App\Services\ScorecardSummaryService::TONE_ATTENTION => ['Needs attention', 'exclamation-triangle', 'text-amber-600 dark:text-amber-400'],
        \App\Services\ScorecardSummaryService::TONE_NOTE => ['Worth knowing', 'light-bulb', 'text-blue-600 dark:text-blue-400'],
        \App\Services\ScorecardSummaryService::TONE_GOOD => ['Went well', 'check-circle', 'text-green-600 dark:text-green-400'],
    ];
    $tabLabels = ['registration' => 'Registration', 'adjudication' => 'Adjudication', 'selection' => 'Selection'];
    $findings = collect($summary['findings'])->groupBy('tone');
@endphp

<div class="mb-10">
    <div class="flex flex-wrap items-start justify-between gap-3 mb-6">
        <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400 max-w-3xl">
            The top findings from the Registration, Adjudication and Selection tabs, in plain language.
            @if ($summary['source'] === 'snapshot')
                Frozen when the Version closed ({{ $summary['asOf']->forDisplay()->format('M j, Y') }}), like the analytics report.
            @else
                As of {{ $summary['asOf']->forDisplay()->format('M j, g:i a') }}; updates every few minutes.
            @endif
        </flux:text>
        @if ($summary['source'] === 'live')
            <flux:button size="sm" variant="ghost" icon="arrow-path" wire:click="refreshSummary">Refresh</flux:button>
        @endif
    </div>

    @if ($summary['findings'] === [])
        <flux:callout icon="information-circle">
            <flux:callout.heading>Nothing to summarize yet</flux:callout.heading>
            <flux:callout.text>Findings appear as registrations, judging and results come in.</flux:callout.text>
        </flux:callout>
    @else
        @php $number = 0; @endphp
        @foreach ($groups as $tone => [$heading, $icon, $color])
            @if ($findings->has($tone))
                <div class="flex items-center gap-2 mb-3">
                    <flux:icon :name="$icon" variant="mini" class="{{ $color }}" />
                    <flux:heading size="lg">{{ $heading }}</flux:heading>
                </div>

                <div class="space-y-3 mb-8">
                    @foreach ($findings[$tone] as $finding)
                        @php $number++; @endphp
                        <flux:card class="flex gap-4" wire:key="finding-{{ $number }}">
                            <div class="shrink-0 w-6 text-right text-lg font-semibold tabular-nums text-zinc-400 dark:text-zinc-500">{{ $number }}</div>
                            <div class="min-w-0 flex-1 space-y-1">
                                <flux:heading size="md">{{ $finding['headline'] }}</flux:heading>
                                <flux:text>{{ $finding['detail'] }}</flux:text>
                                <flux:button size="xs" variant="ghost" icon-trailing="arrow-right" class="-ml-2" wire:click="$set('tab', '{{ $finding['tab'] }}')">
                                    See {{ $tabLabels[$finding['tab']] }}
                                </flux:button>
                            </div>
                        </flux:card>
                    @endforeach
                </div>
            @endif
        @endforeach
    @endif
</div>
