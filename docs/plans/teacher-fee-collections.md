# Teacher fee collections

Status: **Built on `feature/teacher-fee-collections`, not merged** (2026-11-30).
Prod needs migration `2026_11_30_000001_create_teacher_fee_collections_table` run by hand.

## Problem

A check or cash a student hands their teacher, recorded on the teacher's
student page (Registrations → Candidate → Payment → Record Check / Cash), is
the teacher's internal record. The money hasn't reached the Version. Today
`CandidateDetail::savePayment()` stores it as a completed `source=manual`
`payment_transactions` row with a 100% `payment_allocations` row, the same
shape as money the Version received. That counts it as paid in Payment
Reconciliation, Participating Schools, the Pay buttons' due amounts, group
checkout, the Version Dashboard, the director weekly update, data downloads
and the scorecard.

Effects:
- Version totals are overstated (local copy: v93 34 rows / $660.01, v88 8 rows / $224).
- A teacher can't pay the Version for a student whose check they recorded.
  The student shows $0 due, so Pay buttons and group checkout leave them out.

## Rules (confirmed by the product owner, 2026-11-30)

1. Money the Version received comes only from: student e-payment, teacher
   e-payment (group checkout), and payments entered on Event Manager pages
   (Participating Schools lump sums, then allocated on Payment Reconciliation).
2. Anything recorded on teacher pages is internal, even when the teacher is
   also an Event Manager. Version money is only ever recorded on Event Manager pages.
3. Applies to registration, participation and housing fees.
4. A refund the teacher gives back (e.g. returns a check) is internal. Only
   refunds processed through the e-payment vendor are part of reconciliation.
5. **Forward only.** Existing `payment_transactions` / `payment_allocations`
   rows, including the past teacher-recorded ones, stay exactly as they are,
   on prod and everywhere else. No backfill or reclassification.
6. The student sees just "Paid". The portal doesn't say who collected it.

## Two balances

| Balance | Met by | Used by |
|---|---|---|
| **Version balance** (what the school/teacher owes the event) | `payment_allocations` on completed transactions (unchanged) | Payment Reconciliation, Participating Schools, scorecard, data downloads, analytics, Pay buttons' due amounts, group checkout, `CheckoutInProgressGuard` |
| **Student balance** (what the student still owes anyone) | See below | Student portal (Sfdi Events Show): "Paid", Pay Now visibility |

`CandidateFeeLedger` keeps its current meaning (Version balance). Added
`collectedCents()`, `collectedByCandidate()`, `studentPaidCents()` and
`studentBalanceCents()` rather than changing what `paidCents()` means.

**No double counting.** A check the teacher collects and then pays the event
for is the same dollars twice. So the student has paid:

    their own e-payments (source = candidate_epayment)
      + max(teacher collections, other Version money: teacher e-payments and Event Manager entries)

| Case | Student paid |
|---|---|
| Collect $30, then pay the event $30 | $30 |
| Collect $30, not yet forwarded | $30 |
| School pays $30, nothing collected | $30 |
| $15 own e-payment + $15 check to teacher | $30 |

## Data model

New table `teacher_fee_collections` (model `TeacherFeeCollection`):

| column | notes |
|---|---|
| id | |
| candidate_id | cascade on delete; moved by StudentMergeService |
| teacher_id | collector (the acting teacher) |
| fee_type | registration / participation / housing (`FeeType`) |
| payment_type | check / cash / other / refund (`PaymentType` subset; no PO, since a PO isn't student money) |
| amount | signed cents; a refund is stored negative, like today's manual refunds |
| reference_number | nullable |
| comments | nullable |
| paid_at | date |
| recorded_by_user_id | |
| timestamps | |

No `version_id`/`school_id`: both come from the candidate.

A separate table, not a flag on `payment_transactions`, so the ~20 existing
`payment_allocations` readers stay correct as Version money without changes.

Prod: the migration must be run by hand (no migrate deploy hook).

## Changes

### Teacher: student page (`CandidateDetail`)
- `savePayment()` writes a `TeacherFeeCollection`, not a `PaymentTransaction` + allocation.
- Payment History lists both kinds, labelled "Paid to the event" and "Collected by you".
- Pay Registration / Participation / Housing Fee stay driven by the Version balance,
  so the teacher can still pay the event for a student who paid them by check.
- Modal: drop Purchase Order from the type list; update the callout to explain this
  is the teacher's own record and doesn't count as paid to the event.
- Overpayment warning stays on the Version balance.

### Teacher: Participation Fees page (`ParticipationFees`, `FeeReconciliationService`)
- Add a "Collected" column beside "Paid" (to the event). Totals card gets Collected.
- Balance and "Select all unpaid" stay on the Version balance. That's the
  common case: collect checks from students, then pay the event in one checkout.
- PDF/CSV exports get the Collected column.
- Record Check / Cash on each student row (and on registration-owed rows), so a
  stack of checks can be logged without opening each student. Same form as the
  student page (`RecordsTeacherFeeCollections` + `partials/record-collection-modal`).
  Removing an entry stays on the student page.
- Footer note copy updated.

### Teacher: Version Dashboard + director weekly update
- "Paid" stays as Version money. Add a small "Collected" indicator or column
  (see open questions).

### Student portal (`Sfdi\Events\Show`)
- Paid amount and Pay Now visibility use the **student** balance. A teacher
  collection counts, so the student isn't offered Pay Now for a fee they paid
  their teacher (avoids double payment).
- Label is just "Paid".

### Registration History (`RegistrationHistoryService`)
- Include collections in the teacher and student timelines as their own entry type
  ("Collected by teacher: check #…"), separate from payments to the event.

### Event Manager pages
- No change to the money math. Teacher collections never appear in Payment
  Reconciliation, Participating Schools, scorecard, data downloads or analytics.
- Manual refunds on Payment Reconciliation (`PaymentReconciliation.php:253`)
  stay as they are. They're event-side refunds.

### Estimate form (`EstimateFormData`)
- Found while checking consistency: "ePayments" summed completed payments for
  every fee against a Registration-only subtotal. Now Registration only, like
  the weekly update and reconciliation. Collections were never included.

### Unchanged on purpose
- Existing manual `payment_transactions` rows recorded by teachers keep counting
  as Version money (rule 5).
- `CandidateFeeCalculator` / waivers: due amounts unchanged.

## Tests
- Teacher Record Check / Cash creates a collection, no transaction or allocation.
- Collection doesn't change Payment Reconciliation / Participating Schools / Version balance.
- Teacher can still group-checkout a student whose fee they collected.
- Student portal hides Pay Now when collections cover the fee and shows "Paid".
- Teacher refund collection nets against collected, not the Version balance.
- Existing teacher-recorded `payment_transactions` still count (forward-only guard).
- Participation Fees page shows Collected; exports include it.

## Decisions (2026-11-30)
1. A teacher can delete a collection they recorded (internal record, so mistakes are theirs to fix).
2. Version Dashboard and director weekly update get their own "Collected" column.
3. Event Managers see teachers' collected amounts **as a hint only**, e.g. on
   Payment Reconciliation when allocating a school check. Never part of any total.
