<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PaymentTransactionStatus;
use App\Enums\Vendor;
use App\Models\PaymentTransaction;
use App\Models\Version;
use App\Services\Payments\Dto\WebhookEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Updates the payment_transactions row a vendor webhook refers to — see
 * epayment-integration.md §2.4. Dispatched after the webhook controller has
 * already verified the signature and responded 200, so a slow/failed run
 * here never causes the vendor to retry the whole delivery.
 *
 * Scoped to the Event whose webhook key verified the delivery ($eventId).
 * Any Event Manager — including a teacher who created their own Event —
 * enters that Event's Square signature key, so a validly signed payload
 * only proves it came from *that* Event's business, never another's. An
 * unscoped lookup let a forged "COMPLETED" sent through one Event settle a
 * transaction belonging to a different Event.
 */
class ProcessPaymentWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /**
     * Always set by the constructor. Declared with a null default (not
     * promoted) because unserialize() applies declared defaults: a job
     * queued before this property existed comes back as null rather than
     * uninitialized — see transactionQuery().
     */
    private ?int $eventId = null;

    public function __construct(
        private readonly Vendor $vendor,
        private readonly WebhookEvent $event,
        int $eventId,
    ) {
        $this->eventId = $eventId;
    }

    public function handle(): void
    {
        $transaction = $this->transactionQuery()
            ->where('vendor_transaction_id', $this->event->vendorTransactionId)
            ->first();

        if ($transaction === null && $this->event->vendorCaptureId !== null) {
            $transaction = $this->transactionQuery()
                ->where('raw_payload->resource->id', $this->event->vendorCaptureId)
                ->first();
        }

        if ($transaction === null) {
            // Not idempotency-relevant (§2.4's idempotency guarantee is about
            // never duplicating a row on retry) — this is a webhook for a
            // transaction this app never created, which shouldn't normally
            // happen. Logged, not thrown: throwing would let the queue
            // retry an event that will never resolve to a match.
            Log::warning('ProcessPaymentWebhookJob: no matching payment_transactions row', [
                'vendor' => $this->vendor->value,
                'vendor_transaction_id' => $this->event->vendorTransactionId,
            ]);

            return;
        }

        // getRawOriginal(), not the magic-cast property — Larastan can't
        // infer PaymentTransaction::$status's PaymentTransactionStatus type
        // through the casts() accessor, same quirk as Vendor elsewhere in
        // this feature (see PaymentGatewayFactory's comment).
        $currentStatus = PaymentTransactionStatus::from($transaction->getRawOriginal('status'));

        $payload = $this->event->rawPayload;
        $refunds = $transaction->reportedPartialRefunds();

        // A refund of part of a payment must not mark the whole payment
        // refunded: that would unpay every other student in a group. It's
        // reported to the Event Manager, who records it against a student
        // (PaymentReconciliation).
        if ($this->event->status === PaymentTransactionStatus::Refunded
            && $this->event->refundId !== null
            && $this->event->amountCents > 0
            && $this->event->amountCents < $transaction->amount) {
            $refunds[$this->event->refundId] = $this->event->amountCents;

            // The original payload stays: its capture id is what a further
            // refund is matched on.
            $original = json_decode((string) $transaction->getRawOriginal('raw_payload'), true);
            $transaction->update(['raw_payload' => [...(is_array($original) ? $original : []), 'tdr_partial_refunds' => $refunds]]);

            return;
        }

        if ($refunds !== []) {
            $payload['tdr_partial_refunds'] = $refunds;
        }

        // Vendors deliver webhooks at-least-once with no ordering guarantee
        // — don't let a stale/out-of-order event regress an already-final
        // status. The payload is still recorded either way, for audit.
        if ($this->statusRank($this->event->status) < $this->statusRank($currentStatus)) {
            $transaction->update(['raw_payload' => $payload]);

            return;
        }

        $transaction->update([
            'status' => $this->event->status,
            'raw_payload' => $payload,
            'paid_at' => $this->event->status === PaymentTransactionStatus::Completed
                ? ($transaction->paid_at ?? now())
                : $transaction->paid_at,
        ]);
    }

    /**
     * This vendor's transactions, limited to Versions of the Event the
     * delivery was verified for.
     *
     * @return Builder<PaymentTransaction>
     */
    private function transactionQuery(): Builder
    {
        $query = PaymentTransaction::where('vendor', $this->vendor);

        // A job queued before $eventId existed unserializes with it null.
        // Those few were verified and queued under the old code; dropping
        // one could lose a real completion (and invite a second payment),
        // so they keep the old lookup, logged. Remove after the release.
        if ($this->eventId === null) {
            Log::warning('ProcessPaymentWebhookJob: legacy job without event_id, processed unscoped', [
                'vendor' => $this->vendor->value,
                'vendor_transaction_id' => $this->event->vendorTransactionId,
            ]);

            return $query;
        }

        // withTrashed(): a refund on a soft-deleted Version still belongs to this Event.
        return $query->whereIn('version_id', Version::withTrashed()->where('event_id', $this->eventId)->select('id'));
    }

    private function statusRank(PaymentTransactionStatus $status): int
    {
        return match ($status) {
            // Expired ranks with Pending, not as a final status — it's our
            // own timeout guess, not a vendor confirmation, so a webhook
            // that does eventually arrive (unlikely, but not impossible)
            // still overrides it. See ExpireAbandonedPaymentTransactions.
            PaymentTransactionStatus::Pending, PaymentTransactionStatus::Expired, PaymentTransactionStatus::Promised => 0,
            PaymentTransactionStatus::Failed, PaymentTransactionStatus::Completed => 1,
            PaymentTransactionStatus::Refunded => 2,
        };
    }
}
