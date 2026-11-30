# Purchase orders stay outstanding until the check arrives

Status: **Live in prod** 2026-11-30 (main 170b72a). No migration. Cancelling a
PO is deferred; see [Deferred: cancel a purchase order](#deferred-cancel-a-purchase-order).

## Problem

An Event Manager records a school's purchase order on Participating Schools →
Record payment. It was saved as a **Completed** `payment_transactions` row, so
once allocated, those students showed as paid. A PO is a promise to pay; the
money arrives later, by check, and possibly short.

## Rules (confirmed by the product owner, 2026-11-30)

1. A PO stays outstanding until the check arrives.
2. **Forward only.** Existing PO rows (Completed) are left as they are.
3. When the check arrives, record the amount actually received. Anything short
   stays outstanding (there's no record of whether POs are ever under-paid).
4. Students see the fee as **"Paid"** while a PO is on file. Nothing about POs
   is shown to them.
5. Cancelling a PO is **held** for now.

## Model

- New `PaymentTransactionStatus::Promised` (`promised`, label "PO on file").
  Participating Schools saves a Purchase Order as Promised, `paid_at` null.
  Check, cash and other stay Completed.
- `isAllocatable()` allows Completed **and** Promised, so a PO can be tied to the
  students it covers (Payment Reconciliation's Needs Reconciliation, or the
  teacher's Version Dashboard). Every paid total already counts Completed only,
  so a Promised PO never counts as paid to the event.
- **No paying twice:** a Promised allocation for a fee blocks online payment of
  that fee for that student (teacher Pay buttons, group checkout, Participation
  Fees checkboxes and Select all unpaid). The student's own balance counts it
  as paid (`CandidateFeeLedger::studentPaidCents()`), so the portal shows Paid
  with no Pay Now.
- **Mark received** (Payment Reconciliation → Purchase Orders on File): the Event
  Manager enters the amount received, the date and the check number.
  - Full amount: the PO itself becomes Completed (`paid_at` = date received).
  - Less than the PO: a new Completed transaction for the amount received
    (same school, teacher and fee; PO type; reference = PO's reference) takes
    over the PO's student allocations in order, splitting one if needed; the
    PO's amount drops by what was received and stays Promised. Allocations can
    be moved afterwards with the usual allocate tools.

## Shown as

- Teacher: "PO on file" badge per student (Participation Fees, fee balance badge),
  PO-on-file total, status label "PO on file" in payment lists.
- Event Manager: Payment Reconciliation school rows note "PO on file $X (not yet
  received)" and a Purchase Orders on File list with Mark received.

## Deferred: cancel a purchase order

Held by the product owner 2026-11-30 for possible future work. Not built.

**Why it may be needed.** A PO on file blocks online payment for its students
until it's marked received. If a school withdraws the PO, sends the wrong
amount, or the Event Manager entered it by mistake, nothing today clears it:
the students stay "PO on file" and nobody can pay for them online. Today's
workarounds are a manual database fix, or marking it received for a token
amount, which is wrong.

**What it would do**
- A **Cancel** action on each row in Payment Reconciliation → Purchase Orders on
  File, with a required reason.
- The cancelled PO stops counting as on file: its students' Pay buttons, group
  checkout and the student portal's Pay Now come back, and the portal goes back
  to showing the fee as due.
- The PO stays on record (not deleted), shown as cancelled with who, when and why.

**Decisions to make first**
1. **Status.** A new `PaymentTransactionStatus::Cancelled`, or reuse `Failed`?
   A new case is clearer in reports. Every `match` on the status needs it:
   the status badges in `livewire/registrations/candidate-detail.blade.php` and
   `livewire/sfdi/events/show.blade.php`, and `ProcessPaymentWebhookJob::statusRank()`.
2. **Allocations.** Delete the PO's allocations on cancel, or keep them for history?
   Kept allocations must then be excluded from `promisedByCandidate()` and the
   Promised branch in `FeeReconciliationService::rows()`, which already key on
   status, so keeping them is likely free.
3. **Partly received POs.** After a short check, the PO holds only the remainder.
   Cancelling should cancel just that remainder and leave the received payment alone.
4. **Who may cancel.** The same reach as Mark received (report counties), or
   `canManageEvent` only?
5. **Undo.** Is reinstating a cancelled PO needed, or does the Event Manager just
   record a new one?
6. **Where the reason lives.** `comments` (no migration) or dedicated
   `cancelled_at` / `cancelled_by_user_id` / `cancel_reason` columns (migration,
   easier to report on).
7. **Notifications.** Tell the teacher their PO was cancelled and online payment
   is open again, or leave it silent?

**Related, also not built:** editing a PO's amount or reference after it's
recorded. Today the only change after recording is Mark received.

**Tests to add:** cancel clears "PO on file" and re-enables teacher and student
payment; a cancelled PO never counts as paid or promised; cancelling a partly
received PO keeps the received payment; out-of-county and already-received
POs are refused.
