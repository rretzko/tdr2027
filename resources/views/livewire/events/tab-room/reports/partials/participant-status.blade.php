@php
    $currentStatus = $candidate->getRawOriginal('status');
    $isAccepted = $currentStatus === \App\Enums\CandidateStatus::Accepted->value;
@endphp
@if ($canChangeStatus)
    <div class="w-40">
        <flux:select
            size="sm"
            aria-label="Status for {{ $candidate->student->user->name }}"
            wire:key="status-{{ $candidate->id }}-{{ $currentStatus }}"
            x-on:change="$wire.setStatus({{ $candidate->id }}, $event.target.value)"
        >
            @foreach ($statusOptions as $option)
                <flux:select.option value="{{ $option->value }}" :selected="$option->value === $currentStatus">{{ $option->label() }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>
@else
    <flux:badge size="sm" :color="$isAccepted ? 'green' : 'zinc'">{{ \App\Enums\CandidateStatus::from($currentStatus)->label() }}</flux:badge>
@endif
