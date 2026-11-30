<?php

declare(strict_types=1);

namespace App\Livewire\Events\Reports;

use App\Concerns\ManagesFeeWaivers;
use App\Concerns\ScopesReports;
use App\Enums\CandidateStatus;
use App\Enums\FeeType;
use App\Enums\PaymentSource;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Models\Candidate;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\School;
use App\Models\Teacher;
use App\Models\TeacherFeeCollection;
use App\Models\Version;
use App\Services\CandidateFeeCalculator;
use App\Services\CandidateFeeLedger;
use App\Services\FeeReconciliationService;
use App\Services\PaymentAllocationService;
use App\Services\PurchaseOrderService;
use App\Services\VersionRoleAssignmentService;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Registration-Manager-facing replacement for Payment Roster
 * (epayment-integration.md §3/§4 step 8) — a "Needs Reconciliation" queue
 * (every payment_transactions row still short of fully allocated, Version-
 * wide) plus school- and Version-level balance rollups computed from
 * payment_allocations, not the old candidate_payments/teacher_payments
 * union. The allocate-to-candidates action reuses PaymentAllocationService,
 * the same one VersionDashboard's teacher-scoped "Your Unreconciled
 * Payments" section uses (§4 step 6) — this view is simply unscoped: any
 * candidate in the Version, not just one teacher's own roster.
 */
#[Layout('components.layouts.app')]
class PaymentReconciliation extends Component
{
    use ManagesFeeWaivers;
    use ScopesReports;

    public Version $version;

    #[Url]
    public string $search = '';

    /** FeeType value, or '' for all fees together. */
    #[Url]
    public string $fee = '';

    #[Locked]
    public ?int $refundTransactionId = null;

    public string $refundCandidateId = '';

    public string $refundAmount = '';

    /** The purchase order Mark received is open for. */
    #[Locked]
    public ?int $receivingTransactionId = null;

    public string $receivedAmount = '';

    public string $receivedOn = '';

    public string $receivedCheckNumber = '';

    public ?int $allocatingTransactionId = null;

    public string $allocationCandidateSearch = '';

    /**
     * @var array<string, string>
     */
    public array $allocationAmounts = [];

    #[Locked]
    public ?int $paymentDetailsSchoolId = null;

    #[Locked]
    public bool $canViewPaymentDetails = false;

    /**
     * School whose fee-eligible students are listed in the "Fee waivers"
     * modal. Unlike Participating Candidates (Registered only), this list
     * includes Accepted students, so Participation/Housing can still be
     * waived after the Version closes (docs/plans/student-fee-waivers.md).
     */
    #[Locked]
    public ?int $feeWaiverSchoolId = null;

    public function mount(Version $version, VersionRoleAssignmentService $roles): void
    {
        $this->authorizeReports($version, $roles);

        $this->version = $version;

        // The per-school "who paid" drill-down is Event Manager (or Founder)
        // only — Registration/Co-Registration Managers see the balances but
        // not the payment-by-payment detail.
        $this->canViewPaymentDetails = $roles->canManageEvent(Auth::user(), $version->event);
    }

    public function showPaymentDetails(int $schoolId, VersionRoleAssignmentService $roles): void
    {
        abort_unless($roles->canManageEvent(Auth::user(), $this->version->event), 403);
        abort_unless($this->withinReportScope(School::findOrFail($schoolId)->county_id), 403);

        $this->paymentDetailsSchoolId = $schoolId;
        $this->modal('payment-details')->show();
    }

    public function showFeeWaivers(int $schoolId, VersionRoleAssignmentService $roles): void
    {
        abort_unless($roles->canWaiveFees(Auth::user(), $this->version), 403);
        abort_unless($this->withinReportScope(School::findOrFail($schoolId)->county_id), 403);

        $this->feeWaiverSchoolId = $schoolId;
        $this->modal('school-fee-waivers')->show();
    }

    protected function feeWaiverCandidate(int $candidateId): Candidate
    {
        $query = Candidate::where('id', $candidateId)
            ->where('version_id', $this->version->id)
            ->whereIn('status', self::feeEligibleStatusValues());

        if ($this->feeWaiverSchoolId !== null) {
            $query->where('school_id', $this->feeWaiverSchoolId);
        }

        if ($this->reportCountyIds !== null) {
            $query->whereHas('school', fn ($q) => $q->whereIn('county_id', $this->reportCountyIds));
        }

        return $query->firstOrFail();
    }

    /**
     * Back to the school's student list after saving one student's waivers.
     */
    protected function afterFeeWaiversSaved(): void
    {
        if ($this->feeWaiverSchoolId !== null) {
            $this->modal('school-fee-waivers')->show();
        }
    }

    /**
     * @return list<string>
     */
    private static function feeEligibleStatusValues(): array
    {
        return array_map(
            fn (CandidateStatus $s): string => $s->value,
            CandidateStatus::registrationFeeEligibleStates(),
        );
    }

    /**
     * Unscoped by design — a Registration Manager (or Co-Registration
     * Manager, within their county) can allocate any transaction in the
     * Version to any of that Version's candidates, not just their own
     * roster. Compare VersionDashboard::openAllocate(), which is teacher-
     * scoped.
     */
    /**
     * Opens Mark received for a purchase order on file. Same reach as
     * openAllocate(): any PO in the Version, within the report's counties.
     */
    public function openReceive(int $transactionId): void
    {
        $purchaseOrder = $this->purchaseOrderOnFile($transactionId);

        $this->receivingTransactionId = $purchaseOrder->id;
        $this->receivedAmount = number_format($purchaseOrder->amount / 100, 2, '.', '');
        $this->receivedOn = now()->format('Y-m-d');
        $this->receivedCheckNumber = '';
        $this->resetErrorBag();
        $this->modal('receive-purchase-order')->show();
    }

    public function saveReceive(PurchaseOrderService $purchaseOrders): void
    {
        abort_if($this->receivingTransactionId === null, 400);
        $purchaseOrder = $this->purchaseOrderOnFile($this->receivingTransactionId);

        $this->validate([
            'receivedAmount' => ['required', 'numeric', 'min:0.01', 'max:'.number_format($purchaseOrder->amount / 100, 2, '.', '')],
            'receivedOn' => ['required', 'date', 'before_or_equal:today'],
            'receivedCheckNumber' => ['nullable', 'string', 'max:100'],
        ]);

        $receivedCents = (int) round(((float) $this->receivedAmount) * 100);
        $purchaseOrders->receive($purchaseOrder, $receivedCents, Carbon::parse($this->receivedOn), $this->receivedCheckNumber, Auth::user());

        $this->receivingTransactionId = null;
        $this->modal('receive-purchase-order')->close();

        $school = $purchaseOrder->school->name ?? 'the school';
        $short = $purchaseOrder->amount - $receivedCents;
        Flux::toast(
            $short > 0
                ? 'Recorded $'.number_format($receivedCents / 100, 2)." from {$school}. \$".number_format($short / 100, 2).' of the purchase order is still outstanding.'
                : 'Recorded $'.number_format($receivedCents / 100, 2)." from {$school}. The purchase order is paid.",
            variant: 'success',
        );
    }

    private function purchaseOrderOnFile(int $transactionId): PaymentTransaction
    {
        $purchaseOrder = PaymentTransaction::where('id', $transactionId)
            ->where('version_id', $this->version->id)
            ->with('school')
            ->firstOrFail();

        abort_unless($this->withinReportScope($purchaseOrder->school?->county_id), 403);
        abort_unless($purchaseOrder->isPromised(), 422, 'This purchase order has already been received.');

        return $purchaseOrder;
    }

    public function openAllocate(int $transactionId): void
    {
        $transaction = PaymentTransaction::where('id', $transactionId)
            ->where('version_id', $this->version->id)
            ->firstOrFail();

        abort_unless($this->withinReportScope($transaction->school?->county_id), 403);
        abort_unless($transaction->isAllocatable(), 422, 'This payment has not been completed, so it cannot be allocated yet.');

        $this->allocatingTransactionId = $transaction->id;
        $this->allocationAmounts = [];
        $this->allocationCandidateSearch = '';
        $this->resetErrorBag();
        $this->modal('allocate-payment')->show();
    }

    public function saveAllocations(PaymentAllocationService $allocations): void
    {
        abort_if($this->allocatingTransactionId === null, 400);

        $transaction = PaymentTransaction::where('id', $this->allocatingTransactionId)
            ->where('version_id', $this->version->id)
            ->firstOrFail();

        $versionCandidateIds = Candidate::where('version_id', $this->version->id)->pluck('id')->all();

        $amountsByCandidateId = [];

        foreach ($this->allocationAmounts as $candidateId => $rawAmount) {
            if ($rawAmount === '') {
                continue;
            }

            $candidateId = (int) $candidateId;
            abort_unless(in_array($candidateId, $versionCandidateIds, true), 403);

            $amountsByCandidateId[$candidateId] = (int) round(((float) $rawAmount) * 100);
        }

        if ($amountsByCandidateId === []) {
            $this->addError('allocationAmounts', 'Enter at least one amount.');

            return;
        }

        $allocations->allocateMany($transaction, $amountsByCandidateId, Auth::user());

        $this->allocatingTransactionId = null;
        $this->modal('allocate-payment')->close();

        Flux::toast('Payment allocated.', variant: 'success');
    }

    public function openRefund(int $transactionId, VersionRoleAssignmentService $roles, FeeReconciliationService $reconciliation): void
    {
        $entry = $this->unrecordedRefund($transactionId, $roles, $reconciliation);

        $this->refundTransactionId = $transactionId;
        $this->refundCandidateId = '';
        $this->refundAmount = number_format($entry['unrecordedCents'] / 100, 2, '.', '');
        $this->resetErrorBag();
        $this->modal('record-refund')->show();
    }

    /**
     * Records a vendor-reported partial refund against one student, as a
     * manual refund carrying the payment's vendor id.
     */
    public function saveRefund(VersionRoleAssignmentService $roles, FeeReconciliationService $reconciliation): void
    {
        abort_if($this->refundTransactionId === null, 400);
        $entry = $this->unrecordedRefund($this->refundTransactionId, $roles, $reconciliation);
        $transaction = $entry['transaction'];

        $this->validate([
            'refundCandidateId' => ['required', Rule::in($transaction->allocations->pluck('candidate_id')->map(strval(...))->all())],
            'refundAmount' => ['required', 'numeric', 'min:0.01', 'max:'.number_format($entry['unrecordedCents'] / 100, 2, '.', '')],
        ]);

        $candidate = Candidate::with('student.user')->findOrFail((int) $this->refundCandidateId);
        $cents = -(int) round(((float) $this->refundAmount) * 100);

        DB::transaction(function () use ($transaction, $candidate, $cents): void {
            $refund = PaymentTransaction::create([
                'version_id' => $this->version->id,
                'source' => PaymentSource::Manual,
                'fee_type' => $transaction->getRawOriginal('fee_type'),
                'payer_teacher_id' => $transaction->payer_teacher_id,
                'school_id' => $candidate->school_id,
                'amount' => $cents,
                'status' => PaymentTransactionStatus::Completed,
                'payment_type' => PaymentType::Refund,
                'reference_number' => $transaction->vendor_transaction_id,
                'comments' => 'Refund reported by the payment service',
                'recorded_by_user_id' => Auth::id(),
                'paid_at' => now(),
            ]);

            PaymentAllocation::create([
                'payment_transaction_id' => $refund->id,
                'candidate_id' => $candidate->id,
                'amount' => $cents,
                'allocated_by_user_id' => Auth::id(),
                'allocated_at' => now(),
            ]);
        });

        $this->refundTransactionId = null;
        $this->modal('record-refund')->close();
        Flux::toast("Refund recorded for {$candidate->student->user->name}.", variant: 'success');
    }

    /**
     * @return array{transaction: PaymentTransaction, unrecordedCents: int}
     */
    private function unrecordedRefund(int $transactionId, VersionRoleAssignmentService $roles, FeeReconciliationService $reconciliation): array
    {
        abort_unless($roles->canManageEvent(Auth::user(), $this->version->event), 403);

        $entry = $reconciliation->unrecordedRefunds($this->version, $this->reportCountyIds)
            ->first(fn (array $entry): bool => $entry['transaction']->id === $transactionId);
        abort_if($entry === null, 404);

        return $entry;
    }

    public function render(FeeReconciliationService $reconciliation): View
    {
        $feeType = FeeType::tryFrom($this->fee);
        $allSchoolRows = self::baseRows($this->version, $this->reportCountyIds, $feeType);
        $studentRows = $feeType !== null
            ? self::filterStudentRows($reconciliation->rowsForVersion($this->version, $this->reportCountyIds, $feeType), '')
            : collect();
        $unrecordedRefunds = $this->canViewPaymentDetails
            ? $reconciliation->unrecordedRefunds($this->version, $this->reportCountyIds)
            : collect();

        // The Version-level rollup always reflects every school in scope,
        // regardless of the search box below — only the table itself filters.
        $schoolRows = self::filterRows($allSchoolRows, $this->search);
        $versionTotals = self::versionTotals($allSchoolRows);

        $needsReconciliation = self::unreconciledTransactions($this->version, $this->reportCountyIds, $feeType);
        $purchaseOrders = self::purchaseOrdersOnFile($this->version, $this->reportCountyIds, $feeType);

        $allocatingTransaction = $needsReconciliation->firstWhere('id', $this->allocatingTransactionId);
        $allocationCandidates = $this->allocationCandidates($allocatingTransaction);

        $paymentDetailsRow = $this->canViewPaymentDetails && $this->paymentDetailsSchoolId !== null
            ? $allSchoolRows->first(fn (array $row): bool => $row['school']?->id === $this->paymentDetailsSchoolId)
            : null;

        return view('livewire.events.reports.payment-reconciliation', [
            'feeType' => $feeType,
            'feeOptions' => array_values(array_filter(
                FeeType::cases(),
                fn (FeeType $type): bool => app(CandidateFeeCalculator::class)->configuredFeeCents($this->version, $type) > 0,
            )),
            'ensembleTotals' => $feeType === FeeType::Participation ? FeeReconciliationService::ensembleTotals($studentRows) : collect(),
            'studentRows' => self::filterStudentRows($studentRows, $this->search),
            'unallocatedCents' => (int) $needsReconciliation->sum(fn (PaymentTransaction $t): int => $t->unallocatedAmount()),
            'unrecordedRefunds' => $unrecordedRefunds,
            'refundEntry' => $unrecordedRefunds->first(fn (array $entry): bool => $entry['transaction']->id === $this->refundTransactionId),
            'schoolRows' => $schoolRows,
            'versionTotals' => $versionTotals,
            'needsReconciliation' => $needsReconciliation,
            'purchaseOrders' => $purchaseOrders,
            'receivingPurchaseOrder' => $purchaseOrders->firstWhere('id', $this->receivingTransactionId),
            'allocatingTransaction' => $allocatingTransaction,
            'allocationCandidates' => $allocationCandidates,
            'paymentDetailsRow' => $paymentDetailsRow,
            'paymentDetails' => $paymentDetailsRow !== null
                ? self::paymentDetails($this->version, $this->paymentDetailsSchoolId, $feeType)
                : collect(),
            'canWaiveFees' => $this->canWaiveFees(),
            'waivableFeeTypes' => $this->waivableFeeTypes(),
            'feeWaiverSchool' => $this->feeWaiverSchoolId !== null ? School::find($this->feeWaiverSchoolId) : null,
            'feeWaiverCandidates' => $this->feeWaiverSchoolId !== null && $this->canWaiveFees()
                ? Candidate::where('version_id', $this->version->id)
                    ->where('school_id', $this->feeWaiverSchoolId)
                    ->whereIn('status', self::feeEligibleStatusValues())
                    ->with(['student.user', 'feeWaivers'])
                    ->get()
                    ->sortBy(fn (Candidate $c): string => mb_strtolower($c->student->user->sort_name))
                    ->values()
                : collect(),
        ]);
    }

    /**
     * The payments behind one school's "Paid" figure — one entry per
     * Completed transaction, carrying only the portion of it allocated to
     * this school's non-withdrawn candidates (a group payment can span
     * schools), plus the per-candidate breakdown. Uses exactly the same
     * candidate set and Completed-only rule as baseRows(), so the entries
     * always sum to that row's paidCents.
     *
     * @return Collection<int, array{transaction: PaymentTransaction, amountCents: int, allocations: Collection<int, PaymentAllocation>}>
     */
    public static function paymentDetails(Version $version, int $schoolId, ?FeeType $feeType = null): Collection
    {
        $feeEligibleStatusValues = array_map(
            fn (CandidateStatus $s): string => $s->value,
            CandidateStatus::registrationFeeEligibleStates(),
        );

        $allocations = PaymentAllocation::query()
            ->whereHas('candidate', fn ($q) => $q->where('version_id', $version->id)
                ->where('school_id', $schoolId)
                ->whereIn('status', $feeEligibleStatusValues))
            ->whereHas('paymentTransaction', fn ($q) => $q->where('status', PaymentTransactionStatus::Completed->value)
                ->when($feeType !== null, fn ($fee) => $fee->where(PaymentTransaction::paysFee($feeType))))
            ->with(['candidate.student.user', 'paymentTransaction.payerTeacher.user', 'paymentTransaction.payerStudent.user', 'paymentTransaction.recordedBy'])
            ->get()
            ->sortBy(fn (PaymentAllocation $a): string => mb_strtolower($a->candidate->student->user->last_name.' '.$a->candidate->student->user->first_name))
            ->values();

        /** @var array<int, array{transaction: PaymentTransaction, amountCents: int, allocations: list<PaymentAllocation>}> $entries */
        $entries = [];

        foreach ($allocations as $allocation) {
            $transaction = $allocation->paymentTransaction;

            if ($transaction === null) {
                continue;
            }

            $entries[$transaction->id] ??= ['transaction' => $transaction, 'amountCents' => 0, 'allocations' => []];
            $entries[$transaction->id]['amountCents'] += $allocation->amount;
            $entries[$transaction->id]['allocations'][] = $allocation;
        }

        // Oldest payment first — raw 'Y-m-d H:i:s' strings sort correctly as
        // strings; created_at stands in for a payment with no paid_at.
        return collect(array_values($entries))
            ->sortBy(fn (array $entry): string => (string) ($entry['transaction']->getRawOriginal('paid_at') ?? $entry['transaction']->getRawOriginal('created_at')))
            ->values()
            ->map(fn (array $entry): array => [...$entry, 'allocations' => collect($entry['allocations'])]);
    }

    /**
     * One row per school with a fee-eligible candidate — due/paid/balance.
     * "Due" is registration (always) plus participation (only once the
     * Version is closed, and only for a Candidate who was Accepted) — see
     * FeeType; the two are never combined into one flat per-candidate
     * figure. "Paid" is sum(payment_allocations.amount) for Completed
     * transactions only, resolved via each allocation's own candidate —
     * never payment_transactions.school_id, which is a creation-time triage
     * snapshot only (§1.1). Matches ParticipatingSchools' baseRows() exactly.
     *
     * @param  list<int>|null  $countyIds
     * @return Collection<int, mixed>
     */
    public static function baseRows(Version $version, ?array $countyIds, ?FeeType $feeType = null): Collection
    {
        // Broader than status=Registered alone — Ensemble Cut-offs can
        // resolve a Candidate to Accepted/NotAccepted/NoShow/Incomplete
        // before the Version is formally closed, and every one of those
        // outcomes still owes at least the registration fee.
        $feeEligibleStatusValues = array_map(
            fn (CandidateStatus $s): string => $s->value,
            CandidateStatus::registrationFeeEligibleStates(),
        );

        $query = Candidate::where('version_id', $version->id)
            ->whereIn('status', $feeEligibleStatusValues)
            ->with(['school', 'teacher.user']);

        if ($countyIds !== null) {
            $query->whereHas('school', fn ($q) => $q->whereIn('county_id', $countyIds));
        }

        $feeEligibleCandidates = $query->get();

        // Registration (+ participation once closed, Accepted only), net of
        // per-student fee waivers — see CandidateFeeCalculator.
        $calculator = app(CandidateFeeCalculator::class);
        $ledger = app(CandidateFeeLedger::class);
        $calculator->loadWaivers($feeEligibleCandidates);
        $dueForCandidate = fn (Candidate $candidate): int => $feeType === null
            ? $calculator->combinedDueCents($version, $candidate)
            : $ledger->dueCents($version, $candidate, $feeType);
        $waivedForCandidate = fn (Candidate $candidate): int => match (true) {
            $feeType === null => $calculator->combinedWaivedCents($version, $candidate),
            $candidate->hasFeeWaived($feeType) => $calculator->configuredFeeCents($version, $feeType),
            default => 0,
        };

        $paidByCandidateId = PaymentAllocation::whereIn('candidate_id', $feeEligibleCandidates->pluck('id'))
            ->whereHas('paymentTransaction', fn ($q) => $q->where('status', PaymentTransactionStatus::Completed->value)
                ->when($feeType !== null, fn ($fee) => $fee->where(PaymentTransaction::paysFee($feeType))))
            ->get()
            ->groupBy('candidate_id')
            ->map(fn (Collection $g): int => (int) $g->sum('amount'));

        // A hint only: what teachers recorded collecting from students
        // (TeacherFeeCollection). Not money the Version received, so it is
        // never part of paid or balance (docs/plans/teacher-fee-collections.md).
        // Also a hint only: purchase orders on file, allocated to these
        // students but not yet received.
        $promisedByCandidateId = PaymentAllocation::whereIn('candidate_id', $feeEligibleCandidates->pluck('id'))
            ->whereHas('paymentTransaction', fn ($q) => $q->where('status', PaymentTransactionStatus::Promised->value)
                ->when($feeType !== null, fn ($fee) => $fee->where(PaymentTransaction::paysFee($feeType))))
            ->get()
            ->groupBy('candidate_id')
            ->map(fn (Collection $g): int => (int) $g->sum('amount'));

        $collectedByCandidateId = TeacherFeeCollection::whereIn('candidate_id', $feeEligibleCandidates->pluck('id'))
            ->when($feeType !== null, fn ($q) => $q->where('fee_type', $feeType->value))
            ->get()
            ->groupBy('candidate_id')
            ->map(fn (Collection $g): int => (int) $g->sum('amount'));

        // Only registered (or cut-off-resolved) candidates owe anything — an
        // Eligible/Pending one hasn't registered yet. Paid still sums every
        // non-withdrawn candidate, so money paid ahead for one isn't hidden.
        $owedStatusValues = array_map(
            fn (CandidateStatus $s): string => $s->value,
            $feeType === null ? CandidateStatus::registrationFeeOwedStates() : $version->feeOwedStates($feeType),
        );
        $owes = fn (Candidate $c): bool => in_array($c->getRawOriginal('status'), $owedStatusValues, true);

        return $feeEligibleCandidates
            ->groupBy('school_id')
            ->map(function (Collection $group) use ($dueForCandidate, $waivedForCandidate, $paidByCandidateId, $collectedByCandidateId, $promisedByCandidateId, $owes): array {
                $first = $group->first();
                $owing = $group->filter($owes);
                $dueCents = $owing->sum($dueForCandidate);
                $waivedCents = (int) $owing->sum($waivedForCandidate);
                $waivedCount = $owing->filter(fn (Candidate $c): bool => $waivedForCandidate($c) > 0)->count();
                $paidCents = $group->sum(fn (Candidate $c): int => $paidByCandidateId->get($c->id, 0));

                return [
                    'school' => $first->school,
                    // A school can have more than one registering teacher
                    // in a Version, so every distinct one is listed.
                    'teachers' => $group->pluck('teacher')
                        ->filter()
                        ->unique('id')
                        ->sortBy(fn (Teacher $t): string => mb_strtolower($t->user->name))
                        ->values(),
                    'count' => $owing->count(),
                    'dueCents' => $dueCents,
                    'waivedCents' => $waivedCents,
                    'waivedCount' => $waivedCount,
                    'paidCents' => $paidCents,
                    'balanceCents' => $dueCents - $paidCents,
                    'collectedCents' => (int) $group->sum(fn (Candidate $c): int => $collectedByCandidateId->get($c->id, 0)),
                    'promisedCents' => (int) $group->sum(fn (Candidate $c): int => $promisedByCandidateId->get($c->id, 0)),
                ];
            })
            // A school with only not-yet-registered candidates is shown only
            // if it has already paid something for them.
            ->filter(fn (array $row): bool => $row['count'] > 0 || $row['paidCents'] > 0)
            ->sortBy(fn (array $row): string => mb_strtolower($row['school']->name ?? ''))
            ->values();
    }

    /**
     * One fee's student rows, matched by student, school, or teacher.
     *
     * @param  Collection<int, mixed>  $rows
     * @return Collection<int, mixed>
     */
    public static function filterStudentRows(Collection $rows, string $search): Collection
    {
        $search = mb_strtolower(trim($search));

        return $rows->filter(fn (array $row): bool => $search === '' || str_contains(mb_strtolower(implode(' ', [
            $row['candidate']->student->user->name,
            $row['candidate']->school->name ?? '',
            $row['candidate']->teacher->user->name,
        ])), $search))->values();
    }

    /**
     * @param  Collection<int, mixed>  $rows
     * @return Collection<int, mixed>
     */
    public static function filterRows(Collection $rows, string $search): Collection
    {
        $search = mb_strtolower(trim($search));

        if ($search === '') {
            return $rows;
        }

        return $rows->filter(fn (array $row): bool => str_contains(mb_strtolower((string) ($row['school']->name ?? '')), $search))->values();
    }

    /**
     * @param  Collection<int, mixed>  $schoolRows
     * @return array{dueCents: int, waivedCents: int, paidCents: int, balanceCents: int}
     */
    public static function versionTotals(Collection $schoolRows): array
    {
        return [
            'dueCents' => (int) $schoolRows->sum('dueCents'),
            'waivedCents' => (int) $schoolRows->sum('waivedCents'),
            'paidCents' => (int) $schoolRows->sum('paidCents'),
            'balanceCents' => (int) $schoolRows->sum('balanceCents'),
        ];
    }

    /**
     * Every completed payment_transactions row still short of fully
     * allocated, Version-wide, county-scoped via the transaction's own
     * denormalized (triage-only) school_id — see the class docblock.
     * Completed only, matching VersionDashboard's teacher-scoped queue:
     * pending/failed/refunded money can't be allocated to a candidate (see
     * PaymentTransaction::isAllocatable()), and the school/Version balance
     * rollups above already count Completed allocations only.
     *
     * @param  list<int>|null  $countyIds
     * @return Collection<int, PaymentTransaction>
     */
    public static function unreconciledTransactions(Version $version, ?array $countyIds, ?FeeType $feeType = null): Collection
    {
        return PaymentTransaction::where('version_id', $version->id)
            ->whereIn('status', [PaymentTransactionStatus::Completed->value, PaymentTransactionStatus::Promised->value])
            ->when($feeType !== null, fn ($query) => $query->where(PaymentTransaction::paysFee($feeType)))
            ->with(['allocations', 'school', 'payerTeacher.user'])
            ->get()
            ->filter(fn (PaymentTransaction $t): bool => $t->needsReconciliation())
            ->filter(fn (PaymentTransaction $t): bool => $countyIds === null || in_array($t->school?->county_id, $countyIds, true))
            ->values();
    }

    /**
     * Purchase orders still outstanding (Promised), oldest first, within the
     * report's counties.
     *
     * @param  list<int>|null  $countyIds
     * @return Collection<int, PaymentTransaction>
     */
    public static function purchaseOrdersOnFile(Version $version, ?array $countyIds, ?FeeType $feeType = null): Collection
    {
        return PaymentTransaction::where('version_id', $version->id)
            ->where('status', PaymentTransactionStatus::Promised->value)
            ->when($feeType !== null, fn ($query) => $query->where(PaymentTransaction::paysFee($feeType)))
            ->with(['allocations', 'school', 'payerTeacher.user'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (PaymentTransaction $t): bool => $countyIds === null || in_array($t->school?->county_id, $countyIds, true))
            ->values();
    }

    /**
     * Candidates offered in the allocate modal — defaults to the
     * transaction's own (denormalized, triage-only) school, narrowed or
     * broadened by search, capped rather than dumping the whole Version
     * roster into the page (the same leak class of bug fixed in
     * VersionDashboard's own allocate modal — see epayment-integration.md
     * §4 step 6).
     *
     * @return Collection<int, Candidate>
     */
    private function allocationCandidates(?PaymentTransaction $transaction): Collection
    {
        if ($transaction === null) {
            return collect();
        }

        $query = Candidate::where('version_id', $this->version->id)->with(['student.user', 'school']);

        if ($this->allocationCandidateSearch !== '') {
            $search = mb_strtolower(trim($this->allocationCandidateSearch));

            return $query->get()
                ->filter(fn (Candidate $c): bool => str_contains(mb_strtolower($c->student->user->name), $search))
                ->take(25)
                ->values();
        }

        if ($transaction->school_id !== null) {
            return $query->where('school_id', $transaction->school_id)->limit(25)->get();
        }

        return collect();
    }
}
