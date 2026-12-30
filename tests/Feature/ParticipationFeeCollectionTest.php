<?php

declare(strict_types=1);

use App\Enums\CandidateStatus;
use App\Enums\EventStatus;
use App\Enums\FeeType;
use App\Enums\PaymentSource;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Enums\Vendor;
use App\Enums\VersionDateType;
use App\Jobs\ProcessPaymentWebhookJob;
use App\Livewire\Events\Reports\ParticipatingSchools;
use App\Livewire\Events\Reports\PaymentReconciliation;
use App\Livewire\Registrations\CandidateDetail;
use App\Livewire\Registrations\ParticipationFees;
use App\Livewire\Registrations\ResultsIndex;
use App\Livewire\Sfdi\Events\Index as SfdiIndex;
use App\Livewire\Sfdi\Events\Show as SfdiShow;
use App\Models\Candidate;
use App\Models\CandidateFeeWaiver;
use App\Models\Ensemble;
use App\Models\Event;
use App\Models\EventEpaymentConfig;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\School;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherFeeCollection;
use App\Models\Version;
use App\Models\VersionDate;
use App\Models\VersionEpaymentConfig;
use App\Models\VersionFee;
use App\Models\VersionTeacherEpaymentOptIn;
use App\Services\CandidateFeeLedger;
use App\Services\FeeReconciliationService;
use App\Services\PaymentAllocationService;
use App\Services\Payments\Dto\CheckoutSession;
use App\Services\Payments\Dto\WebhookEvent;
use App\Services\Payments\PaymentGatewayContract;
use App\Services\Payments\PaypalPaymentGateway;
use App\Services\Payments\SquarePaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

uses(RefreshDatabase::class);

/**
 * A closed, released Version that charges $20 registration and $30
 * participation, one opted-in teacher, and a stand-in gateway that records
 * what it was asked to charge.
 */
final class ParticipationScenario
{
    public Version $version;

    public Teacher $teacher;

    public School $school;

    /** @var Collection<int, array{ids: array<int, int>, fee: FeeType}> */
    public Collection $checkouts;

    public function __construct()
    {
        $this->version = Version::factory()->create(['status' => EventStatus::Closed, 'results_released_at' => now()]);
        VersionFee::create(['version_id' => $this->version->id, 'registration' => 2000, 'participation' => 3000]);
        VersionEpaymentConfig::create(['version_id' => $this->version->id, 'epayment_student' => true, 'epayment_teacher' => true]);
        EventEpaymentConfig::create(['event_id' => $this->version->event_id, 'vendor' => Vendor::Square, 'vendor_account_id' => 'loc', 'secret' => 'tok']);

        $this->teacher = Teacher::factory()->create(['onboarding_completed_at' => now()]);
        $this->school = School::factory()->create();
        VersionTeacherEpaymentOptIn::create(['version_id' => $this->version->id, 'teacher_id' => $this->teacher->id, 'opted_in' => true]);

        $this->checkouts = new Collection;
        app()->instance(SquarePaymentGateway::class, new class($this) implements PaymentGatewayContract
        {
            public function __construct(private ParticipationScenario $scenario) {}

            /**
             * @param  Collection<int, Candidate>  $candidates
             */
            public function createCheckoutSession(Version $version, Collection $candidates, Teacher|Student $payer, FeeType $feeType): CheckoutSession
            {
                $this->scenario->checkouts->push(['ids' => $candidates->pluck('id')->sort()->values()->all(), 'fee' => $feeType]);

                return new CheckoutSession(redirectUrl: 'https://pay.example', paymentTransactionId: 1);
            }

            public function verifyWebhookSignature(Request $request, Event $event): bool
            {
                return true;
            }

            public function parseWebhookEvent(Request $request): null
            {
                return null;
            }
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function accepted(array $attributes = []): Candidate
    {
        return Candidate::factory()->create([
            'version_id' => $this->version->id,
            'teacher_id' => $this->teacher->id,
            'school_id' => $this->school->id,
            'status' => CandidateStatus::Accepted,
            ...$attributes,
        ]);
    }

    public function pay(Candidate $candidate, FeeType $fee, int $cents, PaymentTransactionStatus $status = PaymentTransactionStatus::Completed): PaymentTransaction
    {
        $transaction = PaymentTransaction::create([
            'version_id' => $this->version->id,
            'source' => PaymentSource::CandidateEpayment,
            'vendor' => Vendor::Paypal,
            'vendor_transaction_id' => 'order-'.uniqid(),
            'school_id' => $candidate->school_id,
            'amount' => $cents,
            'status' => $status,
            'fee_type' => $fee,
            'paid_at' => now(),
        ]);
        PaymentAllocation::create(['payment_transaction_id' => $transaction->id, 'candidate_id' => $candidate->id, 'amount' => $cents, 'allocated_at' => now()]);

        return $transaction;
    }
}

test('each fee has its own balance, so paying participation does not pay registration', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $s->pay($candidate, FeeType::Participation, 3000);
    $ledger = app(CandidateFeeLedger::class);

    expect($ledger->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(0)
        ->and($ledger->balanceCents($s->version, $candidate, FeeType::Registration))->toBe(2000);

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiShow::class, ['candidate' => $candidate])
        ->assertDontSee('Pay Participation Fee')
        ->call('payNow', 'participation')
        ->assertNoRedirect();

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->set('selectedCandidateIds', [$candidate->id])
        ->call('payParticipation')
        ->assertNoRedirect();

    expect($s->checkouts)->toHaveCount(0);
});

test('a double registration payment does not reduce the participation fee', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $s->pay($candidate, FeeType::Registration, 4000);
    $ledger = app(CandidateFeeLedger::class);

    expect($ledger->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(3000)
        ->and($ledger->overpaymentCents($s->version, $candidate))->toBe(2000);
});

test('an accepted student finds the closed Version and can pay', function () {
    $s = new ParticipationScenario;
    $ensemble = Ensemble::factory()->create(['name' => 'Festival Chorus']);
    $candidate = $s->accepted(['accepted_ensemble_id' => $ensemble->id]);

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiIndex::class)
        ->assertSee($s->version->name)
        ->assertSee('Participation fee');

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiShow::class, ['candidate' => $candidate])
        ->assertSee('Festival Chorus')
        ->assertSee('Balance $30.00')
        ->call('payNow', 'participation')
        ->assertRedirect('https://pay.example');
});

test('a closed Version stays hidden from students who were not accepted, and before results are released', function () {
    $s = new ParticipationScenario;
    $rejected = $s->accepted(['status' => CandidateStatus::NotAccepted]);
    $accepted = $s->accepted();

    Livewire::actingAs($rejected->student->user)->test(SfdiIndex::class)->assertDontSee($s->version->name);

    $s->version->update(['results_released_at' => null]);
    Livewire::actingAs($accepted->student->user)->test(SfdiIndex::class)->assertDontSee($s->version->name);
});

test('a student whose teacher has not opted in is told to pay through the teacher', function () {
    $s = new ParticipationScenario;
    VersionTeacherEpaymentOptIn::query()->update(['opted_in' => false]);
    $candidate = $s->accepted();

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiShow::class, ['candidate' => $candidate])
        ->assertSee('Please pay this fee through your teacher')
        ->assertDontSee('Pay Participation Fee');
});

test('online payment follows the Participation Fee dates', function (int $start, int $end, bool $open) {
    $s = new ParticipationScenario;
    VersionDate::create([
        'version_id' => $s->version->id,
        'date_type' => VersionDateType::ParticipationFee,
        'start_at' => now()->addDays($start),
        'end_at' => now()->addDays($end),
    ]);
    $candidate = $s->accepted();

    $student = Livewire::actingAs($candidate->student->user)->test(SfdiShow::class, ['candidate' => $candidate]);
    $open ? $student->assertSee('Pay Participation Fee') : $student->assertDontSee('Pay Participation Fee');

    $teacher = Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->set('selectedCandidateIds', [$candidate->id])
        ->call('payParticipation');
    $open ? $teacher->assertRedirect('https://pay.example') : $teacher->assertForbidden();
})->with([
    'before' => [1, 5, false],
    'during' => [-1, 5, true],
    'after' => [-5, -1, false],
]);

test('a teacher pays for several students at once, leaving out waived and refusing students already paid or in checkout', function () {
    $s = new ParticipationScenario;
    [$a, $b, $waived] = [$s->accepted(), $s->accepted(), $s->accepted()];
    CandidateFeeWaiver::factory()->create(['candidate_id' => $waived->id, 'fee_type' => FeeType::Participation]);

    $page = Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->set('selectedCandidateIds', [$a->id, $b->id, $waived->id])
        ->call('payParticipation')
        ->assertRedirect('https://pay.example');

    expect($s->checkouts->all())->toBe([['ids' => collect([$a->id, $b->id])->sort()->values()->all(), 'fee' => FeeType::Participation]]);

    $s->pay($a, FeeType::Participation, 3000, PaymentTransactionStatus::Pending);
    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->set('selectedCandidateIds', [$a->id, $b->id])
        ->call('payParticipation')
        ->assertNoRedirect();

    expect($s->checkouts)->toHaveCount(1);
});

test('Select all unpaid picks only students with a participation balance', function () {
    $s = new ParticipationScenario;
    $paid = $s->accepted();
    $unpaid = $s->accepted();
    $s->pay($paid, FeeType::Participation, 3000);

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->call('selectAllUnpaid')
        ->assertSet('selectedCandidateIds', [(string) $unpaid->id]);
});

test('teachers can settle overdue registration after close, but not for unregistered candidates', function () {
    $s = new ParticipationScenario;
    $notAccepted = $s->accepted(['status' => CandidateStatus::NotAccepted]);
    $eligible = $s->accepted(['status' => CandidateStatus::Eligible]);

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertSee('Registration fees still owed')
        ->set('selectedRegistrationIds', [$notAccepted->id, $eligible->id])
        ->call('payRegistration')
        ->assertRedirect('https://pay.example');

    expect($s->checkouts->first())->toBe(['ids' => [$notAccepted->id], 'fee' => FeeType::Registration]);
});

test('the teacher page lists only the teacher\'s own students and refuses others', function () {
    $s = new ParticipationScenario;
    $mine = $s->accepted();
    $other = $s->accepted(['teacher_id' => Teacher::factory()->create()->id]);

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertSee($mine->student->user->sort_name)
        ->assertDontSee($other->student->user->sort_name);

    Livewire::actingAs(Teacher::factory()->create()->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertForbidden();
});

test('Results links to Participation Fees only for a Version that collects them', function () {
    $s = new ParticipationScenario;
    $s->accepted();
    $url = route('registrations.participation-fees', $s->version);

    Livewire::actingAs($s->teacher->user)->test(ResultsIndex::class)->assertSee($url);

    VersionFee::query()->update(['participation' => 0]);
    Livewire::actingAs($s->teacher->user)->test(ResultsIndex::class)->assertDontSee($url);
});

test('the teacher exports carry participation payments', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $s->pay($candidate, FeeType::Participation, 3000);
    $s->teacher->schools()->attach($s->school->id, ['is_active' => true, 'verified_at' => now()]);
    actingAs($s->teacher->user);

    $csv = get(route('registrations.participation-fees-export', ['version' => $s->version, 'format' => 'csv']))->assertOk()->streamedContent();
    expect($csv)->toContain($candidate->student->user->sort_name)->toContain('PayPal 30.00');

    get(route('registrations.participation-fees-export', ['version' => $s->version, 'format' => 'pdf']))->assertOk();
});

test('a teacher-recorded check is a collection for the chosen fee, defaulting to participation after close', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();

    Livewire::actingAs($s->teacher->user)
        ->test(CandidateDetail::class, ['version' => $s->version, 'candidate' => $candidate])
        ->call('recordPayment')
        ->assertSet('payment_fee_type', 'participation')
        ->set('payment_type', 'check')
        ->set('payment_amount', '30')
        ->call('savePayment')
        ->assertHasNoErrors();

    $ledger = app(CandidateFeeLedger::class);
    expect(TeacherFeeCollection::sole()->fee_type)->toBe(FeeType::Participation)
        ->and(PaymentTransaction::count())->toBe(0)
        // Still owed to the event, but not by the student.
        ->and($ledger->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(3000)
        ->and($ledger->studentBalanceCents($s->version, $candidate, FeeType::Participation))->toBe(0);

    Livewire::actingAs(makeFounder())
        ->test(ParticipatingSchools::class, ['version' => $s->version])
        ->call('openPayment', $s->school->id, $s->teacher->id)
        ->set('paymentType', 'check')
        ->set('amount', '60')
        ->call('savePayment')
        ->assertHasNoErrors();

    expect(PaymentTransaction::where('amount', 6000)->value('fee_type'))->toBe(FeeType::Participation);
});

test('the Event Manager reconciles one fee by school, ensemble and student', function () {
    $s = new ParticipationScenario;
    $ensemble = Ensemble::factory()->create(['name' => 'Festival Chorus']);
    $paid = $s->accepted(['accepted_ensemble_id' => $ensemble->id]);
    $s->accepted(['accepted_ensemble_id' => $ensemble->id]);
    $s->accepted(['status' => CandidateStatus::NotAccepted]);
    $s->pay($paid, FeeType::Participation, 3000);
    $s->pay($paid, FeeType::Registration, 2000);

    $row = PaymentReconciliation::baseRows($s->version, null, FeeType::Participation)->first();
    expect($row)->toMatchArray(['count' => 2, 'dueCents' => 6000, 'paidCents' => 3000, 'balanceCents' => 3000]);

    $rows = app(FeeReconciliationService::class)->rowsForVersion($s->version, null, FeeType::Participation);
    expect(FeeReconciliationService::ensembleTotals($rows)->get('Festival Chorus'))->toMatchArray(['count' => 2, 'balanceCents' => 3000]);

    $founder = makeFounder();
    Livewire::actingAs($founder)
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->set('fee', 'participation')
        ->assertSee('Balances by Ensemble')
        ->assertSee('Participation Fee by Student')
        ->assertSee($paid->student->user->sort_name);

    actingAs($founder);
    $export = fn (string $format, string $detail): string => route('events.versions.reports.payment-reconciliation.export', ['version' => $s->version, 'format' => $format, 'fee' => 'participation', 'detail' => $detail]);
    $order = PaymentTransaction::where('fee_type', 'participation')->value('vendor_transaction_id');

    expect(get($export('csv', 'students'))->assertOk()->streamedContent())->toContain($paid->student->user->sort_name);
    expect(get($export('csv', 'payments'))->assertOk()->streamedContent())->toContain($order);
    get($export('pdf', 'students'))->assertOk();
});

test('a candidate who paid participation and is no longer accepted shows as overpaid', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted(['status' => CandidateStatus::NotAccepted]);
    $s->pay($candidate, FeeType::Participation, 3000);

    $row = app(FeeReconciliationService::class)->rowsForVersion($s->version, null, FeeType::Participation)->first();
    expect($row['balanceCents'])->toBe(-3000);
});

test('a partial refund leaves a group payment completed and is recorded against one student', function () {
    $s = new ParticipationScenario;
    [$a, $b] = [$s->accepted(), $s->accepted()];
    $transaction = $s->pay($a, FeeType::Participation, 6000);
    $transaction->allocations()->update(['amount' => 3000]);
    PaymentAllocation::create(['payment_transaction_id' => $transaction->id, 'candidate_id' => $b->id, 'amount' => 3000, 'allocated_at' => now()]);
    $transaction->update(['raw_payload' => ['resource' => ['id' => 'CAP1']]]);

    $refund = new WebhookEvent('', PaymentTransactionStatus::Refunded, 3000, ['event_type' => 'PAYMENT.CAPTURE.REFUNDED'], 'REF1', 'CAP1');
    // Delivered twice: vendors retry.
    ProcessPaymentWebhookJob::dispatchSync(Vendor::Paypal, $refund, $s->version->event_id);
    ProcessPaymentWebhookJob::dispatchSync(Vendor::Paypal, $refund, $s->version->event_id);

    expect($transaction->refresh()->status)->toBe(PaymentTransactionStatus::Completed)
        ->and($transaction->reportedPartialRefunds())->toBe(['REF1' => 3000]);

    Livewire::actingAs(makeFounder())
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->assertSee('Refunds to record')
        ->call('openRefund', $transaction->id)
        ->set('refundCandidateId', (string) $b->id)
        ->call('saveRefund')
        ->assertHasNoErrors()
        ->assertDontSee('Refunds to record');

    $ledger = app(CandidateFeeLedger::class);
    expect($ledger->paidCents($a, FeeType::Participation))->toBe(3000)
        ->and($ledger->paidCents($b, FeeType::Participation))->toBe(0)
        ->and(PaymentTransaction::where('payment_type', PaymentType::Refund->value)->value('amount'))->toBe(-3000);
});

test('a group checkout is fully allocated to the selected students, surcharge included', function () {
    $s = new ParticipationScenario;
    [$a, $b] = [$s->accepted(), $s->accepted()];
    $fees = $s->version->fees;
    $fees->update(['epayment_surcharge' => 150]);
    $transaction = PaymentTransaction::create([
        'version_id' => $s->version->id,
        'source' => PaymentSource::TeacherEpayment,
        'payer_teacher_id' => $s->teacher->id,
        'amount' => $fees->amountForCheckout(FeeType::Participation, 2),
        'status' => PaymentTransactionStatus::Pending,
        'fee_type' => FeeType::Participation,
    ]);

    app(PaymentAllocationService::class)->allocateCheckout($transaction, collect([$a, $b]), $fees, FeeType::Participation);

    expect($transaction->load('allocations')->unallocatedAmount())->toBe(0)
        ->and($transaction->allocations->pluck('amount', 'candidate_id')->all())->toEqual([$a->id => 3150, $b->id => 3000]);
    // Nothing counts as paid until the payment completes.
    expect(app(CandidateFeeLedger::class)->paidCents($b, FeeType::Participation))->toBe(0);

    $transaction->update(['status' => PaymentTransactionStatus::Completed]);
    expect(app(CandidateFeeLedger::class)->paidCents($b, FeeType::Participation))->toBe(3000);
});

test('a full refund still refunds the whole payment', function () {
    $s = new ParticipationScenario;
    $transaction = $s->pay($s->accepted(), FeeType::Participation, 3000);

    ProcessPaymentWebhookJob::dispatchSync(Vendor::Paypal, new WebhookEvent((string) $transaction->vendor_transaction_id, PaymentTransactionStatus::Refunded, 3000, [], 'REF1'), $s->version->event_id);

    expect($transaction->refresh()->status)->toBe(PaymentTransactionStatus::Refunded);
});

test('a PayPal refund names its capture', function () {
    $s = new ParticipationScenario;
    $event = app(PaypalPaymentGateway::class)->parseWebhookEvent(Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode([
        'event_type' => 'PAYMENT.CAPTURE.REFUNDED',
        'resource' => ['id' => 'REF1', 'amount' => ['value' => '30.00'], 'links' => [['rel' => 'up', 'href' => 'https://api.paypal.com/v2/payments/captures/CAP1']]],
    ])));

    expect([$event?->vendorCaptureId, $event?->refundId, $event?->amountCents])->toBe(['CAP1', 'REF1', 3000]);
});

test('cancelling at PayPal frees the student to try again and captures nothing', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $transaction = $s->pay($candidate, FeeType::Participation, 3000, PaymentTransactionStatus::Pending);
    $transaction->update(['payer_student_id' => $candidate->student_id]);
    $gateway = Mockery::mock(PaypalPaymentGateway::class);
    $gateway->shouldNotReceive('captureOrder');
    app()->instance(PaypalPaymentGateway::class, $gateway);

    actingAs($candidate->student->user);
    get(route('payments.paypal.return', ['version' => $s->version->id, 'candidate' => $candidate->id, 'cancelled' => 1, 'token' => $transaction->vendor_transaction_id]))
        ->assertRedirect(route('sfdi.events.candidate', $candidate));

    expect($transaction->refresh()->status)->toBe(PaymentTransactionStatus::Expired);
});

test('a pending group checkout stops the student paying the same fee', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $transaction = $s->pay($candidate, FeeType::Participation, 3000, PaymentTransactionStatus::Pending);
    $transaction->update(['source' => PaymentSource::TeacherEpayment, 'payer_teacher_id' => $s->teacher->id]);

    expect($transaction->refresh()->load('allocations')->isAwaitingConfirmation())->toBeTrue();

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiShow::class, ['candidate' => $candidate])
        ->assertSee('Participation payment being confirmed')
        ->call('payNow', 'participation')
        ->assertNoRedirect();
});

test('before payment opens, the page says when and shows the controls disabled', function () {
    $s = new ParticipationScenario;
    $s->accepted();
    VersionDate::create(['version_id' => $s->version->id, 'date_type' => VersionDateType::ParticipationFee, 'start_at' => now()->addDay(), 'end_at' => now()->addDays(5)]);

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertSee('Online payment opens')
        ->assertSee('Select all unpaid')
        ->assertSeeHtml('x-bind:disabled="true || ');
});

test('the pay button shows the vendor and total', function () {
    $s = new ParticipationScenario;
    $s->accepted();

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertSee('with Square')
        ->assertSeeHtml('* 3000 + 0')
        ->assertSeeHtml('x-bind:disabled="false || ');
});

test('the teacher Dashboard and Registrations show participation fees due until they are paid', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $s->accepted(['status' => CandidateStatus::NotAccepted]);
    $s->teacher->schools()->attach($s->school->id, ['is_active' => true, 'verified_at' => now()]);
    actingAs($s->teacher->user);

    foreach (['dashboard', 'registrations.index'] as $route) {
        get(route($route))->assertOk()
            ->assertSee('Participation fees due')
            ->assertSee('1 student unpaid, $30.00 due')
            ->assertSee(route('registrations.participation-fees', $s->version));
    }

    $s->pay($candidate, FeeType::Participation, 3000);

    foreach (['dashboard', 'registrations.index'] as $route) {
        get(route($route))->assertOk()->assertDontSee('Participation fees due');
    }
});

test('a teacher collection never counts as money the Version received', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id]);

    $row = PaymentReconciliation::baseRows($s->version, null, FeeType::Participation)->first();
    expect($row)->toMatchArray(['dueCents' => 3000, 'paidCents' => 0, 'balanceCents' => 3000, 'collectedCents' => 3000]);

    $feeRow = app(FeeReconciliationService::class)->rowsForVersion($s->version, null, FeeType::Participation)->first();
    expect($feeRow)->toMatchArray(['paidCents' => 0, 'balanceCents' => 3000, 'collectedCents' => 3000]);

    Livewire::actingAs(makeFounder())
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->set('fee', 'participation')
        ->assertSee('Teacher has collected $30.00 from students (not yet received)');
});

test('a teacher can still pay the event for a student whose check they collected', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id]);

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertSee('Collected by you')
        ->call('selectAllUnpaid')
        ->assertSet('selectedCandidateIds', [(string) $candidate->id])
        ->call('payParticipation')
        ->assertRedirect('https://pay.example');

    expect($s->checkouts->all())->toBe([['ids' => [$candidate->id], 'fee' => FeeType::Participation]]);
});

test('a collected check is not counted twice once the teacher pays the event for it', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id]);
    $forwarded = $s->pay($candidate, FeeType::Participation, 3000);
    $forwarded->update(['source' => PaymentSource::TeacherEpayment, 'payer_teacher_id' => $s->teacher->id]);

    $ledger = app(CandidateFeeLedger::class);
    expect($ledger->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(0)
        ->and($ledger->studentPaidCents($candidate, FeeType::Participation))->toBe(3000)
        ->and($ledger->studentBalanceCents($s->version, $candidate, FeeType::Participation))->toBe(0);

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiShow::class, ['candidate' => $candidate])
        ->assertSee('Paid $30.00')
        ->assertSee('Paid in full');
});

test('a student who paid part online and part to their teacher owes nothing', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $s->pay($candidate, FeeType::Participation, 1500);
    TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id, 'amount' => 1500]);

    $ledger = app(CandidateFeeLedger::class);
    expect($ledger->studentBalanceCents($s->version, $candidate, FeeType::Participation))->toBe(0)
        ->and($ledger->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(1500);
});

test('a student who paid their teacher sees Paid and is not offered Pay Now', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id, 'reference_number' => 'CHK-77']);

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiShow::class, ['candidate' => $candidate])
        ->assertSee('Paid in full')
        ->assertDontSee('CHK-77')
        ->assertDontSee($s->teacher->user->name.' collected')
        ->call('payNow', 'participation')
        ->assertNoRedirect();

    expect($s->checkouts)->toHaveCount(0);
});

test('a refund the teacher gives back nets against what they collected, not the event balance', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id]);

    Livewire::actingAs($s->teacher->user)
        ->test(CandidateDetail::class, ['version' => $s->version, 'candidate' => $candidate])
        ->call('recordPayment')
        ->set('payment_type', 'refund')
        ->set('payment_amount', '30')
        ->call('savePayment')
        ->assertHasNoErrors();

    $ledger = app(CandidateFeeLedger::class);
    expect($ledger->collectedCents($candidate, FeeType::Participation))->toBe(0)
        ->and($ledger->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(3000)
        ->and(PaymentTransaction::count())->toBe(0);
});

test('a teacher removes their own collection but not a co-teacher\'s', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $mine = TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id]);
    $theirs = TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id]);

    Livewire::actingAs($s->teacher->user)
        ->test(CandidateDetail::class, ['version' => $s->version, 'candidate' => $candidate])
        ->call('deleteCollection', $mine->id)
        ->call('deleteCollection', $theirs->id);

    expect(TeacherFeeCollection::pluck('id')->all())->toBe([$theirs->id]);
});

test('teacher-recorded manual payments from before collections still count as Version money', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $legacy = $s->pay($candidate, FeeType::Participation, 3000);
    $legacy->update(['source' => PaymentSource::Manual, 'vendor' => null, 'payment_type' => PaymentType::Check, 'payer_teacher_id' => $s->teacher->id]);

    expect(app(CandidateFeeLedger::class)->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(0)
        ->and(PaymentReconciliation::baseRows($s->version, null, FeeType::Participation)->first())->toMatchArray(['paidCents' => 3000, 'collectedCents' => 0]);
});

test('the teacher exports carry collected amounts', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    TeacherFeeCollection::factory()->create(['candidate_id' => $candidate->id, 'teacher_id' => $s->teacher->id]);
    $s->teacher->schools()->attach($s->school->id, ['is_active' => true, 'verified_at' => now()]);
    actingAs($s->teacher->user);

    $csv = get(route('registrations.participation-fees-export', ['version' => $s->version, 'format' => 'csv']))->assertOk()->streamedContent();
    expect($csv)->toContain('Collected by Teacher')->toContain(',30.00');

    get(route('registrations.participation-fees-export', ['version' => $s->version, 'format' => 'pdf']))->assertOk();
});

test('a teacher records a check from the Participation Fees page without opening the student', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertSee('Record Check / Cash')
        ->call('openCollection', $candidate->id, 'participation')
        ->assertSet('payment_fee_type', 'participation')
        ->assertSee($candidate->student->user->name)
        ->set('payment_type', 'check')
        ->set('payment_amount', '30')
        ->set('payment_reference_number', 'CHK-101')
        ->call('savePayment')
        ->assertHasNoErrors()
        ->assertSet('collectionCandidateId', null)
        ->assertSee('Collected by you');

    $collection = TeacherFeeCollection::sole();
    expect($collection->candidate_id)->toBe($candidate->id)
        ->and($collection->teacher_id)->toBe($s->teacher->id)
        ->and($collection->amount)->toBe(3000)
        ->and($collection->reference_number)->toBe('CHK-101')
        ->and(PaymentTransaction::count())->toBe(0)
        ->and(app(CandidateFeeLedger::class)->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(3000);
});

test('the Participation Fees page records an owed registration fee against registration', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->call('openCollection', $candidate->id, 'registration')
        ->assertSet('payment_fee_type', 'registration')
        ->set('payment_type', 'cash')
        ->set('payment_amount', '20')
        ->call('savePayment')
        ->assertHasNoErrors();

    expect(TeacherFeeCollection::sole()->fee_type)->toBe(FeeType::Registration);
});

test('the Participation Fees page refuses to record for another teacher\'s student', function () {
    $s = new ParticipationScenario;
    $s->accepted();
    $other = $s->accepted(['teacher_id' => Teacher::factory()->create()->id]);

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->call('openCollection', $other->id, 'participation')
        ->assertStatus(404);

    expect(TeacherFeeCollection::count())->toBe(0);
});

test('the Participation Fees page validates the Record Check / Cash form', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->call('openCollection', $candidate->id, 'participation')
        ->set('payment_type', 'purchase_order')
        ->set('payment_amount', '0')
        ->call('savePayment')
        ->assertHasErrors(['payment_type', 'payment_amount']);

    expect(TeacherFeeCollection::count())->toBe(0);
});

/**
 * An Event Manager records a purchase order for the scenario's school and
 * allocates it to the given students, one fee each.
 *
 * @param  list<Candidate>  $candidates
 */
function recordPurchaseOrder(ParticipationScenario $s, array $candidates, int $cents, string $poNumber = 'PO-1'): PaymentTransaction
{
    $s->teacher->schools()->syncWithoutDetaching([$s->school->id => ['is_active' => true, 'verified_at' => now()]]);
    $founder = makeFounder();

    Livewire::actingAs($founder)
        ->test(ParticipatingSchools::class, ['version' => $s->version])
        ->call('openPayment', $s->school->id, $s->teacher->id)
        ->set('paymentFeeType', 'participation')
        ->set('paymentType', 'purchase_order')
        ->set('amount', number_format($cents / 100, 2, '.', ''))
        ->set('referenceNumber', $poNumber)
        ->call('savePayment')
        ->assertHasNoErrors();

    $purchaseOrder = PaymentTransaction::where('reference_number', $poNumber)->sole();

    // A PO equal to what's owed was already split across the students, in
    // name order, when it was saved; allocate by hand only when it wasn't.
    if ($purchaseOrder->unallocatedAmount() > 0) {
        Livewire::actingAs($founder)
            ->test(PaymentReconciliation::class, ['version' => $s->version])
            ->call('openAllocate', $purchaseOrder->id)
            ->set('allocationAmounts', collect($candidates)->mapWithKeys(fn (Candidate $c): array => [$c->id => '30.00'])->all())
            ->call('saveAllocations')
            ->assertHasNoErrors();
    }

    return $purchaseOrder->refresh();
}

test('an Event Manager\'s purchase order stays outstanding until it is received', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $purchaseOrder = recordPurchaseOrder($s, [$candidate], 3000);

    expect($purchaseOrder->status)->toBe(PaymentTransactionStatus::Promised)
        ->and($purchaseOrder->paid_at)->toBeNull();

    $ledger = app(CandidateFeeLedger::class);
    expect($ledger->balanceCents($s->version, $candidate, FeeType::Participation))->toBe(3000)
        ->and($ledger->paidCents($candidate, FeeType::Participation))->toBe(0)
        ->and($ledger->promisedCents($candidate, FeeType::Participation))->toBe(3000)
        ->and(PaymentReconciliation::baseRows($s->version, null, FeeType::Participation)->first())
        ->toMatchArray(['paidCents' => 0, 'balanceCents' => 3000, 'promisedCents' => 3000]);

    Livewire::actingAs(makeFounder())
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->set('fee', 'participation')
        ->assertSee('Purchase Orders on File')
        ->assertSee('PO #PO-1')
        ->assertSee('PO on file $30.00 (not yet received)');
});

test('a purchase order on file stops anyone paying the same fee online, and the student sees Paid', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    recordPurchaseOrder($s, [$candidate], 3000);

    Livewire::actingAs($s->teacher->user)
        ->test(CandidateDetail::class, ['version' => $s->version, 'candidate' => $candidate])
        ->assertDontSee('Pay Participation Fee')
        ->assertSee('PO on file');

    Livewire::actingAs($s->teacher->user)
        ->test(ParticipationFees::class, ['version' => $s->version])
        ->assertSee('PO on file')
        ->assertSee('covered by a purchase order on file')
        ->call('selectAllUnpaid')
        ->assertSet('selectedCandidateIds', [])
        ->set('selectedCandidateIds', [(string) $candidate->id])
        ->call('payParticipation')
        ->assertNoRedirect();

    Livewire::actingAs($candidate->student->user)
        ->test(SfdiShow::class, ['candidate' => $candidate])
        ->assertSee('Paid in full')
        ->assertDontSee('PO on file')
        ->assertDontSee('PO-1')
        ->call('payNow', 'participation')
        ->assertNoRedirect();

    expect($s->checkouts)->toHaveCount(0);
});

test('marking a purchase order received in full makes it paid', function () {
    $s = new ParticipationScenario;
    [$a, $b] = [$s->accepted(), $s->accepted()];
    $purchaseOrder = recordPurchaseOrder($s, [$a, $b], 6000);

    Livewire::actingAs(makeFounder())
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->call('openReceive', $purchaseOrder->id)
        ->assertSet('receivedAmount', '60.00')
        ->set('receivedOn', '2026-11-20')
        ->set('receivedCheckNumber', '5521')
        ->call('saveReceive')
        ->assertHasNoErrors()
        ->assertDontSee('Purchase Orders on File');

    $purchaseOrder->refresh();
    $ledger = app(CandidateFeeLedger::class);
    expect($purchaseOrder->status)->toBe(PaymentTransactionStatus::Completed)
        ->and((string) $purchaseOrder->getRawOriginal('paid_at'))->toStartWith('2026-11-20')
        ->and($purchaseOrder->comments)->toContain('check #5521')
        ->and(PaymentTransaction::count())->toBe(1)
        ->and($ledger->balanceCents($s->version, $a, FeeType::Participation))->toBe(0)
        ->and($ledger->balanceCents($s->version, $b, FeeType::Participation))->toBe(0)
        ->and($ledger->promisedCents($a, FeeType::Participation))->toBe(0);
});

test('a short check pays what arrived and leaves the rest of the purchase order outstanding', function () {
    $s = new ParticipationScenario;
    [$a, $b] = [$s->accepted(), $s->accepted()];
    // The PO is split in name order, and a short check pays those splits in order.
    $a->student->user->update(['last_name' => 'Adams']);
    $b->student->user->update(['last_name' => 'Baker']);
    $purchaseOrder = recordPurchaseOrder($s, [$a, $b], 6000);

    Livewire::actingAs(makeFounder())
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->call('openReceive', $purchaseOrder->id)
        ->set('receivedAmount', '45.00')
        ->set('receivedCheckNumber', '9001')
        ->call('saveReceive')
        ->assertHasNoErrors();

    $purchaseOrder->refresh();
    $received = PaymentTransaction::where('status', PaymentTransactionStatus::Completed->value)->sole();
    $ledger = app(CandidateFeeLedger::class);

    expect($received->amount)->toBe(4500)
        ->and($received->reference_number)->toBe('PO-1')
        ->and($received->unallocatedAmount())->toBe(0)
        ->and($purchaseOrder->status)->toBe(PaymentTransactionStatus::Promised)
        ->and($purchaseOrder->amount)->toBe(1500)
        ->and($purchaseOrder->unallocatedAmount())->toBe(0)
        // The first student is paid; the second has $15 paid and $15 still on the PO.
        ->and($ledger->balanceCents($s->version, $a, FeeType::Participation))->toBe(0)
        ->and($ledger->balanceCents($s->version, $b, FeeType::Participation))->toBe(1500)
        ->and($ledger->promisedCents($b, FeeType::Participation))->toBe(1500);
});

test('a purchase order cannot be received for more than is on file, or twice', function () {
    $s = new ParticipationScenario;
    $candidate = $s->accepted();
    $purchaseOrder = recordPurchaseOrder($s, [$candidate], 3000);
    $founder = makeFounder();

    Livewire::actingAs($founder)
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->call('openReceive', $purchaseOrder->id)
        ->set('receivedAmount', '30.01')
        ->call('saveReceive')
        ->assertHasErrors(['receivedAmount']);

    Livewire::actingAs($founder)
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->call('openReceive', $purchaseOrder->id)
        ->call('saveReceive');

    Livewire::actingAs($founder)
        ->test(PaymentReconciliation::class, ['version' => $s->version])
        ->call('openReceive', $purchaseOrder->id)
        ->assertStatus(422);
});

test('checks and cash an Event Manager records are still completed right away', function () {
    $s = new ParticipationScenario;
    $s->accepted();

    Livewire::actingAs(makeFounder())
        ->test(ParticipatingSchools::class, ['version' => $s->version])
        ->call('openPayment', $s->school->id, $s->teacher->id)
        ->set('paymentType', 'check')
        ->set('amount', '30')
        ->call('savePayment')
        ->assertHasNoErrors();

    expect(PaymentTransaction::sole()->status)->toBe(PaymentTransactionStatus::Completed);
});
