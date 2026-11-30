<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PaymentSource;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Settles a purchase order (a Promised payment_transactions row) when the
 * school's check arrives. See docs/plans/purchase-orders-promised.md.
 */
final class PurchaseOrderService
{
    /**
     * Records $receivedCents of the PO as money received.
     *
     * In full: the PO itself becomes Completed. Short: a new Completed row
     * for what arrived takes over the PO's student allocations in order
     * (splitting one if needed), and the PO keeps the rest as still
     * promised.
     *
     * @return PaymentTransaction the Completed row holding the money received
     */
    public function receive(PaymentTransaction $purchaseOrder, int $receivedCents, CarbonInterface $receivedOn, ?string $checkNumber, User $recordedBy): PaymentTransaction
    {
        abort_unless($purchaseOrder->isPromised(), 422, 'This purchase order has already been received.');
        abort_unless($receivedCents > 0 && $receivedCents <= $purchaseOrder->amount, 422, 'The amount received must be more than $0 and no more than the purchase order.');

        $note = 'Received '.$receivedOn->format('M j, Y').($checkNumber !== null && $checkNumber !== '' ? ", check #{$checkNumber}" : '');

        return DB::transaction(function () use ($purchaseOrder, $receivedCents, $receivedOn, $note, $recordedBy): PaymentTransaction {
            if ($receivedCents === $purchaseOrder->amount) {
                $purchaseOrder->update([
                    'status' => PaymentTransactionStatus::Completed,
                    'paid_at' => $receivedOn,
                    'comments' => $this->appendNote($purchaseOrder->comments, $note),
                ]);

                return $purchaseOrder;
            }

            $received = PaymentTransaction::create([
                'version_id' => $purchaseOrder->version_id,
                'source' => PaymentSource::Manual,
                'fee_type' => $purchaseOrder->getRawOriginal('fee_type'),
                'payer_teacher_id' => $purchaseOrder->payer_teacher_id,
                'school_id' => $purchaseOrder->school_id,
                'amount' => $receivedCents,
                'status' => PaymentTransactionStatus::Completed,
                'payment_type' => PaymentType::PurchaseOrder,
                'reference_number' => $purchaseOrder->reference_number,
                'comments' => "{$note} (part of a purchase order)",
                'recorded_by_user_id' => $recordedBy->id,
                'paid_at' => $receivedOn,
            ]);

            $remaining = $receivedCents;

            foreach ($purchaseOrder->allocations()->orderBy('id')->get() as $allocation) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, (int) $allocation->amount);

                if ($take === (int) $allocation->amount) {
                    $allocation->update(['payment_transaction_id' => $received->id]);
                } else {
                    $allocation->update(['amount' => $allocation->amount - $take]);
                    PaymentAllocation::create([
                        'payment_transaction_id' => $received->id,
                        'candidate_id' => $allocation->candidate_id,
                        'amount' => $take,
                        'allocated_by_user_id' => $recordedBy->id,
                        'allocated_at' => now(),
                    ]);
                }

                $remaining -= $take;
            }

            $purchaseOrder->update([
                'amount' => $purchaseOrder->amount - $receivedCents,
                'comments' => $this->appendNote($purchaseOrder->comments, "{$note}: \$".number_format($receivedCents / 100, 2).' of the purchase order'),
            ]);

            return $received;
        });
    }

    private function appendNote(?string $comments, string $note): string
    {
        return $comments !== null && $comments !== '' ? "{$comments}\n{$note}" : $note;
    }
}
