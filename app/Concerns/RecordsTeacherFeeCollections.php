<?php

declare(strict_types=1);

namespace App\Concerns;

use App\Enums\FeeType;
use App\Enums\PaymentType;
use App\Models\Candidate;
use App\Models\Teacher;
use App\Models\TeacherFeeCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * The Record Check / Cash form, shared by the student page (CandidateDetail)
 * and the Participation Fees page so the two can't drift. It writes the
 * teacher's own record of money a student handed them (or they handed
 * back): never money the Version received, so never payment_transactions
 * (docs/plans/teacher-fee-collections.md).
 *
 * The using component shows the `record-payment` modal
 * (livewire.registrations.partials.record-collection-modal).
 */
trait RecordsTeacherFeeCollections
{
    public string $payment_fee_type = 'registration';

    public string $payment_type = '';

    public string $payment_amount = '';

    public string $payment_reference_number = '';

    public string $payment_comments = '';

    public string $payment_paid_at = '';

    protected function resetCollectionForm(FeeType $feeType): void
    {
        $this->payment_fee_type = $feeType->value;
        $this->payment_type = '';
        $this->payment_amount = '';
        $this->payment_reference_number = '';
        $this->payment_comments = '';
        $this->payment_paid_at = now()->format('Y-m-d');
        $this->resetErrorBag(['payment_fee_type', 'payment_type', 'payment_amount', 'payment_reference_number', 'payment_comments', 'payment_paid_at']);
    }

    /**
     * Validates the form and records the collection for $candidate.
     *
     * @return string the success toast, naming the student
     */
    protected function storeCollection(Candidate $candidate, Teacher $teacher): string
    {
        $validated = $this->validate([
            'payment_fee_type' => ['required', Rule::enum(FeeType::class)],
            'payment_type' => ['required', 'string', Rule::in(array_map(fn (PaymentType $type): string => $type->value, TeacherFeeCollection::PAYMENT_TYPES))],
            'payment_amount' => ['required', 'numeric', 'min:0.01', 'max:99999.99'],
            'payment_reference_number' => ['nullable', 'string', 'max:255'],
            'payment_comments' => ['nullable', 'string', 'max:1000'],
            'payment_paid_at' => ['required', 'date', 'before_or_equal:today'],
        ]);

        // The form always collects a positive amount; a refund is stored
        // negative so it nets against what was collected.
        $type = PaymentType::from($validated['payment_type']);
        $amountCents = (int) round(((float) $this->payment_amount) * 100);
        if ($type === PaymentType::Refund) {
            $amountCents = -$amountCents;
        }

        TeacherFeeCollection::create([
            'candidate_id' => $candidate->id,
            'teacher_id' => $teacher->id,
            'fee_type' => $validated['payment_fee_type'],
            'payment_type' => $type->value,
            'amount' => $amountCents,
            'reference_number' => $this->payment_reference_number !== '' ? $this->payment_reference_number : null,
            'comments' => $this->payment_comments !== '' ? $this->payment_comments : null,
            'paid_at' => $this->payment_paid_at,
            'recorded_by_user_id' => Auth::id(),
        ]);

        $amount = '$'.number_format(abs($amountCents) / 100, 2);
        $name = $candidate->student->user->first_name;

        return $type === PaymentType::Refund
            ? "Recorded a {$amount} refund to {$name}."
            : "Recorded {$name}'s {$amount} ".mb_strtolower($type->label()).'.';
    }
}
