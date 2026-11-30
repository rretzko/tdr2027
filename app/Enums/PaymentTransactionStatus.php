<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * See epayment-integration.md §1.1/§2.2/§2.3.
 */
enum PaymentTransactionStatus: string
{
    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case Refunded = 'refunded';

    // Our own timeout classification, never a vendor status — a checkout
    // session (Square Payment Link / PayPal order) nobody ever approved or
    // captured generates no webhook at all, so it would otherwise sit at
    // Pending forever. See ExpireAbandonedPaymentTransactions.
    case Expired = 'expired';

    // A purchase order an Event Manager recorded: a school's promise to pay,
    // not money received. Never counts as paid until marked received
    // (docs/plans/purchase-orders-promised.md).
    case Promised = 'promised';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Completed => 'Completed',
            self::Failed => 'Failed',
            self::Refunded => 'Refunded',
            self::Expired => 'Expired',
            self::Promised => 'PO on file',
        };
    }
}
