<?php

declare(strict_types=1);

namespace App\Enums;

enum CandidateStatus: string
{
    case Eligible = 'eligible';
    case Pending = 'pending';
    case Registered = 'registered';
    case Withdrew = 'withdrew';
    case TeacherWithdrawn = 'teacher_withdrawn';
    case Adjudicated = 'adjudicated';
    case NoShow = 'no_show';
    case Incomplete = 'incomplete';
    case Accepted = 'accepted';
    case NotAccepted = 'not_accepted';
    case Declined = 'declined';
    case Removed = 'removed';

    public function label(): string
    {
        return match ($this) {
            self::Eligible => 'Eligible',
            self::Pending => 'Pending',
            self::Registered => 'Registered',
            self::Withdrew => 'Withdrew',
            self::TeacherWithdrawn => 'Teacher Withdrawn',
            self::Adjudicated => 'Adjudicated',
            self::NoShow => 'No Show',
            self::Incomplete => 'Incomplete',
            self::Accepted => 'Accepted',
            self::NotAccepted => 'Not Accepted',
            self::Declined => 'Declined',
            self::Removed => 'Removed',
        };
    }

    /** @return list<self> */
    public static function registrationStates(): array
    {
        return [self::Eligible, self::Pending, self::Registered];
    }

    /**
     * Every state a Candidate can be in while still meaningfully "in" a
     * Room's roster for Tab Room tracking purposes: still awaiting a
     * decision (Registered), or already resolved by Ensemble Cut-offs
     * (NoShow/Incomplete/Accepted/NotAccepted). Used by
     * AdjudicationService::candidatesForRoom() so a Room's roster and
     * progress don't silently lose a Candidate the moment a cutoff is
     * applied for their Voice Part — see EnsembleCutoffService, which
     * writes exactly these four resolved states.
     *
     * @return list<self>
     */
    public static function roomTrackingStates(): array
    {
        return [self::Registered, self::NoShow, self::Incomplete, self::Accepted, self::NotAccepted];
    }

    /**
     * Whether Ensemble Cut-offs has already resolved this Candidate — the
     * four states EnsembleCutoffService writes. Editing such a Candidate's
     * scores leaves that resolution stale until cut-offs are re-applied
     * (see Tab Room Add/Edit Scores' re-evaluate warning).
     */
    public function isCutoffResolved(): bool
    {
        return in_array($this, [self::NoShow, self::Incomplete, self::Accepted, self::NotAccepted], true);
    }

    public function isActive(): bool
    {
        return in_array($this, [self::Eligible, self::Pending, self::Registered], true);
    }

    /**
     * Every state that still owes the registration fee — everyone except an
     * explicit withdrawal (Withdrew/TeacherWithdrawn). Broader than
     * registrationStates() alone because Ensemble Cut-offs can resolve a
     * Candidate to Accepted/NotAccepted/NoShow/Incomplete before the Version
     * is formally closed (see CloseAudition), and none of those outcomes
     * excuses an unpaid registration fee.
     *
     * @return list<self>
     */
    public static function registrationFeeEligibleStates(): array
    {
        return [
            self::Eligible, self::Pending, self::Registered,
            self::NoShow, self::Incomplete, self::Accepted, self::NotAccepted,
        ];
    }

    /**
     * Every state that actually owes the registration fee on a balance
     * report — Registered, or already resolved by Ensemble Cut-offs. Narrower
     * than registrationFeeEligibleStates(), which answers "may this fee be
     * paid?" and deliberately admits Eligible/Pending so a teacher can pay
     * ahead of checklist completion; an Eligible/Pending candidate hasn't
     * registered yet, so nothing is due for them. Payments already allocated
     * to such a candidate still count toward "Paid" on the reports.
     *
     * @return list<self>
     */
    public static function registrationFeeOwedStates(): array
    {
        return [self::Registered, self::NoShow, self::Incomplete, self::Accepted, self::NotAccepted];
    }

    /**
     * The states a Rehearsal Manager (or Tab Room staff) may move an accepted
     * Candidate between once the Version is closed: still Accepted, or
     * Declined, Withdrew or Removed after selection. Candidates keep their
     * accepted_ensemble_id through these changes, so the Ensemble
     * Participation page can still list them and a change can be undone.
     *
     * @return list<self>
     */
    public static function postSelectionStates(): array
    {
        return [self::Accepted, self::Declined, self::Withdrew, self::Removed];
    }

    /**
     * Every Candidate who registered, whatever happened after — Registered
     * itself plus each later state (adjudication, Ensemble Cut-offs, and an
     * accepted student declining). Keeps a registrant headcount steady once
     * results are released instead of draining as Registered resolves.
     * Withdrawals and removals are excluded.
     *
     * @return list<self>
     */
    public static function registrantStates(): array
    {
        return [
            self::Registered, self::Adjudicated, self::NoShow, self::Incomplete,
            self::Accepted, self::NotAccepted, self::Declined,
        ];
    }
}
