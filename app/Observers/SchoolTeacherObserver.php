<?php

declare(strict_types=1);

namespace App\Observers;

use App\Mail\FounderAlertMail;
use App\Models\CoTeacherGrant;
use App\Models\Pivots\SchoolTeacher;
use App\Support\ReplacementTransferNotice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;

/**
 * Auto-revokes co-teaching grants when either side of a (school, teacher)
 * pair is no longer active+verified there — docs/plans/co-teacher-definition.md
 * §0/§3: "must be active to both teachers" is an ongoing condition, not just
 * a one-time check at grant time, and reactivating later does not restore a
 * revoked grant on its own; it must be re-granted.
 *
 * Also starts the replaced-teacher notice once a replacement link is active
 * and verified — see noticeIfReplacementReady() — and keeps the school email
 * trust columns in step (approved_school_email, school_email_confirmed_at).
 *
 * Relies on every school_teacher write going through a real Eloquent
 * update() (never updateExistingPivot(), which is a raw query-builder
 * statement that skips model events entirely) — see the comments on
 * Schools\Index::deactivate()/saveEdit().
 */
class SchoolTeacherObserver
{
    /**
     * Re-verifying a school email reactivates the link. The annual reset
     * (Founder\TeacherVerification::resetAllAndSendEmails()) clears both
     * verified_at and is_active, so a teacher who has left the school drops
     * off student-facing teacher lists until they prove they're still there.
     * Hooked here rather than in each verification path (email link, founder
     * manual verify, AddTeacher, Schools\Index auto-verify) so none can miss it.
     */
    public function updating(SchoolTeacher $pivot): void
    {
        // A new address hasn't been confirmed, whatever the old one was.
        if ($pivot->isDirty('school_email') && ! $pivot->isDirty('school_email_confirmed_at')) {
            $pivot->school_email_confirmed_at = null;
        }

        $becameVerified = $pivot->isDirty('verified_at')
            && $pivot->verified_at !== null
            && $pivot->getOriginal('verified_at') === null;

        if ($becameVerified && ! $pivot->is_active) {
            $pivot->is_active = true;
        }

        if ($becameVerified) {
            $this->recordApprovedEmail($pivot);
        }
    }

    public function creating(SchoolTeacher $pivot): void
    {
        if ($pivot->verified_at !== null) {
            $this->recordApprovedEmail($pivot);
        }
    }

    public function created(SchoolTeacher $pivot): void
    {
        $this->alertFounderIfAwaitingApproval($pivot, true);
        $this->noticeIfReplacementReady($pivot);
    }

    public function updated(SchoolTeacher $pivot): void
    {
        $this->revokeGrantsIfNoLongerActive($pivot);
        $this->alertFounderIfAwaitingApproval($pivot, $pivot->wasChanged('school_email_confirmed_at'));

        // Last: the notice's own saveQuietly() resets wasChanged(), which the
        // checks above read.
        $this->noticeIfReplacementReady($pivot);
    }

    /**
     * Every verification path (email link when trusted, Founder approve,
     * AddTeacher, Director Upload) goes through here, so the address a link
     * was verified with is always what later trust checks compare against.
     */
    private function recordApprovedEmail(SchoolTeacher $pivot): void
    {
        if (filled($pivot->school_email)) {
            $pivot->approved_school_email = $pivot->school_email;
            $pivot->school_email_confirmed_at ??= now();
        }
    }

    private function alertFounderIfAwaitingApproval(SchoolTeacher $pivot, bool $justConfirmed): void
    {
        if (! $justConfirmed || ! $pivot->isAwaitingApproval()) {
            return;
        }

        $pivot->loadMissing(['school', 'teacher.user']);
        $teacher = $pivot->teacher->user;

        Mail::to((string) config('billing.founder_email'))->send(new FounderAlertMail(
            alertSubject: "School link awaiting approval: {$pivot->school->name}",
            heading: 'A school link is waiting for you',
            lines: [
                "{$teacher->first_name} {$teacher->last_name} confirmed {$pivot->school_email} for {$pivot->school->name}.",
                'That address isn\'t on a domain already approved for this school, so they have no access to its students until you approve it.',
            ],
            actionUrl: route('founder.teacher-verification'),
            actionText: 'Open Teacher Verification',
        ));
    }

    private function revokeGrantsIfNoLongerActive(SchoolTeacher $pivot): void
    {
        $wentInactive = $pivot->wasChanged('is_active') && ! $pivot->is_active;
        $wentUnverified = $pivot->wasChanged('verified_at') && $pivot->verified_at === null;

        if (! $wentInactive && ! $wentUnverified) {
            return;
        }

        CoTeacherGrant::where('school_id', $pivot->school_id)
            ->where(function (Builder $query) use ($pivot): void {
                $query->where('granting_teacher_id', $pivot->teacher_id)
                    ->orWhere('co_teacher_id', $pivot->teacher_id);
            })
            ->delete();
    }

    /**
     * Hooked here rather than in each verification path (email link, founder
     * approve, AddTeacher, Director Upload), so none can miss it
     * (docs/plans/replaced-teacher-transfer-fix.md).
     *
     * A school link is self-asserted, so naming a replaced teacher no longer
     * moves their students on the spot: ReplacementTransferNotice emails the
     * replaced teacher, and teachers:complete-replacement-transfers moves the
     * students after the waiting period unless they object.
     *
     * Once per replacement — again only if the teacher changes who they
     * replaced, never on a plain re-verification.
     */
    private function noticeIfReplacementReady(SchoolTeacher $pivot): void
    {
        $namesReplacement = $pivot->replaced_teacher_id !== null || filled($pivot->replacing_teacher_name);

        if (! $namesReplacement || ! $pivot->is_active || $pivot->verified_at === null) {
            return;
        }

        $replacementChanged = $pivot->wasChanged('replaced_teacher_id') || $pivot->wasChanged('replacing_teacher_name');

        // Read the row, not the instance: a pivot loaded through a
        // BelongsToMany carries only its withPivot() columns (not even id),
        // and a missing stamp must never look like "not started yet".
        $row = SchoolTeacher::where('school_id', $pivot->school_id)->where('teacher_id', $pivot->teacher_id)->first();

        if ($row === null) {
            return;
        }

        $alreadyHandled = $row->replacement_transferred_at !== null || $row->replacement_notified_at !== null;

        if ($alreadyHandled && ! $replacementChanged) {
            return;
        }

        ReplacementTransferNotice::send($row);
    }
}
