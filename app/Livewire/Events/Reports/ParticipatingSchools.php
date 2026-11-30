<?php

declare(strict_types=1);

namespace App\Livewire\Events\Reports;

use App\Concerns\ScopesReports;
use App\Enums\CandidateStatus;
use App\Enums\FeeType;
use App\Enums\PaymentSource;
use App\Enums\PaymentTransactionStatus;
use App\Enums\PaymentType;
use App\Mail\PacketReceivedMail;
use App\Models\Candidate;
use App\Models\PaymentAllocation;
use App\Models\PaymentTransaction;
use App\Models\School;
use App\Models\Version;
use App\Models\VersionTeacherPacket;
use App\Services\CandidateFeeCalculator;
use App\Services\CandidateFeeLedger;
use App\Services\PaymentAllocationService;
use App\Services\VersionRoleAssignmentService;
use Flux\Flux;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('components.layouts.app')]
class ParticipatingSchools extends Component
{
    use ScopesReports;
    use WithPagination;

    /**
     * School/teacher rows per page — rendering every row at once (in
     * duplicate, for the mobile-card and desktop-table layouts) made this
     * report take several seconds to respond on large rosters.
     */
    private const PER_PAGE = 25;

    public Version $version;

    #[Url]
    public string $search = '';

    #[Url]
    public string $packetFilter = '';

    #[Url]
    public string $balanceFilter = '';

    public string $sortColumn = 'school';

    public string $sortDirection = 'asc';

    public ?int $paymentSchoolId = null;

    public ?int $paymentTeacherId = null;

    /** Shown in the Payment modal heading so the EM knows which school they're recording for. */
    public string $paymentSchoolName = '';

    public string $paymentFeeType = 'registration';

    public string $paymentType = '';

    public string $amount = '';

    public string $referenceNumber = '';

    public string $comments = '';

    /** The just-recorded payment awaiting a manual split in the allocate modal. */
    public ?int $allocatingTransactionId = null;

    /**
     * Candidate ids checked in the allocate modal (checkbox values arrive as strings).
     *
     * @var list<string>
     */
    public array $allocationSelected = [];

    /**
     * Dollar amount per candidate id, prefilled with their remaining fee on check.
     *
     * @var array<int|string, string>
     */
    public array $allocationAmounts = [];

    public function mount(Version $version, VersionRoleAssignmentService $roles): void
    {
        $this->authorizeReports($version, $roles);

        $this->version = $version;
    }

    public function sortBy(string $column): void
    {
        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedPacketFilter(): void
    {
        $this->resetPage();
    }

    public function updatedBalanceFilter(): void
    {
        $this->resetPage();
    }

    public function togglePacket(int $schoolId, int $teacherId): void
    {
        $this->assertPairInScope($schoolId, $teacherId);

        $packet = VersionTeacherPacket::firstOrNew([
            'version_id' => $this->version->id,
            'school_id' => $schoolId,
            'teacher_id' => $teacherId,
        ]);

        if ($packet->isReceived()) {
            $packet->fill(['received_at' => null, 'received_by_user_id' => null])->save();
        } else {
            $packet->fill(['received_at' => now(), 'received_by_user_id' => Auth::id()])->save();
        }
    }

    public function openPayment(int $schoolId, int $teacherId): void
    {
        $this->assertPairInScope($schoolId, $teacherId);

        $this->paymentSchoolId = $schoolId;
        $this->paymentTeacherId = $teacherId;
        $this->paymentSchoolName = (string) School::find($schoolId)?->name;
        $this->paymentFeeType = ($this->version->collectsParticipationFees() ? FeeType::Participation : FeeType::Registration)->value;
        $this->paymentType = '';
        $this->amount = '';
        $this->referenceNumber = '';
        $this->comments = '';
        $this->resetErrorBag();
    }

    public function savePayment(PaymentAllocationService $allocations): void
    {
        abort_if($this->paymentSchoolId === null || $this->paymentTeacherId === null, 400);
        $this->assertPairInScope($this->paymentSchoolId, $this->paymentTeacherId);

        $modalPaymentTypes = [PaymentType::Check->value, PaymentType::PurchaseOrder->value, PaymentType::Cash->value, PaymentType::Other->value];

        $validated = $this->validate([
            'paymentFeeType' => ['required', Rule::enum(FeeType::class)],
            'paymentType' => ['required', 'string', Rule::in($modalPaymentTypes)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'referenceNumber' => ['nullable', 'string', 'max:100'],
            'comments' => ['nullable', 'string', 'max:1000'],
        ]);

        $isPurchaseOrder = $validated['paymentType'] === PaymentType::PurchaseOrder->value;
        $feeType = FeeType::from($validated['paymentFeeType']);
        $amountCents = (int) round(((float) $validated['amount']) * 100);

        // A lump-sum, school/teacher-level payment counts toward a balance
        // only through per-candidate allocations (epayment-integration.md
        // §1.1). It's saved before any allocation, so closing the allocate
        // modal never loses it — it stays unallocated for Payment
        // Reconciliation.
        $transaction = PaymentTransaction::create([
            'version_id' => $this->version->id,
            'source' => PaymentSource::Manual,
            // Without this the payment never reaches the per-fee totals.
            'fee_type' => $feeType,
            'payer_teacher_id' => $this->paymentTeacherId,
            'school_id' => $this->paymentSchoolId,
            'amount' => $amountCents,
            // A purchase order is a promise, not money: it stays outstanding
            // until marked received (docs/plans/purchase-orders-promised.md).
            'status' => $isPurchaseOrder ? PaymentTransactionStatus::Promised : PaymentTransactionStatus::Completed,
            'payment_type' => $validated['paymentType'],
            'reference_number' => $validated['referenceNumber'] !== null && $validated['referenceNumber'] !== '' ? $validated['referenceNumber'] : null,
            'comments' => $validated['comments'] !== null && $validated['comments'] !== '' ? $validated['comments'] : null,
            'recorded_by_user_id' => Auth::id(),
            'paid_at' => $isPurchaseOrder ? null : now(),
        ]);

        $this->modal('payment-form')->close();

        $owing = $this->owingCandidates($this->paymentSchoolId, $this->paymentTeacherId, $feeType);
        $school = $this->schoolLabel();
        $noun = $isPurchaseOrder ? 'Purchase order' : 'Payment';
        $poNote = $isPurchaseOrder ? ' It stays outstanding until you mark it received on Payment Reconciliation.' : '';

        if ($owing->isEmpty()) {
            Flux::toast("{$noun} recorded for {$school}. No students owe this fee, so it stays unallocated on Payment Reconciliation.", variant: 'warning');

            return;
        }

        // Exactly what's owed: no judgment call, so split it student by student.
        if ($amountCents === (int) $owing->sum('remainingCents')) {
            $allocations->allocateMany($transaction, $owing->map(fn (array $row): int => $row['remainingCents'])->all(), Auth::user());

            $count = $owing->count();
            Flux::toast("{$noun} recorded for {$school} and allocated to {$count} ".Str::plural('student', $count).'.'.$poNote, variant: 'success');

            return;
        }

        $this->allocatingTransactionId = $transaction->id;
        $this->allocationSelected = [];
        $this->allocationAmounts = [];
        $this->resetErrorBag();
        $this->modal('payment-allocate')->show();
    }

    /** Checking a student fills in their remaining fee; unchecking clears it. */
    public function updatedAllocationSelected(): void
    {
        $selected = array_map('intval', $this->allocationSelected);

        foreach ($this->allocatingOwing() as $candidateId => $row) {
            if (! in_array($candidateId, $selected, true)) {
                unset($this->allocationAmounts[$candidateId]);
            } elseif (($this->allocationAmounts[$candidateId] ?? '') === '') {
                $this->allocationAmounts[$candidateId] = number_format($row['remainingCents'] / 100, 2, '.', '');
            }
        }
    }

    public function saveAllocations(PaymentAllocationService $allocations): void
    {
        $transaction = $this->allocatingTransaction();
        $owing = $this->allocatingOwing();

        // addError() errors persist across requests; drop the last attempt's.
        $this->resetErrorBag();

        $amountsByCandidateId = [];

        foreach (array_unique(array_map('intval', $this->allocationSelected)) as $candidateId) {
            // Only students listed in the modal — never an id sent from outside it.
            abort_unless($owing->has($candidateId), 403);

            $raw = trim((string) ($this->allocationAmounts[$candidateId] ?? ''));
            $remainingCents = $owing[$candidateId]['remainingCents'];

            if (! is_numeric($raw) || (float) $raw <= 0) {
                $this->addError("allocationAmounts.{$candidateId}", 'Enter an amount greater than zero.');

                continue;
            }

            $cents = (int) round(((float) $raw) * 100);

            if ($cents > $remainingCents) {
                $this->addError("allocationAmounts.{$candidateId}", 'More than this student owes ($'.number_format($remainingCents / 100, 2).').');

                continue;
            }

            $amountsByCandidateId[$candidateId] = $cents;
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        if ($amountsByCandidateId === []) {
            $this->addError('allocationSelected', 'Check at least one student.');

            return;
        }

        $totalCents = array_sum($amountsByCandidateId);
        $availableCents = $transaction->unallocatedAmount();

        if ($totalCents > $availableCents) {
            $this->addError('allocationSelected', 'That allocates $'.number_format($totalCents / 100, 2).', more than the $'.number_format($availableCents / 100, 2).' payment.');

            return;
        }

        $allocations->allocateMany($transaction, $amountsByCandidateId, Auth::user());

        $leftoverCents = $availableCents - $totalCents;
        $count = count($amountsByCandidateId);

        $this->allocatingTransactionId = null;
        $this->allocationSelected = [];
        $this->allocationAmounts = [];
        $this->modal('payment-allocate')->close();

        Flux::toast(
            'Allocated $'.number_format($totalCents / 100, 2)." to {$count} ".Str::plural('student', $count).' at '.$this->schoolLabel().'.'
                .($leftoverCents > 0 ? ' $'.number_format($leftoverCents / 100, 2).' stays unallocated on Payment Reconciliation.' : ''),
            variant: 'success',
        );
    }

    /**
     * This teacher's students at this school who still owe $feeType, with
     * what's left: due (net of waivers) minus what's paid and what a
     * purchase order on file already covers, so nothing is allocated twice.
     *
     * @return Collection<int<0, max>, array{candidate: Candidate, remainingCents: int<1, max>}> keyed by candidate id
     */
    private function owingCandidates(int $schoolId, int $teacherId, FeeType $feeType): Collection
    {
        $owedStatusValues = array_map(
            fn (CandidateStatus $s): string => $s->value,
            CandidateStatus::registrationFeeOwedStates(),
        );

        $candidates = Candidate::where('version_id', $this->version->id)
            ->where('school_id', $schoolId)
            ->where('teacher_id', $teacherId)
            ->whereIn('status', $owedStatusValues)
            ->with(['student.user', 'feeWaivers'])
            ->get();

        $ledger = app(CandidateFeeLedger::class);
        $ids = $candidates->pluck('id');
        $paid = $ledger->paidByCandidate($ids, $feeType);
        $promised = $ledger->promisedByCandidate($ids, $feeType);

        return $candidates
            ->mapWithKeys(fn (Candidate $c): array => [$c->id => [
                'candidate' => $c,
                'remainingCents' => $ledger->dueCents($this->version, $c, $feeType) - $paid->get($c->id, 0) - $promised->get($c->id, 0),
            ]])
            ->filter(fn (array $row): bool => $row['remainingCents'] > 0)
            ->sortBy(fn (array $row): string => mb_strtolower($row['candidate']->student->user->last_name.' '.$row['candidate']->student->user->first_name));
    }

    private function allocatingTransaction(): PaymentTransaction
    {
        abort_if($this->allocatingTransactionId === null, 400);

        $transaction = PaymentTransaction::where('id', $this->allocatingTransactionId)
            ->where('version_id', $this->version->id)
            ->with('allocations')
            ->firstOrFail();

        abort_if($transaction->school_id === null || $transaction->payer_teacher_id === null, 400);
        $this->assertPairInScope($transaction->school_id, $transaction->payer_teacher_id);

        return $transaction;
    }

    /**
     * @return Collection<int<0, max>, array{candidate: Candidate, remainingCents: int<1, max>}>
     */
    private function allocatingOwing(): Collection
    {
        $transaction = $this->allocatingTransaction();

        // getRawOriginal(): Larastan can't infer the enum cast.
        $feeType = FeeType::tryFrom((string) $transaction->getRawOriginal('fee_type')) ?? FeeType::Registration;

        return $this->owingCandidates((int) $transaction->school_id, (int) $transaction->payer_teacher_id, $feeType);
    }

    private function schoolLabel(): string
    {
        return $this->paymentSchoolName !== '' ? $this->paymentSchoolName : 'this school';
    }

    /**
     * Emails every teacher (within the acting user's county scope) whose
     * packet is received but not yet confirmed, in one batch, then stamps
     * confirmation_sent_at/confirmation_sent_by_user_id on each — see
     * event-version-orientation.md §5.10.
     */
    public function sendConfirmations(): void
    {
        $query = VersionTeacherPacket::where('version_id', $this->version->id)
            ->whereNotNull('received_at')
            ->whereNull('confirmation_sent_at')
            ->with(['teacher.user', 'school']);

        if ($this->reportCountyIds !== null) {
            $query->whereHas('school', fn ($q) => $q->whereIn('county_id', $this->reportCountyIds));
        }

        $pending = $query->get();

        foreach ($pending as $packet) {
            Mail::to($packet->teacher->user->email)->send(new PacketReceivedMail($this->version));

            $packet->update([
                'confirmation_sent_at' => now(),
                'confirmation_sent_by_user_id' => Auth::id(),
            ]);
        }

        Flux::toast($pending->isEmpty() ? 'No confirmations were pending.' : "Sent {$pending->count()} confirmation(s).", variant: 'success');
    }

    public function render(): View
    {
        $baseRows = self::baseRows($this->version, $this->reportCountyIds);
        $allRows = self::filterAndSort($baseRows, $this->search, $this->packetFilter, $this->balanceFilter, $this->sortColumn, $this->sortDirection);

        $page = $this->getPage();
        $pageRows = $allRows->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $paginator = new LengthAwarePaginator(
            $pageRows,
            $allRows->count(),
            self::PER_PAGE,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page'],
        );

        $allocatingTransaction = $this->allocatingTransactionId !== null
            ? $this->allocatingTransaction()
            : null;

        return view('livewire.events.reports.participating-schools', [
            'rows' => $pageRows,
            'allocatingTransaction' => $allocatingTransaction,
            'allocationRows' => $allocatingTransaction !== null ? $this->allocatingOwing() : collect(),
            'rowsPaginator' => $paginator,
            // From the unfiltered rows, so the Waived column doesn't come and
            // go as filters change (docs/plans/student-fee-waivers.md).
            'hasWaivers' => $baseRows->sum('waivedCents') > 0,
        ]);
    }

    /**
     * @param  list<int>|null  $countyIds
     * @return Collection<array-key, mixed>
     */
    public static function baseRows(Version $version, ?array $countyIds): Collection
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
            ->with(['teacher.user.phones', 'school']);

        if ($countyIds !== null) {
            $query->whereHas('school', fn ($q) => $q->whereIn('county_id', $countyIds));
        }

        $candidates = $query->get();

        // Registration (+ participation once closed, Accepted only), net of
        // per-student fee waivers — see CandidateFeeCalculator.
        $calculator = app(CandidateFeeCalculator::class);
        $calculator->loadWaivers($candidates);
        $dueForCandidate = fn (Candidate $candidate): int => $calculator->combinedDueCents($version, $candidate);
        $waivedForCandidate = fn (Candidate $candidate): int => $calculator->combinedWaivedCents($version, $candidate);

        $packets = VersionTeacherPacket::where('version_id', $version->id)->get()->keyBy(fn (VersionTeacherPacket $p): string => "{$p->school_id}:{$p->teacher_id}");

        $candidateIdsByPair = $candidates->groupBy(fn (Candidate $c): string => "{$c->school_id}:{$c->teacher_id}")
            ->map(fn (Collection $group): array => $group->pluck('id')->all());

        // "Paid" is sum(payment_allocations.amount) for Completed
        // transactions only, resolved via each allocation's own candidate —
        // never payment_transactions.school_id/payer_teacher_id, which is
        // only a creation-time snapshot (epayment-integration.md §1.1). A
        // lump-sum payment recorded via savePayment() above intentionally
        // does NOT count here until it's been allocated to specific
        // candidates through the reconciliation screen (§4 step 6) — this
        // is a deliberate behavior change from the old teacher_payments
        // total, which counted immediately on entry.
        $paidByCandidateId = PaymentAllocation::whereIn('candidate_id', $candidates->pluck('id'))
            ->whereHas('paymentTransaction', fn ($q) => $q->where('status', PaymentTransactionStatus::Completed->value))
            ->get()
            ->groupBy('candidate_id')
            ->map(fn (Collection $g): int => (int) $g->sum('amount'));

        // Only registered (or cut-off-resolved) candidates owe anything — an
        // Eligible/Pending one hasn't registered yet. Paid above still sums
        // every non-withdrawn candidate, so money paid ahead isn't hidden.
        $owedStatusValues = array_map(
            fn (CandidateStatus $s): string => $s->value,
            CandidateStatus::registrationFeeOwedStates(),
        );
        $owes = fn (Candidate $c): bool => in_array($c->getRawOriginal('status'), $owedStatusValues, true);

        return $candidates->groupBy(fn (Candidate $c): string => "{$c->school_id}:{$c->teacher_id}")
            ->map(function (Collection $group, string $key) use ($dueForCandidate, $waivedForCandidate, $packets, $candidateIdsByPair, $paidByCandidateId, $owes): array {
                $first = $group->first();
                $owing = $group->filter($owes);
                $count = $owing->count();
                $dueCents = $owing->sum($dueForCandidate);
                $waivedCents = (int) $owing->sum($waivedForCandidate);
                $waivedCount = $owing->filter(fn (Candidate $c): bool => $waivedForCandidate($c) > 0)->count();

                $paidCents = 0;
                foreach ($candidateIdsByPair->get($key, []) as $candidateId) {
                    $paidCents += $paidByCandidateId->get($candidateId, 0);
                }

                return [
                    'key' => $key,
                    'school' => $first->school,
                    'teacher' => $first->teacher,
                    'count' => $count,
                    'packet' => $packets->get($key),
                    'dueCents' => $dueCents,
                    'waivedCents' => $waivedCents,
                    'waivedCount' => $waivedCount,
                    'paidCents' => $paidCents,
                    'balanceCents' => $dueCents - $paidCents,
                ];
            })
            // A school/teacher with only not-yet-registered candidates is
            // shown only if they've already paid something for them.
            ->filter(fn (array $row): bool => $row['count'] > 0 || $row['paidCents'] > 0);
    }

    /**
     * @param  Collection<array-key, mixed>  $rows
     * @return Collection<array-key, mixed>
     */
    public static function filterAndSort(Collection $rows, string $search, string $packetFilter, string $balanceFilter, string $sortColumn, string $sortDirection): Collection
    {
        $search = mb_strtolower(trim($search));

        if ($search !== '') {
            $rows = $rows->filter(function (array $row) use ($search): bool {
                $user = $row['teacher']->user;
                $school = $row['school'];

                return str_contains(mb_strtolower($user->first_name), $search)
                    || str_contains(mb_strtolower($user->last_name), $search)
                    || ($school instanceof School && str_contains(mb_strtolower($school->name), $search));
            });
        }

        if ($packetFilter === 'outstanding') {
            $rows = $rows->filter(fn (array $row): bool => ! ($row['packet']?->isReceived() ?? false));
        }

        if ($balanceFilter !== '') {
            $rows = $rows->filter(function (array $row) use ($balanceFilter): bool {
                return match ($balanceFilter) {
                    'due' => $row['balanceCents'] > 0,
                    'overpayment' => $row['balanceCents'] < 0,
                    'none' => $row['balanceCents'] === 0,
                    default => true,
                };
            });
        }

        $sortValue = fn (array $row): int|string => match ($sortColumn) {
            'teacher' => mb_strtolower($row['teacher']->user->last_name),
            'count' => $row['count'],
            'due' => $row['dueCents'],
            'balance' => $row['balanceCents'],
            default => mb_strtolower($row['school']->name),
        };

        $rows = $sortDirection === 'desc'
            ? $rows->sortByDesc($sortValue)
            : $rows->sortBy($sortValue);

        return $rows->values()->keyBy('key');
    }

    /** Any listed row can be updated, including one whose candidates are all resolved. */
    private function assertPairInScope(int $schoolId, int $teacherId): void
    {
        abort_unless(self::baseRows($this->version, $this->reportCountyIds)->has("{$schoolId}:{$teacherId}"), 403);
    }
}
