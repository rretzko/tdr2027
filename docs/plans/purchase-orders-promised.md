# Purchase orders stay outstanding until the check arrives

Status: **In progress** on `feature/purchase-order-promised` (2026-11-30). No migration.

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
