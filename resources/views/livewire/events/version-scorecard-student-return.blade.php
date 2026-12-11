@php
    $notRegisteredLabel = $studentReturn['final'] ? 'On a roster, not registered' : 'On a roster, not registered yet';
    $gradeLabel = fn (?int $grade): string => $grade === null ? 'Grade unknown' : 'Grade '.$grade;
    $backOf = fn (array $tally): string => $tally['students'] === 0
        ? '—'
        : $tally['registered'].' of '.$tally['students'].' ('.(int) round(100 * $tally['registered'] / $tally['students']).'%)';
    $acceptedAgain = fn (array $row): string => $row['decided'] === 0
        ? '—'
        : $row['acceptedAgain'].' of '.$row['decided'].' ('.(int) round(100 * $row['acceptedAgain'] / $row['decided']).'%)';
    $tiles = [
        ['Could come back', number_format($studentReturn['couldReturn']), $studentReturn['graduated'] > 0 ? number_format($studentReturn['graduated']).' seniors graduated' : null],
        ['Registered again', number_format($studentReturn['registered']).' ('.$studentReturn['registeredPercent'].'%)', null],
        ["This year's registrants", number_format($studentReturn['current']['registrants']), number_format($studentReturn['current']['returning']).' back from last year, '.number_format($studentReturn['current']['newSinceLastYear']).' new since last year'],
    ];
@endphp

<div class="mb-10">
    <flux:heading size="lg" class="mb-1">Student return</flux:heading>
    <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400 max-w-3xl mb-4">
        Students registered for {{ $studentReturn['prior']->name }}, not counting its seniors, and whether they registered again, by last year's result.
        A student counts as back at any school.
        @unless ($studentReturn['final'])
            Until the Postmark Deadline, students may still register.
        @endunless
    </flux:text>

    <div class="grid gap-4 sm:grid-cols-3 mb-6">
        @foreach ($tiles as [$label, $value, $note])
            <flux:card class="space-y-1">
                <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">{{ $label }}</flux:text>
                <div class="text-lg font-semibold tabular-nums text-zinc-800 dark:text-white">{{ $value }}</div>
                @if ($note !== null)
                    <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">{{ $note }}</flux:text>
                @endif
            </flux:card>
        @endforeach
    </div>

    {{-- By last year's result --}}
    <flux:heading size="md" class="mb-1">By last year's result</flux:heading>
    <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400 max-w-3xl mb-3">
        A student on a roster but not registered is still on a teacher's list this year, so not coming back was a choice, not eligibility.
        @if ($studentReturn['resultsReleased'])
            Accepted this year counts those back with a result this year.
        @endif
    </flux:text>

    {{-- Mobile: cards --}}
    <div class="space-y-3 md:hidden mb-6">
        @foreach ($studentReturn['outcomes'] as $row)
            <flux:card class="space-y-1" wire:key="m-return-{{ $row['key'] }}">
                <div class="flex items-center justify-between gap-2">
                    <flux:heading size="sm">{{ $row['label'] }}</flux:heading>
                    <flux:text size="sm" class="tabular-nums">{{ $row['students'] }} last year</flux:text>
                </div>
                <flux:text size="sm" class="tabular-nums">Registered again: <span class="font-semibold text-zinc-800 dark:text-white">{{ $row['registered'] }} ({{ $row['registeredPercent'] }}%)</span></flux:text>
                <flux:text size="sm" class="tabular-nums text-zinc-500 dark:text-zinc-400">{{ $notRegisteredLabel }}: {{ $row['onRosterOnly'] }} · Not on a roster: {{ $row['notOnRoster'] }}</flux:text>
                @if ($studentReturn['resultsReleased'])
                    <flux:text size="sm" class="tabular-nums">Accepted this year: {{ $acceptedAgain($row) }}</flux:text>
                @endif
            </flux:card>
        @endforeach
    </div>

    {{-- md+: table --}}
    <flux:table class="hidden md:table mb-6">
        <flux:table.columns>
            <flux:table.column>Last year</flux:table.column>
            <flux:table.column align="end">Students</flux:table.column>
            <flux:table.column align="end">Registered again</flux:table.column>
            <flux:table.column align="end">{{ $notRegisteredLabel }}</flux:table.column>
            <flux:table.column align="end">Not on a roster</flux:table.column>
            @if ($studentReturn['resultsReleased'])
                <flux:table.column align="end">Accepted this year</flux:table.column>
            @endif
        </flux:table.columns>
        <flux:table.rows>
            @foreach ($studentReturn['outcomes'] as $row)
                <flux:table.row :key="'return-'.$row['key']">
                    <flux:table.cell class="font-medium">{{ $row['label'] }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular-nums">{{ $row['students'] }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular-nums font-medium">{{ $row['registered'] }} ({{ $row['registeredPercent'] }}%)</flux:table.cell>
                    <flux:table.cell align="end" class="tabular-nums">{{ $row['onRosterOnly'] }}</flux:table.cell>
                    <flux:table.cell align="end" class="tabular-nums">{{ $row['notOnRoster'] }}</flux:table.cell>
                    @if ($studentReturn['resultsReleased'])
                        <flux:table.cell align="end" class="tabular-nums">{{ $acceptedAgain($row) }}</flux:table.cell>
                    @endif
                </flux:table.row>
            @endforeach
        </flux:table.rows>
    </flux:table>

    {{-- By grade last year --}}
    @if ($studentReturn['grades'] !== [])
        <flux:heading size="md" class="mb-1">Registered again, by grade last year</flux:heading>
        <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400 max-w-3xl mb-3">
            Younger students who weren't accepted are the ones the event can lose for the most years.
        </flux:text>

        {{-- Mobile: cards --}}
        <div class="space-y-3 md:hidden">
            @foreach ($studentReturn['grades'] as $row)
                <flux:card class="space-y-1" wire:key="m-return-grade-{{ $loop->index }}">
                    <flux:heading size="sm">{{ $gradeLabel($row['grade']) }}</flux:heading>
                    <flux:text size="sm" class="tabular-nums">Accepted: {{ $backOf($row['accepted']) }}</flux:text>
                    <flux:text size="sm" class="tabular-nums">Not accepted: {{ $backOf($row['notAccepted']) }}</flux:text>
                </flux:card>
            @endforeach
        </div>

        {{-- md+: table --}}
        <flux:table class="hidden md:table">
            <flux:table.columns>
                <flux:table.column>Grade last year</flux:table.column>
                <flux:table.column align="end">Accepted, back</flux:table.column>
                <flux:table.column align="end">Not accepted, back</flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($studentReturn['grades'] as $row)
                    <flux:table.row :key="'return-grade-'.$loop->index">
                        <flux:table.cell class="font-medium">{{ $gradeLabel($row['grade']) }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums">{{ $backOf($row['accepted']) }}</flux:table.cell>
                        <flux:table.cell align="end" class="tabular-nums">{{ $backOf($row['notAccepted']) }}</flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</div>
