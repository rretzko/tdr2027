<?php

declare(strict_types=1);

namespace App\Support;

use App\Mail\FounderAlertMail;
use App\Mail\ReplacedTeacherNoticeMail;
use App\Models\Pivots\SchoolTeacher;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Naming a replaced teacher no longer moves their students on the spot: a
 * school link is self-asserted, so the teacher being replaced must hear about
 * it first. send() emails them an "I still teach here" link; the scheduled
 * teachers:complete-replacement-transfers command moves the students once
 * WAITING_DAYS have passed without an objection. An objection holds the
 * transfer for the Founder (Teacher Verification page).
 */
final class ReplacementTransferNotice
{
    public const WAITING_DAYS = 5;

    /**
     * Emails the replaced teacher and starts the waiting period. False when
     * the replaced teacher can't be resolved (an unmatched legacy free-typed
     * name) — there's nobody to tell and nothing to move.
     */
    public static function send(SchoolTeacher $pivot): bool
    {
        $replaced = ReplacedTeacherStudentTransfer::resolveReplacedTeacher($pivot);

        if ($replaced === null) {
            return false;
        }

        $pivot->forceFill(['replacement_notified_at' => now(), 'replacement_objected_at' => null])->saveQuietly();
        $pivot->loadMissing(['school', 'teacher.user']);

        $objectionUrl = URL::temporarySignedRoute(
            'school-replacement.objection',
            now()->addDays(30),
            ['schoolTeacher' => $pivot->id, 'teacher' => $replaced->id],
        );

        Mail::to($replaced->user->email)->send(new ReplacedTeacherNoticeMail(
            $pivot,
            $replaced,
            $objectionUrl,
            self::transferDate($pivot) ?? now()->addDays(self::WAITING_DAYS),
        ));

        return true;
    }

    /**
     * Records the replaced teacher's objection and alerts the Founder. Safe
     * to repeat. Returns whether the students had already moved.
     */
    public static function object(SchoolTeacher $pivot): bool
    {
        $alreadyMoved = self::transferredSinceNotice($pivot);

        if ($pivot->replacement_objected_at === null) {
            $pivot->forceFill(['replacement_objected_at' => now()])->saveQuietly();
            $pivot->loadMissing(['school', 'teacher.user', 'replacedTeacher.user']);

            $newTeacher = $pivot->teacher->user->name;
            $school = $pivot->school->name;
            $replacedName = ReplacedTeacherStudentTransfer::resolveReplacedTeacher($pivot)?->user->name ?? 'The replaced teacher';

            Mail::to((string) config('billing.founder_email'))->send(new FounderAlertMail(
                alertSubject: "Replacement objection: {$school}",
                heading: 'A teacher says they still teach here',
                lines: [
                    "{$newTeacher} said they replaced {$replacedName} at {$school}.",
                    "{$replacedName} says they still teach there.",
                    $alreadyMoved
                        ? 'The students had already moved before the objection. Review and move them back if needed.'
                        : 'No students have moved. The transfer is held until you decide on the Teacher Verification page.',
                ],
                actionUrl: route('founder.teacher-verification'),
                actionText: 'Open Teacher Verification',
            ));
        }

        return $alreadyMoved;
    }

    public static function transferDate(SchoolTeacher $pivot): ?CarbonInterface
    {
        return self::timestamp($pivot, 'replacement_notified_at')?->addDays(self::WAITING_DAYS);
    }

    /** Notified, not objected, and the students haven't moved for this notice yet. */
    public static function isWaiting(SchoolTeacher $pivot): bool
    {
        return $pivot->replacement_notified_at !== null
            && $pivot->replacement_objected_at === null
            && ! self::transferredSinceNotice($pivot);
    }

    /** Objected and not moved since — waiting on the Founder. */
    public static function isHeld(SchoolTeacher $pivot): bool
    {
        return $pivot->replacement_notified_at !== null
            && $pivot->replacement_objected_at !== null
            && ! self::transferredSinceNotice($pivot);
    }

    /**
     * Links whose waiting period is over with no objection.
     *
     * @return Builder<SchoolTeacher>
     */
    public static function dueQuery(): Builder
    {
        return self::notMovedSinceNotice(SchoolTeacher::query())
            ->where('replacement_notified_at', '<=', now()->subDays(self::WAITING_DAYS))
            ->whereNull('replacement_objected_at')
            ->where('is_active', true)
            ->whereNotNull('verified_at');
    }

    /**
     * @return Builder<SchoolTeacher>
     */
    public static function heldQuery(): Builder
    {
        return self::notMovedSinceNotice(SchoolTeacher::query())
            ->whereNotNull('replacement_objected_at');
    }

    /**
     * @param  Builder<SchoolTeacher>  $query
     * @return Builder<SchoolTeacher>
     */
    private static function notMovedSinceNotice(Builder $query): Builder
    {
        return $query->whereNotNull('replacement_notified_at')
            ->where(fn (Builder $q) => $q->whereNull('replacement_transferred_at')
                ->orWhereColumn('replacement_transferred_at', '<', 'replacement_notified_at'));
    }

    private static function transferredSinceNotice(SchoolTeacher $pivot): bool
    {
        $transferredAt = self::timestamp($pivot, 'replacement_transferred_at');
        $notifiedAt = self::timestamp($pivot, 'replacement_notified_at');

        return $transferredAt !== null && $notifiedAt !== null && $transferredAt->greaterThanOrEqualTo($notifiedAt);
    }

    /**
     * Read through the raw value: Larastan can't see the datetime cast
     * through the method-based casts() and types these as strings.
     */
    private static function timestamp(SchoolTeacher $pivot, string $column): ?CarbonImmutable
    {
        $raw = $pivot->getAttributes()[$column] ?? null;

        return $raw === null ? null : CarbonImmutable::parse($raw);
    }
}
