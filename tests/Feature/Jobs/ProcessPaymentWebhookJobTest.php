<?php

declare(strict_types=1);

use App\Enums\PaymentEnvironment;
use App\Enums\PaymentTransactionStatus;
use App\Enums\Vendor;
use App\Jobs\ProcessPaymentWebhookJob;
use App\Models\Event;
use App\Models\EventEpaymentConfig;
use App\Models\PaymentTransaction;
use App\Models\Version;
use App\Services\Payments\Dto\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\call;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['services.payments.environment' => PaymentEnvironment::Sandbox->value]);
});

function webhookScopingPendingTransaction(Event $event, string $orderId): PaymentTransaction
{
    return PaymentTransaction::factory()->teacherEpayment()->create([
        'version_id' => Version::factory()->create(['event_id' => $event->id])->id,
        'vendor_transaction_id' => $orderId,
        'amount' => 3000,
    ]);
}

/**
 * Posts a Square payment webhook to $config's Event URL, signed with that
 * Event's own key — exactly what an Event Manager who knows their own
 * signature key can produce.
 */
function webhookScopingPostSignedSquare(EventEpaymentConfig $config, string $orderId): TestResponse
{
    $body = (string) json_encode([
        'type' => 'payment.updated',
        'data' => ['object' => ['payment' => ['order_id' => $orderId, 'status' => 'COMPLETED', 'amount_money' => ['amount' => 3000]]]],
    ]);
    $url = route('webhooks.payments.square', ['event' => $config->event_id]);
    $signature = base64_encode(hash_hmac('sha256', $url.$body, (string) $config->webhook_signature_key, true));

    return call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SQUARE_HMACSHA256_SIGNATURE' => $signature], $body);
}

test('a webhook validly signed by one Event cannot settle another Event\'s transaction', function () {
    $victimEvent = Event::factory()->create();
    $victimTransaction = webhookScopingPendingTransaction($victimEvent, 'ORDER-VICTIM');

    $attackerConfig = EventEpaymentConfig::factory()->create(['environment' => PaymentEnvironment::Sandbox]);

    webhookScopingPostSignedSquare($attackerConfig, 'ORDER-VICTIM')->assertNoContent();

    expect($victimTransaction->refresh()->getRawOriginal('status'))->toBe(PaymentTransactionStatus::Pending->value)
        ->and($victimTransaction->paid_at)->toBeNull();
});

test('a webhook signed by the transaction\'s own Event still completes it', function () {
    $config = EventEpaymentConfig::factory()->create(['environment' => PaymentEnvironment::Sandbox]);
    $transaction = webhookScopingPendingTransaction($config->event, 'ORDER-OWN');

    webhookScopingPostSignedSquare($config, 'ORDER-OWN')->assertNoContent();

    expect($transaction->refresh()->getRawOriginal('status'))->toBe(PaymentTransactionStatus::Completed->value)
        ->and($transaction->paid_at)->not->toBeNull();
});

test('the capture-id fallback lookup is scoped to the Event too', function () {
    $victimEvent = Event::factory()->create();
    $victimTransaction = webhookScopingPendingTransaction($victimEvent, 'ORDER-VICTIM');
    $victimTransaction->update([
        'vendor' => Vendor::Paypal,
        'status' => PaymentTransactionStatus::Completed,
        'paid_at' => now(),
        'raw_payload' => ['resource' => ['id' => 'CAPTURE-VICTIM']],
    ]);

    $refund = new WebhookEvent('', PaymentTransactionStatus::Refunded, 3000, ['event_type' => 'PAYMENT.CAPTURE.REFUNDED'], 'REF1', 'CAPTURE-VICTIM');
    ProcessPaymentWebhookJob::dispatchSync(Vendor::Paypal, $refund, Event::factory()->create()->id);

    expect($victimTransaction->refresh()->getRawOriginal('status'))->toBe(PaymentTransactionStatus::Completed->value);

    ProcessPaymentWebhookJob::dispatchSync(Vendor::Paypal, $refund, $victimEvent->id);

    expect($victimTransaction->refresh()->getRawOriginal('status'))->toBe(PaymentTransactionStatus::Refunded->value);
});

test('a transaction on a soft-deleted Version still matches its own Event', function () {
    $event = Event::factory()->create();
    $transaction = webhookScopingPendingTransaction($event, 'ORDER-DELETED-VERSION');
    $transaction->version->delete();

    $completed = new WebhookEvent('ORDER-DELETED-VERSION', PaymentTransactionStatus::Completed, 3000, []);
    ProcessPaymentWebhookJob::dispatchSync(Vendor::Square, $completed, $event->id);

    expect($transaction->refresh()->getRawOriginal('status'))->toBe(PaymentTransactionStatus::Completed->value);
});
