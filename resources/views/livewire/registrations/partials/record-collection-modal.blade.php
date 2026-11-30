{{-- Shared by CandidateDetail and ParticipationFees (RecordsTeacherFeeCollections).
     Optional: $collectionStudentName, shown under the heading. --}}
{{-- Record Check / Cash modal: the teacher's own record of money a student
     handed them (TeacherFeeCollection). It isn't paid to the event; that
     happens through Pay Now or the school's payment to the Event Manager. --}}
<flux:modal name="record-payment" class="w-full max-w-md">
    <div class="space-y-6">
        <div>
            <flux:heading>Record Check / Cash</flux:heading>
            @if (! empty($collectionStudentName))
                <flux:text size="sm" class="text-zinc-500 dark:text-zinc-400">{{ $collectionStudentName }}</flux:text>
            @endif
        </div>
        <flux:callout variant="warning" icon="exclamation-triangle">
            <flux:callout.text>
                This is your own record of money the student gave you (or you gave back). It doesn't count as paid to the event until you pay the event online or send the school's payment to the Event Manager.
            </flux:callout.text>
        </flux:callout>

        <flux:field>
            <flux:label>Fee</flux:label>
            <flux:select wire:model="payment_fee_type">
                @foreach (\App\Enums\FeeType::cases() as $type)
                    <flux:select.option value="{{ $type->value }}">{{ $type->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="payment_fee_type" />
        </flux:field>

        <flux:field>
            <flux:label>Payment Type</flux:label>
            <flux:select wire:model="payment_type" placeholder="Select a payment type...">
                @foreach (\App\Models\TeacherFeeCollection::PAYMENT_TYPES as $collectionType)
                    <flux:select.option value="{{ $collectionType->value }}">{{ $collectionType === \App\Enums\PaymentType::Refund ? 'Refund (given back to the student)' : $collectionType->label() }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:error name="payment_type" />
        </flux:field>

        <flux:field>
            <flux:label>Amount ($)</flux:label>
            <flux:description>For a refund, enter the amount returned — it's recorded as a negative amount.</flux:description>
            <flux:input wire:model="payment_amount" type="number" step="0.01" min="0.01" placeholder="0.00" />
            <flux:error name="payment_amount" />
        </flux:field>

        <flux:field>
            <flux:label>Date Paid</flux:label>
            <flux:input wire:model="payment_paid_at" type="date" />
            <flux:error name="payment_paid_at" />
        </flux:field>

        <flux:field>
            <flux:label>Reference Number (optional)</flux:label>
            <flux:input wire:model="payment_reference_number" placeholder="e.g. check #" />
            <flux:error name="payment_reference_number" />
        </flux:field>

        <flux:field>
            <flux:label>Comments (optional)</flux:label>
            <flux:textarea wire:model="payment_comments" rows="3" />
            <flux:error name="payment_comments" />
        </flux:field>

        <div class="flex justify-end gap-2">
            <flux:modal.close>
                <flux:button variant="ghost">Cancel</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" wire:click="savePayment">Save</flux:button>
        </div>
    </div>
</flux:modal>
