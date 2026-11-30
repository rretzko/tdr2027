<div>
    {{-- Breadcrumb --}}
    <div class="flex items-center gap-2 mb-1 text-sm text-zinc-500">
        <a href="{{ route('events.show', $version->event) }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">{{ $version->event->name }}</a>
        <flux:icon.chevron-right variant="micro" class="text-zinc-400" />
        <a href="{{ route('events.versions.reports', $version) }}" wire:navigate class="hover:text-zinc-800 dark:hover:text-zinc-200">Reports</a>
        <flux:icon.chevron-right variant="micro" class="text-zinc-400" />
        <span>Payment Reconciliation</span>
    </div>

    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3 mb-6">
        <div>
            <flux:heading size="xl">Payment Reconciliation</flux:heading>
            <flux:text size="sm" class="text-zinc-500">{{ $version->name }} — balances and unreconciled payments</flux:text>
        </div>

        <div class="flex gap-2">
            <flux:button size="sm" variant="outline" icon="arrow-down-tray" :href="route('events.versions.reports.payment-reconciliation.export', ['version' => $version, 'format' => 'pdf', 'search' => $search, 'fee' => $fee])" target="_blank">
                Export PDF
            </flux:button>
            <flux:button size="sm" variant="outline" icon="arrow-down-tray" :href="route('events.versions.reports.payment-reconciliation.export', ['version' => $version, 'format' => 'csv', 'search' => $search, 'fee' => $fee])">
                Export CSV
            </flux:button>
        </div>
    </div>

    @php
        $balanceBadge = function (int $cents) {
            if ($cents > 0) {
                return ['color' => 'red', 'label' => '$'.number_format($cents / 100, 2).' due'];
            }
            if ($cents < 0) {
                return ['color' => 'blue', 'label' => '$'.number_format(abs($cents) / 100, 2).' overpaid'];
            }
            return ['color' => 'green', 'label' => 'Paid in full'];
        };
    @endphp

    {{-- Waived column/card only once this Version has any waivers
         (docs/plans/student-fee-waivers.md), so other Versions look unchanged. --}}
    @php $hasWaivers = $versionTotals['waivedCents'] > 0; @endphp

    <div class="mb-6 flex flex-col gap-2 sm:flex-row sm:items-end">
        <flux:select wire:model.live="fee" label="Fee" class="sm:max-w-xs">
            <flux:select.option value="">All fees</flux:select.option>
            @foreach ($feeOptions as $option)
                <flux:select.option value="{{ $option->value }}">{{ $option->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        @if ($canViewPaymentDetails)
            <flux:button size="sm" variant="outline" icon="arrow-down-tray" :href="route('events.versions.reports.payment-reconciliation.export', ['version' => $version, 'format' => 'csv', 'fee' => $fee, 'detail' => 'payments'])">Payments CSV</flux:button>
        @endif
    </div>

    @if ($unrecordedRefunds->isNotEmpty())
        <div class="mb-8">
            <flux:heading size="lg" class="mb-1">Refunds to record</flux:heading>
            <flux:text size="sm" class="text-zinc-500 mb-3">The payment service reported these partial refunds. Choose the student each one was for.</flux:text>
            <div class="space-y-3">
                @foreach ($unrecordedRefunds as $entry)
                    <flux:card size="sm">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <span class="font-medium">${{ number_format($entry['unrecordedCents'] / 100, 2) }}</span>
                                <span class="text-zinc-500">refunded from a ${{ number_format($entry['transaction']->amountInDollars(), 2) }} payment{{ $entry['transaction']->school ? ' — '.$entry['transaction']->school->name : '' }}</span>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">Order {{ $entry['transaction']->vendor_transaction_id }}</div>
                            </div>
                            <flux:button size="sm" variant="primary" wire:click="openRefund({{ $entry['transaction']->id }})">Record refund</flux:button>
                        </div>
                    </flux:card>
                @endforeach
            </div>
        </div>

        <flux:modal name="record-refund" class="w-full max-w-md">
            @if ($refundEntry)
                <form wire:submit="saveRefund" class="space-y-4">
                    <flux:heading size="lg">Record refund</flux:heading>
                    <flux:select wire:model="refundCandidateId" label="Student" placeholder="Select a student...">
                        @foreach ($refundEntry['transaction']->allocations as $allocation)
                            <flux:select.option value="{{ $allocation->candidate_id }}">{{ $allocation->candidate->student->user->sort_name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:input wire:model="refundAmount" label="Amount" type="number" step="0.01" min="0.01" />
                    <div class="flex justify-end gap-2">
                        <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                        <flux:button type="submit" variant="primary">Save</flux:button>
                    </div>
                </form>
            @endif
        </flux:modal>
    @endif

    {{-- Version-level rollup --}}
    <div @class(['grid grid-cols-1 gap-4 mb-8', 'sm:grid-cols-3' => ! $hasWaivers, 'sm:grid-cols-2 lg:grid-cols-4' => $hasWaivers])>
        <flux:card size="sm">
            <flux:text size="sm" class="text-zinc-500">Total Due</flux:text>
            <flux:heading size="lg">${{ number_format($versionTotals['dueCents'] / 100, 2) }}</flux:heading>
        </flux:card>
        @if ($hasWaivers)
            <flux:card size="sm">
                <flux:text size="sm" class="text-zinc-500">Total Waived</flux:text>
                <flux:heading size="lg">${{ number_format($versionTotals['waivedCents'] / 100, 2) }}</flux:heading>
            </flux:card>
        @endif
        <flux:card size="sm">
            <flux:text size="sm" class="text-zinc-500">Total Paid</flux:text>
            <flux:heading size="lg">${{ number_format($versionTotals['paidCents'] / 100, 2) }}</flux:heading>
        </flux:card>
        <flux:card size="sm">
            <flux:text size="sm" class="text-zinc-500">Version Balance</flux:text>
            @php $versionBadge = $balanceBadge($versionTotals['balanceCents']); @endphp
            <flux:heading size="lg">
                <flux:badge color="{{ $versionBadge['color'] }}">{{ $versionBadge['label'] }}</flux:badge>
            </flux:heading>
        </flux:card>
    </div>

    @if ($ensembleTotals->isNotEmpty())
        <div class="mb-8">
            <flux:heading size="lg" class="mb-3">Balances by Ensemble</flux:heading>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                @foreach ($ensembleTotals as $name => $totals)
                    @php $badge = $balanceBadge($totals['balanceCents']); @endphp
                    <flux:card size="sm">
                        <div class="flex items-start justify-between gap-3">
                            <flux:heading size="base">{{ $name }}</flux:heading>
                            <flux:badge size="sm" color="{{ $badge['color'] }}">{{ $badge['label'] }}</flux:badge>
                        </div>
                        <div class="mt-1 text-sm text-zinc-500">
                            {{ $totals['count'] }} {{ \Illuminate\Support\Str::plural('student', $totals['count']) }} — due ${{ number_format($totals['dueCents'] / 100, 2) }}, paid ${{ number_format($totals['paidCents'] / 100, 2) }}@if ($totals['pendingCents'] > 0), pending ${{ number_format($totals['pendingCents'] / 100, 2) }}@endif
                        </div>
                    </flux:card>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Purchase Orders on File: promised, not yet received --}}
    @if ($purchaseOrders->isNotEmpty())
        <div class="mb-8">
            <flux:heading size="lg" class="mb-1">Purchase Orders on File</flux:heading>
            <flux:text size="sm" class="text-zinc-500 mb-3">
                A purchase order isn't money received. Its students stay outstanding until you mark it received; anything short stays outstanding.
            </flux:text>
            <div class="space-y-3">
                @foreach ($purchaseOrders as $purchaseOrder)
                    <flux:card size="sm" wire:key="po-{{ $purchaseOrder->id }}">
                        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <span class="font-medium">${{ number_format($purchaseOrder->amount / 100, 2) }}</span>
                                @if ($purchaseOrder->school)
                                    <span class="text-zinc-500"> — {{ $purchaseOrder->school->name }}</span>
                                @endif
                                @if ($purchaseOrder->payerTeacher)
                                    <span class="text-zinc-500"> ({{ $purchaseOrder->payerTeacher->user->name }})</span>
                                @endif
                                @if ($purchaseOrder->reference_number)
                                    <div class="text-sm text-zinc-500">PO #{{ $purchaseOrder->reference_number }}</div>
                                @endif
                                <div class="text-sm text-zinc-500">
                                    {{ \App\Enums\FeeType::tryFrom((string) $purchaseOrder->getRawOriginal('fee_type'))?->label() ?? 'Fee' }},
                                    recorded {{ $purchaseOrder->created_at?->forDisplay()->format('M j, Y') }}
                                    @if ($purchaseOrder->unallocatedAmount() > 0)
                                        &middot; <span class="text-amber-600 dark:text-amber-400">${{ number_format($purchaseOrder->unallocatedAmount() / 100, 2) }} not yet tied to students</span>
                                    @endif
                                </div>
                            </div>
                            <flux:button size="sm" variant="primary" icon="check" wire:click="openReceive({{ $purchaseOrder->id }})">Mark received</flux:button>
                        </div>
                    </flux:card>
                @endforeach
            </div>
        </div>
    @endif

    {{-- Needs Reconciliation --}}
    <div class="mb-8">
        <flux:heading size="lg" class="mb-1">Needs Reconciliation</flux:heading>
        <flux:text size="sm" class="text-zinc-500 mb-3">
            @if ($unallocatedCents > 0) <span class="font-medium">${{ number_format($unallocatedCents / 100, 2) }} unallocated.</span> @endif
            Payments not yet fully allocated to specific candidates — they don't count toward any school's balance
            above until allocated.
        </flux:text>

        @if ($needsReconciliation->isEmpty())
            <flux:callout variant="success" icon="check-circle">
                <flux:callout.text>Nothing needs reconciliation right now.</flux:callout.text>
            </flux:callout>
        @else
            <div class="space-y-3">
                @foreach ($needsReconciliation as $transaction)
                    <flux:card size="sm">
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <span class="font-medium">${{ number_format($transaction->amountInDollars(), 2) }}</span>
                                <span class="text-zinc-500"> total</span>
                                @if ($transaction->school)
                                    <span class="text-zinc-500"> — {{ $transaction->school->name }}</span>
                                @endif
                                @if ($transaction->payerTeacher)
                                    <span class="text-zinc-500"> ({{ $transaction->payerTeacher->user->name }})</span>
                                @endif
                                @if ($transaction->isPromised())
                                    <flux:badge size="sm" color="amber" icon="document-text" class="ml-1">PO on file</flux:badge>
                                @endif
                                <div class="text-sm text-amber-600 dark:text-amber-400">
                                    ${{ number_format($transaction->unallocatedAmount() / 100, 2) }} still unallocated
                                </div>
                                @if ($transaction->reference_number)
                                    <div class="text-sm text-zinc-500">Ref: {{ $transaction->reference_number }}</div>
                                @endif
                            </div>
                            <flux:button size="sm" variant="primary" wire:click="openAllocate({{ $transaction->id }})">
                                Allocate
                            </flux:button>
                        </div>
                    </flux:card>
                @endforeach
            </div>
        @endif
    </div>

    {{-- School balances --}}
    <div class="mb-8">
        <flux:heading size="lg" class="mb-3">Balances by School</flux:heading>

        <flux:input wire:model.live.debounce.300ms="search" placeholder="{{ $feeType ? 'Search by student, school, or teacher...' : 'Search by school...' }}" icon="magnifying-glass" class="sm:max-w-sm mb-4" />

        @if ($schoolRows->isEmpty())
            <flux:text class="text-zinc-500">
                {{ $search !== '' ? 'No schools match your search.' : 'No registered candidates yet.' }}
            </flux:text>
        @else
            {{-- Cards below md:, table at md:+ --}}
            <div class="md:hidden space-y-3">
                @foreach ($schoolRows as $row)
                    @php $badge = $balanceBadge($row['balanceCents']); @endphp
                    <flux:card size="sm">
                        <div class="flex items-start justify-between gap-3 mb-2">
                            <flux:heading size="base">{{ $row['school']->name ?? '—' }}</flux:heading>
                            <flux:badge color="{{ $badge['color'] }}" size="sm">{{ $badge['label'] }}</flux:badge>
                        </div>
                        @foreach ($row['teachers'] as $teacher)
                            @php $cell = \App\Support\Reports\TeacherDisplay::cellPhoneFormatted($teacher); @endphp
                            <div class="mb-2">
                                <flux:text size="sm" class="text-zinc-500">{{ $teacher->user->name }}</flux:text>
                                @if ($teacher->user->email)
                                    <div class="pl-3 text-xs text-zinc-500 dark:text-zinc-400">{{ $teacher->user->email }}</div>
                                @endif
                                @if ($cell)
                                    <div class="pl-3 text-xs text-zinc-500 dark:text-zinc-400">{{ $cell }}</div>
                                @endif
                            </div>
                        @endforeach
                        <div class="text-sm text-zinc-500">
                            {{ $row['count'] }} {{ $feeType === \App\Enums\FeeType::Participation ? 'accepted' : 'registered' }} — due ${{ number_format($row['dueCents'] / 100, 2) }}, paid ${{ number_format($row['paidCents'] / 100, 2) }}
                            @if ($row['waivedCents'] > 0)
                                , waived ${{ number_format($row['waivedCents'] / 100, 2) }} ({{ $row['waivedCount'] }} {{ \Illuminate\Support\Str::plural('student', $row['waivedCount']) }})
                            @endif
                        </div>
                        @if ($row['collectedCents'] !== 0)
                            <div class="text-xs text-zinc-500 dark:text-zinc-400">Teacher has collected ${{ number_format($row['collectedCents'] / 100, 2) }} from students (not yet received)</div>
                        @endif
                        @if ($row['promisedCents'] !== 0)
                            <div class="text-xs text-zinc-500 dark:text-zinc-400">PO on file ${{ number_format($row['promisedCents'] / 100, 2) }} (not yet received)</div>
                        @endif
                        @if ($row['school'] && (($canViewPaymentDetails && $row['paidCents'] !== 0) || $canWaiveFees))
                            <div class="mt-3 flex flex-wrap gap-2">
                                @if ($canViewPaymentDetails && $row['paidCents'] !== 0)
                                    <flux:button size="sm" variant="outline" icon="eye" wire:click="showPaymentDetails({{ $row['school']->id }})">Details</flux:button>
                                @endif
                                @if ($canWaiveFees)
                                    <flux:button size="sm" variant="outline" icon="receipt-percent" wire:click="showFeeWaivers({{ $row['school']->id }})">Fee waivers</flux:button>
                                @endif
                            </div>
                        @endif
                    </flux:card>
                @endforeach
            </div>

            <flux:table class="hidden md:table">
                <flux:table.columns>
                    <flux:table.column>School</flux:table.column>
                    <flux:table.column>Teacher</flux:table.column>
                    <flux:table.column>{{ $feeType === \App\Enums\FeeType::Participation ? 'Accepted' : 'Registered' }}</flux:table.column>
                    <flux:table.column>Due</flux:table.column>
                    @if ($hasWaivers)
                        <flux:table.column>Waived</flux:table.column>
                    @endif
                    <flux:table.column>Paid</flux:table.column>
                    <flux:table.column>Balance</flux:table.column>
                    @if ($canViewPaymentDetails || $canWaiveFees)
                        <flux:table.column></flux:table.column>
                    @endif
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($schoolRows as $row)
                        @php $badge = $balanceBadge($row['balanceCents']); @endphp
                        <flux:table.row>
                            <flux:table.cell class="font-medium">{{ $row['school']->name ?? '—' }}</flux:table.cell>
                            <flux:table.cell>
                                @forelse ($row['teachers'] as $teacher)
                                    @php $cell = \App\Support\Reports\TeacherDisplay::cellPhoneFormatted($teacher); @endphp
                                    <div @class(['mt-2' => ! $loop->first])>
                                        <div>{{ $teacher->user->name }}</div>
                                        @if ($teacher->user->email)
                                            <div class="mt-0.5 pl-3 text-xs text-zinc-500 dark:text-zinc-400">{{ $teacher->user->email }}</div>
                                        @endif
                                        @if ($cell)
                                            <div class="mt-0.5 pl-3 text-xs text-zinc-500 dark:text-zinc-400">{{ $cell }}</div>
                                        @endif
                                    </div>
                                @empty
                                    —
                                @endforelse
                            </flux:table.cell>
                            <flux:table.cell>{{ $row['count'] }}</flux:table.cell>
                            <flux:table.cell>${{ number_format($row['dueCents'] / 100, 2) }}</flux:table.cell>
                            @if ($hasWaivers)
                                <flux:table.cell>
                                    @if ($row['waivedCents'] > 0)
                                        ${{ number_format($row['waivedCents'] / 100, 2) }}
                                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $row['waivedCount'] }} {{ \Illuminate\Support\Str::plural('student', $row['waivedCount']) }}</div>
                                    @else
                                        —
                                    @endif
                                </flux:table.cell>
                            @endif
                            <flux:table.cell>
                                ${{ number_format($row['paidCents'] / 100, 2) }}
                                @if ($row['collectedCents'] !== 0)
                                    <div class="text-xs text-zinc-500 dark:text-zinc-400">Teacher has collected ${{ number_format($row['collectedCents'] / 100, 2) }} from students (not yet received)</div>
                                @endif
                                @if ($row['promisedCents'] !== 0)
                                    <div class="text-xs text-zinc-500 dark:text-zinc-400">PO on file ${{ number_format($row['promisedCents'] / 100, 2) }} (not yet received)</div>
                                @endif
                            </flux:table.cell>
                            <flux:table.cell>
                                <flux:badge color="{{ $badge['color'] }}" size="sm">{{ $badge['label'] }}</flux:badge>
                            </flux:table.cell>
                            @if ($canViewPaymentDetails || $canWaiveFees)
                                <flux:table.cell align="end">
                                    <div class="flex justify-end gap-2">
                                        @if ($canViewPaymentDetails && $row['paidCents'] !== 0 && $row['school'])
                                            <flux:button size="sm" variant="outline" icon="eye" wire:click="showPaymentDetails({{ $row['school']->id }})">Details</flux:button>
                                        @endif
                                        @if ($canWaiveFees && $row['school'])
                                            <flux:button size="sm" variant="outline" icon="receipt-percent" wire:click="showFeeWaivers({{ $row['school']->id }})">Fee waivers</flux:button>
                                        @endif
                                    </div>
                                </flux:table.cell>
                            @endif
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        @endif
    </div>

    @if ($feeType)
        <div class="mb-8">
            <div class="mb-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <flux:heading size="lg">{{ $feeType->label() }} by Student</flux:heading>
                <div class="flex gap-2">
                    @foreach (['pdf', 'csv'] as $format)
                        <flux:button size="sm" variant="outline" icon="arrow-down-tray" :href="route('events.versions.reports.payment-reconciliation.export', ['version' => $version, 'format' => $format, 'search' => $search, 'fee' => $fee, 'detail' => 'students'])">{{ strtoupper($format) }}</flux:button>
                    @endforeach
                </div>
            </div>

            <div class="md:hidden space-y-3">
                @foreach ($studentRows as $row)
                    <flux:card size="sm" wire:key="student-card-{{ $row['candidate']->id }}">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <flux:heading size="base">{{ $row['candidate']->student->user->sort_name }}</flux:heading>
                                <flux:text size="sm" class="text-zinc-500">{{ $row['candidate']->school->name ?? '—' }} &middot; {{ $row['candidate']->teacher->user->name }}</flux:text>
                                <flux:text size="sm" class="text-zinc-500">{{ $row['candidate']->acceptedEnsemble?->name }}</flux:text>
                            </div>
                            @include('livewire.registrations.partials.fee-balance-badge')
                        </div>
                        <div class="mt-1 text-sm text-zinc-500">Due ${{ number_format($row['dueCents'] / 100, 2) }}, paid ${{ number_format($row['paidCents'] / 100, 2) }}</div>
                        @includeWhen($canViewPaymentDetails, 'livewire.registrations.partials.fee-payment-lines')
                    </flux:card>
                @endforeach
            </div>

            <flux:table class="hidden md:table">
                <flux:table.columns>
                    <flux:table.column>Student</flux:table.column>
                    <flux:table.column>School</flux:table.column>
                    <flux:table.column>Teacher</flux:table.column>
                    <flux:table.column>Ensemble</flux:table.column>
                    <flux:table.column>Due</flux:table.column>
                    <flux:table.column>Paid</flux:table.column>
                    <flux:table.column>Balance</flux:table.column>
                </flux:table.columns>
                <flux:table.rows>
                    @foreach ($studentRows as $row)
                        <flux:table.row wire:key="student-row-{{ $row['candidate']->id }}">
                            <flux:table.cell class="font-medium">{{ $row['candidate']->student->user->sort_name }}</flux:table.cell>
                            <flux:table.cell>{{ $row['candidate']->school->name ?? '—' }}</flux:table.cell>
                            <flux:table.cell>{{ $row['candidate']->teacher->user->name }}</flux:table.cell>
                            <flux:table.cell>{{ $row['candidate']->acceptedEnsemble->name ?? '—' }}</flux:table.cell>
                            <flux:table.cell>${{ number_format($row['dueCents'] / 100, 2) }}</flux:table.cell>
                            <flux:table.cell>
                                ${{ number_format($row['paidCents'] / 100, 2) }}
                                @includeWhen($canViewPaymentDetails, 'livewire.registrations.partials.fee-payment-lines')
                            </flux:table.cell>
                            <flux:table.cell>@include('livewire.registrations.partials.fee-balance-badge')</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </div>
    @endif

    {{-- Payment Details modal (Event Manager / Founder only) --}}
    @if ($canViewPaymentDetails)
        <flux:modal name="payment-details" class="w-full max-w-2xl">
            <div class="space-y-6">
                <div>
                    <flux:heading>Payment Details</flux:heading>
                    @if ($paymentDetailsRow)
                        <flux:text size="sm" class="text-zinc-500">{{ $paymentDetailsRow['school']->name ?? '—' }}</flux:text>
                    @endif
                </div>

                @if ($paymentDetailsRow)
                    @php
                        $payerName = function (\App\Models\PaymentTransaction $t): string {
                            return match ($t->source) {
                                \App\Enums\PaymentSource::CandidateEpayment => $t->payerStudent?->user->name ?? '—',
                                default => $t->payerTeacher?->user->name ?? '—',
                            };
                        };
                        $methodLabel = function (\App\Models\PaymentTransaction $t): string {
                            if ($t->source === \App\Enums\PaymentSource::Manual) {
                                return 'Manual'.($t->payment_type ? ' — '.$t->payment_type->label() : '');
                            }

                            return $t->source->label().($t->vendor ? ' ('.$t->vendor->label().')' : '');
                        };
                    @endphp

                    <div class="space-y-3 max-h-[28rem] overflow-y-auto">
                        @forelse ($paymentDetails as $entry)
                            @php $transaction = $entry['transaction']; @endphp
                            <div class="rounded-lg border border-zinc-200 dark:border-zinc-700 p-3">
                                <div class="flex items-start justify-between gap-3">
                                    <div>
                                        <div class="font-medium">{{ $payerName($transaction) }}</div>
                                        <div class="text-sm text-zinc-500 dark:text-zinc-400">
                                            {{ $methodLabel($transaction) }}
                                            @if ($transaction->paid_at)
                                                — {{ $transaction->paid_at->format('M j, Y') }}
                                            @endif
                                        </div>
                                        @if ($transaction->recordedBy)
                                            <div class="text-sm text-zinc-500 dark:text-zinc-400">Recorded by {{ $transaction->recordedBy->name }}</div>
                                        @endif
                                    </div>
                                    <div class="text-right">
                                        <div class="font-medium">${{ number_format($entry['amountCents'] / 100, 2) }}</div>
                                        @if ($transaction->amount !== $entry['amountCents'])
                                            <div class="text-xs text-zinc-500 dark:text-zinc-400">of ${{ number_format($transaction->amountInDollars(), 2) }} payment</div>
                                        @endif
                                    </div>
                                </div>

                                @php
                                    // A one-candidate payment needs no amount breakdown, and
                                    // no name at all when that candidate is the payer.
                                    $single = $entry['allocations']->count() === 1 ? $entry['allocations']->first() : null;
                                    $selfPaid = $single && $transaction->payer_student_id !== null
                                        && $single->candidate->student_id === $transaction->payer_student_id;
                                @endphp
                                @if ($single && ! $selfPaid)
                                    <div class="mt-1 pl-3 text-xs text-zinc-500 dark:text-zinc-400">
                                        for {{ $single->candidate->student->user->last_name }}, {{ $single->candidate->student->user->first_name }}
                                    </div>
                                @elseif (! $single)
                                    <div class="mt-2 space-y-0.5">
                                        @foreach ($entry['allocations'] as $allocation)
                                            <div class="flex justify-between gap-3 pl-3 text-xs text-zinc-500 dark:text-zinc-400">
                                                <span>{{ $allocation->candidate->student->user->last_name }}, {{ $allocation->candidate->student->user->first_name }}</span>
                                                <span>${{ number_format($allocation->amount / 100, 2) }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @empty
                            <flux:text size="sm" class="text-zinc-500">No payments have been allocated to this school's candidates.</flux:text>
                        @endforelse
                    </div>

                    <div class="flex justify-between border-t border-zinc-200 dark:border-zinc-700 pt-3 font-medium">
                        <span>Total paid</span>
                        <span>${{ number_format($paymentDetailsRow['paidCents'] / 100, 2) }}</span>
                    </div>
                @endif

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button variant="ghost">Close</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        </flux:modal>
    @endif

    {{-- Mark received modal --}}
    <flux:modal name="receive-purchase-order" class="w-full max-w-md">
        <div class="space-y-6">
            <div>
                <flux:heading>Mark Purchase Order Received</flux:heading>
                @if ($receivingPurchaseOrder)
                    <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">
                        ${{ number_format($receivingPurchaseOrder->amount / 100, 2) }} on file{{ $receivingPurchaseOrder->school ? ' from '.$receivingPurchaseOrder->school->name : '' }}{{ $receivingPurchaseOrder->reference_number ? ', PO #'.$receivingPurchaseOrder->reference_number : '' }}.
                    </flux:text>
                @endif
            </div>

            <flux:field>
                <flux:label>Amount received ($)</flux:label>
                <flux:description>If the check is for less, enter what arrived. The rest stays outstanding on the purchase order.</flux:description>
                <flux:input wire:model="receivedAmount" type="number" step="0.01" min="0.01" />
                <flux:error name="receivedAmount" />
            </flux:field>

            <flux:field>
                <flux:label>Date received</flux:label>
                <flux:input wire:model="receivedOn" type="date" />
                <flux:error name="receivedOn" />
            </flux:field>

            <flux:field>
                <flux:label>Check number (optional)</flux:label>
                <flux:input wire:model="receivedCheckNumber" />
                <flux:error name="receivedCheckNumber" />
            </flux:field>

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="saveReceive">Mark received</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Allocate Payment modal --}}
    <flux:modal name="allocate-payment" class="w-full max-w-lg">
        <div class="space-y-6">
            <flux:heading>Allocate Payment</flux:heading>

            @if ($allocatingTransaction)
                <flux:text size="sm" class="text-zinc-500">
                    ${{ number_format($allocatingTransaction->unallocatedAmount() / 100, 2) }} remaining to allocate
                    out of ${{ number_format($allocatingTransaction->amountInDollars(), 2) }} total.
                </flux:text>

                <flux:input
                    wire:model.live.debounce.300ms="allocationCandidateSearch"
                    placeholder="Search candidates by name..."
                    icon="magnifying-glass"
                />

                <flux:error name="allocationAmounts" />

                <div class="space-y-3 max-h-80 overflow-y-auto">
                    @forelse ($allocationCandidates as $candidate)
                        <div class="flex items-center justify-between gap-3">
                            <div>
                                <flux:text size="sm">{{ $candidate->student->user->last_name }}, {{ $candidate->student->user->first_name }}</flux:text>
                                <div class="text-xs text-zinc-500">{{ $candidate->school->name ?? '—' }}</div>
                            </div>
                            <flux:input
                                wire:model="allocationAmounts.{{ $candidate->id }}"
                                type="number" step="0.01" min="0" placeholder="0.00"
                                class="max-w-32"
                            />
                        </div>
                    @empty
                        <flux:text size="sm" class="text-zinc-500">
                            {{ $allocationCandidateSearch !== '' ? 'No candidates match your search.' : 'This payment has no associated school to suggest candidates from — search by name above.' }}
                        </flux:text>
                    @endforelse
                </div>
            @endif

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">Cancel</flux:button>
                </flux:modal.close>
                <flux:button variant="primary" wire:click="saveAllocations">Save</flux:button>
            </div>
        </div>
    </flux:modal>

    {{-- Fee waivers: one school's fee-eligible students, Accepted included,
         so fees can still be waived after close (Event Manager / Founder only). --}}
    @if ($canWaiveFees)
        <flux:modal name="school-fee-waivers" class="w-full max-w-lg">
            <div class="space-y-4">
                <div>
                    <flux:heading size="lg">Fee waivers</flux:heading>
                    <flux:text size="sm" class="text-zinc-500">{{ $feeWaiverSchool->name ?? '—' }}</flux:text>
                </div>

                @forelse ($feeWaiverCandidates as $candidate)
                    <div class="flex items-center justify-between gap-3 border-b border-zinc-200 pb-2 last:border-b-0 dark:border-zinc-700">
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ $candidate->student->user->name }}</span>
                                <x-reports.fee-waiver-badge :candidate="$candidate" />
                            </div>
                            <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ \Illuminate\Support\Str::headline((string) $candidate->getRawOriginal('status')) }}</div>
                        </div>
                        <flux:button size="sm" variant="outline" icon="receipt-percent"
                            x-on:click="$flux.modal('school-fee-waivers').close()"
                            wire:click="openWaivers({{ $candidate->id }})">
                            Waive fees
                        </flux:button>
                    </div>
                @empty
                    <flux:text class="text-zinc-500">No registered students at this school.</flux:text>
                @endforelse

                <div class="flex">
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">Close</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        </flux:modal>

        @include('livewire.events.reports.partials.fee-waiver-modal')
    @endif
</div>
